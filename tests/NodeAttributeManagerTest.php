<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeTranslation;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\AttributeValueTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Node\AttributeValueInput;
use RZ\Roadiz\CoreBundle\Node\AttributeValuePlacement;
use RZ\Roadiz\CoreBundle\Node\NodeAttributeManager;
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;
use RZ\Roadiz\CoreBundle\Node\NodeCreator;
use RZ\Roadiz\CoreBundle\Repository\AttributeValueRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * NodeAttributeManager votes EDIT_ATTRIBUTE on the node for an explicit actor, checks without any effect, applies
 * the rules of each attribute type, refuses a node type that is not attributable and a position relative to
 * another node, and dispatches NodesSourcesUpdatedEvent after the flush, inside the transaction, only when a value
 * is edited. The back-office node attributes pages go through it, and visiting them persists nothing.
 */
final class NodeAttributeManagerTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODE_ATTRIBUTES'];

    private KernelBrowser $client;
    private string $prefix;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'nam-'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null === $entity) {
                continue;
            }
            if ($entity instanceof Node) {
                foreach ($entity->getChildren() as $child) {
                    $em->remove($child);
                }
            }
            $em->remove($entity);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $source = $this->createSource('check');
        $value = $this->createValue($source, $this->createAttribute(), 'before');
        $other = $this->createValue($source, $this->createAttribute(), null);
        $events = self::collectEvents(NodesSourcesUpdatedEvent::class);
        $actor = $this->actor(self::ROLES, readOnly: true);
        $translation = $source->getTranslation();
        $input = new AttributeValueInput('after');
        $attribute = $this->createAttribute();

        self::assertSame(
            [sprintf('attribute_values/%s/translations/%s/value', $value->getId(), $translation->getLocale()) => ['from' => 'before', 'to' => 'after']],
            $this->manager()->checkValue($actor, $value, $translation, $input)->changes
        );
        self::assertTrue($this->manager()->checkAdd($actor, $source->getNode(), $attribute)->isValid());
        self::assertTrue($this->manager()->checkReset($actor, $value, $translation)->isValid());
        self::assertTrue($this->manager()->checkRemoval($actor, $value)->isValid());
        self::assertTrue($this->manager()->checkMove($actor, $other, AttributeValuePlacement::before($value))->isValid());
        foreach ([
            fn () => $this->manager()->add($actor, $source->getNode(), $attribute),
            fn () => $this->manager()->setValue($actor, $value, $translation, $input),
            fn () => $this->manager()->reset($actor, $value, $translation),
            fn () => $this->manager()->remove($actor, $value),
            fn () => $this->manager()->move($actor, $other, AttributeValuePlacement::first()),
        ] as $write) {
            try {
                $write();
                self::fail('A read-only actor must not change node attributes.');
            } catch (ReadOnlyActorException) {
            }
        }

        self::assertCount(0, $events);
        self::assertSame(['before', null], $this->storedValues($source->getNode(), $translation));
    }

    public function testNodeIsVoted(): void
    {
        $chroot = $this->createSource('chroot');
        $inside = $this->createSource('inside', $chroot->getNode());
        $attribute = $this->createAttribute();
        $chrooted = $this->actor(self::ROLES, chroot: $chroot->getNode());

        foreach ([
            'no attributes role' => [$this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), $inside],
            'chroot itself' => [$chrooted, $chroot],
        ] as $label => [$actor, $source]) {
            try {
                $this->manager()->checkAdd($actor, $source->getNode(), $attribute);
                self::fail($label.': adding an attribute must be denied.');
            } catch (AccessDeniedException) {
            }
        }
        $chrootValue = $this->createValue($chroot, $attribute, 'chroot');
        try {
            $this->manager()->checkValue($chrooted, $chrootValue, $chroot->getTranslation(), new AttributeValueInput('x'));
            self::fail('Editing a value of the chroot itself must be denied.');
        } catch (AccessDeniedException) {
        }

        self::assertTrue($this->manager()->checkAdd($chrooted, $inside->getNode(), $attribute)->isValid());
    }

    public function testValuesFollowTheAttributeTypeRules(): void
    {
        $source = $this->createSource('rules');
        $translation = $source->getTranslation();
        $string = $this->createValue($source, $this->createAttribute(), null);
        $email = $this->createValue($source, $this->createAttribute(AttributeInterface::EMAIL_T), null);
        $enum = $this->createValue($source, $this->createAttribute(AttributeInterface::ENUM_T, ['red', 'blue'], $translation), null);
        $date = $this->createValue($source, $this->createAttribute(AttributeInterface::DATE_T), null);

        foreach ([
            'too long' => [$string, str_repeat('a', 255), false],
            'longest' => [$string, str_repeat('a', 254), true],
            'invalid email' => [$email, 'not-an-email', false],
            'email' => [$email, 'editor@example.test', true],
            'not an option' => [$enum, 'green', false],
            'option' => [$enum, 'blue', true],
            'no option' => [$enum, null, true],
            'date' => [$date, new \DateTime('2024-05-01'), true],
        ] as $label => [$value, $raw, $valid]) {
            $check = $this->manager()->checkValue(Actor::system(), $value, $translation, new AttributeValueInput($raw));
            self::assertSame($valid, $check->isValid(), $label);
            if (!$valid) {
                self::assertSame('value', $check->violations->get(0)->getPropertyPath(), $label);
            }
        }
        try {
            $this->manager()->setValue(Actor::system(), $email, $translation, new AttributeValueInput('not-an-email'));
            self::fail('An invalid email must not be saved.');
        } catch (ValidationFailedException) {
        }
        $this->manager()->setValue(Actor::system(), $enum, $translation, new AttributeValueInput('blue'));
        self::assertSame([null, null, 'blue', null], $this->storedValues($source->getNode(), $translation));
    }

    public function testDuplicatedValueTranslationsStayEditable(): void
    {
        $source = $this->createSource('duplicate');
        $translation = $source->getTranslation();
        $value = $this->createValue($source, $this->createAttribute(), 'first');
        $duplicate = (new AttributeValueTranslation())
            ->setAttributeValue($value)
            ->setTranslation($translation)
            ->setValue('second');
        $value->getAttributeValueTranslations()->add($duplicate);
        $this->em()->persist($duplicate);
        $this->em()->flush();

        self::assertTrue($this->manager()->checkValue(Actor::system(), $value, $translation, new AttributeValueInput('edited'))->isValid());
        $this->manager()->setValue(Actor::system(), $value, $translation, new AttributeValueInput('edited'));
        self::assertTrue($this->manager()->checkReset(Actor::system(), $value, $translation)->isValid());
        $this->manager()->reset(Actor::system(), $value, $translation);
    }

    public function testNotAttributableTypeAndForeignReferenceAreViolations(): void
    {
        $attribute = $this->createAttribute();
        $notAttributable = $this->createSource('block', null, 'AliasBlock');
        self::assertFalse($this->manager()->checkAdd(Actor::system(), $notAttributable->getNode(), $attribute)->isValid());
        try {
            $this->manager()->add(Actor::system(), $notAttributable->getNode(), $attribute);
            self::fail('A node type that is not attributable must not get attributes.');
        } catch (ValidationFailedException) {
        }

        $value = $this->createValue($this->createSource('own'), $attribute, null);
        $foreign = $this->createValue($this->createSource('foreign'), $attribute, null);
        foreach ([
            'other node' => AttributeValuePlacement::after($foreign),
            'itself' => AttributeValuePlacement::before($value),
        ] as $label => $placement) {
            self::assertFalse($this->manager()->checkMove(Actor::system(), $value, $placement)->isValid(), $label);
        }
        try {
            $this->manager()->move(Actor::system(), $value, AttributeValuePlacement::after($foreign));
            self::fail('A value must not be placed relatively to another node.');
        } catch (ValidationFailedException) {
        }
    }

    public function testOnlyEditingAValueDispatchesAfterFlushInsideTransaction(): void
    {
        $source = $this->createSource('events');
        $translation = $source->getTranslation();
        $connection = $this->em()->getConnection();
        $seen = [];
        static::getContainer()->get('event_dispatcher')->addListener(
            NodesSourcesUpdatedEvent::class,
            function (NodesSourcesUpdatedEvent $event) use ($connection, $source, &$seen): void {
                $seen[] = [
                    $connection->isTransactionActive(),
                    $event->getNodeSource() === $source,
                    $connection->fetchOne('SELECT value FROM attribute_value_translations WHERE translation_id = ? ORDER BY id DESC', [$source->getTranslation()->getId()]),
                ];
            }
        );

        $first = $this->manager()->add(Actor::system(), $source->getNode(), $this->createAttribute());
        $second = $this->manager()->add(Actor::system(), $source->getNode(), $this->createAttribute());
        $this->manager()->setValue(Actor::system(), $first, $translation, new AttributeValueInput('edited'));
        // Unchanged: no new event.
        $this->manager()->setValue(Actor::system(), $first, $translation, new AttributeValueInput('edited'));
        $this->manager()->move(Actor::system(), $second, AttributeValuePlacement::first());
        $this->manager()->reset(Actor::system(), $first, $translation);
        $this->manager()->remove(Actor::system(), $second);

        self::assertSame([[true, true, 'edited']], $seen);
        self::assertSame([null], $this->storedValues($source->getNode(), $translation));
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertTrue($handler->hasInfoThatContains($source->getTitle() ?? ''));
    }

    public function testMoveRenumbersTheNodeValues(): void
    {
        $source = $this->createSource('move');
        $a = $this->createValue($source, $this->createAttribute(), 'a');
        $b = $this->createValue($source, $this->createAttribute(), 'b');
        $c = $this->createValue($source, $this->createAttribute(), 'c');

        $this->manager()->move(Actor::system(), $c, AttributeValuePlacement::first());
        self::assertSame(['c', 'a', 'b'], $this->storedValues($source->getNode(), $source->getTranslation()));
        $this->manager()->move(Actor::system(), $this->reload($c), AttributeValuePlacement::after($this->reload($a)));
        self::assertSame(['a', 'c', 'b'], $this->storedValues($source->getNode(), $source->getTranslation()));
        $this->manager()->move(Actor::system(), $this->reload($a), AttributeValuePlacement::before($this->reload($b)));
        self::assertSame(['c', 'a', 'b'], $this->storedValues($source->getNode(), $source->getTranslation()));
        $this->manager()->move(Actor::system(), $this->reload($c), AttributeValuePlacement::last());
        self::assertSame(['a', 'b', 'c'], $this->storedValues($source->getNode(), $source->getTranslation()));
    }

    public function testVisitingTheAttributesPagePersistsNothing(): void
    {
        $source = $this->createSource('visit');
        $value = $this->createValue($source, $this->createAttribute(), null);
        $this->login(self::ROLES);

        $this->client->request('GET', $this->pageUrl($source));
        self::assertResponseIsSuccessful();
        $this->em()->flush();

        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM attribute_value_translations WHERE attribute_value = ?',
            [$value->getId()]
        ));
    }

    public function testBackofficeAttributesPagesGoThroughManager(): void
    {
        $source = $this->createSource('form');
        $translation = $source->getTranslation();
        $value = $this->createValue($source, $this->createAttribute(), 'initial');
        $attribute = $this->createAttribute();
        $events = self::collectEvents(NodesSourcesUpdatedEvent::class);
        $this->login(self::ROLES);
        $url = $this->pageUrl($source);
        $name = $source->getNode()->getNodeName().'_attribute_'.$value->getId();

        // A service violation is reported, nothing is saved.
        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter(sprintf('form[name="%s"]', $name))->form([
            $name.'[value]' => str_repeat('a', 255),
        ]));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $events);

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter(sprintf('form[name="%s"]', $name))->form([
            $name.'[value]' => 'edited',
        ]));
        self::assertResponseRedirects($url);
        self::assertCount(1, $events);
        self::assertSame(['edited'], $this->storedValues($source->getNode(), $translation));

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('form[name="attribute_value"]')->form([
            'attribute_value[attribute]' => (string) $attribute->getId(),
        ]));
        self::assertResponseRedirects($url);
        self::assertSame(['edited', null], $this->storedValues($source->getNode(), $translation));

        $crawler = $this->client->request('GET', sprintf('%s/%s/reset', $url, $value->getId()));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects($url);
        self::assertSame([null, null], $this->storedValues($source->getNode(), $translation));

        $crawler = $this->client->request('GET', sprintf('%s/%s/delete', $url, $value->getId()));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="form"]')->form());
        self::assertResponseRedirects($url);
        self::assertSame([null], $this->storedValues($source->getNode(), $translation));
        self::assertCount(1, $events);
    }

    /**
     * Values of the node in the translation, in position order, as stored.
     *
     * @return list<string|null>
     */
    private function storedValues(Node $node, Translation $translation): array
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertInstanceOf(Node::class, $reloaded);
        $values = static::getContainer()->get(AttributeValueRepository::class)->findByAttributable($reloaded);

        return array_values(array_map(
            fn (AttributeValue $value): ?string => $this->em()->getConnection()->fetchOne(
                'SELECT value FROM attribute_value_translations WHERE attribute_value = ? AND translation_id = ?',
                [$value->getId(), $translation->getId()]
            ) ?: null,
            $values
        ));
    }

    private function reload(AttributeValue $value): AttributeValue
    {
        $reloaded = $this->em()->find(AttributeValue::class, $value->getId());
        self::assertInstanceOf(AttributeValue::class, $reloaded);

        return $reloaded;
    }

    private function pageUrl(NodesSources $source): string
    {
        return sprintf('/rz-admin/nodes/edit/%s/source/%s/attributes', $source->getNode()->getId(), $source->getTranslation()->getId());
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false, ?Node $chroot = null): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        if (null !== $chroot) {
            $user->setChroot($chroot);
        }
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    /**
     * @param list<string>|null $options
     */
    private function createAttribute(int $type = AttributeInterface::STRING_T, ?array $options = null, ?Translation $translation = null): Attribute
    {
        $attribute = (new Attribute())->setCode($this->prefix.'_'.uniqid())->setType($type);
        $this->em()->persist($attribute);
        if (null !== $options && null !== $translation) {
            $attributeTranslation = (new AttributeTranslation())
                ->setAttribute($attribute)
                ->setTranslation($translation)
                ->setLabel($attribute->getCode())
                ->setOptions($options);
            $attribute->addAttributeTranslation($attributeTranslation);
            $this->em()->persist($attributeTranslation);
        }
        $this->em()->flush();
        $this->created[] = [Attribute::class, (int) $attribute->getId()];

        return $attribute;
    }

    private function createValue(NodesSources $source, Attribute $attribute, ?string $value): AttributeValue
    {
        $attributeValue = (new AttributeValue())->setAttribute($attribute);
        $attributeValue->setAttributable($source->getNode());
        $this->em()->persist($attributeValue);
        $source->getNode()->addAttributeValue($attributeValue);
        if (null !== $value) {
            $attributeValueTranslation = (new AttributeValueTranslation())
                ->setAttributeValue($attributeValue)
                ->setTranslation($source->getTranslation())
                ->setValue($value);
            $attributeValue->getAttributeValueTranslations()->add($attributeValueTranslation);
            $this->em()->persist($attributeValueTranslation);
        }
        $this->em()->flush();

        return $attributeValue;
    }

    private function createSource(string $suffix, ?Node $parent = null, string $type = 'Page'): NodesSources
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get($type);
        self::assertNotNull($nodeType);
        $translation = static::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);
        $source = static::getContainer()->get(NodeCreator::class)
            ->create(Actor::system(), new NodeCreationInput($nodeType, $translation, $parent, $this->prefix.' '.$suffix));
        $source->getNode()->setNodeName($this->prefix.'-'.$suffix);
        $this->em()->flush();
        if (null === $parent) {
            $this->created[] = [Node::class, (int) $source->getNode()->getId()];
        }

        return $source;
    }

    private function manager(): NodeAttributeManager
    {
        return static::getContainer()->get(NodeAttributeManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
