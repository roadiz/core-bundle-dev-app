<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty as Property;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorInput;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * NodeTypeDecoratorManager votes NodeTypeDecoratorVoter for an explicit actor, checks without any effect, and
 * validates the path and the value as the back-office form, a stored one only when it changes.
 */
final class NodeTypeDecoratorManagerTest extends KernelTestCase
{
    private int $maxId = 0;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->maxId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM node_type_decorators');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM node_type_decorators WHERE id > ?', [$this->maxId]);

        parent::tearDown();
    }

    public function testActorWithoutRoleIsDenied(): void
    {
        $decorator = $this->store(new NodeTypeDecorator('Page.', Property::NODE_TYPE_COLOR, '#ff0000'));
        $actor = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES_SETTING']);
        $denied = 0;
        foreach ([
            'create' => fn () => $this->manager()->checkCreate($actor, new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_DESCRIPTION)),
            'update' => fn () => $this->manager()->checkUpdate($actor, $decorator, NodeTypeDecoratorInput::fromNodeTypeDecorator($decorator)),
            'delete' => fn () => $this->manager()->checkDelete($actor, $decorator),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
                ++$denied;
            }
        }
        self::assertSame(3, $denied);
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $decorator = $this->store(new NodeTypeDecorator('Page.', Property::NODE_TYPE_COLOR, '#ff0000'));
        $actor = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODETYPES'], readOnly: true);
        $new = new NodeTypeDecoratorInput('Page.content', Property::NODE_TYPE_FIELD_VISIBLE, false);
        $changed = new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_COLOR, '#00ff00');

        self::assertSame([
            'node_type_decorators/new/path' => ['from' => null, 'to' => 'Page.content'],
            'node_type_decorators/new/property' => ['from' => null, 'to' => 'field_visible'],
            'node_type_decorators/new/value' => ['from' => null, 'to' => false],
        ], $this->manager()->checkCreate($actor, $new)->changes);
        self::assertSame(
            ['node_type_decorators/'.$decorator->getId().'/value' => ['from' => '#ff0000', 'to' => '#00ff00']],
            $this->manager()->checkUpdate($actor, $decorator, $changed)->changes,
        );
        self::assertTrue($this->manager()->checkDelete($actor, $decorator)->isValid());
        foreach ([
            fn () => $this->manager()->create($actor, $new),
            fn () => $this->manager()->update($actor, $decorator, $changed),
            fn () => $this->manager()->delete($actor, $decorator),
        ] as $i => $write) {
            try {
                $write();
                self::fail($i.': a read-only actor must not write.');
            } catch (ReadOnlyActorException) {
            }
        }
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM node_type_decorators WHERE id > ?', [$this->maxId]));
    }

    public function testInvalidValuesAreViolations(): void
    {
        $this->store(new NodeTypeDecorator('Page.', Property::NODE_TYPE_DISPLAY_NAME, 'Used'));
        $actor = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODETYPES']);
        foreach ([
            'no dot' => [new NodeTypeDecoratorInput('Page', Property::NODE_TYPE_COLOR), ['path']],
            'unknown node-type' => [new NodeTypeDecoratorInput('NotANodeType.', Property::NODE_TYPE_COLOR), ['path']],
            'node-type class' => [new NodeTypeDecoratorInput('App\GeneratedEntity\NSPage.', Property::NODE_TYPE_COLOR), ['path']],
            'unknown field' => [new NodeTypeDecoratorInput('Page.notAField', Property::NODE_TYPE_FIELD_LABEL), ['path']],
            'field property without field' => [new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_FIELD_LABEL), ['property']],
            'node-type property on a field' => [new NodeTypeDecoratorInput('Page.content', Property::NODE_TYPE_COLOR), ['property']],
            'used path and property' => [new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_DISPLAY_NAME, 'Other'), ['path']],
            'text integer' => [new NodeTypeDecoratorInput('Page.content', Property::NODE_TYPE_FIELD_MAX_LENGTH, '12'), ['value']],
            'null boolean' => [new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_HIGHLIGHTED), ['value']],
            'named colour' => [new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_COLOR, 'red'), ['value']],
            'long text' => [new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_DESCRIPTION, str_repeat('a', 256)), ['value']],
            'boolean text' => [new NodeTypeDecoratorInput('Page.content', Property::NODE_TYPE_FIELD_LABEL, true), ['value']],
        ] as $label => [$input, $paths]) {
            $violations = $this->manager()->checkCreate($actor, $input)->violations;
            $found = [];
            foreach ($violations as $violation) {
                $found[] = $violation->getPropertyPath();
            }
            self::assertSame($paths, $found, $label);
        }
        foreach ([
            new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_COLOR, '#A0b1C2'),
            new NodeTypeDecoratorInput('Page.', Property::NODE_TYPE_COLOR),
            new NodeTypeDecoratorInput('Page.content', Property::NODE_TYPE_FIELD_MIN_LENGTH, -1),
            new NodeTypeDecoratorInput('Page.content', Property::NODE_TYPE_FIELD_UNIVERSAL, true),
        ] as $input) {
            self::assertTrue($this->manager()->checkCreate($actor, $input)->isValid(), $input->property->value);
        }
    }

    /**
     * A decorator stored with a path or a value the manager refuses (its node-type removed, an older back-office) can
     * still be changed: its path is only checked when it changes, its value when it or the property changes.
     */
    public function testStoredValuesAreOnlyCheckedWhenChanged(): void
    {
        $decorator = $this->store(new NodeTypeDecorator('RemovedType.title', Property::NODE_TYPE_FIELD_MAX_LENGTH, 'abc'));
        $actor = $this->actor(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODETYPES']);
        $unchanged = NodeTypeDecoratorInput::fromNodeTypeDecorator($decorator);

        self::assertTrue($this->manager()->checkUpdate($actor, $decorator, $unchanged)->isValid());
        self::assertTrue($this->manager()->checkUpdate($actor, $decorator, new NodeTypeDecoratorInput($decorator->getPath(), $decorator->getProperty(), 3))->isValid());
        $result = $this->manager()->checkUpdate($actor, $decorator, new NodeTypeDecoratorInput($decorator->getPath(), Property::NODE_TYPE_FIELD_VISIBLE, 'abc'));
        self::assertSame('value', $result->violations->get(0)->getPropertyPath());
        $result = $this->manager()->checkUpdate($actor, $decorator, new NodeTypeDecoratorInput('RemovedType.other', $decorator->getProperty(), 0));
        self::assertSame('path', $result->violations->get(0)->getPropertyPath());

        $updated = $this->manager()->update($actor, $decorator, new NodeTypeDecoratorInput($decorator->getPath(), $decorator->getProperty(), 3));
        self::assertSame(3, $updated->getValue());
        $this->manager()->delete($actor, $updated);
        self::assertFalse($this->em()->getConnection()->fetchOne('SELECT id FROM node_type_decorators WHERE path = ?', ['RemovedType.title']));
    }

    private function store(NodeTypeDecorator $decorator): NodeTypeDecorator
    {
        $this->em()->persist($decorator);
        $this->em()->flush();

        return $decorator;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername('ntdm-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): NodeTypeDecoratorManager
    {
        return static::getContainer()->get(NodeTypeDecoratorManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
