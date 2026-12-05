<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class FolderVoterTest extends TestCase
{
    private const array ALL = [
        FolderVoter::READ,
        FolderVoter::CREATE,
        FolderVoter::ATTACH,
        FolderVoter::EDIT,
        FolderVoter::MOVE,
        FolderVoter::DELETE,
    ];

    private function vote(array $roles, string $attribute, mixed $subject): int
    {
        $hierarchy = Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
        $voter = new FolderVoter(
            new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]),
        );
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
        $documents = [FolderVoter::READ, FolderVoter::CREATE, FolderVoter::ATTACH, FolderVoter::EDIT, FolderVoter::MOVE];

        yield 'backend user only' => [[], []];
        yield 'documents' => [['ROLE_ACCESS_DOCUMENTS'], $documents];
        yield 'documents delete only' => [['ROLE_ACCESS_DOCUMENTS_DELETE'], [FolderVoter::DELETE]];
        yield 'documents + delete' => [['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_DELETE'], self::ALL];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::ALL];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $granted
     */
    public function testRoleMatrix(array $roles, array $granted): void
    {
        foreach (self::ALL as $attribute) {
            self::assertSame(
                \in_array($attribute, $granted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $attribute, new Folder()),
                $attribute
            );
        }
    }

    public function testLockedFolderCannotBeDeletedEvenBySuperadmin(): void
    {
        $folder = (new Folder())->setLocked(true);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(['ROLE_SUPERADMIN'], FolderVoter::DELETE, $folder));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_SUPERADMIN'], FolderVoter::EDIT, $folder));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsupportedSubjectProvider(): iterable
    {
        yield 'null' => [null];
        yield 'document' => [new Document()];
        yield 'class name' => [Folder::class];
    }

    /**
     * @dataProvider unsupportedSubjectProvider
     */
    public function testAbstainsOnUnsupportedSubject(mixed $subject): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], FolderVoter::READ, $subject));
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'RENAME', new Folder()));
    }
}
