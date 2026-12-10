<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Tests\Inbox\Fixtures\GroupInboxProducer;
use RZ\Roadiz\ApiBundle\Tests\Inbox\InboxKernel;
use RZ\Roadiz\CoreBundle\Entity\Group;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/api/admin/me/inbox`: a user only sees and marks their own entries (404 otherwise), entries
 * hidden by their producer are absent, read-only tokens cannot mark, `me.inbox.unread`.
 */
final class MeInboxTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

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

    public function testUsersOnlySeeAndMarkTheirOwnEntries(): void
    {
        $group = $this->createGroup('inbox-shared-');
        $editorEntry = $this->raise(Persona::EDITOR, $group);
        $publisherEntry = $this->raise(Persona::PUBLISHER, $group);
        $editor = self::personaApiToken(Persona::EDITOR)['secret'];
        $publisher = self::personaApiToken(Persona::PUBLISHER)['secret'];
        $client = self::createClient();

        $collection = $client->request('GET', '/api/admin/me/inbox', ['auth_bearer' => $editor])->toArray();
        self::assertSame([$editorEntry], array_column($collection['hydra:member'] ?? $collection['member'], 'id'));
        $collection = $client->request('GET', '/api/admin/me/inbox', ['auth_bearer' => $publisher])->toArray();
        self::assertSame([$publisherEntry], array_column($collection['hydra:member'] ?? $collection['member'], 'id'));

        $client->request('GET', '/api/admin/me/inbox/'.$publisherEntry, ['auth_bearer' => $editor]);
        self::assertResponseStatusCodeSame(404);
        foreach (['read', 'unread', 'archive'] as $action) {
            $client->request('POST', '/api/admin/me/inbox/'.$publisherEntry.'/'.$action, ['auth_bearer' => $editor]);
            self::assertResponseStatusCodeSame(404);
        }
        $client->request('POST', '/api/admin/me/inbox/read-all', ['auth_bearer' => $editor]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->entryColumn($publisherEntry, 'read_at'));
        self::assertNull($this->entryColumn($publisherEntry, 'archived_at'));
        self::assertNotNull($this->entryColumn($editorEntry, 'read_at'));

        $item = $client->request('GET', '/api/admin/me/inbox/'.$editorEntry, ['auth_bearer' => $editor])->toArray();
        self::assertSame([
            '@context', '@id', '@type', 'id', 'type', 'sourceId', 'label', 'href', 'count', 'priority',
            'raisedAt', 'updatedAt', 'resolvedAt', 'readAt', 'archivedAt',
        ], array_keys($item));
        self::assertSame(GroupInboxProducer::TYPE, $item['type']);
        self::assertSame((string) $group->getId(), $item['sourceId']);
        self::assertSame($group->getName(), $item['label']);
        self::assertSame(3, $item['count']);
    }

    public function testMarkingAndFilters(): void
    {
        $high = $this->raise(Persona::EDITOR, $this->createGroup('inbox-high-'), InboxPriority::HIGH);
        $low = $this->raise(Persona::EDITOR, $this->createGroup('inbox-low-'), InboxPriority::LOW);
        $resolvedGroup = $this->createGroup('inbox-resolved-');
        $resolved = $this->raise(Persona::EDITOR, $resolvedGroup);
        $this->inboxManager()->resolve(self::persona(Persona::EDITOR), GroupInboxProducer::TYPE, $resolvedGroup);
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();
        $ids = fn (string $query) => array_column(
            ($response = $client->request('GET', '/api/admin/me/inbox'.$query, ['auth_bearer' => $secret])->toArray())['hydra:member'] ?? $response['member'],
            'id',
        );

        // Unread entries no producer declares (removed producer, or a type with another source class): not counted.
        foreach (['removed_type' => Group::class, GroupInboxProducer::TYPE => 'App\\Removed\\Entity'] as $type => $sourceClass) {
            $this->connection()->insert('api_inbox_entries', [
                'user_id' => self::persona(Persona::EDITOR)->getId(),
                'type' => $type,
                'source_class' => $sourceClass,
                'source_id' => (string) $resolvedGroup->getId(),
                'priority' => 'normal',
                'is_open' => 1,
                'raised_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ]);
        }

        self::assertSame(3, $client->request('GET', '/api/admin/me', ['auth_bearer' => $secret])->toArray()['inbox']['unread']);

        $entry = $client->request('POST', '/api/admin/me/inbox/'.$high.'/read', ['auth_bearer' => $secret])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertNotNull($entry['readAt']);
        $client->request('POST', '/api/admin/me/inbox/'.$low.'/archive', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(200);

        self::assertEqualsCanonicalizing([$high, $resolved], $ids(''));
        self::assertSame([$resolved], $ids('?unread=true'));
        self::assertSame([$high], $ids('?unread=false'));
        self::assertSame([$low], $ids('?archived=true'));
        self::assertSame([$resolved], $ids('?resolved=true'));
        self::assertSame([$high], $ids('?resolved=false'));
        self::assertSame([$high], $ids('?priority[]=high&priority[]=low'));
        self::assertSame([], $ids('?type=signal'));
        self::assertSame([$resolved], $ids('?type='.GroupInboxProducer::TYPE.'&sourceId='.$resolvedGroup->getId()));
        $summary = $client->request('GET', '/api/admin/me/inbox/summary', ['auth_bearer' => $secret])->toArray();
        self::assertSame(1, $summary['unread']);

        $client->request('POST', '/api/admin/me/inbox/'.$high.'/unread', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $client->request('GET', '/api/admin/me', ['auth_bearer' => $secret])->toArray()['inbox']['unread']);

        $inbox = $client->request('POST', '/api/admin/me/inbox/read-all', ['auth_bearer' => $secret])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $inbox['unread']);
        self::assertNotNull($this->entryColumn($low, 'read_at'));

        $client->request('GET', '/api/admin/me/inbox?priority=urgent', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/api/admin/me/inbox?sourceId=1', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testEntryHiddenByItsProducerIsAbsent(): void
    {
        $visible = $this->raise(Persona::EDITOR, $this->createGroup('inbox-visible-'));
        $hidden = $this->raise(Persona::EDITOR, $this->createGroup(GroupInboxProducer::HIDDEN_PREFIX));
        $secret = self::personaApiToken(Persona::EDITOR)['secret'];
        $client = self::createClient();

        $collection = $client->request('GET', '/api/admin/me/inbox', ['auth_bearer' => $secret])->toArray();
        self::assertSame([$visible], array_column($collection['hydra:member'] ?? $collection['member'], 'id'));
        $client->request('GET', '/api/admin/me/inbox/'.$hidden, ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/api/admin/me/inbox/'.$hidden.'/read', ['auth_bearer' => $secret]);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->entryColumn($hidden, 'read_at'));
    }

    public function testReadOnlyTokenCannotMark(): void
    {
        $entry = $this->raise(Persona::EDITOR, $this->createGroup('inbox-read-only-'));
        $secret = self::personaApiToken(Persona::EDITOR, true)['secret'];
        $client = self::createClient();

        $client->request('GET', '/api/admin/me/inbox/'.$entry, ['auth_bearer' => $secret]);
        self::assertResponseIsSuccessful();
        foreach (['/'.$entry.'/read', '/'.$entry.'/unread', '/'.$entry.'/archive', '/read-all'] as $path) {
            $client->request('POST', '/api/admin/me/inbox'.$path, ['auth_bearer' => $secret]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertNull($this->entryColumn($entry, 'read_at'));
        self::assertNull($this->entryColumn($entry, 'archived_at'));
    }

    private function raise(Persona $persona, Group $group, InboxPriority $priority = InboxPriority::NORMAL): int
    {
        $this->inboxManager()->raise(self::persona($persona), GroupInboxProducer::TYPE, $group, 3, $priority);

        return (int) $this->connection()->fetchOne(
            'SELECT id FROM api_inbox_entries WHERE user_id = ? AND source_id = ? AND is_open = 1',
            [self::persona($persona)->getId(), (string) $group->getId()],
        );
    }

    private function createGroup(string $prefix): Group
    {
        $group = new Group();
        $group->setName($prefix.uniqid());
        $entityManager = self::getContainer()->get('doctrine')->getManager();
        $entityManager->persist($group);
        $entityManager->flush();

        return $group;
    }

    private function entryColumn(int $id, string $column): mixed
    {
        return $this->connection()->fetchOne(\sprintf('SELECT %s FROM api_inbox_entries WHERE id = ?', $column), [$id]);
    }

    private function inboxManager(): InboxManager
    {
        return self::getContainer()->get(InboxManager::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get('doctrine')->getConnection();
    }
}
