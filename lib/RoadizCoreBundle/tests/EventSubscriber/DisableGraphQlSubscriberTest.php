<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\EventSubscriber;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\EventSubscriber\DisableGraphQlSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class DisableGraphQlSubscriberTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function graphQlAttributesProvider(): iterable
    {
        yield 'graphql flag' => [['_graphql' => true]];
        yield 'entrypoint service' => [['_controller' => 'api_platform.graphql.action.entrypoint']];
        yield 'graphiql service' => [['_controller' => 'api_platform.graphql.action.graphiql']];
        yield 'playground service' => [['_controller' => 'api_platform.graphql.action.graphql_playground']];
        yield 'entrypoint class' => [['_controller' => 'ApiPlatform\GraphQl\Action\EntrypointAction']];
        yield 'leading backslash class' => [['_controller' => '\ApiPlatform\GraphQl\Action\GraphiQlAction::__invoke']];
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @dataProvider graphQlAttributesProvider
     */
    public function testGraphQlRequestsAreNotFound(array $attributes): void
    {
        $this->expectException(NotFoundHttpException::class);

        (new DisableGraphQlSubscriber())->onKernelRequest($this->createEvent($attributes));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function otherAttributesProvider(): iterable
    {
        yield 'no attributes' => [[]];
        yield 'rest operation' => [[
            '_controller' => 'api_platform.action.placeholder',
            '_api_resource_class' => 'RZ\Roadiz\CoreBundle\Entity\Tag',
            '_api_operation_name' => '_api_/tags{._format}_get_collection',
        ]];
        yield 'any controller' => [['_controller' => 'App\Controller\ContactFormController::definitionAction']];
        yield 'graphql flag false' => [['_graphql' => false]];
        yield 'closure controller' => [['_controller' => static fn () => null]];
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @dataProvider otherAttributesProvider
     */
    public function testOtherRequestsPass(array $attributes): void
    {
        $event = $this->createEvent($attributes);

        (new DisableGraphQlSubscriber())->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    public function testRunsAfterRouterAndBeforeFirewall(): void
    {
        self::assertSame(
            ['onKernelRequest', 31],
            DisableGraphQlSubscriber::getSubscribedEvents()[KernelEvents::REQUEST]
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createEvent(array $attributes): RequestEvent
    {
        $request = Request::create('/api/test');
        $request->attributes->add($attributes);

        return new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST
        );
    }
}
