<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Story\Persona;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Token\Signature;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use RZ\Roadiz\OpenId\User\OpenIdAccount;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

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
     * Signed JWT for the stateless `api` firewall, e.g. `['auth_bearer' => static::personaJwt(...)]`.
     * That firewall trusts the roles stored in the JWT payload.
     */
    protected static function personaJwt(Persona $persona): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create(static::persona($persona));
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
