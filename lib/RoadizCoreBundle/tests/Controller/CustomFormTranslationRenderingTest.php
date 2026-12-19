<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Controller;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldTranslation;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Public custom forms are rendered in the request translation, with the default translation values as fallback. The
 * submitted and stored value of a choice is always its default translation text, and answers record the request
 * locale. Rendering reads the custom form, its fields and their translations in one query.
 */
final class CustomFormTranslationRenderingTest extends ApiTestCase
{
    private Client $client;
    private CustomForm $customForm;
    private Translation $translation;
    private string $prefix;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->prefix = 'cft-'.substr(md5(uniqid('', true)), 0, 10);
        $em = $this->em();

        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $em->getRepository(Translation::class)->findAll(),
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);
        $this->translation = (new Translation())->setName($this->prefix)->setLocale((string) $locale)->setAvailable(true);
        $em->persist($this->translation);

        $this->customForm = (new CustomForm())->setDisplayName($this->prefix.' Contact')->setEmail('team@test.test')->setOpen(true);
        $em->persist($this->customForm);
        (new CustomFormTranslation($this->customForm, $this->translation))
            ->setDisplayName('Contact us')
            ->setSuccessMessage('Thanks, we will answer soon.')
            ->setGroupLabels(['Identité' => 'Identity']);
        $color = $this->createField('Couleur', FieldType::ENUM_T, 'Rouge, Vert', 'Identité');
        $color->setPlaceholder('Choisir');
        (new CustomFormFieldTranslation($color, $this->translation))
            ->setLabel('Colour')
            ->setPlaceholder('Choose')
            ->setChoiceLabels(['Rouge' => 'Red', 'Vert' => 'Green']);
        // Untranslated: the default translation label is used.
        $this->createField('Nom', FieldType::STRING_T);
        $em->flush();
        // The available locales are cached: the new translation must be found by the locale subscriber.
        $em->getConfiguration()->getResultCache()?->clear();
        $em->clear();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ([[CustomForm::class, $this->customForm->getId()], [Translation::class, $this->translation->getId()]] as [$class, $id]) {
            $entity = null !== $id ? $em->find($class, $id) : null;
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        $em->getConfiguration()->getResultCache()?->clear();

        parent::tearDown();
    }

    public function testDefinitionIsRenderedInTheRequestTranslation(): void
    {
        $default = $this->definition('');
        self::assertSame('Identité', $default['properties']['identite']['title']);
        $color = $default['properties']['identite']['properties']['couleur'];
        self::assertSame('Couleur', $color['title']);
        self::assertSame(['Rouge', 'Vert'], $color['enum']);
        self::assertSame(['Rouge', 'Vert'], $color['enum_titles']);
        self::assertSame('Nom', $default['properties']['nom']['title']);

        $translated = $this->definition('?_locale='.$this->translation->getLocale());
        self::assertSame('Identity', $translated['properties']['identite']['title'], 'group label, same sub-form name');
        $color = $translated['properties']['identite']['properties']['couleur'];
        self::assertSame('Colour', $color['title']);
        self::assertSame('Choose', $color['attr']['placeholder']);
        self::assertSame('Identité', $color['attr']['data-group'], 'technical group key');
        self::assertSame(['Rouge', 'Vert'], $color['enum'], 'submitted values are the default choices');
        self::assertSame(['Red', 'Green'], $color['enum_titles']);
        self::assertSame('Nom', $translated['properties']['nom']['title'], 'fallback');
    }

    public function testHtmlFormIsRenderedInTheRequestTranslation(): void
    {
        $this->client->request('GET', sprintf('/custom-form/%d?_locale=%s', $this->customForm->getId(), $this->translation->getLocale()));
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()?->getContent();
        self::assertStringContainsString('Contact us', $content);
        self::assertStringContainsString('Colour', $content);
        self::assertStringContainsString('Identity', $content);
        self::assertMatchesRegularExpression('#<option value="Rouge"[^>]*>Red</option>#', $content);
    }

    public function testSentPageShowsTheTranslatedSuccessMessage(): void
    {
        $this->client->request('GET', sprintf('/custom-form/%d/sent?_locale=%s', $this->customForm->getId(), $this->translation->getLocale()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Thanks, we will answer soon.', (string) $this->client->getResponse()?->getContent());

        $this->client->request('GET', sprintf('/custom-form/%d/sent', $this->customForm->getId()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Thanks, we will answer soon.', (string) $this->client->getResponse()?->getContent(), 'no default message: generic one');
    }

    public function testHtmlSubmissionRedirectsToTheSentPageInTheRequestTranslation(): void
    {
        $url = sprintf('http://localhost/custom-form/%d?_locale=%s', $this->customForm->getId(), $this->translation->getLocale());
        $form = (new Crawler($this->client->request('GET', $url)->getContent(), $url))->filter('#add-custom-form-form')->form();
        $values = $form->getPhpValues();
        $root = array_key_first($values);
        self::assertIsString($root);
        $values[$root]['identite']['couleur'] = 'Rouge';
        $values[$root]['nom'] = 'Jean';
        $this->em()->clear();
        $response = $this->client->request('POST', $form->getUri(), [
            'extra' => ['parameters' => $values],
            'headers' => ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))],
        ]);
        self::assertSame(302, $response->getStatusCode());
        $location = $response->getHeaders(false)['location'][0] ?? '';
        self::assertStringContainsString('_locale='.$this->translation->getLocale(), $location);

        self::assertStringContainsString('Thanks, we will answer soon.', $this->client->request('GET', $location)->getContent());
    }

    public function testAnswerStoresTheDefaultChoiceAndTheRequestLocale(): void
    {
        $locale = $this->translation->getLocale();
        self::assertSame(202, $this->post('?_locale='.$locale, ['identite' => ['couleur' => 'Rouge'], 'nom' => 'Jean']));
        self::assertSame(202, $this->post('', ['identite' => ['couleur' => 'Vert'], 'nom' => 'Jeanne']));

        $em = $this->em();
        $em->clear();
        $answers = $em->getRepository(CustomFormAnswer::class)->findBy(['customForm' => $this->customForm->getId()], ['id' => 'ASC']);
        self::assertCount(2, $answers);
        self::assertSame($locale, $answers[0]->getLocale());
        self::assertSame(['couleur' => 'Rouge', 'nom' => 'Jean'], $this->values($answers[0]));
        $defaultLocale = $em->getRepository(Translation::class)->findDefault()?->getLocale();
        self::assertNotNull($defaultLocale);
        self::assertSame($defaultLocale, $answers[1]->getLocale(), 'recorded for untranslated requests too');
        self::assertSame(['couleur' => 'Vert', 'nom' => 'Jeanne'], $this->values($answers[1]));
    }

    public function testRenderingLoadsEveryTranslationInOneQuery(): void
    {
        $em = $this->em();
        $customForm = $em->find(CustomForm::class, $this->customForm->getId());
        $translation = $em->find(Translation::class, $this->translation->getId());
        self::assertNotNull($customForm);
        self::assertNotNull($translation);
        foreach (['Ville', 'Pays', 'Âge'] as $label) {
            $field = $this->createField($label, FieldType::ENUM_T, 'Oui, Non', 'Identité', $customForm);
            (new CustomFormFieldTranslation($field, $translation))->setLabel($label.' (translated)')->setChoiceLabels(['Oui' => 'Yes']);
        }
        $em->flush();
        $em->clear();

        $customForm = $em->getRepository(CustomForm::class)->findOneForRendering((int) $this->customForm->getId());
        self::assertInstanceOf(CustomForm::class, $customForm);
        // Nothing left to load lazily: rendering in any translation does not query per field.
        $collections = [$customForm->getFields(), $customForm->getTranslations()];
        $translations = [...$customForm->getTranslations()->map(fn (CustomFormTranslation $t) => $t->getTranslation())];
        foreach ($customForm->getFields() as $field) {
            $collections[] = $field->getTranslations();
            foreach ($field->getTranslations() as $fieldTranslation) {
                $translations[] = $fieldTranslation->getTranslation();
            }
        }
        self::assertCount(5, $customForm->getFields());
        self::assertCount(5, $translations);
        foreach ($collections as $collection) {
            self::assertTrue(!$collection instanceof PersistentCollection || $collection->isInitialized());
        }
        foreach ($translations as $loaded) {
            self::assertFalse($em->getUnitOfWork()->isUninitializedObject($loaded));
        }
        self::assertSame(['Couleur', 'Nom', 'Ville', 'Pays', 'Âge'], $customForm->getFieldsLabels(), 'ordered by position');
    }

    private function createField(string $label, FieldType $type, ?string $defaultValues = null, ?string $groupName = null, ?CustomForm $customForm = null): CustomFormField
    {
        $field = new CustomFormField();
        $field->setLabel($label)->setType($type)->setDefaultValues($defaultValues)->setGroupName($groupName);
        $field->setCustomForm($customForm ?? $this->customForm);
        $this->em()->persist($field);

        return $field;
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(string $query): array
    {
        $this->em()->clear();
        $response = $this->client->request('GET', sprintf('/api/custom_forms/%d/definition%s', $this->customForm->getId(), $query));
        self::assertSame(200, $response->getStatusCode());

        return $response->toArray();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function post(string $query, array $parameters): int
    {
        $this->em()->clear();

        return $this->client->request('POST', sprintf('/api/custom_forms/%d/post%s', $this->customForm->getId(), $query), [
            'extra' => ['parameters' => $parameters],
            'headers' => ['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))],
        ])->getStatusCode();
    }

    /**
     * @return array<string, string|null>
     */
    private function values(CustomFormAnswer $answer): array
    {
        $values = [];
        foreach ($answer->getAnswerFields() as $attribute) {
            $values[$attribute->getCustomFormField()->getName()] = $attribute->getValue();
        }
        ksort($values);

        return $values;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
