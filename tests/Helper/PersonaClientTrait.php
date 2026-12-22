<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Story\Persona;
use App\Story\PersonaStory;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Token\Signature;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use OTPHP\TOTP;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\CoreBundle\Security\RecentAuthentication;
use RZ\Roadiz\OpenId\User\OpenIdAccount;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Authenticates test clients as a PersonaStory persona, one helper per firewall.
 * The `anonymous` persona is simply an unauthenticated client.
 */
trait PersonaClientTrait
{
    protected static function persona(Persona $persona): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['username' => $persona->username()]);
        static::assertInstanceOf(User::class, $user, sprintf('Persona %s is missing: load fixtures first.', $persona->value));

        return $user;
    }

    /**
     * Session on the `main` firewall (Rozier back-office).
     */
    protected static function loginPersona(Client|KernelBrowser $client, Persona $persona): void
    {
        $client->loginUser(static::persona($persona), 'main');
    }

    /**
     * Session on the `main` firewall whose interactive login happened at $authenticatedAt
     * (default: now), as the pages issuing personal API tokens require. $token replaces the
     * session token (e.g. a RememberMeToken or a SwitchUserToken).
     */
    protected static function loginRecently(KernelBrowser $client, UserInterface $user, ?int $authenticatedAt = null, ?TokenInterface $token = null): void
    {
        $client->loginUser($user, 'main');
        $session = $client->getSession();
        static::assertNotNull($session);
        if (null !== $token) {
            $session->set('_security_main', serialize($token));
        }
        $session->set(RecentAuthentication::SESSION_KEY, $authenticatedAt ?? time());
        $session->save();
    }

    /**
     * Signed JWT for the stateless `api` firewall, e.g. `['auth_bearer' => static::personaJwt(...)]`.
     * That firewall trusts the roles stored in the JWT payload.
     */
    protected static function personaJwt(Persona $persona): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create(static::persona($persona));
    }

    /**
     * Personal API token (`rzp_…`) of a persona for the `api_admin` firewall,
     * e.g. `['auth_bearer' => static::personaApiToken(...)['secret']]`.
     *
     * @return array{token: ApiToken, secret: string}
     */
    protected static function personaApiToken(Persona $persona, bool $readOnly = false, bool $administration = true): array
    {
        return static::getContainer()->get(ApiTokenIssuer::class)->issue(
            static::persona($persona),
            'test '.$persona->value,
            ApiTokenOrigin::CONSOLE,
            $readOnly,
            administration: $administration,
        );
    }

    /**
     * Current TOTP code of the `user_2fa` persona.
     */
    protected static function personaTotpCode(): string
    {
        $totp = TOTP::createFromSecret(PersonaStory::TEST_TOTP_SECRET);
        // TOTP leeway is 0: avoid a code expiring before the request is handled.
        if ($totp->expiresIn() < 5) {
            sleep($totp->expiresIn() + 1);
        }

        return $totp->now();
    }

    /**
     * Bearer credential of a credential persona (`token_*`, `*_jwt`), all owned by `editor`.
     */
    protected static function credential(CredentialPersona $credential): string
    {
        $container = static::getContainer();
        $editor = static::persona(Persona::EDITOR);

        switch ($credential) {
            case CredentialPersona::TOKEN_READONLY:
                return static::personaApiToken(Persona::EDITOR, true)['secret'];
            case CredentialPersona::TOKEN_REVOKED:
                ['token' => $token, 'secret' => $secret] = static::personaApiToken(Persona::EDITOR);
                $token->revoke();
                $container->get(EntityManagerInterface::class)->flush();

                return $secret;
            case CredentialPersona::TOKEN_EXPIRED:
                ['token' => $token, 'secret' => $secret] = static::personaApiToken(Persona::EDITOR);
                $container->get(EntityManagerInterface::class)->getConnection()->update(
                    'api_tokens',
                    ['expires_at' => new \DateTimeImmutable('-1 second')],
                    ['id' => $token->getId()],
                    ['expires_at' => Types::DATETIME_IMMUTABLE],
                );
                // The managed entity still holds the former expiration date.
                $container->get(EntityManagerInterface::class)->detach($token);

                return $secret;
            case CredentialPersona::PREVIEW_JWT:
                // Same as JwtExtension::createPreviewJwt(): roles restricted to the preview role.
                return $container->get(JWTTokenManagerInterface::class)->create(new PreviewUser(
                    $editor->getUserIdentifier(),
                    [$container->get(PreviewResolverInterface::class)->getRequiredRole()],
                ));
            case CredentialPersona::LOGIN_LINK_JWT:
                // JWT issued by the success handler of the `api` firewall login link.
                $handler = new AuthenticationSuccessHandler(
                    $container->get(JWTTokenManagerInterface::class),
                    $container->get(EventDispatcherInterface::class),
                );
                $response = $handler->handleAuthenticationSuccess($editor);
                $token = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['token'] ?? null;
                static::assertIsString($token);

                return $token;
            case CredentialPersona::FULL_JWT:
                return static::personaJwt(Persona::EDITOR);
        }
    }

    /**
     * `openid_user` persona: OpenID account without local entity, to log in on `main`.
     *
     * @param list<string> $roles
     */
    protected static function openIdAccount(array $roles = ['ROLE_BACKEND_USER']): OpenIdAccount
    {
        $email = 'persona_openid@example.test';

        return new OpenIdAccount($email, $roles, new Plain(
            new DataSet(['alg' => 'none'], ''),
            new DataSet(['email' => $email], ''),
            new Signature('none', 'none'),
        ));
    }
}
