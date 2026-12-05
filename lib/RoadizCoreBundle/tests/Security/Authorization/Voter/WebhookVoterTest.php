<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\WebhookVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class WebhookVoterTest extends TestCase
{
    private const array ALL = [
        WebhookVoter::READ,
        WebhookVoter::CREATE,
        WebhookVoter::EDIT,
        WebhookVoter::DELETE,
        WebhookVoter::TRIGGER,
    ];

    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new WebhookVoter(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return $voter->vote(
            new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles),
            $subject,
            [$attribute]
        );
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user only' => [[], VoterInterface::ACCESS_DENIED];
        yield 'custom form webhooks only' => [['ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS'], VoterInterface::ACCESS_DENIED];
        yield 'webhooks' => [['ROLE_ACCESS_WEBHOOKS'], VoterInterface::ACCESS_GRANTED];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     */
    public function testRoleMatrix(array $roles, int $expected): void
    {
        $automatic = (new Webhook())->setAutomatic(true);

        foreach (self::ALL as $attribute) {
            foreach ([new Webhook(), $automatic] as $subject) {
                self::assertSame($expected, $this->vote($roles, $attribute, $subject), $attribute);
            }
        }
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new Tag()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, Webhook::class), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'ATTACH', new Webhook()));
    }
}
