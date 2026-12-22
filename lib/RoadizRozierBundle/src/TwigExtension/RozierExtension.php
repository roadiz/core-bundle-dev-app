<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\TwigExtension;

use RZ\Roadiz\Core\AbstractEntities\NodeInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Themes\Rozier\RozierServiceRegistry;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class RozierExtension extends AbstractExtension implements GlobalsInterface
{
    private const IFRAME_ATTRIBUTES = [
        'title', 'name', 'class', 'style', 'width', 'height', 'loading', 'frameborder',
        'allow', 'allowfullscreen', 'referrerpolicy', 'sandbox',
    ];

    public function __construct(
        private readonly RozierServiceRegistry $rozierServiceRegistry,
        private readonly DecoratedNodeTypes $nodeTypesBag,
    ) {
    }

    public function getGlobals(): array
    {
        return [
            'rozier' => $this->rozierServiceRegistry,
            'nodeStatuses' => NodeStatus::allLabelsAndValues(),
            'thumbnailFormat' => [
                'quality' => 50,
                'fit' => '128x128',
                'sharpen' => 5,
                'inline' => false,
                'picture' => true,
                'controls' => false,
                'loading' => 'lazy',
            ],
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('getNodeType', [$this, 'getNodeType']),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('iframes_only', [$this, 'getIframesOnly'], ['is_safe' => ['html']]),
        ];
    }

    /**
     * Rebuild the iframes of an embed code from their URL and presentation attributes,
     * anything else is dropped.
     * An iframe always scrolls: the script which could resize it is dropped.
     */
    public function getIframesOnly(?string $embedCode): string
    {
        if (null === $embedCode || '' === trim($embedCode)) {
            return '';
        }

        $source = new \DOMDocument();
        if (!$source->loadHTML('<?xml encoding="UTF-8">'.$embedCode, LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }

        $html = '';
        foreach ($source->getElementsByTagName('iframe') as $iframe) {
            $src = trim($iframe->getAttribute('src'));
            // Absolute web URLs, protocol-relative URLs and local paths
            if (1 !== preg_match('#^(?:https?:/)?/#i', $src)) {
                continue;
            }
            $attributes = sprintf('src="%s"', htmlspecialchars($src, ENT_QUOTES, 'UTF-8'));
            foreach (self::IFRAME_ATTRIBUTES as $name) {
                if ($iframe->hasAttribute($name)) {
                    $attributes .= sprintf(' %s="%s"', $name, htmlspecialchars($iframe->getAttribute($name), ENT_QUOTES, 'UTF-8'));
                }
            }
            $html .= '<iframe '.$attributes.'></iframe>';
        }

        return $html;
    }

    public function getNodeType(mixed $object): ?NodeType
    {
        if (null === $object) {
            return null;
        }

        if (is_string($object)) {
            return $this->nodeTypesBag->get($object);
        }

        if ($object instanceof StackType) {
            return $this->nodeTypesBag->get($object->getNodeTypeName());
        }

        if ($object instanceof NodeInterface) {
            return $this->nodeTypesBag->get($object->getNodeTypeName());
        }

        if ($object instanceof NodesSources) {
            return $this->nodeTypesBag->get($object->getNodeTypeName());
        }

        throw new \RuntimeException('Unexpected object type');
    }
}
