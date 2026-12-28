<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Cache;

use ApiPlatform\HttpCache\PurgerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Compacts cache tags before they are emitted or purged.
 *
 * The SAME transformation is applied on both sides (response header + purge
 * requests), so tagging and invalidation stay perfectly symmetric. xkey treats
 * tags as opaque tokens, so they don't need to remain human-readable.
 *
 * API Platform purges during the flush. Inside TransactionRunner::run() that is before the commit: a concurrent
 * request would cache the replaced state again, and an unreachable proxy would roll the changes back. Purges thus
 * wait for the commit, after the invalidations of local caches, and one that fails is logged: the changes are saved
 * already.
 */
#[AsDecorator(
    decorates: 'api_platform.http_cache.purger',
    onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE,
)]
final readonly class CompactTagPurger implements PurgerInterface
{
    public function __construct(
        #[AutowireDecorated]
        private PurgerInterface $decorated,
        private ?DeferredEffects $deferredEffects = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function purge(array $iris): void
    {
        $tags = $this->compact($iris);
        $purge = function () use ($tags): void {
            try {
                $this->decorated->purge($tags);
            } catch (\Throwable $exception) {
                $this->logger->error('HTTP cache purge failed: {message}', [
                    'message' => $exception->getMessage(),
                    'exception' => $exception,
                ]);
            }
        };
        if (null === $this->deferredEffects) {
            $purge();

            return;
        }
        $this->deferredEffects->afterCommit($purge, httpPurge: true);
    }

    public function getResponseHeaders(array $iris): array
    {
        return $this->decorated->getResponseHeaders($this->compact($iris));
    }

    /** @param string[] $iris @return string[] */
    private function compact(array $iris): array
    {
        $tags = [];
        foreach ($iris as $iri) {
            $token = $this->tokenize($iri);
            $tags[$token] = $token; // preserve dedup
        }

        return array_values(array_filter($tags));
    }

    /**
     * Anchored, mutually-exclusive prefixes. The trailing slash makes them
     * unambiguous, so order is irrelevant (e.g. "nodes_sources/" can never be
     * matched by "nodes/").
     */
    private const array PREFIXES = [
        'documents/' => 'd/',
        'nodes/' => 'n/',
        'nodes_sources/' => 'ns/',
        'tags/' => 't/',
        'translations/' => 'tl/',
        'pages/' => 'p/',
        'custom_forms/' => 'cf/',
        'folders/' => 'f/',
    ];

    private function tokenize(string $iri): string
    {
        if (str_contains($iri, '.well-known/genid/')) {
            return '';
        }

        // Strip the "/api/" prefix and any leading slash — no regex needed.
        if (str_starts_with($iri, '/api/')) {
            $iri = substr($iri, 5);
        }
        $iri = ltrim($iri, '/');

        // First matching prefix wins; bail out of the loop immediately.
        foreach (self::PREFIXES as $from => $to) {
            if (str_starts_with($iri, $from)) {
                $iri = $to.substr($iri, \strlen($from));
                break;
            }
        }

        // The one non-anchored rule, applied after prefixes like the original.
        if (str_contains($iri, '_blocks/')) {
            $iri = str_replace('_blocks/', '_b/', $iri);
        }

        return $iri;
    }
}
