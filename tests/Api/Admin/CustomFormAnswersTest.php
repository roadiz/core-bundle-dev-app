<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\DBAL\ArrayParameterType;
use Monolog\Handler\TestHandler;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Custom form answers (CustomFormManager): personal data read only with CustomFormAnswerVoter::READ (404 otherwise),
 * processed idempotently and logged, deleted one by one or in bulk, exported as CSV with formulas escaped.
 * Persona::ADMIN holds ROLE_ACCESS_CUSTOMFORMS(_DELETE), Persona::EDITOR does not.
 */
final class CustomFormAnswersTest extends ApiTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    private const string IP = '198.51.100.77';
    private const string FORMULA = '=cmd|calc';

    private string $token;
    /** @var list<int> */
    private array $customForms = [];
    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->token = 'apicfa'.substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->connection();
        $answers = $connection->fetchFirstColumn('SELECT id FROM custom_form_answers WHERE custom_form_id IN (:ids)', ['ids' => [0, ...$this->customForms]], ['ids' => ArrayParameterType::INTEGER]);
        $connection->executeStatement('DELETE FROM log WHERE entity_class = :class AND entity_id IN (:ids)', ['class' => CustomFormAnswer::class, 'ids' => array_map('strval', [0, ...$answers])], ['ids' => ArrayParameterType::STRING]);
        $connection->executeStatement('DELETE FROM log WHERE entity_class = :class AND entity_id IN (:ids)', ['class' => CustomForm::class, 'ids' => array_map('strval', [0, ...$this->customForms])], ['ids' => ArrayParameterType::STRING]);
        $connection->executeStatement('DELETE FROM custom_forms WHERE id IN (:ids)', ['ids' => [0, ...$this->customForms]], ['ids' => ArrayParameterType::INTEGER]);
        $connection->executeStatement('DELETE FROM documents WHERE id IN (:ids)', ['ids' => [0, ...$this->documents]], ['ids' => ArrayParameterType::INTEGER]);

        parent::tearDown();
    }

    public function testPersonalDataIsOnlyReadWithReadRight(): void
    {
        [$customForm, $fr] = $this->createAnswer('fr', 'jane@example.com', self::FORMULA, private: true);
        [, $en] = $this->createAnswer('en', 'john@example.com', 'hello', $customForm);
        $collection = '/api/admin/custom_forms/'.$customForm->getId().'/answers';

        // Without ROLE_ACCESS_CUSTOMFORMS: the answer and the custom form are not revealed.
        $this->request('GET', '/api/admin/custom_form_answers/'.$fr, Persona::EDITOR);
        self::assertProblemJson(404);
        $this->request('GET', '/api/admin/custom_forms/'.$customForm->getId().'/answers/export', Persona::EDITOR);
        self::assertProblemJson(404);
        $this->request('GET', $collection, Persona::EDITOR);
        self::assertProblemJson(403);
        $this->request('GET', '/api/admin/custom_forms/999999999/answers', Persona::ADMIN);
        self::assertProblemJson(404);

        // The listing: latest first, without values; the locale filter.
        $list = $this->request('GET', $collection, Persona::ADMIN)->toArray();
        self::assertSame([$en, $fr], array_column($list['hydra:member'], 'id'));
        self::assertNull($list['hydra:member'][0]['values']);
        self::assertSame('/api/admin/custom_forms/'.$customForm->getId(), $list['hydra:member'][0]['customForm']);
        self::assertSame([$fr], array_column($this->request('GET', $collection.'?locale=fr', Persona::ADMIN)->toArray()['hydra:member'], 'id'));
        // Counted on the custom form, without changing its ETag.
        $forms = $this->request('GET', '/api/admin/custom_forms?search='.$this->token, Persona::ADMIN)->toArray()['hydra:member'];
        self::assertSame([$customForm->getId() => 2], array_column($forms, 'answerCount', 'id'));
        $form = '/api/admin/custom_forms/'.$customForm->getId();
        $etag = $this->etag($form);
        self::assertSame([], $this->request('GET', $collection.'?processed=true', Persona::ADMIN)->toArray()['hydra:member']);
        self::assertSame([$fr], array_column($this->request('GET', $collection.'?order[id]=asc&itemsPerPage=1', Persona::ADMIN)->toArray()['hydra:member'], 'id'));
        $this->request('GET', $collection.'?processed=maybe', Persona::ADMIN);
        self::assertProblemJson(400);

        // The item: values by field, attachments as references, never as paths or URLs.
        $response = $this->request('GET', '/api/admin/custom_form_answers/'.$fr, Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        $answer = $response->toArray();
        self::assertSame(self::IP, $answer['ip']);
        self::assertSame('jane@example.com', $answer['email']);
        self::assertSame('fr', $answer['locale']);
        self::assertNull($answer['processedAt']);
        $values = array_column($answer['values'], null, 'name');
        self::assertSame(self::FORMULA, $values['message']['value']);
        self::assertNull($values['file']['value']);
        self::assertSame('', $values['date']['value'], 'An empty date is not the current date.');
        self::assertSame([$this->documents[0]], array_column($values['file']['documents'], 'id'));
        self::assertSame(['id', 'label', 'labelLocale', 'accessible'], array_keys($values['file']['documents'][0]));
        self::assertStringNotContainsString('apitest/', $response->getContent());
        self::assertNotSame('', $response->getHeaders()['etag'][0] ?? '');

        $this->connection()->executeStatement('DELETE FROM custom_form_answers WHERE id = ?', [$en]);
        self::assertSame(1, $this->request('GET', $form, Persona::ADMIN)->toArray()['answerCount']);
        self::assertSame($etag, $this->etag($form));
    }

    public function testProcessingIsIdempotentAndLogged(): void
    {
        [, $id] = $this->createAnswer('fr', 'jane@example.com', 'secret value');
        $uri = '/api/admin/custom_form_answers/'.$id;
        $etag = $this->etag($uri);

        // A read-only token may only dry run.
        $this->request('POST', $uri.'/process', Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);
        $result = $this->request('POST', $uri.'/process?dryRun=1', Persona::ADMIN, readOnly: true)->toArray();
        self::assertSame(['custom_form_answers/'.$id.'/processed' => ['from' => false, 'to' => true]], $result['changes']);
        self::assertNull($this->connection()->fetchOne('SELECT processed_at FROM custom_form_answers WHERE id = ?', [$id]));
        $this->request('POST', $uri.'/process', Persona::EDITOR);
        self::assertProblemJson(404);

        $response = $this->request('POST', $uri.'/process', Persona::ADMIN, headers: ['If-Match' => $etag]);
        self::assertResponseStatusCodeSame(200);
        $answer = $response->toArray();
        self::assertNotNull($answer['processedAt']);
        self::assertSame(Persona::ADMIN->username(), $answer['processedBy']);
        self::assertSame(1, $this->logged('Answer "'.$id.'" marked as processed.', $id));
        self::assertSame($this->etag($uri), $response->getHeaders()['etag'][0] ?? null);

        // The ETag changed: the stale one is refused; processing again keeps the first date and logs nothing.
        $this->request('POST', $uri.'/process', Persona::ADMIN, headers: ['If-Match' => $etag]);
        self::assertProblemJson(412);
        $again = $this->request('POST', $uri.'/process', Persona::ADMIN)->toArray();
        self::assertSame($answer['processedAt'], $again['processedAt']);
        self::assertSame(0, $this->logged('Answer "'.$id.'" marked as processed.', $id));
        self::assertSame([], $this->request('POST', $uri.'/process?dryRun=1', Persona::ADMIN)->toArray()['changes']);

        // The answer history is served (the database log handler only runs in dev and prod).
        self::assertArrayHasKey('hydra:totalItems', $this->request('GET', $uri.'/logs', Persona::ADMIN)->toArray());

        // Unprocessing clears both, once.
        $answer = $this->request('POST', $uri.'/unprocess', Persona::ADMIN)->toArray();
        self::assertNull($answer['processedAt']);
        self::assertNull($answer['processedBy']);
        self::assertSame(1, $this->logged('Answer "'.$id.'" marked as not processed.', $id));
        $this->request('POST', $uri.'/unprocess', Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->logged('Answer "'.$id.'" marked as not processed.', $id));
    }

    public function testDeleteAndBulkDelete(): void
    {
        [$customForm, $first] = $this->createAnswer('fr', 'a@example.com', 'a');
        [, $second] = $this->createAnswer('fr', 'b@example.com', 'b', $customForm);
        [, $third] = $this->createAnswer('en', 'c@example.com', 'c', $customForm);
        $uri = '/api/admin/custom_form_answers/'.$first;

        $result = $this->request('DELETE', $uri.'?dryRun=1', Persona::ADMIN)->toArray();
        self::assertSame(['custom_form_answers/'.$first => ['from' => $first, 'to' => null]], $result['changes']);
        $this->request('DELETE', $uri, Persona::ADMIN, readOnly: true);
        self::assertProblemJson(403);
        $this->request('DELETE', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([$second, $third], $this->storedAnswers($customForm));

        // Bulk: the filters of the listing (customForm required), dry run first.
        $bulk = '/api/admin/custom_form_answers/bulk/delete';
        $this->request('POST', $bulk, Persona::ADMIN, ['filters' => ['locale' => 'fr']]);
        self::assertProblemJson(422);
        $this->request('POST', $bulk, Persona::EDITOR, ['ids' => [$second]]);
        self::assertProblemJson(403);
        $result = $this->request('POST', $bulk.'?dryRun=1', Persona::ADMIN, ['filters' => ['customForm' => (string) $customForm->getId(), 'locale' => 'fr']])->toArray();
        self::assertSame([1, 1, true], [$result['matched'], $result['accepted'], $result['dryRun']]);
        self::assertSame([$second, $third], $this->storedAnswers($customForm));
        $result = $this->request('POST', $bulk, Persona::ADMIN, ['ids' => [$second, $third, 999999999]])->toArray();
        self::assertSame([3, 2, 1], [$result['matched'], $result['accepted'], $result['refused']]);
        self::assertSame([], $this->storedAnswers($customForm));
    }

    public function testExportEscapesFormulasAndIsNeverBatched(): void
    {
        [$customForm] = $this->createAnswer('fr', 'jane@example.com', self::FORMULA);
        $export = '/api/admin/custom_forms/'.$customForm->getId().'/answers/export';

        foreach ([[], ['Accept' => 'text/csv'], ['Accept' => 'text/csv, application/problem+json']] as $headers) {
            $response = $this->request('GET', $export, Persona::ADMIN, headers: $headers);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
            self::assertStringStartsWith('attachment; filename='.$customForm->getName().'_', (string) ($response->getHeaders()['content-disposition'][0] ?? ''));
            $lines = explode("\n", trim($response->getContent()));
            self::assertSame('ip,submitted.date,Email,Message,Date,File', $lines[0]);
            self::assertCount(2, $lines);
            self::assertStringContainsString("'".self::FORMULA, $lines[1]);
            self::assertStringNotContainsString(','.self::FORMULA, $lines[1]);
        }

        // A read-only token may export; a batch never holds it (GET only).
        $this->request('GET', $export, Persona::ADMIN, readOnly: true);
        self::assertResponseStatusCodeSame(200);
        $this->request('GET', '/api/admin/custom_forms/999999999/answers/export', Persona::ADMIN, headers: ['Accept' => 'text/csv']);
        self::assertResponseStatusCodeSame(404);
        $this->request('POST', '/api/admin/batch', Persona::ADMIN, ['operations' => [['method' => 'GET', 'path' => $export]]]);
        self::assertProblemJson(422);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function request(string $method, string $uri, Persona $persona, ?array $body = null, bool $readOnly = false, array $headers = []): ResponseInterface
    {
        $options = [
            'auth_bearer' => self::personaApiToken($persona, $readOnly)['secret'],
            'headers' => ['Accept' => 'application/ld+json', ...$headers],
        ];
        if (null !== $body) {
            $options['json'] = $body;
        }
        $response = self::createClient()->request($method, $uri, $options);
        $response->getContent(false);

        return $response;
    }

    /**
     * Records of the last request with this message about the answer; none holds a value nor the IP address.
     */
    private function logged(string $message, int $answerId): int
    {
        $handler = static::getContainer()->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $handler);
        $count = 0;
        foreach ($handler->getRecords() as $record) {
            $text = $record->message.json_encode(array_map(fn (mixed $value) => \is_object($value) ? $value::class : $value, $record->context));
            self::assertStringNotContainsString(self::IP, $text);
            self::assertStringNotContainsString('secret value', $text);
            $entity = $record->context['entity'] ?? null;
            if ($record->message === $message && $entity instanceof CustomFormAnswer && $answerId === $entity->getId()) {
                ++$count;
            }
        }

        return $count;
    }

    private function etag(string $uri): string
    {
        $response = $this->request('GET', $uri, Persona::ADMIN);
        self::assertResponseStatusCodeSame(200);

        return $response->getHeaders()['etag'][0] ?? '';
    }

    /**
     * @return list<int> answer ids of the custom form, sorted
     */
    private function storedAnswers(CustomForm $customForm): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM custom_form_answers WHERE custom_form_id = ? ORDER BY id', [$customForm->getId()]));
    }

    /**
     * An answer with an email, a message and an optional private attachment, in a new custom form unless given one.
     *
     * @return array{CustomForm, int}
     */
    private function createAnswer(string $locale, string $email, string $message, ?CustomForm $customForm = null, bool $private = false): array
    {
        $em = $this->em();
        if (null === $customForm) {
            $customForm = (new CustomForm())->setDisplayName($this->token.' form');
            $em->persist($customForm);
            foreach (['email' => FieldType::EMAIL_T, 'message' => FieldType::STRING_T, 'date' => FieldType::DATE_T, 'file' => FieldType::DOCUMENTS_T] as $name => $type) {
                $field = new CustomFormField();
                $field->setCustomForm($customForm);
                $field->setName($name);
                $field->setLabel(ucfirst($name));
                $field->setType($type);
                $field->setPosition(\count($customForm->getFields()) + 1);
                $customForm->addField($field);
                $em->persist($field);
            }
            $em->flush();
            $this->customForms[] = (int) $customForm->getId();
        }
        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp(self::IP);
        $answer->setLocale($locale);
        // Distinct dates: the listing is latest first.
        $answer->setSubmittedAt(new \DateTime(\sprintf('-%d minutes', 10 - \count($this->storedAnswers($customForm)))));
        $em->persist($answer);
        foreach ($customForm->getFields() as $field) {
            $attribute = new CustomFormFieldAttribute();
            $attribute->setCustomFormAnswer($answer);
            $attribute->setCustomFormField($field);
            match ($field->getName()) {
                'email' => $attribute->setValue($email),
                'message' => $attribute->setValue($message),
                'date' => $attribute->setValue(''),
                default => $private ? $attribute->getDocuments()->add($this->createDocument()) : null,
            };
            $answer->addAnswerField($attribute);
            $em->persist($attribute);
        }
        $em->flush();

        return [$customForm, (int) $answer->getId()];
    }

    private function createDocument(): Document
    {
        $document = (new Document())->setFilename($this->token.'.pdf')->setMimeType('application/pdf')->setFolder('apitest')->setPrivate(true);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->documents[] = (int) $document->getId();

        return $document;
    }
}
