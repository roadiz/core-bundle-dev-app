# Upgrade to 2.3

## Back-office messages, tooltips and settings (since 2.3.62)

- Tooltips (`data-uk-tooltip`) and notifications (`UIkit.notify`, flash messages) of the back-office show **plain text**. HTML your project puts on purpose in a `title`, a translation or a flash message is shown as text: remove it.
- The `dashboard_iframe` setting only outputs its `<iframe>` elements, with an http(s) or local URL and presentation attributes: scripts and any markup around them are dropped.
- `main_color` must be a CSS color without `/`, and `maps_default_location` strict JSON (`{"lat": 45.7, "lng": 4.8, "zoom": 7}`): another value is ignored.
- If your project overrides `base.html.twig`, `dashboard/index.html.twig`, `widgets/drawer.html.twig` or the `partials/*-inject.html.twig` of Rozier, report their changes: the JavaScript bundles have new names.
- Publish the Rozier assets again and clear the Twig cache.

## Realms (since 2.3.61)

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
  descendants) do not reindex their node-sources, so documents of newly protected node-sources keep their full text
  until reindexed.
- `NodesSourcesRepository::findBy()`, `findOneBy()` and `countBy()`, node-source references and every other
  node-source read path now leave out node-sources gated by a `deny` realm the current user is not granted, and blocks
  of nodes gated by such a `hide_blocks` realm, as API collections do. They are not filtered for back-office users,
  for repositories displaying all node statuses, nor outside of an HTTP request (console commands, Messenger workers).
  Use `findOneByIgnoringRealms()` to resolve a node-source whatever its realms, e.g. to answer with a realm challenge
  (401) instead of a 404. `getContextualQuery()` keeps its signature.
- Realms also apply to breadcrumbs (`NodesSourcesBreadcrumbsFactory`, web responses), the Twig `|parent` filter, tree
  walkers (blocks, menus, `children_count`), attribute values (`/api/attribute_values`, `node_source_attributes()` and
  the `attributes` filters), and nested node-sources, which no longer inherit the realm serialization groups of their
  parent. Unpublished parents are still returned, as before.
- Preview JWTs (`createPreviewJwt()`) carry a `preview` claim: they never lift realms in repository reads, even with
  the back-office roles of the user who created them. Preview JWTs issued before the upgrade have no such claim and
  keep the back-office exemption until they expire (`lexik_jwt_authentication.token_ttl`, 1 hour by default); rotate
  the JWT key pair to revoke them at once (this revokes every JWT).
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
  `CleanRealmNodeInheritanceMessageHandler`; update any manual service definition. `NodesSourcesRepository` gets a
  `setRequestStack()` setter (autowired with `#[Required]`). Queued `CleanRealmNodeInheritanceMessage` messages are
  still handled.

