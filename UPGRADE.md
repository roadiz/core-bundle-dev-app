# Upgrade guide

- [Upgrade to 2.8](#upgrade-to-28)
- [Upgrade to 2.7](#upgrade-to-27)
- [Upgrade to 2.6](#upgrade-to-26)
- [Upgrade to 2.5](#upgrade-to-25)
- [Upgrade to 2.4](#upgrade-to-24)
- [Upgrade to 2.3](#upgrade-to-23)
- [Upgrade to 2.2](#upgrade-to-22)
- [Upgrade to 2.1](#upgrade-to-21)

# Upgrade to 2.8

Roadiz 2.8 moves to Doctrine ORM 3 and PHP 8.4; the back-office interface is the same as in 2.7. This section lists
the operations to perform. Why, diffs and edge cases: [Upgrading to 2.8: details][u28].

[u28]: https://docs.roadiz.io/developer/upgrade/2.8.html

## Requirements

- **PHP 8.4** or newer, 8.5 supported, with the `xmlreader` extension ([details][u28-php]).
- **Doctrine ORM 3**, DBAL 4 and Persistence 4: every third-party bundle must support ORM 3 ([details][u28-orm]).
- `roadiz/nodetype-contracts` `^4.0.0` if you implement `NodeTypeInterface` yourself ([details][u28-every]).

## Upgrade steps

1. **Back up the database and let the Messenger workers empty their queues** ([why][u28-deploy]).
2. **Update `composer.json`**, then run `composer update --no-scripts` ([details][u28-packages]): `"php": ">=8.4"`,
   Roadiz packages `2.8`, `doctrine/orm` `^3.6`, `doctrine/doctrine-bundle` `^2.19`, `scienta/doctrine-json-functions`
   `^6.0`, and `doctrine/doctrine-fixtures-bundle` `^4.3` (dev). The `cache:clear` script would fail until step 7.
3. **Update `config/packages/doctrine.yaml`**: also remove `auto_generate_proxy_classes` and `proxy_dir` from
   `when@prod`, switch `type: annotation` mappings to `type: attribute`, and keep `types:` under `dbal:` even with
   several `connections:` ([details][u28-doctrine]).

   ```diff
    doctrine:
        dbal:
   +        types:
   +            array:
   +                class: RZ\Roadiz\CoreBundle\Doctrine\DBAL\Types\ArrayType
        orm:
   -        auto_generate_proxy_classes: true
   -        enable_lazy_ghost_objects: true
   +        enable_native_lazy_objects: true
   ```
4. **Port your code to ORM 3 and your custom DBAL types to DBAL 4**, then run PHPStan with `phpstan/phpstan-doctrine`
   ([changes][u28-code]).
5. **Add `unpublishable: true`** to the node-types that should show the unpublication date ([details][u28-every]).
   ⚠ A node-type declaring its own `unpublished_at` field breaks the update: drop it, delete its generated class and
   keep its data ([procedure][u28-unpublished]).
6. **Update `config/packages/role_hierarchy.yaml`**: declare `ROLE_ACCESS_DOCUMENTS_PRIVACY` under `ROLE_SUPERADMIN`,
   add `ROLE_ACCESS_PREVIEW` under a redefined `ROLE_BACKEND_USER`, and grant the roles some groups now need
   ([list][u28-roles]).
7. **Regenerate the node-source entities, run the migrations, then diff your own schema** ([details][u28-schema]):

   ```bash
   bin/console generate:nsentities
   bin/console doctrine:migrations:migrate
   bin/console doctrine:migrations:diff     # review the generated migration, then migrate again
   bin/console doctrine:migrations:migrate
   bin/console doctrine:schema:validate
   ```
8. **Review your overrides** against the breaking changes below: services redefined with explicit arguments, copied
   controllers, reused form types, template overrides.
9. **Copy the server settings**, unless you did for 2.7.71 ([details][u28-server]): the nginx or Caddy rule sandboxing
   public files, the `http_client` channel excluded from the production Monolog handlers, a `memory_limit` for the
   Messenger workers. Also configure a Messenger `failure_transport`, unless you did for 2.7.72.
10. **Check your scripts and deployment steps**: `translations:*` and `users:*` commands fail on unsafe operations,
    imports save everything or nothing ([details][u28-deploy]).
11. **Publish the assets, clear the caches and the Redis sessions, restart the workers**: `bin/console assets:install`,
    `bin/console cache:clear`, `bin/console cache:pool:clear --all`, `bin/console messenger:stop-workers`.
12. **Coming from 2.7.66 or older**: run `bin/console realms:inheritance:rebuild` and `bin/console documents:size`
    ([2.7 notes](#search-and-realms-since-2764)). The documents storage must be reachable: `documents:size` lists the
    images it cannot read, and keeps their size.
13. **With the Solr bundle**: run `bin/console solr:reindex`, even from the latest 2.7: the indexed text of pages
    changes ([details][u28-deploy]).
14. **Run `bin/console users:duplicates`**, and rename one account of each pair it lists ([details][u28-deploy]).

## Breaking changes to check in your code

Each link says who is concerned and what to do.

- **Doctrine**: native lazy objects replace proxy classes ([details][u28-code]); the
  `RZ\Roadiz\Core\AbstractEntities\AbstractField` alias is removed ([details][u28-services]).
- ⚠ **Forms are bound to input objects** and saved by services: a reused or extended form bound to an entity silently
  saves nothing. Node [settings][u28-node-form], [node-source and SEO][u28-ns-form], [documents][u28-documents],
  [tags][u28-tags], [site configuration][u28-config], [users and groups][u28-users], [custom forms and
  attributes][u28-cfa], [realms and node-type decorators][u28-api-30].
- **Controllers and services**: [voters, voting strategy, read-only tokens, constructors][u28-services];
  [node-type admin controllers][u28-single-nt]; [copied node controllers, `NodeBulkActionTrait`, templates][u28-copied];
  [list sorting and secret fields][u28-sorting].
- **Markdown**: links to unsafe URLs (`javascript:`…) are no longer rendered ([details][u28-markdown]).
- **Events**: [node events after the flush][u28-events]; [local caches cleared after the commit][u28-caches]; custom
  form webhooks need an `async` worker ([details][u28-cfa]).
- **Rules**: [node-source field votes][u28-votes]; [document attachments][u28-attach]; [chroot nodes][u28-chroot];
  [choice lists without a placeholder][u28-choices];
  [validation constraints][u28-constraints]; [node-type rules][u28-nt-rules]; [translating with offspring][u28-translate];
  [attribute values][u28-attributes]; [translations and `openid_default_roles` setting][u28-config];
  [users and groups][u28-user-voters]; [own credentials and impersonation][u28-users];
  [refused file types and largest image][u28-documents]; [custom form names and webhook credentials][u28-cfa].
- **Messages and routes**: [`TranslateNodeMessage` user id][u28-assistant]; removed routes `foldersExportPage`
  ([details][u28-documents]) and `translationsSetDefaultPage` ([details][u28-config]);
  [translated violations][u28-messages]; [plain text back-office messages][u28-plain-text]; [other changes][u28-other].
- ⚠ **Solr**: node-sources in content-hiding realms are indexed with their full text: query Solr through
  `NodeSourceSearchHandler` or add the realm filters ([details](https://docs.roadiz.io/developer/optional-bundles/solr-bundle.html#realms)).

Other changes need no action unless you rely on the previous behaviour ([behaviour changes][u28-behaviour]).
Deprecated APIs and their replacements: [deprecations][u28-deprecations].

## Optional `roadiz/api-bundle`

New optional bundle: an administration REST API under `/api/admin/*`, inactive until `roadiz_api.admin.enabled` is
`true`. Install and enable it with the [API Bundle guide](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#installation).

- **Clients and bundles written against contract `0.26.0`**: `0.27.0` adds node-source, attribute, realm, stack type,
  version revert, document and folder writes, `ETag`/`If-Match` (`412`) and `POST /api/admin/batch`; bundle
  operations may set `roadiz_api.etag` (`false`, `{ignore: […]}`) and `roadiz_api.batch: false`, and service-backed
  translation handlers implement `check()` ([details][u28-api]).
- **Clients and bundles written against contract `0.27.0`**: `0.28.0` adds document downloads, tag, URL alias,
  redirection and attribute writes, tag and redirection bulk actions, cache clears, the Solr full reindex and node-type
  exports; costly operations use the costly limiter whatever their method, and the `subjectless` audit exemption
  accepts a write without URI variable nor input. With several hosts, set a shared `LOCK_DSN` for the
  `solr-full-reindex` lock ([details][u28-api-28]).
- **Clients and bundles written against contract `0.28.0`**: `0.29.0` adds custom form, field and answer management
  (writes, CRM webhook with a write-only configuration, translations, answer processing, deletion and CSV export);
  custom form `/usage` answers `404` instead of `403` without the role ([details][u28-api-29]).
- **Clients and bundles written against contract `0.29.0`**: `0.30.0` adds user, group, setting, language, webhook, realm
  and node-type decorator management, the node CSV export, user, custom form, attribute and webhook bulk actions, the
  paths of each listing, and tokens without administration (`--no-admin`, `roadiz_api.admin.administration_roles`):
  check that your voters read the token roles, not the `User` entity. `findReadable()` of a bulk action may receive UUID
  strings, `?dryRun=1` on the revocation of your own token no longer revokes it, and the dry run of a custom form
  webhook no longer tells whether a configuration key is set. New `roadiz_api.admin` options: `token_retention_days`
  (`api:tokens:purge`, daily), `csv_export_max_sources` and `extra_administration_roles` ([details][u28-api-30]).
- **Clients and bundles written against contract `0.30.0`**: `0.31.0` adds token rotation for browser applications, the
  back-office context and menu, node addresses and the effects of moves on them, publication filters, more facets, the
  grouped activity, the language of labels, and shared blocks; `0.32.0` adds subtree and missing language filters
  and two sorts to the node listing. ⚠ Add the `^/api/cli/token/rotate$` rule to
  `security.yaml` before the `^/api/cli/` one, and install the `sodium` PHP extension ([details][u28-api-31]).

[u28-php]: https://docs.roadiz.io/developer/upgrade/2.8.html#php-8-4-minimum
[u28-orm]: https://docs.roadiz.io/developer/upgrade/2.8.html#doctrine-orm-3
[u28-packages]: https://docs.roadiz.io/developer/upgrade/2.8.html#updated-packages
[u28-doctrine]: https://docs.roadiz.io/developer/upgrade/2.8.html#doctrine-configuration-changes
[u28-code]: https://docs.roadiz.io/developer/upgrade/2.8.html#code-changes-required-in-your-project
[u28-every]: https://docs.roadiz.io/developer/upgrade/2.8.html#every-project
[u28-unpublished]: https://docs.roadiz.io/developer/upgrade/2.8.html#projects-that-already-declared-an-unpublished-at-node-type-field
[u28-roles]: https://docs.roadiz.io/developer/upgrade/2.8.html#roles
[u28-schema]: https://docs.roadiz.io/developer/upgrade/2.8.html#checking-the-schema
[u28-deploy]: https://docs.roadiz.io/developer/upgrade/2.8.html#deployment
[u28-server]: https://docs.roadiz.io/developer/upgrade/2.8.html#web-server-logs-and-workers
[u28-services]: https://docs.roadiz.io/developer/upgrade/2.8.html#voters-and-services-in-your-php-code
[u28-node-form]: https://docs.roadiz.io/developer/upgrade/2.8.html#custom-node-form-bound-to-nodesettingsinput
[u28-ns-form]: https://docs.roadiz.io/developer/upgrade/2.8.html#nodesourcetype-and-nodesourceseotype-bound-to-nodessourcesinput
[u28-documents]: https://docs.roadiz.io/developer/upgrade/2.8.html#documents-and-folders
[u28-tags]: https://docs.roadiz.io/developer/upgrade/2.8.html#tags
[u28-config]: https://docs.roadiz.io/developer/upgrade/2.8.html#settings-translations-webhooks-and-redirections
[u28-users]: https://docs.roadiz.io/developer/upgrade/2.8.html#users-groups-and-two-factor-authentication
[u28-cfa]: https://docs.roadiz.io/developer/upgrade/2.8.html#custom-forms-and-attributes
[u28-single-nt]: https://docs.roadiz.io/developer/upgrade/2.8.html#new-votes-in-abstractsinglenodetypecontroller
[u28-copied]: https://docs.roadiz.io/developer/upgrade/2.8.html#copied-controllers-nodebulkactiontrait-and-template-overrides
[u28-sorting]: https://docs.roadiz.io/developer/upgrade/2.8.html#back-office-list-sorting
[u28-markdown]: https://docs.roadiz.io/developer/upgrade/2.8.html#markdown
[u28-events]: https://docs.roadiz.io/developer/upgrade/2.8.html#node-events-dispatched-after-the-flush
[u28-caches]: https://docs.roadiz.io/developer/upgrade/2.8.html#local-caches-cleared-after-the-commit
[u28-choices]: https://docs.roadiz.io/developer/upgrade/2.8.html#choice-lists-without-a-placeholder
[u28-votes]: https://docs.roadiz.io/developer/upgrade/2.8.html#field-votes-and-refused-references
[u28-attach]: https://docs.roadiz.io/developer/upgrade/2.8.html#attaching-custom-form-answer-attachments
[u28-chroot]: https://docs.roadiz.io/developer/upgrade/2.8.html#a-node-that-is-a-user-chroot-cannot-be-deleted
[u28-constraints]: https://docs.roadiz.io/developer/upgrade/2.8.html#new-validation-constraints
[u28-nt-rules]: https://docs.roadiz.io/developer/upgrade/2.8.html#node-type-rules
[u28-translate]: https://docs.roadiz.io/developer/upgrade/2.8.html#translating-into-a-language-the-node-already-has
[u28-attributes]: https://docs.roadiz.io/developer/upgrade/2.8.html#attribute-values
[u28-user-voters]: https://docs.roadiz.io/developer/upgrade/2.8.html#users-and-groups-voters
[u28-assistant]: https://docs.roadiz.io/developer/upgrade/2.8.html#translation-assistant-messages
[u28-messages]: https://docs.roadiz.io/developer/upgrade/2.8.html#translated-service-messages
[u28-plain-text]: https://docs.roadiz.io/developer/upgrade/2.8.html#back-office-messages-and-tooltips
[u28-other]: https://docs.roadiz.io/developer/upgrade/2.8.html#other-changes
[u28-behaviour]: https://docs.roadiz.io/developer/upgrade/2.8.html#behaviour-changes
[u28-deprecations]: https://docs.roadiz.io/developer/upgrade/2.8.html#deprecations
[u28-api]: https://docs.roadiz.io/developer/upgrade/2.8.html#admin-api-contract-0-27-0
[u28-api-28]: https://docs.roadiz.io/developer/upgrade/2.8.html#admin-api-contract-0-28-0
[u28-api-29]: https://docs.roadiz.io/developer/upgrade/2.8.html#admin-api-contract-0-29-0
[u28-api-30]: https://docs.roadiz.io/developer/upgrade/2.8.html#admin-api-contract-0-30-0
[u28-api-31]: https://docs.roadiz.io/developer/upgrade/2.8.html#admin-api-contract-0-31-0

# Upgrade to 2.7

- [⚠ Breaking changes and required actions](#-breaking-changes-and-required-actions)
- [Behaviour changes](#behaviour-changes)
- [Deprecations](#deprecations)

## ⚠ Breaking changes and required actions

### Dependencies and bundles

- Symfony dependencies are upgraded to 7.4.
- `api-platform/*` **4.2** minimum (`^4.2`) is required, for TypeInfo-based property metadata.
- The obsolete `roadiz/fonts-bundle` is removed, with the `getFontsFilesPath()` and `getFontsFilesBasePath()` methods of
  `RZ\Roadiz\Documents\Models\FileAwareInterface`.
- The `rezozero/liform-bundle` fork is replaced with the official `limenius/liform-bundle`. It ships no Symfony Flex
  recipe, so it is **not** auto-registered: add it to your `config/bundles.php`, or `cache:clear` fails with
  *"Parent definition `Limenius\Liform\Transformer\AbstractTransformer` does not exist"*:
  ```php
  Limenius\LiformBundle\LimeniusLiformBundle::class => ['all' => true],
  ```

### Database, commands and workers

- Run the Doctrine migrations: Core migrations drop `nodes.sterile`, and add `nodes.shadow`, the custom form webhook
  columns and `webhooks.secret` (since 2.7.38).
- **Run `bin/console documents:privatize:derivatives` once after upgrading** (`--dry-run` only lists the changes).
  - It makes private, and moves to the private storage, every public thumbnail or raw copy of a private document that
    no node-source, tag, attribute or setting uses, and purges the processed assets cache of the documents it made
    private. Running it again changes nothing.
  - It only lists, for a manual review, the derivatives also used elsewhere and the public documents linked to custom
    form answers.
  - Documents referenced only by a project entity are not detected as used: review the `--dry-run` output first.
- On standalone Solr cores (e.g. `solr-precreate`), **run `bin/console solr:init` then `bin/console solr:reindex`
  once** (see [Solr](#solr)).
- Password-reset confirmation emails are now sent asynchronously through Messenger: run a worker on your `async`
  transport.

### Configuration

- GraphQL is no longer served by Roadiz: the GraphQL entry point, GraphiQL and GraphQL Playground (including routes
  declared by your project) answer **404**, whatever your configuration.
  - Set `api_platform.graphql.enabled: false` in `config/packages/api_platform.yaml`.
  - Remove any GraphQL route from `config/routes.yaml`.
  - Remove non-empty `graphQlOperations` from your `config/api_resources/*.yml` files, or the whole API answers 500.
- Custom forms and the contact form return a constraint violation list in JSON format
  (`roadiz_core.useConstraintViolationList: true`). To use it, set `roadiz_core.customFormPostOperationName` to your
  custom form operation name.
- Remove `types: [WebResponse]` from the `WebResponse` resource in `config/api_resources/web_response.yml`
  (`shortName: WebResponse` already sets the JSON-LD `@type`). API Platform passes operation `types` down to nested
  objects, so every `AutoChildrenNodeSourceWalker` below the first level of `blocks` was typed `WebResponse`.
- Both `login_link` firewalls of the reference `config/packages/security.yaml` (`api` and `main`) now bind `password`
  into `signature_properties`, so a password change invalidates any outstanding login-link email. The `main` firewall
  link also uses `check_post_only: true`, like the API link: the emailed link opens a small "confirm sign-in" page that
  auto-submits a POST, instead of authenticating on a plain GET. Apply both to your own `security.yaml`.
- Recommended web server change: serve public SVG, HTML and XML documents from `/files/` with
  `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`, as the example
  `docker/nginx/conf.d/default.dev.conf` and `docker/frankenphp/Caddyfile` now do. Apply it to your own nginx or Caddy
  configuration.
- New optional role `ROLE_ACCESS_DOCUMENTS_PRIVACY`: declare it in your `config/packages/role_hierarchy.yaml` (e.g.
  under `ROLE_SUPERADMIN`) and grant it to the groups that should keep this permission. Once declared, only users
  granted with it can change whether a document is private in the back-office document form (the checkbox is
  read-only for others). Until it is declared, `ROLE_ACCESS_DOCUMENTS` still allows it.

### API clients and front-ends

- `POST /api/token` now rejects (401) a 2FA-enabled account authenticating with username and password only: a valid
  TOTP or backup code must be sent as an additional `_auth_code` field in the request body. Update any API client
  (mobile app, SPA, script) authenticating a 2FA-enabled user. Accounts without 2FA are unaffected.
- `POST /api/users/signup` with an already registered email returns the same success response as a fresh signup
  instead of a 422 identifying the email as taken. The existing account holder gets a "someone tried to sign up with
  your email" notification with a password-reset link. Signup forms relying on that 422 must rely on this email instead.
- Users referenced by node-source fields (e.g. a `User` many-to-one or many-to-many field) no longer expose
  `pictureUrl`, `groupNames`, `locale` nor their API IRI (`@id`, or the IRI-only reference), whatever the serialization
  groups declared in your `config/api_resources/*.yml` (`user` group included). Fields from groups you added on purpose
  (`human`, `user_personal`, `user_public`) are kept. Set `roadiz_core.exposeNodesSourcesUsersData: true` to restore
  the previous output.
- Tree-walker `children` (any `RZ\TreeWalker\WalkerInterface`, including your own walkers) no longer get a random `@id`
  skolem IRI (`/api/.well-known/genid/…`): the same content always serializes to the same JSON, cacheable by content
  (ETag). If your project exposes walkers in an array property (e.g. `CommonContent::$menus`), give it
  `#[ApiProperty(genId: false)]` **and** type its elements with your concrete walker class, otherwise top-level walkers
  still get a skolem IRI:
  ```php
  /** @var array<string, MenuNodeSourceWalker>|null */
  #[ApiProperty(genId: false)]
  public ?array $menus = null;
  ```
- Document `altSources` items (entities and DTOs) are normalized with the new minimal `document_source` group (since
  2.7.52): only `mimeType`, `type`, `relativePath` and `publicUrl` remain, as sources only differ by encoding.
  `imageWidth`, `imageHeight`, `mediaDuration`, `hotspot`, `alt`, `embedId`, `embedPlatform`, `imageAverageColor` and
  `processable` are no longer exposed on sources.
- Nodes and node-sources gated by a DENY-behaviour `Realm` are excluded from every API read path (`GET /api/nodes`,
  `/api/nodes_sources`, `/api/pages/{id}`, `/api/articles`, etc.), not only from `GET /api/web_response_by_path`.

### PHP code

- `FolderNormalizer`, `DocumentNormalizer`, `DocumentSourcesNormalizer`, `TagTranslationNormalizer`,
  `CustomFormNormalizer`, `AttributeValueNormalizer`, `NodesSourcesPathNormalizer` and `NodesSourcesTypeNormalizer`
  classes are removed from `RZ\Roadiz\CoreBundle\Serializer\Normalizer` (their service ids remain as deprecated
  aliases, see [Serialization](#api-responses-and-serialization)). Code type-hinting or instantiating them must use the
  matching `RZ\Roadiz\CoreBundle\Serializer\Enricher` class.
- `NodeSourceWalkerContext` requires a new `NodeTypeClassLocatorInterface` service in its constructor.
- `Node::sterile` property and `Node::isSterile()` method are removed.
- Deprecated `Node` status constants are removed in favor of the `NodeStatus` enum.
- Interface **setter** methods return `static` instead of `self`, for fluent interfaces in subclasses. Update your
  method signatures if you implement `AttributeValueInterface`, `AttributeValueTranslationInterface`,
  `BlocksAwareWebResponseInterface`, `ContextualizedDocumentInterface`, `DateTimedInterface`,
  `EntityListManagerInterface`, `LeafInterface`, `PositionedInterface` or `RealmsAwareWebResponseInterface`.
- `AbstractDocumentFinder::findVideosWithFilename()` and `findAudiosWithFilename()` now return arrays (since 2.7.52).
- `NodeVoter::EDIT_CONTENT` now grants access to a chrooted user's chroot node itself. Review your own `EDIT_CONTENT`
  checks (controllers, templates, API operations): use the new `NodeVoter::EDIT_BASE_CONTENT` attribute for actions
  that must exclude the user chroot (see [Nodes](#nodes)).
- Since 2.7.38, outbound webhooks and reverse-proxy (Varnish) and Cloudflare purges shared the private-network-blocking
  `HttpRequestMessage`: purges to a private host (`http://varnish`, a Docker IP) failed silently. Since 2.7.57, core
  purges dispatch the new `CachePurgeHttpRequestMessage`, handled with the raw `http_client`; `HttpRequestMessage` and
  `HttpRequestMessageInterface` keep the private-network guard.
  - If you dispatch `HttpRequestMessage` yourself to a host from your own configuration, switch to
    `CachePurgeHttpRequestMessage`. Never build it from a user-supplied URI.
  - A Node.js worker reading the `async` transport must also accept this new message type.
- Custom `solr:init` subscribers should print benign messages with `writeln()` or `note()`: a warning now makes
  `solr:init` fail. `AbstractSolrInitializationSubscriber` calls `/solr/{name}/schema` instead of
  `/api/collections/{name}/schema` and gains a protected `isFilter()` method.

### Back-office customizations

- The back-office node tree and node explorer are restricted to the user's chroot. A chrooted user can no longer
  browse the tree outside it, and the node explorer only lists nodes inside the chroot plus **published** nodes outside
  it (a shared published page can still be referenced, an unpublished one cannot). Node reference fields refuse newly
  added unpublished nodes outside the chroot; existing references to them are kept and shown as anonymous items. For
  chrooted users, the node explorer search uses the database instead of Solr.
- Twig front-end pages routed by `NodeRouter` (home page included) now apply DENY-behaviour realms like
  `GET /api/web_response_by_path`: a visitor the realm does not grant gets a 401 with the realm `WWW-Authenticate`
  challenge before your controller runs (`NodesSourcesRealmSubscriber`).
  - Controllers that only denied access have nothing to do.
  - Controllers that answered a denied visitor themselves (password form, redirection to a login page) are no longer
    called for that visitor: handle `UnauthorizedHttpException` in a `kernel.exception` listener for
    `cmf_routing_object` routes, or switch the realm to `hide_blocks`/`none` and keep the check in the controller.
  - If a project deliberately rendered a DENY-realm page to everyone, switch that realm to another behaviour.
- Back-office actions `nodesRemoveStackTypePage`, `customFormsDuplicatePage` and `documentsRandomPage` only accept
  `POST` requests with a CSRF token. If your project links to these routes or overrides their templates, use a `POST`
  form with `csrf_token('remove_stack_type')`, `csrf_token('custom_form_duplicate')` or `csrf_token('document_random')`
  in a `_token` field.
- The back-office document upload endpoint (`DocumentController::uploadAction`) requires a valid CSRF token again. The
  built-in Dropzone uploader already sends one in the ajax token header; only a custom uploader built directly against
  this endpoint needs updating.
- `review`, `reject` and `unarchive` node workflow transitions now require `NodeVoter::EDIT_STATUS`.

### Tree-walker and `WebResponse` performance (since 2.7.52)

Tree-walker normalization no longer issues one query per walker item and per documents, nodes reference or URL alias.
`WebResponse` blocks are prefetched automatically by the new `NodesSourcesPrefetcher`. See
[Avoid N+1 queries in tree-walkers][doc-walkers-n1].

[doc-walkers-n1]: https://docs.roadiz.io/developer/api/web_response.html#avoid-n-1-queries-in-tree-walkers

- Regenerate node-source entities (`bin/console generate:nsentities`) to get the new `set{Field}Dtos()` documents
  setters. Until then, documents fields are not prefetched: no error, but a warning is logged on cache warmup.
- If you extend `WebResponseOutputDataTransformer` with your own constructor, forward its new optional
  `$nodesSourcesPrefetcher` argument. Classes using `BlocksAwareWebResponseOutputDataTransformerTrait` directly must
  override `getNodesSourcesPrefetcher()`. Otherwise blocks are not prefetched.
- Call `NodesSourcesPrefetcher::prefetchWalkers()` in your `GetCommonContentController` for menus and footers walkers.
- Review `document_folders` in your `common_content` serialization groups: `DocumentDtoNormalizer` then loads the full
  `Document`, its folders and their translations (3 queries per document). Keep it only if API consumers read
  `folders` on common content documents.
- Nodes reference fields are prefetched through the generic `NodesSourcesRepository`, with the same publication, Realm
  and allowed node-types filters as generated getters. If you override `findByNodesSourcesAndFieldNameAndTranslation()`
  in a node-type repository to add your own filters, they are bypassed for prefetched fields: filter the result in your
  node-source getter instead.
- Tree-walker definitions using `NodeSourceDefinitionTrait::getQueryBuilder()` now fetch-join URL aliases. If your own
  definition paginates this query builder (`setMaxResults()`), a node-source with several URL aliases takes several
  rows.
- `GetWebResponseByPathController` now switches locale-aware services to the resolved item locale. Projects that worked
  around it in a `WebResponseDataTransformerInterface` decorator (calling
  `TranslatableListener::setTranslatableLocale()`) can remove it.

## Behaviour changes

These changes need no action unless your project relies on the previous behaviour.

### Accounts and authentication

- `UserChecker` checks whether an account is enabled after the password is verified (`checkPostAuth()`), no longer
  before (`checkPreAuth()`). On `POST /api/token` and the back-office login, a wrong password gets the same
  "Invalid credentials." answer for a disabled account as for an enabled one; a disabled account with the right
  password is still refused with its dedicated message. Switching to a disabled user (`_su`) is refused too.
- `POST /api/token` for a 2FA-enabled account requires `_auth_code` (see
  [API clients and front-ends](#api-clients-and-front-ends)): Scheb 2FA is session-based and could not run on the
  stateless `api_login` firewall.
- New rate limiters, pre-configured by their bundles: `password_request_email` (`RoadizUserBundle`) caps
  password-reset requests per targeted email address, in addition to the existing per-IP limiter; `two_factor_login`
  (`RoadizTwoFactorBundle`, applied as soon as the bundle is enabled) throttles the `2fa_login_check` step. Each bundle
  prepends its `framework.rate_limiter` entry and its own cache pool (`cache.password_request_email_limiter`,
  `cache.two_factor_login_limiter`), so the container compiles without project changes. Declare a limiter or a pool of
  the same name to override the default (project config takes precedence):
  ```yaml
  # config/packages/framework.yaml — optional, only to override the bundled defaults
  framework:
      rate_limiter:
          password_request_email:
              policy: 'fixed_window'
              limit: 5
              interval: '1 hour'
              cache_pool: 'cache.password_request_email_limiter'
          two_factor_login:
              policy: 'token_bucket'
              limit: 5
              rate: { interval: '1 minutes', amount: 5 }
              cache_pool: 'cache.two_factor_login_limiter'
  ```
- Whenever a user email changes (own profile, back-office user form, API, console command…), the previous address
  receives a notification email (`@RoadizCore/email/users/email_changed_email.*.twig`) once the change is saved. It
  does not show the new address. No email is sent on account creation or when the email stays the same.
- OpenID Connect id_token signatures are now verified (`SignedWith` constraint), and a token asserting
  `email_verified: false` is rejected. Review your IdP's JWKS endpoint and key rotation if you use OpenID login.

### Users and groups

- A chrooted user manager can no longer change another user's email nor username (read-only fields; the password field
  is already hidden since 2.7.58). Its own email and username stay editable, and unchrooted managers are unaffected. The
  form recognizes the current user's own account by entity id, no longer by username or email.

### Nodes

- Chrooted users can edit their chroot content: `NodeVoter::EDIT_CONTENT` grants access to the user chroot itself, no
  need for a neutral parent node anymore. On the chroot, the new `NodeVoter::EDIT_BASE_CONTENT` attribute locks the
  node-source title, publication dates and URL aliases (SEO page), and the new `NodeVoter::TRANSLATE` attribute
  prevents creating new translations.
- Back-office node creation forms only show the *visible* and *hide children* checkboxes to users allowed to edit node
  statuses (`ROLE_ACCESS_NODES_STATUS`), like status, locked and shadow; other users create nodes with the default
  values (visible, children shown). The form asks `NodeVoter::EDIT_STATUS` on the new node's parent before showing
  these fields, so a project voter overriding `EDIT_STATUS` is honoured; creating at root or directly under the user's
  chroot still only requires `ROLE_ACCESS_NODES_STATUS`.
- The node settings form no longer shows the "home" checkbox to chrooted users (`NodeController::editAction`, whatever
  the configured `roadiz_rozier.node_form`): only users without chroot can choose the home page.
- Duplicating a node (`NodeDuplicator`, used by the back-office duplicate and paste actions) copies the realms attached
  to the original node and its duplicated children. Back-office duplication also requires `NodeVoter::CREATE` on the
  original node's parent, or `NodeVoter::CREATE_AT_ROOT`, like pasting already did.
- `UniqueNodeGenerator::generateFromDto()` (back-office node creation, `POST /rz-admin/nodes/create`) requires
  `ROLE_ACCESS_TAGS` when a tag is given, and refuses the creation otherwise. `UniqueNodeGenerator::generate()` is
  unchanged and performs no access check (fixtures, project code).

### Realms

- DENY-behaviour realms apply to every API read path (see [API clients and front-ends](#api-clients-and-front-ends)) and
  to Twig pages (see [Back-office customizations](#back-office-customizations)).
- `GET /api/web_response_by_path` keeps answering 401 with a `WWW-Authenticate` challenge for a realm-protected page,
  including the home page (`/`, `/{locale}`), which no longer answers 404 (new
  `NodesSourcesRepository::findOneHomeByTranslation()`).
- System reads through `AllStatusesNodesSourcesRepository` (universal fields duplication, `nodes:force-universal`,
  translation, reverse-proxy purge, URL path aggregation) are not filtered by realms, so the CLI and Messenger workers,
  where no user is authenticated, still see gated node-sources.
- Cleaning realm inheritance (`CleanRealmNodeInheritanceMessage`, sent when a node leaves a realm or is updated) no
  longer removes a realm still given by a `root` realm node: it does nothing while one of the node ancestors holds the
  realm as `root`, and keeps descendant nodes holding it as `root` along with their own descendants.
- Only superadmins can set a realm serialization group in the back-office realm form (read-only for other realm
  managers), and realms they create no longer get a group derived from their name.

### Documents and uploads

- Document uploads (back-office and public custom-form fields) reject a denylist of web-executable file extensions
  (`.php`, `.phtml`, `.html`, `.js`, `.htaccess`, etc., see `AbstractDocumentFactory::getForbiddenFileExtensions()`).
  SVG uploads are sanitized server-side before storage.
- Back-office document downloads (`DocumentHandler::getDownloadResponse()`) always send
  `X-Content-Type-Options: nosniff`. Only passive types (raster images, audio, video, PDF, plain text) are served
  inline; any other type (HTML, SVG, XML…) is sent as an attachment with `Content-Security-Policy: sandbox`, even when
  inline display is requested.
- Documents attached to custom form answers, and every document derived from them (thumbnails, raw originals), also
  require `ROLE_ACCESS_CUSTOMFORMS` in the back-office (download, preview, edit, adjust, bulk and folder downloads). No
  derived document is created for them anymore, and an uploaded file is never merged with an existing private document.
  A private document that the previous deduplication linked to an answer by mistake becomes inaccessible without this
  role (see `documents:privatize:derivatives` in [required actions](#database-commands-and-workers)).
- Deleting a custom form answer, a custom form field or a whole custom form deletes the private documents attached to
  it, with their thumbnails and raw originals (`CustomFormAttachmentRemoveSubscriber`), unless another answer, a
  node-source, a tag, an attribute or a setting still uses them. Public documents linked to an answer are kept.
  `custom-form-answer:prune` also keeps the documents still used elsewhere, and deletes their thumbnails.
- Private PDF and video documents no longer get a thumbnail (private thumbnails were never displayed). Existing private
  thumbnails are kept.
- Audio and video custom form attachments get their duration and dimensions extracted again (still without thumbnail).
- Every document privacy change is logged through `LogTrail`, like other back-office document actions.
- Deleting a back-office folder requires `ROLE_ACCESS_DOCUMENTS_DELETE`, like deleting a document; the delete buttons
  are hidden for other users.
- The back-office document usage page only lists the node-sources the user can read (`NodeVoter::READ`: chrooted users
  only see usages inside their chroot).
- Document alternative sources (since 2.7.52): `AbstractDocumentFinder::findVideosWithFilename()` and
  `findAudiosWithFilename()` (used by `altSources`, video and audio Twig renderers and back-office preview) only return
  documents of the same type: an `audio/ogg` file is no longer a video source. Video sources accept `.m4v` and no longer
  `.avi` (not playable in browsers, and `video/x-msvideo` was never a Roadiz video). Audio sources accept `.oga`,
  `.opus`, `.flac` and `.weba`. `audio/opus` and `audio/x-flac` are recognized as audio documents.
- `DocumentDto` alternative sources (since 2.7.52): with `roadiz_core.useDocumentDto` enabled, local video and audio
  `DocumentDto` normalized with the `document_display_sources` group expose `altSources`, like `Document` entities, each
  fetched in one query per document without hydrating entities. Sources are looked up with
  `AbstractDocumentFinder::VIDEO_SOURCE_EXTENSIONS` / `AUDIO_SOURCE_EXTENSIONS` in
  `DocumentRepository::findDtoByFilenames()`: a custom `DocumentFinderInterface` implementation is not used for DTOs.

### Back-office

- Redirections after a form (`referer` parameter) only follow local paths: values starting with `//` or `/\`, or
  holding a control character, are ignored.
- Translate assistant endpoints (`translateAssistantTranslate`, `translateAssistantRephrase`) require
  `ROLE_BACKEND_USER` and only accept same-origin browser requests (`Sec-Fetch-Site: same-origin`, or a matching
  `Origin` header when the browser sends no Fetch Metadata).
- CSV exports (custom form answers, nodes, search results) prefix cells starting with `=`, `+`, `-`, `@`, tab or
  carriage return with a single quote, so that spreadsheets display them as text. Set
  `roadiz_rozier.csv_encoder_options.csv_escape_formulas: false` to restore raw values.
- `CustomForm.color` values are validated with an anchored hex-color regex and escaped in the back-office list template.
- Sidebar bookmarks are configurable with `roadiz_rozier.bookmarks`.
- The project admin logo is configurable in `config/packages/roadiz_core.yaml`:
  ```yaml
  roadiz_core:
      projectLogoUrl: '%env(string:APP_PROJECT_LOGO_URL)%'
  ```
- New `RZ\Roadiz\RozierBundle\EntityThumbnail\EntityThumbnailProviderInterface` system to get a thumbnail URL for any
  Roadiz entity.
- Roadiz can integrate with external translation services to translate Markdown fields automatically.
- Roadiz Core and Rozier bundles map their routes with attributes.
- Back-office explorer providers can require a role by implementing the new optional
  `RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface` (`getRequiredRole()`). Other providers still only
  require `ROLE_BACKEND_USER`; built-in providers are unchanged.

### API responses and serialization

- API Platform responses to a request carrying an `Authorization` header (JWT, realm password…) are sent with
  `Cache-Control: private` and without `s-maxage`, whatever the `cache_headers` configuration, so that no shared cache
  or CDN stores them. Anonymous responses keep their public cache headers.
- API Platform's `NotFilter` respects the same `isPropertyEnabled()` allowlist as other filters (parity with
  `IntersectionFilter`): filtering on a non-searchable property is a no-op.
- Core API Platform item normalizer decorators are replaced by `NormalizationEnricherInterface` services run by a single
  `EnrichingItemNormalizer` (since 2.7.51). Each decorator added a layer to every `supportsNormalization()` call, which
  cost about 10% of uncached API request time on block-heavy pages: migrate your own decorators to enrichers to get the
  same gain (see [Deprecations](#deprecations) and
  [Enriching normalized items](https://docs.roadiz.io/developer/api/serialization.html#enriching-normalized-items)).
  - Projects decorating the deprecated normalizer services keep working; to change a core enrichment, decorate or
    replace the matching enricher in `RZ\Roadiz\CoreBundle\Serializer\Enricher`.
  - Core enrichments all run before any project decorator. Before, `NodesSourcesTypeNormalizer` (decoration priority
    -10) ran after project decorators with a higher priority.
  - Nested documents and folders (`document_folders`, `tag_documents`, `attribute_documents`,
    `document_display_sources` groups) are normalized through the Serializer, so project decorators and enrichers apply
    to them too.
  - JSON key order may change for keys added by enrichers. There is no semantic impact, but snapshot tests may need
    updating.

### Webhooks and outbound HTTP

- `Webhook` entities have an optional `secret` field: when set, outbound webhook POSTs carry an
  `X-Roadiz-Signature: sha256=<hmac>` header (HMAC-SHA256 of the raw JSON body), so receivers can verify the payload
  came from this instance. Webhooks without a secret send no header.
- Outbound webhooks go through the private-network-blocking HTTP client already used by media finders (see
  `CachePurgeHttpRequestMessage` in [PHP code](#php-code) for cache purges).
- Embed and podcast feed fetches (`AbstractEmbedFinder`, `AbstractPodcastFinder`) are capped at a 5MB response size and
  a timeout.

### Custom-form webhooks

- A submitted custom form can be dispatched automatically to external systems (CRMs or any HTTP endpoint).
- Submissions emit a `CustomFormAnswerSubmittedEvent`, which dispatches a `CustomFormWebhookMessage` through Symfony
  Messenger, idempotent per `CustomFormAnswer` id. It is not an `AsyncMessage`: route it to your `async` transport
  to send it in the background and retry it on failure.
- Built-in providers: Brevo, Mailchimp, HubSpot, Zoho CRM and generic HTTP; you can plug in custom providers.
- Provider settings and field mapping (form fields to provider-specific fields) are configured per form in the admin UI.

### Solr

- `solr:init` supports standalone Solr cores (e.g. `solr-precreate`), not only SolrCloud. Before, it reported success
  on a standalone core but applied nothing: the core kept Solr's default `frenchLightStem` schema (see
  [required actions](#database-commands-and-workers)).
- French stemming is configurable with `roadiz_solr.schema` (`french_stemmer`, `ascii_folding`,
  `french_stemmer_overrides`), defaulting to `frenchMinimalStem`. SolrCloud collections already initialized keep the
  same schema with the default configuration: no action needed unless you change `roadiz_solr.schema`.
- `solr:init` returns a failure exit code when the core or collection cannot be reloaded (e.g. it does not exist) or
  when any initialization subscriber prints a warning (schema API error, missing field type).
- See [Initializing the Solr schema][doc-solr-schema].

[doc-solr-schema]: https://docs.roadiz.io/developer/optional-bundles/solr-bundle.html#initializing-the-solr-schema

### Long-running workers (since 2.7.62)

Services no longer keep request state between two requests or Messenger messages handled by the same kernel
(FrankenPHP worker mode, or any runtime that reuses the kernel). No configuration change is required.

- Node repositories reset their status flags (`setDisplayingNotPublishedNodes()`, `setDisplayingAllNodesStatuses()`)
  between requests, and `NodeRepository::findOneWithoutSecurity()` restores them before returning. Code relying on a
  flag left by an earlier request must set it explicitly, or inject `NotPublishedNodeRepository`,
  `AllStatusesNodeRepository`, `NotPublishedNodesSourcesRepository` or `AllStatusesNodesSourcesRepository`. A generated
  repository that is not autoconfigured must be tagged `kernel.reset` (method `reset`).
- JWT users are built from each token's payload: the `lexik_jwt` user provider no longer caches users by identifier.
- Loggable versions read the user at flush time: the `Gedmo\Loggable\LoggableListener` service uses
  `RZ\Roadiz\CoreBundle\Doctrine\Loggable\LoggableListener` (username set with `setUsername()`, else the user of
  the security token, else none). `LoggableSubscriber` is deprecated and no longer subscribes to any event.
- Settings and node-type decorators are reloaded on the first use of each request; the document URL generator, Solr
  search handlers and back-office controllers are reset between requests. A subclass of `AbstractSearchHandler`,
  `AbstractAdminController` or a controller using `VersionedControllerTrait` that declares its own `reset()` must keep
  `public function reset(): void` and call `parent::reset()`.
- Realm decisions are cached with a `realms` tag and invalidated as soon as a realm, its nodes or its users are saved
  (they were cached up to 2 hours). `RealmResolver` now takes a `Symfony\Contracts\Cache\TagAwareCacheInterface`
  (autowired to `cache.app.taggable`).

### Search and realms (since 2.7.64)

- Solr node-source searches (`GET /api/search` and any project code using `NodeSourceSearchHandler`) now follow realm
  rules like API collections: node-sources gated by a DENY realm the current user is not granted, and blocks of nodes
  gated by such a HIDE_BLOCKS realm, are excluded from results, counts and facets. Back-office users are not filtered.
- **Run `bin/console solr:reindex` after upgrading**: until then, results are still filtered, but counts and facets
  may include documents indexed before the upgrade.
- `GlobalNodeSourceSearchHandler` now leaves out node-sources gated by a realm the current user is not granted, also
  without Solr. It takes a new optional `NodesSourcesRepository` constructor argument (autowired).

### Search indexing and realms (since 2.7.65)

- **Run `bin/console solr:reindex` after upgrading.**
- Node-type fields whose serialization groups are *all* realm serialization groups are only serialized for users
  granted one of these realms: they are no longer indexed in Solr, nor highlighted, whatever node-source holds them.
- Keep such fields to realm groups only: a field also holding a group that is neither a realm group nor used by any
  API context (e.g. `realm_a` and `premium_extra`) is only served to realm members, yet it is still indexed.
- Creating or deleting a realm, or changing its serialization group, reindexes the nodes of the node-types holding the
  old or new group, with their ancestors. Changing the serialization groups of a node-type field (node-type YAML
  files) does not: run `solr:reindex` afterwards.
- Deleting a realm or renaming its group makes the fields holding only its former group indexable again; the API then
  serves them to nobody, which is intended.
- Blocks and children gated by a `deny` or `hide_blocks` realm, and their descendants, are no longer aggregated in
  a public parent document.
- `SolariumNodeSource::getFieldsAssoc()` and `NodesSourcesIndexingEvent` keep their signatures.

### Realms (since 2.7.66)

- **Inherited realm nodes are written with the node.** A node created, moved or duplicated (with placement) under a
  node holding a realm as `root`, and the descendants of a node joining a realm as `root`, get their `auto` realm nodes
  in the same flush, no longer only once a Messenger worker handles the inheritance messages (they now only
  reconcile). Blocks (non-reachable node-types) of a node in a `deny` or `hide_blocks` realm inherit it whatever its
  inheritance type; changing a realm behaviour from or to `none` writes or removes these block realm nodes.
- **After upgrading, run `bin/console realms:inheritance:rebuild --dry-run`, then
  `bin/console realms:inheritance:rebuild`**: it writes the inherited realm nodes missing from existing data.
  `--prune` also removes the `auto` realm nodes no longer inherited, including the ones set by hand: review the
  `--dry-run --prune` list first, and give such nodes a `root` or `none` realm node instead.
- The back-office realm node form no longer offers the `auto` inheritance type.
- **Then run `bin/console solr:reindex`**: documents indexed before the upgrade may lack their realms, and the
  ancestors aggregating the text of realm nodes written in bulk are not reindexed.
- Realms now apply to every node-source read path, with the same rules as API collections: breadcrumbs
  (`NodesSourcesBreadcrumbsFactory`, web responses), the Twig `|parent` filter, tree walkers (blocks, menus,
  `children_count`), attribute values (`/api/attribute_values`, `node_source_attributes()` and the `attributes`
  filters), node-source references, and nested node-sources, which no longer inherit the realm serialization groups
  of their parent. Unpublished parents are still returned, as before.
- Preview JWTs (`createPreviewJwt()`) carry a `preview` claim: they never lift realms, in repository reads and Solr
  searches alike, even with the back-office roles of the user who created them. Preview JWTs issued before the upgrade
  have no such claim and keep the back-office exemption until they expire (`lexik_jwt_authentication.token_ttl`,
  1 hour by default); rotate the JWT key pair to revoke them at once (this revokes every JWT).
- Changing a realm behaviour, type, role, password or serialization group, and adding or removing realm nodes, purge
  the API cache (node cache tags) and reverse proxy pages of the affected node-sources, by batches. Deleting a user
  invalidates cached realm decisions.
- A stored realm password hash is no longer accepted as the password itself; legacy plaintext passwords are still
  compared in constant time.
- **Generated node-source entities no longer get API filters** (search, order, range, date, boolean, exists, and the
  exact search of many-to-one and many-to-many fields) on fields excluded from serialization or serialized in none of
  `nodes_sources`, `nodes_sources_<field group>`, `nodes_sources_base` or `nodes_sources_default`. **Run
  `bin/console generate:nsentities`**, review and commit the generated classes, then clear the cache. Minor BC break:
  a public field serialized only in a custom group (e.g. `[event_list]`) loses its filters, and its query parameters
  are then silently ignored (unfiltered collection). To keep them, add `nodes_sources_base` to the field
  serialization groups (node-type YAML files) and regenerate the entities.
- `NodesSourcesRepository::filterByDeniedRealms()` is now public. In 2.8, `CleanRealmNodeInheritanceMessage` is sent
  once the realm node removal is committed: messages queued by 2.7.66 to 2.7.68 cannot be decoded by 2.8, so let the
  workers empty their queues before upgrading (see [Upgrade steps](#upgrade-steps)).

### Documents and custom forms (since 2.7.67)

- **Replacing a document file refreshes its metadata.** Size, duration, average colour and file hash are reset and
  computed again from the new file, and the raw document of the previous file is deleted (in 2.8, unless the previous
  file is kept as an `original_` document, which then gets the raw document: `DocumentFileReplacer::replace()`). During
  the request, the image size is only read from the file header, when its orientation is certain
  (`DocumentSizeReader::readFromHeader()`); `DocumentSizeMessageHandler` now always computes the size of local images
  again, even when one is set (except embeds, which keep the size given by their platform). Documents replaced before
  this version may keep a wrong size: run `bin/console documents:size` to fix them.
- **A custom-form field keeps its technical name once saved.** Renaming its label no longer renames it, so answers,
  exports and webhook mappings keep pointing at it; set a new name explicitly to rename it. Two fields of a form never
  share a name (in 2.8, a derived name gets a numeric suffix, and an explicit name must be unused). A new field is
  placed after the last one, and deleting a field removes its key from the webhook field mapping.

## Deprecations

| Deprecated | Use instead |
| --- | --- |
| `AbstractPathNormalizer` and item normalizer decorators (since 2.7.51) | `NormalizationEnricherInterface` services, run by `EnrichingItemNormalizer` |
| Service ids `FolderNormalizer`, `DocumentNormalizer`, `DocumentSourcesNormalizer`, `TagTranslationNormalizer`, `CustomFormNormalizer`, `AttributeValueNormalizer`, `NodesSourcesPathNormalizer`, `NodesSourcesTypeNormalizer` (class-named ids in `RZ\Roadiz\CoreBundle\Serializer\Normalizer`) and `roadiz_core.serializer.normalizer.{folder,document,document_sources,tag,custom_form,attribute_value,nodes_sources_path}.json` | Now aliases of the `EnrichingItemNormalizer` services: decorate or replace the matching enricher in `RZ\Roadiz\CoreBundle\Serializer\Enricher` |
| `LoggableSubscriber` (since 2.7.62) | Nothing: the `Gedmo\Loggable\LoggableListener` service reads the token at flush time |


# Upgrade to 2.6

- [⚠ Breaking changes](#-breaking-changes)
- [Upgrade your composer.json](#upgrade-your-composerjson)
- [Remove Roadiz CompatBundle](#remove-roadiz-compatbundle)
- [Upgrade you project code base for Symfony 7.3](#upgrade-you-project-code-base-for-symfony-73)
- [Upgrade your Messenger configuration with Scheduler](#upgrade-your-messenger-configuration-with-scheduler)
- [Upgrade your API Platform configuration](#upgrade-your-api-platform-configuration)
- [Enable new DocumentDto](#enable-new-documentdto)
- [Upgrade your Roadiz roles hierarchy](#upgrade-your-roadiz-roles-hierarchy)
- [Upgrade your Roadiz Core bundle configuration](#upgrade-your-roadiz-core-bundle-configuration)
- [Upgrade your captcha protected Form types](#upgrade-your-captcha-protected-form-types)
- [Upgrade your Mailer configuration](#upgrade-your-mailer-configuration)
- [Upgrade your email templates](#upgrade-your-email-templates)
- [Upgrade your Solr configuration](#upgrade-your-solr-configuration)
- [Upgrade rezozero/intervention-request-bundle](#upgrade-rezozerointervention-request-bundle)
- [Use composition instead of inheritance for Abstract entities](#use-composition-instead-of-inheritance-for-abstract-entities)
- [Interface changes](#interface-changes)
- [Removed Themes from routing and events](#removed-themes-from-routing-and-events)

## ⚠ Breaking changes

- **Roadiz requires php 8.3 minimum**
- Upgraded to **ApiPlatform 4.x**
- Upgraded to **Symfony 7.3**
  - New Scheduler component to replace cron jobs with a scheduler worker service
- **Dropped RoadizCompatBundle** and all its classes
- **Dropped Themes\Rozier\RozierApp** and all `Themes\Rozier` namespace. Controllers, templates and services have been moved to `RZ\Roadiz\RozierBundle` namespace.
- **Dropped Roles entity**, use native Symfony Roles hierarchy to define your roles instead
- **Dropped RoleArrayVoter** BC, you cannot use `isGranted` and `denyUnlessGranted` methods with arrays
- New `CaptchaServiceInterface` to make captcha support any provider service.
- All Solr and SearchEngine related logic has been moved to the new `roadiz/solr-bundle` bundle.
- `ThemeAwareNodeRouter` and `ThemeAwareNodeUrlMatcher` classes have been removed
- All deprecated `AbstractField` constants have been removed (in favor of `FieldType` enum)
- `NodesSourcesRepository::findBySearchQuery` method has been removed to remove dependency on SearchEngine
- `NodesSourcesHeadInterface` has been simplified: `getPolicyUrl`, `getHomePageUrl` and `getHomePage` methods have been removed
- Roadiz Core `solr` configuration has been deprecated, use `nelmio/solarium-bundle` configuration instead.
  - All Solr services now depends on `ClientRegistryInterface`
  - All Solr commands must provide a `clientName` argument to `validateSolrState`.
  - `SolrPaginator` renamed to `SearchEnginePaginator`
  - `SolrSearchListManager` renamed to `SearchEngineListManager`
- Removed too technical Roadiz settings in favor of Symfony configuration parameters:

| Old setting name               | Configuration Parameter |
|:-------------------------------|:-------------------------|
| `custom_public_scheme`         | `roadiz_core.customPublicScheme` |
| `custom_preview_scheme`        | `roadiz_core.customPreviewScheme` |
| `force_locale`                 | `roadiz_core.forceLocale` |
| `force_locale_with_urlaliases` | `roadiz_core.forceLocaleWithUrlAliases` |
| `leaflet_map_tile_url`         | `roadiz_core.leafletMapTileUrl` |
| `maps_default_location`        | `roadiz_core.mapsDefaultLocation` |

- `EmailManager` has been deprecated, use symfony/notifier instead.
- `email_sender` Setting has been removed, use `framework.mailer.envelope.sender` configuration parameter instead.
- `EmailManager::getOrigin()` method has been removed, this will use `framework.mailer.envelope.sender` configuration parameter.
- Added `DocumentDto` to expose NodesSources documents in API Platform with contextualized `hotspot` and `imageCropAlignment` properties.
- Added new `ROLE_ACCESS_USERS_DETAIL` role to allow user details edition (GDPR) and moved user language into default UserType form.
- `ContactFormManager::setReceiver` has been renamed to `setRecipients` and accepts an array of `RecipientInterface`.

## Upgrade your composer.json

- Set _roadiz_ packages to `2.6.*`
- Set _symfony_ packages to `7.3.*`
- Allow symfony 7.3 on `extra.symfony.require` key
```diff
    "extra": {
        "symfony": {
            "allow-contrib": false,
-           "require": "6.4.*",
+           "require": "7.3.*",
        }
    }
```
- Remove `symfony/proxy-manager-bridge` and `doctrine/annotations` packages, they are no longer required.
- Remove `roadiz/compat-bundle` and `roadiz/rozier` packages

## Remove Roadiz CompatBundle

- Remove `RZ\Roadiz\CompatBundle\RoadizCompatBundle::class` from your `config/bundles.php` file
- Remove `config/packages/roadiz_compat.yaml` file
- Remove `roadiz/compat-bundle` from your `composer.json`
- Replace all Rozier theme classes with equivalent from `RZ\Roadiz\RozierBundle\` namespace, if your project adds admin controllers and templates
- Run `composer update -o`

## Upgrade you project code base for Symfony 7.3

- Replace `Symfony\Component\Security\Core\Security` with `Symfony\Bundle\SecurityBundle\Security`
- Remove `security.enable_authenticator_manager` option from your `config/packages/security.yaml`
- Doctrine annotation have been removed:
  - Switch all Doctrine entity mappings from `type: annotation` to `type: attribute`
  - Remove any routes using `type: annotation`
- All `Normalizer` classes must comply to the new method signatures for `normalize`, `supportsNormalization`, `supportsDenormalization` methods: `public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null`
```diff
-public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
+public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
```
```diff
-public function supportsNormalization(mixed $data, ?string $format = null): bool
+public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
```
```diff
-public function supportsDenormalization(mixed $data, string $type, ?string $format = null): bool
+public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
```
- Replace `Symfony\Component\Messenger\Handler\MessageHandlerInterface` interface with `Symfony\Component\Messenger\Attribute\AsMessageHandler` attribute on your message handlers.
```diff
+use Symfony\Component\Messenger\Attribute\AsMessageHandler;
-use Symfony\Component\Messenger\Handler\MessageHandlerInterface;

+#[AsMessageHandler]
-final readonly class RenderErroredMessageHandler implements MessageHandlerInterface
+final readonly class RenderErroredMessageHandler
```

## Upgrade your Messenger configuration with Scheduler

- Add `#[AsCronTask(expression: '0 3 * * *', jitter: 60, arguments: '--no-debug -n -q')]` to your project cron tasks to run them with the new Scheduler worker.
- Remove `cron` from your Dockerfile, and compose.yaml
- For Docker users: replace your cron service with a new `scheduler` worker to consume messages
```diff
# compose.yaml
services:
    # ...
-    cron:
-        <<: *app_template
-        entrypoint: 'docker-cron-entrypoint'
-        restart: unless-stopped
-        user: root
+    scheduler:
+        <<: *app_template
+        hostname: scheduler
+        stop_signal: SIGTERM
+        entrypoint: [ "php", "-d", "memory_limit=-1", "/app/bin/console", "messenger:consume", "scheduler_default", "--time-limit=1800" ]
+        restart: unless-stopped
```

## Upgrade your API Platform configuration

Add `formats` and `serializer.hydra_prefix` configuration if not already present in your `api_platform.yaml` file.

```yaml
# config/packages/api_platform.yaml
api_platform:
    # ...
    formats:
        jsonld: ['application/ld+json']
        json: ['application/json']
        x-www-form-urlencoded: ['application/x-www-form-urlencoded']
    serializer:
        hydra_prefix: true
```

And rename `openapiContext` to `openapi` on your api-resources configuration files for each operation.

## Enable new DocumentDto

To expose `hotspot` and `imageCropAlignment` properties in your API Platform, you need to enable the new `DocumentDto`.

```yaml
# config/packages/roadiz_core.yaml
roadiz_core:
    useDocumentDto: true
```

```json
[
  {
    "id": 1222,
    "filename": "associes_groupe_01.jpg",
    "mimeType": "image/jpeg",
    "imageWidth": 2500,
    "imageHeight": 1667,
    "mediaDuration": 0,
    "imageAverageColor": "#8d8a89",
    "relativePath": "501fad4a/associes_groupe_01.jpg",
    "imageCropAlignment": "center",
    "hotspot": {
      "x": 0.55,
      "y": 0.38
    },
    "type": "image",
    "processable": true
  }
]
```

## Upgrade your Roadiz roles hierarchy

Migrations will automatically convert database roles to JSON roles in users and usergroups tables.
But you need to update your `security.yaml` file to define your roles hierarchy.

```yaml
# config/packages/security.yaml
security:
    role_hierarchy:
        ROLE_PASSWORDLESS_USER:
            - ROLE_PUBLIC_USER
        ROLE_EMAIL_VALIDATED:
            - ROLE_PUBLIC_USER
        ROLE_PUBLIC_USER:
            - ROLE_USER
        ROLE_BACKEND_USER:
            - ROLE_USER
        ROLE_SUPERADMIN:
            - ROLE_PUBLIC_USER
            - ROLE_ACCESS_VERSIONS
            - ROLE_ACCESS_ATTRIBUTES
            - ROLE_ACCESS_ATTRIBUTES_DELETE
            - ROLE_ACCESS_CUSTOMFORMS
            - ROLE_ACCESS_CUSTOMFORMS_RETENTION
            - ROLE_ACCESS_CUSTOMFORMS_DELETE
            - ROLE_ACCESS_DOCTRINE_CACHE_DELETE
            - ROLE_ACCESS_DOCUMENTS
            - ROLE_ACCESS_DOCUMENTS_LIMITATIONS
            - ROLE_ACCESS_DOCUMENTS_DELETE
            - ROLE_ACCESS_DOCUMENTS_CREATION_DATE
            - ROLE_ACCESS_GROUPS
            - ROLE_ACCESS_NODE_ATTRIBUTES
            - ROLE_ACCESS_NODES
            - ROLE_ACCESS_NODES_DELETE
            - ROLE_ACCESS_NODES_SETTING
            - ROLE_ACCESS_NODES_STATUS
            - ROLE_ACCESS_NODETYPES
            - ROLE_ACCESS_NODETYPES_DELETE
            - ROLE_ACCESS_REDIRECTIONS
            - ROLE_ACCESS_SETTINGS
            - ROLE_ACCESS_TAGS
            - ROLE_ACCESS_TAGS_DELETE
            - ROLE_ACCESS_TRANSLATIONS
            - ROLE_ACCESS_USERS
            - ROLE_ACCESS_USERS_DELETE
            - ROLE_ACCESS_WEBHOOKS
            - ROLE_BACKEND_USER
            - ROLE_ACCESS_LOGS
            - ROLE_ACCESS_REALMS
            - ROLE_ACCESS_REALM_NODES
            - ROLE_ACCESS_FONTS
            - ROLE_ALLOWED_TO_SWITCH
```

And remove roles routes from your Roadiz Rozier menu entries:

```diff
 # config/packages/roadiz_rozier.yaml
 roadiz_rozier:
     user_system:
         name: 'user.system'
         route: ~
         icon: uk-icon-rz-users
-        roles: ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_ROLES', 'ROLE_ACCESS_GROUPS']
+        roles: ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS']
         subentries:
             manage_users:
                 name: 'manage.users'
                 route: usersHomePage
                 icon: uk-icon-rz-user
                 roles: ['ROLE_ACCESS_USERS']
-            manage_roles:
-                name: 'manage.roles'
-                route: rolesHomePage
-                icon: uk-icon-rz-roles
-                roles: ['ROLE_ACCESS_ROLES']
             manage_groups:
                 name: 'manage.groups'
                 route: groupsHomePage
                 icon: uk-icon-rz-groups
                 roles: ['ROLE_ACCESS_GROUPS']
```

## Upgrade your Roadiz Core bundle configuration

- Add `forceLocale` and `forceLocaleWithUrlAliases` parameters
- Move your Recaptcha configuration to `roadiz_core.recaptcha` parameters
- Replace `$recaptchaPrivateKey` and `$recaptchaPublicKey` constructor arguments with `CaptchaServiceInterface` in your custom services.

```diff
 # config/packages/roadiz_core.yaml
 roadiz_core:
     # ...
+    # Replace your public website URL with a dedicated domain name. It can be useful when using *headless* Roadiz version.
+    customPublicScheme:   null
+    # Replace "?_preview=1" query string to preview website content with a dedicated domain name. It can be useful when using *headless* Roadiz version.
+    customPreviewScheme:  null
+    # Force displaying translation locale in every generated node-source paths.
+    # This should be enabled if you redirect users based on their language on homepage.
+    forceLocale: false
+    # Force displaying translation locale in generated node-source paths even if there is an url-alias in it.
+    forceLocaleWithUrlAliases: false
     # ...
     medias:
         unsplash_client_id: '%env(string:APP_UNSPLASH_CLIENT_ID)%'
         soundcloud_client_id: '%env(string:APP_SOUNDCLOUD_CLIENT_ID)%'
         google_server_id: '%env(string:APP_GOOGLE_SERVER_ID)%'
-        recaptcha_private_key: '%env(string:APP_CAPTCHA_PRIVATE_KEY)%'
-        recaptcha_public_key: '%env(string:APP_CAPTCHA_PUBLIC_KEY)%'
         ffmpeg_path: '%env(string:APP_FFMPEG_PATH)%'
+    captcha:
+        private_key: '%env(string:APP_CAPTCHA_PRIVATE_KEY)%'
+        public_key: '%env(string:APP_CAPTCHA_PUBLIC_KEY)%'
+        verify_url: '%env(string:APP_CAPTCHA_VERIFY_URL)%'
```

## Upgrade your captcha protected Form types

`CaptchaServiceInterface` will simplify your captcha form types and remove the need for `recaptcha_private_key`, `recaptcha_public_key` and `verify_url` parameters.

```diff
     public function __construct(
-        private readonly ?string $recaptchaPrivateKey,
-        private readonly ?string $recaptchaPublicKey,
-        private readonly string $verifyUrl = 'https://www.google.com/recaptcha/api/siteverify',
+        private readonly \RZ\Roadiz\CoreBundle\Captcha\CaptchaServiceInterface $captchaService,
     ) {
     }
 
     public function buildForm(FormBuilderInterface $builder, array $options): void
     {
         $builder->add('email', EmailType::class, [
             'label' => 'newsletter.email',
             'required' => true,
             'attr' => [
                 'autocomplete' => 'email',
             ],
             'constraints' => [
                 new NotBlank(),
                 new Email(),
             ],
         ]);
 
-        if (
-            !empty($this->recaptchaPublicKey)
-            && !empty($this->recaptchaPrivateKey)
-        ) {
-            $builder->add('g-recaptcha-response', RecaptchaType::class, [
-                'mapped' => false,
-                'label' => false,
-                'required' => true,
-                'configs' => [
-                    'publicKey' => $this->recaptchaPublicKey,
-                ],
-                'constraints' => [
-                    new Recaptcha([
-                        'fieldName' => 'g-recaptcha-response',
-                        'privateKey' => $this->recaptchaPrivateKey,
-                        'verifyUrl' => $this->verifyUrl,
-                    ]),
-                ],
-            ]);
-        }
+        if ($this->captchaService->isEnabled()) {
+           $builder->add($this->captchaService->getFieldName(), \RZ\Roadiz\CoreBundle\Form\CaptchaType::class, [
+                'mapped' => false,
+           ]);
+        }
     }
```

## Upgrade your Mailer configuration

```yaml
# config/packages/mailer.yaml
framework:
    # ...
    mailer:
        # Use the default sender address for all emails
        envelope:
            sender: '%env(MAILER_ENVELOP_SENDER)%'
```

```dotenv
###> symfony/mailer ###
MAILER_DSN=smtp://mailer:1025
MAILER_ENVELOP_SENDER="Roadiz Dev Website<roadiz-core-app@roadiz.io>"
###< symfony/mailer ###
```

## Upgrade your email templates

`disclaimer` and `mailContact` variables have been renamed to `email_disclaimer` and `support_email_address` in email templates.
These variables are now automatically provided by RoadizExtension.

## Upgrade your Solr configuration

Roadiz removed *Apache Solr* from its Core bundle. To re-enable it, you need to install the Solr bundle.

```sh
composer require roadiz/solr-bundle
```

- Move your Solr endpoint configuration from `config/packages/roadiz_core.yml` to `config/packages/nelmio_solarium.yaml`
- Use `RZ\Roadiz\SolrBundle\ClientRegistryInterface` to get your Solr client.
- Regenerate your NodesSources entities with `bin/console generate:nsentities` to update repositories `__construct` methods.
- `NodesSourcesRepository::__construct` signature has changed
- `NodesSourcesRepository::findBySearchQuery` method has been removed to remove dependency on SearchEngine.
- All Solr commands have been moved to `RZ\Roadiz\CoreBundle\SearchEngine\Console` namespace.
- `RZ\Roadiz\CoreBundle\Api\ListManager\SolrPaginator` has been renamed to `RZ\Roadiz\CoreBundle\Api\ListManager\SearchEnginePaginator`
- `RZ\Roadiz\CoreBundle\Api\ListManager\SolrSearchListManager` has been renamed to `RZ\Roadiz\CoreBundle\Api\ListManager\SearchEngineListManager`

## Upgrade rezozero/intervention-request-bundle

- Roadiz requires `rezozero/intervention-request-bundle` to `~5.0.1`

## Use composition instead of inheritance for Abstract entities

- All Abstract entities now use composition instead of inheritance.
- Replace extending `AbstractEntity` with `PersistableInterface` and `SequentialIdTrait` in your entities.
- Replace extending `AbstractDateTimed` with `DateTimedInterface` and `DateTimedTrait` in your entities.
- Replace extending `AbstractPositioned` with `PositionedInterface` and `PositionedTrait` in your entities.
- Use `SequentialIdTrait` to provide integer `id` property in your entities.
- Use `UuidTrait` to provide Uuid `id` property in your entities.
- Replace `$this->initAbstractDateTimed();` calls with `$this->initDateTimedTrait();` in your entities.

## Interface changes

- `ExplorerItemInterface::getId()` now returns `string|int|Uuid`

## Removed Themes from routing and events

- `NodesSourcesPathGeneratingEvent` does not have `theme` property anymore.

# Upgrade to 2.5

## Removed node_types and node_type_fields tables

2.5 drops the `node_types` and `node_type_fields` database tables: node-type definitions now live in static configuration files, not in the database. **You cannot jump straight to 2.5** — you must stop on the 2.4 line first to export them, otherwise your node-type definitions are lost with the dropped tables.

1. **Upgrade to v2.4.11 first** (required intermediate stop — do not skip it).
2. Run `bin/console nodetypes:export-files` on 2.4.11 to generate the static node-type configuration files from the database.
3. Commit the generated files.
4. Back up your database (highly recommended before proceeding).
5. Upgrade to 2.5 and run the new migrations, which drop the now-exported tables.

## Removed useless user properties

- Dropped `phone`, `job` and `birthday` columns from users table, they are rarely used and aren't GDPR friendly.

## Upgraded rezozero/intervention-request-bundle

Roadiz requires `rezozero/intervention-request-bundle` to `~4.0.0`
It's possible to remove it from composer.json, and Composer will automatically use the correct version.

## Upgraded jms/serializer-bundle

Roadiz requires `jms/serializer-bundle` to `~5.5.1`
It's possible to remove it from composer.json, and Composer will automatically use the correct version.

## Deprecated Recaptcha validation (since v2.5.30)

Roadiz exposes a new Captcha validation service, which is generic and can be used with any captcha service.

# Upgrade to 2.4

## ⚠ Breaking changes

- **Roadiz requires php 8.2 minimum**
- Upgraded to **ApiPlatform 3.3** - requires config changes
  - Prefix all resource files with `resources:` for example:

```yaml
# config/api_resources/node.yml
resources:
    RZ\Roadiz\CoreBundle\Entity\Node:
        operations:
            ApiPlatform\Metadata\Get:
                method: 'GET'
                normalizationContext:
                    groups:
                        - node
                        - tag_base
                        - translation_base
                        - document_display
                        - document_display_sources
                    enable_max_depth: true
```

- Deleted `Controller::findTranslationForLocale`, `Controller::renderJson`, `Controller::denyResourceExceptForFormats`, `Controller::getHandlerFactory`, `Controller::getPreviewResolver` methods
- Deleted deprecated `AppController::makeResponseCachable`
- Removed _sensio/framework-extra-bundle_, upgraded _sentry/sentry-symfony_ and _doctrine/annotations_
- Upgraded _rollerworks/password-strength-bundle_, removed `Top500Provider.php`
- Removed Embed finder for _Twitch_ (they disabled OEmbed on their API)
- All AbstractEmbedFinder sub-classes require HttpClientInterface, dropped GuzzleRequestMessage, changed HttpRequestMessageInterface
- Changed `WebResponseDataTransformerInterface::transform` signature to allow passing an existing WebResponseInterface
- Changed all node exports to CSV format to be able to stream response.
- Pass NodesSources repository entityClass to parent constructor. Changed NodesSourcesRepository constructor signature.
- `AbstractPathNormalizer::__construct` signature changed (added Stopwatch).


# Upgrade to 2.3

## ⚠ Breaking changes

### Switched to **ApiPlatform 3.2**

Make sure to upgrade `bundles.php` file and `api_platform.yaml` configuration:

* Merge `collectionOperations` and `itemOperations` into `operations` for each resource using `ApiPlatform\Metadata\Get` or `ApiPlatform\Metadata\GetCollection` classes
* Regenerate your api platform resource YAML files, or rename `getByPath` operation to `%entity%_get_by_path`
* `@type` in API responses for NodesSources may contain `NS` prefix: for example for a `Page` node-type, `@type` will be `NSPage`, make sure to upgrade frontend project to support this **or** create a `NodesSourcesTypeNormalizer` in your project which unset `resource_class` from context to avoid this:

```php
/**
 * Roadiz WebResponse::$item and tree-walker items are typed against interfaces
 * (PersistableInterface, Collection). API Platform 3 puts that declared interface
 * into `resource_class`, so embedded NodesSources go through the anonymous JSON-LD
 * context builder, which stamps `@type` from the PHP class short name (e.g. "NSPage"
 * instead of "Page"). Resetting `resource_class` when it is not a NodesSources lets
 * API Platform resolve the real resource and emit the correct `@type`.
 
 * @param array<string, mixed> $context
 *
 * @return array<mixed>|string|int|float|bool|\ArrayObject<int|string, mixed>|null
 */
public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
{
    if (
        $object instanceof NodesSources
        && isset($context['resource_class'])
        && is_string($context['resource_class'])
        && !is_a($context['resource_class'], NodesSources::class, true)
    ) {
        unset($context['resource_class']);
    }

    return $this->decorated->normalize($object, $format, $context);
}
```

### Other changes
* **Solr:** Removed `$proximity` argument from `search` and `searchWithHighlight` SearchHandlerInterface methods
* Make sure you don't have fields with name longer than 50 characters before migrating. Migration can be skipped if so.
* Removed NodeTypeField `id` join column from NodesCustomForms, NodesSourcesDocuments and NodesToNodes relation tables to use `field_name` string column for loose relation. **Make sure to backup your database before performing this migration**.
* `node_type_name` JSON property is no-longer required in node-type JSON export files.
* **Nodes:** NodesSources `metaKeyword` and Node `priority` fields will be dropped.
* **Settings:** Setting encryption and crypto keys have been dropped, migrate all your secrets to symfony:secrets to get only one secure vault.

Remove any crypto configuration from `config/packages/roadiz_core.yml`:

```yaml
    security:
        private_key_name: default
```
* `getResultItems` method will always return `array<SolrSearchResultItem>` no matter item type or highlighting.
* Command constructor signatures changed
* Controller::get and Controller::has methods have been removed

# Upgrade to 2.2

- Requires PHP 8.1 minimum
- Upgraded to Symfony 6.4 LTS

### Logger configuration

Log namespace changed to `RZ\Roadiz\CoreBundle\Logger\Entity\Log`.
Make sure you update `config/packages/doctrine.yaml` with:

```yaml
# config/packages/doctrine.yaml
doctrine:
    dbal:
        url: '%env(resolve:DATABASE_URL)%'
    orm:
        auto_generate_proxy_classes: true
        default_entity_manager: default
        entity_managers:
            # Put `logger` entity manager first to select it as default for Log entity
            logger:
                naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
                mappings:
                    ## Just sharding EM to avoid having Logs in default EM
                    ## and flushing bad entities when storing log entries.
                    RoadizCoreLogger:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/vendor/roadiz/core-bundle/src/Logger/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Logger\Entity'
                        alias: RoadizCoreLogger
            default:
                dql:
                    string_functions:
                        JSON_CONTAINS: Scienta\DoctrineJsonFunctions\Query\AST\Functions\Mysql\JsonContains
                naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
                auto_mapping: true
                mappings:
                    ## Keep RoadizCoreLogger to avoid creating different migrations since we are using
                    ## the same database for both entity managers. Just sharding EM to avoid
                    ## having Logs in default EM and flushing bad entities when storing log entries.
                    RoadizCoreLogger:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/vendor/roadiz/core-bundle/src/Logger/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Logger\Entity'
                        alias: RoadizCoreLogger
                    App:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/src/Entity'
                        prefix: 'App\Entity'
                        alias: App
                    RoadizCoreBundle:
                        is_bundle: true
                        type: attribute
                        dir: 'src/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Entity'
                        alias: RoadizCoreBundle
                    RZ\Roadiz\Core:
                        is_bundle: false
                        type: annotation
                        dir: '%kernel.project_dir%/vendor/roadiz/models/src/Core/AbstractEntities'
                        prefix: 'RZ\Roadiz\Core\AbstractEntities'
                        alias: AbstractEntities
                    App\GeneratedEntity:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/src/GeneratedEntity'
                        prefix: 'App\GeneratedEntity'
                        alias: App\GeneratedEntity
	            # ...
```


# Upgrade to 2.1

First Roadiz version to use a monorepository structure. All Roadiz components are now in the same `lib` folder (except for nodetype-contracts).

## ⚠ Breaking changes

`roadiz/models` namespace root is now ./src. Change your Doctrine entities path:

```yaml
RZ\Roadiz\Core:
    is_bundle: false
    type: attribute
    dir: '%kernel.project_dir%/vendor/roadiz/models/src/Roadiz/Core/AbstractEntities'
    prefix: 'RZ\Roadiz\Core\AbstractEntities'
    alias: AbstractEntities
```

### ApiPlatform 2.7
You must migrate your `config/api_resources/*.yml` files to use new [ApiPlatform interfaces and resource YML syntax](https://api-platform.com/docs/core/upgrade-guide/#summary-of-the-changes-between-26-and-2730)

- Remove and regenerate your NS entities with `bin/console generate:nsentities` to update namespaces
- Remove and regenerate your Resource configs with `bin/console generate:api-resources`
    - If you do not want to remove existing config, [you'll have to move `itemOperations` and `collectionOperations` to single `operations` node](https://api-platform.com/docs/core/upgrade-guide/#metadata-changes) and add `class` with `ApiPlatform\Metadata\Get` or `ApiPlatform\Metadata\GetCollection`
    - Rename `iri` to `types` and wrap single values into array
    - Rename `path` to `uriTemplate`
    - Rename `normalization_context` to `normalizationContext`
    - Rename `openapi_context` to `openapiContext`
    - Move `shortName` to each `operation`
    - Rename `attributes` to `extraProperties` (for `/archives` endpoints)
    - Add `uriTemplate` for your custom endpoints (for `/archives` endpoints)
    - Prefix all named operations with `api_` to  avoid conflict with non API routes
- All filters and extensions use new interfaces
- Removed all deprecated DataTransformer and Dto classes
- Once everything is migrated changed `metadata_backward_compatibility_layer: false` in `config/packages/api_platform.yaml`
