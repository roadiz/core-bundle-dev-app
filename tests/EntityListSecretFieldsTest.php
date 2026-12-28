<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use RZ\Roadiz\ApiBundle\Entity\ApiAuthorizationCode;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\ListManager\EntityListManager;
use RZ\Roadiz\CoreBundle\Repository\EntityRepository;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use RZ\Roadiz\UserBundle\Entity\UserValidationToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Entity listings never search nor sort on secret fields, e.g. the webhook secret.
 */
final class EntityListSecretFieldsTest extends KernelTestCase
{
    use DoctrineTrait;

    private string $token;

    /** @var list<Webhook> */
    private array $webhooks = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = substr(md5(uniqid('', true)), 0, 10);
        // Listed first by description, last by secret.
        $this->webhooks[] = $this->createWebhook('a', 'z');
        $this->webhooks[] = $this->createWebhook('z', 'a');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        foreach ($this->webhooks as $webhook) {
            $em->remove($em->find(Webhook::class, $webhook->getId()) ?? $webhook);
        }
        $em->flush();

        parent::tearDown();
    }

    public function testSearchIgnoresSecret(): void
    {
        self::assertSame(0, $this->list(['search' => 'secret-'.$this->token])->getItemCount());
        self::assertSame(2, $this->list(['search' => 'webhook-'.$this->token])->getItemCount());
    }

    public function testSortIgnoresSecret(): void
    {
        $first = $this->list(['field' => 'secret', 'ordering' => 'asc'], true)->getEntities()[0];
        self::assertSame($this->webhooks[0]->getId(), $first->getId());

        $first = $this->list(['field' => 'description', 'ordering' => 'desc'], true)->getEntities()[0];
        self::assertSame($this->webhooks[1]->getId(), $first->getId());
    }

    public function testEveryStoredSecretIsASecretField(): void
    {
        foreach ([
            CustomForm::class => ['webhookExtraConfig'],
            TwoFactorUser::class => ['secret', 'backupCodes'],
            User::class => ['password', 'confirmationToken'],
            Realm::class => ['plainPassword'],
            UserValidationToken::class => ['token'],
            ApiToken::class => ['secretHash', 'refreshHash', 'sealedSuccessor'],
            ApiAuthorizationCode::class => ['codeHash'],
            Webhook::class => ['secret'],
        ] as $class => $fields) {
            foreach ($fields as $field) {
                self::assertTrue($this->em()->getClassMetadata($class)->hasField($field), $class.'::$'.$field);
                self::assertTrue(EntityRepository::isSecretField($field), $class.'::$'.$field);
            }
        }
    }

    /**
     * @param array<string, string> $query
     * @param bool                  $onlyCreated Restrict to the webhooks of this test (search patterns are unique already)
     *
     * @return EntityListManager<Webhook>
     */
    private function list(array $query, bool $onlyCreated = false): EntityListManager
    {
        $listManager = new EntityListManager(
            new Request($query),
            $this->em(),
            Webhook::class,
            $onlyCreated ? ['id' => array_map(fn (Webhook $webhook) => $webhook->getId(), $this->webhooks)] : [],
            ['description' => 'ASC'],
        );
        $listManager->handle();

        return $listManager;
    }

    private function createWebhook(string $description, string $secret): Webhook
    {
        $webhook = (new Webhook())
            ->setDescription('webhook-'.$this->token.'-'.$description)
            ->setUri('https://example.test/hook')
            ->setSecret('secret-'.$this->token.'-'.$secret);
        $this->em()->persist($webhook);
        $this->em()->flush();

        return $webhook;
    }
}
