<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeSource;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `/api/admin/nodes/{id}/sources/{locale}`: the node-source of the node in the locale, or null (404) when the node is
 * not readable (NodeVoter::READ, chroot included) or has no node-source in the locale.
 *
 * @implements ProviderInterface<AdminNodeSource>
 *
 * @internal
 */
final readonly class NodeSourceItemProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminNodeSource
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $id = $uriVariables['id'] ?? null;
        $node = \is_int($id) || (\is_string($id) && ctype_digit($id)) ? $this->nodeRepository->find((int) $id) : null;
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            return null;
        }
        $locale = $uriVariables['locale'] ?? null;
        $source = $node->getNodeSources()->findFirst(fn (int $key, NodesSources $source) => $source->getTranslation()->getLocale() === $locale);

        return null !== $source ? $this->normalizer->source($source) : null;
    }
}
