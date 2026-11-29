<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use JMS\Serializer\SerializerInterface;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Themes\Rozier\Controllers\AbstractAdminWithBulkController;
use Themes\Rozier\Controllers\Attributes\AttributeController;
use Themes\Rozier\Controllers\RedirectionsController;
use Themes\Rozier\Forms\RedirectionType;

/**
 * Bulk actions check each selected item through the item hook, while a bulk
 * controller that defines no item check keeps its role-only behaviour.
 */
final class BulkActionItemAccessTest extends WebTestCase
{
    /**
     * Removal order: users reference roles.
     */
    private const CLEANUP = [User::class, Redirection::class, Role::class];

    private KernelBrowser $client;

    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        foreach (self::CLEANUP as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (self::CLEANUP as $class) {
            foreach (array_diff($this->ids($class), $this->existingIds[$class]) as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        }
        parent::tearDown();
    }

    public function testThirdPartyBulkControllerWithoutItemCheckKeepsRoleOnlyBehaviour(): void
    {
        // A third-party bulk controller that only implements the abstract methods.
        $controller = new class (
            $this->service(FormFactoryInterface::class),
            $this->service(SerializerInterface::class),
            $this->service(UrlGeneratorInterface::class)
        ) extends AbstractAdminWithBulkController {
            protected function supports(PersistableInterface $item): bool
            {
                return $item instanceof Redirection;
            }

            protected function getNamespace(): string
            {
                return 'redirection';
            }

            protected function createEmptyItem(Request $request): PersistableInterface
            {
                return new Redirection();
            }

            protected function getTemplateFolder(): string
            {
                return '@RoadizRozier/redirections';
            }

            protected function getRequiredRole(): string
            {
                return 'ROLE_ACCESS_REDIRECTIONS';
            }

            protected function getEntityClass(): string
            {
                return Redirection::class;
            }

            protected function getFormType(): string
            {
                return RedirectionType::class;
            }

            protected function getDefaultRouteName(): string
            {
                return 'redirectionsHomePage';
            }

            protected function getDefaultRouteParameters(): array
            {
                // Tells the redirection apart from the core controller one.
                return ['third-party' => 1];
            }

            protected function getEditRouteName(): string
            {
                return 'redirectionsEditPage';
            }

            protected function getBulkDeleteRouteName(): ?string
            {
                return 'redirectionsBulkDeletePage';
            }

            protected function getEntityName(PersistableInterface $item): string
            {
                return (string) $item->getId();
            }
        };
        // Same subscribed services as any Rozier admin controller: reuse the service locator of one of them.
        $controller->setContainer((new \ReflectionProperty(AbstractController::class, 'container'))
            ->getValue($this->service(AttributeController::class)));
        self::getContainer()->set(RedirectionsController::class, $controller);

        $redirection = new Redirection();
        $redirection->setQuery('/bulk-third-party-' . uniqid());
        $redirection->setRedirectUri('/');
        $this->em()->persist($redirection);
        $this->em()->flush();

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER']), 'main');
        $this->submitBulk('/rz-admin/redirections', '/rz-admin/redirections/bulk-delete', 'bulk-delete', [$redirection->getId()]);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_REDIRECTIONS']), 'main');
        $this->submitBulk('/rz-admin/redirections', '/rz-admin/redirections/bulk-delete', 'bulk-delete', [$redirection->getId()]);
        self::assertResponseRedirects('/rz-admin/redirections?third-party=1');

        $this->em()->clear();
        self::assertNull($this->em()->find(Redirection::class, $redirection->getId()));
    }

    /**
     * @param array<int|string|null> $ids
     */
    private function submitBulk(string $listPath, string $path, string $formName, array $ids): void
    {
        // The listing renders every bulk form, with the CSRF token shared by its confirmation form.
        $crawler = $this->client->request('GET', $listPath);
        $tokenField = $crawler->filter(sprintf('input[name="%s[_token]"]', $formName));
        $token = $tokenField->count() > 0 ? $tokenField->attr('value') : '';
        $this->client->request('POST', $path, [$formName => ['id' => json_encode($ids), '_token' => $token]]);
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('bulk-access-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $name) {
            $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
            self::assertInstanceOf(Role::class, $role);
            $user->addRoleEntity($role);
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param class-string $class
     *
     * @return list<int>
     */
    private function ids(string $class): array
    {
        return array_map('intval', $this->em()->createQueryBuilder()
            ->select('e.id')->from($class, 'e')
            ->getQuery()->getSingleColumnResult());
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
