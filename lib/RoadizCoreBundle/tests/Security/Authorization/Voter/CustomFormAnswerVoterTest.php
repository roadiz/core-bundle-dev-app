<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter as V;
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
        $voter = new V(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
        $roles = ['ROLE_BACKEND_USER', ...$roles];

        return $voter->vote(
            new UsernamePasswordToken(new InMemoryUser('test', null, $roles), 'main', $roles),
            $subject,
            [$attribute]
        );
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function roleMatrixProvider(): iterable
    {
        yield 'backend user only' => [[], []];
        yield 'documents only' => [['ROLE_ACCESS_DOCUMENTS'], []];
        yield 'custom forms delete only' => [['ROLE_ACCESS_CUSTOMFORMS_DELETE'], [V::DELETE, V::DELETE_ANSWERS]];
        yield 'custom forms' => [['ROLE_ACCESS_CUSTOMFORMS'], [V::READ, V::PROCESS, V::EXPORT_ANSWERS]];
        yield 'custom forms + delete' => [['ROLE_ACCESS_CUSTOMFORMS', 'ROLE_ACCESS_CUSTOMFORMS_DELETE'], [V::READ, V::PROCESS, V::DELETE, V::EXPORT_ANSWERS, V::DELETE_ANSWERS]];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], [V::READ, V::PROCESS, V::DELETE, V::EXPORT_ANSWERS, V::DELETE_ANSWERS]];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $granted
     */
    public function testRoleMatrix(array $roles, array $granted): void
    {
        $votes = [
            V::READ => new CustomFormAnswer(),
            V::PROCESS => new CustomFormAnswer(),
            V::DELETE => new CustomFormAnswer(),
            V::EXPORT_ANSWERS => new CustomForm(),
            V::DELETE_ANSWERS => new CustomForm(),
        ];
        foreach ($votes as $attribute => $subject) {
            self::assertSame(
                \in_array($attribute, $granted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $attribute, $subject),
                $attribute
            );
        }
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach ([V::READ, V::PROCESS, V::DELETE, V::EXPORT_ANSWERS, V::DELETE_ANSWERS] as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new Document()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, CustomFormAnswer::class), $attribute);
        }
        // Answers are exported per custom form; reading or deleting a custom form is not decided here.
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], V::EXPORT_ANSWERS, new CustomFormAnswer()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], V::DELETE_ANSWERS, new CustomFormAnswer()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], V::READ, new CustomForm()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], V::DELETE, new CustomForm()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], V::PROCESS, new CustomForm()));
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'EDIT', new CustomFormAnswer()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'EXPORT', new CustomForm()));
    }
}
