<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use Zenstruck\Foundry\Test\Factories;

/**
 * `/api/admin/nodes/{id}/attribute_values` (NodeAttributeManager): the node is read as the node item (404 outside the
 * chroot), then EDIT_ATTRIBUTE is voted; an attribute value is looked up among those of the node (else 404). The node
 * item lists them in `attributeValues`, so the writes check `If-Match` against its ETag.
 */
final class NodeAttributeValuesTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** @var list<int> */
    private array $users = [];
    /** @var list<int> */
    private array $nodes = [];
    /** @var list<array{class-string, int}> attributes and realms */
    private array $created = [];
    private int $maxLogId = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->maxLogId = (int) $this->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Users first (their chroot is one of the nodes), then nodes and their attribute values.
        foreach ([
            ...array_map(fn (int $id) => [User::class, $id], $this->users),
            ...array_map(fn (int $id) => [Node::class, $id], array_reverse($this->nodes)),
            ...$this->created,
        ] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        $em->getConnection()->executeStatement('DELETE FROM log WHERE id > ?', [$this->maxLogId]);

        parent::tearDown();
    }

    public function testAddSetResetMoveAndRemove(): void
    {
        $node = $this->createNode('Article');
        $label = $this->createAttribute(AttributeInterface::STRING_T);
        $size = $this->createAttribute(AttributeInterface::ENUM_T, ['small', 'large']);
        $uri = '/api/admin/nodes/'.$node.'/attribute_values';

        $this->post($uri, Persona::ADMIN, ['attribute' => $label]);
        self::assertResponseStatusCodeSame(201);
        $item = $this->post($uri, Persona::ADMIN, ['attribute' => $size]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$label, $size], array_column($item['attributeValues'], 'attribute'));
        [$first, $second] = array_column($item['attributeValues'], 'id');
        self::assertSame(['id', 'attribute', 'code', 'type', 'realm', 'values'], array_keys($item['attributeValues'][0]));
        self::assertSame([], $item['attributeValues'][0]['values']);

        $item = $this->patch($uri.'/'.$first, Persona::ADMIN, ['values' => ['en' => 'Blue', 'fr' => 'Bleu']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['en' => 'Blue', 'fr' => 'Bleu'], $item['attributeValues'][0]['values']);

        // Enum values are among the options of their translation.
        $this->patch($uri.'/'.$second, Persona::ADMIN, ['values' => ['en' => 'medium']]);
        self::assertSame(['values.en'], array_column($this->violations(422), 'propertyPath'));
        $this->patch($uri.'/'.$second, Persona::ADMIN, ['values' => ['en' => 'large']]);
        self::assertResponseStatusCodeSame(200);

        // `null` resets one translation, the others stay; the whole patch is one transaction.
        $item = $this->patch($uri.'/'.$first, Persona::ADMIN, ['values' => ['fr' => null]]);
        self::assertSame(['en' => 'Blue'], $item['attributeValues'][0]['values']);
        $this->patch($uri.'/'.$first, Persona::ADMIN, ['values' => ['en' => 'Red', 'fr' => str_repeat('x', 255)]]);
        self::assertSame(['values.fr'], array_column($this->violations(422), 'propertyPath'));
        self::assertSame(['en' => 'Blue'], $this->get('/api/admin/nodes/'.$node, Persona::ADMIN)['attributeValues'][0]['values']);

        // Relative moves, among the values of the node only.
        $item = $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'before', 'sibling' => $first]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$second, $first], array_column($item['attributeValues'], 'id'));
        $item = $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'last']);
        self::assertSame([$first, $second], array_column($item['attributeValues'], 'id'));
        $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'after', 'sibling' => $second]);
        self::assertProblemJson(422);
        $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'after', 'sibling' => $this->attributeValueOfAnotherNode($label)]);
        self::assertSame(['sibling'], array_column($this->violations(422), 'propertyPath'));
        $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'before']);
        self::assertSame(['sibling'], array_column($this->violations(422), 'propertyPath'));
        $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'middle']);
        self::assertSame(['position'], array_column($this->violations(422), 'propertyPath'));
        $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['position' => 'before', 'sibling' => 'abc']);
        self::assertProblemJson(400);
        $this->post($uri.'/'.$second.'/move', Persona::ADMIN, ['sibling' => $first]);
        self::assertProblemJson(400);

        $this->delete($uri.'/'.$first, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([$second], array_column($this->get('/api/admin/nodes/'.$node, Persona::ADMIN)['attributeValues'], 'id'));
    }

    public function testValuesAreTypedAndLocalesKnown(): void
    {
        $node = $this->createNode('Article');
        $count = $this->createAttribute(AttributeInterface::INTEGER_T);
        $date = $this->createAttribute(AttributeInterface::DATE_T);
        $uri = '/api/admin/nodes/'.$node.'/attribute_values';
        $this->post($uri, Persona::ADMIN, ['attribute' => $count]);
        [$countValue, $dateValue] = array_column($this->post($uri, Persona::ADMIN, ['attribute' => $date])['attributeValues'], 'id');

        $this->patch($uri.'/'.$countValue, Persona::ADMIN, ['values' => ['en' => '12', 'xx' => 12]]);
        self::assertSame(['values.en', 'values.xx'], array_column($this->violations(422), 'propertyPath'));
        $this->patch($uri.'/'.$dateValue, Persona::ADMIN, ['values' => ['en' => 'not a date']]);
        self::assertSame(['values.en'], array_column($this->violations(422), 'propertyPath'));
        $this->patch($uri.'/'.$countValue, Persona::ADMIN, ['values' => ['en', 12]]);
        self::assertProblemJson(400);

        $this->patch($uri.'/'.$countValue, Persona::ADMIN, ['values' => ['en' => 12]]);
        $item = $this->patch($uri.'/'.$dateValue, Persona::ADMIN, ['values' => ['en' => '2026-05-01']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([['en' => 12], ['en' => (new \DateTime('2026-05-01'))->format(\DateTimeInterface::ATOM)]], array_column($item['attributeValues'], 'values'));

        // An offset is converted to the server timezone: the same instant is read back.
        $moment = $this->createAttribute(AttributeInterface::DATETIME_T);
        $momentValue = array_column($this->post($uri, Persona::ADMIN, ['attribute' => $moment])['attributeValues'], 'id')[2];
        $item = $this->patch($uri.'/'.$momentValue, Persona::ADMIN, ['values' => ['en' => '2026-05-01T08:00:00Z']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            (new \DateTimeImmutable('2026-05-01T08:00:00Z'))->getTimestamp(),
            (new \DateTimeImmutable($item['attributeValues'][2]['values']['en']))->getTimestamp(),
        );

        // A percent is read back as a string: sending it back is accepted.
        $percent = $this->createAttribute(AttributeInterface::PERCENT_T);
        $percentValue = array_column($this->post($uri, Persona::ADMIN, ['attribute' => $percent])['attributeValues'], 'id')[3];
        $this->patch($uri.'/'.$percentValue, Persona::ADMIN, ['values' => ['en' => '12.5']]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testRealmIsSharedByTranslations(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/attribute_values';
        $id = $this->post($uri, Persona::ADMIN, ['attribute' => $this->createAttribute(AttributeInterface::STRING_T)])['attributeValues'][0]['id'];
        $realm = $this->createRealm();

        $item = $this->patch($uri.'/'.$id, Persona::ADMIN, ['realm' => $realm]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($realm, $item['attributeValues'][0]['realm']);
        $item = $this->patch($uri.'/'.$id, Persona::ADMIN, ['values' => ['en' => 'Kept']]);
        self::assertSame([$realm, ['en' => 'Kept']], [$item['attributeValues'][0]['realm'], $item['attributeValues'][0]['values']]);
        $item = $this->patch($uri.'/'.$id, Persona::ADMIN, ['realm' => null]);
        self::assertSame([null, ['en' => 'Kept']], [$item['attributeValues'][0]['realm'], $item['attributeValues'][0]['values']]);

        $this->patch($uri.'/'.$id, Persona::ADMIN, ['realm' => 999999999]);
        self::assertProblemJson(404);
    }

    public function testAttributeValueOfAnotherNodeIs404(): void
    {
        $attribute = $this->createAttribute(AttributeInterface::STRING_T);
        $other = $this->attributeValueOfAnotherNode($attribute);
        $uri = '/api/admin/nodes/'.$this->createNode('Article').'/attribute_values/'.$other;

        $this->patch($uri, Persona::ADMIN, ['values' => ['en' => 'x']]);
        self::assertProblemJson(404);
        $this->post($uri.'/move', Persona::ADMIN, ['position' => 'first']);
        self::assertProblemJson(404);
        $this->delete($uri, Persona::ADMIN);
        self::assertProblemJson(404);
        $this->post('/api/admin/nodes/'.$this->createNode('Article').'/attribute_values', Persona::ADMIN, ['attribute' => 999999999]);
        self::assertProblemJson(404);
    }

    public function testRightsReadOnlyTokensAndChroot(): void
    {
        $node = $this->createNode('Article');
        $attribute = $this->createAttribute(AttributeInterface::STRING_T);
        $uri = '/api/admin/nodes/'.$node.'/attribute_values';

        // EDIT_ATTRIBUTE needs ROLE_ACCESS_NODE_ATTRIBUTES.
        $this->post($uri, Persona::EDITOR, ['attribute' => $attribute]);
        self::assertProblemJson(403);
        $this->post($uri, Persona::ADMIN, ['attribute' => $attribute], readOnly: true);
        self::assertProblemJson(403);
        $result = $this->post($uri.'?dryRun=1', Persona::ADMIN, ['attribute' => $attribute], readOnly: true);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['nodes/'.$node.'/attribute_values/new/attribute'], array_keys($result['changes']));
        self::assertSame([], $this->get('/api/admin/nodes/'.$node, Persona::ADMIN)['attributeValues']);

        // A node-type without attributes.
        $this->post('/api/admin/nodes/'.$this->createNode('Neutral').'/attribute_values', Persona::ADMIN, ['attribute' => $attribute]);
        self::assertProblemJson(422);

        $chroot = $this->createNode('Article');
        $inside = $this->createNode('Article', $chroot);
        $secret = $this->createUser(['ROLE_ACCESS_NODES', 'ROLE_ACCESS_NODE_ATTRIBUTES'], $chroot);
        $this->post($uri, $secret, ['attribute' => $attribute]);
        self::assertProblemJson(404);
        $this->post('/api/admin/nodes/'.$inside.'/attribute_values', $secret, ['attribute' => $attribute]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testIfMatchUsesTheNodeETag(): void
    {
        $node = $this->createNode('Article');
        $uri = '/api/admin/nodes/'.$node.'/attribute_values';
        $id = $this->post($uri, Persona::ADMIN, ['attribute' => $this->createAttribute(AttributeInterface::STRING_T)])['attributeValues'][0]['id'];
        $etag = $this->etag('/api/admin/nodes/'.$node);

        $this->patch($uri.'/'.$id, Persona::ADMIN, ['values' => ['en' => 'Stale']], headers: ['If-Match' => '"stale"']);
        self::assertProblemJson(412);
        $this->patch($uri.'/'.$id, Persona::ADMIN, ['values' => ['en' => 'Fresh']], headers: ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $updated = self::getClient()?->getResponse()?->headers->get('etag');
        self::assertNotSame($etag, $updated);
        self::assertSame($updated, $this->etag('/api/admin/nodes/'.$node));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function violations(int $status): array
    {
        return self::assertProblemJson($status)['violations'] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $uri, Persona $persona): array
    {
        $this->em()->clear();

        return self::createClient()->request('GET', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    private function etag(string $uri): string
    {
        $this->em()->clear();
        $response = self::createClient()->request('GET', $uri, ['auth_bearer' => self::personaApiToken(Persona::ADMIN)['secret']]);
        self::assertResponseIsSuccessful();

        return $response->getHeaders()['etag'][0] ?? '';
    }

    /**
     * @param Persona|string       $persona a persona, or a personal token secret
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(string $uri, Persona|string $persona, array $body, bool $readOnly = false): array
    {
        $this->em()->clear();

        return self::createClient()->request('POST', $uri, [
            'auth_bearer' => $persona instanceof Persona ? self::personaApiToken($persona, $readOnly)['secret'] : $persona,
            'headers' => ['Accept' => 'application/json'],
            'json' => $body,
        ])->toArray(false);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function patch(string $uri, Persona $persona, array $body, array $headers = []): array
    {
        $this->em()->clear();

        return self::createClient()->request('PATCH', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/merge-patch+json', ...$headers],
            'body' => json_encode((object) $body, \JSON_THROW_ON_ERROR),
        ])->toArray(false);
    }

    private function delete(string $uri, Persona $persona): void
    {
        $this->em()->clear();
        self::createClient()->request('DELETE', $uri, [
            'auth_bearer' => self::personaApiToken($persona)['secret'],
            'headers' => ['Accept' => 'application/json'],
        ])->getStatusCode();
    }

    private function attributeValueOfAnotherNode(int $attribute): int
    {
        $item = $this->post('/api/admin/nodes/'.$this->createNode('Article').'/attribute_values', Persona::ADMIN, ['attribute' => $attribute]);
        self::assertResponseStatusCodeSame(201);

        return $item['attributeValues'][0]['id'];
    }

    /**
     * @param list<string>|null $options options in English
     */
    private function createAttribute(int $type, ?array $options = null): int
    {
        $attribute = (new Attribute())->setCode('api_attribute_'.uniqid())->setType($type);
        $translation = (new AttributeTranslation())->setAttribute($attribute)->setTranslation($this->translation('en'))->setLabel('API attribute')->setOptions($options);
        $attribute->getAttributeTranslations()->add($translation);
        $this->em()->persist($attribute);
        $this->em()->flush();
        $this->created[] = [Attribute::class, (int) $attribute->getId()];

        return (int) $attribute->getId();
    }

    private function createRealm(): int
    {
        $realm = (new Realm())->setName('API realm '.uniqid())->setType(RealmInterface::TYPE_ROLE)->setRole('ROLE_API_REALM_TEST');
        $this->em()->persist($realm);
        $this->em()->flush();
        $this->created[] = [Realm::class, (int) $realm->getId()];

        return (int) $realm->getId();
    }

    /**
     * @param list<string> $roles
     *
     * @return string personal token secret
     */
    private function createUser(array $roles, ?int $chroot = null): string
    {
        $user = new User();
        $user->setUsername('node-attributes-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $user->setChroot(null !== $chroot ? $this->em()->find(Node::class, $chroot) : null);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->users[] = (int) $user->getId();

        return static::getContainer()->get(ApiTokenIssuer::class)->issue($user, 'node attributes test', ApiTokenOrigin::CONSOLE, false)['secret'];
    }

    private function createNode(string $nodeType, ?int $parent = null): int
    {
        $container = static::getContainer();
        $type = $container->get(NodeTypes::class)->get($nodeType);
        self::assertNotNull($type);
        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $type,
            translation: $this->translation('en'),
            parent: null !== $parent ? $this->em()->find(Node::class, $parent) : null,
            flush: true,
        );
        $id = (int) $source->getNode()->getId();
        $this->nodes[] = $id;

        return $id;
    }

    private function translation(string $locale): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
