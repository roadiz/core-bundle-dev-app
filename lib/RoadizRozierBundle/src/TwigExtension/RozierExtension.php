<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\TwigExtension;

use RZ\Roadiz\Core\AbstractEntities\NodeInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\RozierBundle\Breadcrumbs\BreadcrumbsItem;
use RZ\Roadiz\RozierBundle\Breadcrumbs\BreadcrumbsItemFactoryInterface;
use RZ\Roadiz\RozierBundle\Model\BookmarkCollection;
use RZ\Roadiz\RozierBundle\RozierServiceRegistry;
use RZ\Roadiz\RozierBundle\TranslateAssistant\NullTranslateAssistant;
use RZ\Roadiz\RozierBundle\TranslateAssistant\TranslateAssistantInterface;
use RZ\Roadiz\RozierBundle\Vite\JsonManifestResolver;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class RozierExtension extends AbstractExtension implements GlobalsInterface
{
    private const array IFRAME_ATTRIBUTES = [
        'title', 'name', 'class', 'style', 'width', 'height', 'loading', 'frameborder',
        'allow', 'allowfullscreen', 'referrerpolicy', 'sandbox',
    ];

    public function __construct(
        private readonly RozierServiceRegistry $rozierServiceRegistry,
        private readonly DecoratedNodeTypes $nodeTypesBag,
        private readonly JsonManifestResolver $manifestResolver,
        private readonly TranslateAssistantInterface $translateAssistant,
        private readonly BookmarkCollection $bookmarkCollection,
        private readonly BreadcrumbsItemFactoryInterface $breadcrumbItemFactory,
        private readonly PreviewResolverInterface $previewResolver,
        private readonly bool $livePreviewEnabled,
        /** @var int[] */
        private readonly array $livePreviewViewportWidths,
    ) {
    }

    #[\Override]
    public function getGlobals(): array
    {
        return [
            'rozier' => $this->rozierServiceRegistry,
            'nodeStatuses' => NodeStatus::allLabelsAndValues(),
            'bookmarks' => $this->bookmarkCollection->getBookmarkItems(),
            'thumbnailFormat' => [
                'quality' => 50,
                'crop' => '1:1',
                'width' => 128,
                'sharpen' => 5,
                'inline' => false,
                'picture' => true,
                'controls' => false,
                'loading' => 'lazy',
            ],
            'translateAssistantEnabled' => !$this->translateAssistant instanceof NullTranslateAssistant,
            'translateAssistantSupportRephrase' => $this->translateAssistant->supportRephrase(),
            'preview_required_role' => $this->previewResolver->getRequiredRole(),
            'live_preview' => [
                'enabled' => $this->livePreviewEnabled,
                'viewport_widths' => $this->livePreviewViewportWidths,
            ],
        ];
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('getNodeType', $this->getNodeType(...)),
            new TwigFunction('translateAssistantUsage', $this->translateAssistant->usage(...)),
            new TwigFunction('getBreadcrumbsItem', $this->getBreadcrumbsItem(...)),
            new TwigFunction('manifest_script_tags', $this->getManifestScriptTags(...), ['is_safe' => ['html']]),
            new TwigFunction('manifest_style_tags', $this->getManifestStyleTags(...), ['is_safe' => ['html']]),
            new TwigFunction('manifest_preload_tags', $this->getManifestPreloadTags(...), ['is_safe' => ['html']]),
        ];
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('iframes_only', $this->getIframesOnly(...), ['is_safe' => ['html']]),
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

    public function getBreadcrumbsItem(?object $item): ?BreadcrumbsItem
    {
        return $this->breadcrumbItemFactory->createBreadcrumbsItem($item);
    }

    public function getManifestScriptTags(string $name): string
    {
        return implode('', array_map(fn ($cssFilePath) => sprintf(
            '<script async type="module" src="%s"></script>',
            htmlspecialchars((string) $cssFilePath, ENT_QUOTES, 'UTF-8')
        ), $this->manifestResolver->getEntrypointScriptFiles($name)));
    }

    public function getManifestStyleTags(string $name): string
    {
        return implode('', array_map(fn ($cssFilePath) => sprintf(
            '<link rel="stylesheet" href="%s">',
            htmlspecialchars((string) $cssFilePath, ENT_QUOTES, 'UTF-8')
        ), $this->manifestResolver->getEntrypointCssFiles($name)));
    }

    public function getManifestPreloadTags(string $name): string
    {
        return implode('', array_map(fn ($preloadFilePath) => sprintf(
            '<link rel="preload" href="%s" as="%s">',
            htmlspecialchars((string) $preloadFilePath['href'], ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string) $preloadFilePath['as'], ENT_QUOTES, 'UTF-8')
        ), $this->manifestResolver->getEntrypointPreloadFiles($name)));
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
