<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\RozierBundle\Controller\GroupController;
use RZ\Roadiz\RozierBundle\Controller\Tag\TagController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Same kernel for every request, as a long-running worker.
        $this->client->disableReboot();
    }

    #[\Override]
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
        $group->setName('worker-state-'.uniqid());
        $this->em()->persist($group);
        $this->em()->flush();
        $this->created[] = [Group::class, (int) $group->getId()];

        $this->login();
        $this->client->request('GET', '/rz-admin/groups');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/rz-admin/groups/edit/'.$group->getId().'/roles');
        self::assertResponseIsSuccessful();

        $controller = static::getContainer()->get(GroupController::class);
        $assignation = (new \ReflectionProperty($controller, 'assignation'))->getValue($controller);
        self::assertIsArray($assignation);
        self::assertArrayNotHasKey('items', $assignation, 'The roles page only receives its own variables.');
    }

    public function testTagControllerKeepsNoRequestState(): void
    {
        // Viewing a previous version makes the edit form read-only for that request only: no mode is kept on the
        // controller instance.
        foreach ((new \ReflectionClass(TagController::class))->getProperties() as $property) {
            if (AbstractController::class === $property->getDeclaringClass()->getName()) {
                continue;
            }
            self::assertTrue($property->isReadOnly(), sprintf('%s::$%s must be read-only.', TagController::class, $property->getName()));
        }
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('worker-state-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_SUPERADMIN']);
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
