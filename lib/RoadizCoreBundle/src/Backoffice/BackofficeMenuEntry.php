<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Backoffice;

/**
 * An entry of the back-office menu, see BackofficeMenuProviderInterface.
 *
 * @experimental the contract may still change
 */
final readonly class BackofficeMenuEntry
{
    /**
     * @param string                    $key      stable identifier, unique among its siblings
     * @param string                    $label    translation key (`messages` domain), or plain text
     * @param list<string>              $roles    the entry is shown to users holding any of them, to every back-office user when empty
     * @param string|null               $listing  administration listing it opens: class name of the listed entity, followed by `::{operation}` for a variant
     * @param array<string, mixed>      $filters  query parameters of the listing
     * @param string|null               $link     path or URL of its page in the back-office, when it has one
     * @param list<BackofficeMenuEntry> $children never shown without their parent
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $roles = [],
        public ?string $listing = null,
        public array $filters = [],
        public ?string $link = null,
        public array $children = [],
    ) {
    }
}
