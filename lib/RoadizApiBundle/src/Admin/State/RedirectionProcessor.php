<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRedirection;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminRedirectionInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionInput;
use RZ\Roadiz\CoreBundle\Redirection\RedirectionManager;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `/api/admin/redirections`: RedirectionManager, which votes RedirectionVoter (or EDIT_BASE_CONTENT on the target
 * node-source) and validates the values. `POST` creates a redirection (201), `PATCH /{id}` is a merge-patch of
 * `query`, `redirectUri`, `type` and `redirectNodeSource` (200), `DELETE /{id}` removes it (204). The target
 * node-source is an id, whose node must be readable (NodeVoter::READ, else 404). Query and URI are trimmed, an empty
 * URI is null, as in the back-office form. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminRedirection|AdminRedirectionInput, AdminRedirection|JsonResponse|null>
 */
final readonly class RedirectionProcessor implements ProcessorInterface
{
    private const array FIELDS = ['query', 'redirectUri', 'type'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private RedirectionManager $redirectionManager,
        private AllStatusesNodesSourcesRepository $nodesSourcesRepository,
        private AdminMergePatch $mergePatch,
        private RedirectionProvider $provider,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminRedirection|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();

        if ($data instanceof AdminRedirectionInput) {
            $input = self::normalized(new RedirectionInput($data->query, $data->redirectUri, $data->type, $this->target($data->redirectNodeSource)));

            return AdminDryRun::run(
                $context,
                fn () => $this->redirectionManager->checkCreate($actor, $input),
                fn () => $this->provider->toResource($this->redirectionManager->create($actor, $input)),
            );
        }
        if (!$data instanceof AdminRedirection) {
            throw new \LogicException(\sprintf('Expected %s.', AdminRedirection::class));
        }
        $redirection = $data->getEntity();

        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->redirectionManager->checkRemoval($actor, $redirection),
                function () use ($actor, $redirection): null {
                    $this->redirectionManager->remove($actor, $redirection);

                    return null;
                },
            );
        }

        $patch = AdminMergePatch::body($context['request'] ?? null);
        $input = $this->mergePatch->apply(RedirectionInput::fromRedirection($redirection), $patch, self::FIELDS);
        if (\array_key_exists('redirectNodeSource', $patch)) {
            $id = $patch['redirectNodeSource'];
            if (null !== $id && !\is_int($id)) {
                throw new ValidationException(new ConstraintViolationList([new ConstraintViolation('This value should be of type int|null.', null, [], $patch, 'redirectNodeSource', $id)]));
            }
            $input->redirectNodeSource = $this->target($id);
        }
        $input = self::normalized($input);

        return AdminDryRun::run(
            $context,
            fn () => $this->redirectionManager->checkUpdate($actor, $redirection, $input),
            fn () => $this->provider->toResource($this->redirectionManager->update($actor, $redirection, $input)),
        );
    }

    /**
     * @throws NotFoundHttpException when the node-source does not exist or its node is not readable
     */
    private function target(?int $id): ?NodesSources
    {
        if (null === $id) {
            return null;
        }
        $source = $this->nodesSourcesRepository->find($id);
        if (!$source instanceof NodesSources || !$this->authorizationChecker->isGranted(NodeVoter::READ, $source)) {
            throw new NotFoundHttpException(\sprintf('Node-source %d not found.', $id));
        }

        return $source;
    }

    private static function normalized(RedirectionInput $input): RedirectionInput
    {
        $input->query = trim($input->query);
        $uri = null !== $input->redirectUri ? trim($input->redirectUri) : null;
        $input->redirectUri = '' !== $uri ? $uri : null;

        return $input;
    }
}
