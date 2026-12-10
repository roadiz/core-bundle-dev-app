<?php

declare(strict_types=1);

namespace App\Tests;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Inbox\InboxRaise;
use RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures\GroupInboxProducer;
use RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures\WebhookInboxProducer;
use RZ\Roadiz\ApiBundle\Tests\Inbox\InboxKernel;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * InboxManager (raise, resolve, reopen window, removeForSource, marking), the unique open entry,
 * the inbox:purge command and the inbox schema.
 */
final class InboxManagerTest extends KernelTestCase
{
    use PersonaClientTrait;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return InboxKernel::class;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->connection()->executeStatement('DELETE FROM api_inbox_entries');
    }

    public function testRaiseUpdatesThenReopensWithinTheWindow(): void
    {
        $user = self::persona(Persona::EDITOR);
        $group = $this->createGroup();

        self::assertSame(InboxRaise::CREATED, $this->manager()->raise($user, GroupInboxProducer::TYPE, $group, 2, InboxPriority::HIGH));
        self::assertSame(InboxRaise::UPDATED, $this->manager()->raise($user, GroupInboxProducer::TYPE, $group, 5, InboxPriority::LOW));
        self::assertSame([['count' => 5, 'priority' => 'high', 'is_open' => 1]], $this->entries($group));

        self::assertTrue($this->manager()->resolve($user, GroupInboxProducer::TYPE, $group));
        self::assertFalse($this->manager()->resolve($user, GroupInboxProducer::TYPE, $group));
        $entry = $this->entityManager()->getRepository(InboxEntry::class)->findOneBy(['user' => $user]);
        self::assertNotNull($entry);
        $this->manager()->archive($this->actor($user), $entry);
        // Raised again within the window: same entry, priority copied again, back from the archive.
        self::assertSame(InboxRaise::REOPENED, $this->manager()->raise($user, GroupInboxProducer::TYPE, $group, 1, InboxPriority::LOW));
        self::assertSame([['count' => 1, 'priority' => 'low', 'is_open' => 1]], $this->entries($group));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_inbox_entries WHERE archived_at IS NOT NULL'));

        // Resolved before the window: a new episode.
        $this->manager()->resolve($user, GroupInboxProducer::TYPE, $group);
        $this->connection()->executeStatement('UPDATE api_inbox_entries SET resolved_at = ?', [(new \DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s')]);
        self::assertSame(InboxRaise::CREATED, $this->manager()->raise($user, GroupInboxProducer::TYPE, $group));
        self::assertCount(2, $this->entries($group));
    }

    public function testRaiseRefusesUndeclaredTypeAndForeignSource(): void
    {
        $user = self::persona(Persona::EDITOR);

        foreach ([
            fn () => $this->manager()->raise($user, 'unknown', $this->createGroup()),
            fn () => $this->manager()->raise($user, GroupInboxProducer::TYPE, $user),
            fn () => $this->manager()->raise($user, GroupInboxProducer::TYPE, (new Group())->setName('not persisted')),
            // A UUID source could not be matched by the orphan purge.
            fn () => $this->manager()->raise($user, WebhookInboxProducer::TYPE, (new Webhook())->setId(Uuid::v7())),
        ] as $raise) {
            try {
                $raise();
                self::fail('An invalid source must be refused.');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_inbox_entries'));
    }

    public function testAtMostOneOpenEntryPerUserTypeAndSource(): void
    {
        $user = self::persona(Persona::EDITOR);
        $insert = fn (?int $open) => $this->connection()->insert('api_inbox_entries', [
            'user_id' => $user->getId(),
            'type' => GroupInboxProducer::TYPE,
            'source_class' => Group::class,
            'source_id' => '1',
            'priority' => 'normal',
            'is_open' => $open,
            'raised_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        // Several resolved entries (NULL) and one open entry.
        $insert(null);
        $insert(null);
        $insert(1);
        $this->expectException(UniqueConstraintViolationException::class);
        $insert(1);
    }

    public function testRemoveForSourceDeletesEntriesOfEveryUser(): void
    {
        $group = $this->createGroup();
        $other = $this->createGroup();
        $this->manager()->raise(self::persona(Persona::EDITOR), GroupInboxProducer::TYPE, $group);
        $this->manager()->raise(self::persona(Persona::PUBLISHER), GroupInboxProducer::TYPE, $group);
        $this->manager()->raise(self::persona(Persona::EDITOR), GroupInboxProducer::TYPE, $other);

        self::assertSame(2, $this->manager()->removeForSource(GroupInboxProducer::TYPE, $group));
        self::assertSame([], $this->entries($group));
        self::assertCount(1, $this->entries($other));
    }

    public function testMarkingIsRefusedToReadOnlyActorsAndOtherUsers(): void
    {
        $editor = self::persona(Persona::EDITOR);
        $this->manager()->raise($editor, GroupInboxProducer::TYPE, $this->createGroup());
        $entry = $this->entityManager()->getRepository(InboxEntry::class)->findOneBy(['user' => $editor]);
        self::assertNotNull($entry);

        try {
            $this->manager()->markRead($this->actor($editor, true), $entry);
            self::fail('A read-only actor cannot mark an entry.');
        } catch (ReadOnlyActorException) {
        }
        try {
            $this->manager()->archive($this->actor(self::persona(Persona::PUBLISHER)), $entry);
            self::fail('Another user cannot mark the entry.');
        } catch (AccessDeniedException) {
        }
        try {
            $this->manager()->readAll($this->actor(self::persona(Persona::PUBLISHER)), $editor);
            self::fail('Another user cannot mark the inbox.');
        } catch (AccessDeniedException) {
        }
        self::assertNull($this->connection()->fetchOne('SELECT read_at FROM api_inbox_entries'));
        self::assertNull($this->connection()->fetchOne('SELECT archived_at FROM api_inbox_entries'));

        $this->manager()->markRead($this->actor($editor), $entry);
        self::assertNotNull($this->connection()->fetchOne('SELECT read_at FROM api_inbox_entries'));
        self::assertSame(0, $this->manager()->readAll($this->actor($editor), $editor));
    }

    public function testPurgeDeletesExpiredAndOrphanEntries(): void
    {
        $user = self::persona(Persona::EDITOR);
        $kept = [$this->createGroup(), $this->createGroup(), $this->createGroup(), $this->createGroup()];
        $expired = [$this->createGroup(), $this->createGroup()];
        $orphan = $this->createGroup();
        foreach ([...$kept, ...$expired, $orphan] as $group) {
            $this->manager()->raise($user, GroupInboxProducer::TYPE, $group);
        }
        $old = (new \DateTimeImmutable('-91 days'))->format('Y-m-d H:i:s');
        $recent = (new \DateTimeImmutable('-89 days'))->format('Y-m-d H:i:s');
        $set = fn (Group $group, string $sql, array $params) => $this->connection()->executeStatement(
            'UPDATE api_inbox_entries SET '.$sql.' WHERE source_id = ?',
            [...$params, (string) $group->getId()],
        );
        // Kept: open, resolved recently, archived recently, archived long ago but still open.
        $set($kept[1], 'is_open = NULL, resolved_at = ?, archived_at = ?', [$recent, $old]);
        $set($kept[2], 'archived_at = ?', [$recent]);
        $set($kept[3], 'archived_at = ?', [$old]);
        $set($expired[0], 'is_open = NULL, resolved_at = ?', [$old]);
        $set($expired[1], 'is_open = NULL, resolved_at = ?, archived_at = ?', [$old, $recent]);
        $this->connection()->delete('usergroups', ['id' => $orphan->getId()]);
        // Source class with a UUID identifier: never compared to its text source_id, so never purged.
        $this->connection()->insert('api_inbox_entries', [
            'user_id' => $user->getId(),
            'type' => WebhookInboxProducer::TYPE,
            'source_class' => Webhook::class,
            'source_id' => Uuid::v7()->toRfc4122(),
            'priority' => 'normal',
            'is_open' => 1,
            'raised_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $tester = new CommandTester((new Application(self::$kernel))->find('inbox:purge'));
        self::assertSame(0, $tester->execute([]));

        self::assertEqualsCanonicalizing(
            array_map(fn (Group $group) => (string) $group->getId(), $kept),
            $this->connection()->fetchFirstColumn('SELECT source_id FROM api_inbox_entries WHERE source_class = ?', [Group::class]),
        );
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_inbox_entries WHERE source_class = ?', [Webhook::class]));

        // Source class no longer mapped (removed bundle): its entries can no longer be described.
        $this->connection()->executeStatement('UPDATE api_inbox_entries SET source_class = ?', ['App\Removed\Entity']);
        $tester->execute([]);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_inbox_entries'));
    }

    public function testEntriesOfADeletedUserAreDeleted(): void
    {
        $user = new User();
        $user->setUsername('inbox-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER']);
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();
        $this->manager()->raise($user, GroupInboxProducer::TYPE, $this->createGroup());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_inbox_entries'));

        $this->connection()->delete('users', ['id' => $user->getId()]);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM api_inbox_entries'));
    }

    public function testEntriesHoldNoItemData(): void
    {
        $columns = $this->connection()->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['api_inbox_entries'],
        );

        self::assertEqualsCanonicalizing([
            'id', 'user_id', 'type', 'source_class', 'source_id', 'count', 'priority', 'is_open',
            'raised_at', 'updated_at', 'resolved_at', 'read_at', 'archived_at',
        ], array_map(strtolower(...), $columns));
    }

    public function testMigrationMatchesTheMapping(): void
    {
        $entityManager = $this->entityManager();
        $sql = (new SchemaTool($entityManager))->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());

        self::assertSame([], array_values(array_filter($sql, fn (string $statement) => str_contains($statement, 'api_inbox_entries'))));
    }

    private function actor(User $user, bool $readOnly = false): Actor
    {
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, $readOnly);

        return Actor::fromToken($token);
    }

    /**
     * @return list<array{count: int|null, priority: string, is_open: int|null}>
     */
    private function entries(Group $group): array
    {
        return array_map(
            fn (array $row) => ['count' => null !== $row['count'] ? (int) $row['count'] : null, 'priority' => $row['priority'], 'is_open' => null !== $row['is_open'] ? (int) $row['is_open'] : null],
            $this->connection()->fetchAllAssociative('SELECT count, priority, is_open FROM api_inbox_entries WHERE source_id = ? ORDER BY id', [(string) $group->getId()]),
        );
    }

    private function createGroup(): Group
    {
        $group = new Group();
        $group->setName('inbox-'.uniqid('', true));
        $this->entityManager()->persist($group);
        $this->entityManager()->flush();

        return $group;
    }

    private function manager(): InboxManager
    {
        return self::getContainer()->get(InboxManager::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }

    private function connection(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }
}
