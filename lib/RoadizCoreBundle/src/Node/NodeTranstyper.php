<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Common\Collections\Criteria;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeFieldInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\UrlAlias;

final readonly class NodeTranstyper
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private NodeTypes $nodeTypesBag,
        private NodeTypeClassLocatorInterface $nodeTypeClassLocator,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    private function getManager(): ObjectManager
    {
        $manager = $this->managerRegistry->getManagerForClass(NodesSources::class);
        if (null === $manager) {
            throw new \RuntimeException('No manager was found during trans-typing.');
        }

        return $manager;
    }

    /**
     * @return NodeTypeField|null
     */
    private function getMatchingNodeTypeField(
        NodeTypeFieldInterface $oldField,
        NodeTypeInterface $destinationNodeType,
    ): ?NodeTypeFieldInterface {
        $criteria = Criteria::create();
        $criteria->andWhere(Criteria::expr()->eq('name', $oldField->getName()))
            ->andWhere(Criteria::expr()->eq('type', $oldField->getType()))
            ->setMaxResults(1);
        $field = $destinationNodeType->getFields()->matching($criteria)->first();

        return $field ?: null;
    }

    /**
     * Warning, this method DOES NOT flush entityManager at the end.
     *
     * Trans-typing SHOULD be executed in one single transaction: see NodeTranstyperService, which also votes and
     * dispatches events.
     *
     * @param bool $mock deprecated since 2.8, removed in 3.0: writes then deletes a test node and translation to
     *                   check the source class; NodeTranstyperService checks it without writing anything
     *
     * @see https://www.doctrine-project.org/projects/doctrine-orm/en/latest/reference/transactions-and-concurrency.html
     */
    public function transtype(Node $node, NodeTypeInterface $destinationNodeType, bool $mock = true): Node
    {
        if ($mock) {
            trigger_deprecation('roadiz/core-bundle', '2.8.0', 'Passing $mock = true to "%s()" is deprecated and will be removed in 3.0, use "%s::transtype()" instead.', __METHOD__, NodeTranstyperService::class);
        }
        /*
         * Get an association between old fields and new fields
         * to find data that can be transferred during trans-typing.
         */
        $fieldAssociations = [];
        $oldFields = $this->nodeTypesBag->get($node->getNodeTypeName())?->getFields() ?? [];

        foreach ($oldFields as $oldField) {
            $matchingField = $this->getMatchingNodeTypeField($oldField, $destinationNodeType);
            if (null !== $matchingField) {
                $fieldAssociations[] = [
                    $oldField, // old type field
                    $matchingField, // new type field
                ];
            }
        }
        $this->logger->debug('Get matching fields');

        /** @var class-string<NodesSources> $sourceClass */
        $sourceClass = $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($destinationNodeType);

        /*
         * Testing if new nodeSource class is available
         * and cache have been cleared before actually performing
         * trans-type, not to get an orphan node.
         */
        if ($mock) {
            $this->mockTranstype($destinationNodeType);
        }

        /*
         * Perform actual trans-typing
         */
        $existingSources = $node->getNodeSources()->toArray();
        /** @var array<string, array<int, array{query: string, type: int}>> $existingRedirections */
        $existingRedirections = [];
        /** @var NodesSources $existingSource */
        foreach ($existingSources as $existingSource) {
            $existingRedirections[$existingSource->getTranslation()->getLocale()] = array_map(
                fn (Redirection $redirection) => [
                    'query' => $redirection->getQuery(),
                    'type' => $redirection->getType(),
                ],
                $existingSource->getRedirections()->toArray()
            );
        }

        /*
         * Documents usages are read before the old sources are removed: they are cloned to keep their position,
         * hotspot and crop alignment.
         */
        /** @var array<string, list<NodesSourcesDocuments>> $existingDocuments */
        $existingDocuments = [];
        foreach ($existingSources as $existingSource) {
            $existingDocuments[$existingSource->getTranslation()->getLocale()] = array_values(array_map(
                fn (NodesSourcesDocuments $usage) => clone $usage,
                $existingSource->getDocumentsByFields()->toArray()
            ));
        }

        $this->removeOldSources($node, $existingSources);

        /** @var NodesSources $existingSource */
        foreach ($existingSources as $existingSource) {
            $this->doTranstypeSingleSource(
                $node,
                $existingSource,
                $existingSource->getTranslation(),
                $sourceClass,
                $fieldAssociations,
                $existingRedirections,
                $existingDocuments[$existingSource->getTranslation()->getLocale()],
                $destinationNodeType->isUnpublishable(),
            );
            $this->logger->debug('Transtyped: '.$existingSource->getTranslation()->getLocale());
        }

        $node->setNodeTypeName($destinationNodeType->getName());

        return $node;
    }

    private function removeOldSources(Node $node, array &$sources): void
    {
        /** @var NodesSources $existingSource */
        foreach ($sources as $existingSource) {
            // First plan old source deletion.
            $node->removeNodeSources($existingSource);
            $this->getManager()->remove($existingSource);
        }
        // Flush once
        $this->getManager()->flush();
        $this->logger->debug('Removed old sources');
    }

    /**
     * Warning, this method DO NOT flush entityManager at the end.
     *
     * @param class-string<NodesSources> $sourceClass
     */
    private function doTranstypeSingleSource(
        Node $node,
        NodesSources $existingSource,
        TranslationInterface $translation,
        string $sourceClass,
        array &$fieldAssociations,
        array &$existingRedirections,
        array $existingDocuments = [],
        bool $unpublishable = true,
    ): NodesSources {
        /** @var NodesSources $source */
        $source = new $sourceClass($node, $translation);
        $source = $source->withNodesSources($existingSource);
        if (!$unpublishable) {
            $source->setUnpublishedAt(null);
        }
        $this->getManager()->persist($source);

        foreach ($fieldAssociations as $fields) {
            /** @var NodeTypeField $oldField */
            $oldField = $fields[0];
            /** @var NodeTypeField $matchingField */
            $matchingField = $fields[1];

            if (!$oldField->isVirtual()) {
                /*
                 * Copy simple data from source to another
                 */
                $setter = $oldField->getSetterName();
                $getter = $oldField->getGetterName();
                $source->$setter($existingSource->$getter());
            } elseif ($oldField->isDocuments()) {
                /*
                 * Copy documents, with their position, hotspot and crop alignment.
                 */
                /** @var NodesSourcesDocuments $usage */
                foreach ($existingDocuments as $usage) {
                    if ($usage->getFieldName() !== $oldField->getName()) {
                        continue;
                    }
                    $usage->setNodeSource($source);
                    $usage->setFieldName($matchingField->getName());
                    $this->getManager()->persist($usage);
                    $source->getDocumentsByFields()->add($usage);
                }
            }
        }
        $this->logger->debug('Fill existing data');

        /*
         * Recreate url-aliases too.
         */
        /** @var UrlAlias $urlAlias */
        foreach ($existingSource->getUrlAliases() as $urlAlias) {
            $newUrlAlias = new UrlAlias();
            $newUrlAlias->setNodeSource($source);
            $this->getManager()->persist($newUrlAlias);
            $newUrlAlias->setAlias($urlAlias->getAlias());
            $source->addUrlAlias($newUrlAlias);
        }
        $this->logger->debug('Recreate aliases');

        /*
         * Recreate redirections too.
         */
        /** @var array{query: string, type: int} $redirectionData */
        foreach ($existingRedirections[$translation->getLocale()] as $redirectionData) {
            $newRedirection = new Redirection();
            $this->getManager()->persist($newRedirection);
            $newRedirection->setRedirectNodeSource($source);
            $newRedirection->setQuery($redirectionData['query']);
            $newRedirection->setType($redirectionData['type']);
        }
        $this->logger->debug('Recreate aliases');

        return $source;
    }

    /**
     * Warning, this method flushes entityManager.
     *
     * @throws \InvalidArgumentException if mock fails due to Source class not existing
     */
    private function mockTranstype(NodeTypeInterface $nodeType): void
    {
        $sourceClass = $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType);
        if (!class_exists($sourceClass)) {
            throw new \InvalidArgumentException($sourceClass.' node-source class does not exist.');
        }
        $uniqueId = uniqid();
        /*
         * Testing if new nodeSource class is available
         * and cache have been cleared before actually performing
         * transtype, not to get an orphan node.
         */
        $node = new Node();
        $node->setNodeTypeName($nodeType->getName());
        $node->setNodeName('testing_before_transtype'.$uniqueId);
        $this->getManager()->persist($node);

        $translation = new Translation();
        $translation->setAvailable(true);
        $translation->setLocale(\mb_substr($uniqueId, 0, 10));
        $translation->setName('test'.$uniqueId);
        $this->getManager()->persist($translation);

        /** @var NodesSources $testSource */
        $testSource = new $sourceClass($node, $translation);
        $testSource->setTitle('testing_before_transtype'.$uniqueId);
        $this->getManager()->persist($testSource);
        $this->getManager()->flush();

        // then remove it if OK
        $this->getManager()->remove($testSource);
        $this->getManager()->remove($node);
        $this->getManager()->remove($translation);
        $this->getManager()->flush();
    }
}
