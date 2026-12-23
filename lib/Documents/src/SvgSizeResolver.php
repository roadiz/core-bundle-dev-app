<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\Documents\Models\DocumentInterface;

final class SvgSizeResolver
{
    private ?\DOMDocument $xmlDocument = null;
    private ?\DOMNode $svgNode = null;

    public function __construct(
        private readonly DocumentInterface $document,
        private readonly FilesystemOperator $documentsStorage,
    ) {
    }

    /**
     * @return array|null [$x, $y, $width, $height]
     */
    private function getViewBoxAttributes(): ?array
    {
        $viewBox = $this->getSvgNodeAttributes()->getNamedItem('viewBox');
        if (null !== $viewBox && '' !== $viewBox->textContent) {
            return explode(' ', $viewBox->textContent);
        }

        return null;
    }

    private function getIntegerAttribute(string $name): ?int
    {
        $attribute = $this->getSvgNodeAttributes()->getNamedItem($name);
        if (
            null !== $attribute
            && '' !== $attribute->textContent
            && !\str_contains($attribute->textContent, '%')
        ) {
            return (int) $attribute->textContent;
        }

        return null;
    }

    /**
     * First, find width attr, then resolve width from viewBox, 0 when the SVG has neither.
     *
     * @throws \RuntimeException when the file cannot be read or is not an SVG
     */
    public function getWidth(): int
    {
        $widthAttr = $this->getIntegerAttribute('width');
        if (null !== $widthAttr) {
            return $widthAttr;
        }

        $viewBoxAttr = $this->getViewBoxAttributes();
        if (null !== $viewBoxAttr) {
            [$x, $y, $width, $height] = $viewBoxAttr;

            return (int) $width;
        }

        return 0;
    }

    /**
     * First, find height attr, then resolve height from viewBox, 0 when the SVG has neither.
     *
     * @throws \RuntimeException when the file cannot be read or is not an SVG
     */
    public function getHeight(): int
    {
        $heightAttr = $this->getIntegerAttribute('height');
        if (null !== $heightAttr) {
            return $heightAttr;
        }
        $viewBoxAttr = $this->getViewBoxAttributes();
        if (null !== $viewBoxAttr) {
            [$x, $y, $width, $height] = $viewBoxAttr;

            return (int) $height;
        }

        return 0;
    }

    private function getSvgNode(): \DOMElement
    {
        if (null === $this->svgNode) {
            $svg = $this->getDOMDocument()->getElementsByTagName('svg');
            if (!isset($svg[0])) {
                throw new \RuntimeException('SVG does not contain a valid <svg> tag');
            }
            $this->svgNode = $svg[0];
        }

        return $this->svgNode;
    }

    private function getSvgNodeAttributes(): \DOMNamedNodeMap
    {
        /** @var \DOMNamedNodeMap|null $attributes */
        $attributes = $this->getSvgNode()->attributes;
        if (null === $attributes) {
            throw new \RuntimeException('SVG tag <svg> does not contain any attribute');
        }

        return $attributes;
    }

    /**
     * @throws FilesystemException
     */
    private function getDOMDocument(): \DOMDocument
    {
        if (null === $this->xmlDocument) {
            $mountPath = $this->document->getMountPath();
            if (null === $mountPath) {
                throw new \RuntimeException('SVG does not have file.');
            }
            $xmlDocument = new \DOMDocument();
            $svgSource = $this->documentsStorage->read($mountPath);
            // No network access, and entities are not expanded.
            if ('' === $svgSource || false === @$xmlDocument->loadXML($svgSource, \LIBXML_NONET)) {
                throw new \RuntimeException(sprintf('SVG (%s) could not be loaded.', $mountPath));
            }
            $this->xmlDocument = $xmlDocument;
        }

        return $this->xmlDocument;
    }
}
