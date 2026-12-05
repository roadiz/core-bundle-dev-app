<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Routing;

use League\Flysystem\FilesystemOperator;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\Documents\UrlGenerators\AbstractDocumentUrlGenerator;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Shared service: document and options set by a request never outlive it.
 */
final class DocumentUrlGenerator extends AbstractDocumentUrlGenerator implements ResetInterface
{
    private readonly array $initialOptions;

    public function __construct(
        FilesystemOperator $documentsStorage,
        UrlHelper $urlHelper,
        private readonly UrlGeneratorInterface $urlGenerator,
        CacheItemPoolInterface $optionsCacheAdapter
    ) {
        parent::__construct($documentsStorage, $urlHelper, $optionsCacheAdapter);
        $this->initialOptions = $this->options;
    }

    public function reset(): void
    {
        $this->document = null;
        $this->options = $this->initialOptions;
    }

    /**
     * @return string
     */
    protected function getRouteName(): string
    {
        return 'interventionRequestProcess';
    }

    protected function getProcessedDocumentUrlByArray(bool $absolute = false): string
    {
        if (null === $this->getDocument()) {
            throw new \InvalidArgumentException('Cannot get URL from a NULL document');
        }

        $referenceType = $absolute ? UrlGeneratorInterface::ABSOLUTE_URL : UrlGeneratorInterface::ABSOLUTE_PATH;

        $routeParams = [
            'queryString' => $this->optionCompiler->compile($this->options),
            'filename' => $this->getDocument()->getRelativePath(),
        ];

        return $this->urlGenerator->generate(
            $this->getRouteName(),
            $routeParams,
            $referenceType
        );
    }
}
