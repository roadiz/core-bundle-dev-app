<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Controller\RedirectionController;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouterInterface;

/**
 * An unknown item is a 404 on every back-office page, never a server error.
 */
final class BackofficeNotFoundTest extends WebTestCase
{
    private const string UNKNOWN_ID = '999999999';
    private const string UNKNOWN_UUID = '00000000-0000-4000-8000-000000000000';

    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $user = new User();
        $user->setUsername('not-found-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $user->setEnabled(true);
        $this->create($user);
        $this->client->loginUser($user, 'main');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->em()->clear();
        foreach ($this->created as [$class, $id]) {
            $entity = $this->em()->find($class, $id);
            if (null !== $entity) {
                $this->em()->remove($entity);
            }
        }
        $this->em()->flush();

        parent::tearDown();
    }

    public function testUnknownItemOfEveryRoute(): void
    {
        $router = static::getContainer()->get(RouterInterface::class);
        $statuses = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $variables = $route->compile()->getPathVariables();
            if (
                !str_starts_with($route->getPath(), '/rz-admin/')
                || [] === $variables
                // Dead routes, never linked: their controller method does not exist (removed in 2.8).
                || \in_array($name, ['foldersExportPage', 'translationsSetDefaultPage'], true)
                || ([] !== $route->getMethods() && !\in_array('GET', $route->getMethods(), true))
            ) {
                continue;
            }
            $parameters = [];
            foreach ($variables as $variable) {
                $requirement = $route->getRequirement($variable) ?? (1 === preg_match('/id$/i', $variable) ? '\d+' : '.+');
                $values = array_filter(
                    ['unknown', self::UNKNOWN_ID, self::UNKNOWN_UUID],
                    fn (string $value): bool => 1 === preg_match('{^(?:'.$requirement.')$}', $value),
                );
                $parameters[$variable] = $route->getDefault($variable) ?? reset($values);
            }
            $this->client->request('GET', $router->generate($name, $parameters));
            $statuses[$name] = $this->client->getResponse()->getStatusCode();
        }

        self::assertGreaterThan(50, \count($statuses));
        self::assertSame([], array_filter($statuses, fn (int $status) => $status >= 500));
    }

    public function testUnknownTranslationOrFileOfAKnownItem(): void
    {
        $document = $this->create((new Document())->setFilename('missing-'.uniqid().'.png')->setFolder('missing')->setMimeType('image/png'));
        $tag = $this->create((new Tag())->setTagName('not-found-'.uniqid()));

        foreach ([
            ['documentsMetaPage', ['documentId' => $document, 'translationId' => self::UNKNOWN_ID]],
            ['documentsDownloadPage', ['documentId' => $document]],
            ['documentsDownloadInlinePage', ['documentId' => $document]],
            ['documentsBulkDeletePage', []],
            ['documentsBulkDownloadPage', []],
            ['tagsEditTranslatedPage', ['tagId' => $tag, 'translationId' => self::UNKNOWN_ID]],
        ] as [$route, $parameters]) {
            $this->client->request('GET', $this->url($route, $parameters));
            self::assertResponseStatusCodeSame(404, $route);
        }
    }

    public function testDecoratorOfARemovedNodeTypeCanOnlyBeDeleted(): void
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertInstanceOf(NodeType::class, $nodeType);
        $decorator = $this->create(
            NodeTypeDecorator::withNodeType($nodeType, null, NodeTypeDecoratorProperty::NODE_TYPE_DISPLAY_NAME, 'Removed')
        );
        $this->em()->getConnection()->update('node_type_decorators', ['path' => 'RemovedType.'], ['id' => $decorator]);
        $this->em()->clear();

        $this->client->request('GET', $this->url('nodeTypeDecoratorsEditPage', ['id' => $decorator]));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->url('nodeTypeDecoratorsListPage'));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->url('nodeTypeDecoratorsDeletePage', ['id' => $decorator]));
        self::assertResponseIsSuccessful();
    }

    public function testRedirectionWithoutTarget(): void
    {
        $this->expectException(NotFoundHttpException::class);

        static::getContainer()->get(RedirectionController::class)->redirectAction(new Request(), new Redirection());
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function url(string $route, array $parameters = []): string
    {
        return static::getContainer()->get(RouterInterface::class)->generate($route, $parameters);
    }

    private function create(object $entity): int
    {
        $this->em()->persist($entity);
        $this->em()->flush();
        \assert(method_exists($entity, 'getId'));
        $this->created[] = [$entity::class, (int) $entity->getId()];

        return (int) $entity->getId();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
