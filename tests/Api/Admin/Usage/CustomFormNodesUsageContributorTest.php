<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\CustomFormNodesUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Nodes holding a custom form in a `custom-forms` field: readable nodes (chroot), fields viewable
 * with NodeTypeFieldVoter::VIEW (ROLE_ACCESS_CUSTOMFORMS, which `editor` has not).
 */
final class CustomFormNodesUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    public function testItemsAreNodesAndFields(): void
    {
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::ADMIN));

        [$items] = $this->getContributor()->getUsage($subject, 0, 50);

        self::assertContains([
            'node' => $this->source('Page level 3')->getNode()->getId(),
            'nodeName' => 'page-level-3',
            'title' => 'Page level 3',
            'field' => 'custom_form',
        ], $items);
    }

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(CustomFormNodesUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): CustomForm
    {
        $em = $this->getEntityManager();
        $customForm = (new CustomForm())->setDisplayName('Usage nodes '.uniqid());
        $em->persist($customForm);
        foreach (['Page level 1', 'Page level 3'] as $title) {
            $em->persist((new NodesCustomForms($this->source($title)->getNode(), $customForm))->setFieldName('custom_form')->setPosition(1));
        }

        return $customForm;
    }

    #[\Override]
    protected function getUnprivilegedUser(): User
    {
        return self::persona(Persona::EDITOR);
    }

    #[\Override]
    protected function getPrivilegedUser(): User
    {
        return self::persona(Persona::ADMIN);
    }
}
