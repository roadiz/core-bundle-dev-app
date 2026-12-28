<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Rotates the token of a browser application: the current token is exchanged for a new one of
 * `roadiz_api.admin.web_token_lifetime` minutes, never beyond the end of the session set at the consent.
 *
 * The replaced token is still accepted for ApiToken::ROTATION_GRACE seconds. Rotated again meanwhile (another tab, or a
 * lost response), it gives the same new token: a session never has two current tokens. Its secret is only stored as a
 * hash, like any other, so the replaced row keeps it encrypted with a key derived from the replaced secret, which the
 * database does not know; the next rotation erases it.
 *
 * Presented after the grace period, a replaced token was copied: its whole session is revoked.
 *
 * @internal
 */
final readonly class ApiTokenRotator
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ApiTokenRepository $apiTokenRepository,
        private ApiTokenIssuer $issuer,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire('%roadiz_api.admin.web_token_lifetime%')]
        private int $webTokenLifetime,
    ) {
    }

    /**
     * @return array{token: ApiToken, secret: string}|null null for any token that no longer authenticates: unknown,
     *                                                     expired, revoked or replayed, user no longer allowed
     *
     * @throws \DomainException when the token is valid but not issued to a browser application
     */
    public function rotate(#[\SensitiveParameter] string $secret): ?array
    {
        $token = $this->apiTokenRepository->findOneNotRevokedBySecretHash(ApiTokenIssuer::hashSecret($secret));
        $id = $token?->getId();
        if (null === $token || null === $id) {
            return null;
        }
        if ($token->isGraceOver()) {
            $this->revokeReplayed($token);
        }
        if (!$token->isActive()) {
            return null;
        }
        $family = $token->getFamily();
        if (!$token->isRotatable() || null === $family) {
            throw new \DomainException('This token cannot be rotated: only the token of a browser application session can.');
        }

        $rotated = $this->transactionRunner->run(fn (): ?array => $this->rotateLocked($id, $secret));
        if (null !== $rotated) {
            // Out of the transaction: it locks several rows of the session (see findOneNotRevokedForUpdate()).
            $this->apiTokenRepository->clearSealedSuccessors($family);
        }

        return $rotated;
    }

    /**
     * Revokes the session of a token presented after its grace period, unless the session is already over.
     */
    public function revokeReplayed(ApiToken $token): void
    {
        $family = $token->getFamily();
        if (null === $family || null === $this->apiTokenRepository->findCurrentOfFamily($family)) {
            return;
        }

        if ($this->apiTokenRepository->revokeSession($token) > 0) {
            $this->logger->warning($this->translator->trans('api_token.%name%.replayed', [
                '%name%' => $token->getName(),
            ]), ['entity' => $token->getUser()]);
        }
    }

    /**
     * @return array{token: ApiToken, secret: string}|null
     */
    private function rotateLocked(int $id, #[\SensitiveParameter] string $secret): ?array
    {
        // First statement of the transaction: concurrent rotations and revocations wait for each other here.
        $token = $this->apiTokenRepository->findOneNotRevokedForUpdate($id);
        $now = new \DateTimeImmutable();
        if (null === $token || !$token->isActive($now)) {
            return null;
        }
        try {
            $this->issuer->checkOwner($token->getUser());
        } catch (AuthenticationException) {
            return null;
        }

        if (null !== $token->getRotatedAt()) {
            return $this->successorOf($token, $secret);
        }

        $newSecret = ApiTokenIssuer::generateSecret();
        $successor = $token->rotate(
            ApiTokenIssuer::hashSecret($newSecret),
            self::seal($newSecret, $secret),
            $now->modify(\sprintf('+%d minutes', $this->webTokenLifetime)),
            $now,
        );
        $this->entityManager->persist($successor);
        // Not notified by email, unlike an issued token: the user consented to the session. Flushed by the runner.

        return ['token' => $successor, 'secret' => $newSecret];
    }

    /**
     * @return array{token: ApiToken, secret: string}|null
     */
    private function successorOf(ApiToken $token, #[\SensitiveParameter] string $secret): ?array
    {
        $newSecret = self::unseal((string) $token->getSealedSuccessor(), $secret);
        $successor = null !== $newSecret
            ? $this->apiTokenRepository->findOneNotRevokedBySecretHash(ApiTokenIssuer::hashSecret($newSecret))
            : null;

        return null !== $newSecret && null !== $successor && $successor->isActive()
            ? ['token' => $successor, 'secret' => $newSecret]
            : null;
    }

    private static function seal(#[\SensitiveParameter] string $newSecret, #[\SensitiveParameter] string $secret): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($newSecret, $nonce, self::sealingKey($secret)));
    }

    private static function unseal(string $sealed, #[\SensitiveParameter] string $secret): ?string
    {
        $data = (string) base64_decode($sealed, true);
        if (\strlen($data) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $newSecret = sodium_crypto_secretbox_open(
            substr($data, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($data, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::sealingKey($secret),
        );

        return false === $newSecret ? null : $newSecret;
    }

    /**
     * HKDF, not hashSecret(): the stored hash of the secret must not give the key.
     */
    private static function sealingKey(#[\SensitiveParameter] string $secret): string
    {
        return hash_hkdf('sha256', $secret, \SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'roadiz_api.token_rotation');
    }
}
