<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\SettingGroup;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\SettingVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class SettingVoterTest extends TestCase
{
    private const array ALL = [
        SettingVoter::READ,
        SettingVoter::CREATE,
        SettingVoter::EDIT,
        SettingVoter::DELETE,
    ];

    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new SettingVoter(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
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
        yield 'nodes only' => [['ROLE_ACCESS_NODES'], VoterInterface::ACCESS_DENIED];
        yield 'settings' => [['ROLE_ACCESS_SETTINGS'], VoterInterface::ACCESS_GRANTED];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     */
    public function testRoleMatrix(array $roles, int $expected): void
    {
        $hidden = (new Setting())->setVisible(false);
        $grouped = (new Setting())->setSettingGroup(new SettingGroup());

        foreach (self::ALL as $attribute) {
            foreach ([new Setting(), $hidden, $grouped, new SettingGroup()] as $subject) {
                self::assertSame($expected, $this->vote($roles, $attribute, $subject), $attribute.' '.$subject::class);
            }
        }
    }

    /**
     * The value of this setting grants roles to OpenID accounts: readable as any other, changed by superadmins only.
     */
    public function testSettingGrantingRolesIsChangedBySuperadminOnly(): void
    {
        $setting = (new Setting())->setName('OpenID default roles');
        self::assertSame('openid_default_roles', $setting->getName());

        foreach (self::ALL as $attribute) {
            self::assertSame(
                SettingVoter::READ === $attribute ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote(['ROLE_ACCESS_SETTINGS'], $attribute, $setting),
                $attribute
            );
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_SUPERADMIN'], $attribute, $setting), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new Tag()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, Setting::class), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'ATTACH', new Setting()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'ATTACH', new SettingGroup()));
    }
}
