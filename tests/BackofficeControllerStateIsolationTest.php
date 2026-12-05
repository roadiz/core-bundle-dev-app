<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Themes\Rozier\Controllers\GroupsController;
use Themes\Rozier\Controllers\Tags\TagsController;

/**
 * A back-office page is rendered with the state of its own request only, never with
 * template variables or modes a previous request left on the same controller instance
 * (long-running worker).
 */
final class BackofficeControllerStateIsolationTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Same kernel for every request, as a long-running worker.
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testGroupRolesPageDoesNotReceiveVariablesOfAPreviousRequest(): void
    {
        $group = new Group();
        $group->setName('worker-state-' . uniqid());
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [Group::class, (int) $group->getId()];

        $this->login();
        $this->client->request('GET', '/rz-admin/groups');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/rz-admin/groups/edit/' . $group->getId() . '/roles');
        self::assertResponseIsSuccessful();

        $controller = static::getContainer()->get(GroupsController::class);
        $assignation = (new \ReflectionProperty($controller, 'assignation'))->getValue($controller);
        self::assertIsArray($assignation);
        self::assertArrayNotHasKey('items', $assignation, 'The roles page only receives its own variables.');
    }

    public function testServicesResetterClearsReadOnlyModeAndTemplateVariables(): void
    {
        $container = static::getContainer();
        $controller = $container->get(TagsController::class);

        // Viewing a previous version makes the edit form read-only for this request.
        $controller->setIsReadOnly(true);
        $assignation = new \ReflectionProperty($controller, 'assignation');
        $assignation->setValue($controller, ['items' => ['previous request']]);
        $container->get('services_resetter')->reset();

        self::assertFalse($controller->isReadOnly(), 'A later request edits the current version.');
        self::assertSame([], $assignation->getValue($controller), 'A later request starts without template variables.');
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('worker-state-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_GROUPS', 'ROLE_SUPERADMIN'] as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
