# Upgrade to 2.5

## Documents and workers (since 2.5.71)

What to do:

- Configure a Messenger `failure_transport`: a document message that ends its worker twice (memory exhausted, killed
  container) is now given up instead of blocking the queue. Without this transport, the message is lost.
- Keep the `cache.app` pool in a storage that outlives the worker, e.g. Redis: these attempts are counted there.
- Leave the container of your workers at least 512 MB above their `memory_limit`, or lower
  `roadiz_core.medias.max_decoded_pixels`: progressive JPEG images now count for up to 2.5 times their pixels, as
  decoding them takes more memory.
- Universal documents could be added to those of a translation instead of replacing them. Existing duplicates are not
  removed: look for several rows with the same `ns_id`, `document_id` and `field_name` in `nodes_sources_documents`. An
  editor may also have attached a document twice on purpose.

## Files, accounts and publication dates (since 2.5.70)

To copy in your project:

- ⚠ **Web server**: serve every public file a browser may display as a document with `Content-Security-Policy: sandbox`
  and `X-Content-Type-Options: nosniff`. The former rule only covered `svg|html?|xml`: copy the new list of extensions
  (whole rules in `docker/nginx/conf.d/default.dev.conf` and `docker/frankenphp/Caddyfile`). With nginx, this `location`
  comes before the one of static assets:

  ```nginx
  location ~* ^/files/.*\.(?:svgz?|s?htm|[a-z]*ml|xht|xslt?|xsd|wsdl|rss|atom|xspf|rdf|owl|gpx|xul|xbl|htc)$ {
      add_header Content-Security-Policy "sandbox";
      add_header X-Content-Type-Options "nosniff";
      # and the other headers and try_files of your static files
  }
  ```

  ```
  # Caddy
  @activeFiles path_regexp (?i)^/files/.*\.(svgz?|s?htm|[a-z]*ml|xht|xslt?|xsd|wsdl|rss|atom|xspf|rdf|owl|gpx|xul|xbl|htc)$
  header @activeFiles {
      Content-Security-Policy "sandbox"
      X-Content-Type-Options "nosniff"
  }
  ```

- ⚠ **Logs**: in production, exclude the `http_client` channel from your Monolog handlers
  (`channels: ["!event", "!doctrine", "!deprecation", "!http_client"]`): Symfony logs the full URL of every outgoing
  request there.
- **Messenger workers**: give them a `memory_limit` instead of `-1`, lower than the memory of their container (`768M`
  suits the default `max_decoded_pixels`).

What changes:

- **Images.** Images over `roadiz_core.medias.max_decoded_pixels` (64 megapixels by default, all frames included with
  the `imagick` driver), or with unknown dimensions, are stored but no longer decoded: no average color nor downscaled
  version. Raise it if your editors upload larger images. Use `StoredImageReader::read()` rather than
  `ImageManager::make()` to decode a stored file in your own code. `isProcessable()` is now false for private documents.
- **Uploads.** Files with a `.svgz`, `.rss`, `.atom`, `.xspf`, `.xsl`, `.xslt`, `.xul`, `.xbl` or `.htc` extension can no
  longer be uploaded nor replace a file. Stored ones are still served. Other XML files (`.xml`, `.kml`, `.gpx`…) are
  accepted. An SVG image is recognized by its content, whatever its name and declared type: it is always sanitized, and
  stored with the `image/svg+xml` type. One that cannot be sanitized is refused with a `DocumentTypeNotAllowedException`
  (still a `RuntimeException`), before the previous file is deleted. The PHP `xmlreader` extension is required.
- **Own account.** Changing its own email, username or password in the back-office asks for the current password. After
  5 attempts in 15 minutes for a user, the form refuses any password; the right one resets the count. Declare a
  `current_password` limiter in `framework.rate_limiter` to change this default. An account without password (SSO, login
  link) needs a login less than 5 minutes old instead. A project form type extending `UserType` with its own constructor
  works as before, without asking for the current password: give the new optional `OwnCredentialsChecker` argument to its
  parent.
- **`openid_default_roles` setting.** Only superadmins create, edit, rename, delete or import it; `ROLE_ACCESS_SETTINGS`
  still reads it. A settings file holding it is refused as a whole to other users.
- **Publication dates in the API.** `/api/web_response_by_path` answers `404` for a redirection to a node-source which
  its own path would not serve (scheduled, unavailable translation, not reachable) and for redirections forming a cycle.
  `/api/attribute_values`, and `/api/tags` filtered by nodes, ignore nodes having only scheduled node-sources. The same
  applies outside the chroot of a chrooted user in preview. A node-source without publication date is read as before.
- **Custom form attachments.** Adjusting an attached image keeps no copy of the previous file, and deleting an attachment
  deletes its thumbnails.
- **Archives.** `DocumentArchiver::archive()` returns the path of a unique temporary file, without `.zip` extension: name
  the download yourself, as `archiveAndServe()` does, and delete the file.
- **HTTP request messages.** Failed ones (webhooks, cache purges) are logged, and kept by the failure transport, with
  their host, status code and exception class only: no URL, no error message. They last 30 seconds at most, unless they
  have their own `max_duration` option.
- **Workers.** The file and folder of document factories, and pending version entries, are reset between messages. A
  subclass of `AbstractDocumentFactory` that declares its own `reset()` must keep `public function reset(): void` and
  call `parent::reset()`.

## Back-office messages, tooltips and settings (since 2.5.69)

- Tooltips (`data-uk-tooltip`) and notifications (`UIkit.notify`, flash messages) of the back-office show **plain text**. HTML your project puts on purpose in a `title`, a translation or a flash message is shown as text: remove it.
- The `dashboard_iframe` setting only outputs its `<iframe>` elements, with an http(s) or local URL and presentation attributes: scripts and any markup around them are dropped.
- `main_color` must be a CSS color without `/`, and `maps_default_location` strict JSON (`{"lat": 45.7, "lng": 4.8, "zoom": 7}`): another value is ignored.
- If your project overrides `base.html.twig`, `dashboard/index.html.twig`, `widgets/drawer.html.twig` or the `partials/*-inject.html.twig` of Rozier, report their changes: the JavaScript bundles have new names.
- Publish the Rozier assets again and clear the Twig cache.

## Realms (since 2.5.68)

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
- **Then run `bin/console solr:reindex`**: realm nodes written in bulk (by the rebuild command, or for saved
  descendants) do not reindex their node-sources, and documents indexed before the upgrade may lack their realms.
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
- Realm passwords are compared in constant time.
- **Generated node-source entities no longer get API filters** (search, order, range, date, boolean, exists, and the
  exact search of many-to-one and many-to-many fields) on fields excluded from serialization or serialized in none of
  `nodes_sources`, `nodes_sources_<field group>`, `nodes_sources_base` or `nodes_sources_default`. **Run
  `bin/console generate:nsentities`**, review and commit the generated classes, then clear the cache. Minor BC break:
  a public field serialized only in a custom group (e.g. `[event_list]`) loses its filters, and its query parameters
  are then silently ignored (unfiltered collection). To keep them, add `nodes_sources_base` to the field
  serialization groups (node-type field, in the back office) and regenerate the entities.
- New autowired constructor arguments: `NodesSourcesBreadcrumbsFactory`, `AttributeValueRealmExtension`,
  `AttributesExtension`, `RealmCacheInvalidationSubscriber`, `ApplyRealmNodeInheritanceMessageHandler` and
  `CleanRealmNodeInheritanceMessageHandler`; update any manual service definition. `NodesSourcesRepository::filterByDeniedRealms()`
  is now public. Queued `CleanRealmNodeInheritanceMessage` messages are still handled.

## Search indexing and realms (since 2.5.67)

- **Run `bin/console solr:reindex` after upgrading.**
- Node-type fields whose serialization groups are *all* realm serialization groups are only serialized for users
  granted one of these realms: they are no longer indexed in Solr, nor highlighted, whatever node-source holds them.
- Keep such fields to realm groups only: a field also holding a group that is neither a realm group nor used by any
  API context (e.g. `realm_a` and `premium_extra`) is only served to realm members, yet it is still indexed.
- Creating or deleting a realm, or changing its serialization group, reindexes the nodes of the node-types holding the
  old or new group, with their ancestors. Changing the serialization groups of a node-type field (stored in the
  database) does not: run `solr:reindex` afterwards.
- Deleting a realm or renaming its group makes the fields holding only its former group indexable again; the API then
  serves them to nobody, which is intended.
- Blocks and children gated by a `deny` or `hide_blocks` realm, and their descendants, are no longer aggregated in
  a public parent document.
- `SolariumNodeSource::getFieldsAssoc()` and `NodesSourcesIndexingEvent` keep their signatures.

## Search and realms (since 2.5.66)

- Solr node-source searches (`GET /api/search` and any project code using `NodeSourceSearchHandler`) now follow realm
  rules like API collections: node-sources gated by a DENY realm the current user is not granted, and blocks of nodes
  gated by such a HIDE_BLOCKS realm, are excluded from results, counts and facets. Back-office users are not filtered.
- **Run `bin/console solr:reindex` after upgrading**: until then, results are still filtered, but counts and facets
  may include documents indexed before the upgrade.
- `GlobalNodeSourceSearchHandler` now leaves out node-sources gated by a realm the current user is not granted, also
  without Solr. It takes a new optional `NodesSourcesRepository` constructor argument (autowired).

## Long-running workers (since 2.5.64)

Services no longer keep request state between two requests or Messenger messages handled by the same kernel
(FrankenPHP worker mode, or any runtime that reuses the kernel). No configuration change is required.

- Node repositories reset their status flags (`setDisplayingNotPublishedNodes()`, `setDisplayingAllNodesStatuses()`)
  between requests, and `NodeRepository::findOneWithoutSecurity()` restores them before returning. Code relying on a
  flag left by an earlier request must set it explicitly. A generated repository that is not autoconfigured must be
  tagged `kernel.reset` (method `reset`).
- JWT users are built from each token's payload: the `lexik_jwt` user provider no longer caches users by identifier.
- Loggable versions read the user at flush time: the `Gedmo\Loggable\LoggableListener` service uses
  `RZ\Roadiz\CoreBundle\Doctrine\Loggable\LoggableListener` (username set with `setUsername()`, else the user of
  the security token, else none). `LoggableSubscriber` is deprecated and no longer subscribes to any event.
- Settings and node-type decorators are reloaded on the first use of each request; the document URL generator, search
  handlers and controllers extending `AppController` (back-office and themes) are reset between requests: their
  `$assignation` array starts empty on each request. A subclass of `AbstractSearchHandler` or `AppController`, or a
  controller using `VersionedControllerTrait`, must not declare a `reset()` action; a `reset()` override must keep
  `public function reset(): void` and call `parent::reset()`.
- Realm decisions are cached with a `realms` tag and invalidated as soon as a realm, its nodes or its users are saved
  (they were cached up to 1 hour). `RealmResolver` now takes a `Symfony\Contracts\Cache\TagAwareCacheInterface`
  (autowired to `cache.app.taggable`).

## Realms, custom form attachments and served files

- Only superadmins can set a realm serialization group in the back-office realm form; the field is read-only for other realm managers, and realms they create no longer get a group derived from their name.
- Deleting a custom form answer, a custom form field or a whole custom form now also deletes the private documents attached to it, with their thumbnails and raw originals (`CustomFormAttachmentRemoveSubscriber`), unless they are still used elsewhere: by another answer, a node-source, a tag, an attribute or a setting. Public documents linked to an answer are kept. `custom-form-answer:prune` now keeps the documents still used elsewhere too, and deletes their thumbnails.
- Cleaning realm inheritance (`CleanRealmNodeInheritanceMessage`, sent when a node leaves a realm or is updated) no longer removes a realm still given by a `root` realm node: it does nothing while one of the node ancestors still holds the realm as `root`, and keeps descendant nodes holding it as `root` along with their own descendants.
- Private PDF and video documents no longer get a thumbnail (private thumbnails were never displayed). Existing private thumbnails are kept.
- Audio and video custom form attachments get their duration and dimensions extracted again (still without thumbnail).
- Recommended web server change: serve public SVG, HTML and XML documents from `/files/` with `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`, as the example `docker/nginx/conf.d/default.dev.conf` and `docker/frankenphp/Caddyfile` now do. Apply it to your own nginx or Caddy configuration.

## Back-office access rules

- `roadiz/rozier` now uses `RZ\Roadiz\RozierBundle\Security\LocalPath` from `roadiz/rozier-bundle`: update both packages together (as with every `roadiz/*` package, e.g. `composer update "roadiz/*"`).
- In the back-office node creation forms, the *visible* and *hide children* checkboxes are only shown to users allowed to edit node statuses (`ROLE_ACCESS_NODES_STATUS`), like status and locked already were. Other users create nodes with the default values (visible, children shown).
- Back-office node creation now asks `NodeVoter::EDIT_STATUS` on the new node's parent before showing the status, locked, visible and hide children fields, so a project voter that overrides `EDIT_STATUS` is honoured. Creating at root or directly under the user's chroot still only requires `ROLE_ACCESS_NODES_STATUS`.
- Back-office document usage page only lists the node-sources the user can read (`NodeVoter::READ`, so chrooted users only see usages inside their chroot).
- Back-office explorer providers can require a role by implementing the new optional `RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface` (`getRequiredRole()`). Providers that do not implement it still only require `ROLE_BACKEND_USER`; built-in providers are unchanged.
- Back-office redirections after a form (`referer` parameter) only follow local paths: values starting with `//` or `/\`, or holding a control character, are ignored.
- Deleting a back-office folder requires `ROLE_ACCESS_DOCUMENTS_DELETE`, like deleting a document; the delete buttons are hidden for other users.
- Back-office actions `nodesRemoveStackTypePage`, `customFormsDuplicatePage` and `documentsRandomPage` only accept `POST` requests with a CSRF token; built-in templates submit a form. If your project links to these routes or overrides their templates, use a `POST` form with `csrf_token('remove_stack_type')`, `csrf_token('custom_form_duplicate')` or `csrf_token('document_random')` in a `_token` field.

## Exports, cache headers and authentication

- Back-office CSV exports (custom form answers, nodes, search results) now prefix cells starting with `=`, `+`, `-`, `@`, tab or carriage return with a single quote, so that spreadsheets display them as text. Set `roadiz_rozier.csv_encoder_options.csv_escape_formulas: false` to restore raw values.
- API Platform responses to a request carrying an `Authorization` header (JWT) are now sent with `Cache-Control: private` and without `s-maxage`, whatever the `cache_headers` configuration, so that no shared cache or CDN stores them. Anonymous responses keep their public cache headers.
- `UserChecker` now checks whether an account is enabled after the password is verified (`checkPostAuth()`), no longer before (`checkPreAuth()`): on `POST /api/token` and the back-office login, a wrong password gets the same "Invalid credentials." answer for a disabled account as for an enabled one. A disabled account with the right password is still refused with its dedicated message. Switching to a disabled user (`_su`) is now refused too.
- `UniqueNodeGenerator::generateFromRequest()` (back-office quick node creation, `nodesQuickAddAjax` and `nodesGenerateAndAddNodeAction`) now requires `ROLE_ACCESS_TAGS` when a tag is given, and refuses the creation otherwise. `UniqueNodeGenerator::generate()` is unchanged and performs no access check (fixtures, project code).
- In the back-office node settings form, the "home" checkbox is removed for chrooted users (`NodesController::editAction`, whatever the configured `roadiz_rozier.node_form`): only users without chroot can choose the home page.
- Users referenced by node-source fields (e.g. a `User` many-to-one or many-to-many field) no longer expose `pictureUrl`, `groupNames`, `locale` nor their API IRI (`@id`, or the IRI-only reference) in API responses, whatever the serialization groups declared in your `config/api_resources/*.yml` (`user` group included). Fields from groups you added on purpose (`human`, `user_personal`, `user_public`) are kept. Set `roadiz_core.exposeNodesSourcesUsersData: true` to restore the previous output.

## Document uploads reject web-executable file extensions

- `AbstractDocumentFactory::getDocument()` and `updateDocument()` now throw `RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException` for a denylist of web-executable extensions (`.php`, `.phtml`, `.html`, `.js`, `.htaccess`, etc., checked on every dot-separated segment of the file name, see `getForbiddenFileExtensions()`). Back-office uploads show an error, custom-form answers are saved without the refused file. Catch this exception if your own code creates documents from user files.
- SVG files are sanitized before storage.

## Back-office document downloads sandbox active types

- Backoffice document downloads (`DocumentHandler::getDownloadResponse()`) always send `X-Content-Type-Options: nosniff`. Only passive types (raster images, audio, video, PDF, plain text) can still be served inline: any other type (HTML, SVG, XML…) is sent as an attachment with `Content-Security-Policy: sandbox`, even when inline display is requested.

## Custom form attachments require the custom forms role

- Documents attached to custom form answers, and every document derived from them (thumbnails, raw originals), now also require `ROLE_ACCESS_CUSTOMFORMS` in the back-office (download, preview, edit, adjust, bulk and folder downloads). No derived document is created for them anymore, and an uploaded file is never merged with an existing private document. A private document that the previous deduplication linked to an answer by mistake becomes inaccessible without this role. Existing data is handled by the `documents:privatize:derivatives` command below.
- **Run `bin/console documents:privatize:derivatives` once after upgrading** (`--dry-run` only lists the changes). It makes private, and moves to the private storage, every public thumbnail or raw copy of a private document that no node-source, tag, attribute or setting uses. It only lists, for a manual review, the derivatives also used elsewhere and the public documents linked to custom form answers. Documents referenced only by a project entity are not detected as used: review the `--dry-run` output first. The processed assets cache is purged when a document was made private. Running it again changes nothing.

## Back-office node tree and node explorer follow the user chroot

- Back-office node tree and node explorer are restricted to the user's chroot: a chrooted user can no longer browse the tree outside it, and the node explorer only lists nodes inside the chroot plus **published** nodes outside it (so a shared published page can still be referenced, an unpublished one cannot). Node reference fields refuse newly added unpublished nodes outside the chroot; existing references to them are kept and shown as anonymous items. For chrooted users, the node explorer search uses the database instead of Solr.

## Back-office user form: chrooted managers cannot change other users' email

- In the back-office user form, a chrooted user manager (not superadmin) can no longer change another user's email nor username: both fields are read-only, as the password field is already hidden for other users. Its own email and username stay editable, and unchrooted managers are unaffected. The form now recognizes the edited account as the current user's own by entity id, no longer by comparing the current username with the edited account's username or email.

## Twig front-end pages apply DENY realms

- Twig front-end pages routed by `NodeRouter` now apply DENY-behaviour realms like `GET /api/web_response_by_path`: a visitor the realm does not grant gets a 401 with the realm `WWW-Authenticate` challenge, before your controller runs (`NodesSourcesRealmSubscriber`). Projects whose controllers only denied access have nothing to do. Controllers that answered a denied visitor themselves (password form, redirection to a login page) are no longer called for that visitor: handle `UnauthorizedHttpException` in a `kernel.exception` listener for `cmf_routing_object` routes, or switch the realm to `hide_blocks`/`none` and keep the check in the controller. If a project deliberately rendered a DENY-realm page to everyone, switch that realm to another behaviour. Pages served by your own routes (a custom home page route, for example) are not covered: their controllers must still call `RealmResolverInterface::denyUnlessGranted()`.

## Previous address is notified on user email change

- Whenever a user email changes (own profile, back-office user form, API, console command…), the previous address now receives a notification email (`@RoadizCore/email/users/email_changed_email.*.twig`), sent once the change is saved. It does not show the new address. No email is sent on account creation or when the email stays the same.

## Removed node_types and node_type_fields tables

- Make sure to upgrade to **v2.4.11** first. And perform `bin/console nodetypes:export-files` before upgrading to 2.5.
- A backup of your database is highly recommended before upgrading to 2.5.
- Run new migrations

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

## Outbound webhooks block private networks

- Outbound webhooks (`HttpRequestMessage`, `HttpRequestMessageInterface`) now go through the same private-network-blocking HTTP client already used by media finders (SSRF hardening).
- Core reverse-proxy (Varnish) and Cloudflare purges dispatch the new `CachePurgeHttpRequestMessage`, handled with the raw `http_client`, so purges to a private host (`http://varnish`, a Docker IP) keep working. If you dispatch `HttpRequestMessage` yourself to a host from your own configuration, switch to `CachePurgeHttpRequestMessage`; never build it from a user-supplied URI. A Node.js worker reading the `async` transport must also accept this new message type.

## Node duplication keeps realms and checks the destination parent

- Duplicating a node (`NodeDuplicator`, used by the back-office duplicate actions) now copies the realms attached to the original node and to its duplicated children. Back-office duplication also requires the right to create nodes under the original node's parent (`NodeVoter::CREATE`), or at root (`NodeVoter::CREATE_AT_ROOT`).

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
