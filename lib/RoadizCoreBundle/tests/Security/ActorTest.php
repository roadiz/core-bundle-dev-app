<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ActorTest extends TestCase
{
    /** @var \ArrayObject<int, array{TokenInterface, list<string>, mixed}> */
    private \ArrayObject $decisions;

    #[\Override]
    protected function setUp(): void
    {
        $this->decisions = new \ArrayObject();
    }

    public function testTokenWithoutReadOnlyAttributeIsWritable(): void
    {
        $token = self::token();
        $actor = Actor::fromToken($token);

        self::assertSame($token, $actor->token);
        self::assertFalse($actor->readOnly);
        self::assertFalse($actor->isSystem());

        $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, false);
        self::assertFalse(Actor::fromToken($token)->readOnly);
    }

    public function testReadOnlyAttributeMakesActorReadOnly(): void
    {
        $token = self::token();
        $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);

        self::assertTrue(Actor::fromToken($token)->readOnly);
    }

    public function testSystemActorHasNoTokenAndIsNotVotedOn(): void
    {
        $actor = Actor::system();

        self::assertNull($actor->token);
        self::assertTrue($actor->isSystem());
        self::assertFalse($actor->readOnly);
        self::assertTrue($this->checker(false)->isGranted($actor, 'EDIT', new \stdClass()));
        self::assertCount(0, $this->decisions);
    }

    public function testCheckerVotesOnActorTokenOnly(): void
    {
        $token = self::token();
        $subject = new \stdClass();

        self::assertTrue($this->checker(true)->isGranted(Actor::fromToken($token), 'EDIT', $subject));
        self::assertSame([[$token, ['EDIT'], $subject]], $this->decisions->getArrayCopy());
    }

    public function testDeniedAttributeThrowsWithAttributeAndSubject(): void
    {
        $subject = new \stdClass();

        try {
            $this->checker(false)->denyAccessUnlessGranted(Actor::fromToken(self::token()), 'DELETE', $subject);
            self::fail('A denied attribute must throw.');
        } catch (AccessDeniedException $exception) {
            self::assertSame(['DELETE'], $exception->getAttributes());
            self::assertSame($subject, $exception->getSubject());
        }
    }

    public function testReadOnlyActorCannotWrite(): void
    {
        $checker = $this->checker(true);
        $checker->denyUnlessWritable(Actor::system());
        $checker->denyUnlessWritable(Actor::fromToken(self::token()));

        $token = self::token();
        $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);

        $this->expectException(ReadOnlyActorException::class);
        $checker->denyUnlessWritable(Actor::fromToken($token));
    }

    public function testLogContextNamesTheSystemOnly(): void
    {
        $entity = new \stdClass();

        self::assertSame(['entity' => $entity, 'username' => 'system'], Actor::system()->logContext($entity));
        self::assertSame(['username' => 'system'], Actor::system()->logContext());
        self::assertSame(['entity' => $entity], Actor::fromToken(self::token())->logContext($entity));
        self::assertSame([], Actor::fromToken(self::token())->logContext());
    }

    private function checker(bool $granted): ActorAuthorizationChecker
    {
        return new ActorAuthorizationChecker(new class($granted, $this->decisions) implements AccessDecisionManagerInterface {
            /**
             * @param \ArrayObject<int, array{TokenInterface, list<string>, mixed}> $decisions
             */
            public function __construct(private readonly bool $granted, private readonly \ArrayObject $decisions)
            {
            }

            #[\Override]
            public function decide(TokenInterface $token, array $attributes, mixed $object = null): bool
            {
                $this->decisions[] = [$token, array_values($attributes), $object];

                return $this->granted;
            }
        });
    }

    private static function token(): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser('actor', null), 'main');
    }
}
