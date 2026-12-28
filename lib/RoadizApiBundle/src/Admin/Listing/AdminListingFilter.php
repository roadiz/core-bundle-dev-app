<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

/**
 * A query parameter accepted by an administration listing.
 *
 * @experimental the contract may still change
 */
final readonly class AdminListingFilter
{
    /**
     * Value shapes: `strings`, `ids` and `enums` accept `name[]`, `dateRange` `name[after|before]`,
     * `map` `name[key]`.
     *
     * @param 'string'|'strings'|'boolean'|'id'|'ids'|'locale'|'dateRange'|'map'|'enum'|'enums' $type
     * @param list<string>                                                                      $values allowed values of an `enum(s)`, or allowed keys of a `map`
     */
    public function __construct(
        public string $name,
        public string $type,
        public string $description,
        public bool $required = false,
        public array $values = [],
    ) {
    }

    /**
     * @return array{name: string, type: string, description: string, required: bool, values: list<string>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'description' => $this->description,
            'required' => $this->required,
            'values' => $this->values,
        ];
    }
}
