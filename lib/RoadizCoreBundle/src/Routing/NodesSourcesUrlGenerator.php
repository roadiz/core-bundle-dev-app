<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Routing;

use RZ\Roadiz\CoreBundle\Entity\NodesSources;

/**
 * Do not extend this class, use NodesSourcesPathGeneratingEvent::class event.
 */
final readonly class NodesSourcesUrlGenerator
{
    public function __construct(
        private NodesSourcesPathAggregator $pathAggregator,
        private ?NodesSources $nodeSource = null,
        private bool $forceLocale = false,
        private bool $forceLocaleWithUrlAlias = false,
    ) {
    }

    private function isNodeSourceHome(NodesSources $nodeSource, ?NodePathTree $tree): bool
    {
        return $tree?->isHome((int) $nodeSource->getNode()->getId()) ?? $nodeSource->getNode()->isHome();
    }

    /**
     * Return a NodesSources url without hostname and without
     * root folder.
     *
     * It returns a relative url to Roadiz, not relative to your server root.
     */
    public function getNonContextualUrl(array $parameters = []): string
    {
        if (null === $this->nodeSource) {
            throw new \RuntimeException('Cannot generate an URL for a NULL NodesSources');
        }

        $tree = NodePathTree::fromParameters($parameters, $this->nodeSource);

        if ($this->isNodeSourceHome($this->nodeSource, $tree)) {
            if (
                $this->nodeSource->getTranslation()->isDefaultTranslation()
                && false === $this->forceLocale
            ) {
                return '';
            }

            return $this->nodeSource->getTranslation()->getPreferredLocale();
        }

        $path = $this->pathAggregator->aggregatePath($this->nodeSource, $parameters);

        /*
         * If using node-name, we must use shortLocale when current
         * translation is not the default one.
         */
        if ($this->urlNeedsLocalePrefix($this->nodeSource, $tree)) {
            $path = $this->nodeSource->getTranslation()->getPreferredLocale().'/'.$path;
        }

        /*
         * Add non default format at the path end.
         */
        if (isset($parameters['_format']) && in_array($parameters['_format'], ['xml', 'json', 'pdf'])) {
            $path .= '.'.$parameters['_format'];
        }

        return $path;
    }

    private function useUrlAlias(NodesSources $nodesSources, ?NodePathTree $tree): bool
    {
        if (null !== $tree) {
            $nodeId = (int) $nodesSources->getNode()->getId();

            return $tree->identifier($nodeId, NodePathTree::translationId($nodesSources)) !== $tree->nodes[$nodeId]['nodeName'];
        }

        if ($nodesSources->getIdentifier() !== $nodesSources->getNode()->getNodeName()) {
            return true;
        }

        return false;
    }

    private function urlNeedsLocalePrefix(NodesSources $nodesSources, ?NodePathTree $tree): bool
    {
        /*
         * Needs a prefix only if translation is not default AND nodeSource does not have an Url alias
         * for this translation.
         * Of course we force prefix if admin said so…
         * Or we can force prefix only when we use urlAliases
         */
        if (
            (
                !$this->useUrlAlias($nodesSources, $tree)
                && !$nodesSources->getTranslation()->isDefaultTranslation()
            )
            || (
                $this->useUrlAlias($nodesSources, $tree)
                && !$nodesSources->getTranslation()->isDefaultTranslation()
                && true === $this->forceLocaleWithUrlAlias
            )
            || true === $this->forceLocale
        ) {
            return true;
        }

        return false;
    }
}
