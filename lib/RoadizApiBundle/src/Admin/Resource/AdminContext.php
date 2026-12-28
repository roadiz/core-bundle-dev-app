<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * What a back-office client needs to know about the website before showing anything (`GET /api/admin/context`): its
 * identity, features, URL rules and the menu of the current token.
 *
 * Only what every back-office user may know: no version, no other setting nor configuration.
 *
 * @internal
 */
final readonly class AdminContext implements AdminResourceInterface
{
    /**
     * @param array{name: string|null, mainColor: string|null}                                                                                                             $site
     * @param array<string, bool>                                                                                                                                          $features
     * @param array{forceLocale: bool, forceLocaleWithUrlAliases: bool}                                                                                                    $urls
     * @param list<array{key: string, label: string, listing: string|null, filters: \ArrayObject<string, mixed>, link: string|null, children: list<array<string, mixed>>}> $menu
     */
    public function __construct(
        private User $user,
        /** `name` and `mainColor` (a CSS color) of the website, from the `site_name` and `main_color` settings; null when not set. */
        public array $site,
        /** Optional Roadiz bundles, and whether each one is installed: `rozier`, `solr`, `twoFactor` and `users`. */
        public array $features,
        /**
         * When the path of a node-source starts with its language: always with `forceLocale`; otherwise only out of
         * the default translation, for a path without URL alias, or for every path with `forceLocaleWithUrlAliases`.
         */
        public array $urls,
        /**
         * Menu entries the token may see: `key`, `label` (in the language of the user), `listing` (its key in
         * `/api/admin/listings`, null when unknown or not readable) with its `filters`, `link` (back-office page, null
         * without one) and `children`, entries of the same shape.
         */
        public array $menu,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): User
    {
        return $this->user;
    }
}
