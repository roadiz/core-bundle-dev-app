<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

/**
 * Roles are resolved through the real Core role hierarchy, as in the application.
 */
final class DocumentVoterTest extends TestCase
{
    private const array ALL = [
        DocumentVoter::CREATE,
        DocumentVoter::READ,
        DocumentVoter::READ_PRIVATE,
        DocumentVoter::DOWNLOAD,
        DocumentVoter::ATTACH,
        DocumentVoter::EDIT,
        DocumentVoter::RENAME,
        DocumentVoter::TOGGLE_PRIVATE,
        DocumentVoter::EDIT_LIMITATIONS,
        DocumentVoter::EDIT_CREATION_DATE,
        DocumentVoter::DELETE,
    ];

    private const array ATTACHMENT_READ = [DocumentVoter::READ, DocumentVoter::READ_PRIVATE, DocumentVoter::DOWNLOAD, DocumentVoter::ATTACH];

    /**
     * @return array<string, list<string>>
     */
    private static function hierarchy(): array
    {
        return Yaml::parseFile(__DIR__.'/../../../../config/packages/role_hierarchy.yaml')['security']['role_hierarchy'];
    }

    /**
     * @param array<string, list<string>> $hierarchy
     */
    private function vote(array $roles, string $attribute, mixed $subject, ?array $hierarchy = null): int
    {
        $hierarchy ??= self::hierarchy();
        $accessDecisionManager = new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy($hierarchy))]);
        $voter = new DocumentVoter(
            new AccessDecisionManager([
                new RoleHierarchyVoter(new RoleHierarchy($hierarchy)),
                new CustomFormAnswerVoter($accessDecisionManager),
            ]),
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
        $documents = [
            DocumentVoter::CREATE,
            DocumentVoter::READ,
            DocumentVoter::READ_PRIVATE,
            DocumentVoter::DOWNLOAD,
            DocumentVoter::ATTACH,
            DocumentVoter::EDIT,
            DocumentVoter::RENAME,
        ];

        yield 'backend user only' => [[], []];
        yield 'documents' => [['ROLE_ACCESS_DOCUMENTS'], $documents];
        yield 'documents delete only' => [['ROLE_ACCESS_DOCUMENTS_DELETE'], [DocumentVoter::DELETE]];
        yield 'documents + delete' => [['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_DELETE'], [...$documents, DocumentVoter::DELETE]];
        yield 'limitations only' => [['ROLE_ACCESS_DOCUMENTS_LIMITATIONS'], [DocumentVoter::EDIT_LIMITATIONS]];
        yield 'creation date only' => [['ROLE_ACCESS_DOCUMENTS_CREATION_DATE'], []];
        yield 'documents + creation date' => [['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_CREATION_DATE'], [...$documents, DocumentVoter::EDIT_CREATION_DATE]];
        yield 'privacy only' => [['ROLE_ACCESS_DOCUMENTS_PRIVACY'], []];
        yield 'documents + privacy' => [['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_PRIVACY'], [...$documents, DocumentVoter::TOGGLE_PRIVATE]];
        yield 'custom forms only' => [['ROLE_ACCESS_CUSTOMFORMS'], []];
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
                $this->vote($roles, $attribute, new Document()),
                $attribute
            );
        }
    }

    public function testTogglePrivateNeedsPrivacyRoleEvenWhenHierarchyDoesNotDeclareIt(): void
    {
        $hierarchy = ['ROLE_SUPERADMIN' => ['ROLE_ACCESS_DOCUMENTS']];

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->vote(['ROLE_SUPERADMIN'], DocumentVoter::TOGGLE_PRIVATE, new Document(), $hierarchy)
        );
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->vote(['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_DOCUMENTS_PRIVACY'], DocumentVoter::TOGGLE_PRIVATE, new Document(), $hierarchy)
        );
    }

    private static function createAttachment(): Document
    {
        $document = (new Document())->setPrivate(true);
        $attribute = (new CustomFormFieldAttribute())->setCustomFormAnswer(new CustomFormAnswer());
        $document->getCustomFormFieldAttributes()->add($attribute);

        return $document;
    }

    /**
     * Reading or attaching an answer attachment is delegated to CustomFormAnswerVoter, on top of the documents role.
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function attachmentMatrixProvider(): iterable
    {
        $write = [DocumentVoter::EDIT, DocumentVoter::RENAME];

        yield 'documents' => [['ROLE_ACCESS_DOCUMENTS'], $write];
        yield 'custom forms only' => [['ROLE_ACCESS_CUSTOMFORMS'], []];
        yield 'documents + custom forms' => [['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_CUSTOMFORMS'], [...$write, ...self::ATTACHMENT_READ]];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], [...$write, ...self::ATTACHMENT_READ]];
    }

    /**
     * @dataProvider attachmentMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $granted
     */
    public function testAttachmentMatrix(array $roles, array $granted): void
    {
        foreach ([DocumentVoter::EDIT, DocumentVoter::RENAME, ...self::ATTACHMENT_READ] as $attribute) {
            self::assertSame(
                \in_array($attribute, $granted, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $attribute, self::createAttachment()),
                $attribute
            );
        }
    }

    public function testDerivedDocumentOfAnAttachmentIsAnAttachment(): void
    {
        $thumbnail = (new Document())->setOriginal(self::createAttachment());

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(['ROLE_ACCESS_DOCUMENTS'], DocumentVoter::READ, $thumbnail));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_CUSTOMFORMS'], DocumentVoter::READ, $thumbnail));
    }

    public function testPublicDocumentLinkedToAnAnswerIsNotAnAttachment(): void
    {
        $document = self::createAttachment()->setPrivate(false);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote(['ROLE_ACCESS_DOCUMENTS'], DocumentVoter::DOWNLOAD, $document));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsupportedSubjectProvider(): iterable
    {
        yield 'null' => [null];
        yield 'folder' => [new Folder()];
        yield 'class name' => [Document::class];
    }

    /**
     * @dataProvider unsupportedSubjectProvider
     */
    public function testAbstainsOnUnsupportedSubject(mixed $subject): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], DocumentVoter::READ, $subject));
    }

    public function testAbstainsOnUnsupportedAttribute(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'EDIT_CONTENT', new Document()));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'ROLE_ACCESS_DOCUMENTS', new Document()));
    }
}
