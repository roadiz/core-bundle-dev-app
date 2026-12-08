<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\Translation\TranslationUpdatedEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Back-office translation pages and actions grant and deny access from the translations role:
 * each page keeps the exact roles it required before going through TranslationVoter.
 * The default translation cannot be deleted nor disabled, and an unavailable translation is not offered as default:
 * TranslationManager refuses them and the forms show its violations.
 */
final class TranslationAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'translations' => ['ROLE_ACCESS_TRANSLATIONS'],
        'nodes' => ['ROLE_ACCESS_NODES'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;
    private int $defaultTranslationId;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
        $this->defaultTranslationId = (int) $this->defaultTranslation()->getId();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Restore the default translation before removing the translations a test made default.
        $default = $em->find(Translation::class, $this->defaultTranslationId);
        if (null !== $default && !$default->isDefaultTranslation()) {
            static::getContainer()->get(TranslationManager::class)->makeDefault(Actor::system(), $default);
        }
        // Translations created by requests are looked up by name.
        $created = [];
        foreach ($em->getRepository(Translation::class)->findAll() as $translation) {
            if (str_starts_with($translation->getName(), $this->namePrefix())) {
                $created[] = [Translation::class, (int) $translation->getId()];
            }
        }
        foreach ([...$created, ...array_reverse($this->created)] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        // Purge the default translation result cache.
        if (null !== $default) {
            static::getContainer()->get(EventDispatcherInterface::class)->dispatch(new TranslationUpdatedEvent($default));
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageProvider(): iterable
    {
        yield 'translation list' => ['/rz-admin/translations'];
        yield 'translation add' => ['/rz-admin/translations/add'];
        yield 'translation edit' => ['/rz-admin/translations/edit/{translation}'];
        yield 'default translation edit' => ['/rz-admin/translations/edit/{default}'];
        yield 'translation delete' => ['/rz-admin/translations/delete/{translation}'];
        // The default translation deletion page is rendered: its form refuses the deletion.
        yield 'default translation delete' => ['/rz-admin/translations/delete/{default}'];
    }

    /**
     * @dataProvider pageProvider
     */
    public function testPageIsGrantedFromTranslationsRoleOnly(string $page): void
    {
        $url = strtr($page, [
            '{translation}' => (string) $this->createTranslation()->getId(),
            '{default}' => (string) $this->defaultTranslationId,
        ]);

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

    public function testAddIsGrantedFromTranslationsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/translations/add');
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'-add-'.uniqid();
            $form = $crawler->filter('#add-translation-form')->form([
                'translation[name]' => $name,
                'translation[locale]' => $this->unusedLocale(),
            ]);
            $this->client->submit($form);

            self::assertResponseRedirects('/rz-admin/translations', 302, $label);
            self::assertNotNull($this->findTranslation($name), $label);
        }
    }

    public function testEditIsGrantedFromTranslationsRoleOnly(): void
    {
        $translation = $this->createTranslation();
        $url = '/rz-admin/translations/edit/'.$translation->getId();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $name = $this->namePrefix().'-edited-'.uniqid();
            $form = $crawler->filter('#edit-translation-form')->form(['translation[name]' => $name]);
            $this->client->submit($form);

            self::assertResponseRedirects($url, 302, $label);
            self::assertSame($translation->getId(), $this->findTranslation($name)?->getId(), $label);
        }
    }

    public function testDeleteIsGrantedFromTranslationsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $translation = $this->createTranslation();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/translations/delete/'.$translation->getId());
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('input[name="form[_token]"]')->closest('form')?->form() ?? self::fail($label));

            self::assertResponseRedirects('/rz-admin/translations', 302, $label);
            self::assertNull($this->findTranslation($translation->getName()), $label);
        }
    }

    public function testDefaultTranslationCannotBeDeleted(): void
    {
        $url = '/rz-admin/translations/delete/'.$this->defaultTranslationId;

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', $url);
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $this->client->submit($crawler->filter('input[name="form[_token]"]')->closest('form')?->form() ?? self::fail($label));

            self::assertResponseIsSuccessful($label);
            self::assertSelectorExists('ul.errors li.uk-alert-danger', $label);
            $this->em()->clear();
            self::assertNotNull($this->em()->find(Translation::class, $this->defaultTranslationId), $label);
        }
    }

    public function testDefaultTranslationCannotBeDisabled(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_TRANSLATIONS']), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/translations/edit/'.$this->defaultTranslationId);
        $form = $crawler->filter('#edit-translation-form')->form();
        $form['translation[available]']->untick();
        $this->client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#edit-translation-form .uk-alert-danger');
        $this->em()->clear();
        self::assertTrue($this->em()->find(Translation::class, $this->defaultTranslationId)?->isAvailable());
    }

    public function testUnavailableTranslationIsNotOfferedAsDefault(): void
    {
        $translation = $this->createTranslation();
        $translation->setAvailable(false);
        $this->em()->flush();
        $this->client->loginUser($this->createUser(['ROLE_ACCESS_TRANSLATIONS']), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/translations');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="default_trans_'.$translation->getId().'[_token]"]'));
    }

    public function testMakeDefaultIsGrantedFromTranslationsRoleOnly(): void
    {
        foreach (self::ROLE_SETS as $label => $roles) {
            $translation = $this->createTranslation();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/translations');
            if (!$this->isGranted($roles)) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $tokenField = $crawler->filter('input[name="default_trans_'.$translation->getId().'[_token]"]');
            self::assertCount(1, $tokenField, $label);
            $this->client->submit($tokenField->closest('form')?->form() ?? self::fail($label));

            self::assertResponseRedirects('/rz-admin/translations', 302, $label);
            $this->em()->clear();
            self::assertTrue($this->em()->find(Translation::class, $translation->getId())?->isDefaultTranslation(), $label);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function isGranted(array $roles): bool
    {
        return [] !== array_intersect(['ROLE_SUPERADMIN', 'ROLE_ACCESS_TRANSLATIONS'], $roles);
    }

    private function namePrefix(): string
    {
        return 'translation-access-'.$this->token;
    }

    private function unusedLocale(): string
    {
        $used = array_map(
            static fn (Translation $translation): string => $translation->getLocale(),
            $this->em()->getRepository(Translation::class)->findAll()
        );
        $locale = array_values(array_diff(array_keys(Translation::$availableLocales), $used))[0] ?? null;
        self::assertNotNull($locale);

        return $locale;
    }

    private function findTranslation(string $name): ?Translation
    {
        $this->em()->clear();

        return $this->em()->getRepository(Translation::class)->findOneBy(['name' => $name]);
    }

    private function createTranslation(): Translation
    {
        $translation = new Translation();
        $translation->setName($this->namePrefix().'-'.uniqid());
        $translation->setLocale($this->unusedLocale());
        $translation->setAvailable(true);
        $this->em()->persist($translation);
        $this->em()->flush();
        $this->created[] = [Translation::class, (int) $translation->getId()];

        return $translation;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('translation-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
