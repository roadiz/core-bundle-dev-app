<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TranslationVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class TranslationVoterTest extends TestCase
{
    private const array ALL = [
        TranslationVoter::READ,
        TranslationVoter::CREATE,
        TranslationVoter::EDIT,
        TranslationVoter::DELETE,
        TranslationVoter::MAKE_DEFAULT,
    ];

    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new TranslationVoter(new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]));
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
        yield 'translations' => [['ROLE_ACCESS_TRANSLATIONS'], VoterInterface::ACCESS_GRANTED];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     */
    public function testRoleMatrix(array $roles, int $expected): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame($expected, $this->vote($roles, $attribute, new Translation()), $attribute);
        }
    }

    public function testDefaultTranslationIsNotDeniedByTheVoter(): void
    {
        // The back-office refuses to delete the default translation with a form error, not an access denial.
        $translation = (new Translation())->setDefaultTranslation(true);

        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_ACCESS_TRANSLATIONS'], $attribute, $translation), $attribute);
            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote([], $attribute, $translation), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedSubject(): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new Tag()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, Translation::class), $attribute);
        }
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'ATTACH', new Translation()));
    }
}
