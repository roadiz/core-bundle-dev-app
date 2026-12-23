<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @method Translation|null findOneByName(string $name)
 * @method Translation|null find($id, $lockMode = null, $lockVersion = null)
 * @method Translation|null findOneBy(array $criteria, array $orderBy = null)
 * @method Translation[]    findAll()
 * @method Translation[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends EntityRepository<Translation>
 */
final class TranslationRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, Translation::class, $dispatcher);
    }

    public function isLocaleValid(?string $locale): bool
    {
        if (null === $locale) {
            return false;
        }

        return 1 === preg_match('/^[A-Za-z]{2,4}([_-][A-Za-z]{4})?([_-]([A-Za-z]{2}|[0-9]{3}))?$/', $locale);
    }

    /**
     * Get single default translation.
     *
     * @throws NonUniqueResultException
     */
    /**
     * Every translation, available or not: default first, then by locale.
     */
    public function createAllDefaultFirstQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            ->orderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->addOrderBy('t.id', 'ASC');
    }

    /**
     * Translations, available or not, whose name, locale or override locale contains `$search`: default first, then by
     * locale.
     *
     * @return array{list<Translation>, int} a page and the total
     */
    public function searchDefaultFirst(string $search, int $offset, int $limit): array
    {
        $paginator = new Paginator(
            $this->createAllDefaultFirstQueryBuilder()
                ->andWhere('LOWER(t.name) LIKE :search OR LOWER(t.locale) LIKE :search OR LOWER(t.overrideLocale) LIKE :search')
                ->setParameter('search', '%'.addcslashes(mb_strtolower($search), '%_\\').'%')
                ->setFirstResult($offset)
                ->setMaxResults($limit)
                ->getQuery(),
            false,
        );

        return [iterator_to_array($paginator, false), \count($paginator)];
    }

    /**
     * Every translation flagged as default, available or not, without any cache.
     *
     * @param bool $forUpdate locks the rows until the current transaction ends
     *
     * @return list<Translation>
     */
    public function findDefaults(bool $forUpdate = false): array
    {
        $query = $this->createQueryBuilder('t')
            ->andWhere('t.defaultTranslation = :defaultTranslation')
            ->setParameter('defaultTranslation', true)
            ->getQuery();
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return array_values($query->getResult());
    }

    /**
     * Counts the contents deleted with a translation.
     *
     * @return array{nodeSources: int, tagTranslations: int, documentTranslations: int, folderTranslations: int}
     */
    public function countUsage(Translation $translation): array
    {
        $count = fn (string $class): int => (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(e)')
            ->from($class, 'e')
            ->andWhere('e.translation = :translation')
            ->setParameter('translation', $translation)
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'nodeSources' => $count(NodesSources::class),
            'tagTranslations' => $count(TagTranslation::class),
            'documentTranslations' => $count(DocumentTranslation::class),
            'folderTranslations' => $count(FolderTranslation::class),
        ];
    }

    public function findDefault(): ?TranslationInterface
    {
        $qb = $this->createQueryBuilder('t');
        $qb->andWhere($qb->expr()->eq('t.available', ':available'))
            ->andWhere($qb->expr()->eq('t.defaultTranslation', ':defaultTranslation'))
            ->setParameter(':available', true)
            ->setParameter(':defaultTranslation', true)
            ->setMaxResults(1)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(1800, 'RZTranslationDefault');

        return $query->getOneOrNullResult();
    }

    /**
     * Get all available translations.
     *
     * @return TranslationInterface[]
     */
    public function findAllAvailable(): array
    {
        $qb = $this->createQueryBuilder('t');
        $qb->andWhere($qb->expr()->eq('t.available', ':available'))
            // Default translation should be first
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->setParameter(':available', true)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(1800, 'RZTranslationAllAvailable');

        return $query->getResult();
    }

    /**
     * @throws NonUniqueResultException
     * @throws NoResultException
     */
    public function exists(string $locale): bool
    {
        if (!$this->isLocaleValid($locale)) {
            return false;
        }

        $qb = $this->createQueryBuilder('t');
        $qb->select($qb->expr()->countDistinct('t.locale'))
            ->andWhere($qb->expr()->eq('t.locale', ':locale'))
            ->setParameter(':locale', $locale)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'RZTranslationExists-'.$locale);

        return (bool) $query->getSingleScalarResult();
    }

    /**
     * Get all available locales.
     */
    public function getAvailableLocales(): array
    {
        $qb = $this->createQueryBuilder('t');
        $qb->select('t.locale')
            ->andWhere($qb->expr()->eq('t.available', ':available'))
            // Default translation should be first
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->setParameter(':available', true)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'RZTranslationGetAvailableLocales');

        return array_map(current(...), $query->getScalarResult());
    }

    /**
     * Get all locales.
     */
    public function getAllLocales(): array
    {
        $qb = $this->createQueryBuilder('t');
        $qb->select('t.locale')
            // Default translation should be first
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'RZTranslationGetAllLocales');

        return array_map(current(...), $query->getScalarResult());
    }

    /**
     * Get all available locales.
     */
    public function getAvailableOverrideLocales(): array
    {
        $qb = $this->createQueryBuilder('t');
        $qb->select('t.overrideLocale')
            ->andWhere($qb->expr()->isNotNull('t.overrideLocale'))
            ->andWhere($qb->expr()->neq('t.overrideLocale', ':overrideLocale'))
            ->andWhere($qb->expr()->eq('t.available', ':available'))
            // Default translation should be first
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->setParameter(':available', true)
            ->setParameter(':overrideLocale', '')
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'RZTranslationGetAvailableOverrideLocales');

        return array_map(current(...), $query->getScalarResult());
    }

    /**
     * Get all available locales.
     */
    public function getAllOverrideLocales(): array
    {
        $qb = $this->createQueryBuilder('t');
        $qb->select('t.overrideLocale')
            ->andWhere($qb->expr()->isNotNull('t.overrideLocale'))
            ->andWhere($qb->expr()->neq('t.overrideLocale', ':overrideLocale'))
            // Default translation should be first
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->setParameter(':overrideLocale', '')
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'RZTranslationGetAllOverrideLocales');

        return array_map(current(...), $query->getScalarResult());
    }

    /**
     * Get all available translations by locale.
     *
     * @return TranslationInterface[]
     */
    public function findByLocaleAndAvailable(string $locale): array
    {
        if (!$this->isLocaleValid($locale)) {
            return [];
        }
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.available', ':available'))
            ->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.locale', ':locale'))
            ->setParameter('available', true)
            ->setParameter('locale', $locale)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(
            120,
            'RZTranslationAllByLocaleAndAvailable-'.$locale
        );

        return $query->getResult();
    }

    /**
     * Get all available translations by overrideLocale.
     *
     * @return TranslationInterface[]
     */
    public function findByOverrideLocaleAndAvailable(string $overrideLocale): array
    {
        if (!$this->isLocaleValid($overrideLocale)) {
            return [];
        }
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.available', ':available'))
            ->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.overrideLocale', ':overrideLocale'))
            ->setParameter('available', true)
            ->setParameter('overrideLocale', $overrideLocale)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(
            120,
            'RZTranslationAllByOverrideAndAvailable-'.$overrideLocale
        );

        return $query->getResult();
    }

    /**
     * Get one translation by locale or override locale.
     *
     * @throws NonUniqueResultException
     */
    public function findOneByLocaleOrOverrideLocale(
        string $locale,
        string $alias = TranslationRepository::TRANSLATION_ALIAS,
    ): ?TranslationInterface {
        if (!$this->isLocaleValid($locale)) {
            return null;
        }
        $qb = $this->createQueryBuilder($alias);
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->eq($alias.'.locale', ':locale'),
            $qb->expr()->eq($alias.'.overrideLocale', ':locale')
        ))
            ->setParameter('locale', $locale)
            ->setMaxResults(1)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'findOneByLocaleOrOverrideLocale_'.$locale);

        return $query->getOneOrNullResult();
    }

    /**
     * Get one available translation by locale or override locale.
     *
     * @throws NonUniqueResultException
     */
    public function findOneAvailableByLocaleOrOverrideLocale(string $locale): ?TranslationInterface
    {
        if (!$this->isLocaleValid($locale)) {
            return null;
        }
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->eq(self::TRANSLATION_ALIAS.'.locale', ':locale'),
            $qb->expr()->eq(self::TRANSLATION_ALIAS.'.overrideLocale', ':locale')
        ))
            ->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.available', ':available'))
            ->setParameter('available', true)
            ->setParameter('locale', $locale)
            ->setMaxResults(1)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'findOneAvailableByLocaleOrOverrideLocale_'.$locale);

        return $query->getOneOrNullResult();
    }

    /**
     * Get one available translation by locale.
     *
     * @throws NonUniqueResultException
     */
    public function findOneByLocaleAndAvailable(string $locale): ?TranslationInterface
    {
        if (!$this->isLocaleValid($locale)) {
            return null;
        }
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.available', ':available'))
            ->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.locale', ':locale'))
            ->setParameter('available', true)
            ->setParameter('locale', $locale)
            ->setMaxResults(1)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(120, 'RZTranslationOneByLocaleAndAvailable-'.$locale);

        return $query->getOneOrNullResult();
    }

    /**
     * Get one available translation by overrideLocale.
     *
     * @throws NonUniqueResultException
     */
    public function findOneByOverrideLocaleAndAvailable(string $overrideLocale): ?TranslationInterface
    {
        if (!$this->isLocaleValid($overrideLocale)) {
            return null;
        }
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.available', ':available'))
            ->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.overrideLocale', ':overrideLocale'))
            ->setParameter('available', true)
            ->setParameter('overrideLocale', $overrideLocale)
            ->setMaxResults(1)
            ->setCacheable(true);

        $query = $qb->getQuery();
        $query->enableResultCache(
            120,
            'RZTranslationOneByOverrideAndAvailable-'.$overrideLocale
        );

        return $query->getOneOrNullResult();
    }

    /**
     * @return TranslationInterface[]
     */
    public function findAvailableTranslationsForNode(Node $node): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->innerJoin('t.nodeSources', self::NODESSOURCES_ALIAS)
            ->andWhere($qb->expr()->eq(self::NODESSOURCES_ALIAS.'.node', ':node'))
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->setParameter('node', $node)
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return TranslationInterface[]
     */
    public function findAvailableTranslationsForTag(Tag $tag): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->innerJoin('t.tagTranslations', 'tt')
            ->andWhere($qb->expr()->eq('tt.tag', ':tag'))
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->setParameter('tag', $tag);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return TranslationInterface[]
     */
    public function findAvailableTranslationsForFolder(Folder $folder): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->innerJoin('t.folderTranslations', 'ft')
            ->andWhere($qb->expr()->eq('ft.folder', ':folder'))
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->setParameter('folder', $folder);

        return $qb->getQuery()->getResult();
    }

    /**
     * Find available node translations which are available too.
     *
     * @return TranslationInterface[]
     */
    public function findStrictlyAvailableTranslationsForNode(Node $node): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->innerJoin('t.nodeSources', self::NODESSOURCES_ALIAS)
            ->andWhere($qb->expr()->eq(self::NODESSOURCES_ALIAS.'.node', ':node'))
            ->andWhere($qb->expr()->eq(self::TRANSLATION_ALIAS.'.available', ':available'))
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->setParameter('node', $node)
            ->setParameter('available', true)
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    /**
     * @return TranslationInterface[]
     */
    public function findUnavailableTranslationsForNode(Node $node): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->andWhere($qb->expr()->notIn('t.id', ':translationsId'))
            ->setParameter('translationsId', $this->findAvailableTranslationIdForNode($node))
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    public function findAvailableTranslationIdForNode(Node $node): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->select(self::TRANSLATION_ALIAS.'.id')
            ->innerJoin('t.nodeSources', self::NODESSOURCES_ALIAS)
            ->andWhere($qb->expr()->eq(self::NODESSOURCES_ALIAS.'.node', ':node'))
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->setParameter('node', $node)
            ->setCacheable(true);

        return array_map(current(...), $qb->getQuery()->getScalarResult());
    }

    /**
     * Translations still missing from at least one node of a subtree.
     *
     * findUnavailableTranslationsForNode() only looks at one node, so a root that is already
     * translated hides the fact that its descendants are not — leaving no way to resume a
     * subtree translation that stopped halfway.
     *
     * @param array<int> $nodeIds The whole subtree, ancestor included
     *
     * @return TranslationInterface[]
     */
    public function findIncompleteTranslationsForNodes(array $nodeIds): array
    {
        if ([] === $nodeIds) {
            return [];
        }

        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->leftJoin(
            't.nodeSources',
            self::NODESSOURCES_ALIAS,
            'WITH',
            $qb->expr()->in(self::NODESSOURCES_ALIAS.'.node', ':nodeIds')
        )
            ->groupBy('t.id')
            ->having($qb->expr()->lt($qb->expr()->count(self::NODESSOURCES_ALIAS.'.id'), ':nodeCount'))
            ->addOrderBy('t.defaultTranslation', 'DESC')
            ->addOrderBy('t.locale', 'ASC')
            ->setParameter('nodeIds', $nodeIds)
            ->setParameter('nodeCount', count($nodeIds))
            ->setCacheable(true);

        return $qb->getQuery()->getResult();
    }

    public function findUnavailableTranslationIdForNode(Node $node): array
    {
        $qb = $this->createQueryBuilder(self::TRANSLATION_ALIAS);
        $qb->select(self::TRANSLATION_ALIAS.'.id')
            ->andWhere($qb->expr()->notIn('t.id', ':translationsId'))
            ->setParameter('translationsId', $this->findAvailableTranslationIdForNode($node))
            ->setCacheable(true);

        return array_map(current(...), $qb->getQuery()->getScalarResult());
    }
}
