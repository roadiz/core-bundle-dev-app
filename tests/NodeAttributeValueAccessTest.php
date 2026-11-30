<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\AttributeValueTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Deleting or resetting a node attribute value from the back-office only works
 * on attribute values that belong to the node of the URL, and reordering an attribute value
 * only accepts a reference value of the same node.
 */
final class NodeAttributeValueAccessTest extends WebTestCase
{
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODE_ATTRIBUTES'];

    /**
     * @var array<int|string>
     */
    private array $attributeIds = [];

    /**
     * Other tests read every attribute value of the database: remove the ones created here.
     */
    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        foreach ($this->attributeIds as $id) {
            $attribute = $em->find(Attribute::class, $id);
            if (null !== $attribute) {
                $em->remove($attribute);
            }
        }
        $em->flush();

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
        yield 'next' => ['nextId'];
        yield 'previous' => ['prevId'];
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

        $client->jsonRequest('POST', '/rz-admin/ajax/attribute-values/edit/position', [
            'csrfToken' => $this->ajaxToken($client),
            'id' => $value->getId(),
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

        $client->jsonRequest('POST', '/rz-admin/ajax/attribute-values/edit/position', [
            'csrfToken' => $this->ajaxToken($client),
            'id' => $value->getId(),
            $reference => $sibling->getId(),
        ]);

        self::assertResponseStatusCodeSame(206);
    }

    private function ajaxToken(KernelBrowser $client): string
    {
        $client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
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
        $attribute->setCode('attribute-value-access-'.uniqid());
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
        $this->attributeIds[] = $attribute->getId();

        return $attributeValue;
    }

    private function createNode(?Node $parent = null): Node
    {
        $nodeType = self::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);

        return self::getContainer()->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $this->translation(), parent: $parent)
            ->getNode();
    }

    private function translation(): Translation
    {
        $translation = self::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function createUser(Node $chroot): User
    {
        $user = new User();
        $user->setUsername('attribute-value-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(self::ROLES);
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
