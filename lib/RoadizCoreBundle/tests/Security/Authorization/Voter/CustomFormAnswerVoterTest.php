<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class CustomFormAnswerVoterTest extends TestCase
{
    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new CustomFormAnswerVoter(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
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
        yield 'documents only' => [['ROLE_ACCESS_DOCUMENTS'], VoterInterface::ACCESS_DENIED];
        yield 'custom forms delete only' => [['ROLE_ACCESS_CUSTOMFORMS_DELETE'], VoterInterface::ACCESS_DENIED];
        yield 'custom forms' => [['ROLE_ACCESS_CUSTOMFORMS'], VoterInterface::ACCESS_GRANTED];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     */
    public function testRead(array $roles, int $expected): void
    {
        self::assertSame($expected, $this->vote($roles, CustomFormAnswerVoter::READ, new CustomFormAnswer()));
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], CustomFormAnswerVoter::READ, null));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], CustomFormAnswerVoter::READ, new Document()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], CustomFormAnswerVoter::READ, CustomFormAnswer::class));
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'DELETE', new CustomFormAnswer()));
    }
}
