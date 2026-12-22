<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use RZ\Roadiz\ApiBundle\Admin\State\SignalProcessor;
use RZ\Roadiz\ApiBundle\Command\SignalsEvaluateCommand;
use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\Message\EvaluateSignalMessage;
use RZ\Roadiz\ApiBundle\Message\Handler\EvaluateSignalMessageHandler;
use RZ\Roadiz\ApiBundle\Message\SignalRaisedMessage;
use RZ\Roadiz\ApiBundle\Repository\SignalRepository;
use RZ\Roadiz\ApiBundle\Signal\SignalEvaluator;
use RZ\Roadiz\ApiBundle\Signal\SignalManager;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/api/admin/views/{id}/signal`: a signal is evaluated for each recipient with their own rights, raises or
 * resolves their inbox entry, and dispatches SignalRaisedMessage on a new episode.
 */
final class SignalsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        self::connection()->executeStatement('DELETE FROM api_inbox_entries');
        self::connection()->executeStatement('DELETE FROM api_views');
        self::transport()->reset();
    }

    /**
     * Two recipients of different chroots get different counts; a recipient who may not read the listing gets no
     * entry; one message lists the recipients whose entry was opened.
     */
    public function testEachRecipientIsEvaluatedWithTheirOwnRights(): void
    {
        $view = $this->createView(Persona::ADMIN, ['name' => 'All nodes', 'resourceClass' => Node::class, 'shared' => true]);
        $editor = (int) self::persona(Persona::EDITOR)->getId();
        $chrooted = (int) self::persona(Persona::EDITOR_CHROOTED)->getId();
        $minimal = (int) self::persona(Persona::BACKEND_MINIMAL)->getId();
        $this->request(Persona::ADMIN, 'PUT', $view['@id'].'/signal', ['users' => [$editor, $chrooted, $minimal], 'priority' => 'high']);
        self::assertResponseIsSuccessful();

        self::evaluator()->evaluate($this->signal($view['id']));

        $counts = $this->counts($view['id']);
        self::assertSame(4, $counts[$chrooted]);
        self::assertGreaterThan(4, $counts[$editor]);
        self::assertArrayNotHasKey($minimal, $counts);
        self::assertSame('high', self::connection()->fetchOne('SELECT priority FROM api_inbox_entries WHERE user_id = ?', [$chrooted]));

        $messages = array_values(array_filter(
            array_map(fn ($envelope) => $envelope->getMessage(), self::transport()->getSent()),
            fn (object $message) => $message instanceof SignalRaisedMessage,
        ));
        self::assertCount(1, $messages);
        self::assertInstanceOf(SignalRaisedMessage::class, $messages[0]);
        self::assertEqualsCanonicalizing([$editor, $chrooted], $messages[0]->recipientIds);
        self::assertSame('All nodes', $messages[0]->signalName);

        // Evaluated again: counts updated, no new episode, no new message.
        self::transport()->reset();
        self::evaluator()->evaluate($this->signal($view['id']));
        self::assertSame([], self::transport()->getSent());

        $inbox = $this->request(Persona::EDITOR_CHROOTED, 'GET', '/api/admin/me/inbox?type[]=signal');
        $entry = $inbox['hydra:member'][0];
        self::assertSame('All nodes', $entry['label']);
        self::assertSame($view['@id'].'/items', $entry['href']);
        self::assertSame(4, $entry['count']);
    }

    public function testOnDemandEvaluationResolvesAtZeroAndMuteStopsTheSignal(): void
    {
        $view = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $editor = (int) self::persona(Persona::EDITOR)->getId();
        $signal = $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', []);
        self::assertSame([$editor], $signal['users']);
        self::assertTrue($signal['recipient']);

        $evaluated = $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/evaluate');
        self::assertGreaterThan(0, $evaluated['count']);
        self::assertSame([1], $this->openFlags($view['id']));

        self::connection()->update('api_views', ['filters' => '{"nodeName":"no-such-node-name"}'], ['id' => $view['id']]);
        self::assertSame(0, $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/evaluate')['count']);
        self::assertSame([null], $this->openFlags($view['id']));

        self::connection()->update('api_views', ['filters' => '{}'], ['id' => $view['id']]);
        $muted = $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/mute');
        self::assertTrue($muted['muted']);
        self::assertFalse($muted['recipient']);
        self::evaluator()->evaluate($this->signal($view['id']));
        self::assertSame([null], $this->openFlags($view['id']));

        // Changing the targets keeps the user's choice.
        $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', ['users' => [$editor], 'frequency' => 'hourly']);
        self::assertTrue($this->request(Persona::EDITOR, 'GET', $view['@id'].'/signal')['muted']);

        $subscribed = $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/subscribe');
        self::assertFalse($subscribed['muted']);
        self::assertTrue($subscribed['recipient']);
        self::evaluator()->evaluate($this->signal($view['id']));
        self::assertSame([1], $this->openFlags($view['id']));
    }

    public function testRights(): void
    {
        $personal = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $shared = $this->createView(Persona::ADMIN, ['name' => 'Team', 'resourceClass' => Node::class, 'shared' => true]);
        $publisher = (int) self::persona(Persona::PUBLISHER)->getId();

        // A personal view only signals its owner, and the targeted ids are not looked up (no enumeration).
        $this->request(Persona::EDITOR, 'PUT', $personal['@id'].'/signal', ['users' => [$publisher]], 422);
        $refused = $this->request(Persona::EDITOR, 'PUT', $personal['@id'].'/signal?dryRun=1', ['users' => [\PHP_INT_MAX], 'groups' => [\PHP_INT_MAX]], 422);
        self::assertCount(1, $refused['violations']);
        self::assertSame('The signal of a personal view only targets its owner.', $refused['violations'][0]['message']);
        // Another user's personal view is not revealed.
        $this->request(Persona::ADMIN, 'PUT', $personal['@id'].'/signal', [], 404);
        // A shared view is edited by its owner or ROLE_ACCESS_SHARED_VIEWS.
        $this->request(Persona::EDITOR, 'PUT', $shared['@id'].'/signal', [], 403);
        $this->request(Persona::ADMIN, 'PUT', $shared['@id'].'/signal', ['users' => [\PHP_INT_MAX]], 422);
        $this->request(Persona::ADMIN, 'PUT', $shared['@id'].'/signal', ['frequency' => 'monthly'], 422);
        $signal = $this->request(Persona::ADMIN, 'PUT', $shared['@id'].'/signal', ['users' => [$publisher]]);
        self::assertSame([$publisher], $signal['users']);
        self::assertSame('daily', $signal['frequency']);

        // Readers of the view may read the signal (not its targets) and subscribe, not edit it.
        $read = $this->request(Persona::EDITOR, 'GET', $shared['@id'].'/signal');
        self::assertFalse($read['recipient']);
        self::assertNull($read['users'] ?? null);
        self::assertNull($read['groups'] ?? null);
        self::assertSame([$publisher], $this->request(Persona::ADMIN, 'GET', $shared['@id'].'/signal')['users']);
        self::assertTrue($this->request(Persona::EDITOR, 'POST', $shared['@id'].'/signal/subscribe')['recipient']);
        $this->request(Persona::EDITOR, 'DELETE', $shared['@id'].'/signal', null, 403);
        $this->request(Persona::BACKEND_MINIMAL, 'GET', $shared['@id'].'/signal', null, 404);
        $this->request(Persona::EDITOR, 'GET', $personal['@id'].'/signal', null, 404);

        self::evaluator()->evaluate($this->signal($shared['id']));
        self::assertCount(2, $this->counts($shared['id']));

        $this->request(Persona::ADMIN, 'DELETE', $shared['@id'].'/signal', null, 204);
        self::assertSame([], $this->counts($shared['id']));
        self::assertSame(1, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_views WHERE id = ?', [$shared['id']]));
    }

    public function testDeletingTheViewDeletesItsSignalAndEntries(): void
    {
        $view = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', []);
        $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/evaluate');
        self::assertCount(1, $this->counts($view['id']));

        $this->request(Persona::EDITOR, 'DELETE', $view['@id'], null, 204);

        self::assertSame([], $this->counts($view['id']));
        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_signals'));
    }

    public function testReadOnlyTokenOnlyChecks(): void
    {
        $view = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $readOnly = self::personaApiToken(Persona::EDITOR, true)['secret'];
        $client = self::createClient();

        $client->request('PUT', $view['@id'].'/signal', ['auth_bearer' => $readOnly, 'json' => []]);
        self::assertResponseStatusCodeSame(403);
        $response = $client->request('PUT', $view['@id'].'/signal?dryRun=1', ['auth_bearer' => $readOnly, 'json' => ['frequency' => 'weekly']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['from' => null, 'to' => 'weekly'], $response->toArray()['changes']['views/'.$view['id'].'/signal/frequency']);
        self::assertSame(0, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_signals'));

        $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', []);
        // A client of the previous kernel would keep its security state.
        $client = self::createClient();
        foreach (['subscribe', 'mute', 'evaluate'] as $action) {
            $client->request('POST', $view['@id'].'/signal/'.$action, ['auth_bearer' => $readOnly]);
            self::assertResponseStatusCodeSame(403);
        }
        $client->request('DELETE', $view['@id'].'/signal', ['auth_bearer' => $readOnly]);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', $view['@id'].'/signal?dryRun=1', ['auth_bearer' => $readOnly]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) self::connection()->fetchOne('SELECT COUNT(*) FROM api_signals'));
        self::assertSame([], $this->counts($view['id']));
    }

    /**
     * The scheduled evaluation counts with the recipient's roles: a token without administration of the same super
     * admin never sees the entry of a listing needing an administration role (users: ROLE_ACCESS_USERS).
     */
    public function testTokenWithoutAdministrationSeesNoEntryOfAnAdministrationListing(): void
    {
        $view = $this->createView(Persona::SUPERADMIN, ['name' => 'Users', 'resourceClass' => User::class]);
        $this->request(Persona::SUPERADMIN, 'PUT', $view['@id'].'/signal', []);
        self::evaluator()->evaluate($this->signal($view['id']));
        self::assertGreaterThan(0, $this->counts($view['id'])[(int) self::persona(Persona::SUPERADMIN)->getId()] ?? 0);

        $inbox = fn (bool $administration) => self::createClient()->request('GET', '/api/admin/me/inbox?type[]=signal', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN, administration: $administration)['secret'],
        ])->toArray()['hydra:member'];
        self::assertSame(['Users'], array_column($inbox(true), 'label'));
        self::assertSame([], $inbox(false));

        // Nor does its manual evaluation resolve the entry.
        $evaluated = self::createClient()->request('POST', $view['@id'].'/signal/evaluate', [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertNull($evaluated->toArray()['count'] ?? null);
        self::assertSame([null], array_column($inbox(true), 'resolvedAt'));

        // Nor does the signal state of the view, in the collection, its "open" filter and the item.
        $get = fn (bool $administration, string $url) => self::createClient()->request('GET', $url, [
            'auth_bearer' => self::personaApiToken(Persona::SUPERADMIN, administration: $administration)['secret'],
        ])->toArray();
        self::assertTrue($get(true, $view['@id'])['signal']['open']);
        self::assertSame([$view['id']], array_column($get(true, '/api/admin/views?signal=open')['hydra:member'], 'id'));
        $hidden = ['recipient' => true, 'muted' => false, 'open' => false, 'count' => null];
        self::assertSame($hidden, $get(false, $view['@id'])['signal']);
        self::assertSame([$hidden], array_column($get(false, '/api/admin/views?signal=true')['hydra:member'], 'signal'));
        self::assertSame([], $get(false, '/api/admin/views?signal=open')['hydra:member']);
    }

    public function testScheduledEvaluation(): void
    {
        $view = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', ['frequency' => 'hourly']);
        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('api:signals:evaluate'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $messages = array_values(array_filter(
            array_map(fn ($envelope) => $envelope->getMessage(), self::transport()->getSent()),
            fn (object $message) => $message instanceof EvaluateSignalMessage,
        ));
        self::assertCount(1, $messages);
        self::assertInstanceOf(EvaluateSignalMessage::class, $messages[0]);
        $signal = $this->signal($view['id']);
        self::assertSame($signal->getId(), $messages[0]->signalId);
        // Next run on the slot of the signal id within the next hour.
        self::assertGreaterThan(new \DateTimeImmutable(), $signal->getNextRunAt());
        self::assertLessThanOrEqual(new \DateTimeImmutable('+1 hour'), $signal->getNextRunAt());
        self::assertSame((int) $signal->getId() % 60, intdiv($signal->getNextRunAt()->getTimestamp(), 60) % 60);

        $handler = self::getContainer()->get(EvaluateSignalMessageHandler::class);
        self::assertInstanceOf(EvaluateSignalMessageHandler::class, $handler);
        $handler($messages[0]);
        self::assertCount(1, $this->counts($view['id']));

        // Not due anymore.
        self::transport()->reset();
        $tester->execute([]);
        self::assertSame([], self::transport()->getSent());
    }

    /**
     * A failing recipient does not lose the notification of the recipients whose entry was already created: the
     * failure is thrown after it, for Messenger to retry.
     */
    public function testRecipientsRaisedBeforeAFailureAreNotified(): void
    {
        $view = $this->createView(Persona::ADMIN, ['name' => 'All nodes', 'resourceClass' => Node::class, 'shared' => true]);
        $this->request(Persona::ADMIN, 'PUT', $view['@id'].'/signal', ['users' => [
            (int) self::persona(Persona::EDITOR)->getId(),
            (int) self::persona(Persona::PUBLISHER)->getId(),
        ]]);
        $signal = $this->signal($view['id']);
        // The second entry created fails to flush (as a concurrent creation would), closing the entity manager.
        self::entityManager()->getEventManager()->addEventListener([Events::onFlush], new class {
            private int $created = 0;

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if ($entity instanceof InboxEntry && 2 === ++$this->created) {
                        throw new \RuntimeException('Concurrent creation.');
                    }
                }
            }
        });

        try {
            self::evaluator()->evaluate($signal);
            self::fail('The failure is thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Concurrent creation.', $exception->getMessage());
        }

        $created = array_keys($this->counts($view['id']));
        self::assertCount(1, $created);
        $messages = array_values(array_filter(
            array_map(fn ($envelope) => $envelope->getMessage(), self::transport()->getSent()),
            fn (object $message) => $message instanceof SignalRaisedMessage,
        ));
        self::assertCount(1, $messages);
        self::assertInstanceOf(SignalRaisedMessage::class, $messages[0]);
        self::assertSame($created, $messages[0]->recipientIds);
    }

    public function testRecipientWithAnExpiredPasswordGetsNoEntry(): void
    {
        $view = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', []);
        $editor = (int) self::persona(Persona::EDITOR)->getId();
        self::connection()->update('users', ['credentials_expires_at' => '2000-01-01 00:00:00'], ['id' => $editor]);
        try {
            self::evaluator()->evaluate($this->signal($view['id']));
        } finally {
            self::connection()->update('users', ['credentials_expires_at' => null], ['id' => $editor]);
        }

        self::assertSame([], $this->counts($view['id']));
    }

    /**
     * A failed dispatch leaves its signal, and the next ones, due for the next run.
     */
    public function testScheduledEvaluationKeepsUndispatchedSignalsDue(): void
    {
        foreach (['First', 'Second'] as $name) {
            $view = $this->createView(Persona::EDITOR, ['name' => $name, 'resourceClass' => Node::class]);
            $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', ['frequency' => 'hourly']);
        }
        $bus = new class implements MessageBusInterface {
            /** @var list<int> */
            public array $dispatched = [];

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ([] !== $this->dispatched || !$message instanceof EvaluateSignalMessage) {
                    throw new \RuntimeException('Transport down.');
                }
                $this->dispatched[] = $message->signalId;

                return new Envelope($message);
            }
        };
        $repository = self::getContainer()->get(SignalRepository::class);
        self::assertInstanceOf(SignalRepository::class, $repository);
        $command = new SignalsEvaluateCommand($repository, self::entityManager(), $bus);

        try {
            (new CommandTester($command))->execute([]);
            self::fail('The failure is thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Transport down.', $exception->getMessage());
        }

        $nextRuns = self::connection()->fetchAllKeyValue('SELECT id, next_run_at FROM api_signals');
        self::assertCount(2, $nextRuns);
        self::assertCount(1, $bus->dispatched);
        foreach ($nextRuns as $id => $nextRunAt) {
            $due = new \DateTimeImmutable((string) $nextRunAt) <= new \DateTimeImmutable();
            self::assertSame((int) $id !== $bus->dispatched[0], $due);
        }
    }

    /**
     * Recipients are queried: targeted users, members of the targeted groups and subscribers, minus muted users.
     */
    public function testRecipientsIncludeGroupMembers(): void
    {
        $view = $this->createView(Persona::ADMIN, ['name' => 'Team', 'resourceClass' => Node::class, 'shared' => true]);
        $editor = (int) self::persona(Persona::EDITOR)->getId();
        $publisher = (int) self::persona(Persona::PUBLISHER)->getId();
        $deleter = (int) self::persona(Persona::DELETER)->getId();
        $group = (int) self::connection()->fetchOne('SELECT id FROM usergroups WHERE name = ?', ['Persona publisher']);
        $signal = $this->request(Persona::ADMIN, 'PUT', $view['@id'].'/signal', ['users' => [$editor], 'groups' => [$group]]);
        self::assertSame([$group], $signal['groups']);
        self::assertTrue($this->request(Persona::PUBLISHER, 'GET', $view['@id'].'/signal')['recipient']);

        self::assertSame([$editor, $publisher], array_keys(self::signalRepository()->findRecipients($this->signal($view['id']))));

        $this->request(Persona::PUBLISHER, 'POST', $view['@id'].'/signal/mute');
        $this->request(Persona::DELETER, 'POST', $view['@id'].'/signal/subscribe');
        $expected = [$editor, $deleter];
        sort($expected);
        self::assertSame($expected, array_keys(self::signalRepository()->findRecipients($this->signal($view['id']))));
        self::assertFalse($this->request(Persona::PUBLISHER, 'GET', $view['@id'].'/signal')['recipient']);
    }

    /**
     * On-demand evaluations have their own budget per user: 429 with Retry-After once exhausted.
     */
    public function testOnDemandEvaluationIsRateLimitedPerUser(): void
    {
        $view = $this->createView(Persona::EDITOR, ['name' => 'Mine', 'resourceClass' => Node::class]);
        $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', []);
        $factory = self::getContainer()->get('limiter.'.SignalProcessor::EVALUATE_LIMITER);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $limiter = $factory->create('user_'.self::persona(Persona::EDITOR)->getUserIdentifier());
        $limiter->reset();

        try {
            // A read-only token is refused before consuming the user's budget.
            $remaining = $limiter->consume(0)->getRemainingTokens();
            self::createClient()->request('POST', $view['@id'].'/signal/evaluate', ['auth_bearer' => self::personaApiToken(Persona::EDITOR, true)['secret']]);
            self::assertResponseStatusCodeSame(403);
            self::assertSame($remaining, $limiter->consume(0)->getRemainingTokens());

            self::assertTrue($limiter->consume($remaining)->isAccepted());
            $response = self::createClient()->request('POST', $view['@id'].'/signal/evaluate', ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
            self::assertResponseStatusCodeSame(429);
            self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
            self::assertSame([], $this->counts($view['id']));

            // Other signal actions are not limited by it.
            $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/subscribe');
        } finally {
            $limiter->reset();
        }
    }

    /**
     * The collection of views shows the signal state of the reader (no evaluation), and filters by it.
     */
    public function testViewsCollectionShowsTheSignalStateOfTheReader(): void
    {
        $plain = $this->createView(Persona::EDITOR, ['name' => 'A plain', 'resourceClass' => Node::class]);
        $raised = $this->createView(Persona::EDITOR, ['name' => 'B raised', 'resourceClass' => Node::class]);
        $quiet = $this->createView(Persona::EDITOR, ['name' => 'C quiet', 'resourceClass' => Node::class, 'filters' => ['nodeName' => 'no-such-node-name']]);
        foreach ([$raised, $quiet] as $view) {
            $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal', []);
            $this->request(Persona::EDITOR, 'POST', $view['@id'].'/signal/evaluate');
        }
        $this->request(Persona::EDITOR, 'POST', $quiet['@id'].'/signal/mute');
        $count = $this->counts($raised['id'])[(int) self::persona(Persona::EDITOR)->getId()];

        $states = [];
        foreach ($this->request(Persona::EDITOR, 'GET', '/api/admin/views')['hydra:member'] as $member) {
            $states[$member['id']] = $member['signal'];
        }
        self::assertNull($states[$plain['id']]);
        self::assertSame(['recipient' => true, 'muted' => false, 'open' => true, 'count' => $count], $states[$raised['id']]);
        self::assertSame(['recipient' => false, 'muted' => true, 'open' => false, 'count' => null], $states[$quiet['id']]);
        self::assertSame($states[$raised['id']], $this->request(Persona::EDITOR, 'GET', $raised['@id'])['signal']);

        $ids = fn (string $filter) => array_column($this->request(Persona::EDITOR, 'GET', '/api/admin/views?signal='.$filter)['hydra:member'], 'id');
        self::assertSame([$raised['id'], $quiet['id']], $ids('true'));
        self::assertSame([$plain['id']], $ids('false'));
        self::assertSame([$raised['id']], $ids('open'));
        $this->request(Persona::EDITOR, 'GET', '/api/admin/views?signal=maybe', null, 400);
    }

    /**
     * Every due signal is dispatched, beyond one batch.
     */
    public function testScheduledEvaluationDispatchesEveryDueSignal(): void
    {
        $connection = self::connection();
        $now = (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        for ($i = 0; $i < 201; ++$i) {
            $connection->insert('api_views', [
                'name' => 'View '.$i, 'resource_class' => Node::class, 'filters' => '{}', 'shared' => 0,
                'owner_id' => self::persona(Persona::EDITOR)->getId(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $connection->insert('api_signals', [
                'view_id' => $connection->lastInsertId(), 'frequency' => 'daily', 'priority' => 'normal',
                'next_run_at' => $now, 'created_at' => $now,
            ]);
        }

        $tester = new CommandTester((new Application(self::$kernel ?? throw new \LogicException()))->find('api:signals:evaluate'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        self::assertCount(201, array_filter(
            self::transport()->getSent(),
            fn (Envelope $envelope) => $envelope->getMessage() instanceof EvaluateSignalMessage,
        ));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_signals WHERE next_run_at <= ?', [$now]));
    }

    /**
     * The views a user owns carry at most MAX_SIGNALS_PER_USER signals: a new one is a 422 (dry run included),
     * redefining an existing one is still allowed.
     */
    public function testSignalsPerUserAreCapped(): void
    {
        $connection = self::connection();
        $now = (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s');
        $lastViewId = 0;
        for ($i = 0; $i < SignalManager::MAX_SIGNALS_PER_USER; ++$i) {
            $connection->insert('api_views', [
                'name' => 'View '.$i, 'resource_class' => Node::class, 'filters' => '{}', 'shared' => 0,
                'owner_id' => self::persona(Persona::EDITOR)->getId(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $lastViewId = (int) $connection->lastInsertId();
            $connection->insert('api_signals', [
                'view_id' => $lastViewId, 'frequency' => 'daily', 'priority' => 'normal',
                'next_run_at' => $now, 'created_at' => $now,
            ]);
        }
        $view = $this->createView(Persona::EDITOR, ['name' => 'One more', 'resourceClass' => Node::class]);

        foreach (['', '?dryRun=1'] as $query) {
            $response = $this->request(Persona::EDITOR, 'PUT', $view['@id'].'/signal'.$query, ['frequency' => 'hourly'], 422);
            self::assertStringContainsString('maximum', $response['violations'][0]['message'] ?? '');
        }
        self::assertSame(SignalManager::MAX_SIGNALS_PER_USER, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_signals'));

        $this->request(Persona::EDITOR, 'PUT', '/api/admin/views/'.$lastViewId.'/signal', ['frequency' => 'weekly']);
    }

    public function testMigrationMatchesTheMapping(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $sql = (new SchemaTool($entityManager))->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());

        self::assertSame([], array_values(array_filter($sql, fn (string $statement) => str_contains($statement, 'api_signal'))));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function createView(Persona $persona, array $body): array
    {
        return $this->request($persona, 'POST', '/api/admin/views', $body, 201);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function request(Persona $persona, string $method, string $url, ?array $body = null, int $status = 200): array
    {
        $options = ['auth_bearer' => self::personaApiToken($persona)['secret']];
        if (null !== $body) {
            $options['json'] = (object) $body;
        }
        $response = self::createClient()->request($method, $url, $options);
        self::assertResponseStatusCodeSame($status, $response->getContent(false));

        return 204 === $status ? [] : $response->toArray(false);
    }

    private function signal(int $viewId): Signal
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $view = $entityManager->find(View::class, $viewId);
        self::assertInstanceOf(View::class, $view);
        $repository = self::getContainer()->get(SignalRepository::class);
        self::assertInstanceOf(SignalRepository::class, $repository);

        return $repository->findOneByView($view) ?? throw new \LogicException('No signal.');
    }

    /**
     * @return array<int, int|null> count of the open entries by user id
     */
    private function counts(int $viewId): array
    {
        $rows = self::connection()->fetchAllKeyValue(
            'SELECT user_id, count FROM api_inbox_entries WHERE type = ? AND source_class = ? AND source_id = ? AND is_open = 1',
            ['signal', View::class, (string) $viewId],
        );

        return array_map(fn ($count) => null !== $count ? (int) $count : null, $rows);
    }

    /**
     * @return list<int|null>
     */
    private function openFlags(int $viewId): array
    {
        return array_map(
            fn ($flag) => null !== $flag ? (int) $flag : null,
            self::connection()->fetchFirstColumn('SELECT is_open FROM api_inbox_entries WHERE source_id = ? ORDER BY id', [(string) $viewId]),
        );
    }

    private static function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private static function signalRepository(): SignalRepository
    {
        $repository = self::getContainer()->get(SignalRepository::class);
        self::assertInstanceOf(SignalRepository::class, $repository);

        return $repository;
    }

    private static function evaluator(): SignalEvaluator
    {
        $evaluator = self::getContainer()->get(SignalEvaluator::class);
        self::assertInstanceOf(SignalEvaluator::class, $evaluator);

        return $evaluator;
    }

    private static function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private static function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
