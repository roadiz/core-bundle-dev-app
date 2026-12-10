# Building a back-office client

This page maps the screens of a back-office application built on the [API Bundle](./api-bundle.md) administration
surface (`/api/admin/*`) to the endpoints that serve them. For each screen, **Available** lists the endpoints you can
call today; **Planned** lists what is not available yet. Planned endpoints have no final path or contract: do not rely
on them before they are documented in the [endpoint reference](./api-bundle.md#endpoint-reference).

The administration surface is read-only for now: every screen can display data, no screen can save it yet.

## Connecting to one or several sites

A back-office application served from its own origin can connect to several Roadiz sites. Each site declares the
application:

| Need                                  | Available                                                                                                                                                  |
|---------------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------|
| Cross-origin calls                    | `roadiz_api.admin.cors_allow_origins`, see [Browser applications (CORS)](./api-bundle.md#cors)                                                             |
| Login (authorization code with PKCE)  | `/rz-admin/cli/authorize`, then `POST /api/cli/token/exchange`, with a declared redirect URI, see [Browser application login](./api-bundle.md#web-login) |
| Contract version, current user        | `GET /api/admin/me` (`apiVersion`, roles, chroot, current token)                                                                                          |
| Log out                               | `DELETE /api/admin/me/tokens/{id}` on the current token, see [Listing and revoking your tokens](./api-bundle.md#listing-and-revoking-your-tokens)          |

Check `apiVersion` for each site: sites may run different versions of the contract.

## Navigation and permissions

| Available                                                                                                   | Planned                                                                       |
|-------------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------------------|
| `GET /api/admin/me` (roles), `GET /api/admin/capabilities` (roles, `SEARCH`, `READ_AT_ROOT`, `CREATE_AT_ROOT`) | Registry of the listings the user may open, entities of third-party bundles included |

Hide what the user cannot do from [capabilities](./api-bundle.md#capabilities-and-versioning) rather than waiting for
a `403`.

## Node tree (explorer)

| Available                                                                                                                                                                          | Planned                                                                                    |
|------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------------------------------------------------------------------------|
| `GET /api/admin/tree`, `GET /api/admin/nodes/{id}/tree`, `GET /api/admin/nodes/{id}/children` (children count, proposed child types, paging), see [Node tree](./api-bundle.md#node-tree) | Create at a position, move, duplicate, delete; context menu actions                        |
| `GET /api/admin/nodes?path=` to select the node of a public URL                                                                                                                    | Ancestors of a node in its item (breadcrumb, selecting a block's page in the tree)         |

## Node list (table, filters, views)

| Available                                                                                                                                                              | Planned                                                                                                     |
|------------------------------------------------------------------------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------------------------------------------------|
| `GET /api/admin/nodes` with `nodeType[]`, `status[]`, `parent`, `tags[]`, `search`, dates, `order[…]`, see [Nodes](./api-bundle.md#nodes)                             | Value filters on any field of a node-type, server-side facets, "missing value" filters                      |
| `GET /api/admin/node_types`, `GET /api/admin/node_types/{name}` (fields, to build columns and filters)                                                                 | Saved views, personal or shared                                                                             |
|                                                                                                                                                                        | Bulk actions on selected items or on every item matching the filters, with a dry run                       |
|                                                                                                                                                                        | Where a node-type can be created (parents proposing it), container filter                                   |

## Node editor (inspector)

| Available                                                                                                                                       | Planned                                                                       |
|-------------------------------------------------------------------------------------------------------------------------------------------------|-------------------------------------------------------------------------------|
| `GET /api/admin/nodes/{id}` (settings and translated sources, relations included)                                                              | Create a node, edit its settings and translated content                       |
| `GET /api/admin/node_types/{name}` (fields with their group, `universal`, `required`, choices and proposed node-types)                                                                  | Status changes (publish, archive…), tags, attributes, realms, translation      |
| `GET /api/admin/node_types/{name}/fields/{field}/candidates`, see [Relation field candidates](./api-bundle.md#relation-field-candidates)          | Preview URL of a draft, preview of unsaved content                            |
| `GET /api/admin/capabilities?node={id}` (what the user may do on this node)                                                                     |                                                                               |
| `GET /api/admin/nodes/{id}/translation_diff`, see [Translation diff](./api-bundle.md#translation-diff)                                           |                                                                               |
| `GET /api/admin/nodes/{id}/usage`, see [Usage](./api-bundle.md#usage)                                                                           |                                                                               |
| `GET /api/admin/nodes/{id}/logs`, `GET /api/admin/nodes/{id}/versions`, `GET /api/admin/node_sources/{id}/versions[/{version}]`, see [History and versions](./api-bundle.md#history-and-versions) |                     |
| `GET /api/admin/nodes/{id}/export`, see [Node export](./api-bundle.md#node-export)                                                              |                                                                               |

## Documents (media library)

| Available                                                                                                                                                                               | Planned                                                                  |
|-----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------------------------------------------------------|
| `GET /api/admin/documents` with `search`, `mimeType`, `folder`, `private`, `orphan`, `duplicate`, `order[…]`; `GET /api/admin/documents/{id}`, see [Documents, folders and tags](./api-bundle.md#documents-folders-and-tags) | Upload, embed, file replacement, edit, delete                            |
| `GET /api/admin/folders`, `GET /api/admin/folders/{id}`, `GET /api/admin/folders/tree`, `GET /api/admin/folders/{id}/tree`, `GET /api/admin/folders/{id}/export`                                                          | Link documents to folders, in bulk                                       |
| `GET /api/admin/documents/{id}/usage`                                                                                                                                                   | Thumbnail URLs, preview of private documents, "without folder" filter    |
| `GET /api/admin/documents/{id}/logs`, `GET /api/admin/folders/{id}/logs`, `GET /api/admin/document_translations/{id}/versions[/{version}]`                                              |                                                                          |

## Tags

| Available                                                                                                                                         | Planned                                |
|---------------------------------------------------------------------------------------------------------------------------------------------------|----------------------------------------|
| `GET /api/admin/tags`, `GET /api/admin/tags/{id}`, `GET /api/admin/tags/tree`, `GET /api/admin/tags/{id}/tree`, `GET /api/admin/tags/{id}/export` | Create, edit, move, delete, bulk edits |
| `GET /api/admin/tags/{id}/usage` (tagged nodes)                                                                                                   | Tagging nodes from the tag screen      |
| `GET /api/admin/tags/{id}/logs`, `GET /api/admin/tag_translations/{id}/versions[/{version}]`                                                      |                                        |

## Custom forms

| Available                                                       | Planned                                                                                        |
|-----------------------------------------------------------------|------------------------------------------------------------------------------------------------|
| `GET /api/admin/custom_forms/{id}/usage` (nodes using the form) | Forms, fields and their translations; ordering; answers listing; CRM mapping of each field     |

## Users and groups

| Available                                                       | Planned                                                                      |
|-----------------------------------------------------------------|------------------------------------------------------------------------------|
| `GET /api/admin/me`, `GET /api/admin/me/tokens[/{id}]`, `DELETE /api/admin/me/tokens/{id}` | Users, groups, roles, chroot, two-factor reset, tokens of other users |

## Search and command palette

| Available                                                                                                   | Planned                                                                         |
|-------------------------------------------------------------------------------------------------------------|---------------------------------------------------------------------------------|
| `GET /api/admin/search?search=` (node-sources, documents, tags, extensible), see [Search](./api-bundle.md#search) | More searched content (users, forms, settings, third-party entities); list of what the user may create |

## Dashboard and site health

| Available                                                                                                     | Planned                            |
|---------------------------------------------------------------------------------------------------------------|------------------------------------|
| `GET /api/admin/stats`, see [Statistics](./api-bundle.md#statistics)                                          | Counts of every report in one call |
| `GET /api/admin/reports`, `GET /api/admin/reports/{key}` (missing translations, SEO metadata, broken links…), see [Reports](./api-bundle.md#reports) | Signals and inbox built on saved views |

## Activity

| Available                                                                                                      | Planned                                                    |
|----------------------------------------------------------------------------------------------------------------|------------------------------------------------------------|
| History of one node, document, folder, tag or translation (`…/{id}/logs`)                                      | Site-wide activity listing, filtered and grouped (day, user, type, action) |

## Languages and settings

| Available                                                                                                 | Planned                                     |
|-----------------------------------------------------------------------------------------------------------|---------------------------------------------|
| `GET /api/admin/translations`, `GET /api/admin/translations/{id}`, `GET /api/admin/translations/{id}/logs` | Edit languages, settings, cache operations  |

## Preferences

| Available | Planned                                                                                          |
|-----------|--------------------------------------------------------------------------------------------------|
| —         | Per-user preferences stored by the site (list or grid display per type, visible filters, theme) |

Until then, keep preferences on the client side.
