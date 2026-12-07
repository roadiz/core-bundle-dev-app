<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @extends EntityRepository<FolderTranslation>
 */
final class FolderTranslationRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, FolderTranslation::class, $dispatcher);
    }

    public function findOneByFolderAndTranslation(Folder $folder, TranslationInterface $translation): ?FolderTranslation
    {
        return $this->findOneBy(['folder' => $folder, 'translation' => $translation]);
    }
}
