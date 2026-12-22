<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\CoreBundle\Doctrine\ORM\PublicationWindow;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Restricts preview mode to the node subtree of a chrooted JWT: unpublished content
 * is only visible inside the chroot, published content stays visible everywhere.
 *
 * The chroot comes from the `chroot_id` JWT claim, copied onto the security token
 * when the JWT is authenticated (see JwtChrootSubscriber). The claim is frozen until
 * the JWT expires: a chroot change only applies to JWTs issued afterward.
 */
final readonly class PreviewChrootResolver
{
    public const CLAIM = 'chroot_id';

    public function __construct(
        private PreviewResolverInterface $previewResolver,
        private TokenStorageInterface $tokenStorage,
        private NodeOffspringResolverInterface $nodeOffspringResolver,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return int|null chroot node ID carried by the current JWT
     */
    public function getChrootId(): ?int
    {
        $token = $this->tokenStorage->getToken();
        if (null === $token || !$token->hasAttribute(self::CLAIM)) {
            return null;
        }
        $chrootId = $token->getAttribute(self::CLAIM);

        return is_numeric($chrootId) ? (int) $chrootId : null;
    }

    /**
     * @return array<int>|null IDs of the nodes whose unpublished content can be previewed, null when unrestricted
     */
    public function getPreviewableNodeIds(): ?array
    {
        if (!$this->previewResolver->isPreview()) {
            return null;
        }
        $chrootId = $this->getChrootId();
        if (null === $chrootId) {
            return null;
        }
        $chroot = $this->entityManager->getReference(Node::class, $chrootId);
        if (null === $chroot) {
            return [];
        }

        return $this->nodeOffspringResolver->getAllOffspringIds($chroot);
    }

    /**
     * Call it after the preview status condition.
     *
     * @param string      $nodeAlias        alias of the Node entity in the query
     * @param string|null $publishedAtField publication date field of the NodesSources entity the query reads; without
     *                                      it, nodes outside the chroot need at least one node-source which is not scheduled
     */
    public function restrictQueryBuilder(QueryBuilder $qb, string $nodeAlias, ?string $publishedAtField = null): void
    {
        $nodeIds = $this->getPreviewableNodeIds();
        if (null === $nodeIds) {
            return;
        }

        if (null === $publishedAtField) {
            $published = PublicationWindow::published($qb, $nodeAlias);
        } else {
            $published = $qb->expr()->andX(
                $qb->expr()->eq($nodeAlias.'.status', ':preview_chroot_status'),
                $qb->expr()->lte($publishedAtField, ':preview_chroot_now')
            );
            $qb->setParameter('preview_chroot_status', NodeStatus::PUBLISHED)
                ->setParameter('preview_chroot_now', new \DateTime());
        }

        // ponytail: IN list of every chroot descendant, a nested-set or ancestors index if chroots grow very large
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->in($nodeAlias.'.id', ':preview_chroot_node_ids'),
            $published
        ))->setParameter('preview_chroot_node_ids', $nodeIds);
    }

    public function isPreviewable(NodesSources $nodeSource): bool
    {
        $nodeIds = $this->getPreviewableNodeIds();
        if (null === $nodeIds) {
            return true;
        }
        $publishedAt = $nodeSource->getPublishedAt();
        if ($nodeSource->getNode()->isPublished() && null !== $publishedAt && $publishedAt <= new \DateTime()) {
            return true;
        }

        return \in_array($nodeSource->getNode()->getId(), $nodeIds, true);
    }
}
