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
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Custom form fields (CustomFormManager): created, read, written, moved, translated and deleted as in the
 * back-office; their `crmMapping` is stored in the webhook mapping of the custom form and needs EDIT_WEBHOOK once
 * changed. Persona::ADMIN holds every ROLE_ACCESS_CUSTOMFORMS* role, Persona::EDITOR none.
 */
final class CustomFormFieldsTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Unique prefix of the custom forms of a test. */
    private string $token;

    /** @var list<int> users created by a test */
    private array $users = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apicff'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Fields and translations are deleted in cascade.
        $this->connection()->executeStatement('DELETE FROM custom_forms WHERE name LIKE ?', [$this->token.'%']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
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

    public function testFieldCrudAndMove(): void
    {
        $customForm = $this->createCustomForm();
        $formUri = '/api/admin/custom_forms/'.$customForm;

        // Creation: the name is derived from the label; values are validated as in the back-office.
        $response = $this->send('POST', $formUri.'/fields', Persona::ADMIN, ['label' => 'Email', 'type' => 8, 'required' => true]);
        self::assertResponseStatusCodeSame(201);
        $email = $response->toArray();
        self::assertSame(['email', 8, true, $customForm, null, []], [$email['name'], $email['type'], $email['required'], $email['customForm'], $email['crmMapping'], $email['translations']]);
        $this->send('POST', $formUri.'/fields', Persona::ADMIN, ['label' => 'Email']);
        self::assertSame(['label'], self::paths(self::assertProblemJson(422)));
        $this->send('POST', $formUri.'/fields', Persona::ADMIN, ['label' => 'Nodes', 'type' => 13, 'autocomplete' => 'nope']);
        self::assertSame(['autocomplete', 'type'], self::paths(self::assertProblemJson(422)));
        $result = $this->send('POST', $formUri.'/fields?dryRun=1', Persona::ADMIN, ['label' => 'Dry'])->toArray();
        self::assertSame('dry', $result['changes']['custom_form_fields/new/name']['to']);
        self::assertFalse($this->connection()->fetchOne('SELECT id FROM custom_form_fields WHERE custom_form_id = ? AND name = ?', [$customForm, 'dry']));

        // Batch-compatible: two fields in one atomic batch.
        $batch = self::createClient()->request('POST', '/api/admin/batch', [
            'auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret'],
            'headers' => ['Accept' => 'application/json'],
            'json' => ['operations' => [
                ['method' => 'POST', 'path' => $formUri.'/fields', 'body' => ['label' => 'Phone', 'groupName' => 'contact']],
                ['method' => 'POST', 'path' => $formUri.'/fields', 'body' => ['label' => 'Message', 'type' => 2]],
            ]],
        ])->toArray();
        self::assertSame([201, 201], array_column($batch['results'], 'status'));
        [$phone, $message] = array_column(array_column($batch['results'], 'body'), 'id');

        // The custom form item lists its fields by position.
        $fields = $this->get($formUri)['fields'];
        self::assertSame([$email['id'], $phone, $message], array_column($fields, 'id'));
        self::assertSame(['id' => $phone, 'name' => 'phone', 'label' => 'Phone', 'type' => 0, 'groupName' => 'contact', 'required' => false], $fields[1]);

        // Merge-patch with ETag: the name is fixed (ignored as an unknown property).
        $uri = '/api/admin/custom_form_fields/'.$email['id'];
        $etag = $this->etag($uri);
        $response = $this->send('PATCH', $uri, Persona::ADMIN, ['label' => 'E-mail', 'name' => 'other', 'placeholder' => 'you@example.com'], ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['E-mail', 'email', 'you@example.com'], [$response->toArray()['label'], $response->toArray()['name'], $response->toArray()['placeholder']]);
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);
        $this->send('PATCH', $uri, Persona::ADMIN, ['required' => false], ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $this->send('PATCH', $uri, Persona::ADMIN, ['required' => null, 'type' => 999]);
        self::assertSame(['required', 'type'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri, Persona::ADMIN, ['label' => 'Phone']);
        self::assertSame(['label'], self::paths(self::assertProblemJson(422)));

        // Move with a group change: after the message, into the contact group.
        $result = $this->send('POST', $uri.'/move?dryRun=1', Persona::ADMIN, ['position' => 'after', 'sibling' => $message, 'groupName' => 'contact'])->toArray();
        self::assertSame(['from' => null, 'to' => 'contact'], $result['changes']['custom_form_fields/'.$email['id'].'/groupName']);
        $moved = $this->send('POST', $uri.'/move', Persona::ADMIN, ['position' => 'after', 'sibling' => $message, 'groupName' => 'contact'])->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['contact', 3.0], [$moved['groupName'], (float) $moved['position']]);
        self::assertSame([$phone, $message, $email['id']], array_column($this->get($formUri)['fields'], 'id'));
        self::assertSame('contact', $this->send('POST', $uri.'/move', Persona::ADMIN, ['position' => 'first'])->toArray()['groupName']);
        self::assertSame(null, $this->send('POST', $uri.'/move', Persona::ADMIN, ['position' => 'first', 'groupName' => ''])->toArray()['groupName']);
        $other = $this->send('POST', '/api/admin/custom_forms/'.$this->createCustomForm('Other').'/fields', Persona::ADMIN, ['label' => 'Other'])->toArray();
        $this->send('POST', $uri.'/move', Persona::ADMIN, ['position' => 'before', 'sibling' => $other['id']]);
        self::assertSame(['sibling'], self::paths(self::assertProblemJson(422)));
        $this->send('POST', $uri.'/move', Persona::ADMIN, ['position' => 'before']);
        self::assertSame(['sibling'], self::paths(self::assertProblemJson(422)));

        // History of the field.
        self::assertArrayHasKey('hydra:totalItems', $this->get($uri.'/logs'));

        // Without the custom forms role, the field of an unreadable custom form is a 404.
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::EDITOR)['secret']]);
        self::assertProblemJson(404);
        $this->send('PATCH', $uri, Persona::EDITOR, ['required' => false]);
        self::assertProblemJson(404);
        $this->send('POST', $uri.'/move', Persona::EDITOR, ['position' => 'last']);
        self::assertProblemJson(404);
        $this->send('POST', $formUri.'/fields', Persona::EDITOR, ['label' => 'Denied']);
        self::assertProblemJson(404);

        // Read-only token: dry run only.
        $this->send('PATCH', $uri, Persona::ADMIN, ['required' => false], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['required' => false], readOnly: true)->toArray();
        self::assertSame(['custom_form_fields/'.$email['id'].'/required' => ['from' => true, 'to' => false]], $result['changes']);

        // Deletion needs ROLE_ACCESS_CUSTOMFORMS_DELETE, as in the back-office.
        $this->send('DELETE', $uri, $this->createUser(['ROLE_ACCESS_CUSTOMFORMS']));
        self::assertProblemJson(403);
        $result = $this->send('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertArrayHasKey('custom_form_fields/'.$email['id'].'/name', $result['changes']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertProblemJson(404);
    }

    /**
     * `crmMapping` is stored in the webhook mapping of the custom form: EDIT_WEBHOOK is voted only when it changes.
     */
    public function testCrmMappingIsVotedSeparately(): void
    {
        $customForm = $this->createCustomForm();
        $field = $this->send('POST', '/api/admin/custom_forms/'.$customForm.'/fields', Persona::ADMIN, ['label' => 'Email'])->toArray();
        $uri = '/api/admin/custom_form_fields/'.$field['id'];

        $result = $this->send('PATCH', $uri.'?dryRun=1', Persona::ADMIN, ['crmMapping' => 'EMAIL'])->toArray();
        self::assertSame(['from' => [], 'to' => ['email' => 'EMAIL']], $result['changes']['custom_forms/'.$customForm.'/webhookFieldMapping']);
        self::assertSame('EMAIL', $this->send('PATCH', $uri, Persona::ADMIN, ['crmMapping' => 'EMAIL'])->toArray()['crmMapping']);
        self::assertSame(['email' => 'EMAIL'], $this->get('/api/admin/custom_forms/'.$customForm)['webhook']['fieldMapping']);
        $this->send('PATCH', $uri, Persona::ADMIN, ['crmMapping' => 'not valid!', 'label' => '']);
        self::assertSame(['crmMapping', 'label'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri, Persona::ADMIN, ['crmMapping' => 42]);
        self::assertSame(['crmMapping'], self::paths(self::assertProblemJson(422)));

        // Without EDIT_WEBHOOK: the field is editable, its mapping is not.
        $user = $this->createUser(['ROLE_ACCESS_CUSTOMFORMS']);
        $response = $this->send('PATCH', $uri, $user, ['label' => 'E-mail', 'crmMapping' => 'EMAIL']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['E-mail', 'EMAIL'], [$response->toArray()['label'], $response->toArray()['crmMapping']]);
        $this->send('PATCH', $uri.'?dryRun=1', $user, ['crmMapping' => 'MAIL']);
        self::assertProblemJson(403);
        $this->send('PATCH', $uri, $user, ['label' => 'Mail', 'crmMapping' => null]);
        self::assertProblemJson(403);
        self::assertSame('E-mail', $this->get($uri)['label']);

        self::assertNull($this->send('PATCH', $uri, Persona::ADMIN, ['crmMapping' => ''])->toArray()['crmMapping']);

        // A field created again with the same name does not inherit the mapping of a deleted one.
        $this->send('PATCH', $uri, Persona::ADMIN, ['crmMapping' => 'EMAIL']);
        $this->send('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->send('POST', '/api/admin/custom_forms/'.$customForm.'/fields', Persona::ADMIN, ['label' => 'Email'])->toArray()['crmMapping']);
        self::assertSame([], $this->get('/api/admin/custom_forms/'.$customForm)['webhook']['fieldMapping'] ?? []);
    }

    public function testFieldTranslations(): void
    {
        $customForm = $this->createCustomForm();
        $field = $this->send('POST', '/api/admin/custom_forms/'.$customForm.'/fields', Persona::ADMIN, ['label' => 'Size', 'type' => 15, 'defaultValues' => 'small, large'])->toArray();
        $uri = '/api/admin/custom_form_fields/'.$field['id'];

        $result = $this->send('PATCH', $uri.'/translations/fr?dryRun=1', Persona::ADMIN, ['label' => 'Taille'])->toArray();
        self::assertSame(['custom_form_fields/'.$field['id'].'/translations/fr/label' => ['from' => null, 'to' => 'Taille']], $result['changes']);
        $item = $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['label' => ' Taille ', 'choiceLabels' => ['small' => 'Petit']]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([['locale' => 'fr', 'label' => 'Taille', 'description' => null, 'placeholder' => null, 'choiceLabels' => ['small' => 'Petit']]], $item->toArray()['translations']);
        $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['placeholder' => 'Choisir']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['fr'], array_column($this->get($uri.'/translations')['translations'], 'locale'));

        // Unknown or duplicated choice labels and the default locale are refused; the field of an unreadable custom form is a 404.
        $this->send('PATCH', $uri.'/translations/fr', Persona::ADMIN, ['choiceLabels' => ['huge' => 'Énorme', 'large' => 'small']]);
        self::assertSame(['choiceLabels[huge]', 'choiceLabels[large]'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri.'/translations/en', Persona::ADMIN, ['label' => 'Size']);
        self::assertSame(['translation'], self::paths(self::assertProblemJson(422)));
        $this->send('PATCH', $uri.'/translations/fr', Persona::EDITOR, ['label' => 'Refusé']);
        self::assertProblemJson(404);

        $this->send('DELETE', $uri.'/translations/fr', Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->get($uri)['translations']);
    }

    private function createCustomForm(string $name = 'Contact'): int
    {
        $response = $this->send('POST', '/api/admin/custom_forms', Persona::ADMIN, ['displayName' => $this->token.' '.$name, 'email' => 'contact@test.test']);
        self::assertResponseStatusCodeSame(201);

        return $response->toArray()['id'];
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles): string
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername($this->token.'-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'custom form fields test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    /**
     * @param array<string, mixed> $problem
     *
     * @return list<string> sorted violation paths
     */
    private static function paths(array $problem): array
    {
        $paths = array_column($problem['violations'] ?? [], 'propertyPath');
        sort($paths);

        return $paths;
    }

    /**
     * @param Persona|string        $as      a persona, or a personal token secret
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function send(string $method, string $uri, Persona|string $as, array $body = [], array $headers = [], bool $readOnly = false): ResponseInterface
    {
        $secret = $as instanceof Persona ? self::personaApiToken($as, $readOnly)['secret'] : $as;
        $options = ['auth_bearer' => $secret, 'headers' => $headers];
        if ('DELETE' !== $method) {
            $options['json'] = (object) $body;
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
        }

        return self::createClient()->request($method, $uri, $options);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri): array
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    private function etag(string $uri): string
    {
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
