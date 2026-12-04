<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Security\Authorization\Voter;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter as V;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Yaml\Yaml;

final class CustomFormVoterTest extends TestCase
{
    private const array FORM_ATTRIBUTES = [V::READ, V::CREATE, V::EDIT, V::DELETE, V::DUPLICATE, V::EDIT_WEBHOOK, V::EDIT_RETENTION];
    private const array FIELD_ATTRIBUTES = [V::READ, V::CREATE, V::EDIT, V::DELETE];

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
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function roleMatrixProvider(): iterable
    {
        $structure = [V::READ, V::CREATE, V::EDIT];
        yield 'backend user only' => [[], [], []];
        yield 'custom forms' => [['ROLE_ACCESS_CUSTOMFORMS'], [...$structure, V::DELETE, V::DUPLICATE], $structure];
        yield 'custom forms delete' => [['ROLE_ACCESS_CUSTOMFORMS_DELETE'], [], [V::DELETE]];
        yield 'custom forms webhooks' => [['ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS'], [V::EDIT_WEBHOOK], []];
        yield 'custom forms retention' => [['ROLE_ACCESS_CUSTOMFORMS_RETENTION'], [V::EDIT_RETENTION], []];
        yield 'all custom forms roles' => [
            ['ROLE_ACCESS_CUSTOMFORMS', 'ROLE_ACCESS_CUSTOMFORMS_DELETE', 'ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS', 'ROLE_ACCESS_CUSTOMFORMS_RETENTION'],
            self::FORM_ATTRIBUTES,
            self::FIELD_ATTRIBUTES,
        ];
        yield 'superadmin' => [['ROLE_SUPERADMIN'], self::FORM_ATTRIBUTES, self::FIELD_ATTRIBUTES];
    }

    /**
     * @dataProvider roleMatrixProvider
     *
     * @param list<string> $roles
     * @param list<string> $grantedOnForm
     * @param list<string> $grantedOnField
     */
    public function testRoleMatrix(array $roles, array $grantedOnForm, array $grantedOnField): void
    {
        $customForm = (new CustomForm())->setName('contact');
        $field = (new CustomFormField())->setLabel('Email')->setCustomForm($customForm);

        foreach (self::FORM_ATTRIBUTES as $attribute) {
            self::assertSame(
                \in_array($attribute, $grantedOnForm, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $attribute, $customForm),
                'form '.$attribute
            );
        }
        foreach (self::FIELD_ATTRIBUTES as $attribute) {
            self::assertSame(
                \in_array($attribute, $grantedOnField, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                $this->vote($roles, $attribute, $field),
                'field '.$attribute
            );
        }
    }

    public function testAbstainsOnUnsupportedSubjectOrAttribute(): void
    {
        foreach (self::FORM_ATTRIBUTES as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, null), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new CustomFormAnswer()), $attribute);
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, CustomForm::class), $attribute);
        }
        // Duplication, webhooks and retention are custom form settings, not field ones.
        foreach ([V::DUPLICATE, V::EDIT_WEBHOOK, V::EDIT_RETENTION] as $attribute) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], $attribute, new CustomFormField()), $attribute);
        }
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote(['ROLE_SUPERADMIN'], 'EXPORT', new CustomForm()));
    }
}
