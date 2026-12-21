<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * `POST /api/admin/{custom_forms|attributes|webhooks}/bulk/delete`: each selected item is deleted through its Core
 * manager (CustomFormManager, AttributeManager, WebhookManager), refused items are left unchanged and unknown ids are
 * only counted.
 */
final class BulkDeletesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private string $token;
    /** @var list<int> */
    private array $users = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apibulkdel'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        // Fields, answers and translations are deleted in cascade.
        $connection->executeStatement('DELETE FROM custom_forms WHERE name LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM attributes WHERE code LIKE ?', [$this->token.'%']);
        $connection->executeStatement('DELETE FROM webhooks WHERE description LIKE ?', [$this->token.'%']);
        $em = $this->em();
        $em->clear();
        foreach ($this->users as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * A custom form with answers needs the answers deletion role: refused without it, its answers counted as a
     * warning when accepted.
     */
    public function testCustomForms(): void
    {
        $empty = $this->createCustomForm('empty');
        $answered = $this->createCustomForm('answered');
        $em = $this->em();
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($em->getReference(CustomForm::class, $answered));
        $answer->setIp('198.51.100.7');
        $em->persist($answer);
        $em->flush();
        $bulk = '/api/admin/custom_forms/bulk/delete';

        $this->bulk($bulk, self::personaApiToken(Persona::EDITOR)['secret'], ['ids' => [$empty]]);
        self::assertProblemJson(403);

        $withoutAnswersRole = $this->createUser(['ROLE_ACCESS_CUSTOMFORMS']);
        $result = $this->bulk($bulk.'?dryRun=1', $withoutAnswersRole, ['ids' => [$empty, $answered, 999999999]]);
        self::assertSame([true, 3, 1, 2, [$answered]], [$result['dryRun'], $result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame(['custom_forms/'.$empty.'/name'], array_keys($result['changes']));
        self::assertSame(2, $this->stored('custom_forms'));

        $result = $this->bulk($bulk.'?dryRun=1', self::personaApiToken(Persona::ADMIN, readOnly: true)['secret'], ['filters' => ['search' => $this->token]]);
        self::assertSame([2, 2], [$result['matched'], $result['accepted']]);
        self::assertCount(1, $result['warnings']);

        $result = $this->bulk($bulk, self::personaApiToken(Persona::ADMIN)['secret'], ['ids' => [$empty, $answered]]);
        self::assertSame([false, 2], [$result['dryRun'], $result['accepted']]);
        self::assertSame(0, $this->stored('custom_forms'));
    }

    public function testAttributes(): void
    {
        $em = $this->em();
        $ids = [];
        foreach (['first', 'second'] as $name) {
            $attribute = (new Attribute())->setCode($this->token.'-'.$name);
            $em->persist($attribute);
            $em->flush();
            $ids[] = (int) $attribute->getId();
        }
        $bulk = '/api/admin/attributes/bulk/delete';

        $this->bulk($bulk, self::personaApiToken(Persona::EDITOR)['secret'], ['ids' => $ids]);
        self::assertProblemJson(403);
        // Without ROLE_ACCESS_ATTRIBUTES_DELETE: every attribute refused.
        $result = $this->bulk($bulk, $this->createUser(['ROLE_ACCESS_ATTRIBUTES']), ['ids' => $ids]);
        self::assertSame([2, 0, $ids], [$result['matched'], $result['accepted'], $result['refusedIds']]);

        $admin = self::personaApiToken(Persona::ADMIN)['secret'];
        $result = $this->bulk($bulk.'?dryRun=1', $admin, ['ids' => [...$ids, 999999999]]);
        self::assertSame([3, 2, 1, []], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertSame(['attributes/'.$ids[0].'/code', 'attributes/'.$ids[1].'/code'], array_keys($result['changes']));
        self::assertSame(2, $this->stored('attributes'));

        $result = $this->bulk($bulk, $admin, ['filters' => ['search' => $this->token]]);
        self::assertSame(2, $result['accepted']);
        self::assertSame(0, $this->stored('attributes'));
    }

    /**
     * Webhooks are selected by UUID; ROLE_ACCESS_WEBHOOKS is an administration role.
     */
    public function testWebhooks(): void
    {
        $admin = self::personaApiToken(Persona::ADMIN)['secret'];
        $ids = [];
        foreach (['first', 'second'] as $name) {
            $response = self::createClient()->request('POST', '/api/admin/webhooks', ['auth_bearer' => $admin, 'json' => [
                'messageType' => GenericJsonPostMessageInterface::class,
                'description' => $this->token.' '.$name,
                'uri' => 'https://webhook.invalid/hook',
            ]]);
            self::assertResponseStatusCodeSame(201);
            $ids[] = $response->toArray()['id'];
        }
        $bulk = '/api/admin/webhooks/bulk/delete';

        $this->bulk($bulk, self::personaApiToken(Persona::EDITOR)['secret'], ['ids' => $ids]);
        self::assertProblemJson(403);
        $this->bulk($bulk.'?dryRun=1', self::personaApiToken(Persona::SUPERADMIN, administration: false)['secret'], ['ids' => $ids]);
        self::assertProblemJson(403);
        $this->bulk($bulk, $admin, ['ids' => [$ids[0], 12]]);
        self::assertProblemJson(422);

        $result = $this->bulk($bulk.'?dryRun=1', $admin, ['ids' => [...$ids, '00000000-0000-4000-8000-000000000000']]);
        self::assertSame([3, 2, 1, []], [$result['matched'], $result['accepted'], $result['refused'], $result['refusedIds']]);
        self::assertEqualsCanonicalizing(['webhooks/'.$ids[0].'/uri', 'webhooks/'.$ids[1].'/uri'], array_keys($result['changes']));
        self::assertSame(2, $this->stored('webhooks'));

        $result = $this->bulk($bulk, $admin, ['ids' => $ids]);
        self::assertSame(2, $result['accepted']);
        self::assertSame(0, $this->stored('webhooks'));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the result, empty for an error
     */
    private function bulk(string $uri, string $secret, array $body): array
    {
        $response = self::createClient()->request('POST', $uri, [
            'auth_bearer' => $secret,
            'headers' => ['Accept' => 'application/ld+json'],
            'json' => $body,
        ]);

        return $response->getStatusCode() < 300 ? $response->toArray() : [];
    }

    private function createCustomForm(string $name): int
    {
        $em = $this->em();
        $customForm = (new CustomForm())->setDisplayName($this->token.' '.$name);
        $em->persist($customForm);
        $em->flush();

        return (int) $customForm->getId();
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles): string
    {
        $em = $this->em();
        $user = new User();
        $user->setUsername($this->token.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();
        $this->users[] = (int) $user->getId();

        return self::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'bulk deletes test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function stored(string $table): int
    {
        $column = ['custom_forms' => 'name', 'attributes' => 'code', 'webhooks' => 'description'][$table];

        return (int) $this->connection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE %s LIKE ?', $table, $column), [$this->token.'%']);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
