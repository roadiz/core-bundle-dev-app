<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\TwigExtension;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class RozierExtension extends AbstractExtension
{
    private const IFRAME_ATTRIBUTES = [
        'title', 'name', 'class', 'style', 'width', 'height', 'loading', 'frameborder',
        'allow', 'allowfullscreen', 'referrerpolicy', 'sandbox',
    ];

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
        if (!$source->loadHTML('<?xml encoding="UTF-8">' . $embedCode, LIBXML_NOERROR | LIBXML_NOWARNING)) {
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
            $html .= '<iframe ' . $attributes . '></iframe>';
        }

        return $html;
    }
}
