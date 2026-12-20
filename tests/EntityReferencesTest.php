<?php

declare(strict_types=1);

namespace App\Tests;

use App\GeneratedEntity\NSArticle;
use App\Story\PersonaStory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Reference\CoreEntityReferenceProvider;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceProviderInterface;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceQueries;
use RZ\Roadiz\CoreBundle\Reference\EntityReferences;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Declared references (EntityReferenceProviderInterface): checked against Doctrine metadata,
 * aggregated, matched by target class, and queried by EntityReferenceQueries.
 */
final class EntityReferencesTest extends KernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testCoreReferencesAreDeclared(): void
    {
        self::assertEquals([
            new EntityReference(NodesSourcesDocuments::class, 'document', Document::class),
            new EntityReference(TagTranslationDocuments::class, 'document', Document::class),
            new EntityReference(AttributeDocuments::class, 'document', Document::class),
            new EntityReference(CustomFormFieldAttribute::class, 'documents', Document::class),
            new EntityReference(NodesTags::class, 'tag', Tag::class),
            new EntityReference(NodesToNodes::class, 'nodeB', Node::class),
            new EntityReference(User::class, 'chroot', Node::class),
            new EntityReference(Webhook::class, 'rootNode', Node::class),
            new EntityReference(Redirection::class, 'redirectNodeSource', \RZ\Roadiz\CoreBundle\Entity\NodesSources::class),
            new EntityReference(NodesCustomForms::class, 'customForm', CustomForm::class),
        ], self::getContainer()->get(EntityReferences::class)->all());
    }

    public function testProvidersAreAggregatedWithoutDuplicates(): void
    {
        $references = $this->references(
            new CoreEntityReferenceProvider(),
            self::provider([NodesSourcesDocuments::class => 'document', Folder::class => ['documents']]),
        );

        self::assertEquals([
            new EntityReference(NodesSourcesDocuments::class, 'document', Document::class),
            new EntityReference(TagTranslationDocuments::class, 'document', Document::class),
            new EntityReference(AttributeDocuments::class, 'document', Document::class),
            new EntityReference(CustomFormFieldAttribute::class, 'documents', Document::class),
            new EntityReference(Folder::class, 'documents', Document::class),
        ], $references->forTarget(Document::class));
    }

    /**
     * A reference to a parent class or an interface references its subclasses, and a reference
     * to a subclass is a reference to entities of the parent class.
     */
    public function testTargetsMatchSubclassesAndInterfaces(): void
    {
        $references = self::getContainer()->get(EntityReferences::class);
        $sources = fn (string $class) => array_map(fn (EntityReference $reference) => $reference->source, $references->forTarget($class));

        // Redirection::$redirectNodeSource targets NodesSources, the parent of generated node-sources.
        self::assertSame([Redirection::class], $sources(NSArticle::class));
        // References to Document are references to entities implementing DocumentInterface.
        self::assertSame([NodesSourcesDocuments::class, TagTranslationDocuments::class, AttributeDocuments::class, CustomFormFieldAttribute::class], $sources(DocumentInterface::class));
        self::assertSame([NodesTags::class], $sources(Tag::class));
        self::assertSame([], $sources(Folder::class));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidDeclarationProvider(): iterable
    {
        yield 'unknown class' => [['App\\Missing\\Entity' => 'document'], '"App\\Missing\\Entity", which is not a Doctrine entity.'];
        yield 'not an entity' => [[\stdClass::class => 'document'], '"stdClass", which is not a Doctrine entity.'];
        yield 'not an association' => [[Folder::class => 'folderName'], Folder::class.'::$folderName", which is not an association.'];
    }

    /**
     * @dataProvider invalidDeclarationProvider
     *
     * @param array<string, string> $declaration
     */
    public function testInvalidDeclarationIsRejected(array $declaration, string $message): void
    {
        $provider = self::provider($declaration);

        try {
            $this->references($provider)->all();
            self::fail('An invalid declaration must be rejected.');
        } catch (\LogicException $exception) {
            self::assertStringStartsWith($provider::class.' declares an entity reference on ', $exception->getMessage());
            self::assertStringEndsWith($message, $exception->getMessage());
        }
    }

    public function testReferrersAreCountedBySourceClass(): void
    {
        $connection = $this->em()->getConnection();
        $chroot = (int) $connection->fetchOne('SELECT id FROM nodes WHERE node_name = ?', [PersonaStory::CHROOT_NODE_NAME]);
        $tag = (int) $connection->fetchOne("SELECT id FROM tags WHERE tag_name = 'backend'");
        $queries = self::getContainer()->get(EntityReferenceQueries::class);

        self::assertSame([$chroot => array_filter([
            NodesToNodes::class => (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_to_nodes WHERE node_b_id = ?', [$chroot]),
            User::class => (int) $connection->fetchOne('SELECT COUNT(*) FROM users WHERE chroot_id = ?', [$chroot]),
        ])], $queries->countReferrers(Node::class, [$chroot, \PHP_INT_MAX]));
        self::assertSame(
            [$tag => [NodesTags::class => (int) $connection->fetchOne('SELECT COUNT(*) FROM nodes_tags WHERE tag_id = ?', [$tag])]],
            $queries->countReferrers(Tag::class, [$tag]),
        );
    }

    public function testUnusedConditionWorksForAnyTarget(): void
    {
        $em = $this->em();
        $em->getConnection()->beginTransaction();
        try {
            $unusedTag = (new Tag())->setTagName('unused-'.uniqid());
            $em->persist($unusedTag);
            $em->flush();
            $unused = $em->createQueryBuilder()
                ->select('t.id')
                ->from(Tag::class, 't')
                ->andWhere(self::getContainer()->get(EntityReferenceQueries::class)->unusedCondition('t', Tag::class))
                ->getQuery()
                ->getSingleColumnResult();

            self::assertContains($unusedTag->getId(), $unused);
            self::assertNotContains((int) $em->getConnection()->fetchOne("SELECT id FROM tags WHERE tag_name = 'backend'"), $unused);
        } finally {
            $em->getConnection()->rollBack();
        }
    }

    private function references(EntityReferenceProviderInterface ...$providers): EntityReferences
    {
        return new EntityReferences($providers, self::getContainer()->get(ManagerRegistry::class));
    }

    /**
     * @param array<string, string|list<string>> $declaration
     */
    private static function provider(array $declaration): EntityReferenceProviderInterface
    {
        return new class($declaration) implements EntityReferenceProviderInterface {
            /**
             * @param array<string, string|list<string>> $declaration
             */
            public function __construct(private readonly array $declaration)
            {
            }

            #[\Override]
            public function getEntityReferences(): iterable
            {
                return $this->declaration;
            }
        };
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
