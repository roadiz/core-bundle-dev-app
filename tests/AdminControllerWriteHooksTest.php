<?php

declare(strict_types=1);

namespace App\Tests;

use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\RedirectionHooksController;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\RozierBundle\Controller\RedirectionController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Creation, edition and deletion of a third-party AbstractAdminController: saved with its events and logged by default,
 * or by an application service in the hooks it overrides.
 */
final class AdminControllerWriteHooksTest extends WebTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;

    private KernelBrowser $client;
    private string $query;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->query = '/hooks-'.uniqid();
        self::loginPersona($this->client, Persona::SUPERADMIN);
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::connection()->executeStatement('DELETE FROM redirections WHERE query LIKE ?', [$this->query.'%']);

        parent::tearDown();
    }

    public function testDefaultWritesDispatchTheirEvents(): void
    {
        $controller = $this->useController(false);

        $this->submit('/rz-admin/redirections/add', ['redirection[query]' => $this->query, 'redirection[redirectUri]' => '/']);
        $id = $this->storedId($this->query);
        self::assertNotNull($id);
        $this->submit('/rz-admin/redirections/edit/'.$id, ['redirection[query]' => $this->query.'-edited']);
        self::assertSame($id, $this->storedId($this->query.'-edited'));
        $this->submit('/rz-admin/redirections/delete/'.$id);
        self::assertNull($this->storedId($this->query.'-edited'));

        self::assertSame(['create', 'created', 'logged', 'update', 'updated', 'logged', 'delete', 'deleted', 'logged'], $controller->calls);
        self::assertCount(3, $this->client->getRequest()->getSession()->getFlashBag()->peek('confirm'));
    }

    public function testOverriddenHooksReplaceTheWholeWrite(): void
    {
        $redirection = (new Redirection())->setQuery($this->query)->setRedirectUri('/');
        self::em()->persist($redirection);
        self::em()->flush();
        $id = (int) $redirection->getId();
        $controller = $this->useController(true);

        $this->submit('/rz-admin/redirections/edit/'.$id, ['redirection[query]' => $this->query.'-edited']);
        $this->submit('/rz-admin/redirections/delete/'.$id);

        self::assertSame(['service update', 'service delete'], $controller->calls);
        // Nothing is saved nor deleted besides the service.
        self::assertSame($id, $this->storedId($this->query));
        self::assertCount(2, $this->client->getRequest()->getSession()->getFlashBag()->peek('confirm'));
    }

    private function useController(bool $service): RedirectionHooksController
    {
        $container = self::getContainer();
        $controller = RedirectionHooksController::create($container, $service);
        $container->set(RedirectionController::class, $controller);

        return $controller;
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(string $path, array $values = []): void
    {
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('.content form')->form(), $values);
        self::assertResponseRedirects();
    }

    private function storedId(string $query): ?int
    {
        $id = self::connection()->fetchOne('SELECT id FROM redirections WHERE query = ?', [$query]);

        return false !== $id ? (int) $id : null;
    }
}
