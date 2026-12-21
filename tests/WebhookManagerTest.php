<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\EffectsCollectorTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\WebhookRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use RZ\Roadiz\CoreBundle\Webhook\Message\WebhookMessage;
use RZ\Roadiz\CoreBundle\Webhook\WebhookInput;
use RZ\Roadiz\CoreBundle\Webhook\WebhookManager;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * WebhookManager votes WebhookVoter (and READ on a new root node) for an explicit actor, checks without any effect,
 * keeps the secret write-only, and sends a triggered webhook message after the commit only.
 */
final class WebhookManagerTest extends WebTestCase
{
    use EffectsCollectorTrait;

    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_WEBHOOKS'];

    private string $prefix;

    /** @var list<array{class-string, int|string}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'wm-'.substr(md5(uniqid('', true)), 0, 10);
        $this->transport()->reset();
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
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testActorWithoutRoleIsDenied(): void
    {
        $webhook = $this->createWebhook();
        $actor = $this->actor(['ROLE_BACKEND_USER']);
        foreach ([
            'create' => fn () => $this->manager()->checkCreate($actor, $this->input()),
            'update' => fn () => $this->manager()->checkUpdate($actor, $webhook, WebhookInput::fromWebhook($webhook)),
            'delete' => fn () => $this->manager()->checkDelete($actor, $webhook),
            'trigger' => fn () => $this->manager()->checkTrigger($actor, $webhook),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
            }
        }
    }

    public function testReadOnlyActorCanOnlyCheckWithoutEffect(): void
    {
        $webhook = $this->createWebhook();
        $actor = $this->actor(self::ROLES, readOnly: true);
        $input = $this->input('-changed');

        self::assertTrue($this->manager()->checkCreate($actor, $this->input('-new'))->isValid());
        self::assertNotSame([], $this->manager()->checkUpdate($actor, $webhook, $input)->changes);
        self::assertTrue($this->manager()->checkDelete($actor, $webhook)->isValid());
        // Checking never consumes the rate limiter nor changes the last trigger date.
        for ($i = 0; $i < 3; ++$i) {
            self::assertTrue($this->manager()->checkTrigger($actor, $webhook)->isValid());
        }
        foreach ([
            fn () => $this->manager()->create($actor, $this->input('-new')),
            fn () => $this->manager()->update($actor, $webhook, $input),
            fn () => $this->manager()->delete($actor, $webhook),
            fn () => $this->manager()->trigger($actor, $webhook),
        ] as $i => $action) {
            try {
                $action();
                self::fail($i.': a read-only actor must not write.');
            } catch (ReadOnlyActorException) {
            }
        }

        self::assertCount(0, $this->transport()->getSent());
        $this->em()->clear();
        $stored = $this->em()->find(Webhook::class, $webhook->getId());
        self::assertNotNull($stored);
        self::assertSame($webhook->getDescription(), $stored->getDescription());
        self::assertNull($stored->getLastTriggeredAt());
        self::assertNull($this->find($this->prefix.'-new'));

        // The rate limiter was not consumed by the checks.
        $this->manager()->trigger($this->actor(self::ROLES), $stored);
        self::assertCount(1, $this->transport()->getSent());
    }

    public function testSecretIsWriteOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        $input = $this->input();
        $input->secret = 'top-secret-'.$this->prefix;

        $check = $this->manager()->checkCreate($actor, $input);
        self::assertSame(['from' => false, 'to' => true], $check->changes['webhooks/new/secret']);
        self::assertStringNotContainsString('top-secret', json_encode($check->changes, JSON_THROW_ON_ERROR));
        $webhook = $this->manager()->create($actor, $input);
        $this->created[] = [Webhook::class, (string) $webhook->getId()];
        self::assertSame($input->secret, $webhook->getSecret());

        $edit = WebhookInput::fromWebhook($webhook);
        self::assertNull($edit->secret, 'never read back');
        $edit->description = $this->prefix.'-renamed';
        $check = $this->manager()->checkUpdate($actor, $webhook, $edit);
        self::assertArrayNotHasKey(sprintf('webhooks/%s/secret', $webhook->getId()), $check->changes, 'null keeps the secret');
        $this->manager()->update($actor, $webhook, $edit);
        $webhook = $this->reload($webhook);
        self::assertSame('top-secret-'.$this->prefix, $webhook->getSecret());

        $edit = WebhookInput::fromWebhook($webhook);
        $edit->secret = 'replaced-'.$this->prefix;
        self::assertSame(['from' => true, 'to' => true], $this->manager()->checkUpdate($actor, $webhook, $edit)->changes[sprintf('webhooks/%s/secret', $webhook->getId())], 'replaced');
        $this->manager()->update($actor, $webhook, $edit);
        self::assertSame('replaced-'.$this->prefix, $webhook->getSecret());
        // The same secret again is still a change: a check never tells whether a given secret equals the stored one.
        self::assertSame(['from' => true, 'to' => true], $this->manager()->checkUpdate($actor, $webhook, $edit)->changes[sprintf('webhooks/%s/secret', $webhook->getId())], 'not an oracle');

        $edit = WebhookInput::fromWebhook($webhook);
        $edit->secret = '';
        self::assertSame(['from' => true, 'to' => false], $this->manager()->checkUpdate($actor, $webhook, $edit)->changes[sprintf('webhooks/%s/secret', $webhook->getId())]);
        $this->manager()->update($actor, $webhook, $edit);
        self::assertNull($this->reload($webhook)->getSecret());
    }

    public function testInvalidValuesAreViolations(): void
    {
        $actor = $this->actor(self::ROLES);
        foreach ([
            'message type' => ['messageType', 'App\\NotAMessage'],
            'missing message type' => ['messageType', null],
            'uri' => ['uri', 'not an url'],
            'description' => ['description', ''],
            'throttle' => ['throttleSeconds', 0],
            'secret' => ['secret', str_repeat('s', 256)],
        ] as $label => [$field, $value]) {
            $input = $this->input();
            $input->{$field} = $value;
            self::assertFalse($this->manager()->checkCreate($actor, $input)->isValid(), $label);
            try {
                $this->manager()->create($actor, $input);
                self::fail($label.' must be refused.');
            } catch (ValidationFailedException) {
            }
        }
        self::assertNull($this->find($this->prefix));
    }

    public function testNewRootNodeMustBeReadable(): void
    {
        $node = $this->createNode();
        $input = $this->input();
        $input->rootNode = $node;
        try {
            $this->manager()->checkCreate($this->actor(self::ROLES), $input);
            self::fail('Setting an unreadable root node must be denied.');
        } catch (AccessDeniedException) {
        }
        self::assertTrue($this->manager()->checkCreate($this->actor([...self::ROLES, 'ROLE_ACCESS_NODES']), $input)->isValid());

        // An unchanged root node is not voted again.
        $webhook = $this->createWebhook();
        $webhook->setRootNode($node);
        $this->em()->flush();
        $edit = WebhookInput::fromWebhook($webhook);
        $edit->description = $this->prefix.'-kept-root';
        self::assertTrue($this->manager()->checkUpdate($this->actor(self::ROLES), $webhook, $edit)->isValid());
    }

    public function testTriggerSendsTheMessageAfterTheCommit(): void
    {
        $webhook = $this->createWebhook();
        $actor = $this->actor(self::ROLES);

        static::getContainer()->get(TransactionRunner::class)->run(function () use ($actor, $webhook): void {
            $this->manager()->trigger($actor, $webhook);
            self::assertCount(0, $this->transport()->getSent(), 'Not before the commit.');
        });
        self::assertCount(1, $this->transport()->getSent());
        self::assertInstanceOf(WebhookMessage::class, $this->transport()->getSent()[0]->getMessage());
        self::assertNotNull($webhook->getLastTriggeredAt());

        // Too early: the throttle delay since the last trigger is a violation.
        self::assertFalse($this->manager()->checkTrigger($actor, $webhook)->isValid());
        try {
            $this->manager()->trigger($actor, $webhook);
            self::fail('A webhook must not be triggered before its throttle delay.');
        } catch (ValidationFailedException) {
        }

        // Refused by the rate limiter: a violation too, without closing the entity manager.
        $webhook->setLastTriggeredAt(null);
        $this->em()->flush();
        try {
            $this->manager()->trigger($actor, $webhook);
            self::fail('The rate limiter must refuse a second trigger right away.');
        } catch (ValidationFailedException $exception) {
            self::assertSame('webhook.too_many_triggered_in_period', $exception->getViolations()[0]?->getMessageTemplate());
        }
        self::assertTrue($this->em()->isOpen());
        self::assertCount(1, $this->transport()->getSent());
    }

    public function testDeleteAndFindAutomatic(): void
    {
        $actor = $this->actor(self::ROLES);
        $manual = $this->createWebhook();
        $input = $this->input('-auto');
        $input->automatic = true;
        $automatic = $this->manager()->create($actor, $input);
        $this->created[] = [Webhook::class, (string) $automatic->getId()];

        $ids = array_map(fn (Webhook $webhook) => (string) $webhook->getId(), static::getContainer()->get(WebhookRepository::class)->findAutomatic());
        self::assertContains((string) $automatic->getId(), $ids);
        self::assertNotContains((string) $manual->getId(), $ids);

        $id = $automatic->getId();
        $this->manager()->delete($actor, $automatic);
        $this->em()->clear();
        self::assertNull($this->em()->find(Webhook::class, $id));
    }

    private function input(string $suffix = ''): WebhookInput
    {
        return new WebhookInput(
            messageType: GenericJsonPostMessageInterface::class,
            description: $this->prefix.$suffix,
            uri: 'https://webhook.invalid/hook',
        );
    }

    private function createWebhook(): Webhook
    {
        $webhook = $this->manager()->create(Actor::system(), $this->input('-'.uniqid()));
        $this->created[] = [Webhook::class, (string) $webhook->getId()];

        return $webhook;
    }

    private function createNode(): Node
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertNotNull($translation);
        $node = static::getContainer()->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation)
            ->getNode();
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $node->getId()];

        return $node;
    }

    private function find(string $description): ?Webhook
    {
        $this->em()->clear();

        return $this->em()->getRepository(Webhook::class)->findOneBy(['description' => $description]);
    }

    private function reload(Webhook $webhook): Webhook
    {
        $this->em()->clear();
        $stored = $this->em()->find(Webhook::class, $webhook->getId());
        self::assertNotNull($stored);

        return $stored;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function manager(): WebhookManager
    {
        return static::getContainer()->get(WebhookManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
