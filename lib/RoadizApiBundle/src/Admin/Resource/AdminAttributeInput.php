<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Attribute;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * Body of `POST /api/admin/attributes` (AttributeManager::create), validated by the service as the back-office form.
 *
 * @internal
 */
final class AdminAttributeInput
{
    /**
     * @param list<int> $documents
     */
    public function __construct(
        /** Code, stored as a unique slug. */
        public string $code = '',
        /** Value type: 0 string, 1 date-time, 2 boolean, 3 integer, 4 decimal, 5 percent, 6 email, 7 color, 8 enum, 9 date, 10 country. */
        public int $type = 0,
        /** Hexadecimal color (`#rrggbb`), null for none. */
        public ?string $color = null,
        public bool $searchable = false,
        public ?int $weight = 0,
        /** Attribute group id, null without group. */
        public ?int $group = null,
        /** Realm id of new node values, null for none. */
        public ?int $defaultRealm = null,
        /** Ordered document ids. */
        public array $documents = [],
    ) {
    }

    /**
     * The attribute to create, not persisted: the subject of the CREATE vote.
     */
    #[Ignore]
    public function getEntity(): Attribute
    {
        return (new Attribute())->setCode($this->code);
    }
}
