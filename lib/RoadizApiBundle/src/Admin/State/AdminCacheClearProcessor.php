<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCacheClear;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Cache\CacheManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/cache/clear` (200 with the messages and errors of the purge subscribers) and
 * `POST /api/admin/cache/assets/clear` (204), through CacheManager, which votes ROLE_ACCESS_DOCTRINE_CACHE_DELETE and
 * logs. `?dryRun=1` only votes (see AdminDryRun).
 *
 * @implements ProcessorInterface<null, AdminCacheClear|JsonResponse|null>
 *
 * @internal
 */
final readonly class AdminCacheClearProcessor implements ProcessorInterface
{
    public const string ASSETS_OPERATION = 'admin_cache_assets_clear';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private CacheManager $cacheManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminCacheClear|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();

        return AdminDryRun::run(
            $context,
            fn () => $this->cacheManager->check($actor),
            function () use ($actor, $operation): ?AdminCacheClear {
                if (self::ASSETS_OPERATION === $operation->getName()) {
                    $this->cacheManager->clearAssets($actor);

                    return null;
                }
                $event = $this->cacheManager->clear($actor);

                return new AdminCacheClear($this->adminAuthentication->getUser(), self::entries($event->getMessages()), self::entries($event->getErrors()));
            },
        );
    }

    /**
     * Subscriber class names stay out of the response.
     *
     * @param array<array{clearer: string|null, description: string|null, message: string}> $entries
     *
     * @return list<array{message: string, description: string|null}>
     */
    private static function entries(array $entries): array
    {
        return array_values(array_map(fn (array $entry) => ['message' => $entry['message'], 'description' => $entry['description']], $entries));
    }
}
