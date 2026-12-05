<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;

/**
 * Parameters of an administration search, validated by AdminSearchProvider.
 */
final readonly class AdminSearchQuery
{
    /**
     * @param string                          $search    searched text, at least AdminSearchProvider::MIN_LENGTH characters
     * @param non-empty-list<string>|null     $nodeTypes node-type names (`nodeType[]`)
     * @param string|null                     $locale    translation locale (`locale`)
     * @param Node|null                       $under     readable node whose subtree (itself included) is searched (`under`)
     * @param non-empty-list<NodeStatus>|null $statuses  node statuses (`status[]`), null for every status but deleted
     */
    public function __construct(
        public string $search,
        public ?array $nodeTypes = null,
        public ?string $locale = null,
        public ?Node $under = null,
        public ?array $statuses = null,
    ) {
    }
}
