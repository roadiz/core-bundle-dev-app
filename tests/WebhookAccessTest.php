<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use RZ\Roadiz\CoreBundle\Webhook\Message\WebhookMessage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Back-office webhook pages and actions grant and deny access from the webhooks role, through WebhookManager.
 * The secret is write-only.
 * Custom form webhooks have their own role, which does not give access to webhooks.
 * Triggered webhook messages stay on the in-memory test transport: no request is sent.
 */
final class WebhookAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'webhooks' => ['ROLE_ACCESS_WEBHOOKS'],
        'custom form webhooks' => ['ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int|string}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Webhooks created by requests are looked up by description.
        $created = [];
        foreach ($em->getRepository(Webhook::class)->findAll() as $webhook) {
            if (str_starts_with((string) $webhook->getDescription(), $this->descriptionPrefix())) {
                $created[] = [Webhook::class, (string) $webhook->getId()];
            }
        }
        foreach ([...$created, ...array_reverse($this->created)] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'webhook list' => ['/rz-admin/webhooks'];
        yield 'webhook add' => ['/rz-admin/webhooks/add'];
        yield 'webhook edit' => ['/rz-admin/webhooks/edit/{webhook}'];
        yield 'webhook trigger' => ['/rz-admin/webhooks/trigger/{webhook}'];
        yield 'webhook delete' => ['/rz-admin/webhooks/delete/{webhook}'];
        yield 'webhook bulk delete' => ['/rz-admin/webhooks/bulk-delete'];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromWebhooksRoleOnly(string $page): void
    {
        $url = strtr($page, ['{webhook}' => (string) $this->createWebhook()->getId()]);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles) ? 200 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testEditPageShowsDeleteAndTriggerActionsToGrantedUsers(): void
    {
        $webhook = $this->createWebhook();

        foreach (self::ROLE_SETS as $label => $roles) {
            if (!$this->isGranted($roles)) {
                continue;
            }
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/webhooks/edit/'.$webhook->getId());

            self::assertCount(1, $crawler->filter('[data-action-menu] a[href="/rz-admin/webhooks/delete/'.$webhook->getId().'"]'), $label);
            self::assertCount(1, $crawler->filter('[data-action-menu] a[href="/rz-admin/webhooks/trigger/'.$webhook->getId().'"]'), $label);
            // The secret is write-only: never shown, not even to users granted the webhooks role.
            self::assertSame('password', $crawler->filter('#edit-webhook-form input[name="webhook[secret]"]')->attr('type'), $label);
            self::assertEmpty($crawler->filter('#edit-webhook-form input[name="webhook[secret]"]')->attr('value'), $label);
            self::assertStringNotContainsString('secret-'.$this->token, (string) $this->client->getResponse()->getContent(), $label);
        }
    }

    public function testAddIsGrantedFromWebhooksRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/webhooks/add');
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $description = $this->descriptionPrefix().'-add-'.++$i;
            $form = $crawler->filter('#add-webhook-form')->form([
                'webhook[messageType]' => GenericJsonPostMessageInterface::class,
                'webhook[description]' => $description,
                'webhook[uri]' => 'https://webhook.invalid/hook',
                'webhook[throttleSeconds]' => '60',
            ]);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            self::assertNotNull($this->findWebhook($description), $label);
        }
    }

    public function testEditIsGrantedFromWebhooksRoleOnly(): void
    {
        $webhook = $this->createWebhook();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/webhooks/edit/'.$webhook->getId());
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $description = $this->descriptionPrefix().'-edited-'.uniqid();
            $form = $crawler->filter('#edit-webhook-form')->form(['webhook[description]' => $description]);
            $this->client->submit($form);

            self::assertResponseRedirects(null, 302, $label);
            // An empty secret field keeps the secret.
            self::assertSame('secret-'.$this->token, $this->findWebhook($description)?->getSecret(), $label);
        }
    }

    public function testSecretIsReplacedOrRemovedFromTheEditForm(): void
    {
        $webhook = $this->createWebhook();
        $url = '/rz-admin/webhooks/edit/'.$webhook->getId();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_WEBHOOKS']), 'main');

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('#edit-webhook-form')->form(['webhook[secret]' => 'replaced-'.$this->token]));
        self::assertResponseRedirects($url);
        self::assertSame('replaced-'.$this->token, $this->findWebhook((string) $webhook->getDescription())?->getSecret());

        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('#edit-webhook-form')->form();
        $form['webhook[removeSecret]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects($url);
        self::assertNull($this->findWebhook((string) $webhook->getDescription())?->getSecret());

        // Without a secret, there is nothing to remove.
        $crawler = $this->client->request('GET', $url);
        self::assertCount(0, $crawler->filter('input[name="webhook[removeSecret]"]'));
    }

    public function testTriggerTooEarlyIsAFormErrorWithoutMessage(): void
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $webhook = $this->createWebhook();
        $webhook->setLastTriggeredAt(new \DateTime());
        $this->em()->flush();
        $transport->reset();

        $this->client->loginUser($this->createUser(['ROLE_ACCESS_WEBHOOKS']), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/webhooks/trigger/'.$webhook->getId());
        $this->client->submit($crawler->filter('form[name="form"]')->form());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="form"] ul.errors li');
        self::assertCount(0, $transport->getSent());
    }

    public function testTriggerIsGrantedFromWebhooksRoleOnly(): void
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        foreach (self::ROLE_SETS as $label => $roles) {
            $webhook = $this->createWebhook();
            $transport->reset();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/webhooks/trigger/'.$webhook->getId());
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                $this->client->request('POST', '/rz-admin/webhooks/trigger/'.$webhook->getId(), ['form' => []]);
                self::assertResponseStatusCodeSame(403, $label);
                self::assertCount(0, $transport->getSent(), $label);
                self::assertNull($this->findWebhook((string) $webhook->getDescription())?->getLastTriggeredAt(), $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/webhooks', 302, $label);
            self::assertCount(1, $transport->getSent(), $label);
            self::assertInstanceOf(WebhookMessage::class, $transport->getSent()[0]->getMessage(), $label);
            self::assertNotNull($this->findWebhook((string) $webhook->getDescription())?->getLastTriggeredAt(), $label);
        }
    }

    public function testDeleteIsGrantedFromWebhooksRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $webhook = $this->createWebhook();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/webhooks/delete/'.$webhook->getId());
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('form[name="form"]')->form());

            self::assertResponseRedirects('/rz-admin/webhooks', 302, $label);
            self::assertNull($this->findWebhook((string) $webhook->getDescription()), $label);
        }
    }

    public function testBulkDeleteIsGrantedFromWebhooksRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $webhook = $this->createWebhook();
            $this->client->loginUser($this->createUser($roles), 'main');
            // The listing renders the bulk form, with the CSRF token shared by its confirmation form.
            $crawler = $this->client->request('GET', '/rz-admin/webhooks');
            $tokenField = $crawler->filter('input[name="bulk-delete[_token]"]');
            $this->client->request('POST', '/rz-admin/webhooks/bulk-delete', [
                'bulk-delete' => [
                    'id' => json_encode([(string) $webhook->getId()], flags: JSON_THROW_ON_ERROR),
                    '_token' => $tokenField->count() > 0 ? $tokenField->attr('value') : '',
                ],
            ]);

            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                self::assertNotNull($this->findWebhook((string) $webhook->getDescription()), $label);
                continue;
            }
            self::assertResponseRedirects('/rz-admin/webhooks', 302, $label);
            self::assertNull($this->findWebhook((string) $webhook->getDescription()), $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || \in_array('ROLE_ACCESS_WEBHOOKS', $roles, true);
    }

    private function descriptionPrefix(): string
    {
        return 'webhook-access-'.$this->token;
    }

    private function findWebhook(string $description): ?Webhook
    {
        $this->em()->clear();

        return $this->em()->getRepository(Webhook::class)->findOneBy(['description' => $description]);
    }

    private function createWebhook(): Webhook
    {
        $webhook = new Webhook();
        $webhook->setDescription($this->descriptionPrefix().'-'.uniqid());
        $webhook->setMessageType(GenericJsonPostMessageInterface::class);
        $webhook->setUri('https://webhook.invalid/hook');
        $webhook->setSecret('secret-'.$this->token);
        $webhook->setThrottleSeconds(60);
        $this->em()->persist($webhook);
        $this->em()->flush();
        $this->created[] = [Webhook::class, (string) $webhook->getId()];

        return $webhook;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('webhook-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
