<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\Token\JWTPostAuthenticationToken;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUser;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Realm\RealmResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * DENY-behaviour realms gate public delivery, not the backoffice: a back-end user
 * must still reach a gated node source, otherwise Rozier answers 404 on every node
 * behind a plain-password realm, which can never be granted from the admin.
 */
final class NodesSourcesRepositoryRealmTest extends KernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    private function createRepository(bool $isBackendUser, array $deniedRealms, bool $allStatuses = false, bool $previewToken = false): NodesSourcesRepository
    {
        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturnCallback(
            fn (mixed $attribute): bool => 'ROLE_BACKEND_USER' === $attribute && $isBackendUser
        );
        if ($previewToken) {
            $token = new JWTPostAuthenticationToken(new JWTUser('preview-user', ['ROLE_BACKEND_USER']), 'api', ['ROLE_BACKEND_USER'], 'jwt');
            $token->setAttribute(PreviewUser::JWT_CLAIM, true);
            $security->method('getToken')->willReturn($token);
        }

        $realmResolver = $this->createMock(RealmResolverInterface::class);
        $realmResolver->method('getDeniedRealms')->willReturn($deniedRealms);
        $realmResolver->method('hasRealms')->willReturn([] !== $deniedRealms);

        /** @var ManagerRegistry $registry */
        $registry = static::getContainer()->get(ManagerRegistry::class);
        /** @var PreviewResolverInterface $previewResolver */
        $previewResolver = static::getContainer()->get(PreviewResolverInterface::class);
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);

        $repository = $allStatuses
            ? new AllStatusesNodesSourcesRepository($registry, $previewResolver, $dispatcher, $security, null)
            : new NodesSourcesRepository($registry, $previewResolver, $dispatcher, $security, null);
        $repository->setRealmResolver($realmResolver);
        /** @var NodeTypes $nodeTypes */
        $nodeTypes = static::getContainer()->get(NodeTypes::class);
        $repository->setNodeTypes($nodeTypes);

        return $repository;
    }

    private function createDenyRealm(int $id, string $behaviour = RealmInterface::BEHAVIOUR_DENY): RealmInterface
    {
        $realm = $this->createMock(RealmInterface::class);
        $realm->method('getId')->willReturn($id);
        $realm->method('getBehaviour')->willReturn($behaviour);

        return $realm;
    }

    private function filterByDeniedRealms(NodesSourcesRepository $repository): QueryBuilder
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $queryBuilder = $em->createQueryBuilder()->select('ns')->from(NodesSources::class, 'ns');

        $repository->filterByDeniedRealms($queryBuilder);

        return $queryBuilder;
    }

    public function testDenyRealmExcludesGatedSourcesForAnonymousUsers(): void
    {
        $queryBuilder = $this->filterByDeniedRealms(
            $this->createRepository(isBackendUser: false, deniedRealms: [$this->createDenyRealm(1)])
        );

        self::assertStringContainsString('NOT IN', $queryBuilder->getDQL());
        self::assertSame([1], $queryBuilder->getParameter('deniedRealmIds')?->getValue());
    }

    public function testBackendUserIsNotFilteredByDeniedRealms(): void
    {
        $queryBuilder = $this->filterByDeniedRealms(
            $this->createRepository(isBackendUser: true, deniedRealms: [$this->createDenyRealm(1)])
        );

        self::assertStringNotContainsString('NOT IN', $queryBuilder->getDQL());
        self::assertNull($queryBuilder->getParameter('deniedRealmIds'));
    }

    /*
     * A preview JWT carries the preview role (ROLE_BACKEND_USER by default) but is handed
     * to a front-end: it must never lift realms.
     */
    public function testPreviewTokenIsFilteredByDeniedRealms(): void
    {
        $queryBuilder = $this->filterByDeniedRealms(
            $this->createRepository(isBackendUser: true, deniedRealms: [$this->createDenyRealm(1)], previewToken: true)
        );

        self::assertSame([1], $queryBuilder->getParameter('deniedRealmIds')?->getValue());
    }

    public function testHideBlocksRealmExcludesOnlyBlocksForAnonymousUsers(): void
    {
        $queryBuilder = $this->filterByDeniedRealms(
            $this->createRepository(isBackendUser: false, deniedRealms: [
                $this->createDenyRealm(2, RealmInterface::BEHAVIOUR_HIDE_BLOCKS),
                $this->createDenyRealm(3, RealmInterface::BEHAVIOUR_NONE),
            ])
        );

        self::assertNull($queryBuilder->getParameter('deniedRealmIds'));
        self::assertSame([2], $queryBuilder->getParameter('hidingBlocksRealmIds')?->getValue());
        $blockNodeTypeNames = $queryBuilder->getParameter('blockNodeTypeNames')?->getValue();
        self::assertContains('BasicBlock', $blockNodeTypeNames);
        self::assertNotContains('Page', $blockNodeTypeNames);
    }

    public function testHideBlocksRealmIsIgnoredByAllStatusesRepositories(): void
    {
        $repository = $this->createRepository(isBackendUser: false, deniedRealms: [
            $this->createDenyRealm(2, RealmInterface::BEHAVIOUR_HIDE_BLOCKS),
        ], allStatuses: true);

        self::assertNull($this->filterByDeniedRealms($repository)->getParameter('hidingBlocksRealmIds'));
    }

    /*
     * All-statuses repositories serve system reads (universal fields duplication,
     * translation checks, workers without a token, where every realm is denied):
     * gated sources must not look missing there.
     */
    public function testDenyRealmIsIgnoredByAllStatusesRepositories(): void
    {
        $repository = $this->createRepository(isBackendUser: false, deniedRealms: [
            $this->createDenyRealm(1),
        ], allStatuses: true);

        $queryBuilder = $this->filterByDeniedRealms($repository);
        self::assertStringNotContainsString('NOT IN', $queryBuilder->getDQL());
        self::assertNull($queryBuilder->getParameter('deniedRealmIds'));
    }

    /*
     * The shared NodesSourcesRepository service keeps its setDisplayingAllNodesStatuses()
     * flag across requests in a long-running worker (a back-office page sets it): realm
     * filters must not depend on it.
     */
    public function testAllStatusesFlagDoesNotBypassRealmFilters(): void
    {
        $repository = $this->createRepository(isBackendUser: false, deniedRealms: [
            $this->createDenyRealm(1),
            $this->createDenyRealm(2, RealmInterface::BEHAVIOUR_HIDE_BLOCKS),
        ]);
        $repository->setDisplayingAllNodesStatuses(true);

        $queryBuilder = $this->filterByDeniedRealms($repository);
        self::assertSame([1], $queryBuilder->getParameter('deniedRealmIds')?->getValue());
        self::assertSame([2], $queryBuilder->getParameter('hidingBlocksRealmIds')?->getValue());
    }
}
