<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\TagNodesUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Nodes tagged with a tag: readable nodes (ROLE_ACCESS_NODES, chroot).
 */
final class TagNodesUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    public function testChrootedActorOnlyGetsItsScope(): void
    {
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::EDITOR_CHROOTED));

        self::assertSame([[[
            'node' => $this->source('Page level 3')->getNode()->getId(),
            'nodeName' => 'page-level-3',
            'title' => 'Page level 3',
        ]], 1], $this->getContributor()->getUsage($subject, 0, 50));
    }

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(TagNodesUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): Tag
    {
        $tag = (new Tag())->setTagName('usage-'.uniqid());
        $this->getEntityManager()->persist($tag);
        foreach (['Page level 1', 'Page level 3'] as $title) {
            $this->source($title)->getNode()->addTag($tag);
        }

        return $tag;
    }

    #[\Override]
    protected function getUnprivilegedUser(): User
    {
        return self::persona(Persona::BACKEND_MINIMAL);
    }

    #[\Override]
    protected function getPrivilegedUser(): User
    {
        return self::persona(Persona::EDITOR);
    }
}
