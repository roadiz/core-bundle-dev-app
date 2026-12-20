<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use League\Flysystem\FilesystemOperator;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\CustomForm\Message\CustomFormAnswerNotifyMessage;
use RZ\Roadiz\CoreBundle\CustomForm\Message\CustomFormWebhookMessage;
use RZ\Roadiz\CoreBundle\CustomForm\Message\Handler\CustomFormAnswerNotifyMessageHandler;
use RZ\Roadiz\CoreBundle\CustomForm\Message\Handler\CustomFormWebhookMessageHandler;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\AbstractCustomFormWebhookProvider;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderInterface;
use RZ\Roadiz\CoreBundle\CustomForm\Webhook\CustomFormWebhookProviderRegistry;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\CustomFormAnswer\CustomFormAnswerSubmittedEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\CustomFormWebhookSubscriber;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use RZ\Roadiz\CoreBundle\User\UserManager;
use Symfony\Bridge\Twig\Mime\NotificationEmail;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Answers hold personal data: CustomFormManager deletes and exports them only with CustomFormAnswerVoter, and never
 * logs nor reports their values or IP addresses; an exported field never overwrites another column. The answer
 * list is voted, the purge command is transactional, and the CRM webhook is sent once the answer is committed only.
 */
final class CustomFormAnswerManagerTest extends WebTestCase
{
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS'];
    private const array DELETE_ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_CUSTOMFORMS', 'ROLE_ACCESS_CUSTOMFORMS_DELETE'];
    private const string IP = '198.51.100.42';

    private KernelBrowser $client;
    private string $prefix;
    private TestHandler $logs;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'cfam-'.substr(md5(uniqid('', true)), 0, 10);
        $this->logs = new TestHandler();
        $logger = static::getContainer()->get(LoggerInterface::class);
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->logs);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $logger = static::getContainer()->get(LoggerInterface::class);
        if ($logger instanceof Logger) {
            $logger->popHandler();
        }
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

    public function testDeletingAnAnswerNeverLogsItsValues(): void
    {
        $customForm = $this->createCustomForm();
        $answer = $this->createAnswer($customForm, 'secret-value@test.test');

        try {
            $this->manager()->checkDeleteAnswer($this->actor(self::ROLES), $answer);
            self::fail('Deleting an answer requires ROLE_ACCESS_CUSTOMFORMS_DELETE.');
        } catch (AccessDeniedException $exception) {
            self::assertStringNotContainsString('secret-value', $exception->getMessage());
        }
        try {
            $this->manager()->deleteAnswer($this->actor(self::DELETE_ROLES, readOnly: true), $answer);
            self::fail('A read-only actor only checks.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        $check = $this->manager()->checkDeleteAnswer($this->actor(self::DELETE_ROLES), $answer);
        self::assertSame([sprintf('custom_form_answers/%d', $answer->getId()) => ['from' => $answer->getId(), 'to' => null]], $check->changes);

        $id = $answer->getId();
        $this->manager()->deleteAnswer($this->actor(self::DELETE_ROLES), $answer);
        $this->em()->clear();
        self::assertNull($this->em()->find(CustomFormAnswer::class, $id));
        self::assertTrue($this->logs->hasInfoRecords());
        $this->assertNoPersonalDataIn((string) json_encode([$check, $this->records()]));
    }

    public function testProcessingIsVotedIdempotentAndLogged(): void
    {
        $customForm = $this->createCustomForm();
        $answer = $this->createAnswer($customForm, 'processed@test.test');
        $actor = $this->actor(self::ROLES);

        try {
            $this->manager()->checkProcessAnswer($this->actor(['ROLE_BACKEND_USER']), $answer);
            self::fail('Processing an answer requires ROLE_ACCESS_CUSTOMFORMS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->processAnswer($this->actor(self::ROLES, readOnly: true), $answer);
            self::fail('A read-only actor only checks.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        $path = sprintf('custom_form_answers/%d/processed', $answer->getId());
        self::assertSame([$path => ['from' => false, 'to' => true]], $this->manager()->checkProcessAnswer($actor, $answer)->changes);
        self::assertSame([], $this->manager()->checkProcessAnswer($actor, $answer, false)->changes, 'not processed yet');

        $this->manager()->processAnswer($actor, $answer);
        $this->em()->clear();
        $answer = $this->em()->find(CustomFormAnswer::class, $answer->getId()) ?? throw new \LogicException();
        self::assertTrue($answer->isProcessed());
        self::assertNotNull($answer->getProcessedBy());
        self::assertSame($actor->token?->getUserIdentifier(), $answer->getProcessedBy());
        $processedAt = $answer->getProcessedAt();

        // Processing again keeps the first processing and logs nothing.
        $this->manager()->processAnswer($this->actor(self::DELETE_ROLES), $answer);
        self::assertSame($processedAt, $answer->getProcessedAt());
        self::assertSame($actor->token?->getUserIdentifier(), $answer->getProcessedBy());
        self::assertCount(1, $this->logs->getRecords());

        $this->manager()->unprocessAnswer($actor, $answer);
        $this->em()->clear();
        $answer = $this->em()->find(CustomFormAnswer::class, $answer->getId()) ?? throw new \LogicException();
        self::assertFalse($answer->isProcessed());
        self::assertNull($answer->getProcessedBy());
        $this->manager()->unprocessAnswer($actor, $answer);
        self::assertCount(2, $this->logs->getRecords());

        $this->manager()->processAnswer(Actor::system(), $answer);
        self::assertSame('system', $answer->getProcessedBy());
        $this->assertNoPersonalDataIn((string) json_encode($this->records()));
    }

    public function testConcurrentProcessingWritesAndLogsOnce(): void
    {
        $answer = $this->createAnswer($this->createCustomForm(), 'race@test.test');
        $actor = $this->actor(self::ROLES);
        $connection = $this->em()->getConnection();

        // Another request processes the answer after this one loaded it.
        $connection->executeStatement(
            'UPDATE custom_form_answers SET processed_at = ?, processed_by = ? WHERE id = ?',
            [(new \DateTime('-1 hour'))->format('Y-m-d H:i:s'), 'other-writer', $answer->getId()],
        );
        self::assertFalse($answer->isProcessed(), 'stale in this request');
        $this->manager()->processAnswer($actor, $answer);
        self::assertSame('other-writer', $answer->getProcessedBy(), 'the first writer is kept');
        self::assertCount(0, $this->logs->getRecords());

        // Another request unprocesses it after this one loaded it.
        $connection->executeStatement('UPDATE custom_form_answers SET processed_at = NULL, processed_by = NULL WHERE id = ?', [$answer->getId()]);
        self::assertTrue($answer->isProcessed(), 'stale in this request');
        $this->manager()->unprocessAnswer($actor, $answer);
        self::assertFalse($answer->isProcessed());
        self::assertCount(0, $this->logs->getRecords());
    }

    public function testProcessingUserIsKeptOnlyWhileItsAccountExists(): void
    {
        $customForm = $this->createCustomForm();
        $byUser = $this->createAnswer($customForm, 'by-user@test.test');
        $bySystem = $this->createAnswer($customForm, 'by-system@test.test');
        $user = $this->createUser(self::DELETE_ROLES);
        $this->manager()->processAnswer(Actor::fromToken(new UsernamePasswordToken($user, 'main', $user->getRoles())), $byUser);
        $this->manager()->processAnswer(Actor::system(), $bySystem);

        $user->setUsername($this->prefix.'-renamed@example.com');
        $this->em()->flush();
        self::assertSame($user->getUsername(), $this->storedProcessedBy($byUser), 'follows the renamed user');

        static::getContainer()->get(UserManager::class)->delete(Actor::system(), $user);
        $this->em()->clear();
        $byUser = $this->em()->find(CustomFormAnswer::class, $byUser->getId()) ?? throw new \LogicException();
        self::assertTrue($byUser->isProcessed());
        self::assertNull($byUser->getProcessedBy(), 'erased with the account');
        self::assertSame('system', $this->storedProcessedBy($bySystem));
    }

    private function storedProcessedBy(CustomFormAnswer $answer): mixed
    {
        return $this->em()->getConnection()->fetchOne('SELECT processed_by FROM custom_form_answers WHERE id = ?', [$answer->getId()]);
    }

    public function testMigrationMatchesTheMapping(): void
    {
        $sql = (new SchemaTool($this->em()))->getUpdateSchemaSql($this->em()->getMetadataFactory()->getAllMetadata());

        self::assertSame([], array_values(array_filter($sql, fn (string $statement) => str_contains($statement, 'custom_form_answers'))));
    }

    public function testExportIsVotedAndLoggedWithTheNumberOfAnswers(): void
    {
        $customForm = $this->createCustomForm();
        $this->createAnswer($customForm, 'first@test.test', new \DateTime('-2 days'));
        $this->createAnswer($customForm, 'second@test.test', new \DateTime('-1 day'));
        $customForm = $this->reload($customForm);

        try {
            $this->manager()->exportAnswers($this->actor(['ROLE_BACKEND_USER']), $customForm);
            self::fail('Exporting answers requires ROLE_ACCESS_CUSTOMFORMS.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }

        [$headers, $rows] = $this->manager()->exportAnswers($this->actor(self::ROLES), $customForm);
        self::assertSame(['ip', 'submitted.date', 'Email'], $headers);
        $rows = [...$rows];
        self::assertSame(['second@test.test', 'first@test.test'], array_column($rows, 'Email'));
        self::assertSame(self::IP, $rows[0]['ip']);
        self::assertCount(1, $this->logs->getRecords());
        self::assertStringContainsString('2', $this->logs->getRecords()[0]->message);
        $this->assertNoPersonalDataIn((string) json_encode($this->records()));
    }

    public function testAnswerLanguageIsOutputOnceTheCustomFormIsTranslated(): void
    {
        $customForm = $this->createCustomForm();
        $translation = $this->createTranslation();
        $answer = $this->createAnswer($customForm, 'someone@test.test');
        $answer->setLocale($translation->getLocale());
        $this->em()->flush();

        // Not translated: outputs are unchanged, default recipients.
        [$headers, $rows] = $this->manager()->exportAnswers($this->actor(self::ROLES), $this->reload($customForm));
        self::assertSame(['ip', 'submitted.date', 'Email'], $headers);
        self::assertArrayNotHasKey('locale', [...$rows][0]);
        self::assertArrayNotHasKey('_locale', $this->webhookData($answer));
        [$recipients, $fields] = $this->notify($answer);
        self::assertSame(['notify@example.com'], $recipients);
        self::assertNotContains('customFormAnswer.locale', array_column($fields, 'name'));

        $reloaded = $this->reload($customForm);
        $translation = $this->em()->find(Translation::class, $translation->getId()) ?? throw new \LogicException();
        (new CustomFormTranslation($reloaded, $translation))->setEmail('team-en@example.com, other-en@example.com');
        $this->em()->flush();

        [$headers, $rows] = $this->manager()->exportAnswers($this->actor(self::ROLES), $this->reload($customForm));
        self::assertSame(['ip', 'submitted.date', 'Email', 'locale'], $headers);
        self::assertSame($translation->getLocale(), [...$rows][0]['locale']);
        self::assertSame($translation->getLocale(), $this->webhookData($answer)['_locale']);
        [$recipients, $fields] = $this->notify($answer);
        self::assertSame(['team-en@example.com', 'other-en@example.com'], $recipients, 'recipients of the answer language');
        self::assertContains(['name' => 'customFormAnswer.locale', 'value' => $translation->getLocale()], $fields);
    }

    public function testExportedFieldsNeverOverwriteAnotherColumn(): void
    {
        $translation = $this->createTranslation();
        $answer = $this->createAnswer($this->createCustomForm(), 'someone@test.test');
        $answer->setLocale($translation->getLocale());
        foreach (['ip', 'submitted.date', 'locale', 'ip (field)', 'Email'] as $label) {
            // Names stay unique: a label saved before labels were unique per custom form.
            $field = (new CustomFormField())->setLabel($label)->setName('field_'.md5($label));
            $field->setCustomForm($answer->getCustomForm());
            $value = (new CustomFormFieldAttribute())->setValue('value of '.$label);
            $value->setCustomFormAnswer($answer);
            $value->setCustomFormField($field);
            $this->em()->persist($field);
            $this->em()->persist($value);
        }
        (new CustomFormTranslation($answer->getCustomForm(), $translation))->setDisplayName('Translated');
        $this->em()->flush();

        [$headers, $rows] = $this->manager()->exportAnswers($this->actor(self::ROLES), $this->reload($answer->getCustomForm()));
        $row = [...$rows][0];
        self::assertSame(array_unique($headers), $headers);
        self::assertEqualsCanonicalizing($headers, array_keys($row));
        self::assertSame(self::IP, $row['ip']);
        self::assertInstanceOf(\DateTimeInterface::class, $row['submitted.date']);
        self::assertSame($translation->getLocale(), $row['locale']);
        self::assertSame('value of ip', $row['ip (field) (field)'], 'suffixed again: another field has the suffixed label');
        self::assertSame('value of ip (field)', $row['ip (field)']);
        self::assertSame('value of submitted.date', $row['submitted.date (field)']);
        self::assertSame('value of locale', $row['locale (field)']);
        self::assertSame('someone@test.test', $row['Email'], 'a duplicate label is a column of its own');
        self::assertSame('value of Email', $row['Email (field)']);
    }

    public function testAnswerListOfUnknownCustomFormIsNotFound(): void
    {
        $customForm = $this->createCustomForm();
        $this->createAnswer($customForm, 'listed@test.test');
        $this->client->loginUser($this->createUser(self::ROLES), 'main');

        $this->client->request('GET', '/rz-admin/custom-form-answers/'.$customForm->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/rz-admin/custom-form-answers/999999999');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPruneDeletesNothingWhenItsTransactionFails(): void
    {
        $customForm = $this->createCustomForm();
        $customForm->setRetentionTime('P7D');
        $this->em()->flush();
        $answer = $this->createAnswer($customForm, 'old@test.test', new \DateTime('-30 days'));
        $id = $answer->getId();
        $tester = new CommandTester((new Application(self::$kernel))->find('custom-form-answer:prune'));

        $tester->execute(['--dry-run' => true], ['interactive' => false]);
        $this->em()->clear();
        self::assertNotNull($this->em()->find(CustomFormAnswer::class, $id), '--dry-run has no effect');

        $failure = new class {
            public function onFlush(): never
            {
                throw new \RuntimeException('Simulated flush failure.');
            }
        };
        $this->em()->getEventManager()->addEventListener(Events::onFlush, $failure);
        try {
            $tester->execute([], ['interactive' => false]);
            self::fail('The flush failure is not swallowed.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated flush failure.', $exception->getMessage());
        } finally {
            $this->em()->getEventManager()->removeEventListener(Events::onFlush, $failure);
        }
        static::getContainer()->get('doctrine')->resetManager();
        self::assertNotNull($this->em()->find(CustomFormAnswer::class, $id), 'answers are kept on rollback');

        $tester->execute([], ['interactive' => false]);
        $this->em()->clear();
        self::assertNull($this->em()->find(CustomFormAnswer::class, $id));
    }

    public function testWebhookIsSentOnceTheAnswerIsCommittedOnly(): void
    {
        $customForm = $this->createCustomForm();
        $customForm->setWebhookEnabled(true)->setWebhookProvider('generic_http')->setWebhookExtraConfig(['url' => 'https://crm.test/hook']);
        $this->em()->flush();
        $answer = $this->createAnswer($customForm, 'webhook@test.test');
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message, $stamps);
            }
        };
        $deferredEffects = static::getContainer()->get(DeferredEffects::class);
        $subscriber = new CustomFormWebhookSubscriber(
            static::getContainer()->get(CustomFormWebhookProviderRegistry::class),
            $bus,
            $deferredEffects,
            new NullLogger(),
        );

        try {
            static::getContainer()->get(TransactionRunner::class)->run(function () use ($subscriber, $answer): void {
                $subscriber->onCustomFormAnswerSubmitted(new CustomFormAnswerSubmittedEvent($answer));
                throw new \RuntimeException('Simulated failure after the submission.');
            });
        } catch (\RuntimeException) {
        }
        $deferredEffects->drain();
        self::assertSame([], $bus->sent, 'not sent when the transaction fails');

        static::getContainer()->get('doctrine')->resetManager();
        $answer = $this->em()->find(CustomFormAnswer::class, $answer->getId());
        self::assertInstanceOf(CustomFormAnswer::class, $answer);
        $subscriber->onCustomFormAnswerSubmitted(new CustomFormAnswerSubmittedEvent($answer));
        self::assertSame([], $bus->sent, 'deferred until the changes are committed');
        $deferredEffects->drain();
        self::assertCount(1, $bus->sent);
        self::assertInstanceOf(CustomFormWebhookMessage::class, $bus->sent[0]);
    }

    public function testWebhookMessageHoldsNoConfigurationReadWhenHandled(): void
    {
        $customForm = $this->createCustomForm();
        $customForm->setWebhookEnabled(true)
            ->setWebhookProvider('generic_http')
            ->setWebhookFieldMapping(['Email' => 'email'])
            ->setWebhookExtraConfig(['url' => 'https://crm.test/hook', 'auth_header' => 'Bearer secret-token']);
        $this->em()->flush();
        $answer = $this->createAnswer($customForm, 'someone@test.test');
        $answerId = (int) $answer->getId();
        static::getContainer()->get(CustomFormWebhookSubscriber::class)->onCustomFormAnswerSubmitted(new CustomFormAnswerSubmittedEvent($answer));
        static::getContainer()->get(DeferredEffects::class)->drain();

        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $sent = [...$transport->getSent()];
        self::assertCount(1, $sent, 'sent to the worker, not handled');
        $message = $sent[0]->getMessage();
        self::assertEquals(new CustomFormWebhookMessage($answerId), $message);
        // The async transport encodes messages as JSON: queued and failed messages never hold the configuration.
        $serializer = static::getContainer()->get('messenger.transport.symfony_serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        $encoded = $serializer->encode($sent[0]);
        self::assertStringNotContainsString('secret-token', (string) json_encode($encoded));
        self::assertStringNotContainsString('crm.test', (string) json_encode($encoded));
        self::assertEquals($message, $serializer->decode($encoded)->getMessage());

        /** @var \ArrayObject<int, array{array<string, string|null>, array<string, mixed>}> $calls */
        $calls = new \ArrayObject();
        $handler = new CustomFormWebhookMessageHandler(
            static::getContainer()->get(CustomFormAnswerRepository::class),
            new CustomFormWebhookProviderRegistry([$this->recordingProvider($calls)]),
            new NullLogger(),
        );

        // The configuration changed since the submission: the current one is used.
        $this->reload($customForm)->setWebhookExtraConfig(['url' => 'https://crm.test/hook', 'auth_header' => 'Bearer rotated']);
        $this->em()->flush();
        $handler($message);
        self::assertSame([[['Email' => 'email'], ['url' => 'https://crm.test/hook', 'auth_header' => 'Bearer rotated']]], $calls->getArrayCopy());

        $this->reload($customForm)->setWebhookEnabled(false);
        $this->em()->flush();
        $handler($message);
        self::assertCount(1, $calls, 'not sent once disabled');

        $this->reload($customForm)->setWebhookEnabled(true);
        $this->em()->remove($this->em()->find(CustomFormAnswer::class, $answerId) ?? throw new \LogicException());
        $this->em()->flush();
        $handler($message);
        self::assertCount(1, $calls, 'not sent once the answer is deleted');
    }

    /**
     * @param \ArrayObject<int, array{array<string, string|null>, array<string, mixed>}> $calls
     */
    private function recordingProvider(\ArrayObject $calls): CustomFormWebhookProviderInterface
    {
        return new readonly class($calls) implements CustomFormWebhookProviderInterface {
            /**
             * @param \ArrayObject<int, array{array<string, string|null>, array<string, mixed>}> $calls
             */
            public function __construct(private \ArrayObject $calls)
            {
            }

            public function getName(): string
            {
                return 'generic_http';
            }

            public function getDisplayName(): string
            {
                return 'Recording';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendWebhook(CustomFormAnswer $answer, array $fieldMapping = [], array $extraConfig = []): bool
            {
                $this->calls[] = [$fieldMapping, $extraConfig];

                return true;
            }

            public function getConfigSchema(): array
            {
                return [];
            }
        };
    }

    private function assertNoPersonalDataIn(string $serialized): void
    {
        self::assertStringNotContainsString(self::IP, $serialized);
        self::assertStringNotContainsString('@test.test', $serialized);
    }

    /**
     * @return list<array{message: string, context: array<string, mixed>}>
     */
    private function records(): array
    {
        return array_map(fn ($record) => [
            'message' => $record->message,
            // The entity is logged by class and identifier.
            'context' => array_map(fn ($value) => $value instanceof \Stringable ? $value::class.'#'.$value : $value, $record->context),
        ], $this->logs->getRecords());
    }

    private function createCustomForm(): CustomForm
    {
        $customForm = (new CustomForm())->setDisplayName($this->prefix);
        $customForm->setEmail('notify@example.com');
        $field = (new CustomFormField())->setLabel('Email');
        $field->setCustomForm($customForm);
        $this->em()->persist($customForm);
        $this->em()->persist($field);
        $this->em()->flush();
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];

        return $customForm;
    }

    private function createAnswer(CustomForm $customForm, string $email, ?\DateTime $submittedAt = null): CustomFormAnswer
    {
        $customForm = $this->em()->find(CustomForm::class, $customForm->getId()) ?? $customForm;
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp(self::IP);
        $answer->setSubmittedAt($submittedAt ?? new \DateTime());
        $value = (new CustomFormFieldAttribute())->setValue($email);
        $value->setCustomFormAnswer($answer);
        $field = $customForm->getFields()->first();
        self::assertInstanceOf(CustomFormField::class, $field);
        $value->setCustomFormField($field);
        $this->em()->persist($answer);
        $this->em()->persist($value);
        $this->em()->flush();

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function webhookData(CustomFormAnswer $answer): array
    {
        $this->em()->clear();
        $answer = $this->em()->find(CustomFormAnswer::class, $answer->getId()) ?? throw new \LogicException();
        $provider = new readonly class(new MockHttpClient(), new NullLogger()) extends AbstractCustomFormWebhookProvider {
            public function getName(): string
            {
                return 'test';
            }

            public function getDisplayName(): string
            {
                return 'Test';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function sendWebhook(CustomFormAnswer $answer, array $fieldMapping = [], array $extraConfig = []): bool
            {
                return true;
            }

            /**
             * @return array<string, mixed>
             */
            public function map(CustomFormAnswer $answer): array
            {
                return $this->mapAnswerData($answer, []);
            }
        };

        return $provider->map($answer);
    }

    /**
     * @return array{list<string>, list<array{name: string, value: mixed}>} recipient emails and email fields
     */
    private function notify(CustomFormAnswer $answer): array
    {
        $this->em()->clear();
        $notifier = new class implements NotifierInterface {
            /** @var list<array{Notification, list<RecipientInterface>}> */
            public array $sent = [];

            public function send(Notification $notification, RecipientInterface ...$recipients): void
            {
                $this->sent[] = [$notification, array_values($recipients)];
            }
        };
        $handler = new CustomFormAnswerNotifyMessageHandler(
            static::getContainer()->get(CustomFormAnswerRepository::class),
            $this->createMock(FilesystemOperator::class),
            $notifier,
            new NullLogger(),
        );
        $handler(new CustomFormAnswerNotifyMessage((int) $answer->getId(), 'New answer', 'fr'));
        self::assertCount(1, $notifier->sent);
        [$notification, $recipients] = $notifier->sent[0];
        $emails = array_map(fn (RecipientInterface $recipient) => $recipient instanceof Recipient ? $recipient->getEmail() : '', $recipients);
        self::assertInstanceOf(\Symfony\Component\Notifier\Notification\EmailNotificationInterface::class, $notification);
        $email = $notification->asEmailMessage(new Recipient($emails[0] ?? 'x@test.test'))?->getMessage();
        self::assertInstanceOf(NotificationEmail::class, $email);

        return [$emails, $email->getContext()['fields']];
    }

    private function createTranslation(): Translation
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $translation = (new Translation())->setName($this->prefix.'-'.uniqid())->setLocale((string) $locale)->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    private function reload(CustomForm $customForm): CustomForm
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(CustomForm::class, $customForm->getId());
        self::assertInstanceOf(CustomForm::class, $reloaded);

        return $reloaded;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@example.com');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-actor');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): CustomFormManager
    {
        return static::getContainer()->get(CustomFormManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
