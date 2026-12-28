<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Listing;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Tests\Admin\Listing\Fixtures\HintedFolderListing;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class AbstractQueryBuilderListingTest extends KernelTestCase
{
    /**
     * The hints set by createQuery() apply to the page, its total, the count and the facets.
     */
    public function testQueryHints(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $repository = static::getContainer()->get(FolderRepository::class);
        \assert($repository instanceof FolderRepository);
        $user = new User();
        $user->setUsername('hints');
        $actor = Actor::fromToken(new UsernamePasswordToken($user, 'main'));
        $prefix = 'hints-'.uniqid();

        $em->getConnection()->beginTransaction();
        try {
            foreach (['visible' => true, 'hidden' => false] as $name => $visible) {
                $em->persist((new Folder())->setFolderName($prefix.'-'.$name)->setVisible($visible));
            }
            $em->flush();

            foreach ([[true, 1, [true]], [false, 2, [false, true]]] as [$hint, $total, $values]) {
                $listing = new HintedFolderListing($repository, $prefix, $hint);
                [$items, $pageTotal] = $listing->page($actor, [], 0, 1);
                self::assertCount(1, $items);
                self::assertSame([$total, $total], [$pageTotal, $listing->count($actor, [])]);
                $facet = $listing->facets($actor, [], ['visible'])['visible'];
                self::assertSame($values, array_column($facet['values'], 'value'));
            }
        } finally {
            $em->getConnection()->rollBack();
        }
    }
}
