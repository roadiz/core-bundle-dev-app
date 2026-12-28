# Building a back-office client

This page is a guide for developers building a back-office application (for example a single-page application served
from its own origin) on the [API Bundle](./api-bundle.md) administration surface, `/api/admin/*`. It covers what the
client must handle; every endpoint, field and status code is detailed in the
[endpoint reference](./api-bundle.md#endpoint-reference).

It describes contract version **`0.37.0`**. Sites may run different versions: read `apiVersion` from
`GET /api/admin/me` or `GET /api/admin/capabilities` for each site the client connects to.

Sites may also install bundles extending the administration API. Read `extensions` from the same endpoints to
discover them: each entry has a `name` (stable key), its own contract `version`, to check like `apiVersion`, and
`creatable`, the entities the user may create through it ("New…" actions). Show a bundle's screens only when its
`name` is listed with a version the client supports. See
[Declaring a bundle extension](./api-bundle.md#extensions).

## Declaring the client on each site

Each site enables the surface and its firewalls (see
[Enabling the administration surface](./api-bundle.md#enabling-the-administration-surface)), then declares the client
origin and its login callback:

```yaml
# config/packages/roadiz_api.yaml
roadiz_api:
    admin:
        enabled: true
        cors_allow_origins: ['https://admin.example.com']
        # Client on the same site as the API: refresh cookie
        web_cookie_redirect_uris: ['https://admin.example.com/auth/callback']
        # Client on another site: declare it in web_redirect_uris instead, and set web_bearer_rotation to true
        web_token_lifetime: 15 # minutes, 5 to 1440
        web_session_max_lifetime: 24 # hours from the consent, 168 at most
```

- `cors_allow_origins` requires `nelmio/cors-bundle`. It allows `GET`, `POST`, `PUT`, `PATCH` and `DELETE` with the
  `Authorization`, `Content-Type` and `If-Match` headers on `^/api/(admin|cli)/`, and exposes the `ETag`, `Link`,
  `Retry-After` and `WWW-Authenticate` response headers. See [Browser applications (CORS)](./api-bundle.md#cors).
- `web_cookie_redirect_uris` and `web_redirect_uris` are matched character for character, and their origins must be listed
  in `cors_allow_origins`. Which one to use depends on [where the client is hosted](./api-bundle.md#web-login).
- These lists are read when the container is built: environment variables are not supported.

## Authentication

`/api/admin/*` only accepts **personal API tokens** (`rzp_…`), sent in the `Authorization: Bearer` header. JWTs issued
by `/api/token`, session cookies and `remember_me` are refused: the `api_admin` firewall uses the `access_token`
authenticator with `ApiTokenHandler` only, and the container does not compile otherwise (see
[Why JWT is not accepted](./api-bundle.md#why-jwt-is-not-accepted)).

A browser application logs in with the **authorization code flow with PKCE** (`S256`, public client, no secret):

1. Generate a `code_verifier` and a `state` with `crypto.getRandomValues()`, then open
   `/rz-admin/cli/authorize?response_type=code&redirect_uri=…&code_challenge=…&code_challenge_method=S256&state=…`
   (optional `client_name` and `read_only=1`; `expires_in` is refused for browser applications).
2. The user approves on the site back-office, which requires a login of less than 15 minutes and the current
   password (or, for an account without password, a login of less than 5 minutes).
3. On the callback, check `state`, then `POST /api/cli/token/exchange` with `code`, `code_verifier` and the same
   `redirect_uri`. The code is valid once, for 60 seconds. The `201` response holds the `token`
   (`"createdFrom": "web"`), its `id` and `expiresAt`. A same-site client sends `credentials: 'include'`, for the browser
   to keep the refresh cookie.

The client [renews its token](#keeping-the-session-alive) until the session ends, then runs the flow again.
Keep the token in memory, or at most in `sessionStorage`. To log out, revoke the current token with
`DELETE /api/admin/me/tokens/{id}` (its id is `token.id` in `GET /api/admin/me`; the id of a replaced token works too):
the whole session ends at once. Tokens are also revoked when the user's password or email changes, when the account is disabled or locked, and when two-factor authentication is activated or disabled: treat a `401`
carrying `WWW-Authenticate: Bearer error="invalid_token"` as "log in again". Details in
[Browser application login](./api-bundle.md#web-login) and [Automatic revocation](./api-bundle.md#automatic-revocation).

### Keeping the session alive {#keeping-the-session-alive}

A token lives `web_token_lifetime` minutes (15 by default). The client gets a new one without the user, until
`sessionExpiresAt`, `web_session_max_lifetime` hours after the consent, which never moves. How depends on where it is
hosted.

#### Same site: refresh cookie {#session-refresh-cookie}

The browser keeps the refresh token in an HttpOnly cookie, which the client never sees. Keep the access token in memory
only, one per tab:

```js
let session = null // { token, id, expiresAt, sessionExpiresAt }

// On page load, before the token expires, and after a 401 of /api/admin/*
function refresh() {
    // One tab at a time: they share the cookie
    return navigator.locks.request('roadiz-refresh', async () => {
        const response = await fetch(`${site}/api/cli/token/refresh`, { method: 'POST', credentials: 'include' })
        if (response.status === 401) {
            session = null
            return login()
        }
        // 429 or 5xx: try again later, the session is not over
        if (response.ok) session = await response.json()
    })
}
```

- Call it on page load: a reload does not end the session, nor does a computer asleep for hours.
- After a network error, retry at once: for 30 seconds, the former cookie gives the same tokens.
- `401`: no session, or it is over: run the login flow. `403`: the origin of the client is not in
  `web_cookie_redirect_uris`, or is not on the same site as the API.
- Send `credentials: 'include'` to `/api/cli/token/exchange` and `/api/cli/token/refresh` only: the browser blocks the
  responses of the other endpoints with it.
- To log out, `DELETE /api/admin/me/tokens/{id}`, then forget the token. Refresh first if it has expired.

#### Another site: token rotation {#session-token-rotation}

Only when the site enables `web_bearer_rotation`; otherwise `expiresAt` equals `sessionExpiresAt`, and the user logs in
again. Before the token expires, exchange it for a new one:

```http
POST /api/cli/token/rotate
Authorization: Bearer rzp_…
```

The `201` response is the one of the code exchange: a new `token` with its own `id`, `expiresAt` and the
`sessionExpiresAt` of the session. The request has no body: name, read-only access and administration are those the
user consented to. Replace the stored token at once.

- **The session has an end**: `sessionExpiresAt`, `web_session_max_lifetime` hours after the consent, never moves. Close
  to it, `expiresAt` equals `sessionExpiresAt`: stop rotating, and ask the user to log in again before that time, so
  that no unsaved work is lost. `GET /api/admin/me` gives both dates in `token`, after a page reload.
- **The former token still works for 30 seconds**, for the requests already sent and the other tabs. Rotating it again
  during this time gives the **same** new token: after a network error, a timeout or a `5xx`, just retry.
- **Later, using the former token revokes the whole session**, on any endpoint: the server cannot tell a late tab from a
  stolen token. Never keep a former token, and share the new one with the other tabs.
- `401` with `error="invalid_token"`: the session is over (expired, revoked, account disabled…), log in again. `403`: the
  site disables the rotation, or the token does not belong to such a session (command-line or manually created token, or issued before this version). `429`: wait
  for `Retry-After` (30 rotations per minute and per IP by default).

Rotate at half of the lifetime, from one tab at a time, and give the new token to the others:

```js
// { token, id, expiresAt, sessionExpiresAt }, in memory
let session = null
const channel = new BroadcastChannel('roadiz-session')

channel.onmessage = ({ data }) => {
    if (data.type === 'ask' && session) channel.postMessage({ type: 'session', session })
    // Keep the most recent token: ids increase
    if (data.type === 'session' && data.session.id > (session?.id ?? 0)) session = data.session
    if (data.type === 'end') session = null
}

// New tab, or tab waking up: ask the others before any request
async function syncSession() {
    channel.postMessage({ type: 'ask' })
    await new Promise((resolve) => setTimeout(resolve, 200))
}

// A lost response (network error, 5xx) may hide a completed rotation: ask again at once, within the 30 seconds during
// which the former token gives the same new one. At most 24 seconds here.
async function requestRotation(token) {
    for (let attempt = 1; attempt <= 5; attempt++) {
        try {
            const response = await fetch(`${site}/api/cli/token/rotate`, {
                method: 'POST',
                headers: { Authorization: `Bearer ${token}` },
                signal: AbortSignal.timeout(4_000),
            })
            // Read here: the connection may also break during the body
            if (response.ok) return { status: response.status, session: await response.json() }
            if (response.status < 500) return { status: response.status }
        } catch {
            // Network error or timeout
        }
        if (attempt < 5) await new Promise((resolve) => setTimeout(resolve, 1_000))
    }
    return { status: 0 }
}

function rotateIfDue(lifetime) {
    return navigator.locks.request('roadiz-rotation', async () => {
        if (!session || session.expiresAt === session.sessionExpiresAt) return
        // Already rotated by another tab
        if (Date.parse(session.expiresAt) - Date.now() > lifetime / 2) return

        const result = await requestRotation(session.token)
        if (result.status === 401) {
            session = null
            channel.postMessage({ type: 'end' })
            return login()
        }
        // 429: nothing was rotated, try again later. 0: unknown, the next request tells whether the session is over
        if (!result.session) return

        session = result.session
        channel.postMessage({ type: 'session', session })
    })
}

setInterval(() => rotateIfDue(lifetime), 60_000)
document.addEventListener('visibilitychange', async () => {
    if (document.visibilityState !== 'visible') return
    await syncSession()
    await rotateIfDue(lifetime)
})
```

`lifetime` is the time between the login (or the last rotation) and `expiresAt`, in milliseconds. A tab suspended by the
browser or the system may wake up with a former token: call `syncSession()` before its first request. Use a channel name
per site when the client connects to several ones, and send `end` on logout. A client that never rotates keeps working:
its session ends with its first token, 15 minutes after the login by default. So does the session of a computer asleep
for longer than that: keep unsaved work across the new login.

A **read-only** token gets a `403` on every `POST`, `PUT`, `PATCH` and `DELETE`, except revoking itself and `?dryRun=1`
on the operations that support a dry run (see [Read-only tokens](./api-bundle.md#read-only-tokens)).

A token **without administration** (`token.administration: false` in `GET /api/admin/me`) never holds the
administration roles (users, groups, settings, webhooks, realms and their nodes, translations, node-types, global history, document
privacy…), even for a superadmin: `roles` and capabilities already reflect it, so hide these sections from `roles` as
usual. Offer the
option when the client requests a token (`administration=0` on the authorization URL) for agents and scripts that
only edit content (see [Tokens without administration](./api-bundle.md#tokens-without-administration)).

## Bootstrapping the interface

These endpoints describe the user and what the interface should offer, before any content is loaded:

| Endpoint                                  | Use                                                                                                        |
|-------------------------------------------|------------------------------------------------------------------------------------------------------------|
| `GET /api/admin/me`                       | `apiVersion`, `extensions`, user `id` and `username`, effective `roles`, `chroot`, current `token`, unread `inbox` count |
| `GET /api/admin/capabilities[?node={id}]` | Node attributes (`SEARCH`, `READ_AT_ROOT`, `CREATE_AT_ROOT`, or per node `EDIT_*`, `PUBLISH`, `DELETE`…) and `creatable` node-types and entities, see [Capabilities and versioning](./api-bundle.md#capabilities-and-versioning) |
| `GET /api/admin/context`                  | Site name and color, installed features, language prefix rules of public URLs, and the menu of the user with the listing each entry opens, see [Back-office context](./api-bundle.md#context) |
| `GET /api/admin/listings`                 | Listings the user may open, with the filters each one accepts, see [Listings](./api-bundle.md#listings)   |
| `GET /api/admin/node_types[/{name}]`      | Node-type schemas and the fields the user may view, to build columns, filters and forms                    |
| `GET /api/admin/translations`             | Languages, default first                                                                                   |
| `GET /api/admin/reports`                  | Reports the user may run, `?counts=true` for their counts, see [Reports](./api-bundle.md#reports)         |
| `GET /api/admin/me/preferences`           | Opaque per-user JSON document owned by the client, see [Preferences](./api-bundle.md#preferences)         |

Hide what the user cannot do from these answers rather than waiting for a `403`. A read-only token gets every write
attribute as `false` and empty `creatable` lists, `extensions` included.

## Conventions

- **Format**: JSON-LD by default (`hydra:member`, `hydra:totalItems`, `hydra:view`), plain JSON with
  `Accept: application/json`. Null values are always serialized. Select fields with `properties[]`.
  See [Responses](./api-bundle.md#responses).
- **Errors**: every error is an `application/problem+json` document. An item the user may not read answers `404`, not
  `403`, and is left out of collections and their totals. Invalid input is a `400` or a `422`. See
  [Errors](./api-bundle.md#errors) and [Security model](./api-bundle.md#security-model).
- **Pagination**: `page` and `itemsPerPage` (at most 100 unless the operation sets another maximum). See
  [Pagination](./api-bundle.md#pagination).
- **Filters and sorting**: each listing declares its filters in `/api/admin/listings`, typed `string`, `strings`,
  `boolean`, `id`, `ids`, `locale`, `dateRange`, `map`, `enum` or `enums`. The node, document, folder and tag
  listings sort with `order[{field}]=asc|desc`, then by id; node field values are filtered with
  `fields.{field}[{operator}]=…`. Nodes also sort by `title` and `publishedAt`, in `locale` or in the default language;
  `under` lists a whole subtree and `missingLocale` the nodes without a translation, or the folders and tags without a
  name, in a language. `with[]=tags` adds the tags of each node to the list. See
  [Node filters](./api-bundle.md#node-filters) and
  [Document filters](./api-bundle.md#document-filters).
- **Listing endpoints**: each listing of `/api/admin/listings` gives its `collectionPath`, its `bulkPath` and its
  `bulkActions` (URI templates, `null` or empty without one), the listings and actions of installed bundles included:
  build the list screens and their bulk menus from them. See [Listings](./api-bundle.md#listings).
- **Facets**: `GET /api/admin/listings/{key}/facets?facets[]=…` counts the readable items of a listing by value, with
  the same filters as its collection (nodes, documents, tags, folders, logs, users, redirections and custom form
  answers: see `facets` in the catalogue). `{key}` is the listing
  key, the FQCN of the listed entity, URL-encoded (`RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode`), not a collection path
  such as `nodes`. See [Facets](./api-bundle.md#facets).
- **Publication**: filter and count nodes by what a visitor gets now with `publication` (`published`, `scheduled`,
  `unpublished`, any node) and `website` (`yes`, `scheduled`, `no`, `none` without an address of its own), in one
  language with `locale`. Each node also gives its `website` value by locale, and its `translationState` (`complete`,
  `partial`, `missing`) in every language, filtered with `translationState[de]=missing,partial`. See
  [Node filters](./api-bundle.md#node-filters).
- **Language of labels**: next to a label or a title which may fall back to another language, `labelLocale`,
  `titleLocale` or `nameLocale` gives the language used. See [Language of labels](./api-bundle.md#language-of-labels).
- **Usage counts**: to show how often each row of a listing is used (per kind: nodes, tags…), request
  `GET /api/admin/{resource}/usage_counts?id[]=…` once for the ids of the page (at most 100), not `/usage` per row.
  Each count equals the group `total` of `/usage`; rows the user may not read are missing from `items`. Unused
  documents are listed with the `orphan=true` filter. See [Usage counts](./api-bundle.md#usage-counts).
- **Effective roles**: `GET /api/admin/users/{id}/effective_roles` (and `/groups/{id}/effective_roles`) lists the roles
  reached, and for each one whether it is given directly, by which groups, or by which roles including it; tell the user
  when `complete` is `false`. See [Effective roles](./api-bundle.md#effective-roles).
- **Caching**: every response is sent with `Cache-Control: no-store, private`, except the signed preview of a private
  image (`thumbnailUrl`), cached by the browser until its URL expires (see
  [Documents, folders and tags](./api-bundle.md#documents-folders-and-tags)).
- **Concurrency**: an item that can be written is read with an `ETag`, also answered by the writes returning it
  (saved views, signals, inbox entries and tokens excepted). Keep the last one per item and send it in `If-Match`
  with every write on the item or its sub-resources (dry runs and batch operations included), with the same query
  parameters (e.g. `locale`) as the read: a `412` means another user or tab changed it, so read it again and let the
  user merge. Without `If-Match` the last write wins, and a `PUT` replaces the whole document. See
  [Concurrency](./api-bundle.md#concurrency).
- **Rate limits**, per user: 600 reads and 60 writes per minute (a `dryRun=1` request counts as a write, a batch of N
  operations as N writes, refused requests count too), then a `429` with `Retry-After`. A client that dry runs each
  change before saving it spends two writes per change: raise the limits in the project if needed. See
  [Security model](./api-bundle.md#security-model).
- **Dry run**: every write accepts `?dryRun=1`, bulk actions, batches, imports and webhook triggers included, except:
  - the preferences (`PUT /me/preferences`);
  - the inbox states (`/me/inbox/…`);
  - the subscribe, mute and evaluate actions of a signal.

  These ignore it and always write. With a dry run, nothing is written; the response is the error of the real request,
  or a `200` describing the planned `changes` and `warnings`. Use it to preview a change before the user confirms it.
  A given password, webhook secret, secret setting value or CRM `extraConfig` key is always reported as
  `{"from": null, "to": null}`, equal to the stored one or not. See [Writes](./api-bundle.md#writes).

## What the client can do today

### Read

| Screen                   | Endpoints (reference)                                                                                                                                  |
|--------------------------|--------------------------------------------------------------------------------------------------------------------------------------------------------|
| Node tree                | `/tree`, `/nodes/{id}/tree`, `/nodes/{id}/children` ([Node tree](./api-bundle.md#node-tree))                                                           |
| Node list                | `/nodes` ([Nodes](./api-bundle.md#nodes)), facets, [saved views](./api-bundle.md#saved-views)                                                          |
| Node CSV export          | `/nodes/export/csv` with the filters of the node list (`parent` for the children of a node, `nodeType` and `fields` for a search), `?locale=` ([CSV export](./api-bundle.md#node-csv-export)) |
| Node editor (read only)  | `/nodes/{id}`, `/node_types/{name}/fields/{field}/candidates`, `/node_types/{name}/parents`, `/nodes/{id}/translation_diff`, `/nodes/{id}/export` ([Relation field candidates](./api-bundle.md#relation-field-candidates), [Creation places](./api-bundle.md#creation-places), [Translation diff](./api-bundle.md#translation-diff), [Node export](./api-bundle.md#node-export)) |
| Documents, folders, tags | `/documents[/{id}]`, `/folders[/{id}]`, `/tags[/{id}]`; folders and tags also have `/tree`, `/{id}/tree` and `/{id}/export` ([Documents, folders and tags](./api-bundle.md#documents-folders-and-tags)) |
| Groups                   | `/groups[/{id}]` (`?search=`), `/groups/{id}/users`, `/groups/{id}/logs`, `/groups/export`, `/groups/{id}/export` ([Groups](./api-bundle.md#groups))                         |
| Node-type decorators     | `/node_type_decorators[/{id}]` (`?nodeType=`, `?property=`), with `ROLE_ACCESS_NODETYPES` ([Node-type decorators](./api-bundle.md#node-type-decorators)) |
| Redirections             | `/redirections[/{id}]` ([Redirections](./api-bundle.md#redirections))                                                                                  |
| Settings                 | `/settings[/{id}]` (`?search=`, `?group=`), `/setting_groups[/{id}]`; a secret setting has a `null` value, show `hasValue` instead ([Settings](./api-bundle.md#settings)) |
| Realms                   | `/realms[/{id}]` (`?search=`, `?type=`, `?behaviour=`); the password is never returned, show `hasPassword` instead ([Realms](./api-bundle.md#realms)) |
| Users                    | `/users[/{id}]` (`?search=`, `?enabled=`, `?group=`), `/users/{id}/logs`, `/roles` ([Users](./api-bundle.md#users))                                    |
| Webhooks                 | `/webhooks[/{id}]` (`?search=`); the secret is never answered, show `hasSecret` instead ([Webhooks](./api-bundle.md#webhooks))                         |
| Custom form answers      | `/custom_forms/{id}/answers` (`?locale=`, `?processed=`, `?submittedAt[after]=`), `/custom_form_answers/{id}`, `/custom_forms/{id}/answers/export` (CSV, allowed to read-only tokens) ([Custom form answers](./api-bundle.md#custom-form-answers)) |
| Custom form webhooks     | `/custom_form_webhook_providers`: providers and the settings each one expects, to build the webhook form, with `ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS` ([Webhook providers](./api-bundle.md#custom-form-webhook-providers)) |
| Document files           | `/documents/{id}/download`, and `POST /documents/download` `{ids}` for a zip archive, allowed to read-only tokens ([Document download](./api-bundle.md#document-download)) |
| Node-type exports        | `/node_types/export/documentation` (zip of Markdown pages), `/node_types/export/typescript` (`.d.ts` declarations), with `ROLE_ACCESS_NODETYPES` ([Endpoint reference](./api-bundle.md#endpoint-reference)) |
| Usage                    | `/documents/{id}/usage`, `/nodes/{id}/usage`, `/tags/{id}/usage`, `/custom_forms/{id}/usage` ([Usage](./api-bundle.md#usage))                           |
| Shared blocks            | `/nodes?sharedBlock=1`, `/nodes/{id}/usage?group=placements`, `sharedBlock` of `/node_types` ([Shared blocks](../nodes-system/node_types.md#shared-blocks), [Usage](./api-bundle.md#usage)) |
| Usage counts in listings | `/documents/usage_counts?id[]=`, same for `nodes`, `tags`, `custom_forms` ([Usage counts](./api-bundle.md#usage-counts))                              |
| Documents per folder     | `/folders/document_counts?id[]=` ([Folder document counts](./api-bundle.md#folder-document-counts))                                                    |
| History and versions     | `/logs`, `/activity`, `…/{id}/logs`, `…/{id}/versions[/{version}]` ([History and versions](./api-bundle.md#history-and-versions))                                   |
| Search, command palette  | `/search?search=` ([Search](./api-bundle.md#search))                                                                                                   |
| Dashboard                | `/stats`, `/reports/{key}`, `/me/inbox` ([Statistics](./api-bundle.md#statistics), [Reports](./api-bundle.md#reports), [Inbox](./api-bundle.md#inbox)) |

Paths are relative to `/api/admin`.

### Write

Every write is voted with the rights of the user, as in the back-office:

| Feature                         | Endpoints (reference)                                                                                                                                   |
|---------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------------|
| Log out, revoke own tokens      | `DELETE /me/tokens/{id}` ([Listing and revoking your tokens](./api-bundle.md#listing-and-revoking-your-tokens))                                         |
| Tokens of a user, 2FA reset     | `GET /users/{id}/tokens`, `DELETE /users/{id}/tokens/{tokenId}` (superadmins), `DELETE /users/{id}/two_factor` ([Users](./api-bundle.md#users))         |
| Preferences                     | `PUT /me/preferences` ([Preferences](./api-bundle.md#preferences))                                                                                      |
| Saved views, personal or shared | `POST /views`, `PUT` and `DELETE /views/{id}`; their items with `GET /views/{id}/items` ([Saved views](./api-bundle.md#saved-views))                    |
| Signals on a view               | `PUT` and `DELETE /views/{id}/signal`, `POST …/signal/subscribe`, `…/mute`, `…/evaluate` ([Signals](./api-bundle.md#signals))                           |
| Inbox state                     | `POST /me/inbox/{id}/read`, `…/unread`, `…/archive`, `POST /me/inbox/read-all` ([Inbox](./api-bundle.md#inbox))                                         |
| Node creation                   | `POST /nodes/{id}/children`, `POST /nodes` at the root ([Node creation](./api-bundle.md#node-creation))                                                |
| Node settings and stack types   | `PATCH /nodes/{id}` in `application/merge-patch+json` ([Node settings](./api-bundle.md#node-settings))                                                 |
| Node move                       | `POST /nodes/{id}/move` ([Node move](./api-bundle.md#node-move))                                                                                       |
| Addresses and redirections      | `addresses` of a node, `addressEffects` of a move, a rename or an alias; dry run the write first to show them ([Addresses and redirections](./api-bundle.md#addresses-and-redirections)) |
| Node duplication and paste      | `POST /nodes/{id}/duplicate` ([Node duplication](./api-bundle.md#node-duplication))                                                                    |
| Shared blocks                   | `POST /nodes/{id}/placements`, `POST /nodes/{id}/share`, `POST /nodes/{id}/unpack`, `DELETE /nodes/{id}?placements=1`, dry run it first to list the nodes deleted ([Shared block writes](./api-bundle.md#shared-block-writes)) |
| Node transtype                  | `POST /nodes/{id}/transtype`; dry run it first to show the warnings ([Node transtype](./api-bundle.md#node-transtype))                                  |
| Node translation                | `POST /nodes/{id}/translate`, `blocks` for the page with its blocks (completes a `partial` page), `offspring` for all the descendants; dry run it first to show the warnings ([Node translation](./api-bundle.md#node-translation)) |
| Node status and trash           | `POST /nodes/{id}/{transition}`: `publish`, `reject`, `review`, `archive`, `unarchive`, `undelete`; `DELETE /nodes/{id}`; `POST /nodes/trash/empty`, dry run it first to show the kept chroots ([Node status and trash](./api-bundle.md#node-status-and-trash)) |
| Node tags                       | `PUT /nodes/{id}/tags` ([Node tags](./api-bundle.md#node-tags))                                                                                        |
| Node attributes                 | `POST /nodes/{id}/attribute_values`, `PATCH`, `DELETE` and `POST …/move` on `/nodes/{id}/attribute_values/{attributeValue}` ([Node attributes](./api-bundle.md#node-attributes)) |
| Node realms                     | `POST /nodes/{id}/realms`, `DELETE /nodes/{id}/realms/{realmNode}` ([Node realms](./api-bundle.md#node-realms))                                         |
| Node content, per translation   | `PATCH` and `DELETE /nodes/{id}/sources/{locale}` ([Node-sources](./api-bundle.md#node-sources))                                                       |
| URL aliases, per translation    | `POST /nodes/{id}/sources/{locale}/url_aliases`, `PATCH` and `DELETE …/url_aliases/{aliasId}` ([URL aliases](./api-bundle.md#url-aliases))             |
| Version revert                  | `POST /node_sources/{id}/versions/{version}/revert`, same for `document_translations` and `tag_translations`; dry run it first to show the `changes` and the skipped values in `warnings` ([Reverting a version](./api-bundle.md#reverting-a-version)) |
| Caches                          | `POST /cache/clear`, `POST /cache/assets/clear`, never in a batch ([Caches](./api-bundle.md#caches))                                                   |
| Node-source preview            | `GET /node_sources/{id}/preview-url`: a short-lived preview URL to open; issues a credential, so refused to read-only tokens and chrooted users ([Preview URL](./api-bundle.md#preview-url)). Entities of bundles may have the same `…/{id}/preview-url`, with `?locale=` |
| Node status, in bulk            | `POST /nodes/bulk/{action}`: `publish`, `reject`, `review`, `archive`, `unarchive`, `delete`, `undelete` ([Bulk actions](./api-bundle.md#bulk-actions)) |
| Node visibility, in bulk        | `POST /nodes/bulk/{action}`: `show`, `hide` ([Bulk actions](./api-bundle.md#bulk-actions))                                                              |
| Node tags, in bulk              | `POST /nodes/bulk/{action}`: `tag`, `untag` with `parameters.tags` ([Bulk actions](./api-bundle.md#bulk-actions))                                      |
| Document metadata and file      | `PATCH /documents/{id}` in `application/merge-patch+json`, `POST /documents/{id}/file` in `multipart/form-data`, `PATCH /documents/{id}/translations/{locale}` ([Document edits](./api-bundle.md#document-edits)) |
| Document upload and import      | `POST /documents` (multipart), `POST /documents/import`, `POST /documents/embed`, never in a batch ([Document creation](./api-bundle.md#document-creation)) |
| Document deletion               | `DELETE /documents/{id}`; dry run it first to warn about a document still used ([Document deletion](./api-bundle.md#document-deletion))                |
| Folders                         | `POST /folders`, `POST /folders/{id}/children`, `PATCH` and `DELETE /folders/{id}`, `POST /folders/{id}/move`, `PATCH /folders/{id}/translations/{locale}` ([Folder writes](./api-bundle.md#folder-writes)) |
| Document folders                | `PUT /documents/{id}/folders` ([Folder writes](./api-bundle.md#folder-writes))                                                                          |
| Tags                            | `POST /tags`, `POST /tags/{id}/children`, `PATCH` and `DELETE /tags/{id}`, `POST /tags/{id}/move`, `PATCH /tags/{id}/translations/{locale}` with ordered `documents`; dry run a deletion first to warn about tagged nodes ([Tag writes](./api-bundle.md#tag-writes)) |
| Attributes                      | `POST /attributes`, `PATCH` and `DELETE /attributes/{id}`, `/attribute_groups` alike, `PATCH`/`DELETE …/translations/{locale}`, `GET /attributes/export`, `POST /attributes/import` with `{"attributes": <export>}` ([Attribute writes](./api-bundle.md#attribute-writes)) |
| Custom forms                    | `POST /custom_forms`, `PATCH` and `DELETE /custom_forms/{id}`, `POST /custom_forms/{id}/duplicate`, `PATCH /custom_forms/{id}/webhook` (configuration write-only: show `webhook.configuredKeys` as set, send only changed keys), `PATCH`/`DELETE …/translations/{locale}` ([Custom form writes](./api-bundle.md#custom-form-writes)) |
| Custom form fields              | `POST /custom_forms/{id}/fields`, `PATCH` and `DELETE /custom_form_fields/{id}`, `POST /custom_form_fields/{id}/move` with an optional `groupName`, `PATCH`/`DELETE …/translations/{locale}`; send `crmMapping` only when it changes (it needs the webhooks role) ([Custom form writes](./api-bundle.md#custom-form-writes)) |
| Node translation, in bulk       | `POST /nodes/bulk/translate` with `parameters` `to`, `from`, `blocks`, `offspring`; dry run it first to show the number of `changes` ([Bulk actions](./api-bundle.md#bulk-actions)) |
| Documents in folders, in bulk   | `POST /documents/bulk/{action}`: `link_folders`, `unlink_folders` ([Bulk actions](./api-bundle.md#bulk-actions))                                       |
| Document deletion and privacy, in bulk | `POST /documents/bulk/{action}`: `delete`, `private`, `public` ([Bulk actions](./api-bundle.md#bulk-actions))                                    |
| Tags, in bulk                   | `POST /tags/bulk/{action}`: `show`, `hide`, `delete` ([Bulk actions](./api-bundle.md#bulk-actions))                                                    |
| Custom forms, attributes and webhooks, in bulk | `POST /custom_forms/bulk/delete`, `POST /attributes/bulk/delete`, `POST /webhooks/bulk/delete` (webhook `ids` are UUIDs); dry run first to show the warnings ([Bulk actions](./api-bundle.md#bulk-actions)) |
| Custom form answers             | `POST /custom_form_answers/{id}/process` and `…/unprocess`, `DELETE /custom_form_answers/{id}`, `POST /custom_form_answers/bulk/delete` ([Custom form answers](./api-bundle.md#custom-form-answers)) |
| Groups                          | `POST /groups`, `PATCH` and `DELETE /groups/{id}`, `PUT /groups/{id}/roles`, `POST` and `DELETE /groups/{id}/users/{userId}`, `POST /groups/import` with `{"groups": <export>}`; offer only the `assignable` roles of `GET /roles` ([Groups](./api-bundle.md#groups)) |
| Node-type decorators            | `POST /node_type_decorators`, `PATCH` and `DELETE /node_type_decorators/{id}`; show the value field the property types (checkbox, number, colour or text) and send `value` with any new `property` ([Node-type decorators](./api-bundle.md#node-type-decorators)) |
| Redirections                    | `POST /redirections`, `PATCH` and `DELETE /redirections/{id}`, `POST /redirections/bulk/delete` ([Redirections](./api-bundle.md#redirections), [Bulk actions](./api-bundle.md#bulk-actions)) |
| Settings                        | `POST /settings`, `PATCH` and `DELETE /settings/{id}`, `/setting_groups` alike, `GET /settings/export[?group=]`, `POST /settings/import` with `{"settings": <export>}`; a secret value is write-only: leave its field empty and send `value` only when the user types a new one ([Settings](./api-bundle.md#settings)) |
| Languages                       | `POST /translations`, `PATCH` and `DELETE /translations/{id}`, `POST /translations/{id}/make_default`; dry run a deletion first to show the node-sources and translations it deletes ([Translations](./api-bundle.md#translations)) |
| Realms                          | `POST /realms`, `PATCH` and `DELETE /realms/{id}`; the password is write-only: leave its field empty and send `plainPassword` only when the user types a new one; only superadmins change `serializationGroup` ([Realms](./api-bundle.md#realms)) |
| Users                           | `POST /users`, `PATCH` and `DELETE /users/{id}`, `PATCH /users/{id}/security`; never send back a password field you did not change, and ask for `currentPassword` when the user changes its own email, username or password and `hasPassword` is `true` (`422` when wrong, on the write only; `429` after too many attempts); when it is `false`, send the user to the back-office instead ([Users](./api-bundle.md#users)) |
| User roles, groups and chroot   | `PUT /users/{id}/roles`, `…/groups` and `…/chroot`: offer only the `assignable` roles of `GET /roles`; `chroot` is required, `null` removing it (superadmins) ([Users](./api-bundle.md#users)) |
| Users, in bulk                  | `POST /users/bulk/{action}`: `enable`, `disable`, `delete` ([Bulk actions](./api-bundle.md#bulk-actions))                                              |
| Webhooks                        | `POST /webhooks`, `PATCH` and `DELETE /webhooks/{id}`, `POST /webhooks/{id}/trigger` (`422` while throttled); the secret is write-only: leave its field empty and send `secret` only when the user types a new one, `null` to remove it ([Webhooks](./api-bundle.md#webhooks)) |
| Several writes, all or nothing  | `POST /batch` ([Batch](./api-bundle.md#batch))                                                                                                          |
| Solr reindex                    | `POST /solr/reindex`, superadmins only, with RoadizSolrBundle: answers `202` once queued, show that search results stay incomplete until the worker ends ([Solr reindex](./api-bundle.md#solr-reindex)) |

Bulk actions select items by `ids` **or** by the `filters` of the listing ("select all"), at most 200 per request.
Each item is voted with the user's rights; refused items are counted, and only readable ones are listed in
`refusedIds`.

Custom form answers hold personal data: keep them out of persistent client storage and logs, and prefer the listing
(no values) to the item until the user opens an answer. Attachments are document references: open them with
`/documents/{id}` and `/documents/{id}/download`, which vote on the user again. Users are personal data too: the same
rules apply to `/users`, and a password typed by the user is only sent, never kept.

A batch runs several writes in order, all or nothing: use it to save a screen whose changes must not be half applied,
such as a new page with its blocks and tags. Each operation is voted and validated as if sent alone; a later one
refers to the response of a former one with <code v-pre>{{n.id}}</code> (<code v-pre>POST
/nodes/{{0.id}}/children</code>). The first failing operation rolls back the whole batch, whose error locates it with
`operationIndex`; give each operation the `If-Match` of its item in `headers`, a stale one being a `412`. A batch of N
operations counts as N writes. Later operations see the changes of former ones, a chrooted user included.

### Not available yet

The administration API covers the writes of the Rozier back-office, except:

- random Unsplash images;
- the automatic translation assistant;
- the two-factor authentication of the user's own account (activation, backup codes).

Send users to the back-office for these. Check `apiVersion` before relying on a new endpoint.
