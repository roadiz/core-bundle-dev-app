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

## Deprecated

Deprecated forms keep working in 2.8 and are removed in 2.9 ([ADR 0002](docs/adr/0002-avoid-breaking-changes.md)).

- `@RoadizRozier/admin/base.html.twig` is a stub extending `@RoadizRozier/ui/layouts/admin.html.twig` and triggers a deprecation.
  It still renders the 2.7 `content_title`, `content_sub_title`, `content_count_filters`, `content_header_actions` and
  `content_header_nav` blocks in the new page header, unless the template overrides `header`; their 2.7 UIkit markup is no longer styled. Extend the new path and
  move those blocks to `header` (see the migration below). See [Templates moved to the role-based tree](#templates-moved-to-the-role-based-tree).
- `@RoadizRozier/admin/bulk_actions.html.twig` is a stub including `@RoadizRozier/ui/patterns/bulk_actions.html.twig` and
  triggers a deprecation: include the new path.
- `@RoadizRozier/includes/column_ordering.html.twig` is a stub calling the `column_ordering` macro of
  `@RoadizRozier/ui/components/rz_table.html.twig` and triggers a deprecation. Call the macro with the same keys, except
  `column_ordering_class`, now `class` (defaults to `rz-table__ordering-link`). A macro does not read the page context:
  pass `filters` explicitly.

```diff
-{% include '@RoadizRozier/includes/column_ordering.html.twig' with {
-    'field': 'title',
-    'label': 'article.title'|trans,
-} %}
+{% import '@RoadizRozier/ui/components/rz_table.html.twig' as rz_table %}
+{{ rz_table.column_ordering({
+    field: 'title',
+    label: 'article.title'|trans,
+    filters: filters,
+}) }}
```
- `@RoadizRozier/widgets/filtersBar.html.twig` is a stub rendering the `rz-filters-bar` markup and triggers a
  deprecation. Its `filter_content`, `filter_search_form` and `filter_pagination_form` blocks still work. Embed
  `@RoadizRozier/ui/components/rz_filters_bar.html.twig` instead: it renders its own search field and submit button,
  put extra filter fields in its `before_submit` block (see `templates/admin/article/list.html.twig` in the dev app).
- UIkit menu icons (`uk-icon-*`) in `roadiz_rozier.entries` and their `subentries` are rendered as a generic
  icon (`rz-icon-ri--layout-grid-line`) and trigger a deprecation. See [Rozier menu icons changed](#rozier-menu-icons-changed).
- `RZ\Roadiz\RozierBundle\Breadcrumbs\BreadcrumbsItem`: the `$home` and `$enabled` constructor arguments are
  ignored and trigger a deprecation; the trail no longer draws icons. Pass only `$label` and `$url`:

```diff
-new BreadcrumbsItem($label, $url, $node->isHome())
+new BreadcrumbsItem($label, $url)
```

## ⚠ Twig breaking changes

- Removed bulk confirmation templates (`bulk_base.html.twig`, `bulk_delete.html.twig`), use `ui/patterns/confirm_action.html.twig` instead
- Moved `widgets/tree/rz_tree_wrapper_auto.html.twig` to `ui/components/rz_tree.html.twig`; it now renders node, tag and folder trees alike
- Removed `widgets/rz_tree_wrapper.html.twig`, `widgets/nodeTree/rz_node_tree_wrapper.html.twig`, `widgets/tagTree/rz_tag_tree_wrapper.html.twig` and `widgets/folderTree/rz_folder_tree_wrapper.html.twig`, use `ui/components/rz_tree.html.twig` instead

### Templates moved to the role-based tree

Shared templates are now sorted by role: design system building blocks under `ui/` (`ui/layouts/`, `ui/patterns/`, `ui/components/` with one file per `rz-*` element, `ui/utils/`), form themes under `form/`, pages in their feature folder. `layout.html.twig`, `forms.html.twig` and `dashboard/index.html.twig` do not move. The rules are in `lib/Rozier/docs/templates.md`.

What may still break in a project, and how to check it:

- **Calls to a moved 2.7 template without a stub** (`include`, `embed`, `import`, `extends`) fail with a
  "template not found" error: use the new path from the table below.
- **Overrides of a moved template are silently ignored**, stub or not. Rozier now renders the new path, so a file
  left under `templates/bundles/RoadizRozierBundle/<old path>` is never loaded and its customisation disappears
  without any error. Move every override to the new path (for example `admin/base.html.twig` →
  `ui/layouts/admin.html.twig`), then compare it with the new template: overriding a template other than
  `layout.html.twig`, `forms.html.twig` and `dashboard/index.html.twig` is not a supported mechanism, and its
  content may have changed.
- **Projects following the unreleased 2.8 development branch**: every template path added since 2.7.54 moved too
  (`macros/rz_*`, `includes/rz_*`, `widgets/rz_*`, `layouts/`, `patterns/`, `components/` → `ui/…`), without a stub.

To find what to update, list the Rozier paths your project uses and the overrides it ships:

```shell
grep -rhoE "@!?RoadizRozier/[A-Za-z0-9_./-]+\.html\.twig" templates src config | sort -u
find templates/bundles/RoadizRozierBundle -name '*.twig'
```

Each path must exist under `vendor/roadiz/rozier-bundle/templates/`; a deprecated stub still resolves but triggers
a deprecation, visible in the Symfony profiler and logs.

These 2.7 templates were internal: they move without a stub. Update every `include`, `embed`, `import`, `extends` and every override under `templates/bundles/RoadizRozierBundle/`:

| Old path | New path |
|----------|----------|
| `base.html.twig` | `ui/layouts/base.html.twig` |
| `login/base.html.twig` | `ui/layouts/login.html.twig` |
| `admin/meta-icon.html.twig` | `ui/layouts/meta_icon.html.twig` |
| `simple.html.twig` | `ui/layouts/simple.html.twig` |
| `dashboard/navBar.html.twig` | `ui/patterns/dashboard_nav.html.twig` |
| `widgets/drawer.html.twig` | `ui/components/rz_drawer.html.twig` |
| `widgets/documentAlignment.html.twig` | `form/document_alignment.html.twig` |
| `horizontalForms.html.twig` | `form/horizontal_forms.html.twig` |
| `includes/translateAssistantUsage.html.twig` | `ui/patterns/translate_assistant_usage.html.twig` |
| `includes/messages.html.twig` | `ui/patterns/messages.html.twig` |
| `admin/webhooks/*.html.twig` | `webhooks/*.html.twig` |

Removed 2.7 templates, unused by the backoffice: `admin/blocks/adminImage.html.twig`, `admin/blocks/loginImage.html.twig`, `custom-form-fields/ajaxEditBase.html.twig`, `documents/backLink.html.twig`, `documents/itemPerPage.html.twig`, `login/check.html.twig`, `nodes/widgets/node-header.html.twig`, `tags/navBack.html.twig`, `widgets/backlink.html.twig`, `widgets/itemPerPage.html.twig`, `widgets/versionItem.html.twig`.

For Twig templates using `@RoadizRozier/admin/base.html.twig` (now `@RoadizRozier/ui/layouts/admin.html.twig`) as parent template, before 2.9 make sure to update
- `content_title`
- `content_sub_title`
- `content_count_filters`
- `content_header_nav`
- `content_header_actions`

blocks to use new `header` block instead.

Example:
```twig
{%- block header -%}
    {% include '@RoadizRozier/ui/patterns/page_header.html.twig' with {
        title: 'my_entities'|trans,
        filters: filters,
        buttons: [
            {
                label: 'add.entity'|trans,
                attributes: { href: path('my_entity_add') },
                iconClass: 'rz-icon-ri--add-line',
            }
        ]
    } only %}
{%- endblock -%}
```

You need to update your `content_filters` block to use new `ui/components/rz_filters_bar.html.twig` inside this block.

Example:
```twig
{% embed "@RoadizRozier/ui/components/rz_filters_bar.html.twig" with {
    filters: filters,
    displaySelectAllButton: true,
} only %}{% endembed %}
```

## Rozier menu icons changed

All backoffice menu icon classes now use the new UI icon set.
If your project declares menu entries in `config/packages/roadiz_rozier.yaml` with old `uk-icon-*` classes, they are
deprecated: 2.8 renders them as a generic icon and 2.9 rejects them.

Update your menu entries to use `rz-icon-ri--<name>` classes (or `rz-icon-rz--<name>` for Roadiz-specific icons).
Icon names are based on Remix Icon names: https://remixicon.com/

Example migration:

```diff
 # config/packages/roadiz_rozier.yaml
 roadiz_rozier:
     entries:
         dashboard:
-            icon: uk-icon-rz-dashboard
+            icon: rz-icon-ri--dashboard-line
         nodes:
-            icon: uk-icon-rz-global-nodes
+            icon: rz-icon-ri--command-line
             subentries:
                 all_nodes:
-                    icon: uk-icon-rz-all-nodes
+                    icon: rz-icon-rz--status-container-line
                 draft_nodes:
-                    icon: uk-icon-rz-draft-nodes
+                    icon: rz-icon-rz--status-draft-line
```

## ⚠ Doctrine ORM 3 upgrade

Roadiz 2.8 upgrades to **Doctrine ORM 3.6**, **Doctrine DBAL 4.4**, and **Doctrine Persistence 4.2**. This is a major dependency change that requires updates in your project code.

### Updated packages

| Package | Old version | New version |
|---------|------------|-------------|
| `doctrine/orm` | `~2.20.0` | `^3.6` |
| `doctrine/dbal` | `^3.10` | `^4.4` |
| `doctrine/persistence` | `^3.4` | `^4.2` |
| `doctrine/doctrine-bundle` | `^2.8` | `^2.19` |
| `doctrine/doctrine-fixtures-bundle` | `^3.6` | `^4.3` |
| `scienta/doctrine-json-functions` | `^4.2` | `^6.0` |

Update your `composer.json` accordingly:

```diff
 "require": {
-    "doctrine/doctrine-bundle": "^2.8.1",
-    "doctrine/orm": "~2.20.0",
-    "scienta/doctrine-json-functions": "^4.2",
+    "doctrine/doctrine-bundle": "^2.19",
+    "doctrine/orm": "^3.6",
+    "scienta/doctrine-json-functions": "^6.0",
 },
 "require-dev": {
-    "doctrine/doctrine-fixtures-bundle": "^3.6",
+    "doctrine/doctrine-fixtures-bundle": "^4.3",
 }
```

### Doctrine configuration changes

Remove `enable_lazy_ghost_objects` from your `config/packages/doctrine.yaml` (always-on in ORM 3):

```diff
 doctrine:
     orm:
         auto_generate_proxy_classes: true
-        enable_lazy_ghost_objects: true
```

Register the backward-compatible `array` Doctrine DBAL type. The built-in `array` type was removed in DBAL 4, but `gedmo/doctrine-extensions` `AbstractLogEntry` still references it. Roadiz now ships a replacement type that extends `JsonType` (always writes JSON, reads both JSON and legacy PHP-serialized data):

```diff
 doctrine:
     dbal:
         url: '%env(resolve:DATABASE_URL)%'
+        types:
+            array:
+                class: RZ\Roadiz\CoreBundle\Doctrine\DBAL\Types\ArrayType
```

### Code changes required in your project

**1. Replace `$this->_em` with `$this->getEntityManager()` in custom repositories**

The protected `$_em` property is no longer accessible on `ServiceEntityRepository`. Use `$this->getEntityManager()` instead.

```diff
-$query = $this->_em->createQuery('...');
+$query = $this->getEntityManager()->createQuery('...');
```

**2. Remove `cascade: ['merge']` and `cascade: ['all']` from entity mappings**

The `merge` cascade operation is removed in ORM 3. Replace:
- `cascade: ['persist', 'merge']` with `cascade: ['persist']`
- `cascade: ['all']` with explicit cascades: `cascade: ['persist', 'remove']` (or just `cascade: ['persist']` for ManyToOne)

**3. Replace `ClassMetadataInfo` with `ClassMetadata`**

`Doctrine\ORM\Mapping\ClassMetadataInfo` is removed. Use `Doctrine\ORM\Mapping\ClassMetadata` instead.

**4. Replace `EntityManager::detach()` calls**

`EntityManager::detach()` is removed in ORM 3. Use `$em->clear()` for batch processing memory management, or extract entity data into plain arrays before removal.

**5. Remove `JoinTable` from inverse ManyToMany sides**

ORM 3 rejects `#[ORM\JoinTable]` on the inverse side (`mappedBy`) of a ManyToMany relationship. Only the owning side (`inversedBy`) should define the join table.

**6. Replace `setParameters(array)` with individual `setParameter()` calls**

`QueryBuilder::setParameters()` no longer accepts plain arrays. Use chained `setParameter()` calls instead:

```diff
-$qb->setParameters([
-    'foo' => $foo,
-    'bar' => $bar,
-]);
+$qb->setParameter('foo', $foo)
+   ->setParameter('bar', $bar);
```

**7. Replace `setFirstResult(null)` with `setFirstResult(0)`**

`Query::setFirstResult()` no longer accepts `null`.

**8. Remove legacy Doctrine Cache API usage**

`Configuration::getResultCacheImpl()` and `Doctrine\Common\Cache\CacheProvider` are removed. Use `Configuration::getResultCache()` (PSR-6) instead:

```diff
-use Doctrine\Common\Cache\CacheProvider;
-if ($configuration->getResultCacheImpl() instanceof CacheProvider) {
-    $configuration->getResultCacheImpl()->deleteAll();
-}
+$resultCache = $configuration->getResultCache();
+$resultCache?->clear();
```

**9. Remove `@throws` annotations for `ORMException` and `OptimisticLockException`**

These classes are no longer `Throwable` in ORM 3. Remove any `@throws` PHPDoc annotations referencing them.

## ⚠ Rozier session and health check dialogs

The session expiration and health check warning modals no longer use Vue: they are plain
`<dialog is="rz-dialog">` elements rendered in `@RoadizRozier/ui/layouts/base.html.twig` by the new
`@RoadizRozier/ui/components/rz_dialog.html.twig` component and opened by `LoginCheckService`. The session expired dialog no longer shows the splash screen image.

Removed from the Rozier front-end:

- `app/components/WarningModal.vue` and `app/containers/ModalContainer.vue`, the `<modal-container>`
  element in `ui/layouts/base.html.twig`, and the `vue-js-modal` dependency
- `app/api/SplashScreenApi.js` and its `getImage()` function
- `connected` and `healthChecked` Vuex state, and the `LOGIN_CHECK_*` / `HEALTH_CHECK_*` mutation types
- `sessionExpireTitle`, `sessionExpireContent`, `healthCheckedFailedTitle` and
  `healthCheckedFailedContent` from `window.RozierConfig.messages`

Overriding those messages from JavaScript no longer has any effect. Override the
`session.expire.title`, `session.expire.content`, `health_check.failed.title` and
`health_check.failed.content` translation keys in your project catalogue instead, or override
`templates/bundles/RoadizRozierBundle/ui/components/rz_dialog.html.twig` to change the markup.

## ⚠ Rozier dead Vue containers and components removed

These Vue files were no longer rendered by any Rozier template since the new UI (the drawer widget
now renders `<rz-drawer>`), and are removed:

- `app/containers/DrawerContainer.vue` (`<drawer-container>`), `app/containers/NodeTypesDrawerContainer.vue`
  and `app/containers/TagsEditorContainer.vue` (`<tags-editor-container>`)
- `app/components/RzButton.vue`, `app/components/RzTextarea.vue` and `app/components/CodeMirror.vue`
- the `vue-multiselect` dependency

If a project template still renders `<drawer-container data-vuejs>` (copied from the v2.7
`widgets/drawer.html.twig`) or `<tags-editor-container>`, it renders nothing anymore: migrate it to
`<rz-drawer>`, as `@RoadizRozier/ui/components/rz_drawer.html.twig` does.

## ⚠ Rozier image editor no longer uses Vue

`@RoadizRozier/documents/adjust.html.twig` now renders `<rz-image-editor>` instead of
`<blanchette-editor-container data-vuejs>`. A project overriding this template must copy the new markup.

Removed from the Rozier front-end:

- `app/containers/BlanchetteEditorContainer.vue` and `app/components/BlanchetteToolbar.vue`
- the `blanchetteEditor` Vuex module and the `BLANCHETTE_EDITOR_*` mutation types
- the `vue-cropperjs` dependency

Editor labels are no longer read from `window.RozierConfig.messages.blanchetteEditor`: override the
`blanchetteEditor.*` translation keys instead.

Edited JPEG and WebP images are now saved in their own format; they were converted to PNG and
renamed to `.png`.

## ⚠ Rozier document preview no longer uses Vue

`@RoadizRozier/ui/layouts/base.html.twig` now renders `<rz-document-preview>` (through
`@RoadizRozier/ui/components/rz_document_preview.html.twig`) instead of `<document-preview-container>`
(inside `#vue-containers`). A project overriding this layout must call that component instead. To open the preview, dispatch a `show-preview` event on `document` with the document in
`detail.document`, as the drawer items do.

Removed from the Rozier front-end:

- `app/containers/DocumentPreviewContainer.vue` (`<document-preview-container>`)
- the `documentPreview` Vuex module, the `DOCUMENT_PREVIEW_*` and `KEYBOARD_EVENT_SPACE` mutation types

## ⚠ Rozier explorer no longer uses Vue

`@RoadizRozier/ui/layouts/base.html.twig` now renders `<rz-explorer>` (through
`@RoadizRozier/ui/components/rz_explorer.html.twig`) instead of `<explorer-container>` and
`<filter-explorer-container>`, and the `#vue-containers` wrapper is gone. Its `permanentComponents` block
no longer renders `<overlay data-vuejs>` and is empty. A project overriding this layout must call the
component instead and drop these tags, which render nothing anymore. The `show-explorer` and
`add-drawer-item` events keep their payloads.

Removed from the Rozier front-end:

- `app/containers/ExplorerContainer.vue`, `FilterExplorerContainer.vue` and `TagCreatorContainer.vue`
- `app/components/AjaxLink.vue`, `DrawerItem.vue`, `DocumentPreviewListItem.vue`, `FilterExplorerItem.vue`,
  `JoinPreviewItem.vue`, `Overlay.vue` and `TagCreatorItem.vue`
- `app/factories/EntityAwareFactory.js`, `app/filters/` and `app/directives/`
- the `explorer`, `filterExplorer`, `tags` and `drawers` Vuex modules, `app/types/mutationTypes.js` and
  `app/services/KeyboardEventService.js`
- the `vuedraggable` and `vue2-dropzone` dependencies

## ⚠ Rozier no longer ships Vue

Vue and Vuex are no longer loaded in the backoffice. Elements marked with `data-vuejs`, inside
`#rz-page` or in a collection form row, are no longer mounted as Vue roots: migrate them to custom
elements.

Removed from the Rozier front-end:

- `app/App.js` and `window.Rozier.vueApp` (with its `buildComponent()` method and
  `mainContentComponents` list)
- the Vuex store (`app/store/`) and its `translations` state
- the `vue`, `vuex` and `@vitejs/plugin-vue2` dependencies, and the `vue` chunk in the Vite build

## ⚠ Rozier no longer ships jQuery or UIkit

jQuery, jQuery UI and UIkit 2 are no longer loaded in the backoffice. If an overridden template or a
custom script relies on one of them, migrate it to a custom element and the `rz-*` components:

- `window.jQuery`, `window.$` and `window.UIkit` are no longer defined; the `jquery`, `jquery-ui`,
  `uikit` and `symfony-collection` dependencies, `app/jquery-bootstrap.js`, the inlined UIkit
  component styles of `vendor.less` and the `jquery` chunk of the Vite build are removed
- Rozier templates no longer render `uk-*` classes (`uk-icon-*` font icons, `uk-button`, `uk-alert`,
  `uk-badge`, `uk-thumbnail`, `uk-form*`, `uk-visible-*` / `uk-hidden-*`, `uk-text-*`, `uk-panel*`,
  `uk-navbar*`…): they render `rz-*` components and `rz-icon-ri--*` icons instead. Table cells hidden
  below large screens use `rz-table__cell--from-lg`
- the filters bar search input id is `rz-filters-bar-search` (was `uk-form-filter-input-search`)
- the unused `admin-menu-nav` custom element is removed
- `data-uk-margin` and `data-uk-observe` are no longer handled
- `data-uk-tooltip` does nothing: keep a `title`, or wrap the element in `<rz-tooltip>`
- `data-uk-alert` and its `.uk-alert-close` link no longer dismiss the alert. Login and version
  alerts render `rz-message` (new `success` color) instead of `uk-alert`, and the session flash
  messages (`ui/patterns/messages.html.twig`) moved from `ui/layouts/simple.html.twig` into the
  login card of `ui/layouts/login.html.twig`
- `data-uk-switcher` / `show.uk.switcher` and `data-uk-sortable` are no longer handled
- the UIkit `sortable` and `tooltip` components, jQuery UI (and its autocomplete widget), and the
  `jquery.tag-editor` and `jquery.caret` plugins are no longer imported
- `Lazyload.initCollectionsForms()` (jQuery `symfony-collection`) is removed: collection fields are
  rendered by `rz-repeatable`

## ⚠ Rozier code editors are a custom element

The JSON, CSS and YAML form widgets (`json_widget`, `css_widget` and `yaml_widget` of
`forms.html.twig`) render the `ui/components/rz_code_editor.html.twig` component, an
`rz-code-editor` element wrapping the textarea:

- `window.CodeMirror` is no longer defined: CodeMirror is loaded by `rz-code-editor` only
- `data-rz-jsoneditor`, `data-rz-csseditor` and `data-rz-yamleditor` are no longer handled. A form
  theme overriding one of these blocks calls `rz_code_editor.root({ mode: 'json', value: value,
  attributes: {…} })` instead

## ⚠ Rozier login background image removed

The login pages no longer show a background image (the redesigned login card has its own
background):

- the `login_image` setting is no longer read nor created by the settings fixtures; you can delete it
  from your settings
- the `loginImagePage` route (`/css/login/image`) and `LoginImageController` are removed, as well as
  `window.RozierConfig.routes.splashRequest`
- `ui/layouts/simple.html.twig` no longer renders the `#main-container`, `#splash-container` and
  `#main_content` wrappers, nor loads the `simple` Vite entry (removed)

## New admin templates

New reusable templates for building back-office pages:
- `ui/patterns/page_header.html.twig` - Page header with title, breadcrumb, buttons
- `ui/patterns/confirm_action.html.twig` - Generic confirmation page
- `ui/components/rz_breadcrumb.html.twig` - Breadcrumb trail. Fed by a `breadcrumb` variable
  `{ parents, current }`, rendered automatically by `ui/patterns/page_header.html.twig` as soon as that
  variable is in context. Ancestors are either `{label, url}` hashes or entities resolved by a
  `BreadcrumbsItemFactory`; past three of them the middle ones fold into a popover.
- `breadcrumb_root('<section>')` Twig function, backed by the `BreadcrumbRoots` service - the single
  table of back-office section roots. A page never declares the root of its own section: the section
  head does, and detects on its own whether the page *is* that root. Use the function only outside a
  section head. Its companion `breadcrumb_trail('<section>', item)` returns the whole path down to a
  tree entity — root, ancestors, then the item — which confirmation pages show above their own title.
  It covers the sections Rozier ships; a project's own section writes its root inline. See
  `docs/developer/contributing/contributing.md` and `docs/extensions/custom_backoffice_entry.md`.
- `ui/components/rz_filters_bar.html.twig` - Filter bar widget
- `ui/components/rz_bulk_actions.html.twig` - Bulk actions widget
- New macros: `rz_button`, `rz_badge`, `rz_actions_menu`, `rz_card`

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
- `NodesSources` now ships a **built-in `unpublishedAt`** date-time field and `unpublishedAt` becomes a **reserved node-type field name**. Projects that already declared an `unpublished_at` (as a custom node-type field, or as a project-level column) must migrate — see [Built-in `unpublishedAt` scheduled expiration field](#built-in-unpublishedat-scheduled-expiration-field).
- `NodeTypeInterface` gained an `isUnpublishable(): bool` method. Any custom implementation must add it.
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
- Nodes/NodesSources gated by a DENY-behaviour `Realm` are now excluded from every API collection and item read path (`GET /api/nodes`, `/api/nodes_sources`, `/api/pages/{id}`, `/api/articles`, etc.), not just `GET /api/web_response_by_path` — closes a gap where a realm-protected page's raw NodesSources data was still readable directly. Search results follow the same rules since 2.7.64 (see [Search and realms](#search-and-realms-since-2764)).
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
- Chroot-ed users can now edit their chroot content: `NodeVoter::EDIT_CONTENT` grants access to the user chroot itself, no more need for a neutral parent node. Review your own `EDIT_CONTENT` checks (controllers, templates, API operations): use the new `NodeVoter::EDIT_BASE_CONTENT` attribute for actions that must exclude the user chroot. `EDIT_BASE_CONTENT` locks node-source title, publication dates and URL aliases (SEO page), and the new `NodeVoter::TRANSLATE` attribute prevents creating new translations. `review`, `reject` and `unarchive` node workflow transitions now require `EDIT_STATUS`.

## Long-running workers (since 2.7.62)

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

## Search and realms (since 2.7.64)

- Solr node-source searches (`GET /api/search` and any project code using `NodeSourceSearchHandler`) now follow realm
  rules like API collections: node-sources gated by a DENY realm the current user is not granted, and blocks of nodes
  gated by such a HIDE_BLOCKS realm, are excluded from results, counts and facets. Back-office users are not filtered.
- **Run `bin/console solr:reindex` after upgrading**: until then, results are still filtered, but counts and facets
  may include documents indexed before the upgrade.
- `GlobalNodeSourceSearchHandler` now leaves out node-sources gated by a realm the current user is not granted, also
  without Solr. It takes a new optional `NodesSourcesRepository` constructor argument (autowired).

## Search indexing and realms (since 2.7.65)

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

## Realms (since 2.7.66)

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
- A stored realm password hash is no longer accepted as the password itself; legacy plaintext passwords are still
  compared in constant time.
- **Generated node-source entities no longer get API filters** (search, order, range, date, boolean, exists, and the
  exact search of many-to-one and many-to-many fields) on fields excluded from serialization or serialized in none of
  `nodes_sources`, `nodes_sources_<field group>`, `nodes_sources_base` or `nodes_sources_default`. **Run
  `bin/console generate:nsentities`**, review and commit the generated classes, then clear the cache. Minor BC break:
  a public field serialized only in a custom group (e.g. `[event_list]`) loses its filters, and its query parameters
  are then silently ignored (unfiltered collection). To keep them, add `nodes_sources_base` to the field
  serialization groups (node-type YAML files) and regenerate the entities.
- New autowired constructor arguments: `NodesSourcesBreadcrumbsFactory`, `AttributeValueRealmExtension`,
  `AttributesExtension`, `RealmCacheInvalidationSubscriber`, `ApplyRealmNodeInheritanceMessageHandler` and
  `CleanRealmNodeInheritanceMessageHandler`; update any manual service definition. `NodesSourcesRepository::filterByDeniedRealms()`
  is now public. Queued `CleanRealmNodeInheritanceMessage` messages are still handled.

## Documents and custom forms (since 2.7.67)

- **Replacing a document file refreshes its metadata.** Size, duration, average colour and file hash are reset and
  computed again from the new file, and the raw document of the previous file is deleted. During the request, the image
  size is only read from the file header, when its orientation is certain; `DocumentSizeMessageHandler` now always
  computes the size of local images again, even when one is set (except embeds, which keep the size given by their
  platform). Documents replaced before this version may keep a wrong size: run `bin/console documents:size` to fix them.
- `RZ\Roadiz\CoreBundle\Document\DocumentFactory` takes an optional `int $maxPixelSize` constructor argument, bound
  to `%rz_intervention_request.max_pixel_size%`: code building it by hand keeps working without it.
- **A custom-form field keeps its technical name once saved.** Renaming its label no longer renames it, so answers,
  exports and webhook mappings keep pointing at it; call `setName()` to rename it explicitly. Two fields of a form can
  no longer share a name. A new field is placed after the last one, and deleting a field removes its key from the
  webhook field mapping.

## Accounts, publication dates and access (since 2.7.71)

No configuration is required.

- **Own account.** Changing its own email or username in the back-office asks for the current password, as changing the
  password does. After 5 attempts in 15 minutes for a user, the form refuses any password; the right one resets the
  count. Declare a `current_password` limiter in `framework.rate_limiter` to change this default. An account without
  password (SSO, login link) needs a login less than 5 minutes old instead, and can now set a password this way. A
  project form type extending `UserType` with its own constructor should give the new optional `OwnCredentialsChecker`
  argument to its parent, else attempts are neither limited nor logged.
- **Same password.** Giving a password equal to the stored one is now a change like any other: new hash,
  `UserPasswordChangedEvent`, email to the user, session of the user closed elsewhere.
- **Impersonation.** `switch_user` answers `403` when the target holds a role, or a node scope, the current user does not
  (`UserVoter::IMPERSONATE`, voted on every firewall). Superadmins are not concerned. If other users impersonate website
  accounts, give them the roles of these accounts (e.g. `ROLE_PUBLIC_USER`, `ROLE_EMAIL_VALIDATED`), directly or in your
  role hierarchy. In an override of `users/user_row.html.twig`, vote `USER_IMPERSONATE` before showing the link.
- **Group import.** `install`, `app:install` and any call to `GroupsImporter::import()` no longer give `ROLE_SUPERADMIN`
  to an existing group having members who are not superadmins: they show or log a warning and import its other roles. The
  back-office import by a superadmin is unchanged.
- **`openid_default_roles` setting.** Only superadmins create, edit, rename, delete or import it; `ROLE_ACCESS_SETTINGS`
  still reads it. A settings file holding it is refused as a whole to other users.
- **Redirections from the SEO page of a node.** Without `ROLE_ACCESS_REDIRECTIONS`, a redirection cannot take the path of
  a published page the user may not edit.
- **Custom form attachments.** Adjusting an attached image keeps no copy of the previous file, and deleting an attachment
  deletes its thumbnails.
- **Publication dates in the API.** `/api/web_response_by_path` answers `404` for a redirection to a node-source which
  its own path would not serve (scheduled, unavailable translation, not reachable) and for redirections forming a cycle.
  `/api/attribute_values`, and `/api/tags` filtered by nodes, ignore nodes without any node-source already published; a
  tag is only found by a node filter if that very node is published. The same applies outside the chroot of a chrooted
  user in preview.
## Files, webhooks and workers (since 2.7.71)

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

- Images over `roadiz_core.medias.max_decoded_pixels` (64 megapixels by default, all frames included), or with unknown
  dimensions, are stored but no longer decoded: no average color nor downscaled version, and no size except for
  animations. Raise it if your editors upload larger images
  ([details](https://docs.roadiz.io/developer/first-steps/manual_config.html#largest-decoded-image)). Use
  `StoredImageReader::read()` rather than `ImageManager::read()` to decode a stored file in your own code.
- Files with a `.svgz`, `.rss`, `.atom`, `.xspf`, `.xsl`, `.xslt`, `.xul`, `.xbl` or `.htc` extension can no longer be
  uploaded nor replace a file. Stored ones are still served. Other XML files (`.xml`, `.kml`, `.gpx`…) are accepted.
- An SVG image is recognized by its content, whatever its name and declared type: it is always sanitized, and stored
  with the `image/svg+xml` type. One that cannot be sanitized is refused with a `DocumentTypeNotAllowedException` (still
  a `RuntimeException`), before the previous file is deleted.
- `DocumentArchiver::archive()` returns the path of a unique temporary file, without `.zip` extension: name the download
  yourself, as `archiveAndServe()` does, and delete the file.
- Custom-form webhooks: the back-office no longer displays the authorization header of the generic HTTP provider. An
  empty field keeps it, a checkbox removes it, and it is forgotten when the provider or the URL changes, unless it is
  given again. Flag a credential of your own `getConfigSchema()` with `'secret' => true` to get the same behaviour.
- `CustomFormWebhookMessage` no longer carries the field mapping nor the extra configuration: the handler reads them
  from the custom form, and sends nothing when its webhook has been disabled since. Messages already queued are handled
  as before, and the constructor still accepts both arguments.
- Failed webhooks and HTTP request messages are logged, and kept by the failure transport, with their host, status code
  and exception class only: no URL, no error message.
- In a long-running worker, document factories (file and folder), `TranslationViewer`, `NodeSourceApi`, the random
  picture finder, OpenID keys and pending version entries are reset between requests. Set the file and the folder of a
  document factory in the same request as the document creation. A subclass of one of these classes that declares its own
  `reset()` must keep `public function reset(): void` and call `parent::reset()`.
## Documents and workers (since 2.7.72)

What to do:

- Configure a Messenger `failure_transport`: a document message that ends its worker twice (memory exhausted, killed
  container) is now given up instead of blocking the queue. Without this transport, the message is lost.
- Keep the `cache.app` pool in a storage that outlives the worker, e.g. Redis: these attempts are counted there.
- Leave the container of your workers at least 512 MB above their `memory_limit`, or lower
  `roadiz_core.medias.max_decoded_pixels`
  ([details](https://docs.roadiz.io/developer/first-steps/manual_config.html#largest-decoded-image)).
- Universal documents could be added to those of a translation instead of replacing them. Existing duplicates are not
  removed: look for several rows with the same `ns_id`, `document_id` and `field_name` in `nodes_sources_documents`. An
  editor may also have attached a document twice on purpose.

What changes:

- Progressive JPEG images count for up to 2.5 times their pixels in `max_decoded_pixels`, as decoding them takes more
  memory. A JPEG over the limit keeps the size of its header.

## Back-office messages and tooltips (since 2.7.70)

- Tooltips (`data-uk-tooltip`) and notifications (`UIkit.notify`, flash messages) of the back-office show **plain text**. HTML your project puts on purpose in a `title`, a translation or a flash message is shown as text: remove it.
- The `dashboard_iframe` setting only outputs its `<iframe>` elements, with an http(s) or local URL and presentation attributes: any other markup around them is dropped.
- If your project overrides `base.html.twig`, `dashboard/index.html.twig` or `widgets/drawer.html.twig` of RoadizRozierBundle, report their changes: labels of `RozierConfig` use `escape('js')`.
- Publish the back-office assets again (`bin/console assets:install`) and clear the caches of your browsers and proxies if they ignore file names.

## New custom-form webhook system

- When a CustomForm is submitted, Roadiz can now dispatch the submission to external systems (CRMs or any HTTP endpoint) automatically.
- Webhooks are async: submissions emit a CustomFormAnswerSubmittedEvent, which queues a CustomFormWebhookMessage and processes it via Symfony Messenger.
- Built-in providers include Brevo, Mailchimp, HubSpot, Zoho CRM, and a generic HTTP option; you can also plug in custom providers.
- Field mapping and provider settings are configured per form in the admin UI; this controls how form fields map to provider-specific fields.
- The system is idempotent per CustomFormAnswer ID and uses Messenger retry policies on failure

## Built-in `unpublishedAt` scheduled expiration field

`NodesSources` now provides a built-in, nullable `unpublishedAt` date-time column (`nodes_sources.unpublished_at`),
symmetrical to `publishedAt`. It lets editors schedule content **expiration**: a node-source is publicly
visible only when

```
node.status = PUBLISHED
AND publishedAt <= now
AND (unpublishedAt IS NULL OR unpublishedAt > now)
```

Enable it per node-type with the new `unpublishable: true` option (mirroring `publishable`). `unpublishedAt`
defaults to `null` (*never expires*), so enabling it is backward-compatible for existing content.

A core bundle migration adds the column and its indexes. It is **guarded**: if `nodes_sources.unpublished_at`
already exists it is a no-op, so it will not clash with a column you added yourself.

### If your project already has an `unpublished_at`

`unpublishedAt` is now a reserved name and a built-in property, so an existing project-level `unpublished_at`
**will collide** (a custom node-type field named `unpublished_at` would generate a duplicate `$unpublishedAt`
property on the generated entity). You must remove the legacy definition and reconcile the schema:

1. **Remove the custom field from your node-type(s).** Delete the `unpublished_at` field from every
   `config/node_types/*.yaml` (or from the node-type definition in database), then regenerate entities:

   ```bash
   bin/console app:node-types:regenerate   # or your project's node-type sync/update command
   ```

2. **Add a project migration** (`bin/console make:migration`, then adjust it) to preserve legacy data and
   drop the legacy schema. Adapt the table name(s) to your node-type(s):

   ```php
   public function up(Schema $schema): void
   {
       // Copy legacy per-node-type values up into the built-in column, then drop the custom column.
       if ($schema->hasTable('ns_article') && $schema->getTable('ns_article')->hasColumn('unpublished_at')) {
           $this->addSql('UPDATE nodes_sources ns INNER JOIN ns_article a ON a.id = ns.id SET ns.unpublished_at = a.unpublished_at WHERE a.unpublished_at IS NOT NULL');
           $this->addSql('ALTER TABLE ns_article DROP unpublished_at');
       }

       // If you previously added a project-level column/index on nodes_sources, drop the redundant index
       // so it does not conflict with the built-in one created by the core bundle migration.
       if ($schema->getTable('nodes_sources')->hasIndex('nsapp_unpublished_at')) {
           $this->addSql('DROP INDEX nsapp_unpublished_at ON nodes_sources');
       }
   }
   ```

3. **Run the migrations** and verify the schema is in sync:

   ```bash
   bin/console doctrine:migrations:migrate
   bin/console doctrine:schema:validate
   ```

If you implement `NodeTypeInterface` yourself, also add the new `isUnpublishable(): bool` method.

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
