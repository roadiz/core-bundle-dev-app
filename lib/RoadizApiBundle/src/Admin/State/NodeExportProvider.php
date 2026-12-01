<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeTreeLoader;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeExport;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/nodes/{id}/export?depth=&locale[]=`: a node and its descendants down to `depth`
 * (default 1, 0 for the node only), each as the node item (node-type fields filtered by
 * NodeTypeFieldVoter::VIEW), node-sources restricted to the requested locales (default: all; an
 * unknown locale is a 400). Null (404) unless NodeVoter::READ is granted on the node. Descendants
 * are restricted to the actor's scope (chroot and its descendants), deleted nodes excluded;
 * children hidden from the back-office tree (stacks) are exported, an export being the whole
 * content. A subtree of more than `roadiz_api.admin.tree_max_nodes` nodes is a 422, refused
 * before its nodes are loaded.
 *
 * @implements ProviderInterface<AdminNodeExport>
 */
final readonly class NodeExportProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private NodeOffspringResolverInterface $offspringResolver,
        private AdminNodeRepository $nodeRepository,
        private TranslationRepository $translationRepository,
        private AdminNodeTreeLoader $treeLoader,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminNodeExport
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $filters = $context['filters'] ?? [];
        $depth = AdminQueryFilters::integer($filters, 'depth', 1, 0, 999999);
        $locales = AdminQueryFilters::strings($filters, 'locale');
        $unknown = array_diff($locales ?? [], $this->translationRepository->getAllLocales());
        if ([] !== $unknown) {
            throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', implode('", "', $unknown)));
        }

        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $node = null !== $id ? $this->nodeRepository->find($id) : null;
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            return null;
        }

        $chroot = $this->chrootResolver->getChroot($user);
        [$children] = $this->treeLoader->load(
            [$node],
            $depth,
            null !== $chroot ? $this->offspringResolver->getAllOffspringIds($chroot) : null,
            null,
            true,
            'lower "depth", or export its children one by one.',
        );

        // ponytail: node-sources are loaded with each level, but relation fields (nodes, documents,
        // custom forms, many-to-many, providers) cost a query per node-source and field; batch
        // them by field in AdminNodeNormalizer if large exports get slow.
        return $this->toResource($node, $children, $locales);
    }

    /**
     * @param array<int, list<Node>> $children children by parent id, for the nodes whose children are loaded
     * @param list<string>|null      $locales
     */
    private function toResource(Node $node, array $children, ?array $locales): AdminNodeExport
    {
        $id = (int) $node->getId();

        return new AdminNodeExport(
            $this->normalizer->toResource($node, true, $locales),
            isset($children[$id]) ? array_map(fn (Node $child) => $this->toResource($child, $children, $locales), $children[$id]) : null,
        );
    }
}
