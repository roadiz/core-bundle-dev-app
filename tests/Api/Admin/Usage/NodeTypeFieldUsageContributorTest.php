<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Entity\PositionedPageUser;
use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeTypeFieldUsageContributor;
use RZ\Roadiz\ApiBundle\Tests\Admin\Usage\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Node-sources referencing any entity through `many-to-many` or `many-to-one` node-type fields
 * (Page `folder_references` here): readable nodes (chroot), viewable fields.
 */
final class NodeTypeFieldUsageContributorTest extends AdminUsageContributorTestCase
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
            'field' => 'folder_references',
        ]], 1], $this->getContributor()->getUsage($subject, 0, 50));
    }

    /**
     * Many-to-one fields and many-to-many fields through a proxy entity (Page `main_user` and
     * `users`) are followed too.
     */
    public function testManyToOneAndProxiedFields(): void
    {
        $em = $this->getEntityManager();
        $user = (new User())->setUsername('usage-'.uniqid())->setEmail(uniqid('usage').'@example.test');
        $em->persist($user);
        $home = $this->page('Page level 1');
        $home->setMainUser($user);
        $em->persist((new PositionedPageUser())->setNodeSource($this->page('Page level 3'))->setUser($user)->setPosition(1));
        $em->flush();
        $em->clear();
        $user = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $user);
        $this->authenticate(self::persona(Persona::EDITOR));

        self::assertTrue($this->getContributor()->supports($user));
        [$items, $total] = $this->getContributor()->getUsage($user, 0, 50);

        self::assertSame(2, $total);
        self::assertEqualsCanonicalizing([
            ['Page level 3', 'users'],
            ['Page level 1', 'main_user'],
        ], array_map(fn (array $item) => [$item['title'], $item['field']], $items));
    }

    public function testEntityWithoutFieldIsNotSupported(): void
    {
        self::assertFalse($this->getContributor()->supports(new Tag()));
    }

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(NodeTypeFieldUsageContributor::class);
    }

    #[\Override]
    protected function createSubject(): Folder
    {
        $folder = (new Folder())->setFolderName('usage-'.uniqid());
        $this->getEntityManager()->persist($folder);
        foreach (['Page level 1', 'Page level 3'] as $title) {
            $this->page($title)->setFolderReferences([$folder]);
        }

        return $folder;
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

    private function page(string $title): NSPage
    {
        $source = $this->source($title);
        self::assertInstanceOf(NSPage::class, $source);

        return $source;
    }
}
