<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Solarium;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\Markdown\MarkdownInterface;
use RZ\Roadiz\SolrBundle\ClientRegistryInterface;
use RZ\Roadiz\SolrBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use Solarium\QueryType\Update\Query\Query;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Wrap a Solarium and a NodeSource together to ease indexing.
 */
#[Exclude]
class SolariumNodeSource extends AbstractSolarium
{
    public const string DOCUMENT_TYPE = 'NodesSources';
    public const string IDENTIFIER_KEY = 'node_source_id_i';

    public function __construct(
        protected readonly NodesSources $nodeSource,
        ClientRegistryInterface $clientRegistry,
        protected readonly EventDispatcherInterface $dispatcher,
        LoggerInterface $searchEngineLogger,
        MarkdownInterface $markdown,
    ) {
        parent::__construct($clientRegistry, $searchEngineLogger, $markdown);
    }

    #[\Override]
    public function getDocumentId(): int|string
    {
        return $this->nodeSource->getId() ?? throw new \RuntimeException('NodeSource must have an ID');
    }

    /**
     * Get a key/value array representation of current node-source document.
     *
     * @param bool $subResource Tell when this field gathering is for a main resource indexation or a sub-resource
     *
     * @throws \Exception
     */
    #[\Override]
    public function getFieldsAssoc(bool $subResource = false): array
    {
        $event = new NodesSourcesIndexingEvent($this->nodeSource, [], $this, $subResource);
        /** @var NodesSourcesIndexingEvent $event */
        $event = $this->dispatcher->dispatch($event);

        return $event->getAssociations();
    }

    /**
     * Remove any document linked to current node-source.
     */
    #[\Override]
    public function clean(Query $update): bool
    {
        $update->addDeleteQuery(
            static::IDENTIFIER_KEY.':"'.$this->nodeSource->getId().'"'.
            '&'.static::TYPE_DISCRIMINATOR.':"'.static::DOCUMENT_TYPE.'"'.
            '&locale_s:"'.$this->nodeSource->getTranslation()->getLocale().'"'
        );

        return true;
    }

    #[\Override]
    protected function getIdempotentIdentifier(): string
    {
        $namespace = explode('\\', $this->nodeSource::class);
        // get last 3 parts of namespace
        $namespace = array_slice($namespace, -3);

        return (new AsciiSlugger())->slug(implode(' ', $namespace))->lower()->snake().'.'.$this->nodeSource->getId();
    }
}
