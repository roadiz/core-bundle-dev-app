<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Version;

use RZ\Roadiz\CoreBundle\Document\DocumentTranslationVersionReverter;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\NodeSource\VersionReverter;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Tag\TagTranslationVersionReverter;

/**
 * Versions of node-sources, document translations and tag translations, restored by their Core reverter (its votes,
 * validation, events and new version; node-source values that cannot be edited any more are skipped with a warning).
 *
 * @internal
 */
final readonly class CoreVersionReverter implements AdminVersionReverterInterface
{
    public function __construct(
        private VersionReverter $nodeSourceReverter,
        private DocumentTranslationVersionReverter $documentTranslationReverter,
        private TagTranslationVersionReverter $tagTranslationReverter,
    ) {
    }

    #[\Override]
    public function supports(string $class): bool
    {
        return is_a($class, NodesSources::class, true)
            || is_a($class, DocumentTranslation::class, true)
            || is_a($class, TagTranslation::class, true);
    }

    #[\Override]
    public function check(Actor $actor, object $subject, int $version): CheckResult
    {
        return match (true) {
            $subject instanceof NodesSources => $this->nodeSourceReverter->check($actor, $subject, $version),
            $subject instanceof DocumentTranslation => $this->documentTranslationReverter->check($actor, $subject, $version),
            $subject instanceof TagTranslation => $this->tagTranslationReverter->check($actor, $subject, $version),
            default => throw new \LogicException(\sprintf('%s is not supported.', $subject::class)),
        };
    }

    #[\Override]
    public function revert(Actor $actor, object $subject, int $version): void
    {
        match (true) {
            $subject instanceof NodesSources => $this->nodeSourceReverter->revert($actor, $subject, $version),
            $subject instanceof DocumentTranslation => $this->documentTranslationReverter->revert($actor, $subject, $version),
            $subject instanceof TagTranslation => $this->tagTranslationReverter->revert($actor, $subject, $version),
            default => throw new \LogicException(\sprintf('%s is not supported.', $subject::class)),
        };
    }
}
