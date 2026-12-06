<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorValueResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ActorValueResolverTest extends TestCase
{
    public function testResolvesActorFromRequestToken(): void
    {
        $storage = new TokenStorage();
        $token = self::token();
        $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        $storage->setToken($token);

        $actors = [...(new ActorValueResolver($storage))->resolve(new Request(), $this->argument(Actor::class))];

        self::assertCount(1, $actors);
        self::assertSame($token, $actors[0]->token);
        self::assertTrue($actors[0]->readOnly);
    }

    public function testIgnoresOtherArguments(): void
    {
        self::assertSame([], (new ActorValueResolver(new TokenStorage()))->resolve(new Request(), $this->argument(Request::class)));
    }

    /**
     * An anonymous request never acts as the system.
     */
    public function testAnonymousRequestIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        (new ActorValueResolver(new TokenStorage()))->resolve(new Request(), $this->argument(Actor::class));
    }

    private function argument(string $type): ArgumentMetadata
    {
        return new ArgumentMetadata('argument', $type, false, false, null);
    }

    private static function token(): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser('actor', null), 'main');
    }
}
