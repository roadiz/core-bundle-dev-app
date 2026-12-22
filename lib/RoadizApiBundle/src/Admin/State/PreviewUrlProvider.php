<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPreviewUrl;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Preview\Exception\NodeSourceNotReachableException;
use RZ\Roadiz\CoreBundle\Preview\PreviewUrlGenerator;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/node_sources/{id}/preview-url`: a preview URL of the node-source and the
 * expiration of its preview JWT. Null (404) when the node is not readable (subject
 * `roadiz_api.preview_url`) or the node-source is not reachable (no URL). The preview JWT is a
 * credential, so it is issued only once every refusal is known (403): read-only token (a GET
 * escapes ReadOnlyTokenListener), chrooted user (even inside its chroot: the preview front-end
 * would unveil drafts outside of it), NodeVoter::EDIT_CONTENT refused (also voted by the
 * operation `security`), or no preview role (no JWT).
 *
 * @implements ProviderInterface<AdminPreviewUrl>
 *
 * @internal
 */
final readonly class PreviewUrlProvider implements ProviderInterface
{
    public const string EXTRA_PROPERTY = 'roadiz_api.preview_url';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminSubject $adminSubject,
        private AuthorizationCheckerInterface $authorizationChecker,
        private NodeChrootResolver $chrootResolver,
        private PreviewUrlGenerator $previewUrlGenerator,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminPreviewUrl
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $nodesSources = $this->adminSubject->find($operation, self::EXTRA_PROPERTY, $uriVariables['id'] ?? null);
        if (!$nodesSources instanceof NodesSources) {
            return null;
        }
        if ($this->adminAuthentication->isReadOnly()) {
            throw new AccessDeniedHttpException('This API token is read-only: it cannot issue a preview URL.');
        }
        if (null !== $this->chrootResolver->getChroot($user)) {
            throw new AccessDeniedHttpException('Preview URLs are not available to users restricted to a node (chroot).');
        }
        if (!$this->authorizationChecker->isGranted(NodeVoter::EDIT_CONTENT, $nodesSources)) {
            throw new AccessDeniedHttpException('Access denied to this node-source.');
        }

        try {
            $previewUrl = $this->previewUrlGenerator->generate($nodesSources);
        } catch (NodeSourceNotReachableException) {
            return null;
        }
        if (!$previewUrl->signed) {
            throw new AccessDeniedHttpException('The preview role is required to issue a preview URL.');
        }

        return new AdminPreviewUrl($nodesSources, (int) $nodesSources->getId(), $previewUrl->url, $previewUrl->expiresAt);
    }
}
