<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Message;

use RZ\Roadiz\CoreBundle\Message\AsyncMessage;

/**
 * Rebuilds the whole Solr index (SolrFullReindexer), on behalf of the user who queued it.
 */
final readonly class SolrFullReindexMessage implements AsyncMessage
{
    public function __construct(
        public string $username,
    ) {
    }
}
