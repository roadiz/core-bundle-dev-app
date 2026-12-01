<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminDocumentUsage;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/documents/{id}/usage`: where a readable document is used (404 otherwise), as
 * the back-office usage page: node-sources of readable nodes (chroot), readable tags,
 * attributes (with ROLE_ACCESS_ATTRIBUTES) and custom form answers linked to it (with
 * CustomFormAnswerVoter::READ).
 *
 * @implements ProviderInterface<AdminDocumentUsage>
 */
final readonly class DocumentUsageProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminDocumentUsage
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $document = null !== $id ? $this->documentRepository->findOneById($id) : null;
        if (null === $document || !$this->normalizer->canRead($document)) {
            return null;
        }

        $tags = [];
        foreach ($document->getTagTranslations() as $usage) {
            $tag = $usage instanceof TagTranslationDocuments ? $usage->getTagTranslation()->getTag() : null;
            if (null !== $tag && $this->authorizationChecker->isGranted(TagVoter::READ, $tag)) {
                $tags[$tag->getId()] = ['id' => $tag->getId(), 'label' => AdminTag::nameOf($tag)];
            }
        }

        return new AdminDocumentUsage(
            $document,
            $id,
            array_values(array_map(fn (NodesSourcesDocuments $usage) => [
                'node' => $usage->getNodeSource()->getNode()->getId(),
                'locale' => $usage->getNodeSource()->getTranslation()->getLocale(),
                'title' => $usage->getNodeSource()->getTitle(),
                'field' => $usage->getFieldName(),
            ], array_filter(
                $document->getNodesSourcesByFields()->toArray(),
                fn (mixed $usage) => $usage instanceof NodesSourcesDocuments && $this->authorizationChecker->isGranted(NodeVoter::READ, $usage->getNodeSource()->getNode()),
            ))),
            array_values($tags),
            $this->authorizationChecker->isGranted('ROLE_ACCESS_ATTRIBUTES') ? array_values(array_map(fn (AttributeDocuments $usage) => [
                'id' => $usage->getAttribute()->getId(),
                'label' => $usage->getAttribute()->getCode(),
            ], array_filter($document->getAttributeDocuments()->toArray(), fn (mixed $usage) => $usage instanceof AttributeDocuments))) : [],
            array_values(array_map(fn (CustomFormAnswer $answer) => [
                'id' => $answer->getId(),
                'customForm' => $answer->getCustomForm()->getId(),
                'label' => $answer->getCustomForm()->getDisplayName(),
            ], array_filter(
                // Answers the document is linked to, private or not (a public document is not an
                // attachment for DocumentVoter, but the answer still uses it).
                array_map(fn (CustomFormFieldAttribute $attribute) => $attribute->getCustomFormAnswer(), $document->getCustomFormFieldAttributes()->toArray()),
                fn (CustomFormAnswer $answer) => $this->authorizationChecker->isGranted(CustomFormAnswerVoter::READ, $answer),
            ))),
        );
    }
}
