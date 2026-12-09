<?php

declare(strict_types=1);

namespace RZ\Roadiz\UserBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\ValidatorInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Captcha\CaptchaServiceInterface;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\LoginLink\LoginLinkSenderInterface;
use RZ\Roadiz\UserBundle\Api\Dto\PasswordlessUserInput;
use RZ\Roadiz\UserBundle\Api\Dto\VoidOutput;
use RZ\Roadiz\UserBundle\Event\PasswordlessUserSignedUp;
use RZ\Roadiz\UserBundle\Manager\UserMetadataManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class PasswordlessUserSignupProcessor implements ProcessorInterface
{
    use CaptchaProtectedTrait;
    use SignupProcessorTrait;

    /**
     * Floor (in seconds) below which the "existing account" branch (lookup + send
     * link) is padded up to roughly match the "new user" branch (create + validate
     * + persist + send link), so response timing cannot be used to enumerate
     * registered accounts.
     */
    private const float MIN_PROCESSING_TIME = 0.25;

    public function __construct(
        private LoginLinkHandlerInterface $loginLinkHandler,
        private ValidatorInterface $validator,
        private Security $security,
        private RequestStack $requestStack,
        private EventDispatcherInterface $eventDispatcher,
        private RateLimiterFactoryInterface $userSignupLimiter,
        private CaptchaServiceInterface $recaptchaService,
        private ProcessorInterface $persistProcessor,
        private UserMetadataManagerInterface $userMetadataManager,
        private LoginLinkSenderInterface $loginLinkSender,
        private ManagerRegistry $managerRegistry,
        private LoggerInterface $logger,
        private string $publicUserRoleName,
        private string $passwordlessUserRoleName,
        private TransactionRunner $transactionRunner,
    ) {
    }

    #[\Override]
    protected function getCaptchaService(): CaptchaServiceInterface
    {
        return $this->recaptchaService;
    }

    #[\Override]
    protected function getSecurity(): Security
    {
        return $this->security;
    }

    #[\Override]
    protected function getUserSignupLimiter(): RateLimiterFactoryInterface
    {
        return $this->userSignupLimiter;
    }

    #[\Override]
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): VoidOutput
    {
        if (!$data instanceof PasswordlessUserInput) {
            throw new BadRequestHttpException(sprintf('Cannot process %s', $data::class));
        }
        $request = $this->requestStack->getCurrentRequest();
        $this->validateRequest($request);
        $this->validateCaptchaHeader($request);

        $startedAt = microtime(true);
        try {
            // Do not reveal that this email is already registered: send the
            // existing account holder a fresh login link out-of-band instead of
            // returning a 422 that an anonymous caller could use to enumerate accounts.
            $existingUser = $this->managerRegistry->getRepository(User::class)->findOneBy(['email' => $data->email]);
            if ($existingUser instanceof User) {
                try {
                    $loginLinkDetails = $this->loginLinkHandler->createLoginLink($existingUser, $request);
                    $this->loginLinkSender->sendLoginLink($existingUser, $loginLinkDetails);
                } catch (\Exception $e) {
                    $this->logger->error($e->getMessage());
                }

                return new VoidOutput();
            }

            $user = $this->createUser($data);
            $user->setUserRoles([
                ...$user->getUserRoles(),
                $this->publicUserRoleName,
                $this->passwordlessUserRoleName,
            ]);
            /*
             * We don't want to send an email right now, we will send a login link instead.
             */
            $user->sendCreationConfirmationEmail(false);
            if (null !== $request?->getLocale()) {
                $user->setLocale($request->getLocale());
            }

            $this->validator->validate($user);

            // User, metadata and validation token are stored all or none, before the login link is sent.
            $this->transactionRunner->run(function () use ($user, $data, $operation, $uriVariables, $context): void {
                $user = $this->persistProcessor->process($user, $operation, $uriVariables, $context);

                if (null !== $data->metadata) {
                    $userMetadata = $this->userMetadataManager->createMetadataForUser($user);
                    $userMetadata->setMetadata($data->metadata);
                    $this->persistProcessor->process($userMetadata, $operation, $uriVariables, $context);
                }

                $this->eventDispatcher->dispatch(new PasswordlessUserSignedUp($user));
            });

            /*
             * Send user first login link, this will also set user as EMAIL_VALIDATED
             */
            $loginLinkDetails = $this->loginLinkHandler->createLoginLink($user, $request);
            $this->loginLinkSender->sendLoginLink($user, $loginLinkDetails);

            return new VoidOutput();
        } finally {
            $elapsed = microtime(true) - $startedAt;
            if ($elapsed < self::MIN_PROCESSING_TIME) {
                usleep((int) ((self::MIN_PROCESSING_TIME - $elapsed) * 1_000_000));
            }
        }
    }
}
