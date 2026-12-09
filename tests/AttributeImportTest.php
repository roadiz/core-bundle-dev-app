<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Attribute\AttributeManager;
use RZ\Roadiz\CoreBundle\Console\AppInstallCommand;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeGroup;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Importer\AttributeImporter;
use RZ\Roadiz\CoreBundle\Importer\GroupsImporter;
use RZ\Roadiz\CoreBundle\Importer\SettingsImporter;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * AttributeManager imports attributes all or none, voting and validating each of them, reports an unknown locale as
 * a violation, imports translation options, exports them in the format it reads, and imports them on app:install.
 */
final class AttributeImportTest extends KernelTestCase
{
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_ATTRIBUTES'];

    private string $prefix;
    private string $locale;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'attimp-'.substr(md5(uniqid('', true)), 0, 8);
        $this->locale = (string) static::getContainer()->get(TranslationRepository::class)->findDefault()?->getLocale();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $em = $this->em();
        $em->clear();
        foreach ($em->getRepository(Attribute::class)->findAll() as $attribute) {
            if (str_starts_with($attribute->getCode(), $this->prefix)) {
                $em->remove($attribute);
            }
        }
        foreach ($em->getRepository(AttributeGroup::class)->findAll() as $group) {
            if (str_starts_with((string) $group->getCanonicalName(), $this->prefix)) {
                $em->remove($group);
            }
        }
        $em->flush();

        parent::tearDown();
    }

    public function testInvalidImportWritesNothing(): void
    {
        $actor = $this->actor(self::ROLES);
        self::assertSame([''], $this->paths($this->manager()->checkImport($actor, '{not json')->violations));

        $entries = [];
        for ($i = 0; $i < 10; ++$i) {
            $entries[] = $this->entry('attr-'.$i);
        }
        // One invalid entry among ten: nothing is written.
        $entries[7]['type'] = 999;
        self::assertSame(['[7][type]'], $this->paths($this->manager()->checkImport($actor, (string) json_encode($entries))->violations));

        $entries[7]['type'] = AttributeInterface::STRING_T;
        $entries[3]['attributeTranslations'][0]['translation']['locale'] = 'xx_unknown';
        $entries[5]['code'] = $this->prefix.'-attr-4';
        $check = $this->manager()->checkImport($actor, (string) json_encode($entries));
        self::assertSame(['[3][attributeTranslations][0][translation][locale]', '[5][code]'], $this->paths($check->violations));

        try {
            $this->manager()->import($actor, (string) json_encode($entries));
            self::fail('An invalid file is not imported.');
        } catch (ValidationFailedException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame([], $this->storedCodes());
    }

    public function testImportEdgeCases(): void
    {
        $actor = $this->actor(self::ROLES);
        // Null entries or translations are violations, never type errors.
        self::assertSame(['[0]'], $this->paths($this->manager()->checkImport($actor, '[null]')->violations));
        $entry = $this->entry('nulls');
        $entry['attributeTranslations'][0]['translation'] = null;
        self::assertSame(['[0][attributeTranslations][0][translation]'], $this->paths($this->manager()->checkImport($actor, (string) json_encode([$entry]))->violations));

        // Two new groups of the file cannot share a translated name.
        $other = $this->entry('other');
        $other['group']['canonicalName'] = $this->prefix.'-group-2';
        self::assertSame(['[1][group][attributeGroupTranslations][0][name]'], $this->paths($this->manager()->checkImport($actor, (string) json_encode([$this->entry('one'), $other]))->violations));

        // An attribute without group joins a group created by the same file, in one import.
        $ungrouped = $this->entry('ungrouped');
        unset($ungrouped['group']);
        $this->manager()->import($actor, (string) json_encode([$ungrouped]));
        $check = $this->manager()->checkImport($actor, (string) json_encode([$this->entry('ungrouped')]));
        self::assertTrue($check->isValid());
        self::assertNotSame([], $check->changes);
        $this->manager()->import($actor, (string) json_encode([$this->entry('ungrouped')]));
        $this->em()->clear();
        $attribute = $this->em()->getRepository(Attribute::class)->findOneBy(['code' => $this->prefix.'-ungrouped']);
        self::assertSame($this->prefix.'-group', $attribute?->getGroup()?->getCanonicalName());
    }

    public function testImportIsVotedAndRefusedToReadOnlyActors(): void
    {
        $json = (string) json_encode([$this->entry('color')]);
        try {
            $this->manager()->checkImport($this->actor(['ROLE_BACKEND_USER']), $json);
            self::fail('Importing attributes requires ROLE_ACCESS_ATTRIBUTES.');
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->manager()->import($this->actor(self::ROLES, readOnly: true), $json);
            self::fail('A read-only actor only checks.');
        } catch (ReadOnlyActorException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame([], $this->storedCodes());
    }

    public function testExportedAttributesAreImportedBackIdentically(): void
    {
        $actor = $this->actor(self::ROLES);
        $attributes = $this->manager()->import($actor, (string) json_encode([
            $this->entry('color', ['red', 'blue']),
            $this->entry('size'),
        ]));
        self::assertCount(2, $attributes);
        $this->em()->clear();
        $color = $this->em()->getRepository(Attribute::class)->findOneBy(['code' => $this->prefix.'-color']);
        self::assertInstanceOf(Attribute::class, $color);
        self::assertSame(['red', 'blue'], $this->options($color));
        self::assertSame($this->prefix.'-group', $color->getGroup()?->getCanonicalName());

        $exported = array_values(array_filter(
            json_decode($this->manager()->export($actor), true),
            fn (array $entry) => str_starts_with($entry['code'], $this->prefix),
        ));
        self::assertCount(2, $exported);
        $check = $this->manager()->checkImport($actor, (string) json_encode($exported));
        self::assertTrue($check->isValid());
        self::assertSame([], $check->changes, 'an exported file imports back without any change');

        // The system actor imports through the importer, as app:install does.
        $exported[1]['attributeTranslations'][0]['options'] = ['s', 'm'];
        static::getContainer()->get(AttributeImporter::class)->import((string) json_encode($exported));
        $this->em()->clear();
        $size = $this->em()->getRepository(Attribute::class)->findOneBy(['code' => $exported[1]['code']]);
        self::assertInstanceOf(Attribute::class, $size);
        self::assertSame(['s', 'm'], $this->options($size));
    }

    public function testAppInstallImportsAttributesAsTheSystemActor(): void
    {
        $container = self::getContainer();
        $filesystem = new Filesystem();
        $projectDir = $filesystem->tempnam(sys_get_temp_dir(), 'attribute-import-');
        $filesystem->remove($projectDir);
        $attributesFile = $projectDir.'/attributes.json';
        $filesystem->dumpFile($attributesFile, (string) json_encode([$this->entry('install', ['a', 'b'])]));
        $filesystem->dumpFile($projectDir.'/src/Resources/config.yml', "importFiles:\n    attributes:\n        - ".$attributesFile."\n");

        try {
            $tester = new CommandTester(new AppInstallCommand(
                $projectDir,
                $container->get('doctrine'),
                $container->get(SettingsImporter::class),
                $container->get(GroupsImporter::class),
                $container->get(AttributeImporter::class),
            ));
            $tester->execute([]);
        } finally {
            $filesystem->remove($projectDir);
        }

        $tester->assertCommandIsSuccessful();
        $this->em()->clear();
        $attribute = $this->em()->getRepository(Attribute::class)->findOneBy(['code' => $this->prefix.'-install']);
        self::assertInstanceOf(Attribute::class, $attribute);
        self::assertSame(['a', 'b'], $this->options($attribute));
    }

    /**
     * @param list<string>|null $options
     *
     * @return array<string, mixed>
     */
    private function entry(string $code, ?array $options = null): array
    {
        return [
            'code' => $this->prefix.'-'.$code,
            'type' => AttributeInterface::STRING_T,
            'searchable' => false,
            'weight' => 0,
            'color' => '#ff0000',
            'group' => [
                'canonicalName' => $this->prefix.'-group',
                'attributeGroupTranslations' => [['name' => $this->prefix.' group', 'translation' => ['locale' => $this->locale]]],
            ],
            'attributeTranslations' => [['label' => ucfirst($code), 'options' => $options, 'translation' => ['locale' => $this->locale]]],
        ];
    }

    /**
     * @return array<string>|null
     */
    private function options(Attribute $attribute): ?array
    {
        $translation = $attribute->getAttributeTranslations()->first();
        self::assertNotFalse($translation);

        return $translation->getOptions();
    }

    /**
     * @return list<string>
     */
    private function storedCodes(): array
    {
        $this->em()->clear();

        return array_values(array_filter(
            array_map(fn (Attribute $attribute) => $attribute->getCode(), $this->em()->getRepository(Attribute::class)->findAll()),
            fn (string $code) => str_starts_with($code, $this->prefix),
        ));
    }

    /**
     * @return list<string>
     */
    private function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }
        sort($paths);

        return $paths;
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

    private function manager(): AttributeManager
    {
        return static::getContainer()->get(AttributeManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
