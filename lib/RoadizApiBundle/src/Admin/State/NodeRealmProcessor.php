<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeRealmInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Node\NodeRealmManager;
use RZ\Roadiz\CoreBundle\Repository\RealmNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /api/admin/nodes/{id}/realms` makes the node join a realm (201 with the node), `DELETE
 * /api/admin/nodes/{id}/realms/{realmNode}` makes it leave one (204): NodeRealmManager, which votes EDIT_REALMS. The
 * realm node is looked up among those of the node (else 404). See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNode|AdminNodeRealmInput, AdminNode|JsonResponse|null>
 *
 * @internal
 */
final readonly class NodeRealmProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeRealmManager $realmManager,
        private RealmRepository $realmRepository,
        private RealmNodeRepository $realmNodeRepository,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse|null
    {
        $previous = $context['previous_data'] ?? $data;
        $request = $context['request'] ?? null;
        if (!$previous instanceof AdminNode || !$request instanceof Request) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNode::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();

        if ($data instanceof AdminNodeRealmInput) {
            $realm = $this->realmRepository->find($data->realm)
                ?? throw new NotFoundHttpException(\sprintf('Realm %d not found.', $data->realm));

            return AdminDryRun::run(
                $context,
                fn () => $this->realmManager->checkJoin($actor, $node, $realm, $data->inheritanceType),
                function () use ($actor, $node, $realm, $data): AdminNode {
                    $this->realmManager->join($actor, $node, $realm, $data->inheritanceType);

                    return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));
                },
            );
        }

        $id = $request->attributes->get('realmNode');
        $realmNode = array_find(
            $this->realmNodeRepository->findByNode($node),
            fn (RealmNode $realmNode) => (string) $realmNode->getId() === $id,
        ) ?? throw new NotFoundHttpException('Realm node not found.');

        return AdminDryRun::run(
            $context,
            fn () => $this->realmManager->checkLeave($actor, $realmNode),
            function () use ($actor, $realmNode): null {
                $this->realmManager->leave($actor, $realmNode);

                return null;
            },
        );
    }
}
