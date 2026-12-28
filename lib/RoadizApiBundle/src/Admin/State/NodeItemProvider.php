<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/nodes/{id}`: a node of any status with its node-type fields, or null (404) when
 * NodeVoter::READ is refused (chroot included): a node outside the actor's scope is not revealed.
 * With its readable ancestors and tags, labelled in `?locale=` (an unknown locale is a 400).
 *
 * @implements ProviderInterface<AdminNode>
 *
 * @internal
 */
final readonly class NodeItemProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
        private AdminNodeNormalizer $normalizer,
        private TranslationRepository $translationRepository,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminNode
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $id = $uriVariables['id'] ?? null;
        $node = \is_int($id) || (\is_string($id) && ctype_digit($id)) ? $this->nodeRepository->find((int) $id) : null;
        if (null === $node || !$this->authorizationChecker->isGranted(NodeVoter::READ, $node)) {
            return null;
        }

        $locale = AdminQueryFilters::string($context['filters'] ?? [], 'locale');
        if (null !== $locale && !\in_array($locale, $this->translationRepository->getAllLocales(), true)) {
            throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
        }

        return $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, $locale), $locale);
    }
}
