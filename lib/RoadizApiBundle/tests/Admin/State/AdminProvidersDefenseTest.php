<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\State;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\State\ProviderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Authenticator\Token\JWTPostAuthenticationToken;
use RZ\Roadiz\ApiBundle\Admin\State\AdminListingProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminLogProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminReportProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminSearchProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminUsageProvider;
use RZ\Roadiz\ApiBundle\Admin\State\AdminVersionProvider;
use RZ\Roadiz\ApiBundle\Admin\State\ApiTokenCollectionProvider;
use RZ\Roadiz\ApiBundle\Admin\State\ApiTokenItemProvider;
use RZ\Roadiz\ApiBundle\Admin\State\CapabilitiesProvider;
use RZ\Roadiz\ApiBundle\Admin\State\ContextProvider;
use RZ\Roadiz\ApiBundle\Admin\State\CustomFormWebhookProvidersProvider;
use RZ\Roadiz\ApiBundle\Admin\State\DocumentProvider;
use RZ\Roadiz\ApiBundle\Admin\State\FieldCandidateProvider;
use RZ\Roadiz\ApiBundle\Admin\State\FolderDocumentCountsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\FolderProvider;
use RZ\Roadiz\ApiBundle\Admin\State\LeafExportProvider;
use RZ\Roadiz\ApiBundle\Admin\State\LeafTreeProvider;
use RZ\Roadiz\ApiBundle\Admin\State\MeProvider;
use RZ\Roadiz\ApiBundle\Admin\State\NodeCollectionProvider;
use RZ\Roadiz\ApiBundle\Admin\State\NodeExportProvider;
use RZ\Roadiz\ApiBundle\Admin\State\NodeItemProvider;
use RZ\Roadiz\ApiBundle\Admin\State\NodeTranslationDiffProvider;
use RZ\Roadiz\ApiBundle\Admin\State\NodeTreeProvider;
use RZ\Roadiz\ApiBundle\Admin\State\NodeTypeProvider;
use RZ\Roadiz\ApiBundle\Admin\State\StatsProvider;
use RZ\Roadiz\ApiBundle\Admin\State\TagProvider;
use RZ\Roadiz\ApiBundle\Admin\State\TranslationProvider;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Defense in depth: every admin provider refuses a request not authenticated by a personal token
 * of the api_admin firewall (e.g. a JWT accepted by a project's misconfigured firewall).
 */
final class AdminProvidersDefenseTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string<ProviderInterface<object>>, bool}>
     */
    public static function providerProvider(): iterable
    {
        foreach ([
            AdminListingProvider::class => true,
            AdminLogProvider::class => true,
            AdminReportProvider::class => true,
            AdminSearchProvider::class => false,
            AdminUsageProvider::class => false,
            AdminVersionProvider::class => true,
            ApiTokenCollectionProvider::class => true,
            ApiTokenItemProvider::class => false,
            CapabilitiesProvider::class => false,
            ContextProvider::class => false,
            CustomFormWebhookProvidersProvider::class => false,
            DocumentProvider::class => true,
            FieldCandidateProvider::class => true,
            FolderDocumentCountsProvider::class => false,
            FolderProvider::class => true,
            LeafExportProvider::class => false,
            LeafTreeProvider::class => true,
            MeProvider::class => false,
            NodeCollectionProvider::class => true,
            NodeExportProvider::class => false,
            NodeItemProvider::class => false,
            NodeTranslationDiffProvider::class => false,
            NodeTreeProvider::class => true,
            NodeTypeProvider::class => true,
            StatsProvider::class => false,
            TagProvider::class => true,
            TranslationProvider::class => true,
        ] as $class => $collection) {
            yield (new \ReflectionClass($class))->getShortName().($collection ? ' collection' : ' item') => [$class, $collection];
            if ($collection) {
                yield (new \ReflectionClass($class))->getShortName().' item' => [$class, false];
            }
        }
    }

    /**
     * @dataProvider providerProvider
     *
     * @param class-string<ProviderInterface<object>> $class
     */
    public function testJwtIsRefused(string $class, bool $collection): void
    {
        $user = new User();
        $user->setUsername('defense');
        $jwt = new JWTPostAuthenticationToken($user, 'api', ['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], 'jwt');
        $jwt->setAttribute(AdminAuthentication::TOKEN_ID, 1);
        static::getContainer()->get('security.token_storage')->setToken($jwt);
        $provider = static::getContainer()->get($class);
        self::assertInstanceOf(ProviderInterface::class, $provider);

        $this->expectException(UnauthorizedHttpException::class);
        $provider->provide($collection ? new GetCollection() : new Get(), ['id' => 1, 'name' => 'Page', 'field' => 'node_references']);
    }
}
