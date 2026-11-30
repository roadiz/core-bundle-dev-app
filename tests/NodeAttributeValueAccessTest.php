<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\AttributeValueTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Deleting or resetting a node attribute value from the back-office only works
 * on attribute values that belong to the node of the URL, and reordering an attribute value
 * only accepts a reference value of the same node.
 */
final class NodeAttributeValueAccessTest extends WebTestCase
{
    private const ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODE_ATTRIBUTES'];

    /**
     * Removal order: users reference nodes and roles; removing an attribute removes its values.
     */
    private const CLEANUP = [User::class, Attribute::class, Node::class, Role::class];

    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        foreach (self::CLEANUP as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (self::CLEANUP as $class) {
            $ids = array_diff($this->ids($class), $this->existingIds[$class]);
            // Children were created after their parent: remove them first.
            rsort($ids);
            foreach ($ids as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actionProvider(): iterable
    {
        yield 'delete' => ['delete'];
        yield 'reset' => ['reset'];
    }

    /**
     * @dataProvider actionProvider
     */
    public function testAttributeValueOfAnotherNodeIsNotFound(string $action): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $foreignValue = $this->createAttributeValue($this->createNode());
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('GET', $this->url($inside, $foreignValue, $action));

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @dataProvider actionProvider
     */
    public function testChrootedUserCanEditAttributeValueInsideChroot(string $action): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $value = $this->createAttributeValue($inside);
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('GET', $this->url($inside, $value, $action));

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function positionReferenceProvider(): iterable
    {
        yield 'after' => ['afterAttributeValueId'];
        yield 'before' => ['beforeAttributeValueId'];
    }

    /**
     * @dataProvider positionReferenceProvider
     */
    public function testPositionReferenceOfAnotherNodeIsRejected(string $reference): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $value = $this->createAttributeValue($this->createNode($chroot));
        $foreignValue = $this->createAttributeValue($this->createNode());
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('POST', '/rz-admin/ajax/attribute-values/edit/' . $value->getId(), [
            '_action' => 'updatePosition',
            $reference => $foreignValue->getId(),
        ]);

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * @dataProvider positionReferenceProvider
     */
    public function testPositionReferenceOfSameNodeIsAccepted(string $reference): void
    {
        $client = self::createClient();
        $chroot = $this->createNode();
        $inside = $this->createNode($chroot);
        $value = $this->createAttributeValue($inside);
        $sibling = $this->createAttributeValue($inside);
        $client->loginUser($this->createUser($chroot), 'main');

        $client->request('POST', '/rz-admin/ajax/attribute-values/edit/' . $value->getId(), [
            '_action' => 'updatePosition',
            $reference => $sibling->getId(),
        ]);

        self::assertResponseStatusCodeSame(206);
    }

    private function url(Node $node, AttributeValue $attributeValue, string $action): string
    {
        return sprintf(
            '/rz-admin/nodes/edit/%d/source/%d/attributes/%d/%s',
            $node->getId(),
            $this->translation()->getId(),
            $attributeValue->getId(),
            $action
        );
    }

    private function createAttributeValue(Node $node): AttributeValue
    {
        $attribute = new Attribute();
        $attribute->setCode('attribute-value-access-' . uniqid());
        $this->em()->persist($attribute);

        $attributeValue = new AttributeValue();
        $attributeValue->setAttribute($attribute);
        $attributeValue->setAttributable($node);
        $this->em()->persist($attributeValue);

        $attributeValueTranslation = new AttributeValueTranslation();
        $attributeValueTranslation->setAttributeValue($attributeValue);
        $attributeValueTranslation->setTranslation($this->translation());
        $attributeValueTranslation->setValue('value');
        $this->em()->persist($attributeValueTranslation);
        $this->em()->flush();

        return $attributeValue;
    }

    private function createNode(?Node $parent = null): Node
    {
        $nodeType = $this->service(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);

        return $this->service(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $this->translation(), parent: $parent)
            ->getNode();
    }

    private function translation(): Translation
    {
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function createUser(Node $chroot): User
    {
        $user = new User();
        $user->setUsername('attribute-value-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (self::ROLES as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param class-string $class
     *
     * @return list<int>
     */
    private function ids(string $class): array
    {
        return array_map('intval', $this->em()->createQueryBuilder()
            ->select('e.id')->from($class, 'e')
            ->getQuery()->getSingleColumnResult());
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
