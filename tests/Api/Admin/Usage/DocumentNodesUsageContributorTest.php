<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\DocumentNodesUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Node-sources holding a document: nodes the actor may read (ROLE_ACCESS_NODES, chroot).
 */
final class DocumentNodesUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    public function testChrootedActorOnlyGetsItsScope(): void
    {
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::EDITOR_CHROOTED));

        self::assertSame([[[
            'node' => $this->source('Page level 3')->getNode()->getId(),
            'locale' => 'en',
            'title' => 'Page level 3',
            'field' => 'images',
        ]], 1], $this->getContributor()->getUsage($subject, 0, 50));
    }

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(DocumentNodesUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): Document
    {
        $document = $this->createDocument('nodes.pdf');
        foreach (['Page level 1', 'Page level 3'] as $title) {
            $this->getEntityManager()->persist((new NodesSourcesDocuments($this->source($title), $document))->setFieldName('images')->setPosition(99));
        }

        return $document;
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
