# Upgrade guide

- [Upgrade to 2.7](#upgrade-to-27)
- [Upgrade to 2.6](#upgrade-to-26)
- [Upgrade to 2.5](#upgrade-to-25)
- [Upgrade to 2.4](#upgrade-to-24)
- [Upgrade to 2.3](#upgrade-to-23)
- [Upgrade to 2.2](#upgrade-to-22)
- [Upgrade to 2.1](#upgrade-to-21)

# Upgrade to 2.7

## ⚠ Breaking changes

- Upgrade Symfony dependencies to 7.4
- Requires `api-platform/*` **4.2** minimum (`^4.2`), for TypeInfo-based property metadata.
- Removed `FolderNormalizer`, `DocumentNormalizer`, `DocumentSourcesNormalizer`, `TagTranslationNormalizer`, `CustomFormNormalizer`, `AttributeValueNormalizer`, `NodesSourcesPathNormalizer` and `NodesSourcesTypeNormalizer` classes from `RZ\Roadiz\CoreBundle\Serializer\Normalizer` (their service ids remain as deprecated aliases). Code type-hinting or instantiating them must use the matching `RZ\Roadiz\CoreBundle\Serializer\Enricher` class.
- NodeSourceWalkerContext requires a new service `NodeTypeClassLocatorInterface` in its constructor.
- Removed `Node::sterile` property and `Node::isSterile()` method.
- Removed deprecated `Node` status constants in favor of `NodeStatus` enum
- Custom forms and contact form now return a constraint violation list in JSON format: `roadiz_core.useConstraintViolationList: true`. This requires to configure `roadiz_core.customFormPostOperationName` with your custom form operation name if you want to use this feature.
- Interface **setter** methods now return `static` instead of `self` to allow proper fluent interface in subclasses. Make sure to update your class methods signatures if you implement any of the following interfaces:
  - AttributeValueInterface
  - AttributeValueTranslationInterface
  - BlocksAwareWebResponseInterface
  - ContextualizedDocumentInterface
  - DateTimedInterface
  - EntityListManagerInterface
  - LeafInterface
  - PositionedInterface
  - RealmsAwareWebResponseInterface
- Removed obsolete `roadiz/fonts-bundle`
- Replaced the `rezozero/liform-bundle` fork with the official `limenius/liform-bundle`. It ships no Symfony Flex recipe, so it is **not** auto-registered — add it to your `config/bundles.php` or `cache:clear` fails with *"Parent definition `Limenius\Liform\Transformer\AbstractTransformer` does not exist"*:
  ```php
  Limenius\LiformBundle\LimeniusLiformBundle::class => ['all' => true],
  ```
- `POST /api/token` now rejects (401) a 2FA-enabled account authenticating with username+password only — a valid TOTP or backup code must be sent as an additional `_auth_code` field in the request body. Any API client (mobile app, SPA, script) authenticating a 2FA-enabled user must be updated to prompt for and send this field. Accounts without 2FA are unaffected.
- `POST /api/users/signup` with an email that's already registered now returns the same success response as a fresh signup (the existing account holder is notified out-of-band instead) — it no longer returns a 422 identifying the email as taken. Frontend signup forms relying on that 422 to show an inline "email already used" message must be updated to rely on the out-of-band email instead.
- Removed `getFontsFilesPath` and `getFontsFilesBasePath` methods from `RZ\Roadiz\Documents\Models\FileAwareInterface`
- GraphQL is no longer served by Roadiz: the GraphQL entry point, GraphiQL and GraphQL Playground (including routes declared by your project) answer **404**, whatever your configuration. Set `api_platform.graphql.enabled: false` in `config/packages/api_platform.yaml` and remove any GraphQL route from `config/routes.yaml`. If your `config/api_resources/*.yml` files still declare non-empty `graphQlOperations`, remove them when disabling GraphQL, or the whole API answers 500.
- Back-office node tree and node explorer are restricted to the user's chroot: a chrooted user can no longer browse the tree outside it, and the node explorer only lists nodes inside the chroot plus **published** nodes outside it (so a shared published page can still be referenced, an unpublished one cannot). Node reference fields refuse newly added unpublished nodes outside the chroot; existing references to them are kept and shown as anonymous items. For chrooted users, the node explorer search uses the database instead of Solr.

## Security-audit hardening (no configuration required)

A batch of quick security fixes landed with sensible built-in defaults — **no project changes are required to upgrade**, but you may want to review or tune them:

- **New rate limiters, pre-configured:** `RoadizUserBundle` and `RoadizTwoFactorBundle` now each prepend a default `framework.rate_limiter` entry and dedicated `framework.cache` pool (`password_request_email` and `two_factor_login` respectively) via `PrependExtensionInterface`, so the container compiles out of the box. Declare a limiter/pool of the same name yourself to override the default (project config always takes precedence over the bundle's):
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
  - `password_request_email` caps password-reset requests **per targeted email address**, in addition to the pre-existing per-IP limiter — closes an IP-rotating mailbox-flooding gap in `UserPasswordRequestProcessor`.
  - `two_factor_login` throttles the `2fa_login_check` step (Scheb 2FA ships no built-in throttling for that step); the subscriber is auto-registered by `RoadizTwoFactorBundle`, so it applies as soon as the bundle is enabled.
  - Each limiter gets its own bundle-provided cache pool (`cache.password_request_email_limiter`, `cache.two_factor_login_limiter`), so you don't need to touch `config/packages/cache.yaml` either — only add a pool of the same name there if you want a different adapter/backend for it.
- Document uploads (backoffice and public custom-form fields) now reject a denylist of web-executable file extensions (`.php`, `.phtml`, `.html`, `.js`, `.htaccess`, etc. — see `AbstractDocumentFactory::getForbiddenFileExtensions()`); SVG uploads are sanitized server-side before storage.
- Backoffice document downloads (`DocumentHandler::getDownloadResponse()`) always send `X-Content-Type-Options: nosniff`. Only passive types (raster images, audio, video, PDF, plain text) can still be served inline: any other type (HTML, SVG, XML…) is sent as an attachment with `Content-Security-Policy: sandbox`, even when inline display is requested.
- The backoffice document upload endpoint (`DocumentController::uploadAction`) requires a valid CSRF token again (it was previously disabled). The built-in Dropzone uploader already sends one via the existing ajax token header; only a custom uploader built directly against this endpoint would need updating.
- OpenID Connect id_token signatures are now actually verified (`SignedWith` was missing from the validation constraints), and a token asserting `email_verified: false` is now rejected. Review your IdP's JWKS endpoint and key rotation if you use OpenID login.
- API Platform's `NotFilter` now respects the same `isPropertyEnabled()` allowlist as other filters (parity with `IntersectionFilter`) — filtering on a non-searchable property is now a no-op instead of silently building a working predicate.
- Nodes/NodesSources gated by a DENY-behaviour `Realm` are now excluded from every read path (`GET /api/nodes`, `/api/nodes_sources`, `/api/pages/{id}`, `/api/articles`, etc.), not just `GET /api/web_response_by_path` — closes a gap where a realm-protected page's raw NodesSources data was still readable directly.
  `GET /api/web_response_by_path` keeps answering 401 with a `WWW-Authenticate` challenge for a realm-protected page, including the home page (`/`, `/{locale}`), which no longer answers 404 (new `NodesSourcesRepository::findOneHomeByTranslation()`).
  System reads through `AllStatusesNodesSourcesRepository` (universal fields duplication, `nodes:force-universal`, translation, reverse-proxy purge, URL path aggregation) are no longer filtered by realms, so they keep seeing gated node sources from the CLI and Messenger workers, where no user is authenticated.
- Twig front-end pages routed by `NodeRouter` (including the home page) now apply DENY-behaviour realms like `GET /api/web_response_by_path`: a visitor the realm does not grant gets a 401 with the realm `WWW-Authenticate` challenge, before your controller runs (`NodesSourcesRealmSubscriber`). Projects whose controllers only denied access have nothing to do. Controllers that answered a denied visitor themselves (password form, redirection to a login page) are no longer called for that visitor: handle `UnauthorizedHttpException` in a `kernel.exception` listener for `cmf_routing_object` routes, or switch the realm to `hide_blocks`/`none` and keep the check in the controller. If a project deliberately rendered a DENY-realm page to everyone, switch that realm to another behaviour.
- New optional role `ROLE_ACCESS_DOCUMENTS_PRIVACY`: once you declare it in your `config/packages/role_hierarchy.yaml` (e.g. under `ROLE_SUPERADMIN`), only users granted with it can change whether a document is private in the back-office document form; the checkbox is read-only for others. Until it is declared, `ROLE_ACCESS_DOCUMENTS` still allows it. Every privacy change is now logged through `LogTrail`, like other back-office document actions. Declare the role and grant it to the groups that should keep this permission.
- `POST /api/token` for a 2FA-enabled account now requires a valid TOTP/backup code as an extra `_auth_code` field (see Breaking changes above) — Scheb 2FA is session-based and could not previously run on the stateless `api_login` firewall.
- Both `login_link` firewalls (`api` and `main`) now bind `password` into `signature_properties`, so a password change invalidates any outstanding login-link email. The `main` firewall's link also gained `check_post_only: true` (parity with the API link) — clicking the raw emailed link now lands on a small "confirm sign-in" page that auto-submits a POST, instead of authenticating on a plain GET, so a mail-scanner's link prefetch can no longer consume it.
- `POST /api/users/signup` with an already-registered email now returns the same success response as a fresh signup instead of a 422 (see Breaking changes above) — the existing account holder gets a "someone tried to sign up with your email" notification with a password-reset link instead.
- Documents attached to custom form answers, and every document derived from them (thumbnails, raw originals), now also require `ROLE_ACCESS_CUSTOMFORMS` in the back-office (download, preview, edit, adjust, bulk and folder downloads). No derived document is created for them anymore, and an uploaded file is never merged with an existing private document. A private document that the previous deduplication linked to an answer by mistake becomes inaccessible without this role. Existing data is handled by the `documents:privatize:derivatives` command below.
- **Run `bin/console documents:privatize:derivatives` once after upgrading** (`--dry-run` only lists the changes). It makes private, and moves to the private storage, every public thumbnail or raw copy of a private document that no node-source, tag, attribute or setting uses. It only lists, for a manual review, the derivatives also used elsewhere and the public documents linked to custom form answers. Documents referenced only by a project entity are not detected as used: review the `--dry-run` output first. The processed assets cache is purged when a document was made private. Running it again changes nothing.
- `Webhook` entities gained an optional `secret` field: when set, outbound webhook POSTs carry an `X-Roadiz-Signature: sha256=<hmac>` header (HMAC-SHA256 of the raw JSON body) so receivers can verify the payload came from this instance. Existing webhooks without a secret are unaffected (no header sent).
- Duplicating a node (`NodeDuplicator`, used by the back-office duplicate and paste actions) now copies the realms attached to the original node and to its duplicated children. Back-office duplication also requires the right to create nodes under the original node's parent (`NodeVoter::CREATE`), or at root (`NodeVoter::CREATE_AT_ROOT`), like pasting already did.
- In the back-office user form, a chrooted user manager (not superadmin) can no longer change another user's email nor username: both fields are read-only, as the password field is already hidden since 2.7.58. Its own email and username stay editable, and unchrooted managers are unaffected. The form now recognizes the edited account as the current user's own by entity id, no longer by comparing the current username with the edited account's username or email.
- Whenever a user email changes (own profile, back-office user form, API, console command…), the previous address now receives a notification email (`@RoadizCore/email/users/email_changed_email.*.twig`), sent once the change is saved. It does not show the new address. No email is sent on account creation or when the email stays the same.
- In the back-office node creation forms, the *visible* and *hide children* checkboxes are only shown to users allowed to edit node statuses (`ROLE_ACCESS_NODES_STATUS`), like status, locked and shadow already were. Other users create nodes with the default values (visible, children shown).
- Back-office node creation now asks `NodeVoter::EDIT_STATUS` on the new node's parent before showing the status, locked, shadow, visible and hide children fields, so a project voter that overrides `EDIT_STATUS` is honoured. Creating at root or directly under the user's chroot still only requires `ROLE_ACCESS_NODES_STATUS`.
- Back-office document usage page only lists the node-sources the user can read (`NodeVoter::READ`, so chrooted users only see usages inside their chroot).
- Back-office explorer providers can require a role by implementing the new optional `RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface` (`getRequiredRole()`). Providers that do not implement it still only require `ROLE_BACKEND_USER`; built-in providers are unchanged.
- Back-office redirections after a form (`referer` parameter) only follow local paths: values starting with `//` or `/\`, or holding a control character, are ignored.
- Deleting a back-office folder requires `ROLE_ACCESS_DOCUMENTS_DELETE`, like deleting a document; the delete buttons are hidden for other users.
- Back-office translate assistant endpoints (`translateAssistantTranslate`, `translateAssistantRephrase`) require `ROLE_BACKEND_USER` and only accept same-origin browser requests (`Sec-Fetch-Site: same-origin`, or a matching `Origin` header when the browser sends no Fetch Metadata), so other sites cannot spend your translation quota.
- Back-office actions `nodesRemoveStackTypePage`, `customFormsDuplicatePage` and `documentsRandomPage` only accept `POST` requests with a CSRF token; built-in templates submit a form. If your project links to these routes or overrides their templates, use a `POST` form with `csrf_token('remove_stack_type')`, `csrf_token('custom_form_duplicate')` or `csrf_token('document_random')` in a `_token` field.
- Back-office CSV exports (custom form answers, nodes, search results) now prefix cells starting with `=`, `+`, `-`, `@`, tab or carriage return with a single quote, so that spreadsheets display them as text. Set `roadiz_rozier.csv_encoder_options.csv_escape_formulas: false` to restore raw values.
- API Platform responses to a request carrying an `Authorization` header (JWT, realm password…) are now sent with `Cache-Control: private` and without `s-maxage`, whatever the `cache_headers` configuration, so that no shared cache or CDN stores them. Anonymous responses keep their public cache headers.
- `UserChecker` now checks whether an account is enabled after the password is verified (`checkPostAuth()`), no longer before (`checkPreAuth()`): on `POST /api/token` and the back-office login, a wrong password gets the same "Invalid credentials." answer for a disabled account as for an enabled one. A disabled account with the right password is still refused with its dedicated message. Switching to a disabled user (`_su`) is now refused too.
- `UniqueNodeGenerator::generateFromDto()` (back-office node creation, `POST /rz-admin/nodes/create`) now requires `ROLE_ACCESS_TAGS` when a tag is given, and refuses the creation otherwise. `UniqueNodeGenerator::generate()` is unchanged and performs no access check (fixtures, project code).
- In the back-office node settings form, the "home" checkbox is removed for chrooted users (`NodeController::editAction`, whatever the configured `roadiz_rozier.node_form`): only users without chroot can choose the home page.
- Users referenced by node-source fields (e.g. a `User` many-to-one or many-to-many field) no longer expose `pictureUrl`, `groupNames`, `locale` nor their API IRI (`@id`, or the IRI-only reference) in API responses, whatever the serialization groups declared in your `config/api_resources/*.yml` (`user` group included). Fields from groups you added on purpose (`human`, `user_personal`, `user_public`) are kept. Set `roadiz_core.exposeNodesSourcesUsersData: true` to restore the previous output.
- Only superadmins can set a realm serialization group in the back-office realm form; the field is read-only for other realm managers, and realms they create no longer get a group derived from their name.
- Deleting a custom form answer, a custom form field or a whole custom form now also deletes the private documents attached to it, with their thumbnails and raw originals (`CustomFormAttachmentRemoveSubscriber`), unless they are still used elsewhere: by another answer, a node-source, a tag, an attribute or a setting. Public documents linked to an answer are kept. `custom-form-answer:prune` now keeps the documents still used elsewhere too, and deletes their thumbnails.
- Cleaning realm inheritance (`CleanRealmNodeInheritanceMessage`, sent when a node leaves a realm or is updated) no longer removes a realm still given by a `root` realm node: it does nothing while one of the node ancestors still holds the realm as `root`, and keeps descendant nodes holding it as `root` along with their own descendants.
- Private PDF and video documents no longer get a thumbnail (private thumbnails were never displayed). Existing private thumbnails are kept.
- Audio and video custom form attachments get their duration and dimensions extracted again (still without thumbnail).
- Recommended web server change: serve public SVG, HTML and XML documents from `/files/` with `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`, as the example `docker/nginx/conf.d/default.dev.conf` and `docker/frankenphp/Caddyfile` now do. Apply it to your own nginx or Caddy configuration.
- `UserVoter` gains `USER_VIEW`, `USER_EDIT_ROLES`, `USER_EDIT_GROUPS`, `USER_EDIT_CHROOT`, `USER_EDIT_SECURITY` and `USER_DELETE`, and the back-office user pages vote them. Acting on another user still requires holding every role of that user and a node chroot at least as wide as its own. Behaviour changes for non-superadmin users:
  - nobody changes the security (enabled, locked, expiration dates), roles or groups of their **own** account anymore, including through the bulk enable and disable actions;
  - editing another user's details (`USER_EDIT_DETAIL`) now also requires holding every role of that user and a chroot at least as wide as its own, like the other user pages;
  - the user security page shows the chroot field to users granted `USER_EDIT_CHROOT` (superadmins only, as before).
- `GroupVoter` gains `GROUP_EDIT`, `GROUP_EDIT_ROLES`, `GROUP_EDIT_USERS`, `GROUP_DELETE` (all requiring `ROLE_ACCESS_GROUPS`) and `GROUP_ASSIGN` (give a group to a user from the user pages), voted with the group as subject. Giving a group, changing its roles, members or deleting it requires holding every role the group reaches: being a member is not enough. Changing its roles or deleting it also requires `USER_EDIT_GROUPS` on each of its other members, and adding or removing a member requires `USER_EDIT_GROUPS` on that member. Behaviour changes for non-superadmin group managers:
  - they cannot change the roles of a group nor delete it when one of its members holds a role they lack, is a superadmin or is outside their chroot;
  - they cannot add or remove such a user, nor themselves, from a group's members page anymore (adding any user was possible before).
  Voting with a `Group` object as attribute (`is_granted(group)`) still works as before but is deprecated: vote `GROUP_EDIT` (group pages) or `GROUP_ASSIGN` (group choices) with the group as subject. `GroupVoter` takes the access decision manager as an optional third constructor argument (wired by Roadiz): a subclass or a manual instantiation without it denies `GROUP_EDIT_ROLES` and `GROUP_DELETE`.
- Chroot-ed users can now edit their chroot content: `NodeVoter::EDIT_CONTENT` grants access to the user chroot itself, no more need for a neutral parent node. Review your own `EDIT_CONTENT` checks (controllers, templates, API operations): use the new `NodeVoter::EDIT_BASE_CONTENT` attribute for actions that must exclude the user chroot. `EDIT_BASE_CONTENT` locks node-source title, publication dates and URL aliases (SEO page), and the new `NodeVoter::TRANSLATE` attribute prevents creating new translations. `review`, `reject` and `unarchive` node workflow transitions now require `EDIT_STATUS`.

## New custom-form webhook system

- When a CustomForm is submitted, Roadiz can now dispatch the submission to external systems (CRMs or any HTTP endpoint) automatically.
- Webhooks are async: submissions emit a CustomFormAnswerSubmittedEvent, which queues a CustomFormWebhookMessage and processes it via Symfony Messenger.
- Built-in providers include Brevo, Mailchimp, HubSpot, Zoho CRM, and a generic HTTP option; you can also plug in custom providers.
- Field mapping and provider settings are configured per form in the admin UI; this controls how form fields map to provider-specific fields.
- The system is idempotent per CustomFormAnswer ID and uses Messenger retry policies on failure

## Optional `roadiz/api-bundle`

- New optional bundle `RZ\Roadiz\ApiBundle\RoadizApiBundle`. Registering it changes nothing until its administration surface is enabled: `roadiz_api.admin.enabled` is `false` by default and is a static value (environment variables are rejected). Your `security.yaml` can stay unchanged while it is disabled.
- Import its routes in `config/routes.yaml`; the loader returns no route while the surface is disabled:
  ```yaml
  roadiz_api:
      resource: .
      type: roadiz_api
  ```
- Its migrations live in the `RZ\Roadiz\RoadizApiBundle\Migrations` namespace and depend on Core tables. They run after Core migrations when your project compares migrations **by class-name timestamp** (a comparator such as the development app's `App\Doctrine\ProjectVersionComparator`, set as the `Doctrine\Migrations\Version\Comparator` service in `doctrine_migrations.yaml`): this is the supported setup. Doctrine's default comparator also runs them after Core migrations (the namespace sorts after `RZ\Roadiz\Migrations`), but it already runs your own `DoctrineMigrations` before Core's. If you use another comparator, make sure the bundle's migrations still run after Core's.
- Its first migration creates the `api_tokens` table (personal API tokens, `ON DELETE CASCADE` on `users`), even while the surface is disabled.
- To enable the administration surface (`roadiz_api.admin.enabled: true`), add the `api_cli` and `api_admin` firewalls **before** the `api` firewall, and their `access_control` rules before the `^/api` rules. The container does not compile when the surface is enabled and `/api/cli/` and `/api/admin/` are not served by these firewalls as below (both stateless, User entity reloaded, Core's `UserChecker`; `api_cli`: throttled `json_login` with the bundle handlers only; `api_admin`: personal tokens read from the `Authorization` header only):
  ```yaml
  security:
      firewalls:
          # …dev, api_login…
          api_cli:
              pattern: ^/api/cli/
              stateless: true
              provider: roadiz_user_provider
              user_checker: RZ\Roadiz\CoreBundle\Security\UserChecker
              login_throttling:
                  max_attempts: 3
              json_login:
                  check_path: /api/cli/token
                  username_path: username
                  password_path: password
                  success_handler: RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler
                  failure_handler: RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler
          api_admin:
              pattern: ^/api/admin/
              stateless: true
              provider: roadiz_user_provider
              user_checker: RZ\Roadiz\CoreBundle\Security\UserChecker
              access_token:
                  token_handler: RZ\Roadiz\ApiBundle\Security\ApiTokenHandler
          api:
              pattern: ^/api
              # …unchanged
      access_control:
          # …rz-admin and 2fa rules
          - { path: ^/api/cli/token$, roles: PUBLIC_ACCESS }
          - { path: ^/api/cli/, roles: ROLE_BACKEND_USER }
          - { path: ^/api/admin/, roles: ROLE_BACKEND_USER }
          # …^/api rules
  ```
  `/api/admin/*` only accepts personal tokens (`Authorization: Bearer rzp_…`), never a JWT nor a session cookie. Issue one with `bin/console api:token:create <username> --name <name> [--expires <days>] [--read-only]` (the secret is shown once, only its SHA-256 hash is stored); `roadiz_api.admin.token_default_lifetime` (30 days) and `token_max_lifetime` (90 days) bound its lifetime. List and revoke your own tokens with `GET /api/admin/me/tokens` and `DELETE /api/admin/me/tokens/{id}`.
- `POST /api/cli/token` exchanges a back-office user's password for a personal token (`createdFrom: password`): JSON body `{"username", "password", "_auth_code"?, "name"?, "readOnly"?, "expiresIn"?}` (`_auth_code`: TOTP or backup code, required when two-factor authentication is enabled; `expiresIn` in days, bounded by `token_max_lifetime`). It answers `201` with `{"token": "rzp_…", "id", "name", "readOnly", "createdFrom", "expiresAt"}` and `Cache-Control: no-store`. Users without `ROLE_BACKEND_USER` (front-office accounts) get `403`; every credential or account failure gets the same `401` problem document (`detail: "Invalid credentials."`).
- Every issued token (console, CLI login) sends an email to its owner through Messenger (`ApiTokenIssuedMessage`, an `AsyncMessage`): run a worker on your `async` transport.
- Every token of a user is revoked when the `User` entity's password, email, `enabled` (disabling) or `locked` (locking) changes through Doctrine's unit of work (back-office, password reset, `users:password`, API), and when two-factor authentication is activated or disabled (new Core event `UserTwoFactorChangedEvent`, dispatched by `roadiz/two-factor-bundle`). Writes that bypass the unit of work (DQL or SQL updates of `users`) and account or credentials expiration dates do not revoke tokens: expired accounts are refused by the `UserChecker` instead.
- Administration conventions, applied to every operation flagged `roadiz_api.admin: true` (third-party ones included), whatever your API Platform defaults: errors of `/api/admin/*` and `/api/cli/*` are `application/problem+json` documents (including authentication failures and unknown routes), every response is sent with `Cache-Control: no-store, private`, null values are serialized, `properties[]` selects fields (`PropertyFilter`), and collections are paginated with `page` and `itemsPerPage` (bounded by the operation's `paginationMaximumItemsPerPage`, else 100).
- Reads of `/api/admin/*` are rate limited per user (`429` with `Retry-After`) by the `roadiz_api_admin_read` limiter, prepended as a sliding window of 600 requests per minute: override it in your `framework.rate_limiter` configuration if needed. The limiter uses the `cache.rate_limiter` pool (`cache.app` by default), share it between servers and workers.
- Read endpoints: `GET /api/admin/me` (user id and username, effective roles, node chroot, `apiVersion`, current token id, name, `readOnly` and expiration), `GET /api/admin/capabilities` (subject-less node attributes of the current token), `GET /api/admin/translations[/{id}]` (any back-office user) and `GET /api/admin/node_types[/{name}]` (node-type schemas with decorators applied, readable with `ROLE_ACCESS_NODES`, fields filtered by `NodeTypeFieldVoter::VIEW`).
- Node read endpoints (administration API contract `0.2.0`): `GET /api/admin/nodes` (`NodeVoter::SEARCH`; nodes of any status but `deleted` inside the user's chroot, sorted by id; filters `search`, `nodeType[]`, `status[]`, `parent`, `tags[]`, `nodeName`, `path` (public URL path, unpublished nodes included), `visible`, `locked`, `shadow`, `createdAt[after|before]`, `updatedAt[after|before]` and `order[id|nodeName|position|createdAt|updatedAt]`) and `GET /api/admin/nodes/{id}` (`NodeVoter::READ`, else `404`), with their node-sources and, on the item, their node-type field values (fields filtered by `NodeTypeFieldVoter::VIEW`, relations as `{id, label, accessible}`). Realms do not restrict these endpoints, as in the back-office. `GET /api/admin/capabilities?node={id}` returns the node voter attributes on a readable node (`404` otherwise) and now always has a `node` key. `GET /api/admin/node_types/{name}/fields/{field}/candidates?search=` lists the values a relation field accepts (id and label), with the back-office explorer rules: readable or published nodes of the allowed node-types, entities of a many-to-many or many-to-one field searched in its `searchable` fields only, custom forms, and explorer provider items (a provider implementing `RoleAwareExplorerProviderInterface` requires its role).
- Node tree endpoints: `GET /api/admin/tree` (root nodes, `NodeVoter::READ_AT_ROOT`, so refused to chrooted users) and `GET /api/admin/nodes/{id}/tree` (`NodeVoter::READ`, else `404`), with each node's translations, `childrenCount`, `proposedChildTypes` (defaults of the node-type `children-nodes` fields, then the node stack types, as a hint), `children` down to `depth` (default 1), at most `childrenPerPage` per node (default 50, 1 to 100, sorted by position then id), and `childrenNext`: the IRI of the next children page when the level is partial (`page=2` after truncated children, `page=1` when the children are not loaded), else `null`. `GET /api/admin/nodes/{id}/children` (`NodeVoter::SEARCH`, then `NodeVoter::READ` on the node, else `404`) paginates the children of a node as tree nodes (`page`, `itemsPerPage`, `depth` default 0, `childrenPerPage`), stack children included. Children and counts only include readable nodes, deleted nodes excluded; children hidden from the back-office tree (`hideChildren`, node-type `hidingNodes`) are counted but not loaded in the tree. A tree of more than `roadiz_api.admin.tree_max_nodes` nodes (default 1000, at most `childrenPerPage` counted per node) is refused with a `422`.
- Media read endpoints (administration API contract `0.3.0`): `GET /api/admin/documents` (`ROLE_ACCESS_DOCUMENTS`; documents the user may read, private ones included, raw copies excluded, sorted by id; private attachments of custom form answers and their derived documents need `ROLE_ACCESS_CUSTOMFORMS`, as `CustomFormAnswerVoter::READ`; filters `search`, `private`, `mimeType` (`image` or `image/png`), `embedPlatform`, `folder` (sub-folders included), `orphan`, `duplicate` and `order[id|filename|filesize|createdAt|updatedAt]`), `GET /api/admin/documents/{id}` (`DocumentVoter::READ`, plus `READ_PRIVATE` for a private document, else `404`; `url` is the public URL of the file, always `null` for a private document) and `GET /api/admin/documents/{id}/usage` (node-sources of readable nodes, readable tags, attributes with `ROLE_ACCESS_ATTRIBUTES`, linked custom form answers with `CustomFormAnswerVoter::READ`), `GET /api/admin/folders[/{id}]` (`FolderVoter::READ`; filters `search`, `parent`) and `GET /api/admin/tags[/{id}]` (`TagVoter::READ`; filters `search`, `parent`; the item holds the documents of its translations). `documents` node-type fields are now exposed on `GET /api/admin/nodes/{id}` as `{id, label, accessible, hotspot, imageCropAlignment}`, a document the user may not read being `{id, label: null, accessible: false, …}`.
- Statistics and folder and tag trees (administration API contract `0.4.0`): `GET /api/admin/stats` (`ROLE_BACKEND_USER`) counts the nodes the user may read (chroot, deleted excluded) by node-type, status and node-source locale, restricted to the subtree of `?under={id}` (`NodeVoter::READ`, else `404`), with `ROLE_ACCESS_NODES` (else `nodes: null`), and the documents listed by `GET /api/admin/documents` by mime type with `ROLE_ACCESS_DOCUMENTS` (else `documents: null`). `GET /api/admin/folders/tree` (`ROLE_ACCESS_DOCUMENTS`), `GET /api/admin/tags/tree` (`ROLE_ACCESS_TAGS`), `GET /api/admin/folders/{id}/tree` (`FolderVoter::READ`, else `404`) and `GET /api/admin/tags/{id}/tree` (`TagVoter::READ`, else `404`) follow the node tree contract (`depth`, `childrenPerPage`, `childrenCount`, `childrenNext` on `GET /api/admin/folders?parent=` or `GET /api/admin/tags?parent=` sorted by position, `422` beyond `roadiz_api.admin.tree_max_nodes`). `GET /api/admin/folders/{id}` and `GET /api/admin/tags/{id}` now only match numeric ids.
- Usage endpoints (administration API contract `0.5.0`): `GET /api/admin/documents/{id}/usage` changes shape: `{id, groups: [{key, label, total, items, next}]}` with the groups `nodes`, `tags`, `attributes` and `custom_form_answers` (formerly the `nodes`, `tags`, `attributes` and `customFormAnswers` lists), at most `itemsPerPage` items per group (default 50, max 100), `?group={key}&page=` paging one group. `GET /api/admin/nodes/{id}/usage` (`NodeVoter::READ`), `GET /api/admin/tags/{id}/usage` (`TagVoter::READ`) and `GET /api/admin/custom_forms/{id}/usage` (`ROLE_ACCESS_CUSTOMFORMS`) list the readable nodes referencing, tagged with or holding them; any entity targeted by a `many-to-many` or `many-to-one` node-type field gets a `node_relations` group. Add groups with an `AdminUsageContributorInterface` service, and a usage endpoint to your entities with an `AdminUsage` operation served by `AdminUsageProvider` (see the API bundle documentation).
- History endpoints (administration API contract `0.6.0`): `GET /api/admin/nodes/{id}/logs` (`NodeVoter::READ`, else `404`, then `NodeVoter::READ_LOGS`, else `403`) lists the logs of a node and its node-sources, newest first, as `AdminLog` entries (`levelName`, `entityClass`, `entityId`); `clientIp` and `additionalData` are `null` without `ROLE_ACCESS_LOGS`. Add a logs endpoint to your entities with an `AdminLog` operation served by `AdminLogProvider`, and the logs of related entities with an `AdminLogScopeInterface` service (see the API bundle documentation). `GET /api/admin/nodes/{id}/sources/{locale}/versions[/{version}]` (`ROLE_ACCESS_VERSIONS`, else `403`, then `NodeVoter::READ`, else `404`) lists the versions of a node-source and returns the field values of one (relations are not versioned).
- Generic versions and more logs (administration API contract `0.7.0`): `GET /api/admin/{resource}/{id}/versions[/{version}]` (`AdminVersion`: `version`, `action`, `loggedAt`, `username`, and `data` on the item) for every Gedmo loggable entity: `nodes`, `node_sources` (replaces `GET /api/admin/nodes/{id}/sources/{locale}/versions[/{version}]`; node-source ids are in the node item `sources`; `title`, `publishedAt` and `fields` move into `data`), `document_translations` and `tag_translations` (document and tag item `translations` now expose their `id`). The subject is checked first (`404` unless readable), then `ROLE_ACCESS_VERSIONS` (`403`): node-source versions used to answer `403` before checking the node. `GET /api/admin/documents/{id}/logs`, `/folders/{id}/logs`, `/tags/{id}/logs` and `/translations/{id}/logs` (role of the collection, else `403`, readable subject, else `404`, then `ROLE_ACCESS_LOGS`, else `403`). Add versions to your loggable entities with an `AdminVersion` operation served by `AdminVersionProvider` and serialize their `data` with an `AdminVersionNormalizerInterface` service; usage, logs and versions now accept entities with a UUID id (see the API bundle documentation).
- Search endpoint (administration API contract `0.8.0`): `GET /api/admin/search?search=` (`ROLE_BACKEND_USER`, `search` of at least 2 characters) returns the groups `nodes_sources` (titles and text fields the user may view, of readable nodes, chroot, deleted excluded unless `status[]`; filters `nodeType[]`, `locale`, `status[]`, `under`, `404` unless readable), `documents` and `tags` (as their collections' `search` filter), with the usage grouped shape and paging (`itemsPerPage`, `?group={key}&page=`). Add groups with an `AdminSearchContributorInterface` service (see the API bundle documentation). `AdminUsageContributorInterface` now extends `AdminGroupContributorInterface` (same `getKey()` and `getLabel()` methods).
- Subtree export (administration API contract `0.9.0`): `GET /api/admin/nodes/{id}/export?depth=&locale[]=` (`NodeVoter::READ`, else `404`) returns the node and its readable descendants down to `depth` (default 1, 0 for the node only), each with the content of the node item plus `children` (deleted nodes excluded, stacks included), node-sources restricted to `locale[]` (default all, unknown locale `400`); more than `roadiz_api.admin.tree_max_nodes` nodes is a `422`. `AdminNode` is no longer `final` (`AdminNodeExport` extends it).
- Reports (administration API contract `0.10.0`): `GET /api/admin/reports` (`ROLE_BACKEND_USER`) lists the reports the user may run (`key`, `label`, `description`, `parameters`); `GET /api/admin/reports/{key}` runs one as a paginated collection (unknown report `404`, missing role `403`, invalid parameter `400`): `missing_translations?locale=` and `unpublished_parents` (`ROLE_ACCESS_NODES`, readable nodes as `/api/admin/nodes`, `under`, `nodeType[]`), `documents_without_metadata?locale=` (`ROLE_ACCESS_DOCUMENTS`, documents as `/api/admin/documents`). Add reports with an `AdminReportInterface` service (see the API bundle documentation).
- Content reports (administration API contract `0.11.0`): `GET /api/admin/reports/missing_required_content` (node-sources with an empty `required` field, or a documents, nodes, custom forms or many-to-many field with less than `minLength` or more than `maxLength` items, among the fields the user may view; `fields` names the failing ones) and `GET /api/admin/reports/missing_seo_metadata` (published node-sources of reachable node-types, `noIndex` excluded, without effective meta title or meta-description, `metaDescriptionFallback` field included, as the API page head computes them). Both need `ROLE_ACCESS_NODES`, list node-sources of readable nodes sorted by node then node-source, and accept `locale` (default: every locale), `under` and `nodeType[]`.
- Tag and folder export (administration API contract `0.12.0`): `GET /api/admin/tags/{id}/export?depth=&locale[]=` (`TagVoter::READ`, else `404`) returns the tag and its descendants down to `depth` (default 1, 0 for the tag only), each with the content of the tag item plus `children`; `GET /api/admin/folders/{id}/export?depth=&locale[]=` (`FolderVoter::READ`, else `404`) returns the folder and its sub-folders the same way, each with its readable `documents` as document items (metadata and public URL, no file; custom form answer attachments need `ROLE_ACCESS_CUSTOMFORMS`). `locale[]` restricts the translations of tags, folders and documents (default all, unknown locale `400`); more than `roadiz_api.admin.tree_max_nodes` items, documents included, is a `422`. `AdminTag` and `AdminFolder` are no longer `final` (`AdminTagExport` and `AdminFolderExport` extend them).
- Broken content reports and translation diff (administration API contract `0.13.0`): `GET /api/admin/reports/broken_references` (references of a `nodes` field to a deleted node, or to an unpublished node from a published one; `under`, `nodeType[]`) and `GET /api/admin/reports/broken_markdown_links` (node-sources whose Markdown fields link, by root-relative path resolved as public paths, to a deleted node, a node without node-source in the locale of the path, or an unpublished node from a published one; `locale`, `under`, `nodeType[]`; more than 5000 node-sources holding links is a `422`) need `ROLE_ACCESS_NODES`; targets the user cannot read are neither listed nor counted. `GET /api/admin/nodes/{id}/translation_diff?from=&to=` (`NodeVoter::READ`, else `404`) gives the state of each viewable field between two node-sources (`empty`, `emptyFrom`, `emptyTo`, `different`, `identical`) and the date of their latest version; a missing, repeated or unknown locale is a `400`, a missing node-source a `404`. `roadiz/api-bundle` now requires `league/commonmark`.
- Node workflow attributes (administration API contract `0.14.0`): `GET /api/admin/capabilities?node={id}` also returns `EDIT_BASE_CONTENT`, `TRANSLATE`, `PUBLISH`, `UNPUBLISH`, `ARCHIVE`, `UNDELETE`, `MOVE`, `EDIT_HOME` and `TRANSTYPE` (see *Node voter workflow attributes* below).
- Translation and block worklists (administration API contract `0.15.0`): `GET /api/admin/nodes/{id}/usage` gains a `markdown_links` group (node-sources whose Markdown fields link to the node, as `broken_markdown_links` resolves links); a usage or search group too large to compute (here more than 5000 candidates) is returned as `{key, label, total: null, items: [], next: null, error}` among the other groups, and is a `422` only when requested alone with `?group=`; `missing_translations` items gain `nodeSource`, `emptyFields` and `identicalFields` (`null` unless compared), `updatedAt` and `defaultUpdatedAt`; its default result is unchanged, and the opt-in `compareFields=true` also lists nodes whose node-source in `locale` leaves translatable fields empty or identical to the default translation (more than 5000 translated nodes to compare is then a `422`); new `GET /api/admin/reports/unproposed_blocks` report (`ROLE_ACCESS_NODES`, `under`, `nodeType[]`): blocks whose node-type is not proposed by their parent (`children-nodes` defaults, then stack types).

## Other changes

- Roadiz can integrate with external translation services to automatically translate Markdown fields.
- Switched to attributes for mapping Routes in Roadiz Core and Rozier bundles
- Fluent setters on key interfaces return `static` to support subclassing.
- Back-office sidebar bookmarks are now configurable via `roadiz_rozier.bookmarks`
- Project admin logo is now configurable in `config/packages/roadiz_core.yaml`
```yaml
roadiz_core:
    projectLogoUrl: '%env(string:APP_PROJECT_LOGO_URL)%'
```
- New `RZ\Roadiz\RozierBundle\EntityThumbnail\EntityThumbnailProviderInterface` system to get a thumbnail URL for any Roadiz entity.
- Password-reset confirmation emails are now dispatched asynchronously via Messenger instead of synchronously, closing a timing side-channel that let an attacker distinguish existing from non-existing accounts.
- Embed/podcast feed fetches (`AbstractEmbedFinder`, `AbstractPodcastFinder`) are now capped at a 5MB response size and a timeout, to prevent a memory/DoS issue on very large or slow feeds.
- Outbound webhooks now go through the same private-network-blocking HTTP client already used by media finders (SSRF hardening).
  - Since 2.7.38 this also blocked reverse-proxy (Varnish) and Cloudflare purges, which shared `HttpRequestMessage`: purges to a private host (`http://varnish`, a Docker IP) failed silently. Since 2.7.57, core purges dispatch the new `CachePurgeHttpRequestMessage`, handled with the raw `http_client`. `HttpRequestMessage` and `HttpRequestMessageInterface` keep the private-network guard. If you dispatch `HttpRequestMessage` yourself to a host from your own configuration, switch to `CachePurgeHttpRequestMessage`; never build it from a user-supplied URI. A Node.js worker reading the `async` transport must also accept this new message type.
- `CustomForm.color` values are now validated with an anchored hex-color regex and escaped in the backoffice list template.
- `solr:init` now supports standalone Solr cores (e.g. `solr-precreate`), not only SolrCloud. Before, it reported success on a standalone core but applied nothing: the core kept Solr's default `frenchLightStem` schema. French stemming is now configurable with `roadiz_solr.schema` (`french_stemmer`, `ascii_folding`, `french_stemmer_overrides`), defaulting to `frenchMinimalStem`. **On standalone cores, run `bin/console solr:init` then `bin/console solr:reindex` once.** SolrCloud collections already initialized keep the same schema with the default configuration: no action needed unless you change `roadiz_solr.schema`. `solr:init` now returns a failure exit code when the core or collection cannot be reloaded (e.g. it does not exist) or when any initialization subscriber prints a warning (schema API error, missing field type): custom subscribers should use `writeln()` or `note()` for benign messages. `AbstractSolrInitializationSubscriber` now calls the `/solr/{name}/schema` endpoint (instead of `/api/collections/{name}/schema`) and gains a protected `isFilter()` method. See [Initializing the Solr schema](https://docs.roadiz.io/developer/optional-bundles/solr-bundle.html#initializing-the-solr-schema).
- **Serializer:** core API Platform item normalizer decorators are replaced by `NormalizationEnricherInterface` services run by a single `EnrichingItemNormalizer` (since 2.7.51). Each decorator added a layer to every `supportsNormalization()` call, which cost about 10% of uncached API request time on block-heavy pages. `AbstractPathNormalizer` is deprecated but keeps working: migrate your own decorators to enrichers to get the same gain. See [Enriching normalized items](https://docs.roadiz.io/developer/api/serialization.html#enriching-normalized-items).
  - **Deprecated services:** `FolderNormalizer`, `DocumentNormalizer`, `DocumentSourcesNormalizer`, `TagTranslationNormalizer`, `CustomFormNormalizer`, `AttributeValueNormalizer`, `NodesSourcesPathNormalizer` and `NodesSourcesTypeNormalizer` (class-named ids in `RZ\Roadiz\CoreBundle\Serializer\Normalizer`), and `roadiz_core.serializer.normalizer.{folder,document,document_sources,tag,custom_form,attribute_value,nodes_sources_path}.json` are now deprecated aliases of the `EnrichingItemNormalizer` services. Projects decorating them keep working; to change a core enrichment, decorate or replace the matching enricher in `RZ\Roadiz\CoreBundle\Serializer\Enricher`. The PHP classes themselves are removed.
  - Core enrichments now all run before any project decorator. Before, `NodesSourcesTypeNormalizer` (decoration priority -10) ran after project decorators with a higher priority.
  - Nested documents and folders (`document_folders`, `tag_documents`, `attribute_documents`, `document_display_sources` groups) are now normalized through the Serializer, so project decorators and enrichers apply to them too.
  - JSON key order may change for keys added by enrichers. There is no semantic impact, but snapshot tests may need updating.
- **API:** remove `types: [WebResponse]` from the `WebResponse` resource in your `config/api_resources/web_response.yml` (`shortName: WebResponse` already sets the JSON-LD `@type`). API Platform passes operation `types` down to nested objects, so every `AutoChildrenNodeSourceWalker` below the first level of `blocks` was typed `WebResponse` instead of `AutoChildrenNodeSourceWalker`.
- **API:** tree-walker `children` (any `RZ\TreeWalker\WalkerInterface`, including your own walkers) no longer get a random `@id` skolem IRI (`/api/.well-known/genid/…`). The same content now always serializes to the same JSON, which makes responses cacheable by content (ETag). If your project exposes walkers in an array property (e.g. `CommonContent::$menus`), give it `#[ApiProperty(genId: false)]` **and** type its elements with your concrete walker class, otherwise top-level walkers still get a skolem IRI:
```php
/** @var array<string, MenuNodeSourceWalker>|null */
#[ApiProperty(genId: false)]
public ?array $menus = null;
```
- **API performance** (since 2.7.52): tree-walker normalization no longer issues one query per walker item and per documents, nodes reference or URL alias. `WebResponse` blocks are prefetched automatically by the new `NodesSourcesPrefetcher`. See [Avoid N+1 queries in tree-walkers](https://docs.roadiz.io/developer/api/web_response.html#avoid-n-1-queries-in-tree-walkers).
  - If you extend `WebResponseOutputDataTransformer` with your own constructor, forward its new optional `$nodesSourcesPrefetcher` argument. Classes using `BlocksAwareWebResponseOutputDataTransformerTrait` directly must override `getNodesSourcesPrefetcher()`. Otherwise blocks are not prefetched.
  - Regenerate node-source entities (`bin/console generate:nsentities`) to get the new `set{Field}Dtos()` documents setters. Until then, documents fields are not prefetched; there is no error, but a warning is logged on cache warmup.
  - Nodes reference fields are prefetched through the generic `NodesSourcesRepository`, with the same publication, Realm and allowed node-types filters as generated getters. If you override `findByNodesSourcesAndFieldNameAndTranslation()` in a node-type repository to add your own filters, they are bypassed for prefetched fields: filter the result in your node-source getter instead.
  - Call `NodesSourcesPrefetcher::prefetchWalkers()` in your `GetCommonContentController` for menus and footers walkers.
  - Review `document_folders` in your `common_content` serialization groups: `DocumentDtoNormalizer` then loads the full `Document`, its folders and their translations (3 queries per document). Keep it only if API consumers read `folders` on common content documents.
  - Tree-walker definitions using `NodeSourceDefinitionTrait::getQueryBuilder()` now fetch-join URL aliases. If your own definition paginates this query builder (`setMaxResults()`), a node-source with several URL aliases takes several rows.
  - `GetWebResponseByPathController` now switches locale-aware services to the resolved item locale. Projects that worked around it in a `WebResponseDataTransformerInterface` decorator (calling `TranslatableListener::setTranslatableLocale()`) can remove it.
- **`DocumentDto` alternative sources** (since 2.7.52): with `roadiz_core.useDocumentDto` enabled, local video and audio `DocumentDto` normalized with the `document_display_sources` group now expose `altSources`, like `Document` entities. Each source is a `DocumentDto` normalized with the `document_source` group only, fetched in one query per document without hydrating entities. Sources are looked up with `AbstractDocumentFinder::VIDEO_SOURCE_EXTENSIONS` / `AUDIO_SOURCE_EXTENSIONS` in `DocumentRepository::findDtoByFilenames()`: a custom `DocumentFinderInterface` implementation is not used for DTOs.
- **Document alternative sources** (since 2.7.52): `AbstractDocumentFinder::findVideosWithFilename()` / `findAudiosWithFilename()` (used by `altSources`, video/audio Twig renderers and backoffice preview) now only return documents of the same type: an `audio/ogg` file is no longer a video source. Video sources accept `.m4v` and no longer `.avi` (not playable in browsers, and `video/x-msvideo` was never a Roadiz video). Audio sources accept `.oga`, `.opus`, `.flac` and `.weba`. Both methods now return arrays. `audio/opus` and `audio/x-flac` MIME types are now recognized as audio documents. `altSources` items (entities and DTOs) are now normalized with the new minimal `document_source` group: only `mimeType`, `type`, `relativePath` and `publicUrl` remain (sources only differ by encoding), `imageWidth`, `imageHeight`, `mediaDuration`, `hotspot`, `alt`, `embedId`, `embedPlatform`, `imageAverageColor` and `processable` are no longer exposed on sources.
- **Document, folder, custom form answer and tag voters** (since 2.7.61): `DocumentVoter`, `FolderVoter`, `CustomFormAnswerVoter` and `TagVoter` now decide `isGranted()` calls on a `Document`, `Folder`, `CustomFormAnswer` or `Tag` subject, with the roles Rozier already required; Rozier document and folder controllers vote on the subject. Grants are unchanged. With Symfony's default `affirmative` strategy, a project voter on the same attributes and subjects can still grant an access these voters deny, but can no longer deny alone an access they grant: switch to the `unanimous` strategy or decorate the voter if you relied on that.
- **Node voter workflow attributes**: `NodeVoter` decides the new attributes `PUBLISH`, `UNPUBLISH` and `ARCHIVE` (`EDIT_CONTENT` and `EDIT_STATUS`), `UNDELETE` (`EDIT_CONTENT` and `DELETE`), `MOVE` and `TRANSTYPE` (`EDIT_SETTING`; moving also needs `CREATE` on the destination) and `EDIT_HOME` (`EDIT_SETTING`, refused to chrooted users), with the roles the back-office already requires; existing attributes and the back-office are unchanged. The new `NodeTransitionApplier` service applies a node workflow transition (`apply()`, or `applyRecursively()` on a node and its descendants) for an explicit actor token: it votes, on each node with that token, the attributes the workflow guards vote (`EDIT_CONTENT` and `EDIT_STATUS`, or `DELETE`; on the user chroot, `EDIT_STATUS` and `DELETE` stay denied) plus the transition attribute, then marks the transition as pre-authorized in the new `PreAuthorizedNodeTransitions` service (reset between requests) so that `NodeStatusGuardListener` does not vote again on the current token; locked nodes are still refused. `NodeStatusGuardListener` gets a new `PreAuthorizedNodeTransitions` constructor argument (autowired). A `NodeVoter` subclass overriding `voteOnAttribute()` must handle the new attributes, or delegate the attributes it does not know to `parent::voteOnAttribute()`: `GET /api/admin/capabilities?node=` and `NodeTransitionApplier` vote them.
- **Tag voter write attributes**: `TagVoter` decides `CREATE` (voted on the parent tag; creating a tag at root still checks `ROLE_ACCESS_TAGS`, without subject), `EDIT` (`ROLE_ACCESS_TAGS`), `DELETE` (`ROLE_ACCESS_TAGS_DELETE`, always denied for a locked tag) and `ATTACH` (giving the tag to a node: `ROLE_ACCESS_NODES` or `ROLE_ACCESS_TAGS`, the node itself being checked with `NodeVoter::EDIT_TAGS`). Rozier tag pages, tag position and node tagging (node tags form, bulk tagging) vote them on the tag, item by item for bulk actions, and the tag delete buttons check `is_granted('DELETE', tag)`. Grants are unchanged. A project that overrides these controllers or templates keeps its own role checks until it votes these attributes.
- **Redirection voter**: the new `RedirectionVoter` decides `READ`, `CREATE` (voted on the redirection to create; listing redirections and opening the creation form still check `ROLE_ACCESS_REDIRECTIONS`, without subject), `EDIT` and `DELETE` on a `Redirection` subject, with `ROLE_ACCESS_REDIRECTIONS`; the node-source a redirection points to is not checked. Rozier redirection edition, deletion and bulk deletion vote `EDIT` or `DELETE` on the redirection, item by item for bulk deletion. Node-source redirections managed from the node SEO page still only require `EDIT_BASE_CONTENT` on the node-source. Grants are unchanged. A project that overrides `RedirectionController` keeps its own role checks until it votes these attributes.
- **Translation voter**: the new `TranslationVoter` decides `READ`, `CREATE` (voted on the translation to create; listing translations and opening the creation form still check `ROLE_ACCESS_TRANSLATIONS`, without subject), `EDIT`, `DELETE` and `MAKE_DEFAULT` on a `Translation` subject, with `ROLE_ACCESS_TRANSLATIONS`. `DELETE` is granted on the default translation: the back-office still refuses its deletion with a form error. Rozier translation creation, edition, deletion and the make-default action vote the matching attribute on the translation, in addition to the role check. Grants are unchanged. A project that overrides `TranslationController` keeps its own role checks until it votes these attributes.
- **Setting voter**: the new `SettingVoter` decides `READ`, `CREATE` (voted on the setting or setting group to create; listing, importing and opening a creation form still check `ROLE_ACCESS_SETTINGS`, without subject), `EDIT` and `DELETE` on a `Setting` or `SettingGroup` subject, with `ROLE_ACCESS_SETTINGS`; hidden settings follow the same rule. Rozier setting creation, edition (including inline edition from the setting lists) and deletion, the settings list of a group, the group export, and setting group edition and deletion vote the matching attribute on the setting or group, in addition to the role check; setting group creation still checks the role only. Grants are unchanged. A project that overrides `SettingController`, `SettingGroupController` or `SettingUtilsController` keeps its own role checks until it votes these attributes.
- **Webhook voter**: the new `WebhookVoter` decides `READ`, `CREATE` (voted on the webhook to create; listing webhooks and opening the creation form still check `ROLE_ACCESS_WEBHOOKS`, without subject), `EDIT`, `DELETE` and `TRIGGER` (manual trigger) on a `Webhook` subject, with `ROLE_ACCESS_WEBHOOKS`; automatic webhooks are still dispatched without any vote. Rozier webhook edition, deletion, bulk deletion and manual trigger vote `EDIT`, `DELETE` or `TRIGGER` on the webhook, item by item for bulk deletion, and the edit page shows its delete and trigger buttons from `DELETE` and `TRIGGER`. Grants are unchanged. A project that overrides `WebhookController` or the `admin/webhooks/actionsMenu.html.twig` template keeps its own role checks until it votes these attributes.
- **Realm management voter**: the new `RealmManagementVoter` decides `READ`, `CREATE` (voted on the realm to create; listing realms and opening the creation form still check `ROLE_ACCESS_REALMS`, without subject), `EDIT` and `DELETE` on a `Realm` subject, with `ROLE_ACCESS_REALMS`. It does not decide the lowercase `read` attribute, which `RealmVoter` still decides for the access to the content protected by a realm. Rozier realm edition and deletion vote `EDIT` or `DELETE` on the realm, and the realms page of a node shows its links to the realm edit page from `EDIT`; joining or leaving a realm on a node still votes `EDIT_REALMS` on the node only. Grants are unchanged. A project that overrides `RealmController` or the `nodes/realms.html.twig` template keeps its own role checks until it votes these attributes.
- **Node-type decorator voter**: the new `NodeTypeDecoratorVoter` decides `READ`, `CREATE` (voted on the decorator to create; listing decorators and opening the creation form still check `ROLE_ACCESS_NODETYPES`, without subject), `EDIT` and `DELETE` on a `NodeTypeDecorator` subject, with `ROLE_ACCESS_NODETYPES`. It does not decide `VIEW`, which `NodeTypeFieldVoter` still decides on a `NodeTypeField`. Rozier decorator edition and deletion vote `EDIT` or `DELETE` on the decorator, and the edit page shows its delete button from `DELETE`. Grants are unchanged. A project that replaces the decorator routes or overrides the `node-types-decorators/actionsMenu.html.twig` template keeps its own role checks until it votes these attributes.
- **Custom form voter**: the new `CustomFormVoter` decides `READ`, `CREATE` (voted on the custom form or field to create; listing custom forms and opening the creation form still check `ROLE_ACCESS_CUSTOMFORMS`, without subject), `EDIT`, `DELETE` and `DUPLICATE` on a `CustomForm` subject with `ROLE_ACCESS_CUSTOMFORMS`, `EDIT_WEBHOOK` with `ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS` and `EDIT_RETENTION` with `ROLE_ACCESS_CUSTOMFORMS_RETENTION`; and `READ`, `CREATE` and `EDIT` on a `CustomFormField` subject with `ROLE_ACCESS_CUSTOMFORMS`, `DELETE` with `ROLE_ACCESS_CUSTOMFORMS_DELETE`. Custom form answers are still decided by `CustomFormAnswerVoter`. Rozier custom form edition, deletion (also in bulk), duplication, usage and webhook pages vote on the custom form, field edition and deletion vote on the field, and adding a field votes `EDIT` on its custom form; the retention field of `CustomFormType`, the webhook tab of `custom-forms/navBar.html.twig` and the field delete button of `custom-form-fields/actionsMenu.html.twig` are shown from `EDIT_RETENTION`, `EDIT_WEBHOOK` and `DELETE`. Grants are unchanged. A project that overrides `CustomFormController` or these templates keeps its own role checks until it votes these attributes.
- **Custom form answer voter attributes**: `CustomFormAnswerVoter` decides the new attributes `DELETE` on a `CustomFormAnswer` subject (`ROLE_ACCESS_CUSTOMFORMS_DELETE`) and `EXPORT_ANSWERS` on a `CustomForm` subject (`ROLE_ACCESS_CUSTOMFORMS`, the export covers all the answers of the custom form); `READ` is unchanged. Rozier answer deletion votes `DELETE` on the answer, answer export votes `EXPORT_ANSWERS` on the custom form and the answer detail page votes `READ` on the answer (an unknown answer now gives a 404 instead of an error). Grants are unchanged. A project that overrides `CustomFormAnswerController`, `CustomFormFieldAttributeController` or `CustomFormUtilsController` keeps its own role checks until it votes these attributes.
- **Attribute voter**: the new `AttributeVoter` decides `READ`, `CREATE` (voted on the attribute or group to create; listing, importing, exporting attributes and opening the creation forms still check `ROLE_ACCESS_ATTRIBUTES`, without subject), `EDIT` and `DELETE` on an `Attribute` or `AttributeGroup` subject, with `ROLE_ACCESS_ATTRIBUTES`, except `DELETE` on an `Attribute`, which requires `ROLE_ACCESS_ATTRIBUTES_DELETE`. Attribute values of a node are still decided by `NodeVoter::EDIT_ATTRIBUTE`. Rozier attribute edition and deletion (also in bulk) and attribute group edition and deletion vote on the subject, and the attribute delete buttons of `attributes/actionsMenu.html.twig` and `attributes/attribute_row.html.twig` are shown from `DELETE`. Grants are unchanged. Both controllers are final and pick the attribute from the called action (`deleteAction`, `bulkDeleteAction`), whatever the route name. A project that overrides these templates keeps its role check until it votes `DELETE`.
- **Log voter**: the new `LogVoter` decides `READ` on a `Log` subject: an entry of a node or a node-source needs `NodeVoter::READ_LOGS` on its node (`ROLE_ACCESS_NODES` or `ROLE_ACCESS_LOGS`, inside the user chroot but not on it; `ROLE_ACCESS_LOGS` without chroot when the node or node-source no longer exists), any other entry `ROLE_ACCESS_LOGS` or being its author. The back-office history pages keep their checks (`ROLE_ACCESS_LOGS`, `UserVoter::VIEW_HISTORY`, `NodeVoter::READ_LOGS`) and their lists are not filtered entry by entry: nothing changes for a project that overrides the history controllers or templates.
- **Deferred external effects**: webhook messages, reverse proxy and Cloudflare URL purges of node-sources, Solr indexing, realm inheritance and document processing messages, and the email changed, password changed and welcome emails no longer leave while the changes they depend on are not committed. They wait in the new `RZ\Roadiz\CoreBundle\Effect\DeferredEffects` service (reset between requests) until the next Doctrine flush outside a database transaction or, failing that, the end of the request (`kernel.terminate`), console command or worker message. A flush that fails closes the entity manager: the pending effects are then dropped instead of sent. Inside the new `TransactionRunner::run()` (explicit transaction, nested runs share the outermost one), they run after the outermost commit and are dropped on rollback. Like `EntityManager::wrapInTransaction()`, a failed run closes the entity manager, at every level: an outer run whose inner run failed fails too, and the rolled-back changes cannot be flushed later in the request. The outermost run refuses to start inside a database transaction it did not open (`LogicException`). Webhook throttling, `TooManyWebhookTriggeredException` and `lastTriggeredAt` are still handled right away; only the message waits, so a rolled-back trigger still consumes a rate limiter token. Cache-clearing requests (`CachePurgeRequestEvent`) are unchanged. An effect that throws is logged and does not prevent the others from running: a messenger transport failure no longer fails the request after the flush. Code that triggers these effects without any flush (dispatching node or document events by hand, then reading the messenger transport) sees them at the end of the request, or after calling `DeferredEffects::drain()`. Your own listeners that send messages, emails or HTTP requests on entity events can defer them the same way with `DeferredEffects::defer(\Closure $effect, ?string $key = null)` (effects with the same key run once); build messages and read identifiers before deferring. `SolariumSubscriber::postFlush()`, `send()` and `reset()` are deprecated and delegate to `DeferredEffects`; the migrated services get a new optional `DeferredEffects` constructor argument (autowired; without it, effects are sent right away as before).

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
