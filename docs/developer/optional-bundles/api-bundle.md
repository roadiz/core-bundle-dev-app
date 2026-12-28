# API Bundle

The Roadiz API Bundle (`roadiz/api-bundle`) adds an **administration REST surface** under `/api/admin/*`,
meant for scripts, command-line clients and CI jobs that act on behalf of a back-office user.

It is distinct from the public headless API described in the [API section](../api/intro.md): the headless API serves
published content to your front-end, while the administration surface exposes back-office data (drafts included) to
authenticated back-office users, with the same rights they have in the back-office.

::: warning Experimental
The administration surface is opt-in and disabled by default. Its contract is versioned on its own
(`apiVersion`, returned by `/api/admin/me` and `/api/admin/capabilities`) and may still change before `1.0.0`.
This page describes contract version **`0.37.0`**, which covers the reads and writes of the back-office:

- personal tokens, [preferences](#preferences), [saved views](#saved-views), [signals](#signals) and [inbox](#inbox);
- nodes: [creation](#node-creation), [settings](#node-settings) and stack types, [moves](#node-move),
  [duplication](#node-duplication), [transtype](#node-transtype), [translation](#node-translation),
  [statuses and trash](#node-status-and-trash), [tags](#node-tags), [attributes](#node-attributes),
  [realms](#node-realms), [node-sources](#node-sources), [URL aliases](#url-aliases),
  [version reverts](#reverting-a-version) and [preview URLs](#preview-url);
- documents: [creation](#document-creation), [edits](#document-edits), [deletion](#document-deletion) and
  [folders](#folder-writes);
- [tags](#tag-writes), [attributes](#attribute-writes), [custom forms](#custom-form-writes) and their
  [answers](#custom-form-answers), [redirections](#redirections);
- administration: [users](#users), [groups](#groups), [settings](#settings), [translations](#translations),
  [webhooks](#webhooks), [realms](#realms), [node-type decorators](#node-type-decorators), [caches](#caches) and
  [Solr reindex](#solr-reindex);
- [bulk actions](#bulk-actions) and [batches](#batch).
:::

## Features

- **Personal API tokens** (`rzp_…`): issued from the console or by a password login, optionally read-only or
  [without administration](#tokens-without-administration), always expiring, revocable, and revoked automatically when
  the user's credentials change
- **Password login for command-line clients** (`POST /api/cli/token`), with two-factor authentication support
- **Browser login for command-line clients** (authorization code with PKCE, `/rz-admin/cli/authorize`), for every
  back-office account including single sign-on ones, and a **token creation page** (`/rz-admin/cli/tokens`)
- **Back-office rights**: roles, voters and node chroot apply as in the back-office
- **Read endpoints**: current user and token, capabilities, site context and menu, translations, node-types, nodes, node tree, subtree
  and CSV exports, translation diff, relation field candidates, documents, folders and tags (with their trees and
  exports), attributes, custom forms (with their fields, answers and answer exports), redirections, users, groups,
  settings, webhooks, realms, node-type decorators, content statistics
- **Usage**: where a document, node, tag or custom form is used, extensible to project entities
- **Search**: text search across node-sources (every text field), documents, folders, tags, custom forms, node-types,
  settings and users, extensible to project entities
- **Reports**: editorial worklists (missing translations, published nodes under an unpublished parent, missing
  required content, missing SEO metadata, broken references and Markdown links, documents without description or
  copyright), extensible by bundles and projects
- **History and versions**: global history, logs of each entity, and recorded versions of nodes, node-sources, document
  and tag translations (both extensible to project entities), to read before overwriting them
- **Saved views**: filters of a listing saved as a personal or shared view, always evaluated with the rights of
  its reader
- **Inbox**: entries raised for each user by inbox producers (extensible), marked as read, unread or archived
- **Signals**: a saved view that should stay empty, evaluated on schedule for each recipient with their own rights,
  which raises their inbox entry and dispatches a Messenger message for project notifiers
- **Conventions**: `application/problem+json` errors, pagination, field selection, `Cache-Control: no-store`, read and
  write rate limits
- **Startup guard**: the container does not compile if the firewalls protecting the surface are unsafe

## Installation

Install the bundle using Composer:

```bash
composer require roadiz/api-bundle
```

If you're not using Symfony Flex, enable the bundle in `config/bundles.php`:

```php
// config/bundles.php

return [
    // ...
    \RZ\Roadiz\ApiBundle\RoadizApiBundle::class => ['all' => true],
];
```

Import its routes in `config/routes.yaml`. The loader returns no route while the surface is disabled:

```yaml
# config/routes.yaml
roadiz_api:
    resource: .
    type: roadiz_api
```

The bundle requires `league/commonmark`, and [nelmio/cors-bundle](https://github.com/nelmio/NelmioCorsBundle) for
[browser applications](#cors).

Then run the migrations: the bundle registers its own migration path (`RZ\Roadiz\RoadizApiBundle\Migrations`
namespace) and creates the `api_tokens` (personal API tokens, `ON DELETE CASCADE` on `users`), `api_authorization_codes`
(browser login), `api_user_preferences`, `api_views` (saved views), `api_inbox_entries` and `api_signals*` tables, even
while the surface is disabled.

```bash
bin/console doctrine:migrations:migrate
```

::: tip
The bundle migrations depend on Core tables and must run after Core migrations:

- the supported setup compares migrations **by class-name timestamp** (a comparator such as the development app's
  `App\Doctrine\ProjectVersionComparator`, set as the `Doctrine\Migrations\Version\Comparator` service in
  `doctrine_migrations.yaml`);
- Doctrine's default comparator also runs them after Core migrations (the namespace sorts after
  `RZ\Roadiz\Migrations`), but it already runs your own `DoctrineMigrations` before Core's;
- with another comparator, make sure the bundle migrations still run after Core's.
:::

Registering the bundle changes nothing else: no route, no API resource and no `security.yaml` change are needed until
you enable the surface.

## Enabling the administration surface

### Step 1: Enable it

```yaml
# config/packages/roadiz_api.yaml
roadiz_api:
    admin:
        enabled: true
```

`enabled` is read when the container is built: it must be a static boolean, environment variables are not supported.
Use `when@dev` / `when@prod` blocks to enable it per environment.

### Step 2: Declare the firewalls

Add the `api_cli` and `api_admin` firewalls **before** your `api` firewall (whose `^/api` pattern would otherwise
serve these paths), and their `access_control` rules before your `^/api` rules:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        # …dev, api_login…

        # Password login (POST /api/cli/token) for a personal token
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

        # Personal API tokens (rzp_…) only: no JWT, no session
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
        - { path: ^/api/cli/token/exchange$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/token/rotate$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/token/refresh$, roles: PUBLIC_ACCESS }
        - { path: ^/api/cli/, roles: ROLE_BACKEND_USER }
        # Signed preview URLs of private images (see Documents)
        - { path: ^/api/admin/documents/[0-9]+/preview$, roles: PUBLIC_ACCESS }
        - { path: ^/api/admin/, roles: ROLE_BACKEND_USER }
        # …^/api rules
```

The browser login pages (`/rz-admin/cli/*`) are served by your back-office firewall (`main`) and its
`^/rz-admin` rule: they need no extra configuration.

A project without `RoadizRozierBundle` has no login page for this firewall: `RoadizApiBundle` adds a minimal one, see
[Using Roadiz without the back-office](./api-bundle-without-rozier.md) for a complete `security.yaml`.

### Startup guard

When the surface is enabled, the bundle checks these firewalls while the container compiles and refuses to compile
(`roadiz_api.admin.enabled is true but the "…" firewall is not safe: …`) when:

- `/api/admin/` is not served by `api_admin`, or `/api/cli/token` by `api_cli` (missing firewall, or declared after
  `api`);
- a firewall is not `stateless: true`, does not use Core's `UserChecker`, or its provider does not reload the
  `User` entity (`roadiz_user_provider`);
- `api_admin` uses anything else than the `access_token` authenticator (JWT, session, `remember_me`, `switch_user`…),
  another token handler than `ApiTokenHandler`, or reads tokens from somewhere else than the `Authorization` header;
- `api_cli` uses anything else than a throttled `json_login`, or other success and failure handlers than the bundle
  ones.

### Step 3: Run a Messenger worker

Every issued token sends an email to its owner (asynchronous `ApiTokenIssuedMessage`, never carrying the secret).
Run a worker on your `async` transport so these notifications are delivered.

The bundle also schedules `inbox:purge`, `api:views:purge` and `api:tokens:purge` (daily), and `api:signals:evaluate`
(every 5 minutes) with Symfony Scheduler: run a Scheduler worker (`messenger:consume scheduler_default`) too.

### Step 4: Declare the shared views role

Declare `ROLE_ACCESS_SHARED_VIEWS` under `ROLE_SUPERADMIN` in `config/packages/role_hierarchy.yaml`, and grant it to
the groups that manage team views (see [Saved views](#saved-views)).

### Browser applications (CORS) {#cors}

A browser application served from another origin (for example a back-office application calling several Roadiz
sites) needs CORS on the administration surface. List its exact origins; this requires
[nelmio/cors-bundle](https://github.com/nelmio/NelmioCorsBundle):

```yaml
# config/packages/roadiz_api.yaml
roadiz_api:
    admin:
        enabled: true
        cors_allow_origins:
            - 'https://admin.example.com'
            - 'http://localhost:5173'
```

- An origin is a lowercase `https://host[:port]`, without path. Plain `http://` is only accepted for `localhost`,
  `127.0.0.1` and `[::1]`. Wildcards and regular expressions are not supported.
- The bundle prepends a `nelmio_cors` path for `^/api/(admin|cli)/`, which takes precedence over the project paths:
  only these origins are allowed there, with the `GET`, `POST`, `PUT`, `PATCH` and `DELETE` methods and the
  `Authorization`, `Content-Type` and `If-Match` headers; the `ETag`, `Link`, `Retry-After` and `WWW-Authenticate`
  response headers are exposed. A preflight from another origin gets no `Access-Control-Allow-Origin` header.
- Empty by default: the project `nelmio_cors` configuration applies unchanged to these paths.
- Like `enabled`, the list is read when the container is built: environment variables are not supported.
- The prepended path inherits the project `nelmio_cors.defaults` it does not set. Do not set `defaults.hosts` nor
  `defaults.forced_allow_origin_value` while using this option: the first can make the path skipped on other hosts,
  the second replaces the allowed origin in responses.

- Credentials (`Access-Control-Allow-Credentials`) are only allowed on `/api/cli/token/exchange` and
  `/api/cli/token/refresh`, when [`web_cookie_redirect_uris`](#web-login) is set; the second only answers the origins of
  that list.

Tokens are sent in the `Authorization` header, never in cookies: these firewalls are stateless. The only cookie of the
API is the [refresh cookie](#refresh-cookie), read by one endpoint.

## Authentication

The administration surface only accepts **personal API tokens**, sent as a bearer token:

```http
Authorization: Bearer rzp_0123…
```

Tokens are only issued to back-office users (`ROLE_BACKEND_USER`) accepted by the `UserChecker`. The secret is
shown once: only its SHA-256 hash is stored.

### Password login (`POST /api/cli/token`) {#password-login}

Command-line clients exchange a back-office user's password for a personal token. The body is JSON
(`Content-Type: application/json`):

| Field        | Required | Description                                                                                      |
|--------------|----------|--------------------------------------------------------------------------------------------------|
| `username`   | yes      | Back-office username                                                                             |
| `password`   | yes      | Password                                                                                         |
| `_auth_code` | with 2FA | TOTP or backup code, required when the account has two-factor authentication enabled             |
| `name`       | no       | Token name (1 to 255 characters), e.g. the machine using it. Defaults to `CLI`                   |
| `readOnly`   | no       | Boolean, `false` by default                                                                      |
| `administration` | no   | Boolean, `true` by default. `false` issues a [token without administration](#tokens-without-administration) |
| `expiresIn`  | no       | Lifetime in days (integer), defaults to `token_default_lifetime`, bounded by `token_max_lifetime` |

```bash
curl -X POST https://example.com/api/cli/token \
    -H 'Content-Type: application/json' \
    -d '{"username": "jane", "password": "…", "_auth_code": "123456", "name": "laptop", "readOnly": true, "expiresIn": 7}'
```

```json
{
    "token": "rzp_9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
    "id": 42,
    "name": "laptop",
    "readOnly": true,
    "administration": true,
    "createdFrom": "password",
    "expiresAt": "2026-12-08T10:00:00+00:00",
    "sessionExpiresAt": null
}
```

The response is a `201 Created`; `sessionExpiresAt` is only set for a [browser application](#web-login). Errors:

- `401`: every credential or account failure (wrong password, unknown, disabled, locked or expired account) gets the
  same `Invalid credentials.` problem document, for the same cost (accounts without password included), so the endpoint
  does not reveal which accounts exist. Only two other
  messages are exposed: `Two-factor authentication code required.` (right password on a usable account, missing or
  wrong code), and the throttling message after 3 failed attempts (`login_throttling`).
- `403`: the user is not a back-office user (front-office account).
- `400`: invalid `name`, `readOnly`, `administration` or `expiresIn`, or a request without a JSON body.

The two-factor code is checked by [roadiz/two-factor-bundle](./two-factor-bundle.md), only after the password and
the account status: a disabled, locked or expired account is never asked for a code.
A token is never issued from another credential: a JWT, a personal token or a back-office session does not
authenticate this endpoint.

### Browser login (authorization code with PKCE) {#browser-login}

A command-line client running on the user's computer can obtain a token through the back-office, which works for
every account loaded as a `User` entity, with or without a password (single sign-on included). It is the OAuth 2.0
authorization code flow for native applications (RFC 8252) with PKCE `S256` (RFC 7636):

1. The client listens on a loopback port, creates a random `code_verifier` and opens the browser on:

    ```
    https://example.com/rz-admin/cli/authorize?response_type=code&client_name=laptop
        &redirect_uri=http://127.0.0.1:53682/callback&code_challenge=…&code_challenge_method=S256&state=…
    ```

    | Parameter               | Required | Description                                                                           |
    |-------------------------|----------|---------------------------------------------------------------------------------------|
    | `response_type`         | yes      | `code`                                                                                |
    | `redirect_uri`          | yes      | `http://127.0.0.1:{port}/callback` or `http://[::1]:{port}/callback`, port 1024–65535 |
    | `code_challenge`        | yes      | `BASE64URL(SHA256(code_verifier))`, without padding                                   |
    | `code_challenge_method` | yes      | `S256`                                                                                |
    | `state`                 | yes      | Opaque value (1 to 255 printable ASCII characters), returned unchanged                |
    | `client_name`           | no       | Token name, shown on the page. Defaults to `CLI`                                      |
    | `read_only`             | no       | `1` for a read-only token                                                             |
    | `administration`        | no       | `0` for a [token without administration](#tokens-without-administration)             |
    | `expires_in`            | no       | Lifetime in days, bounded by `token_max_lifetime`                                     |

2. The user approves the request on the page, which shows the site host, the client name, the token access and
   lifetime. Unless the client asked `administration=0`, the page offers a "Without administration" checkbox: the
   user may restrict the token, never grant back what the client refused. The page requires a back-office session that
   is not impersonated and whose login (password or single sign-on, two-factor authentication included) is less than 15
   minutes old; a remembered (`remember_me`) or older session is offered to log out and log in again. Approving requires
   the current password again, like the [token creation page](#token-creation-page) (`current_password` limiter); an
   account without password (single sign-on) must have logged in less than 5 minutes ago instead. Denying requires
   nothing. An invalid request is never redirected.
3. The browser is redirected to `redirect_uri?code=…&state=…` (or `?error=access_denied&state=…` when denied). The
   code is valid once, for 60 seconds.
4. The client exchanges the code, its `code_verifier` and the same `redirect_uri` (JSON or form body):

    ```bash
    curl -X POST https://example.com/api/cli/token/exchange \
        -H 'Content-Type: application/json' \
        -d '{"code": "…", "code_verifier": "…", "redirect_uri": "http://127.0.0.1:53682/callback"}'
    ```

    The response is the same `201 Created` as the [password login](#password-login), with `"createdFrom": "browser"`.
    Any invalid code (unknown, expired, already used, other `redirect_uri`, wrong verifier, account no longer allowed)
    gets the same `400` problem document, and consumes the code. The endpoint is rate limited per IP
    (`roadiz_api_cli_exchange` limiter, 10 requests per minute by default, `429` beyond).

Pending codes are deleted, like the user's tokens, when their credentials or account state change.

### Browser application login {#web-login}

A browser application (for example a back-office application served from another origin) uses the same flow as a
public client, without client secret. How it renews its token depends on where it is hosted:

| Application hosted on | Declare it in | Renewal |
|-----------------------|---------------|---------|
| The **same site** as the API: `https://admin.example.com` for `https://www.example.com` | `web_cookie_redirect_uris` | [Refresh cookie](#refresh-cookie), out of reach of the scripts of the page: the safest |
| **Another site**, for example one application for several websites | `web_redirect_uris` | [Token rotation](#token-rotation), only when `web_bearer_rotation` is enabled |

Two hosts are on the same site when they share their registrable domain (`example.com`) and their scheme. Prefer the
refresh cookie whenever it is possible: browsers do not send it from another site, so it cannot work there.

Declare the exact redirect URIs. Their origins must be listed in [`cors_allow_origins`](#cors), and an origin cannot be
in both lists:

```yaml
# config/packages/roadiz_api.yaml
roadiz_api:
    admin:
        enabled: true
        cors_allow_origins: ['https://admin.example.com', 'https://backoffice.agency.com']
        web_cookie_redirect_uris: ['https://admin.example.com/auth/callback']
        web_redirect_uris: ['https://backoffice.agency.com/auth/callback']
        web_bearer_rotation: true # false by default
        web_token_lifetime: 15 # minutes, 5 to 1440
        web_session_max_lifetime: 24 # hours, 168 at most
```

- `redirect_uri` must be in one of these lists, character for character: no prefix, other path, query or fragment is
  accepted. A declared redirect URI is an allowed origin followed by a path, without query nor fragment.
  `127.0.0.1` and `[::1]` callbacks are reserved to command-line clients: serve a local browser application on
  `localhost`.
- `expires_in` is refused: the token lives `web_token_lifetime` minutes (15 by default, 1440 at most). The
  application renews it until the session ends, then runs the flow again (the consent page requires a login of less than 15 minutes and the current password, like for
  command-line clients).
- The consent page shows the application origin. `read_only`, `administration` and `client_name` work as above.
- The exchange (`POST /api/cli/token/exchange`, called from the application origin) returns a token with
  `"createdFrom": "web"`. It is revoked like any other token (`DELETE /api/admin/me/tokens/{id}` to log out, and
  automatically on credential changes).
- With `web_cookie_redirect_uris`, the exchange also sets the refresh cookie. Call it from the application, with
  `credentials: 'include'`: a request without the `Origin` of the redirect URI, or sent by the browser as `cross-site`,
  gets a `400`.
- Keep the token in memory, or at most in `sessionStorage`, never in `localStorage` or a cookie: any script running on
  the application origin can read it. Generate the `code_verifier` and `state` with `crypto.getRandomValues()` and
  check `state` on the callback.

### Sessions of browser applications {#web-sessions}

Two options bound a session, whatever its renewal:

| Option                     | Default             | Bounds                                                                        |
|----------------------------|---------------------|-------------------------------------------------------------------------------|
| `web_token_lifetime`       | 15 minutes (5–1440) | Each access token                                                             |
| `web_session_max_lifetime` | 24 hours (1–168)    | The session, from the consent of the user, however often the token is renewed |

What a stolen secret is worth:

| Stolen | With the refresh cookie | With the token rotation |
|--------|-------------------------|-------------------------|
| Access token, by a script in the page | Usable until it expires, 15 minutes at most by default. It cannot renew itself | Renewable until the end of the session, unless the application presents a replaced token |
| Refresh token | Not readable by a script | Does not exist |
| Database dump | Nothing usable: SHA-256 hashes of 256-bit secrets. The replaced token also keeps its successor, encrypted with a key derived from the replaced secret, which is not stored | Same |

No mode stops a script injected in the page from calling the API while the page is open: the application still needs a
strict `Content-Security-Policy`.

### Refresh cookie {#refresh-cookie}

For the applications of `web_cookie_redirect_uris`. The code exchange returns the access token (`rzp_…`) in its body, and
sets a refresh token (`rzr_…`) in a cookie: it is never in a body, and `/api/admin/*` refuses it.

`POST /api/cli/token/refresh`, without body, exchanges the cookie for a new access token (`201`, same response as the
exchange) and replaces the cookie. It works after the access token expired: a page reload or a computer asleep does not
end the session.

| Attribute  | Value                                                                                                |
|------------|------------------------------------------------------------------------------------------------------|
| Name       | `__Secure-roadiz_refresh_` (without `__Secure-` on `http://localhost`) and a hash of the application origin |
| `HttpOnly` | Always                                                                                               |
| `Secure`   | Always, except for an application on `http://localhost`                                              |
| `SameSite` | `Strict`: only the application calls this endpoint, no link leads to it                              |
| `Path`     | `/api/cli/token/refresh`: no other request carries it                                                |
| `Expires`  | End of the session                                                                                   |

Rules:

- **Origin**: the browser sends the cookie by itself, so the `Origin` header must be the one of a declared application,
  and `Sec-Fetch-Site` not `cross-site`: `403` otherwise.
- **Only the cookie** is read, never the `Authorization` header nor the body. Conversely, the token of such a session
  gets a `403` from `/api/cli/token/rotate`, even when `web_bearer_rotation` is enabled.
- **Single use**: each refresh replaces the refresh token. For 30 seconds, the former one gives the current tokens again
  (lost response, other tab). Presented later, it was copied: the whole session is revoked, and a warning is logged on
  the user.
- **Several tabs**: a refresh does not invalidate the access tokens already given, which work until they expire.
- **End**: revoking the token (`DELETE /api/admin/me/tokens/{id}`), changing the password… revokes the refresh token and
  every access token of the session at once. The next refresh gets a `401`, which also removes the cookie.
- The session stays in the token lists, hence revocable, when its access token has expired.
- Rate limited per IP (`roadiz_api_cli_refresh` limiter, 120 requests per minute by default, `429` beyond).
- `web_token_lifetime` cannot exceed 60 minutes on a site declaring such an application.
- One cookie per application origin: two applications of the same API have separate sessions.

::: warning Reverse proxies
A cache in front of the site often removes cookies from `/api/`: the application would then log in again on every page
load. Let `/api/cli/token/exchange` and `/api/cli/token/refresh` through, uncached, with their `Cookie` and `Set-Cookie`
headers. With Varnish, as in `docker/varnish/default.vcl`:

```vcl
sub vcl_recv {
    # Before any rule removing cookies
    if (req.url ~ "^/api/cli/token/(exchange|refresh)(\?|$)") {
        return(pass);
    }
}

sub vcl_backend_response {
    if (bereq.url !~ "^/api/cli/token/(exchange|refresh)(\?|$)") { # added to your own conditions
        unset beresp.http.Set-Cookie;
    }
}
```
:::

### Token rotation {#token-rotation}

::: warning Disabled by default
Only enable `roadiz_api.admin.web_bearer_rotation` for an application hosted on another site than the API. Disabled, this
endpoint answers `403`, and the session of an application of `web_redirect_uris` ends with its first token.
:::

`POST /api/cli/token/rotate`, called with the current token in the `Authorization` header and no body, exchanges the
token of a browser application for a new one of the same session (`201`, same response as the exchange). The new token
keeps the owner, name, read-only access and administration of the former one. How a client uses it is described in
[Keeping the session alive](./api-bundle-backoffice-client.md#keeping-the-session-alive).

- A token expires after `web_token_lifetime` minutes or at the end of the session, whichever comes first. The end of the
  session is set at the consent: a rotation never moves it, and changing the option only applies to new sessions. A new
  `web_token_lifetime` applies from the next rotation.
- `web_session_max_lifetime` cannot be lower than `web_token_lifetime`. Set both to the same duration (`1` and `60`) to forbid
  longer sessions: a rotation then never extends one.
- Without rotation, `web_token_lifetime` is the duration of the session: raise it for a client that does not rotate.

Rules:

- **Browser application sessions only**: a command-line, back-office or console token gets a `403`, as does the token of a
  session with a refresh cookie, or a browser application token issued before this feature, which stays valid until it expires.
- **Grace period**: the former token is accepted for 30 seconds more, for requests already sent and other tabs. Rotated
  again meanwhile, it gives the same new token: a session never has two current tokens.
- **Replay**: presented after the grace period, on this endpoint or on `/api/admin/*`, a former token revokes the whole
  session, and a warning is logged on the user. Nothing happens when the session is already over.
- An expired, revoked or unknown token, or one whose user is disabled, locked, expired or no longer a back-office user,
  gets the same `401` with `WWW-Authenticate: Bearer error="invalid_token"`.
- **One session, one token** in the token lists, with the date of the login in `createdAt`. Revoking it, by its id or by
  that of a former token, ends the session at once, without grace period.
- The user is notified by email of the login, with the end of the session, not of the rotations.
- Rate limited per IP (`roadiz_api_cli_rotate` limiter, 30 requests per minute by default, `429` beyond).
- Only hashes of the secrets are stored. During the grace period, the former row also holds the new secret, encrypted
  with a key derived from the former secret, which is not in the database; the next rotation erases it.

### Token creation page {#token-creation-page}

`/rz-admin/cli/tokens` issues a token from the back-office, for a client or an agent that cannot open a browser on
the user's computer: it applies the same rules as the authorization page, including the current password typed again
(`current_password` limiter, shared by both pages: 5 failed attempts per 15 minutes per user by default). An account
without password (single sign-on) must have logged in less than 5 minutes ago instead. The secret is shown once, the
form cannot be submitted twice, and the token is recorded with `"createdFrom": "backoffice"`. The form offers the
read-only and "Without administration" options.

The page is linked from the [token list](#listing-and-revoking-your-tokens) of the back-office. Nobody creates a token
for another user, not even a superadmin, and a token is never edited: to change its rights or expiry, revoke it and
create another one.

### Creating a token from the console

For service accounts and CI jobs, issue a token without a password:

```bash
bin/console api:token:create <username> --name <name> [--expires <days>] [--read-only] [--no-admin]
```

| Option        | Description                                                      |
|---------------|------------------------------------------------------------------|
| `--name`      | Token name, e.g. the machine or the CI job using it (required)   |
| `--expires`   | Lifetime in days, defaults to `token_default_lifetime`           |
| `--read-only` | Refuse every write with this token                               |
| `--no-admin`  | Issue a [token without administration](#tokens-without-administration) |

```bash
bin/console api:token:create ci-bot --name "GitLab CI" --expires 90 --read-only
```

The secret is printed once, on its own line after the success message: copy it into your secret store.

### Read-only tokens

A read-only token is refused (`403 This API token is read-only.`) on every unsafe request (`POST`, `PUT`, `PATCH`,
`DELETE`), with three exceptions: it may [dry run](#writes) a write, revoke itself (`DELETE /api/admin/me/tokens/{id}`
on its own id) and download a documents archive (`POST /api/admin/documents/download`). `/api/admin/capabilities`
reports write attributes as `false` for a read-only token.

### Tokens without administration {#tokens-without-administration}

A token issued without administration (`"administration": false`, `administration=0`, the "Without administration"
checkbox, `--no-admin`) never holds the roles listed in `roadiz_api.admin.administration_roles`, whatever its user's
roles. Give one to an agent or a script that edits content: even a superadmin's token then cannot manage users,
groups, settings, webhooks, realms, translations or node-types, nor read the global history, change the privacy of a
document or the realms of a node, set the retention time of custom form answers or impersonate a user. Sharing saved views
(`ROLE_ACCESS_SHARED_VIEWS`) is editorial and stays granted.

```yaml
# config/packages/roadiz_api.yaml (default list)
roadiz_api:
    admin:
        administration_roles:
            - ROLE_SUPERADMIN
            - ROLE_ACCESS_USERS
            - ROLE_ACCESS_USERS_DELETE
            - ROLE_ACCESS_GROUPS
            - ROLE_ACCESS_SETTINGS
            - ROLE_ACCESS_WEBHOOKS
            - ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS
            - ROLE_ACCESS_REALMS
            - ROLE_ACCESS_REALM_NODES
            - ROLE_ACCESS_TRANSLATIONS
            - ROLE_ACCESS_NODETYPES
            - ROLE_ACCESS_DOCTRINE_CACHE_DELETE
            - ROLE_ACCESS_LOGS
            - ROLE_ACCESS_DOCUMENTS_PRIVACY
            - ROLE_ACCESS_CUSTOMFORMS_RETENTION
            - ROLE_ALLOWED_TO_SWITCH
```

To add the administration roles of your project, list them in `extra_administration_roles`: they complete the list
above. Setting `administration_roles` **replaces** it: every default role you do not copy is granted again to these
tokens, and roles added to the default list by later versions are not taken into account. The list cannot be empty, and
`ROLE_SUPERADMIN` is always part of it.

```yaml
roadiz_api:
    admin:
        extra_administration_roles: [ROLE_PROJECT_ACCOUNTING]
```

- **Enforced once, at authentication**: the security token of the request holds the user's roles with the role
  hierarchy applied, minus every role that is or reaches an administration role. A superadmin's token keeps
  `ROLE_ACCESS_NODES`, `ROLE_ACCESS_DOCUMENTS`… but not `ROLE_SUPERADMIN`, so the hierarchy cannot grant back
  `ROLE_ACCESS_USERS`. A project role grouping `ROLE_ACCESS_NODES` and `ROLE_ACCESS_SETTINGS` is not granted either,
  while `ROLE_ACCESS_NODES` stays.
- **Every decision sees the reduced roles**: `security` expressions, voters (including those reading the token roles,
  such as `GroupVoter`), services voting for the `Actor` of the request, [bulk actions](#bulk-actions) and
  [batch](#batch) operations. An operation needing an administration role answers `403` (and rolls the whole batch
  back), and search groups or lists needing one come back empty.
- **Reported**: `GET /api/admin/me` returns `token.administration` and the reduced `roles`, as does
  `/api/admin/capabilities`; `GET /api/admin/me/tokens` returns `administration` for each token.
- Existing tokens, tokens issued without the option, back-office sessions and JWTs keep every role of their user.
- A project voter that grants a right from the `User` entity (`$token->getUser()->getRoles()`, `isSuperAdmin()`)
  instead of the token roles bypasses the restriction: vote on roles with `isGranted()` or `$token->getRoleNames()`.

### Expiry and lifetime

Every token expires. Its lifetime is requested in days (`expiresIn`, `--expires`), defaults to
`roadiz_api.admin.token_default_lifetime` (30 days) and cannot exceed `roadiz_api.admin.token_max_lifetime`
(90 days). An expired token gets a `401`. Each token records when it was last used (`lastUsedAt`, updated at most once
every 5 minutes).

`api:tokens:purge`, scheduled daily, deletes tokens expired or revoked for more than
`roadiz_api.admin.token_retention_days` days (90 by default), the tokens replaced by a [rotation](#token-rotation) once
their session is over, and the expired authorization codes of the browser login.

### Listing and revoking your tokens

In the back-office, "Personal API tokens" in the user panel (`/rz-admin/api/tokens`) lists the active tokens of the
current user and revokes them after a confirmation. A superadmin does the same for another user from the tab of the same
name on the pages of that user (`/rz-admin/users/edit/{id}/tokens`). These pages show neither the secret nor its hash, refuse an impersonated
session, and apply the rules of the API below. They also work without RoadizRozierBundle, which only adds the links.

```bash
# Active tokens of the current user, most recent first
curl https://example.com/api/admin/me/tokens -H "Authorization: Bearer $API_TOKEN"

# Revoke one of them (204 No Content)
curl -X DELETE https://example.com/api/admin/me/tokens/42 -H "Authorization: Bearer $API_TOKEN"
```

Each token exposes `id`, `name`, `readOnly`, `administration`, `createdFrom` (`password`, `browser`, `web`,
`backoffice`, `console`), `createdAt`, `expiresAt`, `sessionExpiresAt`, `lastUsedAt` and `current` (whether it
authenticates the request). A [browser application session](#web-sessions) is a single token, however often it is renewed:
its `id` and `expiresAt` change, not its `sessionExpiresAt`, and revoking it ends the session. With a refresh cookie, it
is listed until `sessionExpiresAt`, even when `expiresAt` is past.
Revoked and expired tokens are not listed, and tokens of other users answer `404`. Revoking the current token logs the
client out: its next request gets a `401`. A revocation is logged on the user (`/api/admin/users/{id}/logs` for those
who may read them). The dry run change is keyed `users/{userId}/tokens/{id}`, from the token name to `null`.

### Preferences

`/api/admin/me/preferences` stores one opaque JSON object per user for administration clients (list or grid display
per type, visible filters, theme…). The server never reads it: clients own its keys.

```bash
curl https://example.com/api/admin/me/preferences -H "Authorization: Bearer $API_TOKEN"
# {"preferences": {}, "updatedAt": null}

curl -X PUT https://example.com/api/admin/me/preferences -H "Authorization: Bearer $API_TOKEN" \
    -H "Content-Type: application/json" -d '{"preferences": {"theme": "dark"}}'
```

`PUT` replaces the whole document: send `{"preferences": {}}` to clear it. A document that is not a JSON object, or
whose encoded size exceeds `roadiz_api.admin.preferences_max_size` bytes (64 KiB), gets a `422`. Read-only tokens may
read the preferences, not write them. Preferences are deleted with their user.

Keep values JSON-friendly: nested empty objects come back as empty arrays (`{"filters": {}}` is read as
`{"filters": []}`), and an object whose keys are `0`, `1`, `2`… is read as a list, so it is refused at the top level.
Without `If-Match`, writes are last-write-wins: two tabs saving at the same time keep the second document. Send the
`ETag` of the last read in `If-Match` to get a `412` instead (see [Concurrency](#concurrency)).

### Automatic revocation

Every token of a user is revoked when the `User` entity's **password**, **email**, `enabled` (disabling) or `locked`
(locking) changes, whatever writes it (back-office, password reset, `users:password` command, API; a given password is
always a change, even equal to the stored one), and when
two-factor authentication is **activated or disabled** (Core event `UserTwoFactorChangedEvent`, dispatched by
`roadiz/two-factor-bundle`).

::: warning
Revocation relies on Doctrine's unit of work: DQL or SQL updates of the `users` table do not revoke tokens. Account
and credentials expiration dates do not revoke tokens either: expired accounts are refused by the `UserChecker` on
every request instead.
:::

### Why JWT is not accepted

JWTs issued by `/api/token` are stateless until they expire and cannot be revoked one by one, and a session cookie
would bypass read-only tokens and revocation. The `api_admin` firewall therefore only accepts personal tokens, which
are looked up and checked on every request; the startup guard enforces it.

## Security model

- **Back-office users only**: every endpoint requires `ROLE_BACKEND_USER`. The `User` entity is reloaded and checked
  by the `UserChecker` on every request, so a disabled, locked or expired account is refused immediately.
- **Same rights as the back-office**: roles and voters (`NodeVoter`, `NodeTypeFieldVoter`, `DocumentVoter`,
  `FolderVoter`, `TagVoter`…) decide what each request may read, and the user's node chroot restricts nodes to the
  chroot and its descendants. Realms do not restrict these endpoints, as in the back-office. A node or a document the
  user may not read answers `404`, not `403`, and is left out of collections and their totals.
- **Lists are filtered in SQL**: collections, trees, statistics, usage and search groups, and reports apply the default
  rules of the voters (roles, node chroot, document privacy and form attachments) in the query, without calling the
  voter for each item. If your project overrides a voter with per-item rules (for example `NodeVoter::canRead()` by node
  type), those rules apply to item endpoints (`/nodes/{id}`, `/documents/{id}`, `…/usage` subjects) but not to lists:
  items your voter refuses can still be listed and counted.
- **Tokens without administration**: a token may be issued without the administration roles, whatever its user's
  roles, see [Tokens without administration](#tokens-without-administration).
- **Stateless**: no session, no cookie. Each request carries its token. The [refresh cookie](#refresh-cookie) only gives a
  new token, on its own endpoint.
- **Rate limited**: requests are limited per user (whatever the token or IP), with separate budgets. Reads
  (`GET`, `HEAD`, `OPTIONS`) use the `roadiz_api_admin_read` limiter, a sliding window of 600 requests per minute.
  Writes (`POST`, `PUT`, `PATCH`, `DELETE`) use the `roadiz_api_admin_write` limiter, a sliding window of 60
  requests per minute; a `dryRun=1` request counts as a write, since it runs the same checks, and a
  [batch](#batch) of N operations as N writes. A request is counted
  once authenticated, before it is processed: refused ones (`403`, `404`, `422`…) count too. Beyond, a `429` with a
  `Retry-After` header. Exhausting one budget does not affect the other. Costly reads use the
  `roadiz_api_admin_costly` limiter instead of the read one, a sliding window of 30 requests per minute: usage and
  usage counts (`…/usage`, `…/usage_counts`), reports (`/api/admin/reports` and `/api/admin/reports/{key}`), the [activity](#activity),
  exports (`…/export`) and [document downloads](#document-download) (the zip archive `POST` included), any operation
  declaring `roadiz_api.costly: true` (see [Costly operations](#costly-operations)). An on-demand
  [signal evaluation](#signals) also consumes the `roadiz_api_signal_evaluate` limiter, a sliding window of 10
  evaluations per minute.

The limiters use the `cache.rate_limiter` pool (`cache.app` by default): share it between servers and workers.
Raise them in your own configuration if needed, e.g. for a client that dry runs every change before saving it:

```yaml
# config/packages/framework.yaml
framework:
    rate_limiter:
        roadiz_api_admin_read:
            policy: sliding_window
            limit: 1200
            interval: '1 minute'
        roadiz_api_admin_write:
            policy: sliding_window
            limit: 120
            interval: '1 minute'
        roadiz_api_admin_costly:
            policy: sliding_window
            limit: 60
            interval: '1 minute'
        roadiz_api_signal_evaluate:
            policy: sliding_window
            limit: 20
            interval: '1 minute'
```

## Conventions

### Responses

Responses are JSON-LD by default (`application/ld+json`, collections as `hydra:member`, `hydra:totalItems` and
`hydra:view`); send `Accept: application/json` for plain JSON. Null values are always serialized, so a field is never
missing from a response. Select fields with `properties[]`, e.g. `?properties[]=id&properties[]=nodeName`.

Every response under `/api/admin/` and `/api/cli/`, errors included, is sent with `Cache-Control: no-store, private`.

Administration operations (`roadiz_api.admin: true`, a third-party bundle's included) are left out of the project's
public documentation: `/api/docs`, `/api/docs.jsonopenapi` and `api:openapi:export` only describe the public API.
Their JSON-LD contexts are not served either: `/api/contexts/Entrypoint` does not list admin-only resources, and
`/api/contexts/{shortName}` answers `404` for them. Admin responses still reference their context IRI in `@context`;
do not dereference it.

They have their own documentation, for logged-in back-office users (`ROLE_BACKEND_USER`):

- `/rz-admin/api/docs`: Swagger UI. The session only opens the page: to send requests from it,
  issue a token with [`POST /api/cli/token`](#password-login), from the same page, and paste it in **Authorize**;
- `/rz-admin/api/docs.jsonopenapi`: the OpenAPI document, e.g. to generate a typed client.

API clients (command line, agents) read the same document with a personal token, read-only ones included:

```shell
curl 'https://example.com/api/admin/docs.jsonopenapi' -H "Authorization: Bearer $API_TOKEN"
```

It describes the API Platform operations under `/api/admin/`, third-party ones included, except those declaring
`openapi: false`, and the `/api/cli/` endpoints issuing tokens. These URLs answer `404` when the project
sets `api_platform.enable_swagger: false`, and Swagger UI needs the assets of API Platform (`assets:install`).

### Errors

Every error, including authentication failures and unknown routes, is an
[RFC 7807](https://www.rfc-editor.org/rfc/rfc7807) `application/problem+json` document:

```json
{
    "type": "/errors/401",
    "title": "Unauthorized",
    "status": 401,
    "detail": "Unauthorized"
}
```

An invalid, expired or revoked token also gets a
`WWW-Authenticate: Bearer error="invalid_token",error_description="Invalid credentials."` header.

Symfony logs every uncaught HTTP exception below `500` at the `error` level on the `request` channel
(`request.ERROR`), including the expected refusals of the API: `403` (a read-only token writing, a missing right) and
`422` (validation). To keep them out of your error alerts, lower their level per exception class in the framework
configuration (`log_level` is a PSR-3 level; subclasses match too):

```yaml
# config/packages/framework.yaml
framework:
    exceptions:
        Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException:
            log_level: info
        Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException:
            log_level: info
        ApiPlatform\Validator\Exception\ValidationException:
            log_level: info
```

The mapping applies to the whole application, not only to `/api/admin/`.

### Writes {#writes}

These rules apply to every write (`POST`, `PUT`, `PATCH`, `DELETE`) of the [endpoint reference](#endpoint-reference),
whose sections only give what differs.

- **`404`, then `403`**: an item the user may not read (e.g. a node outside the chroot) is a `404`, as an unknown one. A
  readable item the user may not change is a `403`. Invalid values are a `422`, with violations by property.
- **Answer**: `200` with the item as its `GET` returns it, and its `ETag` when it has one (see
  [Concurrency](#concurrency)); `204` for a deletion, `201` for a creation. A created item comes without `ETag`: read it
  with its `GET`. A part of an item (a translation, a URL alias, an attribute value or a realm of a node) is answered as
  the whole item, with its `ETag`.
- **Dry run**: with `?dryRun=1`, a write runs its checks, `If-Match` included, and writes nothing. It answers the error
  of the real request, or `200` with the planned `changes`, `{"from", "to"}` by property path, and `warnings`, which do
  not block the write:

  ```json
  {"changes": {"nodes/12/visible": {"from": true, "to": false}}, "warnings": []}
  ```

  These writes have no dry run, they ignore the parameter and write: `PUT /api/admin/me/preferences`, the
  [inbox](#inbox) marks and the `subscribe`, `mute` and `evaluate` of a [signal](#signals). Neither has
  `POST /api/admin/documents/download`, which writes nothing.
- **Read-only tokens** may only dry run (`403` otherwise), so a write without dry run is refused to them. See
  [Read-only tokens](#read-only-tokens) for the exceptions.
- **[Tokens without administration](#tokens-without-administration)**: where reading needs an administration role
  (groups, settings, realms, webhooks, node-type decorators…), collections, creations, imports and exports are a `403`,
  items (and the export of a group) a `404`. Dry runs are refused too.
- **Secrets are write-only**: no response, dry run, violation, log entry or ETag holds the value of a password, a
  webhook secret, a secret setting or a custom form webhook configuration. A dry run always reports a given one as
  `{"from": null, "to": null}`, whether it equals the stored one or not.

### Concurrency {#concurrency}

An item that can be written (`/api/admin/nodes/{id}`, `/api/admin/me/preferences`…) is sent with a strong `ETag`:
`GET` answers it, and so does a write answering the item (`200` or `201`). The ETag of a write is that of the item
read again after it, as the next `GET` with the same query parameters answers it, even when the response body
differs (e.g. node ancestors labelled in the default locale). A dry run, a `204`, another document (the `node` and
`redirections` of a move) or a created item (`POST /tags`, `POST /nodes/{id}/children`, a duplicate…, read with its own
`GET`) carries none. Send the last ETag back in `If-Match` with the next write on the item, its sub-resources included
(`PATCH`, `PUT`, `DELETE`, `POST …/{id}/{verb}`, `…/{id}/translations/{locale}`):

```bash
curl -i 'https://example.com/api/admin/nodes/12' -H "Authorization: Bearer $API_TOKEN"
# ETag: "Xr1zQ0mH2qk5d9tLw3c8aB"
curl -X PATCH 'https://example.com/api/admin/nodes/12' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' -H 'If-Match: "Xr1zQ0mH2qk5d9tLw3c8aB"' \
    -d '{"visible": false}'
```

- When the item changed since it was read, the write is refused with a `412` problem: read the item again, merge,
  then retry. A dry run checks `If-Match` too.
- Without `If-Match`, the last write wins. `If-Match: *` always matches; a weak `W/"…"` form of the ETag (added by a
  compressing proxy) is accepted.
- An item the user may not read is still a `404`, never a `412`. An item gone between the read check and the
  precondition is a `412`.
- The check and the write are not atomic, nothing is locked: two writes sent at the same time with the same valid
  ETag may both succeed, the last one winning.
- Saved views, their signals, inbox entries and your tokens have no ETag: their counts, statuses, producer updates
  and `lastUsedAt` change without any write, so `If-Match` would fail for no reason.
- The ETag of a document leaves out its `thumbnailUrl`: the signed preview URL of a private image changes at each
  read. The ETag of a node leaves out its `addresses`, which change with its
  ancestors, its `website`, which changes with time, and its `translationState`, which changes with its blocks.
- The ETag is computed from the item as `GET` returns it in plain JSON, whatever the format and `properties[]`. It
  depends on what the user may read and on the query parameters the item reads (e.g. `locale` for the ancestors of a
  node): read and write with the same ones.
- Other operations ignore `If-Match`. Responses of other reads may carry API Platform's `ETag` (a hash of the
  response body): it is not checked by any write.

A third-party admin resource gets the same behaviour without configuration: each unsafe item operation
(`Put`, `Patch`, `Delete`, `POST /{id}/{verb}`) is given `roadiz_api.etag: {item: <Get name>}`, the item `Get` of the
same class whose `uriTemplate` (same variable names) is the longest prefix of its own. Declare it to name another
`Get` of the class, or set `roadiz_api.etag: false` to disable it, e.g. when the item has values that change without
any write (counts or dates computed at read time, signed URLs, flags about the current request):

```yaml
admin_events_archive:
    class: ApiPlatform\Metadata\Post
    uriTemplate: /admin/events/{id}/archive
    extraProperties:
        roadiz_api.etag: false
```

When only a few top-level properties change at read time, such as a signed URL, leave them out of the hash
instead, on the item `Get`: its writes keep their ETag.

```yaml
admin_events_get:
    class: ApiPlatform\Metadata\Get
    uriTemplate: /admin/events/{id}
    extraProperties:
        roadiz_api.etag: { ignore: [ticketingUrl] }
```

The check calls the provider of the `Get` again, before the write processor: an operation that deserializes the
request into the item itself (no `input` DTO) would compare the modified item. Use an `input` DTO, as the bundle does.

### Pagination

Collections are paginated with `page` and `itemsPerPage`. The default page size is your API Platform
`pagination_items_per_page`; `itemsPerPage` is capped by the operation's `paginationMaximumItemsPerPage` (your API
Platform default, else 100).

```bash
curl 'https://example.com/api/admin/nodes?itemsPerPage=5&page=2' -H "Authorization: Bearer $API_TOKEN"
```

### Capabilities and versioning

`GET /api/admin/capabilities` tells a client what the current token may do, so it can adapt before trying:

- without parameter: the effective roles (those of the token: reduced for a
  [token without administration](#tokens-without-administration)) and the subject-less node attributes `SEARCH`,
  `READ_AT_ROOT` and `CREATE_AT_ROOT`;
- with `?node={id}`: the node voter attributes on that node (`READ`, `READ_LOGS`, `CREATE`, `DUPLICATE`,
  `EDIT_CONTENT`, `EDIT_SETTING`, `EDIT_STATUS`, `EDIT_TAGS`, `EDIT_REALMS`, `EDIT_ATTRIBUTE`, `DELETE`, and since
  `0.14.0` `EDIT_BASE_CONTENT`, `PUBLISH`, `UNPUBLISH`, `ARCHIVE`, `UNDELETE`, `MOVE`, `EDIT_HOME`, `TRANSTYPE`,
  `TRANSLATE`), or a `404` when the node is not readable. Moving a node also needs `CREATE` on its destination.

`creatable` lists what the token may create, to offer "Create…" actions (both lists are empty for a read-only token):

- `nodeTypes`: without parameter, the visible node-types if `CREATE_AT_ROOT` is granted (as the back-office creation
  form); with `?node={id}`, the node-types proposed for its children (`children-nodes` fields the user may view, and
  stack types, as the back-office tree) allowed by its node-type `allowedChildren`, if `CREATE` is granted on the
  node. Sorted by name; empty when none is creatable. Like the proposed types, this list is a hint: an allowed type
  missing from it can still be created (see [Node creation](#node-creation)).
- `entities`: without parameter, the entities created without a parent whose creation role the user holds:
  `attribute_groups` and `attributes` (`ROLE_ACCESS_ATTRIBUTES`), `custom_forms` (`ROLE_ACCESS_CUSTOMFORMS`),
  `documents` and `folders` (`ROLE_ACCESS_DOCUMENTS`), `groups` (`ROLE_ACCESS_GROUPS`), `node_type_decorators`
  (`ROLE_ACCESS_NODETYPES`), `realms` (`ROLE_ACCESS_REALMS`), `setting_groups` and `settings`
  (`ROLE_ACCESS_SETTINGS`), `tags` (`ROLE_ACCESS_TAGS`), `translations` (`ROLE_ACCESS_TRANSLATIONS`), `users`
  (`ROLE_ACCESS_USERS`) and `webhooks` (`ROLE_ACCESS_WEBHOOKS`); empty with `?node={id}`.

```json
{
    "apiVersion": "0.37.0",
    "extensions": [],
    "roles": ["ROLE_BACKEND_USER", "ROLE_ACCESS_NODES"],
    "node": null,
    "attributes": {
        "SEARCH": true,
        "READ_AT_ROOT": true,
        "CREATE_AT_ROOT": false
    },
    "creatable": {
        "nodeTypes": [],
        "entities": ["documents", "folders", "tags"]
    }
}
```

`apiVersion` (semantic versioning) is the version of the administration API contract, also returned by
`/api/admin/me`: check it from your scripts. The attribute list is versioned by it.

Since `0.26.0`, both endpoints also return `extensions`: the bundles extending the administration API, sorted by
`name`, each with its own contract `version` and `creatable`, the keys of the entities the token may create through it
(sorted; empty for a read-only token and with `?node={id}`). It is empty when no bundle declares an extension.

```json
"extensions": [
    {"name": "events_api", "version": "1.0.0", "creatable": ["events", "places"]}
]
```

### Declaring a bundle extension {#extensions}

A bundle adding admin resources declares itself with a service implementing `AdminExtensionInterface`
(autoconfigured, experimental): `getName()` is a stable snake_case key, unique among the extensions (a duplicate is
an error); `getVersion()` is the semantic version of the bundle's own admin contract, bumped when its resources change
(`apiVersion` only versions Roadiz's); `getCreatableEntities()` returns the entities the actor may create, checking
roles with `ActorAuthorizationChecker`, never the security token of the request. It is not called for a read-only
token. Domain settings stay in the bundle's own endpoints.

```php
use RZ\Roadiz\ApiBundle\Admin\Extension\AdminExtensionInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

final readonly class EventsAdminExtension implements AdminExtensionInterface
{
    public function __construct(private ActorAuthorizationChecker $authorizationChecker)
    {
    }

    public function getName(): string
    {
        return 'events_api';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getCreatableEntities(Actor $actor): array
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_EVENTS') ? ['events', 'places'] : [];
    }
}
```

### Back-office context {#context}

`GET /api/admin/context` describes the website and its back-office to a client, whatever the back-office user: only the
menu depends on the token. The user is described by `/api/admin/me`, its rights by `/api/admin/capabilities`.

```json
{
    "site": {"name": "My website", "mainColor": "#e4002b"},
    "features": {"rozier": true, "solr": true, "twoFactor": true, "users": false},
    "urls": {"forceLocale": false, "forceLocaleWithUrlAliases": false},
    "menu": [
        {
            "key": "nodes",
            "label": "Nodes",
            "listing": null,
            "filters": {},
            "link": null,
            "children": [
                {
                    "key": "draft_nodes",
                    "label": "Draft nodes",
                    "listing": "RZ\\Roadiz\\CoreBundle\\Entity\\Node",
                    "filters": {"status": ["draft"]},
                    "link": "/rz-admin/nodes/drafts",
                    "children": []
                }
            ]
        }
    ]
}
```

- `site`: the `site_name` and `main_color` settings, `null` when not set (or not a CSS color).
- `features`: optional Roadiz bundles, `true` when installed: the Rozier back-office (`rozier`), Solr search (`solr`),
  two-factor authentication (`twoFactor`) and public user accounts (`users`). Bundles extending the administration API
  are in `extensions` of `/api/admin/me`.
- `urls`: when the path of a node-source starts with its language (`overrideLocale`, else `locale`, see
  `/api/admin/translations`). With `forceLocale` (`roadiz_core.forceLocale`), always. Otherwise never in the default
  translation; in the others, for a path without URL alias and for the home page, and with
  `forceLocaleWithUrlAliases` for a path with a URL alias too. A project may still change its paths
  (`NodesSourcesPathGeneratingEvent`).
- `menu`: entries the token holds one of the roles of (a section left without any child is removed), in the order of the
  back-office. `label` is in the language of the user, else in the default one of the website. `listing` is a `key` of
  [`/api/admin/listings`](#listings), to open with `filters` as query parameters; it is `null` for an entry without
  listing, or whose listing the token may not read. `link` is the page of the entry in Rozier, or any URL, `null`
  without one: identify an entry by its `key` and `listing`, not by its `link`.

#### Adding menu entries {#menu-entries}

The entries of `roadiz_rozier.entries` are in the menu when Rozier is installed. Rozier pages know their listing; name
the one of your own entry with `listing` and `filters`:

```yaml
# config/packages/roadiz_rozier.yaml
roadiz_rozier:
    entries:
        articles:
            name: articles
            route: admin_article_list
            icon: uk-icon-paper-plane
            roles: [ROLE_ACCESS_NODES]
            listing: RZ\Roadiz\CoreBundle\Entity\Node
            filters: { nodeType: [Article] }
```

A bundle or a project adds entries without Rozier with a service implementing `BackofficeMenuProviderInterface`
(`roadiz/core-bundle`, autoconfigured, experimental). They are not displayed in the Rozier menu:

```php
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuEntry;
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuProviderInterface;

final readonly class EventsMenuProvider implements BackofficeMenuProviderInterface
{
    public function getMenuEntries(): iterable
    {
        // Label: a translation key of the `messages` domain.
        yield new BackofficeMenuEntry('events', 'events.menu', ['ROLE_ACCESS_EVENTS'], Event::class);
    }
}
```

Return every entry, with its roles: the endpoint filters them. Entries sharing a key are not merged: the one of the
provider with the highest tag priority (`#[AsTaggedItem(priority: 10)]`) replaces the others. Roles only hide an entry:
protect the page and the listing it opens as well.

### Conventions for bundle authors {#bundle-conventions}

A bundle adding administration operations follows these conventions, so that a client handles its resources as the
core ones. Core resources adopt them as their write operations arrive.

#### Translation writes {#translation-writes}

The translations of an entity are written one locale at a time, under its item path:

| Method   | Path                                           | Effect                                                         |
|----------|------------------------------------------------|----------------------------------------------------------------|
| `GET`    | `/api/admin/{resource}/{id}/translations`      | Lists the translations, default locale first                   |
| `PATCH`  | `/api/admin/{resource}/{id}/translations/{locale}` | Creates the translation when missing (`201`), else updates it (`200`) |
| `DELETE` | `/api/admin/{resource}/{id}/translations/{locale}` | Deletes the translation (`204`)                                |

- `PATCH` takes `application/merge-patch+json`: an absent property is unchanged, so a field added later is never
  erased. There is no `PUT`. Both answers return the parent item, as its `GET`.
- `{locale}` is a locale Roadiz offers (`fr`, `fr_CA`, `zh_Hant_TW`, `es_419`). A locale unknown to the site is a `404`;
  a disabled one is a `422` on `PATCH`, its translation stays deletable.
- `DELETE` on the default locale is a `422`; a missing translation is a `404`.
- Writes accept `?dryRun=1` (`roadiz_api.dry_run: true`) and report their changes as `translations/{locale}/{field}`,
  or as the application service checking them reports them (e.g. `documents/{id}/translations/{locale}/{field}`).
- Rights are voted on the parent entity (its `EDIT` or `TRANSLATE` attribute), not on the translation.

Node sources are the exception: a node source is a first-class entity, with its own identifier, versions and URL, so
it stays under `/api/admin/nodes/{id}/sources/{locale}`.

#### Long-running operations {#async-operations}

An operation that only queues work (an import, a synchronisation with a third-party service) dispatches a Messenger
message and answers `202 Accepted` (declare `status: 202`) with what it queued, as the [Solr reindex](#solr-reindex):

```json
{
    "status": "queued",
    "dryRun": false,
    "queued": ["ticketing"]
}
```

With `?dryRun=1` (`roadiz_api.dry_run: true`), it only checks that the work can run, queues nothing and answers `200`
with `"status": "checked"`. The message carries the requesting user's identifier, never a service property.

There is no job resource to poll. The handler reports the outcome through the existing mechanisms:

- a log with the entity in its context (`['entity' => $entity]`), listed in its history (see
  [Adding logs to your entity](#adding-logs-to-your-entity));
- an inbox entry for the requesting user when the outcome needs attention, such as a failure, resolved by the next
  success (see [Adding an inbox producer](#adding-an-inbox-producer)).

#### Costly operations {#costly-operations}

A read that aggregates many rows or sends files (usage counts, reports, exports, downloads) declares
`roadiz_api.costly: true` in its `extraProperties`: it then consumes the `roadiz_api_admin_costly` limiter instead of
the read or write one, whatever its method (see [Security model](#security-model)). Operations generated by the `usage`
behaviour are costly already.

```yaml
extraProperties:
    roadiz_api.admin: true
    roadiz_api.costly: true
```

#### Automatic webhooks {#bundle-automatic-webhooks}

Core triggers the automatic webhooks on node, tag and document changes. To trigger them when your own entities
change, call `AutomaticWebhookDispatcher` from a listener of your events (see
[Automatic webhooks](../site-configuration/application-services.md#automatic-webhooks)).

## Testing the API with Bruno {#bruno}

The Roadiz development repository ships a [Bruno](https://www.usebruno.com/) collection with at least one request for
each endpoint below. It is written in YAML (OpenCollection): use Bruno 3.1.0 or later.

1. Open the `bruno/Roadiz development app` folder as a collection, and allow its scripts to run if Bruno asks.
2. Choose the `Local Dev` environment, check `baseUrl` and fill in the `username` and `password` secrets of a
   back-office user.
3. Send `Admin API / Session / CLI token`: the token is saved in `apiToken` and sent by the other requests. It is
   read-only; send `CLI token (writes)` before a real write.

Lists save the id of their first item in a variable (`nodeId`, `documentId`…), creations that of the new item. Deletions
and other writes hard to undo send `dryRun=1`: disable the parameter to run them. To run the reads and dry runs from a
terminal:

```bash
cd "bruno/Roadiz development app"
npx @usebruno/cli run "Admin API" -r --env "Local Dev" --exclude-tags write \
    --env-var username="$ROADIZ_USER" --env-var password="$ROADIZ_PASSWORD"
```

`tests/Api/Admin/BrunoCollectionTest.php` lists the operations without a request, and the requests without an operation:
add the request with the endpoint.

## Endpoint reference

To map the screens of a back-office application to these endpoints, see
[Building a back-office client](./api-bundle-backoffice-client.md).

All endpoints are `GET` unless stated otherwise and require a personal token, except `POST /api/cli/token`,
`POST /api/cli/token/exchange` and the signed `GET /api/admin/documents/{id}/preview`. The
`/api/cli/token` endpoints have no dry run. The other writes follow the [same rules](#writes), `?dryRun=1` included: the table only gives what differs.

| Method | Path                                                     | Required right                     | Notes                                                                                                   |
|--------|----------------------------------------------------------|------------------------------------|---------------------------------------------------------------------------------------------------------|
| POST   | `/api/cli/token`                                         | password (+ 2FA code)              | Issues a personal token, see [Password login](#password-login)                      |
| POST   | `/api/cli/token/exchange`                                | authorization code (PKCE), no token | Exchanges the code of a browser login for a token, once, see [Browser login](#browser-login) |
| POST   | `/api/cli/token/rotate`                                  | browser application token          | Exchanges the token for a new one of the same session, see [Token rotation](#token-rotation) |
| POST   | `/api/cli/token/refresh`                                 | refresh cookie, no token           | Gives a new token of the same session to a same-site browser application, see [Refresh cookie](#refresh-cookie) |
| GET    | `/api/admin/me`                                          | any token                          | User id and username, effective roles, `chroot`, `apiVersion`, `extensions`, current `token` (id, name, readOnly, administration, expiresAt), `inbox` (unread) |
| GET    | `/api/admin/docs.jsonopenapi`                            | any token                          | OpenAPI document of these operations                                                                                                                           |
| GET    | `/api/admin/me/tokens`                                   | `ROLE_BACKEND_USER`                | Active tokens of the current user                                                                       |
| GET    | `/api/admin/me/tokens/{id}`                              | owner                              | `404` for another user's, revoked or expired token                                                     |
| DELETE | `/api/admin/me/tokens/{id}`                              | owner                              | `204`, logged; a read-only token may only revoke itself                                                  |
| GET    | `/api/admin/capabilities`                                | `ROLE_BACKEND_USER`                | `?node={id}` for node attributes; `creatable` node-types and entities; `extensions`                    |
| GET    | `/api/admin/context`                                     | `ROLE_BACKEND_USER`                | Site name and color, installed features, URL language rules and back-office menu, see [Back-office context](#context) |
| GET    | `/api/admin/me/inbox`, `/api/admin/me/inbox/{id}`        | owner (else `404`)                 | Inbox entries of the current user, see [Inbox](#inbox)                                                  |
| GET    | `/api/admin/me/inbox/summary`                            | any token                          | `unread` count of the current user, also in `/api/admin/me` (`inbox.unread`)                            |
| POST   | `/api/admin/me/inbox/{id}/read`, `…/unread`, `…/archive` | owner (else `404`), writable token | `200` with the entry; refused to read-only tokens (`403`)                                               |
| POST   | `/api/admin/me/inbox/read-all`                           | writable token                     | Marks every entry of the current user as read; `200` with the summary                                   |
| GET    | `/api/admin/me/preferences`                              | any token                          | Back-office preferences of the current user, see [Preferences](#preferences)                            |
| PUT    | `/api/admin/me/preferences`                              | writable token                     | Replaces them; `422` beyond `roadiz_api.admin.preferences_max_size`                                     |
| GET    | `/api/admin/translations`, `/api/admin/translations/{id}` | `ROLE_BACKEND_USER`               | Available or not, default translation first                                                             |
| POST, PATCH, DELETE | `/api/admin/translations[/{id}]`, `POST /api/admin/translations/{id}/make_default` | `TranslationVoter` (`CREATE`, `EDIT`, `DELETE`, `MAKE_DEFAULT`: `ROLE_ACCESS_TRANSLATIONS`) | Translation writes, see [Translations](#translations) |
| GET    | `/api/admin/node_types`, `/api/admin/node_types/{name}`  | `ROLE_ACCESS_NODES`                | Node-type schemas, decorators applied, fields filtered by `NodeTypeFieldVoter::VIEW`                    |
| GET    | `/api/admin/node_types/{name}/parents`                   | `ROLE_ACCESS_NODES`                | Node-types proposing it as children, and whether the user may create at the root, see [Creation places](#creation-places) |
| GET    | `/api/admin/node_types/{name}/fields/{field}/candidates` | `ROLE_ACCESS_NODES`                | Values a relation field accepts (`id`, `label`, `labelLocale`), `?search=`                                             |
| GET    | `/api/admin/node_types/export/{type}`                    | `ROLE_ACCESS_NODETYPES`            | Every node-type as the back-office exports it, as an attachment: `documentation` (zip of Markdown pages) or `typescript` (`.d.ts` declarations); costly |
| GET    | `/api/admin/node_type_decorators`, `/api/admin/node_type_decorators/{id}` | `NodeTypeDecoratorVoter::READ` (`ROLE_ACCESS_NODETYPES`) | Node-type decorators (`?nodeType=`, `?property=`), see [Node-type decorators](#node-type-decorators) |
| POST, PATCH, DELETE | `/api/admin/node_type_decorators[/{id}]`            | `NodeTypeDecoratorVoter` (`CREATE`, `EDIT`, `DELETE`) | Decorator writes, see [Node-type decorators](#node-type-decorators) |
| GET    | `/api/admin/nodes`                                       | `NodeVoter::SEARCH`                | Readable nodes of any status but `deleted`, sorted by id, see [filters](#node-filters)                 |
| GET    | `/api/admin/nodes/{id}`                                  | `NodeVoter::READ` (else `404`)     | Node, node-sources and their field values                                                               |
| PATCH  | `/api/admin/nodes/{id}`                                  | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_CONTENT`, then a right per setting | Update the node settings, see [Node settings](#node-settings) |
| DELETE | `/api/admin/nodes/{id}`                                  | `NodeVoter::READ` (else `404`), `NodeVoter::DELETE` on each node | Move the node and its descendants to the trash (`?placements=1`: its placements too), see [Node status and trash](#node-status-and-trash) |
| POST   | `/api/admin/nodes/trash/empty`                           | `NodeVoter::EMPTY_TRASH`           | Remove the deleted nodes for good, `?limit=` (`?dryRun=1` warns about kept chroots), see [Node status and trash](#node-status-and-trash) |
| POST   | `/api/admin/nodes`                                       | `NodeVoter::CREATE_AT_ROOT`        | Create a node at the root, see [Node creation](#node-creation)                                          |
| POST   | `/api/admin/nodes/{id}/children`                         | `NodeVoter::READ` (else `404`), `NodeVoter::CREATE` | Create a node under the node, see [Node creation](#node-creation) |
| POST   | `/api/admin/nodes/{id}/move`                             | `NodeVoter::READ` (else `404`), `NodeVoter::MOVE`, `NodeVoter::CREATE` on the parent | Move the node, see [Node move](#node-move) |
| POST   | `/api/admin/nodes/{id}/duplicate`                        | `NodeVoter::READ` (else `404`), `NodeVoter::DUPLICATE`, `NodeVoter::CREATE` on the parent | Duplicate the node and its children, see [Node duplication](#node-duplication) |
| POST   | `/api/admin/nodes/{id}/placements`                       | `NodeVoter::READ` (else `404`), `NodeVoter::CREATE` | Place a shared block under the node, see [Shared block writes](#shared-block-writes) |
| POST   | `/api/admin/nodes/{id}/share`                            | `NodeVoter::READ` (else `404`), `NodeVoter::MOVE`, `NodeVoter::CREATE` on both parents | Make a shared block of the node, see [Shared block writes](#shared-block-writes) |
| POST   | `/api/admin/nodes/{id}/unpack`                           | `NodeVoter::READ` (else `404`), `NodeVoter::DELETE`, `NodeVoter::DUPLICATE` on the shared block | Replace a placement by a copy of its shared block, see [Shared block writes](#shared-block-writes) |
| POST   | `/api/admin/nodes/{id}/transtype`                        | `NodeVoter::READ` (else `404`), `NodeVoter::TRANSTYPE` | Change the node-type of the node (`?dryRun=1` lists the warnings), see [Node transtype](#node-transtype) |
| POST   | `/api/admin/nodes/{id}/translate`                        | `NodeVoter::READ` (else `404`), `NodeVoter::TRANSLATE` on each node | Translate the node, with its `blocks` or its descendants (`offspring`) (`?dryRun=1` lists the warnings), see [Node translation](#node-translation) |
| PUT    | `/api/admin/nodes/{id}/tags`                             | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_TAGS` | Replace the node tags, see [Node tags](#node-tags) |
| POST   | `/api/admin/nodes/{id}/attribute_values`                 | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_ATTRIBUTE` | Add an attribute to the node, see [Node attributes](#node-attributes) |
| PATCH, DELETE | `/api/admin/nodes/{id}/attribute_values/{attributeValue}` | as above, value of the node (else `404`) | Set or reset its value by locale and its realm, or remove it |
| POST   | `/api/admin/nodes/{id}/attribute_values/{attributeValue}/move` | as above                     | Move it among the attribute values of the node                                                         |
| POST   | `/api/admin/nodes/{id}/realms`                           | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_REALMS` | Make the node join a realm, see [Node realms](#node-realms) |
| DELETE | `/api/admin/nodes/{id}/realms/{realmNode}`               | as above, realm node of the node (else `404`) | Make the node leave a realm                                                              |
| POST   | `/api/admin/nodes/{id}/{transition}`                     | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_CONTENT`, then the transition rights | `publish`, `reject`, `review`, `archive`, `unarchive` or `undelete` (`?recursive=1`), see [Node status and trash](#node-status-and-trash) |
| GET    | `/api/admin/nodes/{id}/sources/{locale}`                 | `NodeVoter::READ` (else `404`)     | Node-source in one translation, its fields and URL aliases, see [Node-sources](#node-sources)          |
| PATCH  | `/api/admin/nodes/{id}/sources/{locale}`                 | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_CONTENT`, then a right per change | Update the node-source fields, see [Node-sources](#node-sources) |
| DELETE | `/api/admin/nodes/{id}/sources/{locale}`                 | `NodeVoter::READ` (else `404`), `NodeVoter::DELETE` | Delete one translation of the node, never the last one, see [Node-sources](#node-sources) |
| POST, PATCH, DELETE | `/api/admin/nodes/{id}/sources/{locale}/url_aliases[/{aliasId}]` | `NodeVoter::READ` (else `404`), `NodeVoter::EDIT_CONTENT`, then `EDIT_BASE_CONTENT` | Add, change or remove a URL alias of the node-source, see [URL aliases](#url-aliases) |
| GET    | `/api/admin/tree`                                        | `NodeVoter::READ_AT_ROOT`          | Root nodes and children down to `?depth=` (default 1); refused to chrooted users                        |
| GET    | `/api/admin/nodes/{id}/tree`                             | `NodeVoter::READ` (else `404`)     | Node and children down to `?depth=` (default 1, 0 for none)                                            |
| GET    | `/api/admin/nodes/{id}/children`                         | `NodeVoter::READ` (else `404`)     | Paginated children as tree nodes, by position; `?depth=` (default 0), also lists stack children         |
| GET    | `/api/admin/nodes/{id}/export`                           | `NodeVoter::READ` (else `404`)     | Node and descendants down to `?depth=` (default 1) as node items, `?locale[]=`, see [Node export](#node-export) |
| GET    | `/api/admin/nodes/export/csv`                            | `NodeVoter::SEARCH`                | Node-sources of the listed nodes as CSV (same filters as `/api/admin/nodes`, chroot included), formulas escaped; costly, see [CSV export](#node-csv-export) |
| GET    | `/api/admin/nodes/{id}/translation_diff`                 | `NodeVoter::READ` (else `404`)     | State of each field between the node-sources of `?from=` and `?to=`, see [Translation diff](#translation-diff) |
| GET    | `/api/admin/node_sources/{id}/preview-url`               | `NodeVoter::READ` on its node (else `404`), `EDIT_CONTENT` (else `403`) | Preview URL with a preview JWT; refused to read-only tokens and chrooted users, see [Preview URL](#preview-url) |
| GET    | `/api/admin/documents`                                   | `ROLE_ACCESS_DOCUMENTS`            | Readable documents, private ones included, sorted by id, see [filters](#document-filters)               |
| GET    | `/api/admin/documents/{id}`                              | `DocumentVoter::READ` (else `404`) | Document, its translated metadata and folders; `READ_PRIVATE` too for a private document                |
| GET    | `/api/admin/documents/{id}/preview`                      | signed URL (else `403`), no token  | WebP preview of a private image, from its `thumbnailUrl`, see [Documents](#documents-folders-and-tags) |
| GET    | `/api/admin/documents/{id}/usage`                        | `DocumentVoter::READ` (else `404`) | Node-sources, tags, attributes and custom form answers holding the document, see [Usage](#usage)       |
| GET    | `/api/admin/documents/{id}/download`                     | `DocumentVoter::READ` (else `404`), `DOWNLOAD` | File of the document, as an attachment, see [Document download](#document-download) |
| POST   | `/api/admin/documents/download`                          | each document as above             | Zip archive of the files of `ids`, all or nothing, see [Document download](#document-download)         |
| POST   | `/api/admin/documents`                                   | `DocumentVoter::CREATE`, `FolderVoter::ATTACH` on the folder | Uploads a file (`multipart/form-data`), never in a batch, see [Document creations](#document-creation) |
| POST   | `/api/admin/documents/import`, `/api/admin/documents/embed` | as above                        | Creates documents from a file URL or a media platform page, never in a batch, see [Document creations](#document-creation) |
| PATCH  | `/api/admin/documents/{id}`                              | `DocumentVoter::EDIT`, then each changed value | Edits the metadata, see [Document edits](#document-edits) |
| POST   | `/api/admin/documents/{id}/file`                         | `DocumentVoter::EDIT`              | Replaces the file (`multipart/form-data`), never in a batch, see [Document edits](#document-edits) |
| GET, PATCH | `/api/admin/documents/{id}/translations[/{locale}]`  | `DocumentVoter::READ` (else `404`), `EDIT` to write | Reads all the translations, writes the one of `locale`, see [Translation writes](#translation-writes) |
| DELETE | `/api/admin/documents/{id}`                              | `DocumentVoter::DELETE`            | Delete a document and its raw copy (`?dryRun=1` checks only, with a warning when still used), see [Document deletion](#document-deletion) |
| GET    | `/api/admin/folders`, `/api/admin/folders/{id}`          | `FolderVoter::READ`                | Document folders, `?search=`, `?parent=`, `?visible=`, `?locked=`                                                                |
| POST, PATCH, DELETE | `/api/admin/folders[/{id}[/children\|/move\|/translations/{locale}]]`, `PUT /api/admin/documents/{id}/folders` | `FolderVoter` (`CREATE`, `EDIT`, `DELETE`, `MOVE`), `DocumentVoter::EDIT` | Folder writes, see [Folder writes](#folder-writes) |
| GET    | `/api/admin/tags`, `/api/admin/tags/{id}`                | `TagVoter::READ`                   | Tags, `?search=`, `?parent=`, `?visible=`, `?locked=`; the item holds the documents of its translations                          |
| POST, PATCH, DELETE | `/api/admin/tags[/{id}[/children\|/move\|/translations/{locale}]]` | `TagVoter` (`CREATE`, `EDIT`, `DELETE`) | Tag writes, see [Tag writes](#tag-writes) |
| GET    | `/api/admin/attributes`, `/api/admin/attributes/{id}`, `/api/admin/attribute_groups`, `/api/admin/attribute_groups/{id}` | `AttributeVoter::READ` (`ROLE_ACCESS_ATTRIBUTES`) | Attributes (`?search=`, `?group=`) and attribute groups (`?search=`); the attribute item holds its documents |
| POST, PATCH, DELETE | `/api/admin/attributes[/{id}[/translations/{locale}]]`, `/api/admin/attribute_groups[/{id}[/translations/{locale}]]`, `POST /api/admin/attributes/import` | `AttributeVoter` (`CREATE`, `EDIT`, `DELETE`) | Attribute writes and import, see [Attribute writes](#attribute-writes) |
| GET    | `/api/admin/attributes/export`                           | `ROLE_ACCESS_ATTRIBUTES`           | Every attribute in the back-office JSON format, see [Attribute writes](#attribute-writes)               |
| GET    | `/api/admin/custom_forms`, `/api/admin/custom_forms/{id}` | `CustomFormVoter::READ` (`ROLE_ACCESS_CUSTOMFORMS`) | Custom forms (`?search=`) with their translations, webhook (configuration values never exposed) and `answerCount` (not part of the ETag); the item lists its fields |
| POST, PATCH, DELETE | `/api/admin/custom_forms[/{id}[/duplicate\|/webhook\|/translations/{locale}]]` | `CustomFormVoter` (`CREATE`, `EDIT`, `EDIT_RETENTION`, `DELETE`, `DUPLICATE`, `EDIT_WEBHOOK`) | Custom form writes, see [Custom form writes](#custom-form-writes) |
| GET    | `/api/admin/custom_form_fields/{id}`                     | `CustomFormVoter::READ` on its custom form (else `404`) | A custom form field with its translations and `crmMapping`                          |
| POST, PATCH, DELETE | `POST /api/admin/custom_forms/{id}/fields`, `/api/admin/custom_form_fields/{id}[/move\|/translations/{locale}]` | `CustomFormVoter` (`EDIT`, `CREATE`, `DELETE`, `EDIT_WEBHOOK` for `crmMapping`) | Custom form field writes, see [Custom form writes](#custom-form-writes) |
| GET    | `/api/admin/custom_forms/{id}/answers`, `/api/admin/custom_form_answers/{id}` | `CustomFormVoter::READ` on the custom form (else `404`), `CustomFormAnswerVoter::READ` (`ROLE_ACCESS_CUSTOMFORMS`) | Answers (`?locale=`, `?processed=`, `?submittedAt[after\|before]=`), the item with its values, see [Custom form answers](#custom-form-answers) |
| POST, DELETE | `/api/admin/custom_form_answers/{id}[/process\|/unprocess]` | `CustomFormAnswerVoter` (`PROCESS`, `DELETE`) | Mark an answer as processed or not, delete it, see [Custom form answers](#custom-form-answers) |
| GET    | `/api/admin/custom_forms/{id}/answers/export`            | `CustomFormAnswerVoter::EXPORT_ANSWERS` | Every answer of the custom form as CSV, formulas escaped, see [Custom form answers](#custom-form-answers) |
| GET    | `/api/admin/groups`, `/api/admin/groups/{id}`            | `GroupVoter::READ` (`ROLE_ACCESS_GROUPS`) | Groups with their roles and member count, `?search=`, see [Groups](#groups)              |
| GET    | `/api/admin/groups/{id}/users`                           | `GroupVoter::READ` (else `404`), `GroupVoter::EDIT_USERS` (else `403`) | Members of the group, by username, see [Groups](#groups)          |
| POST, PATCH, PUT, DELETE | `/api/admin/groups[/{id}[/roles\|/users/{userId}]]`, `POST /api/admin/groups/import`, `GET /api/admin/groups[/{id}]/export` | `GroupVoter` (`CREATE`, `EDIT`, `EDIT_ROLES`, `EDIT_USERS`, `DELETE`), `UserVoter::EDIT_GROUPS` | Group writes, roles, members, import and export, see [Groups](#groups) |
| GET    | `/api/admin/folders/tree`, `/api/admin/tags/tree`        | `ROLE_ACCESS_DOCUMENTS`, `ROLE_ACCESS_TAGS` | Root folders or tags and their children down to `?depth=` (default 1), see [trees](#folder-and-tag-trees) |
| GET    | `/api/admin/folders/document_counts`                     | `ROLE_ACCESS_DOCUMENTS`            | Number of documents of the folders `?id[]=` (at most 100), see [folder document counts](#folder-document-counts) |
| GET    | `/api/admin/folders/{id}/tree`, `/api/admin/tags/{id}/tree` | `FolderVoter::READ`, `TagVoter::READ` (else `404`) | Folder or tag and its children down to `?depth=` (default 1, 0 for none)              |
| GET    | `/api/admin/folders/{id}/export`, `/api/admin/tags/{id}/export` | `FolderVoter::READ`, `TagVoter::READ` (else `404`) | Folder or tag and its descendants down to `?depth=` (default 1) as items, folder documents included, `?locale[]=`, see [Folder and tag export](#folder-and-tag-export) |
| GET    | `/api/admin/redirections`, `/api/admin/redirections/{id}` | `ROLE_ACCESS_REDIRECTIONS`        | Redirections, `?search=`, `?node=`, `?locale=`, `?type=`, see [Redirections](#redirections)                        |
| POST, PATCH, DELETE | `/api/admin/redirections[/{id}]`                 | `RedirectionVoter` (`CREATE`, `EDIT`, `DELETE`), readable target node | Redirection writes, see [Redirections](#redirections) |
| GET    | `/api/admin/settings`, `/api/admin/settings/{id}`, `/api/admin/setting_groups`, `/api/admin/setting_groups/{id}` | `SettingVoter::READ` (`ROLE_ACCESS_SETTINGS`) | Settings (`?search=`, `?group=`) with their typed value, never a secret one, and setting groups (`?search=`), see [Settings](#settings) |
| POST, PATCH, DELETE | `/api/admin/settings[/{id}]`, `/api/admin/setting_groups[/{id}]`, `POST /api/admin/settings/import` | `SettingVoter` (`CREATE`, `EDIT`, `DELETE`) | Setting writes and import, see [Settings](#settings) |
| GET    | `/api/admin/settings/export`                             | `ROLE_ACCESS_SETTINGS`             | Settings of `?group=`, or all of them, in the back-office JSON format, without values, see [Settings](#settings) |
| GET    | `/api/admin/realms`, `/api/admin/realms/{id}`            | `RealmManagementVoter::READ` (`ROLE_ACCESS_REALMS`) | Realms (`?search=`, `?type=`, `?behaviour=`), never their password, see [Realms](#realms) |
| POST, PATCH, DELETE | `/api/admin/realms[/{id}]`                      | `RealmManagementVoter` (`CREATE`, `EDIT`, `DELETE`) | Realm writes, see [Realms](#realms)                                           |
| GET    | `/api/admin/webhooks`, `/api/admin/webhooks/{id}`        | `WebhookVoter::READ` (`ROLE_ACCESS_WEBHOOKS`) | Webhooks (`?search=`), never their secret, see [Webhooks](#webhooks)                                     |
| POST, PATCH, DELETE | `/api/admin/webhooks[/{id}]`, `POST /api/admin/webhooks/{id}/trigger` | `WebhookVoter` (`CREATE`, `EDIT`, `DELETE`, `TRIGGER`) | Webhook writes and manual trigger, see [Webhooks](#webhooks) |
| GET    | `/api/admin/users`, `/api/admin/users/{id}`              | `ROLE_ACCESS_USERS`, `UserVoter::VIEW` (else `404`) | Users the user may view, `?search=`, `?enabled=`, `?group=`; the item never holds a password, see [Users](#users) |
| POST, PATCH, DELETE | `/api/admin/users[/{id}[/security]]`            | `UserVoter` (`CREATE`, `EDIT`, `EDIT_DETAIL`, `EDIT_SECURITY`, `DELETE`), `GroupVoter::ASSIGN` | User writes, see [Users](#users) |
| PUT    | `/api/admin/users/{id}/roles`, `/api/admin/users/{id}/groups`, `/api/admin/users/{id}/chroot` | `UserVoter` (`EDIT_ROLES`, `EDIT_GROUPS`, `EDIT_CHROOT`), `GroupVoter::ASSIGN` | Replace the roles, groups or chroot of a user, never beyond the user's own, see [Users](#users) |
| GET, DELETE | `/api/admin/users/{id}/tokens[/{tokenId}]`          | `ROLE_SUPERADMIN` (`ApiTokenVoter::ADMINISTER`) | Active personal tokens of a user, never their secret; revoke one, see [Users](#users) |
| DELETE | `/api/admin/users/{id}/two_factor`                       | `UserVoter::EDIT_SECURITY`         | Reset the two-factor authentication of a user, with RoadizTwoFactorBundle only, see [Users](#users) |
| GET    | `/api/admin/roles`                                       | `ROLE_ACCESS_USERS` or `ROLE_ACCESS_GROUPS` | Roles of the role hierarchy, the roles each one includes, and whether the token may give each of them, see [Users](#users) |
| GET    | `/api/admin/users/{id}/effective_roles`                  | `UserVoter::VIEW` (else `404`), `ROLE_ACCESS_USERS` or `ROLE_ACCESS_GROUPS` | Roles the user reaches, with what gives each of them, see [Effective roles](#effective-roles) |
| GET    | `/api/admin/groups/{id}/effective_roles`                 | `GroupVoter::READ` (else `404`)    | Roles the group reaches, see [Effective roles](#effective-roles) |
| GET    | `/api/admin/custom_form_webhook_providers`               | `ROLE_ACCESS_CUSTOMFORMS` and `ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS` | Webhook providers and the settings each one expects, see [Webhook providers](#custom-form-webhook-providers) |
| GET    | `/api/admin/stats`                                       | `ROLE_BACKEND_USER`                | Node and document counts, as far as listable, see [Statistics](#statistics)                            |
| POST   | `/api/admin/cache/clear`, `/api/admin/cache/assets/clear` | `ROLE_ACCESS_DOCTRINE_CACHE_DELETE` | Clear the application caches or the document thumbnails, never in a batch, see [Caches](#caches) |
| GET    | `/api/admin/search?search=`                              | `ROLE_BACKEND_USER`                | Node-sources, documents, folders, tags, custom forms, node-types, settings, setting groups, translations, user groups and users containing a text, as far as readable, see [Search](#search) |
| GET    | `/api/admin/reports`                                     | `ROLE_BACKEND_USER`                | Reports the user may run, with their parameters (and their counts with `?counts=true`), see [Reports](#reports) |
| GET    | `/api/admin/reports/{key}`                               | role of the report (else `403`)    | Paginated items of a report, as far as readable; unknown report `404`, invalid parameter `400`          |
| GET    | `/api/admin/listings`                                    | `ROLE_BACKEND_USER`                | Listings the user may read, with the filters they accept, see [Listings](#listings)                    |
| GET    | `/api/admin/views`                                       | `ROLE_BACKEND_USER`                | Own views and shared views of granted listings, `?resourceClass=`, `?operation=`, `?shared=`, `?signal=`, see [Saved views](#saved-views) |
| GET    | `/api/admin/views/{id}`                                  | `ViewVoter::READ` (else `404`)     | View, with its `count` and `status` for the current user                                                |
| POST   | `/api/admin/views`                                       | `ViewVoter::CREATE`                | Save a view                                                                                             |
| PUT    | `/api/admin/views/{id}`                                  | `ViewVoter::EDIT`                  | Replace the definition of a view                                                                        |
| DELETE | `/api/admin/views/{id}`                                  | `ViewVoter::DELETE`                | Delete a view                                                                                           |
| POST   | `/api/admin/nodes/bulk/{action}`                         | `NodeVoter::SEARCH`, each node voted | Node status transitions, visibility, tags and translation on selected nodes, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/documents/bulk/{action}`                     | `ROLE_ACCESS_DOCUMENTS`, each document voted | Add documents to folders or remove them, delete them, make them private or public, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/tags/bulk/{action}`                          | `ROLE_ACCESS_TAGS`, each tag voted | Show, hide or delete selected tags, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/redirections/bulk/{action}`                  | `ROLE_ACCESS_REDIRECTIONS`, each redirection voted | Delete redirections, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/custom_form_answers/bulk/{action}`           | `ROLE_ACCESS_CUSTOMFORMS`, each answer voted | Delete custom form answers, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/users/bulk/{action}`                         | `ROLE_ACCESS_USERS`, each user voted | Enable, disable or delete selected users, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/custom_forms/bulk/{action}`                  | `ROLE_ACCESS_CUSTOMFORMS`, each custom form voted | Delete custom forms, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/attributes/bulk/{action}`                    | `ROLE_ACCESS_ATTRIBUTES`, each attribute voted | Delete attributes, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/webhooks/bulk/{action}`                      | `ROLE_ACCESS_WEBHOOKS`, each webhook voted | Delete webhooks, see [Bulk actions](#bulk-actions) |
| POST   | `/api/admin/batch`                                       | `ROLE_BACKEND_USER`, each operation as if sent alone | Admin writes run in order, all or nothing, see [Batch](#batch) |
| POST   | `/api/admin/solr/reindex`                                | `ROLE_SUPERADMIN`                  | Queue a full Solr reindex (`202`), with RoadizSolrBundle only, see [Solr reindex](#solr-reindex) |
| GET    | `/api/admin/listings/{key}/facets?facets[]=`             | role of the listing (else `403`)   | Readable items of a listing counted by value, see [Facets](#facets)                                     |
| GET    | `/api/admin/views/{id}/signal`                           | `ViewVoter::READ` (else `404`)     | Signal of the view, with the state of the current user (`recipient`, `muted`), see [Signals](#signals)  |
| PUT    | `/api/admin/views/{id}/signal`                           | `ViewVoter::EDIT`                  | Create or redefine the signal of a view                                                                 |
| DELETE | `/api/admin/views/{id}/signal`                           | `ViewVoter::EDIT`                  | Delete the signal and its inbox entries, the view is kept                                               |
| POST   | `/api/admin/views/{id}/signal/subscribe`, `…/mute`       | `ViewVoter::READ`, writable token  | Receive the signal, or stop receiving it; `200` with the signal                                         |
| POST   | `/api/admin/views/{id}/signal/evaluate`                  | `ViewVoter::READ`, writable token  | Evaluate the signal for the current user only (rate limited); `200` with the signal and its `count`     |
| GET    | `/api/admin/nodes/{id}/usage`                            | `NodeVoter::READ` (else `404`)     | Nodes referencing the node in a `nodes` field, see [Usage](#usage)                                      |
| GET    | `/api/admin/tags/{id}/usage`                             | `TagVoter::READ` (else `404`)      | Nodes tagged with the tag, see [Usage](#usage)                                                          |
| GET    | `/api/admin/custom_forms/{id}/usage`                     | `CustomFormVoter::READ` (else `404`) | Nodes holding the custom form in a `custom-forms` field, see [Usage](#usage)                          |
| GET    | `/api/admin/{documents\|nodes\|tags\|custom_forms}/usage_counts` | `ROLE_BACKEND_USER`, each entity as its `/usage` | Usage group totals of `?id[]=` (at most 100), unreadable entities left out, see [Usage counts](#usage-counts) |
| GET    | `/api/admin/logs`                                        | `ROLE_ACCESS_LOGS`                 | Global history, newest first, entries about unreadable entities left out, see [Global history](#global-history) |
| GET    | `/api/admin/activity`                                    | `ROLE_ACCESS_LOGS`                 | Global history grouped by page or record, author and day, see [Activity](#activity)                     |
| GET    | `/api/admin/nodes/{id}/logs`                             | `NodeVoter::READ` (else `404`), `READ_LOGS` (else `403`) | Logs of the node and its node-sources, newest first, see [History and versions](#history-and-versions) |
| GET    | `/api/admin/node_sources/{id}/logs`                      | `NodeVoter::READ` on its node (else `404`), `READ_LOGS` (else `403`) | Logs of one node-source                                                  |
| GET    | `/api/admin/documents/{id}/logs`, `/api/admin/folders/{id}/logs`, `/api/admin/tags/{id}/logs` | `ROLE_ACCESS_DOCUMENTS` or `ROLE_ACCESS_TAGS` (else `403`), readable entity (else `404`), `ROLE_ACCESS_LOGS` (else `403`) | Logs of the entity, see [History and versions](#history-and-versions) |
| GET    | `/api/admin/groups/{id}/logs`                            | `ROLE_ACCESS_GROUPS` (else `403`), `ROLE_ACCESS_LOGS` (else `403`) | Changes of the group; membership changes are logged on each user          |
| GET    | `/api/admin/translations/{id}/logs`                      | `ROLE_BACKEND_USER`, `ROLE_ACCESS_LOGS` (else `403`) | Logs of the translation                                                                 |
| GET    | `/api/admin/node_type_decorators/{id}/logs`              | `ROLE_ACCESS_NODETYPES`, `ROLE_ACCESS_LOGS` (else `403`) | Logs of the decorator                                                         |
| GET    | `/api/admin/redirections/{id}/logs`                      | `ROLE_ACCESS_REDIRECTIONS`, `ROLE_ACCESS_LOGS` (else `403`) | Logs of a redirection to a URI (those of a redirection to a node-source are logged on it) |
| GET    | `/api/admin/settings/{id}/logs`, `/api/admin/setting_groups/{id}/logs` | `ROLE_ACCESS_SETTINGS`, `ROLE_ACCESS_LOGS` (else `403`) | Logs of the setting or group: names, never values                              |
| GET    | `/api/admin/realms/{id}/logs`                            | `ROLE_ACCESS_REALMS`, `ROLE_ACCESS_LOGS` (else `403`) | Logs of the realm: names, never passwords                                      |
| GET    | `/api/admin/users/{id}/logs`                             | `UserVoter::VIEW` (else `404`), `UserVoter::VIEW_HISTORY` (else `403`) | Changes of the account; the actions of the user are in `/api/admin/logs?user[]={id}` |
| GET    | `/api/admin/webhooks/{id}/logs`                          | `ROLE_ACCESS_WEBHOOKS`, `ROLE_ACCESS_LOGS` (else `403`) | Logs of the webhook: descriptions, never the secret                                  |
| GET    | `/api/admin/nodes/{id}/versions[/{version}]`             | `NodeVoter::READ` (else `404`), `ROLE_ACCESS_VERSIONS` (else `403`) | Versions of the node settings, see [Versions](#versions)                     |
| GET    | `/api/admin/node_sources/{id}/versions[/{version}]`      | `NodeVoter::READ` on its node (else `404`), `ROLE_ACCESS_VERSIONS` (else `403`) | Versions of a node-source and its field values                   |
| GET    | `/api/admin/document_translations/{id}/versions[/{version}]` | readable document (else `404`), `ROLE_ACCESS_VERSIONS` (else `403`) | Versions of the translated metadata of a document                        |
| GET    | `/api/admin/tag_translations/{id}/versions[/{version}]`  | `TagVoter::READ` on its tag (else `404`), `ROLE_ACCESS_VERSIONS` (else `403`) | Versions of a tag translation                                      |
| POST   | `/api/admin/node_sources/{id}/versions/{version}/revert` | as its versions, then `NodeVoter::EDIT_CONTENT` on the node-source; `NodesSourcesUpdater` votes each restored value | Restores a version, see [Reverting a version](#reverting-a-version) |
| POST   | `/api/admin/document_translations/{id}/versions/{version}/revert` | as its versions, then `DocumentVoter::EDIT` on its document | Restores a version of the translated metadata of a document |
| POST   | `/api/admin/tag_translations/{id}/versions/{version}/revert` | as its versions, then `TagVoter::EDIT` on its tag | Restores a version of a tag translation |

### Language of labels

A label or a title falls back when the requested translation has none: to the default translation, then to a name or a
code. The language used is given next to it, under the name of the field followed by `Locale`: `label` and `labelLocale`,
`title` and `titleLocale` (node ancestors), `name` and `nameLocale` (tags, folders, attribute groups, their trees). It is
`null` when the text belongs to no translation (node name, tag name, file name, code…), or when the provider of the label
does not tell its language. Compare it with the language of the interface to show, for example, `About us (en)`.

Items holding a `locale` (node-sources, translations, usage and search items) are in this language and have no such field.

### Nodes

A node exposes its settings (`nodeName`, `dynamicNodeName`, `nodeType`, `status`, `visible`, `locked`, `shadow`, `home`,
`position`, `parent`…) and its node-sources (one per translation, default first, with `id`, `node`, `locale`, `title`,
`publishedAt`, `unpublishedAt`, `metaTitle`, `metaDescription`, `noIndex` and `fields`; see
[Node-sources](#node-sources)). On the item endpoint, `fields` holds the node-type field values; it is `null` in
collections.

- Fields the user may not view (`NodeTypeFieldVoter::VIEW`) are omitted.
- Relations are lists of `{id, label, labelLocale, accessible}` (a single object or `null` for a many-to-one field). A
  related node the user cannot read is `{id, label: null, labelLocale: null, accessible: false}`. Labels are in the
  language of the node-source when they can, see [Language of labels](#language-of-labels).
- `documents` fields are lists of `{id, label, labelLocale, accessible, hotspot, imageCropAlignment}` in position order, `hotspot`
  and `imageCropAlignment` being those of the node-source. A document the user cannot read (see
  [Documents](#documents-folders-and-tags)) has a `null` label and `accessible: false`.
- `parent` is `null` at root or when the parent is outside the user's chroot.
- `ancestors` (item only, `null` in collections and exports) lists the ancestors for a breadcrumb, root first, as
  `{id, nodeName, nodeType, title, titleLocale}`. It starts at the user's chroot: ancestors the user may not read are left out.
  `title` is the node-source title in `?locale=` (an unknown locale is a `400`), else in the default translation, else
  `null`.
- `addresses` (items, collections and trees, `null` in exports) gives the address of the node by locale, whatever its
  status, see [Addresses and redirections](#addresses-and-redirections).
- `tags` (item, and collection with `with[]=tags`; `null` otherwise and in exports) lists the tags of the node in order, as `{id, label, labelLocale}`, `label`
  being the name in `?locale=`, else in the default translation, else the tag name. Tags the user may neither read
  nor attach (`TagVoter::READ`, `TagVoter::ATTACH`) are left out.
- `attributeValues` (item only, `null` in collections and exports) lists the attribute values of the node in order, as
  `{id, attribute, code, type, realm, values}`, see [Node attributes](#node-attributes).
- `realms` (item only, `null` in collections and exports) lists the realms the node joined, inherited ones included,
  as `{id, realm, name, inheritanceType}`, see [Node realms](#node-realms).
- `stackTypes` (item only, `null` in collections and exports) lists the node-type names of the stack, sorted; set them
  with [`PATCH /api/admin/nodes/{id}`](#node-settings).
- `website` (`null` in exports) tells whether a visitor finds the page at its address now, by locale of its
  node-sources, e.g. `{"en": "yes", "fr": "scheduled"}`, see [Publication](#node-publication). Realms are not taken into
  account. It changes with time, so the ETag of the node leaves it out.
- `translationState` (items and collections, `null` in exports) gives the state of the node in every language of the site,
  e.g. `{"de": "missing", "en": "complete", "fr": "partial"}`, see [Translation state](#node-translation-state). It
  changes with the blocks of the node, so the ETag of the node leaves it out.

`GET /api/admin/nodes?with[]=tags` fills `tags` in the collection, with the same labels and rights as the item (`locale`
being the language of the labels). Another `with[]` value is a `400`.

#### Node filters

| Filter                                            | Description                                                                 |
|---------------------------------------------------|-----------------------------------------------------------------------------|
| `search`                                          | Titles and node names                                                       |
| `nodeType` / `nodeType[]`                         | Node-type names                                                             |
| `status` / `status[]`                             | `draft`, `pending`, `published`, `archived`, `deleted` (all but `deleted` by default) |
| `parent`                                          | Parent node id (`404` when not readable)                                    |
| `under`                                           | Node id (`404` when not readable): the node itself and its descendants at any level, as in [`/stats`](#statistics) |
| `tags[]`                                          | Tag ids (any of them)                                                       |
| `exists[tags]`                                    | `true`: tagged nodes; `false`: untagged nodes                               |
| `exists[source]`                                  | `true`: nodes with a node-source in `locale` (any language without it); `false`: nodes without, e.g. `locale=en&exists[source]=false` for missing English translations |
| `exists[metaDescription]`                         | `false`: reachable nodes with a node-source (in `locale` when given) open to search engines and without effective meta-description, as the [`missing_seo_metadata` report](#reports) defines it, whatever the status (add `status=published` or `website=yes`); `true`: with an effective one. A node without node-source in `locale` matches neither |
| `locale`                                          | Language of `exists[source]`, `exists[metaDescription]`, `publication`, `website`, `publishedAt`, `unpublishedAt` and `fields.{field}` filters and facets (every language by default; an unknown locale is a `400`). It filters nothing alone |
| `missingLocale`                                   | Nodes without a node-source in this language, whatever `locale` (an unknown locale is a `400`): `locale=fr&website=yes&missingLocale=de` lists the pages online in French and not translated into German |
| `translationState[{locale}]`                      | `complete`, `partial` or `missing`, several separated by commas, whatever `locale` (see below): `locale=fr&website=yes&translationState[de]=missing,partial` lists the pages online in French and still to translate into German. Several languages are cumulative |
| `nodeName`                                        | Exact node name                                                             |
| `path`                                            | Path as in public URLs (`/en/about`, `/` for the home), drafts included     |
| `visible`, `locked`, `shadow`                     | `true`/`1` or `false`/`0`                                                   |
| `container`                                       | `true`/`1` or `false`/`0`: whether the node is a container (`hideChildren`: its children are not shown in the tree, list them with `parent`) |
| `sharedBlock`                                     | `true`/`1` or `false`/`0`: whether the node is a [shared block](../nodes-system/node_types.md#shared-blocks): placed by a node the user may read (deleted ones excepted), or child of a container of shared blocks the user may read. Placements themselves are not shared blocks |
| `createdAt[after\|before]`, `updatedAt[after\|before]` | Dates                                                                   |
| `publishedAt[after\|before]`, `unpublishedAt[after\|before]` | Publication and unpublication dates of a node-source (in `locale` when given), whatever the node status |
| `publication` / `publication[]`                   | `published`, `scheduled` or `unpublished`, see below                        |
| `website` / `website[]`                           | `yes`, `scheduled`, `no` or `none`, see below                               |
| `order[id\|nodeName\|position\|createdAt\|updatedAt]` | `asc` or `desc`                                                         |
| `order[title\|publishedAt]`                       | `asc` or `desc`, on the node-source in `locale`, else in the default language. Nodes without it, or without date, are kept: first in `asc`, last in `desc` |
| `fields.{field}[operator]`                        | Value of a node-type field, with a single `nodeType` (see below)            |

An invalid filter value answers `400`.

##### Publication {#node-publication}

`publication` and `website` say what a visitor gets now, from the node status and the publication dates of the
node-source:

| `publication` | Node-source                                                                                             |
|---------------|---------------------------------------------------------------------------------------------------------|
| `published`   | The node is published, `publishedAt` is past, `unpublishedAt` is empty or ahead                          |
| `scheduled`   | The node is published, `publishedAt` is ahead (and before `unpublishedAt`)                              |
| `unpublished` | Anything else: other status, no publication date, expired                                               |

| `website`   | Page                                                                                                      |
|-------------|-----------------------------------------------------------------------------------------------------------|
| `yes`       | `published`, in an available translation                                                                  |
| `scheduled` | `scheduled`, in an available translation                                                                  |
| `no`        | `unpublished`, or in a translation which is not available                                                 |
| `none`      | No address of its own: its node-type is not reachable (a block), or it is a shadow node                   |

- A node matches when one of its node-sources (any translation, or the `locale` one) has the value: without `locale`, a
  page published in English and scheduled in French is in both. A node without node-source in `locale` matches no value:
  list it with `exists[source]=false`.
- `publication`, `website`, `exists[metaDescription]`, both dates and `fields.{field}` filters are met together by one
  node-source.

##### Translation state {#node-translation-state}

| `translationState` | Node, in the language                                                                                |
|--------------------|------------------------------------------------------------------------------------------------------|
| `missing`          | No node-source                                                                                       |
| `partial`          | A node-source, but a block shown on the page in the default language has no node-source              |
| `complete`         | Anything else                                                                                        |

- The blocks of a page are its descendants of a node-type which is not reachable, nested ones included. Those of a
  sub-page belong to the sub-page, whose state does not change that of its parent.
- Only the blocks shown in the default language count: published (publication dates included) and visible, as every block
  they are nested in. A draft page whose blocks are drafts too is `complete`. A block without node-source in the
  default language was made for another one: neither it nor its nested blocks are a gap.
- The children of a container (`hideChildren`) are a list of items, not the content of the page: they do not count, each
  one has its own state. A shared block does not count either, its placement does; list the shared blocks with
  `sharedBlock=1&translationState[de]=missing`.
- A node of a node-type which is not reachable (a block, a menu) is `complete` as soon as it has a node-source.
- The same rule is available to PHP code in `RZ\Roadiz\CoreBundle\Node\PageBlockResolver`.

##### Field filters

`fields.{field}[operator]` filters on a field of the single `nodeType` given (`{field}` being its name, as in
`/api/admin/node_types`) stored in a column of the node-sources:

| Field type                                | Operators                                                                           |
|-------------------------------------------|-------------------------------------------------------------------------------------|
| `string`, `email`, `colour`, `country`    | `eq`, `in` (`[in][]=a&[in][]=b`, at most 100 values), `contains` (case insensitive) |
| `integer`, `decimal`, `date`, `date-time` | `eq`, `lt`, `gt`, `between` (`from..to`, inclusive instants: a date alone is midnight)                                 |
| `boolean`                                 | `eq` (`true`/`1` or `false`/`0`)                                                    |
| `single-choice`                           | `eq`, `in`                                                                          |

- A node matches when one of its node-sources (any translation, or the `locale` one) meets every field condition.
- Dates accept any date PHP parses (`2025-01-31`, `2025-01-31T12:00:00+01:00`, `now`, `-7 days`); `eq` on a date is an
  exact match.
- Other fields (long texts, markdown, JSON, relations…), unknown fields and fields the user may not view
  (`NodeTypeFieldVoter::VIEW`) answer the same `400`.

```bash
curl 'https://example.com/api/admin/nodes?nodeType=Event&fields.sold_out[eq]=false&fields.start_date[between]=2025-01-01..2025-06-30' \
    -H "Authorization: Bearer $API_TOKEN"
```

```bash
curl 'https://example.com/api/admin/nodes?nodeType[]=Page&status[]=draft&status[]=pending&order[updatedAt]=desc' \
    -H "Authorization: Bearer $API_TOKEN"
```

### Node creation

`POST /api/admin/nodes/{id}/children` creates a node and its first node-source under a node, `POST /api/admin/nodes`
at the root, as the back-office does (see [Writes](#writes)):

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/children' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"nodeType": "Page", "locale": "en", "title": "About us", "placement": {"position": "after", "sibling": 15}}'
```

| Property       | Description                                                                                         |
|----------------|-----------------------------------------------------------------------------------------------------|
| `nodeType`     | Node-type name (required), allowed under the parent: see below                                      |
| `locale`       | Language of the node-source (default: the default translation)                                      |
| `title`        | Title of the node-source (default: the node-type name and a unique suffix); the node name derives from it |
| `visible`      | Default: the node-type `nodesVisibleByDefault`                                                      |
| `hideChildren`, `locked` | Default: `false`                                                                          |
| `placement`    | `{"position": "first"\|"last"\|"before"\|"after", "sibling": id}`, last by default; `sibling` is required with `before` and `after` |

- Rights: `NodeVoter::CREATE` on the parent; at the root, `NodeVoter::CREATE_AT_ROOT`, refused to chrooted users.
- A visibility other than the node-type default, `hideChildren` or `locked` needs the status right on the parent
  (`403`).
- `422` for an unknown node-type or locale, a node-type not allowed under the parent, or a sibling that is not a
  child of the parent; a sibling the user may not read is a `404`.
- Only the `allowedChildren` of the parent node-type (no rule when not set) and the stack types of the parent node are
  enforced, as in the back-office. The types proposed by the parent `children-nodes` fields (see
  [Creation places](#creation-places)) are a hint for the interface, not a rule: an allowed but not proposed type is
  created (`201`).

### Node settings

`PATCH /api/admin/nodes/{id}` updates the node settings, as the back-office settings form does (see [Writes](#writes)).
The body is `application/merge-patch+json` (`415` for another content type): an absent or `null` property is unchanged,
an unknown property is ignored.

```bash
curl -X PATCH 'https://example.com/api/admin/nodes/12' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/merge-patch+json' \
    -d '{"visible": false, "ttl": 10}'
```

| Property                                         | Right (`NodeVoter`) | Description                                                                 |
|--------------------------------------------------|---------------------|-----------------------------------------------------------------------------|
| `nodeName`                                       | `EDIT_SETTING`      | Slugified, unique among nodes                                               |
| `dynamicNodeName`                                | `EDIT_SETTING`      | Whether the node name follows the default node-source title                 |
| `childrenOrder`                                  | `EDIT_SETTING`      | `position`, `nodeName`, `createdAt`, `updatedAt` or `ns.publishedAt`         |
| `childrenOrderDirection`                         | `EDIT_SETTING`      | `ASC` or `DESC`                                                             |
| `ttl`                                            | `EDIT_SETTING`      | HTTP cache time-to-live, in minutes, 0 or more                              |
| `stackTypes`                                     | `EDIT_SETTING`      | Node-type names replacing the stack types (`[]` for none), as the stack types form |
| `visible`, `hideChildren`, `locked`, `shadow`    | `EDIT_STATUS`       | Locking a node stops its dynamic node name; a shadow node is also locked     |
| `home`                                           | `EDIT_HOME`         | Refused to chrooted users                                                   |

- `NodeVoter::EDIT_CONTENT` is voted first. Only the properties that change are then voted, each with its right: an
  editor with the status right alone may hide a node, but not change its TTL.
- Dry run changes are keyed `nodes/{id}/{property}`.
- `422` for a node name already used, an unknown `childrenOrder` or `childrenOrderDirection`, a negative `ttl`, or an
  unknown node-type in `stackTypes` (by `stackTypes[n]`). The settings and the stack types are saved in one
  transaction: nothing is saved on error.

### Node move

`POST /api/admin/nodes/{id}/move` moves a node under another parent and/or among its siblings, as the back-office tree
does (see [Writes](#writes)):

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/move' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"parent": 7, "after": 15}'
```

| Property   | Description                                                                                  |
|------------|----------------------------------------------------------------------------------------------|
| `parent`   | New parent node id, `null` for the root; absent: the node stays under its current parent     |
| `before`   | Sibling node id (a child of the parent) to move the node just before                         |
| `after`    | Sibling node id (a child of the parent) to move the node just after                          |
| `position` | Position among the siblings, used without `before` and `after`; default: the current one     |

- Rights: `NodeVoter::MOVE` on the node, then `NodeVoter::CREATE` on the parent, `NodeVoter::CREATE_AT_ROOT` at the
  root. A parent or sibling the user may not read is a `404` (e.g. outside the chroot).
- `422` for a locked node (`locked`), a move under the node itself or one of its descendants (`parent`), a sibling
  that is not another child of the parent (`before`, `after`), or a node-type not allowed under a new parent
  (`parent`, `allowedChildren`).
- The response is a `200` with `node`, as `/api/admin/nodes/{id}`, and `redirections`, the redirections from the
  former node-source paths as `{id, query, type, nodeSourceId}`: they are only created in the `prod` environment,
  for a published and reachable node, so the list is often empty. It carries no `ETag`. Dry run changes are keyed
  `nodes/{id}/parent` and `nodes/{id}/position`.
- `addressEffects` lists the addresses and redirections changed, in the dry run too, see
  [Addresses and redirections](#addresses-and-redirections).

### Addresses and redirections

The `addresses` of a node are its absolute paths by locale, as the public website generates them (locale prefix, URL
alias, `/` for the home), published or not. An address is `null` for a node-type that is not reachable and for a shadow
node. It holds the names of the visible ancestors, as the public URL does, even unpublished or above the user's chroot.

```json
{"addresses": {"en": "/en/news/spring", "fr": "/actualites/printemps"}}
```

The writes below answer `addressEffects`: what they changed or, with `?dryRun=1`, next to `changes` and `warnings`,
what they would change:

| Write                                             | When addresses change                                               | Former addresses redirected |
|---------------------------------------------------|---------------------------------------------------------------------|-----------------------------|
| `POST /nodes/{id}/move`                           | Under a new parent                                                  | Yes                         |
| `PATCH /nodes/{id}`                               | `nodeName`, `visible` (for the descendants), `home`, `shadow`       | Yes, unless home            |
| `PATCH /nodes/{id}/sources/{locale}`              | The node name follows the title (`dynamicNodeName`, default translation) | Yes                    |
| `POST`, `PATCH`, `DELETE …/url_aliases[/{aliasId}]` | Always, except for an alias coming after another one              | No                          |

```json
{
    "addressEffects": {
        "addresses": [
            {"node": 12, "nodeSource": 31, "locale": "fr", "before": "/printemps", "after": "/actualites/printemps"}
        ],
        "total": 1,
        "redirections": [
            {"action": "created", "id": 8, "query": "/printemps", "type": 301, "nodeSource": 31, "previousNodeSource": null}
        ]
    }
}
```

- `addresses` lists the node, then its descendants level by level (deleted ones excluded), at most 100; `total` counts
  them all.
- `redirections` lists those `created`, `retargeted` (an existing redirection from the former address now leads to the
  node) or `removed` (a redirection from the new address, which would loop). The `id` of a redirection to create is
  `null` in a dry run. `previousNodeSource` is `null` when the user may not read its node.
- **Only the node itself is redirected, not its descendants**, and only in the `prod` environment, for a published node:
  elsewhere, `redirections` is empty and none is created.
- A title giving a node name already used gets a unique suffix drawn on save: the dry run warns that the addresses will
  have another one.
- `DELETE …/url_aliases/{aliasId}` answers a `204`: dry run it to know its effects.
- Other writes (bulk visibility, version revert, transtype…) may change addresses without answering them: read the node
  again.
- A listener of `NodesSourcesPathGeneratingEvent` applies to every address. As it reads the node-source in its current
  state, a dry run may announce the current address when the listener builds the path from the node itself.

### Node duplication

`POST /api/admin/nodes/{id}/duplicate` duplicates a node and its descendants, as the back-office tree does, and also
pastes a copy elsewhere (see [Writes](#writes)):

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/duplicate' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"parent": 7, "after": 15}'
```

| Property | Description                                                                               |
|----------|-------------------------------------------------------------------------------------------|
| `parent` | Copy parent node id, `null` for the root; absent: the parent of the original             |
| `before` | Sibling node id (a child of the parent) to place the copy just before                     |
| `after`  | Sibling node id (a child of the parent) to place the copy just after                      |

- With an empty body `{}`, the copy is placed next to the original; with a `parent` but no sibling, it is placed last.
- Rights: `NodeVoter::DUPLICATE` on the node (refused on the user's own chroot), then `NodeVoter::CREATE` on the copy
  parent, `NodeVoter::CREATE_AT_ROOT` at the root. A parent or sibling the user may not read is a `404` (e.g. outside
  the chroot).
- `422` for a locked node (`locked`), a sibling that is not a child of the parent (`before`, `after`), or a node-type
  not allowed under the parent (`parent`, `allowedChildren`).
- The copy of the node is a draft; its copied descendants keep their status, as in the back-office. The copies keep
  the realms of their originals. The response is a `201` with the copy. A dry run answers empty `changes` and
  `warnings`.
- The whole subtree is copied in the request, synchronously and without any size limit, as in the back-office:
  duplicating a large subtree may be slow or time out.

### Shared block writes

These operations need a node-type declaring `sharedBlock`, see
[Shared blocks](../nodes-system/node_types.md#shared-blocks). Each one is a single transaction, accepts `?dryRun=1`, and
purges the pages showing the nodes it changes. To create a shared block from scratch, create a node under a container
(see [Node creation](#node-creation)); to show another shared block in a placement, `PATCH` the field of its node-source.

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/placements' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"sharedBlock": 40, "placement": {"position": "after", "sibling": 15}}'
```

`POST /api/admin/nodes/{id}/placements` creates a placement under the node, as a draft, and answers it (`201`):

| Property      | Description                                                                                        |
|---------------|----------------------------------------------------------------------------------------------------|
| `sharedBlock` | Node id of the shared block, published or readable by the user                                     |
| `placement`   | `{position, sibling}` as for a [node creation](#node-creation), last by default                    |
| `title`       | Title of the placement in each translation; default: those of the shared block                     |
| `locales`     | Translations of the placement, among those the node and the shared block have in common; default: all of them |
| `nodeType`    | Node-type of the placement, only needed when several ones accept the shared block under the node   |

The placement shows the titles of the shared block, so it is as protected: it joins the [realms](#node-realms) the shared
block joined itself and, as `none`, those the shared block inherits and the node does not pass down. It also has its
publication dates, unless `title` is given. It keeps both when those of the shared block change later: declare the
node-type of the placement `publishable` and `unpublishable` if yours are, so that editors can change its dates.

`POST /api/admin/nodes/{id}/share` moves the node, with its descendants, last under a container, and answers the
placement created at its place (`201`). The shared block keeps the id of the node:

| Property    | Description                                                                                             |
|-------------|---------------------------------------------------------------------------------------------------------|
| `title`     | New title of the shared block, in the default translation if it has it; the placement keeps the former one |
| `container` | Node id of the container, only needed when the user may create under several ones                       |
| `nodeType`  | As above                                                                                                |

- The placement takes the status, visibility, translations, titles and publication dates of the node: sharing changes
  nothing but the identity of the block in public pages. `NodeVoter::EDIT_STATUS` is needed unless the node is a draft with the default
  visibility of the placement node-type, and `NodeVoter::EDIT_BASE_CONTENT` to change the title.
- A container outside the chroot of the user is a `403`, a `404` when it is given.
- Moving a node removes the [realms](#node-realms) it inherits: when the container does not pass them down, sharing is
  refused until the node joins them itself. The placement joins the realms the node joined itself: it shows its titles.

`POST /api/admin/nodes/{id}/unpack` (no body) puts a copy of the shared block, with its descendants, at the place of the
placement `{id}`, moved to the trash, and answers the copy (`201`). The copy has the translations and titles of the shared
block, and the status and visibility of the placement; it is a draft when the shared block is not published. Rights:
`NodeVoter::DELETE` on the placement, `NodeVoter::DUPLICATE` on the shared block, `NodeVoter::CREATE` on the parent, and
`NodeVoter::EDIT_STATUS` unless the copy is a draft with the visibility of the shared block. The copy joins the realms the
placement joined itself, and keeps those of the shared block: a realm it inherits, that neither the parent nor the
placement passes down, to it or to one of its descendants, is a refusal. In each translation of the placement, the copy is
published from the latest of their two publication dates to the earliest of their unpublication dates.

`DELETE /api/admin/nodes/{id}?placements=1` moves a shared block and all its placements to the trash (`204`). The rights of
the [trash](#node-status-and-trash) are needed on each of them: one refused, e.g. outside the chroot, is a `403` for the
whole, which does not tell which one. Dry run `changes` list the current status of each node (`nodes/{id}/status`), to
restore them: `undelete` brings nodes back as drafts. Without `placements=1`, placements stay and show nothing.

Refusals are a `422`, with a `code` on the violation:

| Code                       | Path                   | Reason                                                                              |
|----------------------------|------------------------|-------------------------------------------------------------------------------------|
| none                       | `sharedBlock`          | Unknown shared block, deleted, or neither published nor readable                    |
| `shared_block_cycle`       | `sharedBlock`          | The shared block is the node or one of its ancestors                                |
| `nested_shared_block`      | `sharedBlock`, none    | A placement in a shared block or in a container, or shared itself                   |
| `no_placement_type`, `ambiguous_placement_type` | `nodeType` | No node-type, or several ones, accept the block there (field node-types, `allowedChildren`) |
| `no_common_translation`    | `locales`              | The node and the shared block are not both translated in a locale                   |
| `no_container`, `ambiguous_container`, `invalid_container` | `container` | No container, several ones to choose from, or not a container |
| `realm_not_inherited`      | `container`, none      | The new place of the block does not pass down a realm it inherits                   |
| `deleted_node`             | `status`               | The node to share is in the trash                                                   |
| `not_a_placement`          | none                   | The node to unpack does not reference exactly one shared block                      |

`share` and `unpack` lock their node and check it again before writing: the second of two simultaneous calls is refused.

A locked shared block can be placed, but neither unpacked nor deleted, and a locked node cannot be shared (`locked`). A
locked placement is neither unpacked (`status`) nor deleted with its shared block (`placements[{id}].status`).

### Node transtype

`POST /api/admin/nodes/{id}/transtype` changes the node-type of a node, as the back-office "Transtype" action (see
[Writes](#writes)). Run it with `?dryRun=1` first: the warnings list what the new type does not fit.

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/transtype?dryRun=1' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"nodeType": "Article"}'
```

- Right: `NodeVoter::TRANSTYPE` on the node (the node settings role).
- `422` on `nodeType` for an unknown node-type, the current one, or one whose node-source class is not generated.
- The node keeps its id, place, children, tags and realms. Its node-sources are replaced by node-sources of the new
  type, which keep the values of the fields of the same name and type, the documents, URL aliases and redirections.
- Dry run changes are keyed `nodes/{id}/nodeType`, with translated `warnings`, which never block the transtype:
    - each non-empty value that will be lost, per locale, and an unpublication date the new type does not manage;
    - the new type is not proposed, or not allowed (`allowedChildren`), under the parent;
    - node reference fields of other nodes point to the node but do not accept the new type (their `defaultValues`),
      with the number of nodes per field;
    - the `allowedChildren` of the new type exclude types of existing children: they can no longer be duplicated in
      place or moved under a node of this type.

### Node translation

`POST /api/admin/nodes/{id}/translate` translates a node, as the back-office "Translate" action, without the translation
assistant (see [Writes](#writes)):

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/translate?dryRun=1' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"from": "en", "to": "fr", "offspring": true}'
```

| Property    | Description                                                                                          |
|-------------|------------------------------------------------------------------------------------------------------|
| `to`        | Locale to translate into (required), see `/api/admin/translations`                                   |
| `from`      | Locale of the node-source to copy; absent or `null`: the default translation                         |
| `blocks`    | `true` to translate the blocks of the page too, not its sub-pages (default `false`)                  |
| `offspring` | `true` to translate the descendants too, sub-pages included (default `false`); wins over `blocks`    |

- Right: `NodeVoter::TRANSLATE` on the node and on each of its blocks or descendants; a chrooted user may not translate
  its own chroot node.
- `422` on `to` or `from` for an unknown locale, on `translation` for a node already translated into `to` (without
  `offspring` nor `blocks`), on `sourceTranslation` for a node without any node-source.
- Each new node-source is a copy of the node-source in `from`; a node without it is copied from the default
  translation, else from its first node-source. With `offspring` or `blocks`, nodes already translated are skipped, so that
  an interrupted translation can be resumed.
- `blocks` completes a page whose [`translationState`](#node-translation-state) is `partial`. It reaches the same blocks,
  drafts and invisible ones included, deleted ones excepted. A block with a node-source neither in `from` nor in the
  default translation was made for another language: it is left out, with its nested blocks.
- Dry run changes are keyed `nodes/{id}/sources/{to}` as `{from: null, to: <copied locale>}`, with a translated warning
  per node copied from another locale than `from`.
- The whole subtree is translated in the request, synchronously and without any size limit, as in the back-office.
- Translate several nodes at once with the `translate` [bulk action](#bulk-actions).

### Node status and trash

`POST /api/admin/nodes/{id}/{transition}` applies a node workflow transition, as the back-office status menu, and
`DELETE /api/admin/nodes/{id}` moves a node to the trash (see [Writes](#writes)):

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/publish?recursive=1&dryRun=1' \
    -H "Authorization: Bearer $API_TOKEN"
```

| Transition  | From                            | To          | Rights on each node, after `NodeVoter::EDIT_CONTENT` |
|-------------|---------------------------------|-------------|------------------------------------------------------|
| `publish`   | `draft`, `pending`, `published` | `published` | `NodeVoter::EDIT_STATUS`, `NodeVoter::PUBLISH`       |
| `reject`    | `pending`, `published`          | `draft`     | `NodeVoter::EDIT_STATUS`, `NodeVoter::UNPUBLISH`     |
| `review`    | `draft`, `published`            | `pending`   | `NodeVoter::EDIT_STATUS`                             |
| `archive`   | `published`                     | `archived`  | `NodeVoter::EDIT_STATUS`, `NodeVoter::ARCHIVE`       |
| `unarchive` | `archived`                      | `draft`     | `NodeVoter::EDIT_STATUS`                             |
| `undelete`  | `deleted`                       | `draft`     | `NodeVoter::DELETE`, `NodeVoter::UNDELETE`           |
| `DELETE`    | any but `deleted`               | `deleted`   | `NodeVoter::DELETE`                                  |

- The names are those of the workflow and of the [bulk actions](#bulk-actions) (`reject`, not `unpublish`).
- A deleted node stays readable, so that `undelete` restores them from the trash. `NodeVoter::EDIT_CONTENT` (`DELETE`
  for the trash) is voted first, then the rights of the table on every node the transition reaches: one refused node is
  a `403` and nothing changes.
- `?recursive=1` also applies the transition to the descendants; `DELETE` always does, as the back-office. A
  descendant where the transition is not enabled (current status, locked node) is left unchanged.
- A transition not enabled on the node itself (e.g. `archive` on a draft, a locked node) is a `422`, the violation on
  `status` with the workflow blocker `code`.
- Nothing is deleted for good until the trash is emptied (see below). Dry run changes are keyed `nodes/{id}/status`,
  with `warnings` (e.g. a node-source that stays hidden after `publish` as its `unpublishedAt` is past).
- As for bulk actions, a large subtree is changed in the request, synchronously and without any size limit.

`POST /api/admin/nodes/trash/empty` empties the trash, as the back-office "Empty trash" action:

```bash
curl -X POST 'https://example.com/api/admin/nodes/trash/empty?limit=50' \
    -H "Authorization: Bearer $API_TOKEN"
```

- It needs `NodeVoter::EMPTY_TRASH` (the node delete role, refused to chrooted users, `403`).
- Deleted nodes are removed for good with their descendants and node-sources, in one transaction. A deleted node
  whose subtree holds a user chroot stays in the trash: removing it would delete that chroot.
- `?limit=` (a positive integer, else `400`) removes at most that many deleted root nodes; all by default.
- The response is a `200` with `removed`, the number of deleted root nodes removed. The dry run change is keyed
  `nodes/trash/count` (deleted nodes now and after, `limit` ignored), with a translated warning per deleted node kept
  for a chroot.

### Node tags

`PUT /api/admin/nodes/{id}/tags` replaces the tags of a node, as the back-office node tags form (see [Writes](#writes)):

```bash
curl -X PUT 'https://example.com/api/admin/nodes/12/tags' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"tags": [7, 3]}'
```

- `tags` (required) is the whole list of tag ids, in order; a repeated id is kept once and `[]` removes every tag.
  Sending the current list again changes nothing.
- Right: `NodeVoter::EDIT_TAGS` on the node, as in the back-office (`ROLE_ACCESS_NODES` or `ROLE_ACCESS_TAGS`). An
  unknown tag, or one the user may neither read nor attach, is a `404`; a newly linked tag needs `TagVoter::ATTACH`
  (`403`).
- Dry run changes are keyed `nodes/{id}/tags` (tag ids), empty when nothing changes.

### Node attributes

`/api/admin/nodes/{id}/attribute_values` edits the attribute values of a node, as the back-office node attributes tab
(`NodeAttributeManager`), with `NodeVoter::EDIT_ATTRIBUTE` on the node (`ROLE_ACCESS_NODE_ATTRIBUTES`, see
[Writes](#writes)). The node item lists them in `attributeValues`, by position: `attribute` (id) and `code`, `type` (an
`AttributeInterface` constant), `realm` (id or `null`) and `values`, the value by locale of each translation having one
(typed; dates in ISO 8601).

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/attribute_values' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' -d '{"attribute": 4}'
curl -X PATCH 'https://example.com/api/admin/nodes/12/attribute_values/31' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/merge-patch+json' \
    -d '{"realm": null, "values": {"en": "Blue", "fr": null}}'
curl -X POST 'https://example.com/api/admin/nodes/12/attribute_values/31/move' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' -d '{"position": "before", "sibling": 30}'
```

- `POST` adds the `attribute` last, without value (`201` with the node). An unknown attribute is a `404`, a node-type
  without attributes a `422`.
- `PATCH` sets the value of each locale in `values` (`null` removes the value of that translation) and `realm` (shared
  by every translation, `null` for none), in one transaction; an absent property or locale is unchanged. A value is an
  integer, a number or a boolean for these attribute types, else a string (dates in any `DateTime` format). An unknown
  locale, a value of the wrong type, longer than 254 characters, an invalid email or an enum value outside the options
  of its translation is a `422` by `values.{locale}`; an unknown realm a `404`.
- `POST …/move` takes `position` (`first`, `last`, `before`, `after`) and `sibling`, another attribute value of the node
  (else `422`). `DELETE` removes the value with its translations (`204`).
- `{attributeValue}` is an id of the node `attributeValues`: one of another node is a `404`.
- Writes answer the node (`200`, `201`), whose `ETag` covers the attribute values: `If-Match` applies.

### Node realms

`/api/admin/nodes/{id}/realms` changes the realms of a node, as the back-office node realms tab (`NodeRealmManager`),
with `NodeVoter::EDIT_REALMS` on the node (`ROLE_ACCESS_REALM_NODES`, see [Writes](#writes)). The node item lists them
in `realms`: `id` of the realm node, `realm` id and `name`, `inheritanceType`.

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/realms' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' -d '{"realm": 2, "inheritanceType": "root"}'
curl -X DELETE 'https://example.com/api/admin/nodes/12/realms/57' -H "Authorization: Bearer $API_TOKEN"
```

- `POST` makes the node join the `realm` (id, unknown: `404`) with `inheritanceType` `root` (default: its descendants
  inherit it as `auto`, written at once) or `none` (the node and its blocks). A realm already joined, or `auto` (written by
  Roadiz on inheriting nodes only), is a `422`. `201` with the node.
- `DELETE …/realms/{realmNode}` makes the node leave the realm of one of its `realms` (`204`), one of another node being
  a `404`. The realm nodes its descendants inherited are removed asynchronously.
- Realms protect the public website only: they change nothing to the administration API.
- Leaving a realm may make a protected content public: `ROLE_ACCESS_REALM_NODES` is an administration role by default,
  never granted to a [token without administration](#tokens-without-administration).
- `If-Match` is the `ETag` of the node item. Dry run changes are keyed `nodes/{id}/realms/{realmId}`.

### Node-sources

`/api/admin/nodes/{id}/sources/{locale}` reads one translation of a node, as in the node `sources`, with its `fields`
and its `urlAliases` (`{id, alias}`, by id). The node must be readable and have a node-source in the locale (`404`).
Document references are ids and labels, never URLs: the representation only changes with the node-source content and
relations.

`PATCH` updates it, as the back-office node-source form (see [Writes](#writes)). The body is
`application/merge-patch+json`, shaped as the item: base fields at the top, node-type fields in `fields`. An absent
field is unchanged; other properties (`id`, `locale`, `urlAliases`…) are ignored.

```bash
curl -X PATCH 'https://example.com/api/admin/nodes/12/sources/fr' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/merge-patch+json' \
    -d '{"title": "Accueil", "fields": {"sub_title": "Bienvenue", "images": [{"document": 7, "hotspot": {"x": 0.5, "y": 0.3}}, 9], "node_references": [21, 34]}}'
```

- Base fields: `title`, `publishedAt` and `unpublishedAt` (publishable node-types only), `metaTitle`,
  `metaDescription`, `noIndex`. Changing one needs `NodeVoter::EDIT_BASE_CONTENT` (`403`).
- Node-type fields take the values of the node item `fields`, except relations: a list of ids (a single id or `null`
  for a many-to-one field), in order, replacing the whole relation. A `documents` item is an id or
  `{document, hotspot, imageCropAlignment}`. Each field sent needs `NodeTypeFieldVoter::VIEW` (`403`), and each newly
  referenced item its read or attach right (refused or unknown: `422`). Nodes and custom forms references are shared
  by every translation (a warning says so).
- `NodeVoter::EDIT_CONTENT` is voted on the node first.
- `422`, by field name: an unknown field, an invalid value, an empty `required` field (checked on every field the user
  may view), a newly added reference refused by the field rules (existing ones are kept), or a universal field changed
  outside the default translation, where universal fields are edited. Hidden and `children-nodes` fields are ignored
  with a warning.
- Dry run changes are keyed `nodes/{id}/sources/{locale}/{field}`.
- `addressEffects` lists the addresses and redirections changed when the title renames the node, see
  [Addresses and redirections](#addresses-and-redirections).

Each node-source has its own `ETag` (see [Concurrency](#concurrency)): writing one translation, or reordering its
documents, changes its ETag and the node one, not the ETag of the other translations (unless it changes what they
share: nodes and custom forms references, universal fields). Send it in `If-Match` with
`PATCH` and `DELETE`.

`DELETE` removes the translation (`NodeVoter::DELETE`). The last node-source of a node is a `422`: move the node to the
trash instead.

`/api/admin/node_sources/{id}/logs` lists the logs of one node-source, as `/api/admin/nodes/{id}/logs` for the whole
node.

#### URL aliases

URL aliases are written through `NodeSeoManager`, as on the back-office SEO page. They are listed in the node-source
`urlAliases`, and every write answers the node-source (`204` for a removal):

| Method and path                                              | Effect                                       |
|--------------------------------------------------------------|----------------------------------------------|
| `POST /nodes/{id}/sources/{locale}/url_aliases`              | Adds `{alias}` to the node-source (`201`)    |
| `PATCH /nodes/{id}/sources/{locale}/url_aliases/{aliasId}`   | Merge-patch of `alias`                       |
| `DELETE /nodes/{id}/sources/{locale}/url_aliases/{aliasId}`  | Removes the alias                            |

- Rights: `NodeVoter::EDIT_CONTENT` on the node, then `NodeVoter::EDIT_BASE_CONTENT` as for its title: a chrooted user
  may not change the aliases of its chroot node.
- An alias of another node-source is a `404`.
- The alias is stored as a slug. A blank alias, one longer than 250 characters, or one already used by another alias
  or a node name is a `422` on `alias`.
- `If-Match` takes the ETag of the node-source. Dry run changes are keyed `url_aliases/{aliasId or new}/alias`.
- `addressEffects` lists the addresses changed, see [Addresses and redirections](#addresses-and-redirections). A former
  address is not redirected.

```bash
curl -X POST 'https://example.com/api/admin/nodes/12/sources/fr/url_aliases' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/ld+json' -d '{"alias": "a-propos"}'
```

### Creation places

`/api/admin/node_types/{name}/parents` tells where a node of a type may be created, e.g. from a list filtered by type:

```json
{ "name": "BasicBlock", "parents": ["Article", "GroupBlock", "Page"], "root": false }
```

- `parents`: node-types whose `children-nodes` fields (those the user may view) propose this type and whose
  `allowedChildren` allow it, sorted by name. Stack types set on single nodes are not listed. This list is a hint:
  creation only enforces `allowedChildren` and stack types (see [Node creation](#node-creation)).
- `root`: whether the user may create a node at the root (`NodeVoter::CREATE_AT_ROOT`), `false` for a read-only
  token. The right to create under a given node is in `/api/admin/capabilities?node={id}`.

### Node tree

Each tree node exposes `id`, `nodeName`, `nodeType`, `status`, `visible`, `position`, `addresses`, its translations (`sources`,
with `id`, `locale` and `title`), `childrenCount`, `proposedChildTypes` (a hint, not enforced: defaults of the node-type
`children-nodes` fields, then the node stack types, `allowedChildren` not applied: see `creatable` in
`/api/admin/capabilities?node={id}`), `children` and `childrenNext`.

- Children and counts only include nodes the user may read, deleted nodes excluded, sorted by position then id.
- Each level holds at most `?childrenPerPage=` children (default 50, max 100); `childrenCount` is always the total.
- `children` is `null` when the requested depth is reached, or when the node hides its children from the back-office
  tree (`hideChildren`, node-type `hidingNodes`, i.e. stacks): such children are counted but not loaded.
- **Partial levels**: `childrenNext` is `null` when `children` holds every child. Otherwise it is the URL of the next
  page of children on `/api/admin/nodes/{id}/children`: page 2 when the level was cut at `childrenPerPage`, page 1
  when `children` is `null`. A client completes a level by following `childrenNext`, then the `hydra:view`
  `hydra:next` links of each page.
- `/api/admin/nodes/{id}/children` returns the same tree nodes as a paginated collection (`page`, `itemsPerPage`),
  with their own `childrenCount` and `childrenNext`, and their children down to `?depth=` (default 0).
- A tree of more than `roadiz_api.admin.tree_max_nodes` loaded nodes is refused with a `422`: lower `depth` or
  `childrenPerPage`. Wide levels alone do not trigger it, since each level is capped.
- A chrooted user cannot read `/api/admin/tree`: read the tree of its chroot (`chroot.id` in `/api/admin/me`) instead.

```bash
curl 'https://example.com/api/admin/nodes/1/tree?depth=3' -H "Authorization: Bearer $API_TOKEN"
```

A truncated level, then its next page:

```json
{
    "@id": "/api/admin/nodes/12/tree",
    "id": 12,
    "nodeType": "Page",
    "childrenCount": 5,
    "children": [{ "id": 13, "...": "..." }, { "id": 14, "...": "..." }],
    "childrenNext": "/api/admin/nodes/12/children?page=2&itemsPerPage=2"
}
```

```bash
curl 'https://example.com/api/admin/nodes/12/children?page=2&itemsPerPage=2' -H "Authorization: Bearer $API_TOKEN"
```

### Node export

`/api/admin/nodes/{id}/export` exports a subtree in one call: the node and its descendants down to `?depth=`
(default 1, 0 for the node only), each with the content of `/api/admin/nodes/{id}` (settings, node-sources and their
field values, filtered and serialized the same way), plus `children`.

- `children` lists the readable children, deleted nodes excluded, sorted by position then id, **including** children
  hidden from the back-office tree (stacks): an export holds the whole content. It is `null` when the requested depth
  is reached, `[]` for a node without children.
- `?locale[]=fr&locale[]=en` (or `?locale=fr`) keeps the node-sources of these locales only, default: all. A node
  without a node-source in these locales is exported with empty `sources`; an unknown locale answers `400`.
- A chrooted user exports its chroot or one of its descendants (else `404`). Related nodes the user cannot read are
  `{id, label: null, labelLocale: null, accessible: false}`, as on the node item.
- A subtree of more than `roadiz_api.admin.tree_max_nodes` nodes is refused with a `422`, before its nodes are loaded:
  lower `depth`, or export the children one by one.

```bash
curl 'https://example.com/api/admin/nodes/12/export?depth=2&locale[]=fr&locale[]=en' -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "@id": "/api/admin/nodes/12/export",
    "@type": "AdminNodeExport",
    "id": 12,
    "nodeType": "Page",
    "sources": [{ "id": 31, "locale": "fr", "title": "Saison", "fields": { "...": "..." } }],
    "children": [{ "@id": "/api/admin/nodes/13/export", "id": 13, "...": "...", "children": [] }]
}
```

#### CSV export {#node-csv-export}

`/api/admin/nodes/export/csv` is the CSV export of the back-office (node export and search export): the node-sources
of the nodes `/api/admin/nodes` lists for the user, with the same [filters](#node-filters) (`NodeVoter::SEARCH`, else
`403`; chroot included, all statuses but `deleted` by default), as a streamed `text/csv` attachment, in the listing
order. Each row is a node-source with its fields, URLs, tags and documents, as the back-office file, serialized by
`NodesSourcesCsvExporter` (Core).

- `parent={id}` exports the children of a node, `under={id}` its whole subtree (`404` out of the chroot), `nodeType` and `fields.{field}[operator]` a
  search; without any filter, every readable node.
- `locale` keeps the node-sources of one language (it also applies to `fields` filters), every language without it.
  An unknown locale is a `400`.
- Fields the user may not view (`NodeTypeFieldVoter::VIEW`, e.g. custom forms without `ROLE_ACCESS_CUSTOMFORMS`) are
  left out. Cells starting with `=`, `+`, `-` or `@` are prefixed with `'`, so that spreadsheets do not run them as
  formulas. The delimiter is a comma, whatever the back-office `csv_encoder_options`.
- A costly read (see [Costly operations](#costly-operations)): every node-source is loaded before the file is written,
  as in the back-office. Beyond `roadiz_api.admin.csv_export_max_sources` node-sources (5000), a `422`: narrow the
  filters, or export one language or node-type at a time.

```bash
curl 'https://example.com/api/admin/nodes/export/csv?parent=12&locale=fr' -H "Authorization: Bearer $API_TOKEN" -o nodes.csv
```

### Translation diff

`/api/admin/nodes/{id}/translation_diff?from=fr&to=en` compares two node-sources of a node, to find what is left to
translate. For each node-type field the user may view (`NodeTypeFieldVoter::VIEW`), in node-type order, `fields`
gives its `name`, `type`, `translatable` (as the node-type schema) and `state`:

| State       | Meaning                                                                       |
|-------------|-------------------------------------------------------------------------------|
| `empty`     | Empty in both node-sources                                                    |
| `emptyFrom` | Empty in `from`, filled in `to`                                               |
| `emptyTo`   | Filled in `from`, empty in `to`: to translate                                 |
| `different` | Filled in both, with different values                                         |
| `identical` | Filled in both with the same value: likely untranslated when `translatable`   |

- Values are read and serialized as on the node item: empty means `null`, a blank text or an empty list; text is
  compared trimmed, relations (documents, many-to-many, many-to-one, providers) by item id. `nodes` and
  `custom-forms` fields are not listed: they belong to the node, shared by every translation.
- `from` and `to` describe each node-source: `locale`, `nodeSource` id, `title` and `updatedAt`, the date of its latest
  recorded version (`null` without version: node-sources have no update date of their own).
- `from` and `to` are required, different locales (see `/api/admin/translations`): missing, repeated or unknown, they
  answer `400`. A node the user cannot read answers `404`, as a node without node-source in one of the locales (see
  the `missing_translations` report).

```bash
curl 'https://example.com/api/admin/nodes/12/translation_diff?from=fr&to=en' -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "@id": "/api/admin/nodes/12/translation_diff",
    "@type": "AdminNodeTranslationDiff",
    "id": 12,
    "from": { "locale": "fr", "nodeSource": 31, "title": "Saison", "updatedAt": "2026-11-30T10:12:00+01:00" },
    "to": { "locale": "en", "nodeSource": 32, "title": "Season", "updatedAt": null },
    "fields": [
        { "name": "sub_title", "type": "string", "translatable": true, "state": "emptyTo" },
        { "name": "content", "type": "markdown", "translatable": true, "state": "identical" }
    ]
}
```

### Preview URL

`/api/admin/node_sources/{id}/preview-url` returns the URL of a node-source in preview mode, as the back-office preview
button: its public URL (`roadiz_core.customPreviewScheme`, else `customPublicScheme`) with `_preview=1` and a preview
JWT in `token`. Node-source ids are those of the node item `sources`.

- `expiresAt` is the expiry of the preview JWT (the lexik `token_ttl`, 1 hour by default; `null` when
  lexik issues tokens without expiration). Open the URL when the user
  asks for it, do not store it: request a new one once it expires.
- The preview JWT only carries the preview role (`roadiz_core.previewRequiredRoleName`): it unveils unpublished
  content on the public API, nothing else, and is refused by `/api/admin` (`401`).
- Issuing it requires `NodeVoter::EDIT_CONTENT` on the node-source and the preview role, and is refused (`403`) to a
  read-only token, although the request is a `GET`, and to a chrooted user, even inside their chroot.
- A node the user cannot read answers `404`, as a node-source without URL (node-type not reachable, e.g. a block).
- The entities of a bundle [declaring it](#preview-url-behaviour) have the same operation and refusals, on their own item
  path. `?locale=` gives the URL in another language of the site (an unknown one is a `400`, a language the entity has no
  URL in a `404`); a node-source ignores it, being in one language.

```bash
curl 'https://example.com/api/admin/node_sources/31/preview-url' -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "@id": "/api/admin/node_sources/31/preview-url",
    "@type": "AdminPreviewUrl",
    "id": 31,
    "url": "https://example.com/fr/saison?_no_cache=1&_preview=1&token=eyJ0eXAiOiJKV1Qi...",
    "expiresAt": "2026-12-19T18:30:00+00:00"
}
```

### Relation field candidates

`/api/admin/node_types/{name}/fields/{field}/candidates?search=` lists the values a `nodes`, `many-to-many`,
`many-to-one`, `custom-forms`, `single-provider` or `multiple-provider` field accepts, with the back-office explorer
rules: nodes the user may read (or published nodes) of the allowed node-types, entities searched in their searchable
fields, custom forms, and explorer provider items (a provider may require its own role, else `403`). Other fields and
fields the user may not view answer `404`.

### Documents, folders and tags

A document exposes its file (`filename`, `mimeType`, `type`, `filesize`, `imageWidth`, `imageHeight`,
`mediaDuration`, `imageAverageColor`), `private`, its embed (`embedId`, `embedPlatform`), its default `hotspot` and
`imageCropAlignment`, its copyright dates, `url`, `original` (the document it is a thumbnail of), `folders` (`id`,
`label` and `labelLocale`) and its translated metadata (`translations`, default translation first, with `id`, `locale`, `name`,
`description`, `copyright` and `externalUrl`; `id` reads their [versions](#versions)).

- A document is readable with `DocumentVoter::READ`, plus `READ_PRIVATE` when it is private. A private document
  attached to a custom form answer, and any document derived from one (e.g. its thumbnail), also needs
  `CustomFormAnswerVoter::READ` on the answers (`ROLE_ACCESS_CUSTOMFORMS`): without it, it is left out of collections
  and their totals, answers `404`, and is opaque where it is referenced. A public document linked to an answer is an
  ordinary document.
- `url` is the public URL of the original file. It is always `null` for a private document (and for an embed without
  file): the administration API does not serve files.
- `thumbnailUrl` is a small image (320 px bounding box) for grids and cards: the processed image of a public image or
  embed, else the first public thumbnail of the document (video, PDF…), else `null`. For a **private image** (SVG
  excepted), it is a signed preview URL, `/api/admin/documents/{id}/preview?_expiration=…&_hash=…`, valid for
  10 minutes and usable without bearer token (e.g. in an `<img>`): it serves a re-encoded WebP image, never the file,
  and is only issued in the resource of a document you may read. Fetch the document again for a fresh URL. The
  response is cached by the browser only, until the URL expires (`ETag` on the file hash); the server keeps the
  rendered preview in the application cache for an hour, by file hash (a deleted or replaced file is not purged from it
  before), so each image is decoded once per hour. An image above 40 megapixels (every frame included, read from the
  header of the file), or with unknown dimensions, has no preview (`404`). Requests with a valid URL are limited per IP
  by the `roadiz_api_document_preview` limiter (300 per minute by default): beyond, a `429` with `Retry-After`.
- Raw copies (the full-size original of a downscaled image) are never listed and answer `404`.

```json
{
    "@id": "/api/admin/documents/12",
    "@type": "AdminDocument",
    "id": 12,
    "filename": "poster.jpg",
    "mimeType": "image/jpeg",
    "type": "image",
    "private": false,
    "url": "https://example.com/files/a1b2c3d4/poster.jpg",
    "thumbnailUrl": "https://example.com/assets/w320-h320-q80/a1b2c3d4/poster.jpg",
    "original": null,
    "folders": [{ "id": 3, "label": "Season 2026" }],
    "translations": [
        { "id": 21, "locale": "en", "name": "Poster", "description": null, "copyright": "© Studio", "externalUrl": null }
    ],
    "...": "..."
}
```

#### Document edits {#document-edits}

A document is edited with the rights of the back-office, `DocumentVoter::EDIT` being voted first (see
[Writes](#writes)).

- `PATCH /api/admin/documents/{id}` (`application/merge-patch+json`) edits `filename`, `private`, `createdAt`,
  `copyrightValidSince`, `copyrightValidUntil`, `embedId`, `embedPlatform`, `imageWidth`, `imageHeight`,
  `mediaDuration`, `imageAverageColor`, `imageCropAlignment` and `hotspot`. Other properties (`mimeType`, `url`,
  `folders`…) are ignored. Each changed value is voted: `RENAME` for `filename`, whose extension cannot change
  (`422`); `TOGGLE_PRIVATE` for `private` (`ROLE_ACCESS_DOCUMENTS_PRIVACY`); `EDIT_CREATION_DATE` for `createdAt`;
  `EDIT_LIMITATIONS` for the copyright dates. A refused change is a `403`. A dry run warns when the file URL
  changes (rename, privacy).
- `POST /api/admin/documents/{id}/file` (`multipart/form-data`) replaces the file with `file`; `keepPrevious=1`
  keeps the previous file as a new `original_…` document (`422` on `keepPrevious` for a custom form attachment,
  whose copy would lose its link with the answer). The new file goes through the back-office validation:
  a failed upload or a file type that is never stored is a `422` on `file`. Its MIME type is detected from its
  content, and it is stored in a new folder, so the file URL changes. This operation cannot be [batched](#batch)
  (JSON only).
- `PATCH /api/admin/documents/{id}/translations/{locale}` writes `name`, `description`, `copyright` and
  `externalUrl` (see [Translation writes](#translation-writes)). Translations are not deleted through the API, as in
  the back-office: there is no `DELETE`.

```bash
curl -X PATCH 'https://example.com/api/admin/documents/12' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' -H 'If-Match: "Xr1zQ0mH2qk5d9tLw3c8aB"' \
    -d '{"filename": "poster-2026.jpg", "imageCropAlignment": "top"}'
curl -X POST 'https://example.com/api/admin/documents/12/file' -H "Authorization: Bearer $API_TOKEN" \
    -F 'file=@poster-v2.jpg' -F 'keepPrevious=1'
```

#### Document deletion

`DELETE /api/admin/documents/{id}` deletes the document and its raw copy, as the back-office, with
`DocumentVoter::DELETE` (`ROLE_ACCESS_DOCUMENTS_DELETE`, see [Writes](#writes)). Its thumbnails are kept, without
original (those of a custom form attachment are deleted with it, unless they are public and used elsewhere), and its files are
deleted once the deletion is committed. A document still used is deleted too: dry run it first (`?dryRun=1`) to show the
`document.delete.still_used` warning, raised by any node-source, tag, attribute, custom form answer, setting or
reference declared by a bundle. Delete many documents with the `delete` [bulk action](#bulk-actions).

```bash
curl -X DELETE 'https://example.com/api/admin/documents/12?dryRun=1' -H "Authorization: Bearer $API_TOKEN"
# {"changes": {"documents/12": {"from": 12, "to": null}}, "warnings": ["Document \"poster.jpg\" is still used."]}
```

#### Document download {#document-download}

`GET /api/admin/documents/{id}/download` sends the file of a document, and `POST /api/admin/documents/download`
`{"ids": [12, 34]}` a zip archive of the files of several documents. Files are read from the documents storage. The
original file is sent, as the back-office archive does: the raw copy of an image downscaled at upload, else the file
of the document (what its `url` points to).

```bash
curl -OJ 'https://example.com/api/admin/documents/12/download' -H "Authorization: Bearer $API_TOKEN"
curl -X POST 'https://example.com/api/admin/documents/download' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/json' -d '{"ids": [12, 34]}' -o documents.zip
```

- The document must be readable as its item (`READ`, and `READ_PRIVATE` for a private one, else `404`), then granted
  `DocumentVoter::DOWNLOAD` (`403`). A document without stored file (an embed, a missing file) is a `404`.
- The archive is all or nothing, never silently partial: the first document that is not readable is a `404` naming
  it, one not granted `DOWNLOAD` a `403`, one without stored file a `422`. More than
  `roadiz_api.admin.download_max_documents` documents (100) or `roadiz_api.admin.download_max_size` bytes (256 MiB)
  is a `422`. Entries are named after the file names, a duplicate name being prefixed with the document id.
- Files are attachments (`Content-Disposition`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy:
  sandbox`) with the MIME type of the document; the archive is `application/zip`. Like every response of the surface,
  they are never cached (`Cache-Control: no-store, private`).
- Each download of a private document is logged on the document (`/api/admin/documents/{id}/logs`).
- Both are costly reads (see [Security model](#security-model)), allowed to read-only tokens. The archive cannot be
  part of a [batch](#batch) (`422`).

#### Document filters

| Filter                                              | Description                                                                         |
|-----------------------------------------------------|-------------------------------------------------------------------------------------|
| `search`                                            | File names, embed ids, translated names, descriptions and copyrights                |
| `private`                                           | `true`/`1` or `false`/`0`                                                           |
| `mimeType`                                          | A family (`image`, `video`…) or an exact type (`image/png`, `application/pdf`)      |
| `embedPlatform`                                     | Embed platform, e.g. `youtube`                                                      |
| `folder`                                            | Folder id, its sub-folders included (`404` when unknown)                            |
| `exists[folder]`                                    | `true`: documents filed in at least one folder; `false`: documents filed in none    |
| `exists[alt\|description\|copyright]`               | `true`: documents with a non-blank translated name (alternative text), description or copyright in `locale` (any language without it); `false`: the others, a missing translation counting as missing |
| `locale`                                            | Language of `exists[alt\|description\|copyright]` (an unknown locale is a `400`)    |
| `orphan`                                            | `true`: unused documents, as the back-office list: used by no node-source, tag, attribute, setting, custom form answer nor reference declared by a bundle (`EntityReferenceProviderInterface`, see [Declaring entity references](../documents-system/application-services.md#declaring-entity-references)), thumbnails excluded; `false`: the others |
| `duplicate`                                         | `true`: documents sharing their file with another document you may read; `false`: the others |
| `createdAt[after\|before]`                          | Dates, bounds included (another value is a `400`)                                   |
| `order[id\|filename\|filesize\|createdAt\|updatedAt]` | `asc` or `desc`                                                                |

```bash
curl 'https://example.com/api/admin/documents?mimeType=image&orphan=true&order[createdAt]=desc' \
    -H "Authorization: Bearer $API_TOKEN"
# Recent images without alternative text in German
curl 'https://example.com/api/admin/documents?mimeType=image&locale=de&exists[alt]=false&createdAt[after]=2026-01-01' \
    -H "Authorization: Bearer $API_TOKEN"
```

#### Document creation

Three endpoints create documents (see [Writes](#writes)). They need `DocumentVoter::CREATE` (`ROLE_ACCESS_DOCUMENTS`);
`folder`, a folder id, files the document in it (`404` when not readable, `FolderVoter::ATTACH` voted). They cannot be
part of a [batch](#batch) (`422`): a download would hold its transaction.

- `POST /api/admin/documents` uploads a file as `multipart/form-data`, parts `file`, `folder` and `allowDuplicates`
  (`1` to store a file again). The rules of the back-office apply: the MIME type is detected from the content, a
  forbidden type (scripts, executables…) or a file above the PHP upload limits is a `422` on `file`, and a readable
  public document storing the same file is reused (and filed in `folder`) unless `allowDuplicates`. The client file
  name only names the document. Another content type is a `415`.
- `POST /api/admin/documents/import` `{"url", "folder"?, "allowDuplicates"?}` downloads `url` (`http` or `https`,
  public addresses only, redirects included, no larger than the PHP upload limit, within 60 seconds) and stores it as
  an upload. A URL that cannot be downloaded, or a file an upload would refuse (its type…), is a `422` on `url`. Its dry
  run only checks the scheme and the rights, without any request.
- `POST /api/admin/documents/embed` `{"url", "folder"?}` creates documents from a media platform page (YouTube,
  Vimeo, SoundCloud, podcast feed…) and answers `{"documents": […]}`: a podcast feed creates one document per episode.
  A media already imported is reused when it is readable and editable. An unsupported URL, or a media the platform does
  not serve, is a `422` on `url`. Its dry run resolves the platform without any request.

```bash
curl -X POST 'https://example.com/api/admin/documents' \
    -H "Authorization: Bearer $API_TOKEN" \
    -F 'file=@poster.jpg' -F 'folder=3'
```

#### Folders and tags

A folder exposes `folderName`, `name` (default translation, else the folder name), `color`, `visible`, `locked`,
`position`, `parent` and its translated names. List the documents of a folder with
`/api/admin/documents?folder={id}`.

A tag exposes `tagName`, `name`, `nameLocale`, `color`, `visible`, `locked`, `position`, `parent`, `childrenOrder`,
`childrenOrderDirection` and its `translations` (`id`, `locale`, `name`, `description` and `documents`). Translation
`documents` are references (`{id, label, labelLocale, accessible}`) read on the item only, `null` in collections. List the nodes
of a tag with `/api/admin/nodes?tags[]={id}`.

Both collections accept `search` (names and translated names), `parent` (id), `missingLocale`, `visible`, `locked` and
`order[id|folderName or tagName|position|createdAt|updatedAt]`, and are sorted by id by default. `missingLocale=de`
lists those without a name in German: no translation, or an empty name, as for the fallback of `name` (an unknown
locale is a `400`).

```bash
curl 'https://example.com/api/admin/tags?parent=4&order[position]=asc' -H "Authorization: Bearer $API_TOKEN"
```

#### Folder writes {#folder-writes}

Folders are written through `FolderManager`, as in the back-office (see [Writes](#writes)):

| Method and path                               | Right                                  | Effect                                                                 |
|-----------------------------------------------|----------------------------------------|------------------------------------------------------------------------|
| `POST /folders`                               | `FolderVoter::CREATE`                  | Creates a root folder (`201`)                                          |
| `POST /folders/{id}/children`                 | `CREATE` on the parent                 | Creates a sub-folder (`201`)                                           |
| `PATCH /folders/{id}`                         | `EDIT`                                 | Merge-patch of `folderName`, `visible`, `locked`, `color`              |
| `DELETE /folders/{id}`                        | `DELETE` (refused for a locked folder) | Deletes the folder and its sub-folders, their documents are kept       |
| `POST /folders/{id}/move`                     | `MOVE`, then `CREATE` on the parent    | `{parent?, position?, before?, after?}`, as a [node move](#node-move)  |
| `PATCH /folders/{id}/translations/{locale}`   | `EDIT`                                 | Translated `name` (see [Translation writes](#translation-writes))      |
| `PUT /documents/{id}/folders`                 | `DocumentVoter::EDIT`, `ATTACH` on each added or removed folder | Replaces the folders of the document with `{folders: [ids]}` |

- A creation takes `folderName` (required), `visible` (default `true`), `locked` (default `false`) and `color`
  (default `#000000`). The folder name is stored as a slug, unique: a blank or used one is a `422`. It is also the
  name of the new folder in the default translation.
- In the default translation, the folder name follows the translated `name` unless the folder is locked or the name
  is already used. Folder translations are not deleted (no `DELETE`): they go with their folder.
- A move under the folder itself or one of its descendants, or a sibling that is not a child of the new parent, is a
  `422`; a referenced folder that does not exist is a `404`.
- Deleting a folder with a locked descendant is a `422`.
- `PUT /documents/{id}/folders` answers the document. It keeps the folders the user cannot read, and an unknown folder
  is a `404`.

```bash
curl -X POST 'https://example.com/api/admin/folders/7/move' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"parent": null, "position": 1}'
```

#### Tag writes {#tag-writes}

Tags are written through `TagManager`, as in the back-office (see [Writes](#writes)):

| Method and path                            | Right                                                    | Effect                                                              |
|--------------------------------------------|----------------------------------------------------------|---------------------------------------------------------------------|
| `POST /tags`                               | `TagVoter::CREATE` (`ROLE_ACCESS_TAGS`)                  | Creates a root tag (`201`)                                          |
| `POST /tags/{id}/children`                 | `CREATE` on the parent                                   | Creates a child tag (`201`)                                         |
| `PATCH /tags/{id}`                         | `EDIT`                                                   | Merge-patch of `tagName`, `visible`, `locked`, `color`, `childrenOrder`, `childrenOrderDirection` |
| `DELETE /tags/{id}`                        | `DELETE` (`ROLE_ACCESS_TAGS_DELETE`, refused for a locked tag) | Deletes the tag and its descendants, tagged nodes are kept    |
| `POST /tags/{id}/move`                     | `EDIT`, then `CREATE` on the parent                      | `{parent?, position?, before?, after?}`, as a [node move](#node-move) |
| `PATCH /tags/{id}/translations/{locale}`   | `EDIT`, `DocumentVoter::ATTACH` on each added document   | Translated `name`, `description` and ordered `documents` (see [Translation writes](#translation-writes)) |

- A creation takes `tagName` (required), `visible` (default `true`), `locked` (default `false`), `color` (default
  `#000000`), `childrenOrder` (`position`, `tagName`, `createdAt` or `updatedAt`, default `position`) and
  `childrenOrderDirection` (`ASC` or `DESC`, default `ASC`). The tag name is stored as a slug, unique: a blank or used
  one is a `422`. It is also the name of the new tag in the default translation. Create several tags at once with a
  [batch](#batch).
- A translation `documents` is the whole list of document ids, in order. Documents already in the translation are
  kept, readable or not (send back the ids of the opaque references); an added document that does not exist or is
  not readable is a `404`. In the default translation, the tag name follows the translated `name` unless the tag is
  locked or the name is already used. Tag translations are not deleted (no `DELETE`): they go with their tag.
- A move under the tag itself or one of its descendants, or a sibling that is not a child of the new parent, is a
  `422`; a referenced tag that does not exist is a `404`.
- Deleting a tag with a locked descendant is a `422`. Dry run a deletion first: its `changes` list every deleted tag,
  and a warning counts the tagged nodes that lose them.

```bash
curl -X PATCH 'https://example.com/api/admin/tags/7/translations/fr' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' -d '{"name": "Concerts", "documents": [12, 4]}'
```

#### Attribute writes {#attribute-writes}

Attributes and attribute groups are written through `AttributeManager`, as in the back-office (see [Writes](#writes)).
Every right needs `ROLE_ACCESS_ATTRIBUTES`, deleting an attribute `ROLE_ACCESS_ATTRIBUTES_DELETE`:

| Method and path                                  | Effect                                                                                     |
|--------------------------------------------------|--------------------------------------------------------------------------------------------|
| `POST /attributes`, `PATCH /attributes/{id}`     | Creates (`201`) or merge-patches `code`, `type`, `color`, `searchable`, `weight`, `group`, `defaultRealm`, `documents` |
| `DELETE /attributes/{id}`                        | Deletes the attribute and its node values; its dry run warns about them                    |
| `PATCH`, `DELETE /attributes/{id}/translations/{locale}` | Translated `label` and `options` (see [Translation writes](#translation-writes))   |
| `POST /attribute_groups`, `PATCH /attribute_groups/{id}` | Creates (`201`) or merge-patches `canonicalName`                                   |
| `DELETE /attribute_groups/{id}`                  | Deletes the group, its attributes are kept without group                                   |
| `PATCH`, `DELETE /attribute_groups/{id}/translations/{locale}` | Translated `name`, unique in its locale                                      |
| `POST /attributes/import`, `GET /attributes/export` | Imports or exports attributes with their group and translations                         |

- The code and the canonical name are stored as unique slugs: a blank or used one is a `422`. `type` is one of `0`
  (string), `1` (date-time), `2` (boolean), `3` (integer), `4` (decimal), `5` (percent), `6` (email), `7` (color),
  `8` (enum), `9` (date) and `10` (country); `color` is `#rrggbb` or `null`.
- `group` and `defaultRealm` are ids or `null`; an unknown one is a `404`. `documents` is the whole ordered list of
  document ids: documents already linked are kept, readable or not; an added document that does not exist or is not
  readable is a `404`.
- Translation violations are reported on the translation in the attribute or group, e.g. `translations[1].label`.
  The default translation is not deleted (`422`).
- The export is the back-office JSON file: a list of attributes with their `group` and `attributeTranslations`. The
  import takes these entries as `attributes`: an attribute is matched by `code` and a group by `canonicalName`, created
  when new, else updated with the values of the entry (translations of other locales and documents are kept). It is
  all or nothing: any invalid entry is a `422` whose violation paths start with its index (`[2][code]`), and nothing
  is saved. It answers the imported `attributes`, in the order of the entries.

```bash
curl 'https://example.com/api/admin/attributes/export' -H "Authorization: Bearer $API_TOKEN" -o attributes.json
curl -X POST 'https://example.com/api/admin/attributes/import?dryRun=1' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d "{\"attributes\": $(cat attributes.json)}"
```

#### Custom form writes {#custom-form-writes}

Custom forms and their fields are written through `CustomFormManager`, as in the back-office (see [Writes](#writes)).
Every right needs `ROLE_ACCESS_CUSTOMFORMS`:

| Method and path                                     | Effect                                                                                  |
|-----------------------------------------------------|-----------------------------------------------------------------------------------------|
| `POST /custom_forms`, `PATCH /custom_forms/{id}`    | Creates (`201`) or merge-patches `displayName`, `email`, `description`, `successMessage`, `confirmationEmailSubject`, `open`, `closeDate`, `color`, `retentionTime` |
| `DELETE /custom_forms/{id}`                         | Deletes the custom form with its fields, answers and their attachments; its dry run warns about them and the nodes losing it |
| `POST /custom_forms/{id}/duplicate`                 | Copies it with its fields, translations, retention time and webhook, without answers (`201` with the copy) |
| `PATCH /custom_forms/{id}/webhook`                  | Merge-patches the CRM webhook: `enabled`, `provider`, `fieldMapping`, `extraConfig` (`ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS`) |
| `PATCH`, `DELETE /custom_forms/{id}/translations/{locale}` | Values in another locale (see [Translation writes](#translation-writes))          |
| `POST /custom_forms/{id}/fields`                    | Adds a field at the end (`201` with the field, as `/custom_form_fields/{id}`)           |
| `PATCH /custom_form_fields/{id}`                    | Merge-patches `label`, `description`, `placeholder`, `type`, `required`, `expanded`, `defaultValues`, `groupName`, `autocomplete` and `crmMapping` |
| `DELETE /custom_form_fields/{id}`                   | Deletes the field with its answer values and their attachments (`ROLE_ACCESS_CUSTOMFORMS_DELETE`, without the right to edit the custom form, as in the back-office); its dry run warns about them |
| `POST /custom_form_fields/{id}/move`                | Places it `first`, `last`, `before` or `after` a `sibling` field id, and into the `groupName` group when set (`""` for none) |
| `PATCH`, `DELETE /custom_form_fields/{id}/translations/{locale}` | `label`, `description`, `placeholder` and `choiceLabels` in another locale |

- The technical `name` is derived from `displayName` on creation (a unique slug, an already used one is a `422`), then
  fixed: answers, exports and integrations refer to it. A `PATCH` ignores it.
- `email` is required: notification addresses separated by commas. `color` is `#rrggbb`; `retentionTime` is `P7D`,
  `P14D`, `P1M`, `P3M`, `P6M`, `P1Y`, `P2Y` or `null` (answers kept for ever), and setting or changing it needs
  `ROLE_ACCESS_CUSTOMFORMS_RETENTION`. Only changed values are validated: a value stored by an earlier version never
  blocks other edits. Deleting a custom form that has answers also needs `ROLE_ACCESS_CUSTOMFORMS_DELETE`
  (`CustomFormAnswerVoter::DELETE_ANSWERS`).
- Translations hold `displayName`, `description`, `email`, `successMessage`, `confirmationEmailSubject` and
  `groupLabels` (labels by field group name); an empty value falls back to the custom form own value, a translation
  left without any value is deleted, and the default locale is a `422` (its values are the custom form own values).
  Violations are reported on the property, e.g. `groupLabels[contact]`.
- The webhook `extraConfig` may hold provider credentials: it is **write-only**. The item only lists
  `webhook.configuredKeys`, a dry run only which keys change. It is merged key by key (`null` removes a key,
  `"extraConfig": null` clears it), starting from an empty configuration when `provider` changes, so that no credential
  of a previous provider is kept. Giving the `url` of the generic HTTP provider without its `auth_header` also forgets
  the stored header. A key must be a configuration field of the provider, with a value of its type (a string, an
  integer, or one of its choices); a missing required one is a `422` once enabled. Prefer a provider reading its
  credentials from the environment over credentials stored in the configuration (see
  [Passing secrets to a provider](../../extensions/webhook-system.md#passing-secrets-to-a-provider)).
- The custom form item lists its `fields` by position, as summaries (`id`, `name`, `label`, `type`, `groupName`,
  `required`); a field is read and written at `/custom_form_fields/{id}`, with its own `ETag` and `/logs`.
- A field `name` is derived from its `label` on creation (with a numeric suffix when the custom form already has it),
  or sent explicitly (unused in the custom form), then fixed: answers and the webhook mapping refer to it. Two fields of
  a custom form never share a label. `type` is `0` string, `1` date-time, `2` text, `4` markdown, `5` boolean,
  `6` integer, `7` decimal, `8` email, `9` documents, `15` single choice, `18` multiple choice, `22` date or
  `25` country; choices are `defaultValues`, separated by commas. Only changed values are validated, as for the custom
  form. Changing the type of a field holding answer values is a dry run warning.
- A field `crmMapping` is the provider field its answers are sent to, stored in the custom form `webhook.fieldMapping`:
  writing it needs `ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS` only when it changes (`403` otherwise), so a user without it still
  edits the other values. `null` or `""` unmaps the field. Map a new field with a `PATCH` once created. Changing it
  validates the whole webhook, as `PATCH /custom_forms/{id}/webhook` does. Deleting a field removes its mapping.
- Field translations hold `label`, `description`, `placeholder` and `choiceLabels`, labels keyed by the choice stored in
  answers, each one distinct (e.g. `choiceLabels[large]`); the default locale is a `422`.

```bash
curl -X POST 'https://example.com/api/admin/custom_form_fields/12/move' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"position": "after", "sibling": 14, "groupName": "contact"}'
curl -X PATCH 'https://example.com/api/admin/custom_forms/3/webhook' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' \
    -d '{"enabled": true, "provider": "brevo", "fieldMapping": {"email": "EMAIL"}, "extraConfig": {"list_id": "12"}}'
```

#### Webhook providers {#custom-form-webhook-providers}

`GET /api/admin/custom_form_webhook_providers` lists the providers a custom form webhook may use, sorted by name, to
build its form. It needs the rights to edit a webhook (`ROLE_ACCESS_CUSTOMFORMS` and
`ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS`), else a `403`:

```json
{
    "providers": [
        {
            "name": "generic_http",
            "label": "Generic HTTP Webhook",
            "configured": true,
            "fields": [
                {"key": "url", "type": "url", "label": "Webhook URL", "help": "The HTTP endpoint to send the webhook to", "required": true, "secret": false, "choices": []}
            ]
        }
    ]
}
```

`name` is the webhook `provider` and `fields` the keys of its `extraConfig`, as declared by the provider
(`getConfigSchema()`), with their `choices` (`value` and `label`) for the `choice` type. `configured` is `false` when the
server misses the credentials of the provider: its webhooks would fail. No value is ever returned: ask for a `secret`
field again, and read which keys are stored in the custom form `webhook.configuredKeys`. Labels are in the language of
the user when the provider gives translation keys.

#### Custom form answers {#custom-form-answers}

Answers hold personal data (IP address, email, values, attachments). They are read with `CustomFormAnswerVoter::READ`
(`ROLE_ACCESS_CUSTOMFORMS`), else a `404`, and written through `CustomFormManager`, as in the back-office (see
[Writes](#writes)): its logs and dry runs only hold answer identifiers and counts, never values.

| Method and path                                    | Effect                                                                                   |
|----------------------------------------------------|------------------------------------------------------------------------------------------|
| `GET /custom_forms/{id}/answers`                   | Answers of the custom form, latest first, without their values (`404` unless the custom form is readable) |
| `GET /custom_form_answers/{id}`                    | The answer with its `values`, in the field order, and its `ETag`                         |
| `POST /custom_form_answers/{id}/process`, `…/unprocess` | Marks the answer as processed now by the user, or not (`PROCESS`); `200` with the answer |
| `DELETE /custom_form_answers/{id}`                 | Deletes the answer, its values and attachments (`ROLE_ACCESS_CUSTOMFORMS_DELETE`); `204` |
| `POST /custom_form_answers/bulk/delete`            | Deletes answers selected by `ids` or by the listing `filters` (see [Bulk actions](#bulk-actions)) |
| `GET /custom_forms/{id}/answers/export`            | Every answer as a `text/csv` attachment (`EXPORT_ANSWERS`)                               |

- **Filters** of the listing: `locale` (the locale of the submission), `processed` (`true` or `false`),
  `submittedAt[after]` and `submittedAt[before]` (bounds included); `order[id|submittedAt]=asc|desc`. The listing is
  registered as `RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer`, its `customForm` filter taken from the path.
- **An answer** holds `customForm` (the IRI `/api/admin/custom_forms/{id}`), `locale`, `ip`, `email` (the first email
  field, when valid), `submittedAt`, `processedAt`, `processedBy` and, on the item only, `values`: `field` (id), `name`,
  `label`, `type`, `groupName`, `value` and, for a documents field, `documents` instead of a value. Attachments are
  private documents, given as references (`id`, `label`, `labelLocale`, `accessible`) and never as file paths nor URLs: read them with
  `/documents/{id}` and `/documents/{id}/download`, which vote on the user again.
- **Processing** is idempotent: processing an answer already processed keeps its first date and user, and logs
  nothing; its dry run lists no change. `processedBy` is the user identifier of a local account (`system` for the
  console, `null` for a user without local account); it follows a renamed user, and is erased when the user is deleted.
  Processing changes the item, hence its `ETag`: send `If-Match` (see [Concurrency](#concurrency)).
- **Export**: columns `ip`, `submitted.date`, one per field (its label), then `locale` once the custom form is
  translated; latest answer first, streamed. A documents field holds one back-office download URL per attachment, or
  its document identifier when Rozier is not installed. A cell starting with `=`, `+`, `-`, `@`, a tab or a carriage
  return is prefixed with `'`, so that spreadsheets do not run it as a formula. The export is logged (count only),
  allowed to read-only tokens, counts as a costly read, and is never part of a [batch](#batch) (`GET`).

```bash
curl -X POST 'https://example.com/api/admin/custom_form_answers/bulk/delete?dryRun=1' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/json' -d '{"filters": {"customForm": "4", "processed": "true", "submittedAt": {"before": "2026-01-01"}}}'
curl 'https://example.com/api/admin/custom_forms/4/answers/export' -H "Authorization: Bearer $API_TOKEN" -o answers.csv
```

#### Folder and tag trees

`/api/admin/folders/tree` and `/api/admin/tags/tree` list the root folders or tags (paginated, sorted by position then
id), `/api/admin/folders/{id}/tree` and `/api/admin/tags/{id}/tree` one folder or tag, with their children down to
`?depth=`, as the [node tree](#node-tree). Each item exposes `id`, `folderName` or `tagName`, `name`, `color`,
`visible`, `locked`, `position`, `childrenCount`, `children` and `childrenNext`.

- Each level holds at most `?childrenPerPage=` children (default 50, max 100), sorted by position then id;
  `childrenCount` is always the total, and `children` is `null` when the requested depth is reached.
- `childrenNext` completes a partial level on the collection, sorted as the tree:
  `/api/admin/folders?parent={id}&order[position]=asc&page=2&itemsPerPage=…` (or `/api/admin/tags?…`), `page=1` when
  `children` is `null`. It is `null` when `children` holds every child.
- Folders and tags are not chrooted: the whole tree is readable with `ROLE_ACCESS_DOCUMENTS` (folders) or
  `ROLE_ACCESS_TAGS` (tags). Tag children follow their position, not the parent tag `childrenOrder`.
- A tree of more than `roadiz_api.admin.tree_max_nodes` loaded items is refused with a `422`.

```bash
curl 'https://example.com/api/admin/tags/4/tree?depth=2' -H "Authorization: Bearer $API_TOKEN"
```

#### Folder document counts

`/api/admin/folders/document_counts?id[]=7&id[]=8` counts the documents of many folders at once, for a folder list or
tree:

```json
{
    "@id": "/api/admin/folders/document_counts",
    "@type": "AdminFolderDocumentCounts",
    "items": {
        "7": { "direct": 12, "subtree": 48 },
        "8": { "direct": 0, "subtree": 0 }
    }
}
```

- `direct` counts the documents filed in the folder itself, `subtree` those of the folder and its descendants, a
  document filed in several of them counting once.
- Documents are those of `/api/admin/documents`: private ones included, raw copies excluded, custom form attachments
  with `ROLE_ACCESS_CUSTOMFORMS` only. `subtree` equals the total of `/api/admin/documents?folder={id}`.
- `id` is required (at most 100 ids, else `400`); unknown, malformed and unreadable ids are left out of `items`.
- Every count comes from one query, whatever the number of folders and their depth.

#### Folder and tag export

`/api/admin/tags/{id}/export` and `/api/admin/folders/{id}/export` export a subtree in one call, as the
[node export](#node-export): the tag or folder and its descendants down to `?depth=` (default 1, 0 for the item
only), each with the content of `/api/admin/tags/{id}` or `/api/admin/folders/{id}`, plus `children`.

- `children` is sorted by position then id. It is `null` when the requested depth is reached, `[]` for an item without
  children. Folders and tags are not chrooted: descendants are not filtered.
- A tag keeps the documents of its translations as `{id, label, labelLocale, accessible}`, opaque when not readable, as on the
  tag item.
- A folder adds `documents`: the documents filed in it, sorted by id, each with the content of
  `/api/admin/documents/{id}` (metadata, folders and public `url`; never the file itself). Only readable documents are
  listed, with the rules of `/api/admin/documents`: private documents have no `url`, custom form answer attachments
  need `ROLE_ACCESS_CUSTOMFORMS`, raw copies are never listed. A document filed in several exported folders is listed
  in each of them.
- `?locale[]=fr&locale[]=en` (or `?locale=fr`) keeps the translations of these locales only (tags, folders and
  documents), default: all; an unknown locale answers `400`.
- An export of more than `roadiz_api.admin.tree_max_nodes` items (tags, or folders and their readable documents) is
  refused with a `422`, before its documents are loaded: lower `depth`, or export the children one by one.

```bash
curl 'https://example.com/api/admin/folders/7/export?depth=2&locale[]=fr' -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "@id": "/api/admin/folders/7/export",
    "@type": "AdminFolderExport",
    "id": 7,
    "folderName": "photos",
    "translations": [{ "locale": "fr", "name": "Photos" }],
    "documents": [{ "@id": "/api/admin/documents/34", "@type": "AdminDocument", "id": 34, "url": "https://example.com/files/abc/photo.jpg", "...": "..." }],
    "children": [{ "@id": "/api/admin/folders/8/export", "id": 8, "...": "...", "documents": [], "children": [] }]
}
```

### Groups

`/api/admin/groups` lists the user groups, as the back-office list: `ROLE_ACCESS_GROUPS`, an
[administration role](#tokens-without-administration) by default, reads every one of them (`GroupVoter::READ`). A group
exposes its `name` (unique), its `roles` as stored (the role hierarchy is not applied, see
[Effective roles](#effective-roles)) and its `userCount`. Filters:
`search` (names); `order[id|name]`. `/api/admin/groups/{id}/logs` lists the changes of the group; membership changes are
logged on each user.

`/api/admin/groups/{id}/users` lists the members of a group, by username, as the back-office members page: it needs
`GroupVoter::EDIT_USERS` (every role the group reaches), else `403`. A member exposes its `id`, `username` and `user`,
the IRI of its account (`/api/admin/users/{id}`), voted again when read. Filters: `search` (usernames);
`order[id|username]`.

Groups are written through `UserGroupManager`, as in the back-office (see [Writes](#writes)); a member change answers
the group and uses its `ETag`. Every right needs `ROLE_ACCESS_GROUPS`:

| Method and path                         | Right                                                                        | Effect                                   |
|-----------------------------------------|------------------------------------------------------------------------------|------------------------------------------|
| `POST /groups`                          | `GroupVoter::CREATE`                                                         | Creates a group without roles (`201`)    |
| `PATCH /groups/{id}`                    | `GroupVoter::EDIT`: a member, or every role the group reaches               | Merge-patch of `name`                    |
| `PUT /groups/{id}/roles`                | `GroupVoter::EDIT_ROLES`: every role the group reaches, and `UserVoter::EDIT_GROUPS` on each member | Replaces the `roles` |
| `POST`, `DELETE /groups/{id}/users/{userId}` | `GroupVoter::EDIT_USERS`, then `UserVoter::EDIT_GROUPS` on the user     | Adds (`200`) or removes (`204`) a member |
| `DELETE /groups/{id}`                   | `GroupVoter::DELETE`: as `EDIT_ROLES`                                        | Deletes the group; its dry run warns about its members |
| `POST /groups/import`, `GET /groups/export` | `GroupVoter::CREATE`, `EDIT_ROLES` on each existing group gaining roles | Imports or exports groups with their roles |
| `GET /groups/{id}/export`               | `GroupVoter::READ`                                                           | Exports the group with its roles         |

- A role is only given or taken away by who holds it (superadmins hold them all): `PUT /groups/{id}/roles` lists the
  others in a `422` on `roles`. A new role must be in the role hierarchy (`422`). The same list again changes nothing.
- An unknown user is a `404`. A user whose groups the user may not change (its own account, a superadmin, a user
  holding a role it lacks, or outside its chroot) is a `403` when it may be viewed (`UserVoter::VIEW`), else the same
  `404`. Adding a member already in the group, or removing a user
  out of it, changes nothing.
- Removing `ROLE_SUPERADMIN` from the last active superadmin, by its roles, its membership or the deletion of its group,
  is a `422`.
- The members of a group get its roles at their next request: their personal tokens stay valid and carry the roles of
  the user as stored, never a copy (see [Automatic revocation](#automatic-revocation) for what revokes them).
- The export is the back-office JSON file: a list of groups with their `name` and `roles` (a list of one group for
  `/groups/{id}/export`). The import takes these
  entries as `groups`: a group is matched by `name`, created with its roles when new, else given the roles it lacks;
  no role is taken away. Every imported role must be held by the user. It is all or nothing: an invalid entry is a
  `422` whose violation paths start with its index (`[2][name]`), and nothing is saved. It answers the imported
  `groups`, in the order of the entries.

```bash
curl -X PUT 'https://example.com/api/admin/groups/3/roles?dryRun=1' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"roles": ["ROLE_ACCESS_NODES", "ROLE_ACCESS_DOCUMENTS"]}'
curl -X POST 'https://example.com/api/admin/groups/3/users/12' -H "Authorization: Bearer $API_TOKEN"
```

### Node-type decorators

`/api/admin/node_type_decorators` lists the node-type decorators, as the back-office list: `ROLE_ACCESS_NODETYPES`, an
[administration role](#tokens-without-administration) by default, reads every one of them
(`NodeTypeDecoratorVoter::READ`). A decorator overrides a property of a node-type or of one of its fields without
changing the node-type files; `/api/admin/node_types` and the back-office forms apply them. It exposes `path`
(`Page.content` for a field property, `Page.` for a node-type property), `property` and its typed `value`. Filters:
`nodeType` (a name: the decorators of the node-type and of its fields), `property` and `order[id|path|property]`. Sorted
by id by default.

Decorators are written through `NodeTypeDecoratorManager`, as in the back-office (see [Writes](#writes)). A change
applies to the next requests, and to the next operations of a [batch](#batch):

| Method and path                    | Right                                                   | Effect                                     |
|------------------------------------|---------------------------------------------------------|--------------------------------------------|
| `POST /node_type_decorators`       | `NodeTypeDecoratorVoter::CREATE`                        | Creates a decorator (`201`)                |
| `PATCH /node_type_decorators/{id}` | `NodeTypeDecoratorVoter::EDIT`                          | Merge-patch of `path`, `property`, `value` |
| `DELETE /node_type_decorators/{id}`| `NodeTypeDecoratorVoter::DELETE` | Deletes the decorator                      |

- `property` is a node-type property (`display_name`, `description`, `color`, `highlighted`) with a path without
  field, or a field property (`field_label`, `field_description`, `field_placeholder`, `field_visible`,
  `field_universal`, `field_min_length`, `field_max_length`) with a field. The path must name an existing node-type
  and field, and a path has one decorator per property: else a `422`.
- `value` matches the property, as the back-office field: a boolean for `highlighted`, `field_visible` and
  `field_universal`, an integer or `null` for `field_min_length` and `field_max_length`, a `#rrggbb` colour or `null`
  for `color`, else a text of at most 255 characters or `null` (trimmed, blank stored as `null`). Changing the property
  revalidates the value: send both. A stored path is only checked when it changes, a stored value when it or the
  property changes.

```bash
curl -X POST 'https://example.com/api/admin/node_type_decorators' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"path": "Page.content", "property": "field_max_length", "value": 500}'
curl 'https://example.com/api/admin/node_type_decorators?nodeType=Page' -H "Authorization: Bearer $API_TOKEN"
```

### Redirections

`/api/admin/redirections` lists the redirections, as the back-office list: `ROLE_ACCESS_REDIRECTIONS` reads every
one of them. A redirection exposes its `query` (the redirected path, unique), `redirectUri`, `type` (`301` or `302`),
`redirectNodeSource`, `useCount` (how many times it was followed), `createdAt` and `updatedAt`.

- `redirectNodeSource` is the target node-source, `{id, node, locale, label, accessible}`, or `null` for a redirection
  to `redirectUri`. `node`, `locale` and `label` are `null`, and `accessible` is `false`, when the user may not read
  its node.
- Filters: `search` (query and redirect URI), `node` (id of a readable node, else `404`: the redirections to one of
  its node-sources), `locale` (language of the target node-source; an unknown locale is a `400`, and a target the user
  may not read never matches), `type` (`301` or `302`, else `400`); `order[id|query|type|useCount|createdAt|updatedAt]`. Sorted
  by id by default.
- Following a redirection changes its `useCount` and `updatedAt`.
- `/api/admin/redirections/{id}/logs` needs `ROLE_ACCESS_LOGS` too. The changes of a redirection to a node-source are
  logged on that node-source, see `/api/admin/node_sources/{id}/logs`.

```bash
curl 'https://example.com/api/admin/redirections?node=12&order[useCount]=desc' -H "Authorization: Bearer $API_TOKEN"
```

Redirections are written through `RedirectionManager`, as in the back-office (see [Writes](#writes)):

| Method and path              | Right                                                  | Effect                                                     |
|------------------------------|--------------------------------------------------------|------------------------------------------------------------|
| `POST /redirections`         | `RedirectionVoter::CREATE`                             | Creates a redirection (`201`)                              |
| `PATCH /redirections/{id}`   | `RedirectionVoter::EDIT`                               | Merge-patch of `query`, `redirectUri`, `type`, `redirectNodeSource` |
| `DELETE /redirections/{id}`  | `RedirectionVoter::DELETE`                             | Deletes the redirection                                    |

- A creation takes `query` (required), `redirectUri`, `type` (default `301`) and `redirectNodeSource`, a node-source id
  (the `id` of a node `sources`). Query and URI are trimmed, an empty URI is `null`, as in the back-office form.
- A target node-source that does not exist or whose node the user may not read (outside the chroot) is a `404`.
- A blank query, one longer than 255 characters or already used by another redirection, a URI longer than 2048
  characters, or a `type` other than `301` and `302` is a `422`. Core checks no redirection loop: a query equal to
  its own target is accepted, as in the back-office.
- A redirection to a node-source whose node the user may not read can be read, but neither changed nor deleted
  (`403`).
- `If-Match` takes the ETag of the redirection, which leaves out `useCount` and `updatedAt`: following a redirection
  does not change it.
- `POST /redirections/bulk/delete` deletes several redirections, see [Bulk actions](#bulk-actions).

```bash
curl -X POST 'https://example.com/api/admin/redirections' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"query": "/old-page", "redirectNodeSource": 34, "type": 301}'
```

### Settings

`/api/admin/settings` and `/api/admin/setting_groups` list the settings and their groups, as the back-office:
`ROLE_ACCESS_SETTINGS`, an [administration role](#tokens-without-administration) by default, reads every one of them,
hidden settings included.

- A setting exposes `name`, `description`, `visible`, `secret`, `type`, `settingGroup` (id or `null`),
  `defaultValues` (the comma-separated choices of an enumeration), `value` and `hasValue`. A group exposes `name` and
  `inMenu`.
- `type` is one of `0` (string), `1` (date-time), `2` (text), `4` (Markdown), `5` (boolean), `6` (integer), `7`
  (decimal), `8` (email), `9` (document), `11` (colour), `15` (enumeration), `18` (multiple), `23` (JSON), `24` (CSS)
  and `26` (YAML). `value` is a boolean for a boolean setting, a document id for a document setting, else the stored
  string (a date-time as ISO 8601).
- Filters: `search` (names and descriptions, never values), `group` (id) and `order[id|name|type]` for settings;
  `search` and `order[id|name]` for groups. Sorted by id by default.

**Secret settings.** The value of a secret setting is [write-only](#writes): `value` is always `null`, and `hasValue`
tells whether one is stored. No export holds it either, and changing it leaves the ETag of the setting unchanged. A
given value is always validated; the stored one never is: making a setting non-secret or changing its type clears its
value, unless the same request gives one (even the stored one). An import does the same. Twig and `bag('settings')`
still read it.

Settings and groups are written through `SettingManager`, as in the back-office (see [Writes](#writes)):

| Method and path                                  | Right                                               | Effect                                                     |
|--------------------------------------------------|-----------------------------------------------------|------------------------------------------------------------|
| `POST /settings`                                 | `SettingVoter::CREATE`                              | Creates a setting (`201`)                                  |
| `PATCH /settings/{id}`                           | `SettingVoter::EDIT`                                | Merge-patch of `name`, `description`, `visible`, `secret`, `type`, `settingGroup`, `defaultValues`, `value` |
| `DELETE /settings/{id}`                          | `SettingVoter::DELETE`                              | Deletes the setting                                        |
| `POST /setting_groups`, `PATCH /setting_groups/{id}` | `SettingVoter::CREATE`, `EDIT`                  | Creates (`201`) or merge-patches `name` and `inMenu`       |
| `DELETE /setting_groups/{id}`                    | `SettingVoter::DELETE`                              | Deletes the group, its settings are kept without group; its dry run warns about them |
| `POST /settings/import`, `GET /settings/export`  | `SettingVoter::CREATE` for each entry, `ROLE_ACCESS_SETTINGS` | Imports or exports settings with their group     |

- The name of a setting is stored lowercase, any character other than an ASCII letter as `_`; a blank or used name is
  a `422`, as is a blank or used group name. `settingGroup` is an id or `null`; an unknown group is a `404`. A blank
  `description` or `defaultValues` is stored as `null`.
- `value` is a scalar or `null`, validated against the type as in the back-office: an email, an integer, a decimal, an
  ISO 8601 date-time, valid JSON or YAML, one of the `defaultValues` of an enumeration, or the id of an existing
  document the user may attach (`DocumentVoter::ATTACH`; refused or unknown: the same `422`). A stored value is only
  checked when it or the type changes. An absent `value` keeps the stored one.
- The `openid_default_roles` setting [grants roles](../first-steps/manual_config.md#openid-sso-authentication): only a
  superadmin creates, changes, renames, imports or deletes it (`403`).
- The export is the back-office JSON file, `?group={id}` for the settings of a group (unknown: `404`): a list of
  settings with their `settingGroup` and `secret` flag, never a value. The import takes these entries as `settings`: a
  setting is matched by its name and its group by name, created when new, else updated with the values of the entry.
  A `value` only initializes a new setting, a stored value is never overwritten. It is all or nothing: any invalid
  entry is a `422` whose violation paths start with its index (`[2][value]`), and nothing is saved. It answers the
  imported `settings`, in the order of the entries.

```bash
curl -X PATCH 'https://example.com/api/admin/settings/12' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' -d '{"secret": true, "value": "sk_live_…"}'
curl 'https://example.com/api/admin/settings/export?group=3' -H "Authorization: Bearer $API_TOKEN" -o settings.json
```

### Realms

`/api/admin/realms` lists the realms, as the back-office: `ROLE_ACCESS_REALMS`, an
[administration role](#tokens-without-administration) by default, reads every one of them. To make a node join or leave
a realm, see [Node realms](#node-realms).

- A realm exposes `name`, `type` (`plain_password`, `bearer_role` or `bearer_user`), `behaviour` (`none`, `deny` or
  `hide_blocks`), `hasPassword`, `role`, `serializationGroup` and `users` (ids).
- Filters: `search` (names), `type`, `behaviour` and `order[id|name|type|behaviour]`. Sorted by id by default.

**Passwords.** The password of a realm is [write-only](#writes) and stored hashed; `hasPassword` tells whether one is
stored. A password realm only hides content from visitors who do not know it (sent as `?password=` and cacheable):
protect private content with a role or user realm.

Realms are written through `RealmManager`, as in the back-office (see [Writes](#writes)):

| Method and path         | Right                                                  | Effect                                                                    |
|-------------------------|--------------------------------------------------------|---------------------------------------------------------------------------|
| `POST /realms`          | `RealmManagementVoter::CREATE`                         | Creates a realm (`201`)                                                   |
| `PATCH /realms/{id}`    | `RealmManagementVoter::EDIT`                           | Merge-patch of `name`, `type`, `behaviour`, `plainPassword`, `role`, `serializationGroup`, `users` |
| `DELETE /realms/{id}`   | `RealmManagementVoter::DELETE`                         | Deletes the realm: its nodes leave it; its dry run warns about them       |

- `name` is trimmed and unique, made of letters, digits, `_` and spaces. `type` and `behaviour` take the values above,
  `plain_password` and `none` by default.
- The credential of the type is required: `plainPassword` for `plain_password`, `role` for `bearer_role`, at least one
  of `users` (user ids, an unknown one being a `404`) for `bearer_user`. A `null` or empty `plainPassword` keeps the
  stored one.
- `role` must be a role of the role hierarchy the user holds, as the back-office list; a stored role the user does not
  hold is kept when unchanged.
- `serializationGroup` widens the API normalization context of the users the realm grants: only a superadmin may
  change it (`422` otherwise, a stored group is kept); it is stored as a lowercase slug, and must be unique. It is
  never derived from the name.
- Deleting a realm makes its nodes leave it, inherited ones included, and its attribute values lose it, as in the
  back-office: they are no longer protected.

```bash
curl -X POST 'https://example.com/api/admin/realms' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"name": "Members", "type": "bearer_role", "role": "ROLE_ACCESS_NODES", "behaviour": "deny"}'
curl -X PATCH 'https://example.com/api/admin/realms/3' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' -d '{"plainPassword": "a new password"}'
```

### Translations

`/api/admin/translations` lists the translations (languages) of the website, available or not, default first: every
back-office user reads them. A translation exposes its `locale`, `name`, `defaultTranslation`, `available` and
`overrideLocale` (the locale of public URLs, if any).

Translations are written through `TranslationManager`, as in the back-office (see [Writes](#writes)). Every right needs
`ROLE_ACCESS_TRANSLATIONS`, an administration role by default: a
[token without administration](#tokens-without-administration) still reads translations, but gets a `403` on every
write, dry runs included.

| Method and path                         | Right                              | Effect                                                         |
|-----------------------------------------|------------------------------------|----------------------------------------------------------------|
| `POST /translations`                    | `TranslationVoter::CREATE`         | Creates a translation, never the default one (`201`)           |
| `PATCH /translations/{id}`              | `TranslationVoter::EDIT`           | Merge-patch of `name`, `locale`, `available`, `overrideLocale` |
| `POST /translations/{id}/make_default`  | `TranslationVoter::MAKE_DEFAULT`   | Makes it the only default translation                          |
| `DELETE /translations/{id}`             | `TranslationVoter::DELETE`         | Deletes it with its node-sources and its document, folder and tag translations; its dry run counts them in `warnings` |

- `name` and `locale` are trimmed; `overrideLocale` is slugified, a blank one is `null`. A blank or used name, locale
  or override locale, a name longer than 250 characters, a locale or override locale longer than 10 is a `422`.
- A new `locale` must be one of the locales of the back-office form; a stored locale outside that list is kept.
- The default translation can neither be disabled nor deleted, and an unavailable translation cannot become the
  default one (`422`): make another translation default first. Making the default translation default again changes
  nothing.

```bash
curl -X POST 'https://example.com/api/admin/translations' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"name": "Deutsch", "locale": "de", "available": false}'
curl -X POST 'https://example.com/api/admin/translations/3/make_default?dryRun=1' -H "Authorization: Bearer $API_TOKEN"
```

### Users

Users are personal data. `/api/admin/users` lists the accounts the user may view, filtered in the query as
`UserVoter::VIEW`: `ROLE_ACCESS_USERS` is required, superadmins are only listed to superadmins, and a chrooted user
only lists the users chrooted inside its own chroot. A user exposes its `username`, `email`, `locale`, details
(`publicName`, `firstName`, `lastName`, `company`, `pictureUrl`), account state (`enabled`, `locked`, `expiresAt`,
`credentialsExpiresAt`, `lastLogin`), `hasPassword` (`false` for an invited or single sign-on account), its direct
`roles` (its groups' roles excepted), `groups` (`{id, name}`) and `chroot` (`{id, nodeName}`). Passwords, confirmation
tokens and two-factor secrets are never exposed.

- Filters: `search` (username, email, public, first and last names), `enabled` (`true` or `false`, else `400`),
  `group` (members of a group id); `order[id|username|email|lastLogin|createdAt|updatedAt]`. Sorted by username by
  default, as the back-office list.
- `/api/admin/users/{id}` is readable as `UserVoter::VIEW`: its own account to anyone, other accounts as listed, else
  `404`. Its ETag leaves out `lastLogin` and `updatedAt`, changed by each login.
- `/api/admin/users/{id}/logs` lists the changes of the account (`UserVoter::VIEW_HISTORY`: its own account, or
  `ROLE_ACCESS_LOGS` and `ROLE_ACCESS_USERS`). The actions of the user are in the global history,
  `/api/admin/logs?user[]={id}`.
- `/api/admin/roles` lists every role of the role hierarchy, sorted, with `assignable`: whether the token holds it, role
  hierarchy applied, and `includes`: the roles it directly includes, which may include others. A role or a group is only
  given by who holds every role it reaches.
- `/api/admin/users/{id}/effective_roles` gives the roles the user reaches, see [Effective roles](#effective-roles).

Users are written through `UserManager` and `UserGroupManager`, as in the back-office (see [Writes](#writes)):

| Method and path                 | Right                                                           | Effect                                              |
|---------------------------------|-----------------------------------------------------------------|-----------------------------------------------------|
| `POST /users`                   | `UserVoter::CREATE` (`ROLE_ACCESS_USERS`), `GroupVoter::ASSIGN` on each group | Creates a user (`201`)                  |
| `PATCH /users/{id}`             | `UserVoter::EDIT`, and `EDIT_DETAIL` for the details            | Merge-patch of the identity and of the details      |
| `PATCH /users/{id}/security`    | `UserVoter::EDIT_SECURITY`                                      | Merge-patch of `enabled`, `locked`, `expiresAt`, `credentialsExpiresAt` |
| `PUT /users/{id}/roles`         | `UserVoter::EDIT_ROLES`                                         | Replaces the roles of the user itself with `roles`  |
| `PUT /users/{id}/groups`        | `UserVoter::EDIT_GROUPS`, `GroupVoter::ASSIGN` on each added or removed group | Replaces its groups with `groups` (ids); with `ROLE_ACCESS_GROUPS` but not `ROLE_ACCESS_USERS`, use the [group members](#groups) instead |
| `PUT /users/{id}/chroot`        | `UserVoter::EDIT_CHROOT` (superadmins only)                     | Sets its `chroot` (node id, or `null`)              |
| `DELETE /users/{id}`            | `UserVoter::DELETE` (`ROLE_ACCESS_USERS_DELETE`)                | Deletes the user                                    |
| `DELETE /users/{id}/two_factor` | `UserVoter::EDIT_SECURITY`                                      | Resets the two-factor authentication (RoadizTwoFactorBundle) |

- Acting on another user requires holding every role it has and a chroot at least as wide as its own; only a
  superadmin acts on a superadmin, or changes the account state, roles or groups of its own account (`403`).
- A creation takes `email`, `username`, `locale`, `plainPassword` and `groups` (ids; an unknown group is a `404`, a
  group reaching a role the user lacks a `403`). Without `plainPassword`, the new user is invited by email to choose
  its own, after the commit and never on a dry run. A user created by a chrooted user inherits its chroot.
- `PATCH /users/{id}` takes the identity (`email`, `username`, `locale`, `plainPassword`, `currentPassword`) and the
  details (`publicName`, `firstName`, `lastName`, `company`, `pictureUrl`). Each part is only voted when one of its
  properties is sent, and both are saved in one transaction. Strings are trimmed (passwords excepted) and empty
  details are `null`, as in the back-office forms.
- On its own account, changing the email, the username or the password requires `currentPassword` (`422` on
  `currentPassword`). Only the write verifies it: a dry run, alone or in a [batch](#batch), requires it but never tells
  whether it is right. Wrong ones are written to the application logs (not to the history: it is rolled back with the
  refused write) and limited by the `current_password` limiter, shared with the
  [token creation page](#token-creation-page) and the back-office: `429` with `Retry-After` beyond 5 per 15 minutes and
  user, reset by the right one.
- An account without password (single sign-on, `hasPassword: false`) cannot change its own email, username nor password
  through the API (`422` on `currentPassword`): its user does it from the back-office, less than 5 minutes after
  logging in.
- A chrooted user may not choose the password, email or username of another user (`422`): they are
  invited instead.
- `locale` is `en`, `fr` or `null` (the site default), as in the back-office form, and only checked when it changes.
  An invalid or already used email or username, a weak password, deleting its own account, or disabling, locking,
  expiring or deleting the last active superadmin is a `422`.
- Passwords are [write-only](#writes). Changing the password or the email, disabling or locking the account revokes
  every personal token of the user (see [Automatic revocation](#automatic-revocation)).
- Tokens [without administration](#tokens-without-administration) are never granted `ROLE_ACCESS_USERS`: they list,
  create and change no other user (`403`, `404` for another account), and never change the account state of their
  own. Their own identity and details stay editable, as for any user, credentials with `currentPassword`.
- Roles, groups and chroot never give more than the user holds. `PUT /users/{id}/roles` only gives or takes away
  roles the user holds (superadmins hold them all), and gives no role unknown to the role hierarchy (`422`); the roles
  of the groups are kept. `PUT /users/{id}/groups` refuses an added or removed group reaching a role the user lacks
  (`403`), an unknown group is a `404`. `PUT /users/{id}/chroot` requires `chroot` (`400` without it, `null` for
  none) and takes a node the user may read (its own chroot or a descendant, else `404`); a chrooted user may not
  remove a chroot (`422`). Taking `ROLE_SUPERADMIN` away from the last active superadmin, directly or with its groups,
  is a `422`.
- Roles are reloaded at each request: a role taken away applies to the next request of the user, without revoking its
  tokens.
- The `users` listing has bulk actions `enable`, `disable` and `delete` (see [Bulk actions](#bulk-actions)).

`DELETE /api/admin/users/{id}/two_factor`, declared by RoadizTwoFactorBundle, resets the two-factor authentication
through `TwoFactorResetter`, as the back-office: the user logs in with their password alone and sets it up again. The
reset is logged, revokes every personal token of the user and notifies them by email after the commit. A user without
two-factor authentication is a `422`. Its `If-Match` is the ETag of `/api/admin/users/{id}`.

Superadmins administer the personal tokens of any user (`ApiTokenVoter::ADMINISTER`, so never with a token
[without administration](#tokens-without-administration)):

- `GET /api/admin/users/{id}/tokens` lists the active tokens of the user, newest first, with the fields of
  [your tokens](#listing-and-revoking-your-tokens) but `current`. The secret and its hash are never exposed. Other
  users get a `403`, before the user is read; an unknown user is a `404`.
- `GET` and `DELETE /api/admin/users/{id}/tokens/{tokenId}` read and revoke one of them: `404` unless the user is
  viewable and the token is theirs and active, then `403` unless superadmin. The revoked token gets a `401` on its next
  request, as does its whole session for a browser application. The revocation is logged on the user, who is not
  notified, as when revoking your own tokens. The ETag leaves out `id`, `expiresAt` and `lastUsedAt`, which a
  [rotation](#token-rotation) changes.

```bash
curl -X DELETE 'https://example.com/api/admin/users/12/tokens/42' -H "Authorization: Bearer $API_TOKEN"
```

```bash
curl -X POST 'https://example.com/api/admin/users' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/ld+json' -d '{"email": "ada@example.com", "username": "ada", "locale": "en", "groups": [3]}'
```

### Effective roles

`/api/admin/users/{id}/effective_roles` and `/api/admin/groups/{id}/effective_roles` list the roles a user or a group
reaches, role hierarchy applied, sorted by name, with what gives each of them:

```json
{
    "id": 12,
    "complete": true,
    "roles": [
        {"role": "ROLE_ACCESS_PREVIEW", "direct": false, "groups": [], "includedIn": ["ROLE_BACKEND_USER"]},
        {"role": "ROLE_ACCESS_TAGS", "direct": false, "groups": [{"id": 3, "name": "Editors"}], "includedIn": []},
        {"role": "ROLE_BACKEND_USER", "direct": true, "groups": [{"id": 3, "name": "Editors"}], "includedIn": []}
    ]
}
```

- `direct`: given to the user, or to the group, itself. `groups`: the groups of the user holding it (always empty for a
  group). `includedIn`: the other listed roles directly including it. A role may have several origins; `ROLE_DEFAULT`,
  which every user has, has none.
- The roles of a group the user may not read (`GroupVoter::READ`: `ROLE_ACCESS_GROUPS`) are left out, and `complete` is
  `false`: other roles may be reached.
- The roles are those of the account: a token [without administration](#tokens-without-administration) holds fewer of
  them, listed by `/api/admin/me`.

### Webhooks

`/api/admin/webhooks` lists the webhooks, oldest first, as the back-office list: `ROLE_ACCESS_WEBHOOKS`, an
[administration role](#tokens-without-administration) by default, reads every one of them.

- A webhook exposes its `id` (a UUID), `messageType`, `description`, `uri`, `payload`, `hasSecret`, `throttleSeconds`,
  `automatic`, `rootNode` (node id, `null` without root node or when the user may not read it), `lastTriggeredAt` and
  `createdAt`.
- `messageType` is one of the message types of the back-office form, by class:
  `RZ\Roadiz\CoreBundle\Webhook\Message\GenericJsonPostMessageInterface`, `…\GitlabPipelineTriggerMessageInterface`
  and `…\NetlifyBuildHookMessageInterface`.
- Filters: `search` (descriptions); `order[createdAt|description|messageType|lastTriggeredAt]`.

**Secret.** The secret signs the messages of the webhook: it is [write-only](#writes). `hasSecret` tells whether one is
stored. Replacing it leaves the ETag unchanged (a webhook exposes no `updatedAt` for this reason). In a `PATCH`, an
absent `secret` is kept, `null` or an empty string removes it, a string replaces it.

Webhooks are written and triggered through `WebhookManager`, as in the back-office (see [Writes](#writes)):

| Method and path                 | Right                                          | Effect                                                     |
|---------------------------------|------------------------------------------------|------------------------------------------------------------|
| `POST /webhooks`                | `WebhookVoter::CREATE`                         | Creates a webhook (`201`)                                  |
| `PATCH /webhooks/{id}`          | `WebhookVoter::EDIT`                           | Merge-patch of `messageType`, `description`, `uri`, `payload`, `throttleSeconds`, `automatic`, `rootNode`, `secret` |
| `DELETE /webhooks/{id}`         | `WebhookVoter::DELETE`                         | Deletes the webhook                                        |
| `POST /webhooks/{id}/trigger`   | `WebhookVoter::TRIGGER` | Triggers the webhook now; its message is sent after the commit |

- A blank `description`, a `uri` that is not a URL, an unknown `messageType`, a `throttleSeconds` below 1, or a secret
  longer than 255 characters is a `422`. `payload` is a JSON object or `null`, sent as is with the message.
- `rootNode` is the id of a node the user may read, else a `404`. The dry run of a change replacing or removing a root
  node the user may not read reports it with a `null` `from`.
- A webhook triggered less than `throttleSeconds` ago, or refused by the rate limiter, is a `422`; its dry run only
  checks the delay. A trigger sets `lastTriggeredAt`.
- `/api/admin/webhooks/{id}/logs` needs `ROLE_ACCESS_LOGS` too.

```bash
curl -X PATCH 'https://example.com/api/admin/webhooks/0193b0c4-…' -H "Authorization: Bearer $API_TOKEN" \
    -H 'Content-Type: application/merge-patch+json' -d '{"secret": "whsec_…", "throttleSeconds": 120}'
curl -X POST 'https://example.com/api/admin/webhooks/0193b0c4-…/trigger' -H "Authorization: Bearer $API_TOKEN"
```

### Usage

`/api/admin/{resource}/{id}/usage` tells where an entity is used, one group per kind of usage, as far as the user may
read. The entity itself must be readable, else `404`.

```json
{
    "@id": "/api/admin/documents/34/usage",
    "@type": "AdminUsage",
    "id": 34,
    "groups": [
        {
            "key": "nodes",
            "label": "Node-sources",
            "total": 212,
            "items": [{ "node": 7, "locale": "en", "title": "About", "field": "images", "hotspot": null, "imageCropAlignment": null, "page": 7 }],
            "next": "/api/admin/documents/34/usage?group=nodes&page=2"
        },
        { "key": "tags", "label": "Tags", "total": 1, "items": [{ "id": 5, "label": "Backend" }], "next": null }
    ]
}
```

- Each group holds at most `?itemsPerPage=` items (default 50, max 100); `total` counts every readable item.
- `next` links the next page of a group: `?group={key}&page=` returns that group alone. An unknown group, a `page`
  without `group` or an invalid number is a `400`.
- A group too large to compute (since `0.15.0`, e.g. `markdown_links`) does not fail the response: it is
  `{"key", "label", "total": null, "items": [], "next": null, "error": "<message>"}` among the other groups. Requested
  alone (`?group={key}`), it answers `422`.
- **Security**: items the user may not read are left out **and not counted**, so a total never reveals them. A group
  that needs a role the user lacks is empty (`total: 0`); the list of groups only depends on the entity type.
- Nodes are filtered as `NodeVoter::READ` (`ROLE_ACCESS_NODES`, node chroot), all statuses included, and through the
  node-type fields the user may view (`NodeTypeFieldVoter::VIEW`).

| Entity        | Group                 | Items                                  | Lists                                                                    |
|---------------|-----------------------|----------------------------------------|--------------------------------------------------------------------------|
| document      | `nodes`               | `node`, `locale`, `title`, `field`, `hotspot`, `imageCropAlignment` | Node-source fields holding the document     |
| document      | `tags`                | `id`, `label`, `labelLocale`           | Tags whose translations hold it (`TagVoter::READ`)                       |
| document      | `attributes`          | `id`, `label` (code)                   | Attributes holding it (`ROLE_ACCESS_ATTRIBUTES`)                         |
| document      | `custom_form_answers` | `id`, `customForm`, `label`            | Custom form answers it is linked to (`CustomFormAnswerVoter::READ`)      |
| node          | `nodes`               | `node`, `nodeName`, `title`, `field`   | Nodes referencing it in a `nodes` field                                  |
| node          | `markdown_links`      | `node`, `locale`, `title`, `field`     | Node-source Markdown fields linking to it (since `0.15.0`)               |
| node          | `placements`          | `node`, `nodeName`, `nodeType`, `title`, `status`, `visible`, `locales`, `field` | Its placements as a [shared block](../nodes-system/node_types.md#shared-blocks), deleted ones excepted |
| tag           | `nodes`               | `node`, `nodeName`, `title`            | Nodes tagged with it                                                     |
| custom form   | `nodes`               | `node`, `nodeName`, `title`, `field`   | Nodes holding it in a `custom-forms` field                               |
| any entity    | `node_relations`      | `node`, `locale`, `title`, `field`     | Node-sources referencing it in a `many-to-many` or `many-to-one` field   |

`title` is the node-source title, or the title in the default translation for node-level relations.

In the `nodes` group of a document, `hotspot` and `imageCropAlignment` are those set on the usage itself, which replace
the ones of the document there; `null` when the usage does not override them.

Every item with a `node` adds its `page`: the node itself when it is reachable (reachable node-type, not a `shadow`
node), else its closest reachable ancestor, e.g. the page holding a block, so that a client can open it. `page` is
`null` when there is none, or when it is outside the user's chroot. Your own usage groups get it too when their items
have a `node` id. The
`node_relations` group appears for every entity class configured as the `classname` of a `many-to-many` or
`many-to-one` node-type field (proxied fields included), so your own entities get it without code once they have a
usage operation.

The `placements` group only exists when a node-type declares `sharedBlock`, and not for a placement. Its items are in
the `nodes` group too, so the `total` of [usage counts](#usage-counts) counts them twice: use `groups.placements`. Their
`locales` tell the languages a placement lacks. `/api/admin/node_types` gives the declaration of each node-type
(`sharedBlock`: `field` and `container`, or `null`, also when the user may not view the field).

`markdown_links` resolves the internal links of the Markdown fields the user may view as the `broken_markdown_links`
report does (root-relative path, optional locale prefix, node name or URL alias as last segment, see
[Reports](#reports)), whatever the locale of the path: one item per node-source and field, sorted by node, node-source
then field. Candidates are the node-sources whose Markdown fields hold a root-relative link and `/` followed by the
node name or one of its URL aliases at the end of a path segment (followed by `)`, `.html`, `?`, `#`, a link title,
`/)`, a line break or the end of the text); their links are then parsed. More than 5000 candidates make the group an
error (`422` with `?group=markdown_links`).

```bash
curl 'https://example.com/api/admin/documents/34/usage?group=nodes&page=2&itemsPerPage=100' \
    -H "Authorization: Bearer $API_TOKEN"
```

#### Usage counts

`/api/admin/{resource}/usage_counts?id[]=1&id[]=2` returns the group totals of many entities at once, e.g. to show
usage counts in a listing without one request per row:

```json
{
    "@id": "/api/admin/documents/usage_counts",
    "@type": "AdminUsageCounts",
    "items": {
        "34": { "groups": { "attributes": 0, "custom_form_answers": 0, "nodes": 212, "tags": 1 }, "total": 213 },
        "35": { "groups": { "attributes": 0, "custom_form_answers": 0, "nodes": 0, "tags": 0 }, "total": 0 }
    }
}
```

- `id` is required (`id[]=` repeated, or `id=` once), at most 100 ids, else `400`.
- Each entity is checked as its `/usage` endpoint: unknown, malformed and unreadable ids are left out of `items`
  (no `404`, no `403`). `items` is an object keyed by id, `{}` when none is readable.
- Each count is exactly the `total` of the group in `/usage`, with the same security: hidden items are not counted.
  `total` sums the groups (an item used in two groups counts twice). A group too large to compute (`markdown_links`)
  is `null`, and so is `total`.
- Cost: a group of a declared reference (see below) is counted for all the ids in one query; `markdown_links` parses
  the node-sources holding internal links once for all the ids (`null` beyond 5000 of them); other groups count each
  entity on its own. Prefer counting one page of a listing at a time.

```bash
curl 'https://example.com/api/admin/tags/usage_counts?id[]=5&id[]=6' -H "Authorization: Bearer $API_TOKEN"
```

#### Declared references

The `nodes`, `tags`, `attributes` and `custom_form_answers` groups of documents, and the `nodes` groups of nodes, tags
and custom forms, come from **declared references** (see
[Declaring entity references](../documents-system/application-services.md#declaring-entity-references)): an
association of a referrer entity (`NodesSourcesDocuments::$document`, `NodesTags::$tag`…) declared by an
`EntityReferenceProviderInterface`, plus a **referrer describer** (`AdminReferrerDescriberInterface`, autoconfigured,
experimental) for the referrer class. Each reference to the entity class whose referrer has a describer becomes a
group (sorted by key, after the contributors' groups), listed and counted in SQL. A reference without describer has no
group.

To list the events using a document, declare the reference (`EventDocument::$document`) and describe its referrers:

```php
namespace App\Api\Usage;

use App\Entity\Event;
use App\Entity\EventDocument;
use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminReferrerDescriberInterface;
use RZ\Roadiz\ApiBundle\Repository\AdminReferenceRepository;
use RZ\Roadiz\CoreBundle\Reference\EntityReference;

final readonly class EventDocumentDescriber implements AdminReferrerDescriberInterface
{
    public function __construct(private AdminReferenceRepository $referenceRepository)
    {
    }

    public function getSourceClass(): string
    {
        return EventDocument::class;
    }

    public function getKey(): string
    {
        return 'events';
    }

    public function getLabel(): string
    {
        return 'Events';
    }

    // $qb selects the referrers ($alias) of the document(s), joined to them as "{$alias}_target".
    public function restrict(QueryBuilder $qb, string $alias, EntityReference $reference): ?string
    {
        $qb->innerJoin($alias.'.event', $alias.'_event');
        $item = $alias.'_event.id'; // one item per event, even if it holds the document twice

        // Small groups: vote on each item. Large groups: add conditions instead (e.g. a chroot).
        return $this->referenceRepository->restrictToGranted($qb, $item, Event::class, 'READ') ? $item : null;
    }

    public function describe(QueryBuilder $qb, string $alias, string $item, int $offset, int $limit): array
    {
        return array_map(
            fn (Event $event) => ['id' => $event->getId(), 'label' => $event->getTitle()],
            $this->referenceRepository->findItems($qb, $item, Event::class, $offset, $limit),
        );
    }
}
```

- `restrict()` adds joins and conditions only (no select, no sort): its query is counted (`COUNT(DISTINCT item)`),
  grouped by entity for the counts, and paged by `describe()`. It returns the DQL of the item id, or `null` when the
  user may read none (empty group, total `0`).
- `restrictToGranted()` loads every distinct item and votes on it, then restricts the query to the granted ones: keep
  it for small groups. Restrict large groups in the query (Roadiz node groups use the chroot and the viewable fields).
- `describe()` selects, sorts and slices one page: `findItems()` returns the distinct items sorted by id as entities.
  An item with a `node` id gets its `page`.
- Group keys must stay unique among the groups of the entity.

#### Adding a usage group

When the usage is an association, prefer a [declared reference](#declared-references): it is also counted in one query
and keeps the document from being pruned. Otherwise, a usage group is a service implementing
`AdminUsageContributorInterface` (autoconfigured): `supports()` tells which
entities have the group, `getUsage()` returns one page of items and their total. It must filter **every** item by the
current user's rights and **never count a hidden item**: filter in the query (count and slice in SQL when the group can
be large), or with a voter on small groups; check a role required by the whole group there too (empty group without
it). For instance, documents quoted in the text of a project `Event` entity (not an association):

```php
namespace App\Api\Usage;

use App\Repository\EventRepository;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class DocumentEventsUsageContributor implements AdminUsageContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private EventRepository $eventRepository,
    ) {
    }

    public function supports(object $subject): bool
    {
        return $subject instanceof Document;
    }

    public function getKey(): string
    {
        return 'events';
    }

    public function getLabel(): string
    {
        return 'Events';
    }

    public function getUsage(object $subject, int $offset, int $limit): array
    {
        // Events are readable with ROLE_ACCESS_EVENTS: an empty group without it.
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_EVENTS')) {
            return [[], 0];
        }

        // [list<array{id: int, label: string}>, int]: one page and the total, counted in SQL.
        return $this->eventRepository->findDocumentUsage($subject, $offset, $limit);
    }
}
```

A group that is not a declared reference (a computed one) may implement `AdminUsageCounterInterface` too:
`countMany(array $subjects): array` returns the `getUsage()` totals of many entities at once, keyed by entity id,
e.g. with one query grouped by entity. Without it, `/usage_counts` calls `getUsage($subject, 0, 0)` for each entity.

To give an entity of your own a usage endpoint and its usage counts, declare the `usage`
[behaviour](#declaring-behaviours) on its admin item, with, when `READ` on the entity is not the right check, the
`security` expression `AdminUsageProvider` and `AdminUsageCountsProvider` evaluate on it (`object`) before anything
else (`404` for `/usage`, left out of `/usage_counts` when it is not granted). Without an `id`
requirement on the declaring item, the behaviour adds one that excludes `usage_counts`, so that the item route never
takes it for an id. Reference groups match integer or string identifiers: a binary UUID identifier is not supported
yet.

```yaml
admin_events_get:
    class: ApiPlatform\Metadata\Get
    uriTemplate: /admin/events/{id}
    requirements: { id: '\d+' }
    # …
    extraProperties:
        roadiz_api.behaviors:
            usage:
                # Default: "is_granted('READ', object)"
                security: "is_granted('READ', object)"
```

It generates `GET /admin/events/{id}/usage` (`AdminUsage`) and `GET /admin/events/usage_counts` (`AdminUsageCounts`,
`security: "is_granted('ROLE_BACKEND_USER')"`, override it with `operations: {counts: {security: …}}`). The counts
operation is not generated when the item URI holds another URI variable than `{id}`.

The entity then gets the `node_relations` group if node-types reference it, the groups of the declared references to
it that have a describer, and the groups of your contributors. Usage operations must be served by
`AdminUsageProvider`, usage counts operations by `AdminUsageCountsProvider` (checked by the bundle's security tests).
The entity id may be an integer (digits only in the URL) or a UUID (RFC 4122 string, e.g. `0190b1e2-…`); any other id
answers `404`.

### Search

`/api/admin/search?search={text}` finds a text (at least 2 characters, case insensitive) in the content the user may
read, one group per kind of content, with the grouped shape and paging of [Usage](#usage) (`itemsPerPage`,
`?group={key}&page=`, `next`). `?group={key}` alone restricts the response to one group.

```json
{
    "@id": "/api/admin/search",
    "@type": "AdminSearch",
    "search": "billetterie",
    "groups": [
        {
            "key": "nodes_sources",
            "label": "Node-sources",
            "total": 3,
            "items": [
                {
                    "node": 7,
                    "nodeSource": 12,
                    "locale": "fr",
                    "title": "Infos pratiques",
                    "nodeType": "Page",
                    "status": "published",
                    "matches": ["content"]
                }
            ],
            "next": "/api/admin/search?search=billetterie&group=nodes_sources&page=2"
        },
        { "key": "documents", "label": "Documents", "total": 0, "items": [], "next": null },
        { "key": "tags", "label": "Tags", "total": 0, "items": [], "next": null },
        …
    ]
}
```

| Group           | Items                                                                  | Searches                                                                                     |
|-----------------|------------------------------------------------------------------------|----------------------------------------------------------------------------------------------|
| `nodes_sources` | `node`, `nodeSource`, `locale`, `title`, `nodeType`, `status`, `matches` | Titles and `string`, `text`, `markdown`, `rich-text` and `email` fields (`ROLE_ACCESS_NODES`) |
| `documents`     | `id`, `label`, `labelLocale`, `matchLocale`, `filename`, `mimeType`, `private` | As `/api/admin/documents?search=` (`ROLE_ACCESS_DOCUMENTS`)                                  |
| `tags`          | `id`, `tagName`, `name`, `nameLocale`, `matchLocale`                   | As `/api/admin/tags?search=` (`ROLE_ACCESS_TAGS`)                                            |
| `folders`       | `id`, `folderName`, `name`, `nameLocale`, `matchLocale`                | As `/api/admin/folders?search=` (`ROLE_ACCESS_DOCUMENTS`)                                    |
| `custom_forms`  | `id`, `name`, `displayName`                                            | Names and display names, never answers (`ROLE_ACCESS_CUSTOMFORMS`)                           |
| `node_types`    | `name`, `displayName`, `color`                                         | Names and display names (`ROLE_ACCESS_NODES`)                                                |
| `settings`      | `id`, `name`, `settingGroup`                                           | Names and descriptions, never values (`ROLE_ACCESS_SETTINGS`)                                |
| `setting_groups` | `id`, `name`                                                          | As `/api/admin/setting_groups?search=` (`ROLE_ACCESS_SETTINGS`)                              |
| `translations`  | `id`, `name`, `locale`, `available`, `defaultTranslation`              | Site languages: names, locales and override locales (every back-office user)                 |
| `groups`        | `id`, `name`                                                           | User groups, as `/api/admin/groups?search=` (`ROLE_ACCESS_GROUPS`)                           |
| `users`         | `id`, `username`, `publicName`                                         | Usernames, emails, public, first and last names (`ROLE_ACCESS_USERS`)                        |

- **Language**: `locale` is that of the node-source found. `matchLocale` is that of the first translation holding the
  searched text (the default one first), which may differ from the language of the label: a tag found by its French name
  is shown under its English one. It is `null` when the text was found elsewhere (tag name, file name), or only matches
  through the collation of the database (accents).
- **Security**: as for usage, items the user may not read are left out and not counted, and a group needing a role
  the user lacks is empty. Node-sources are filtered as `/api/admin/nodes` (node chroot, every status but `deleted`),
  and only the fields the user may view (`NodeTypeFieldVoter::VIEW`) are searched: `matches` lists the matching
  ones, `title` included. Documents, folders and tags are filtered as their collections. Users are filtered as
  `UserVoter::VIEW`: super admins are listed to super admins only, and a chrooted user only finds users chrooted
  inside its own chroot.
- Node-source filters: `nodeType[]`, `locale` (exact translation locale), `status[]` (`deleted` included only when
  asked) and `under` (node id: its subtree, the node included; a node the user cannot read answers `404`). The other
  groups ignore them.
- Items are sorted by update date, newest first (node update date for node-sources), then by id; node-types,
  settings, setting groups and user groups by name; translations by locale, the default one first. A missing or too
  short `search`, an unknown group or status, or an invalid number is a `400`.

The search runs in SQL (`LIKE`), with the database collation. A full-text engine can replace a group by decorating
or replacing its contributor service.

```bash
curl 'https://example.com/api/admin/search?search=billetterie&nodeType[]=Page&locale=fr&under=12' \
    -H "Authorization: Bearer $API_TOKEN"
```

#### Adding a search group

A search group is a service implementing `AdminSearchContributorInterface` (autoconfigured): `search()` receives the
validated `AdminSearchQuery` (`search`, and the node filters `nodeTypes`, `locale`, `under`, `statuses`) and returns
one page of items and their total. As usage groups, it must filter **every** item by the current user's rights in the
query, **never count a hidden item**, never search a field the user may not see, and check a role required by the
whole group (empty group without it). For instance, a project `Event` entity:

```php
namespace App\Api\Search;

use App\Repository\EventRepository;
use RZ\Roadiz\ApiBundle\Admin\Search\AdminSearchContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Search\AdminSearchQuery;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class EventsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private EventRepository $eventRepository,
    ) {
    }

    public function getKey(): string
    {
        return 'events';
    }

    public function getLabel(): string
    {
        return 'Events';
    }

    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_EVENTS')) {
            return [[], 0];
        }

        // [list<array{id: int, label: string}>, int]: one page and the total, counted in SQL.
        return $this->eventRepository->search($query->search, $offset, $limit);
    }
}
```

### History and versions

Read what changed on an entity before overwriting it.

`/api/admin/{resource}/{id}/logs` lists the logs of an entity, newest first (`id` as tiebreaker), paginated. Every
administration item of an entity has one (checked by the bundle's tests). Rights of the main ones, the others being
listed in the [endpoint reference](#endpoint-reference):

| Logs                                 | Rights                                                                                                   |
|--------------------------------------|----------------------------------------------------------------------------------------------------------|
| `/api/admin/nodes/{id}/logs`         | `NodeVoter::SEARCH` (`403`), `NodeVoter::READ` (`404`), `NodeVoter::READ_LOGS` (`403`): the node and its node-sources, as the back-office node history |
| `/api/admin/documents/{id}/logs`     | `ROLE_ACCESS_DOCUMENTS` (`403`), readable document as its item (`404`), `ROLE_ACCESS_LOGS` (`403`)        |
| `/api/admin/folders/{id}/logs`       | `ROLE_ACCESS_DOCUMENTS` (`403`), `FolderVoter::READ` (`404`), `ROLE_ACCESS_LOGS` (`403`)                  |
| `/api/admin/tags/{id}/logs`          | `ROLE_ACCESS_TAGS` (`403`), `TagVoter::READ` (`404`), `ROLE_ACCESS_LOGS` (`403`)                          |
| `/api/admin/groups/{id}/logs`        | `ROLE_ACCESS_GROUPS` (`403`), unknown group (`404`), `ROLE_ACCESS_LOGS` (`403`)                           |
| `/api/admin/translations/{id}/logs`  | `ROLE_BACKEND_USER`, unknown translation (`404`), `ROLE_ACCESS_LOGS` (`403`)                              |

`NodeVoter::READ_LOGS` needs `ROLE_ACCESS_NODES` or `ROLE_ACCESS_LOGS` and, unlike `READ`, excludes a chrooted user's
own chroot node.

Each entry has `id`, `loggedAt`, `level` (Monolog level) and `levelName` (`INFO`, `WARNING`…), `message`, `channel`,
`username`, `userId`, `entityClass` and `entityId` (the entity the entry is about: the node, or one of its node-sources
as `RZ\Roadiz\CoreBundle\Entity\NodesSources`, whose `id` is in the node item `sources`). `clientIp` and
`additionalData` (the raw log context, user email included) are `null` without `ROLE_ACCESS_LOGS`.

```bash
curl 'https://example.com/api/admin/nodes/12/logs?itemsPerPage=20' \
    -H 'Authorization: Bearer rzp_…'
```

#### Global history

`/api/admin/logs` lists every log entry, newest first (`id` as tiebreaker), as the back-office history: it needs
`ROLE_ACCESS_LOGS` (`403` otherwise). Entries about an entity the user may not read are left out and not counted:

- nodes and node-sources (whatever their class) outside the user's chroot or on the chroot node itself
  (`NodeVoter::READ_LOGS`), and those of a deleted node for a chrooted user;
- raw documents, and custom form attachments without `ROLE_ACCESS_CUSTOMFORMS` (as `/api/admin/documents`), and their
  translations.

Entries have the shape of the entity logs, `clientIp` being always `null`. Filters:

| Filter                         | Description                                                        |
|--------------------------------|--------------------------------------------------------------------|
| `day`                          | Day of the entries, `YYYY-MM-DD` (server time zone)                |
| `loggedAt[after\|before]`      | Date range, bounds included                                        |
| `user[]`                       | Author user ids                                                    |
| `entityClass[]`                | Class of the entity the entries are about (Doctrine proxies match) |
| `level[]`                      | Monolog levels: `debug`, `info`, `notice`, `warning`, `error`…     |
| `channel[]`                    | Monolog channels                                                   |

```bash
curl 'https://example.com/api/admin/logs?day=2026-12-10&level[]=warning&level[]=error' \
    -H 'Authorization: Bearer rzp_…'
```

#### Activity

`/api/admin/activity` groups the entries of the global history by record, author and day, the latest change first. Same
role, same entries left out and same filters as `/api/admin/logs`.

```json
{
    "id": 81234,
    "day": "2026-12-10",
    "userId": 7,
    "username": "editor@example.com",
    "entityClass": "RZ\\Roadiz\\CoreBundle\\Entity\\Node",
    "entityId": "12",
    "label": "Opening season",
    "labelLocale": "en",
    "entries": 14,
    "blocks": 3,
    "firstAt": "2026-12-10T09:12:04+01:00",
    "lastAt": "2026-12-10T11:40:31+01:00",
    "lastMessage": "Node-source “Opening season” updated"
}
```

- The changes of a node, of its node-sources and of its blocks are grouped under the page holding them (the closest
  node of a reachable type which is not a shadow node), `blocks` counting the other nodes changed. A page the user may
  not read (above their chroot, or without `ROLE_ACCESS_NODES`) is never given: the changes stay under the node itself.
- `id` is the last entry of the group, so it changes with the next one. `label` is the title of the node, else the title
  logged with the last entry; `null` when neither is known: show `lastMessage`.
- Without `day` nor `loggedAt[after]`, the period is the last 30 days (before `loggedAt[before]` when given). It is
  limited to 366 days (`400`), and to 20000 distinct records by author and day (`422`: narrow the filters).
- The facets `day` and `user` of the `RZ\Roadiz\CoreBundle\Logger\Entity\Log::activity` listing count the groups; those
  of the `RZ\Roadiz\CoreBundle\Logger\Entity\Log` listing, with the same filters, count the entries. See
  [Facets](#facets).
- This collection uses the limiter of the [costly operations](#costly-operations).

#### Adding logs to your entity

The Doctrine log handler records the entity of a log when you pass it as `entity` in the log context
(`$logger->info('Event published', ['entity' => $event])`, see [Writing logs](#writing-logs)). To list these logs,
declare the `logs` [behaviour](#declaring-behaviours) on its admin item, with the `security` expression
`AdminLogProvider` evaluates on the entity (`object`) first (`404` when it is not granted) and the `logs_security`
expression it evaluates next (`403`):

```yaml
admin_events_get:
    class: ApiPlatform\Metadata\Get
    uriTemplate: /admin/events/{id}
    # …
    extraProperties:
        roadiz_api.behaviors:
            logs:
                # Default: "is_granted('READ', object)"
                security: "is_granted('READ', object)"
                # Default: "is_granted('ROLE_ACCESS_LOGS')"
                logs_security: "is_granted('ROLE_ACCESS_LOGS')"
```

Logs operations must be served by `AdminLogProvider` and declare `roadiz_api.logs.class` (checked by the bundle's
security tests). The entity id may be an integer or a UUID, compared with the `entityId` the log handler stores (the
RFC 4122 string of a UUID).

To list the logs of other entities in the history of a subject, as the node-sources of a node, add a service
implementing `AdminLogScopeInterface` (autoconfigured). Their logs are shown to whoever may read the subject's logs,
without any other check: only return entities that are part of the subject. For instance, the logs of the sessions of
an event:

```php
namespace App\Api\Log;

use App\Entity\Event;
use App\Entity\EventSession;
use RZ\Roadiz\ApiBundle\Admin\Log\AdminLogScopeInterface;

final readonly class EventSessionsLogScope implements AdminLogScopeInterface
{
    public function supports(object $subject): bool
    {
        return $subject instanceof Event;
    }

    public function getLogEntities(object $subject): array
    {
        return [EventSession::class => $subject->getSessions()->map(fn (EventSession $session) => $session->getId())->getValues()];
    }
}
```

#### Versions

`/api/admin/{resource}/{id}/versions` lists the recorded versions of an entity (`version`, `action`: `create`,
`update` or `remove`, `loggedAt`, `username`), newest first, paginated. `…/versions/{version}` adds `data`, the values
at that version, to compare with the current entity before overwriting it. Every Gedmo loggable entity has them
(checked by the bundle's tests). They answer `404` unless the entity is readable, then `403` without
`ROLE_ACCESS_VERSIONS`; an unknown version is a `404`.

| Versions                                         | Readable when                                       | `data`                                                     |
|--------------------------------------------------|-----------------------------------------------------|------------------------------------------------------------|
| `/api/admin/nodes/{id}/versions`                 | `NodeVoter::READ`                                   | Versioned settings: `visible`, `locked`, `hideChildren`, `ttl`, `childrenOrder`… |
| `/api/admin/node_sources/{id}/versions`          | `NodeVoter::READ` on its node                       | `title`, `publishedAt`, `unpublishedAt` and `fields`, serialized and filtered (`NodeTypeFieldVoter::VIEW`) as the node item fields |
| `/api/admin/document_translations/{id}/versions` | its document is readable (as `/api/admin/documents/{id}`) | `name`, `description`, `copyright`, `externalUrl`    |
| `/api/admin/tag_translations/{id}/versions`      | `TagVoter::READ` on its tag                         | `name`, `description`                                      |

Node-source ids are in the node item `sources`, document and tag translation ids in their item `translations`.

- Only versioned properties are recorded: node-source relation fields (`nodes`, `documents`, `custom-forms`,
  `many-to-many`, `many-to-one`) are never part of a version.
- Versions only store changed values: those of a version are replayed from the earlier ones, without touching the
  entity. A value without any record up to that version (e.g. after `versions:purge`) is omitted.
- A chrooted user can read the versions of their chroot node itself, whose current content they can already read;
  the back-office only shows versions from the content edit page, which excludes the chroot node.

```bash
curl 'https://example.com/api/admin/node_sources/34/versions/3' \
    -H 'Authorization: Bearer rzp_…'
```

```json
{
    "@id": "/api/admin/node_sources/34/versions/3",
    "@type": "AdminVersion",
    "version": 3,
    "action": "update",
    "loggedAt": "2026-11-30T10:12:00+00:00",
    "username": "editor@example.com",
    "data": { "title": "About us", "publishedAt": "2026-11-02T00:00:00+00:00", "fields": { "content": "…" } }
}
```

#### Reverting a version {#reverting-a-version}

`POST …/versions/{version}/revert` on a node-source, a document translation or a tag translation restores the values
of that version as a new version, through the Core service that edits the entity: its votes, validation, events and
webhooks apply as for an edit. It answers `404` and `403` as the version item, then `403` without the edit right
(`EDIT_CONTENT` on the node-source, `EDIT` on the document or the tag), and `422` when a restored value is invalid. Node
settings (`/api/admin/nodes/{id}/versions`) cannot be reverted.

- Only the values that differ from the current ones are restored, and `required` is only checked on them.
- A value that cannot be restored any more is skipped with a warning: a node-type field removed or hidden since that
  version, a universal field outside the default translation, a field the user may not view, a publication date the
  node type no longer manages.
- It answers `200` with the applied `changes` and the `warnings`, the same body as its [dry run](#writes), not the item:
  dry run it first to show the user what will change.

```bash
curl -X POST 'https://example.com/api/admin/node_sources/34/versions/3/revert?dryRun=1' \
    -H 'Authorization: Bearer rzp_…'
```

```json
{
    "changes": { "nodes/12/sources/en/title": { "from": "About", "to": "About us" } },
    "warnings": ["Field “Legacy intro” is not edited on node-sources and was ignored."]
}
```

#### Adding versions to your entity

Make the entity loggable with Gedmo, recording its versions with the Roadiz log entry class, and mark the properties to
record:

```php
use Gedmo\Mapping\Annotation as Gedmo;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;

#[ORM\Entity, Gedmo\Loggable(logEntryClass: UserLogEntry::class)]
class Event implements PersistableInterface
{
    #[ORM\Column(type: 'string'), Gedmo\Versioned]
    private string $title = '';

    #[ORM\ManyToOne(targetEntity: Place::class), Gedmo\Versioned]
    private ?Place $place = null;
}
```

Then declare the `versions` [behaviour](#declaring-behaviours) on its admin item, with the `security` expression
`AdminVersionProvider` evaluates on the entity (`object`) first (`404` when it is not granted) and the
`versions_security` expression it evaluates next (`403`):

```yaml
admin_events_get:
    class: ApiPlatform\Metadata\Get
    uriTemplate: /admin/events/{id}
    # …
    extraProperties:
        roadiz_api.behaviors:
            versions:
                # Default: "is_granted('READ', object)"
                security: "is_granted('READ', object)"
                # Default: "is_granted('ROLE_ACCESS_VERSIONS')"
                versions_security: "is_granted('ROLE_ACCESS_VERSIONS')"
```

Versions operations must be served by `AdminVersionProvider` and declare `roadiz_api.versions.class` (checked by the
bundle's security tests); the entity id may be an integer or a UUID. Without a normalizer, `data` holds the recorded
values by property name, associations as their id (`"place": {"id": 4}`). To expose other keys, or to hide values
some users may not see, add a service implementing `AdminVersionNormalizerInterface` (autoconfigured):

```php
namespace App\Api\Version;

use App\Entity\Event;
use RZ\Roadiz\ApiBundle\Admin\Version\AdminVersionNormalizerInterface;

final readonly class EventVersionNormalizer implements AdminVersionNormalizerInterface
{
    public function supports(object $subject): bool
    {
        return $subject instanceof Event;
    }

    public function normalize(object $subject, array $data): array
    {
        return [
            'title' => $data['title'] ?? null,
            'placeId' => $data['place']['id'] ?? null,
        ];
    }
}
```

The `versions` behaviour generates `POST …/versions/{version}/revert` only when a service implementing
`AdminVersionReverterInterface` (autoconfigured, experimental) supports the entity class; without one, there is no
revert operation. The operation votes `is_granted('EDIT', object.getEntity())` (`object` is the version, override it
with `operations: {revert: {security: …}}`), after the `404` and `403` of the versions. `check()` returns the changes
and warnings without writing, `revert()` restores the version, both on behalf of the actor: vote
`ROLE_ACCESS_VERSIONS` and the edit rights again, and refuse a read-only actor in `revert()`, as a Core service does.
The processor answers the result of `check()` once `revert()` succeeds.

```php
namespace App\Api\Version;

use App\Entity\Event;
use App\Event\EventManager;
use RZ\Roadiz\ApiBundle\Admin\Version\AdminVersionReverterInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Security\Actor;

final readonly class EventVersionReverter implements AdminVersionReverterInterface
{
    public function __construct(private EventManager $eventManager)
    {
    }

    public function supports(string $class): bool
    {
        return is_a($class, Event::class, true);
    }

    public function check(Actor $actor, object $subject, int $version): CheckResult
    {
        return $this->eventManager->checkRevert($actor, $subject, $version);
    }

    public function revert(Actor $actor, object $subject, int $version): void
    {
        $this->eventManager->revert($actor, $subject, $version);
    }
}
```

### Statistics

`/api/admin/stats` counts the content the user may list, with the same rules as the collections:

- `nodes` (`null` without `ROLE_ACCESS_NODES`): nodes the user may read (inside its chroot), deleted nodes excluded,
  as a `total`, by node-type (`byNodeType`) and by status (`byStatus`), and their node-sources by locale
  (`sourcesByLocale`). `?under={id}` restricts them to the subtree of a node (the node included); a node the user
  cannot read answers `404`, an invalid id `400`.
- `documents` (`null` without `ROLE_ACCESS_DOCUMENTS`): documents listed by `/api/admin/documents` (raw copies
  excluded, custom form attachments only with `ROLE_ACCESS_CUSTOMFORMS`), as a `total` and by mime type
  (`byMimeType`). `under` does not apply to documents.

Counts are lists sorted by name (`byStatus` in status order); values without content are omitted.

```bash
curl 'https://example.com/api/admin/stats?under=12' -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "@id": "/api/admin/stats",
    "@type": "AdminStats",
    "under": 12,
    "nodes": {
        "total": 42,
        "byNodeType": [{ "nodeType": "Article", "count": 30 }, { "nodeType": "Page", "count": 12 }],
        "byStatus": [{ "status": "draft", "count": 5 }, { "status": "published", "count": 37 }],
        "sourcesByLocale": [{ "locale": "en", "count": 42 }, { "locale": "fr", "count": 20 }]
    },
    "documents": {
        "total": 120,
        "byMimeType": [{ "mimeType": "application/pdf", "count": 8 }, { "mimeType": "image/jpeg", "count": 112 }]
    }
}
```

### Caches

Two writes clear the caches as the back-office does, with `ROLE_ACCESS_DOCTRINE_CACHE_DELETE` (see [Writes](#writes)):

- `POST /api/admin/cache/clear` purges OPcache, the node-source URLs, the configured reverse proxies and Cloudflare
  (the subscribers of `CachePurgeRequestEvent`), then the Symfony cache pools. It answers `200` with the `messages`
  and `errors` the purge subscribers reported, each `{message, description}`: an error does not stop the other
  purges.
- `POST /api/admin/cache/assets/clear` removes the generated document thumbnails, generated again on their next
  request. It answers `204`.

Both are logged; a dry run only checks the right. They cannot run in a [batch](#batch): a cache clear cannot be rolled
back. In PHP, `CacheManager::clear()` and `clearAssets()` do the same for an `Actor`.

```bash
curl -X POST 'https://example.com/api/admin/cache/clear' -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "messages": [{ "message": "Reverse proxy cache cleared.", "description": "Reverse proxy cache [default]" }],
    "errors": []
}
```

### Reports

Reports are editorial worklists: what to translate, publish or document next. `/api/admin/reports` lists the reports
the user may run (`key`, `label`, `description` and accepted `parameters`, each with `name`, `required` and
`description`), sorted by key; `/api/admin/reports/{key}` runs one and returns its items as a paginated collection
(`page`, `itemsPerPage`, see [Pagination](#pagination)). Items have no `@id` nor `@type`: their shape depends on the
report.

| Report                       | Role                    | Parameters                              | Items                                                                 |
|------------------------------|-------------------------|-----------------------------------------|-----------------------------------------------------------------------|
| `missing_translations`       | `ROLE_ACCESS_NODES`     | `locale` (required), `compareFields`, `under`, `nodeType[]` | Nodes without node-source in `locale` (or, with `compareFields=true`, with untranslated fields): `node`, `nodeName`, `nodeType`, `status`, `title`, `locales`, `nodeSource`, `emptyFields`, `identicalFields`, `updatedAt`, `defaultUpdatedAt` |
| `unpublished_parents`        | `ROLE_ACCESS_NODES`     | `under`, `nodeType[]`                   | Published nodes whose parent is not published: `node`, `nodeName`, `nodeType`, `title`, `status`, `parent` (`id`, `status`) |
| `documents_without_metadata` | `ROLE_ACCESS_DOCUMENTS` | `locale` (default: default translation) | Documents without description or copyright in `locale`: `id`, `label`, `filename`, `missing` |
| `missing_required_content`   | `ROLE_ACCESS_NODES`     | `locale` (default: all), `under`, `nodeType[]` | Node-sources with an empty required field or too few or too many relations: `node`, `nodeSource`, `locale`, `title`, `nodeType`, `status`, `fields` |
| `missing_seo_metadata`       | `ROLE_ACCESS_NODES`     | `locale` (default: all), `under`, `nodeType[]` | Published node-sources without effective meta title or meta-description: `node`, `nodeSource`, `locale`, `title`, `nodeType`, `missing` |
| `broken_references`          | `ROLE_ACCESS_NODES`     | `under`, `nodeType[]`                   | References of a `nodes` field to a deleted or unpublished node: `node`, `nodeType`, `title`, `status`, `field`, `target` (`id`, `status`) |
| `broken_markdown_links`      | `ROLE_ACCESS_NODES`     | `locale` (default: all), `under`, `nodeType[]` | Node-sources whose Markdown fields link to a deleted, untranslated or unpublished node: `node`, `nodeSource`, `locale`, `title`, `nodeType`, `status`, `links` |
| `unproposed_blocks`          | `ROLE_ACCESS_NODES`     | `under`, `nodeType[]`                   | Blocks whose node-type is not proposed by their parent: `node`, `nodeType`, `title`, `status`, `parent` (`id`, `nodeType`, `status`), `proposedNodeTypes` |

- **Security**: a report the user may not run (missing role) is left out of the list, and running it is a `403`; an
  unknown report is a `404`. Items the user may not read are left out and not counted.
- **Counts** (dashboard): `/api/admin/reports?counts=true` also returns, for each report the user may run, `count`:
  the number of items running it would return to the user (chroot included) with the other query parameters, which
  apply to every report (e.g. `?counts=true&locale=fr`). Counts above 999 are reported as `999` with `capped: true`.
  A report that cannot run with these parameters (a required one missing, such as `locale` for
  `missing_translations`, an invalid value, an `under` node the user cannot read, or a bound exceeded) counts `null`:
  run it to get the error. Without `counts`, `count` and `capped` are `null`. Cost: one count query per report of
  the page (no item is fetched), plus the Markdown parsing of `broken_markdown_links` (up to 5000 node-sources) and,
  with `compareFields=true`, the field comparison of `missing_translations`; the cap bounds the answer, not these
  queries. A dashboard should cache the counts rather than poll them.
- **Node reports** list nodes as `/api/admin/nodes`: inside the user's chroot, every status but `deleted`, sorted by
  id. `under` (node id) restricts them to its subtree, the node included (a node the user cannot read answers `404`),
  `nodeType[]` to some node-types. `title` is the title of the default translation (`null` without one), `locales`
  the locales of the node's node-sources.
- `missing_translations` lists the nodes without node-source in `locale` (`nodeSource: null`). Since `0.15.0`,
  `compareFields=true` (`true`/`false`, `1`/`0`) also lists the nodes whose node-source in `locale` leaves
  translatable fields untranslated, compared with the default translation as the
  [translation diff](#translation-diff) does: `emptyFields` names the fields empty in `locale` but filled in the
  default translation, `identicalFields` the fields holding the same value (likely copied text); both are `null`
  when fields are not compared. Only the translatable fields the user may view and stored as a column are compared
  (relations and virtual fields are not); `locale` being the default translation compares nothing. Fields are
  compared in PHP: with `compareFields=true`, more than 5000 translated nodes to compare answer `422`, narrow the
  report with `under` or `nodeType[]`. `updatedAt` and `defaultUpdatedAt` are the dates of the latest recorded
  version of the node-sources in `locale` and in the default translation (`null` without one).
- `unpublished_parents` only checks the parent: in a chain of unpublished ancestors, the topmost published node under
  an unpublished one is listed (fix it, then run the report again). Deleted parents count as unpublished. A parent
  outside the user's chroot (or outside `under`) is not revealed: a chrooted user's own chroot node is never listed.
- `broken_references` lists the references of the `nodes` fields of the nodes a node report lists, sorted by node,
  field and position, whose target is `deleted`, or not published while the referencing node is (a draft referencing
  a draft is fine). A target outside the user's chroot (or outside `under`) is neither listed nor counted. Documents
  and custom forms references cannot break (they are removed with the document or custom form); provider and
  many-to-many fields are not checked.
- **Node-source reports** (`missing_required_content`, `missing_seo_metadata`, `broken_markdown_links`) list the
  node-sources of the nodes a node report lists, in every locale unless `locale` is given, sorted by node then
  node-source; `title` is the node-source title.
- `missing_required_content` checks the node-type fields the user may view (`NodeTypeFieldVoter::VIEW`: documents
  fields need `ROLE_ACCESS_DOCUMENTS`, custom form fields `ROLE_ACCESS_CUSTOMFORMS`), as the back-office validates them:
  a `required` field fails when null or blank (spaces only), an unchecked `required` boolean, an empty JSON value or a
  relation without item; documents, nodes, custom forms and many-to-many fields also fail with less than `minLength` or
  more than `maxLength` items. `fields` names the failing fields, in node-type order. `children-nodes` fields, the item
  count of provider, collection and multiple choice fields and the length of text fields are not checked.
- `missing_seo_metadata` reproduces the page head of the API (`NodesSourcesHead`) for the published node-sources of
  reachable node-types, `noIndex` ones excluded: `metaTitle` is missing when the meta title and the title are both
  blank (the head would only show the site name), `metaDescription` when the meta-description is 20 characters or
  less, or empty with no `metaDescriptionFallback` field longer than 20 characters (a short meta-description does not
  fall back). Lengths are counted on the raw value, Markdown included, as the head does. A project overriding the
  head or `getMetaDescriptionOrFallback()` is not followed.
- `broken_markdown_links` checks the Markdown fields the user may view. Roadiz has no internal link syntax: a link is
  internal when its destination is a root-relative path (`[label](/fr/season)`, reference definitions included;
  images, code and absolute URLs are ignored), resolved as public paths and the `path` filter of `/api/admin/nodes`:
  an optional locale prefix (default: default translation), then a node name or URL alias as last segment. `links`
  lists the broken ones, in field then text order: `field`, `url`, `reason` and `target` (`id`, `status`), `reason`
  being `deleted`, `unavailableTranslation` (the locale of the path is not available: public paths do not resolve it),
  `missingTranslation` (the node has no node-source in the locale of the path) or `unpublished` (the node is not
  published while the linking node is). Paths designating no node (the home page, custom routes, documents, front-end
  pages, nodes removed from the trash) are not checked, nor are targets outside the user's chroot (or outside `under`).
  Links are extracted from the node-sources holding a root-relative link: more than 5000 such node-sources answer `422`,
  narrow the report with `under`, `nodeType[]` or `locale`.
- `unproposed_blocks` lists the blocks (nodes of a node-type that is not reachable) whose node-type is not proposed
  for the children of their parent, as the back-office tree proposes them: the defaults of the `children-nodes` fields
  of the parent's node-type (those the user may view), then the parent's stack types; `proposedNodeTypes` lists them.
  A block whose parent proposes no node-type is not listed (nothing tells where it belongs), nor are reachable nodes
  (pages under pages). `nodeType[]` filters the blocks. A parent outside the user's chroot (or outside `under`) is not
  revealed.
- `documents_without_metadata` lists the documents of `/api/admin/documents` (private ones included, raw copies
  excluded, custom form attachments only with `ROLE_ACCESS_CUSTOMFORMS`) whose translation in `locale` is missing, or
  has a blank description or copyright; `missing` names the blank ones.
- A missing or unknown `locale` (see `/api/admin/translations`), an invalid id or page is a `400`.

```bash
curl 'https://example.com/api/admin/reports/missing_translations?locale=fr&nodeType[]=Page&under=12' \
    -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "@id": "/api/admin/reports/missing_translations",
    "@type": "hydra:Collection",
    "hydra:totalItems": 1,
    "hydra:member": [
        {
            "node": 14,
            "nodeName": "practical-information",
            "nodeType": "Page",
            "status": "published",
            "title": "Practical information",
            "locales": ["en"],
            "nodeSource": null,
            "emptyFields": null,
            "identicalFields": null,
            "updatedAt": null,
            "defaultUpdatedAt": "2026-11-30T10:12:00+01:00"
        }
    ]
}
```

#### Adding a report

A report is a service implementing `AdminReportInterface` (autoconfigured): a unique `getKey()`, a `getLabel()`, a
`getDescription()` (what it lists, how items are sorted), the `getParameters()` it accepts, `isGranted(Actor)` (the
roles the whole report needs) and `run(Actor, …)`, which receives the query parameters and returns one page of items
and their total (with a `$limit` of `0`, only the total: compute no item, as `counts=true` does so for every report).
Both vote for the given `Actor` with `ActorAuthorizationChecker`, never for the security token of the
request.
As usage and search groups, it must filter **every** item by the current user's rights in the query and **never count
a hidden item**; an invalid parameter throws a `BadRequestHttpException` (`AdminQueryFilters` parses the common
types). Node reports can reuse `NodeReportScope` (chroot, `under`, `nodeType[]`). For instance, a project `Event`
entity:

```php
namespace App\Api\Report;

use App\Repository\EventRepository;
use RZ\Roadiz\ApiBundle\Admin\Report\AdminReportInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

final readonly class EventsWithoutVenueReport implements AdminReportInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private EventRepository $eventRepository,
    ) {
    }

    public function getKey(): string
    {
        return 'events_without_venue';
    }

    public function getLabel(): string
    {
        return 'Events without venue';
    }

    public function getDescription(): string
    {
        return 'Upcoming events without venue, soonest first: `id`, `title`, `startsAt`.';
    }

    public function getParameters(): array
    {
        return [];
    }

    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_EVENTS');
    }

    public function run(Actor $actor, array $filters, int $offset, int $limit): array
    {
        // [list<array{id: int, title: string, startsAt: \DateTimeInterface}>, int]: one page and the total, counted in SQL.
        return $this->eventRepository->findUpcomingWithoutVenue($offset, $limit);
    }
}
```

### Listings

A listing is the filtered list behind an administration collection, evaluated with the rights of a given user. It is
identified by its **resource class** (FQCN of the listed entity, e.g. `RZ\Roadiz\CoreBundle\Entity\Node`) and an
optional **operation** (variant name, `null` for the main collection of the class). `/api/admin/listings` lists the
listings the user may read, sorted by resource class then operation:

```json
{
    "@id": "/api/admin/listing_definitions/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode",
    "@type": "AdminListing",
    "key": "RZ\\Roadiz\\CoreBundle\\Entity\\Node",
    "resourceClass": "RZ\\Roadiz\\CoreBundle\\Entity\\Node",
    "operation": null,
    "label": "Nodes",
    "description": "Nodes the user may read, all statuses but deleted by default, sorted by id.",
    "filters": [
        {"name": "status", "type": "enums", "description": "Statuses (all but deleted by default).", "required": false, "values": ["draft", "pending", "published", "archived", "deleted"]}
    ],
    "facets": ["status", "visible", "nodeType", "tags", "locale", "translationState[{locale}]", "publication", "website", "fields.{field}"],
    "collectionPath": "/api/admin/nodes",
    "bulkPath": "/api/admin/nodes/bulk/{action}",
    "bulkActions": ["publish", "reject", "review", "archive", "unarchive", "delete", "undelete", "show", "hide", "tag", "untag"]
}
```

- A filter `type` is `string`, `strings`, `boolean`, `id`, `ids`, `locale`, `dateRange`, `map`, `enum` or `enums`.
  `strings`, `ids` and `enums` accept `name[]`, `dateRange` accepts `name[after]` and `name[before]`, `map` accepts
  `name[key]` with a key from `values` (a locale for `translationState`, whose `values` are empty).
- The bounds of a `dateRange` are included. `name[before]` without time (`2026-06-30`) means the end of that day in the
  time zone of the server (since `0.35.0`), `name[after]` its beginning.
- A filter name may hold a placeholder: `fields.{field}` (`Node` listing) stands for `fields.sub_title[eq]=…`,
  `values` listing the operators.
- `/api/admin/nodes`, `/api/admin/documents`, `/api/admin/tags`, `/api/admin/folders` and `/api/admin/logs` are
  served by the `Node`, `Document`, `Tag`, `Folder` and `RZ\Roadiz\CoreBundle\Logger\Entity\Log` listings.
- `collectionPath` is the collection served by the listing and `bulkPath` its [bulk actions](#bulk-actions), as URI
  templates (`/api/admin/custom_forms/{id}/answers`, `/api/admin/custom_form_answers/bulk/{action}`): a client links a
  listing to its endpoints from them, without a table of its own. Both are `null` when no operation declares the
  listing (report variants have no collection), and `bulkActions` lists the action names `bulkPath` accepts, empty
  without one. They are read from the operations declaring the listing and from the bulk action services, so the
  listings and bulk actions of a bundle appear without any other declaration.
- Reports whose rows each describe one entity are also listings, their key being the operation:
  `Node::missing_translations`, `Node::unpublished_parents` and `Document::documents_without_metadata` (filters from
  the report parameters, items as the report rows). A report becomes one by implementing `AdminListingInterface` too,
  with `AdminReportListingTrait`.
- **Security**: a listing the user may not read (missing role) is left out of the list, and its collection is a `403`.
  Items the user may not read are left out and not counted, chroot included.

#### Facets

A listing declaring `facets` in the catalogue counts its readable items by value, with the same filters as its
collection:

| Listing            | Facets                                                                      |
|--------------------|-----------------------------------------------------------------------------|
| `Node`             | `status`, `visible`, `nodeType`, `tags` (id), `locale`, `translationState[{locale}]`, `publication`, `website`, `fields.{field}` |
| `Document`         | `private`, `mimeType` (exact type), `embedPlatform`                         |
| `Tag`, `Folder`    | `parent` (id), `visible`, `locked`                                          |
| `Log`              | `day`, `user` (id), `entityClass`, `level`, `channel`                       |
| `Log::activity`    | `day`, `user` (id)                                                          |
| `User`             | `enabled`, `group` (id, a user counted once in each of its groups)          |
| `Redirection`      | `type`                                                                      |
| `CustomFormAnswer` | `processed`, `locale`, with the required `customForm` filter                |

A facet has the name of the filter accepting its values, and each count is the total of the collection filtered on the
value. `key` is the listing key, the FQCN of the listed
entity (URL-encoded), not a collection path such as `nodes`:

```bash
curl 'https://example.com/api/admin/listings/RZ%5CRoadiz%5CCoreBundle%5CEntity%5CNode/facets?facets[]=status&facets[]=fields.layout&nodeType=Page' \
    -H "Authorization: Bearer $API_TOKEN"
```

```json
{
    "key": "RZ\\Roadiz\\CoreBundle\\Entity\\Node",
    "facets": {
        "status": [{"value": "published", "count": 12}, {"value": "draft", "count": 3}],
        "fields.layout": [{"value": "dark", "count": 9}, {"value": null, "count": 6}]
    },
    "capped": []
}
```

- Values are sorted by count, then by value, as a filter accepts them (status label, boolean, choice, id); at most 50
  per facet, `capped` listing the facets holding more. `null` counts the items without value (a root tag, a file which
  is no embed, an entry without user): no filter value stands for it.
- `tags` only counts the tags the user may read or attach. A node counts once for each of its tags.
- `translationState[de]` counts the nodes by [state](#node-translation-state) in a language; ask for one facet per
  language. An unknown locale is a `400`.
- `locale` counts the nodes having a node-source in each language: the total of the collection with
  `exists[source]=true&locale=…`.
- `fields.{field}`: a `boolean` or `single-choice` field of the single `nodeType`, as field filters. For these facets,
  `locale`, `publication` and `website`, a node counts once per distinct value of its node-sources (translations) meeting the
  filters, only the `locale` ones when the filters hold a `locale`.
- An unknown listing or a listing without facets is a `404`, a listing the user may not read a `403`. An unknown facet,
  a field the user may not view and an invalid filter answer the same `400`.

#### Adding a listing

::: warning Experimental
`AdminListingInterface` may still change.
:::

A listing is a service implementing `AdminListingInterface` (autoconfigured): static `getResourceClass()` and
`getOperation()` (a pair used twice makes the container fail to compile), `getLabel()`, `getDescription()`, the
`getFilters()` it accepts (`AdminListingFilter`), `isGranted(Actor)` (the roles the whole listing needs),
`count(Actor, $filters)`, `page(Actor, $filters, $offset, $limit)`, which returns one page of entities and their
total, and `row($item)`, the `id` and `label` of an item of the page (see [saved views](#saved-views)), with
  its `labelLocale` when the label is translated.

A listing also implementing `AdminFacetedListingInterface` declares `getFacets()` and counts its items by value in
`facets(Actor, $filters, $names)`, filtered as `count()`, at most `MAX_FACET_VALUES` values per facet. A listing
extending `AbstractQueryBuilderListing` uses `QueryBuilderFacetsTrait` and only declares the DQL expression of each
facet: they are counted from its own query.

The listing receives the `Actor` it evaluates for: it votes with `ActorAuthorizationChecker` and resolves the chroot
from `$actor->token`, **never** from the security token of the request, so that it can be evaluated for another user (a
scheduled task, a worker). As reports, it filters every item in the query and never counts a hidden item; an invalid
filter throws a `BadRequestHttpException`, a filter on an entity the actor cannot read a `NotFoundHttpException`.

When one query builder gives both the page and the count, extend `AbstractQueryBuilderListing` (optional) and implement
`createQueryBuilder(Actor $actor, array $query)`: it returns the filtered, sorted query, or `null` when nothing can
match. The base provides `count()`, `page()` and a `null` `getOperation()` (override it for a variant). It restricts
nothing by itself: the rights stay in `isGranted()` and in your query. Implement the interface alone when rows are not
the entities of one query (a computed report, several queries). The base is a `readonly` class: a class extending it
must be `readonly` too.

To set query hints, override `createQuery(QueryBuilder $queryBuilder): Query`: the page, its total, `count()` and the
facets of `QueryBuilderFacetsTrait` all use it.

```php
protected function createQuery(QueryBuilder $queryBuilder): Query
{
    return parent::createQuery($queryBuilder)
        ->setHint(Query::HINT_CUSTOM_OUTPUT_WALKER, TranslationWalker::class)
        ->setHint(TranslatableListener::HINT_FALLBACK, 1);
}
```

The resource class of a listing is only a key, stored by saved views and shown in the catalogue. When projects may
replace your entity (`resolve_target_entities`), return its interface: the key is then the same in every project. Declare
the same interface in `roadiz_api.listing.class`.

A collection served by a listing declares it in `extraProperties` (which also fills `collectionPath` in the catalogue):

```yaml
extraProperties:
    roadiz_api.listing:
        class: App\Entity\Event
        # operation: without_venue (a variant)
```

Its provider serves it with `AdminListingCollection`: `403` unless `isGranted()`, then the requested page, each item
mapped to its admin resource. `AdminListingRegistry::forOperation()` gives the listing alone.

```php
/**
 * @implements AdminFilteredCollectionProviderInterface<AdminEvent>
 */
final readonly class AdminEventCollectionProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(private AdminListingCollection $collection)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        return $this->collection->provide($operation, $context, AdminEvent::fromEvent(...));
    }
}
```

### Saved views

A view saves the filters of a [listing](#listings) under a name: `resourceClass` and `operation` identify the
listing (as in `/api/admin/listings`), `filters` holds its query parameters. A view is personal, or **shared** with
every user who may read its listing; sharing needs `ROLE_ACCESS_SHARED_VIEWS` (granted to `ROLE_SUPERADMIN`).

```http
POST /api/admin/views
Content-Type: application/json

{
    "name": "Drafts to review",
    "resourceClass": "RZ\\Roadiz\\CoreBundle\\Entity\\Node",
    "operation": null,
    "filters": {"status": ["draft"], "order": {"updatedAt": "desc"}},
    "shared": true,
    "description": "Drafts of the editorial team",
    "display": {"columns": ["title", "updatedAt"], "mode": "list"}
}
```

- **Filters are checked strictly** when saved: a parameter the listing does not declare is a `422` (a collection
  ignores it), and so is a value of the wrong shape (a string, a list of strings, or for `dateRange` and `map` an
  object of strings). `page`, `itemsPerPage` and `dryRun` are dropped. The listing is then counted once for the
  current user: a value it refuses, or a reference to an item the user cannot read (such as a parent node out of
  their chroot), is a `422` too. Filters are stored sorted, scalars as strings (`true` becomes `"true"`), at most
  4 KiB.
- **`display`** is an opaque JSON object for administration clients (columns, grouping, list or grid), at most
  16 KiB. It never changes what the view lists. Its top-level keys must not be sequential numbers (`{"0": …, "1": …}`
  decodes as a list and is refused): wrap such lists in a named key.
- **Rights.** Anyone may save personal views of the listings they may read. A shared view is listed and readable by
  every user who may read its listing; it is edited or deleted by its owner or a holder of
  `ROLE_ACCESS_SHARED_VIEWS`. `PUT` replaces the whole definition and checks it as a creation; the owner is kept.
- **Evaluated for the reader.** `GET /api/admin/views/{id}` returns `count`, the number of items of the listing the
  **current user** may read, and `status`. The same shared view thus gives a chrooted editor the count of their
  chroot only. `status` is `unavailable` (and `count` null) when the listing is no longer registered (bundle removed,
  class renamed), is not granted to the reader, or refuses the filters for the reader (e.g. a parent node out of
  their chroot); the view is kept. The collection does not evaluate views (`count` and `status` are null).
- **Signal state.** The collection and the item carry `signal`, the state of the [signal](#signals) of the view for
  the current user, as of its last evaluation (nothing is counted): `null` without signal, else
  `{"recipient": true, "muted": false, "open": true, "count": 3}`, `open` telling whether their inbox entry is open
  and `count` its count (`null` when not open). A token that may not read the listing of the view (e.g. without
  administration) always gets `"open": false, "count": null`. Filter the collection with `?signal=true` (views with a
  signal), `?signal=false` (without) or `?signal=open` (the current user's entry is open).
- **Items.** `GET /api/admin/views/{id}/items` returns one page (`page`, `itemsPerPage`) of the listing with the
  filters of the view, evaluated for the current user as the collection of the listing would be, each item as its
  `id`, `label` and `labelLocale` (`{"id": 12, "label": "About us", "labelLocale": "en"}`): open the item with the collection of the listing (e.g.
  `/api/admin/nodes/12`). A view the user may not read is a `404`; a view whose listing is no longer registered or
  not granted to the user a `403`; filters the listing refuses for the user a `400` or `404`.
- **Dry run** (see [Writes](#writes)). Changes are keyed `views/{id or new}/{property}`, `views/{id}` for a deletion.
- **Limit.** A user owns at most 50 views, personal and shared: creating another one is a `422` (dry run included).
  Delete a view to free a slot.
- **Deleted owner.** The shared views of a deleted user are kept without owner; their personal views are no longer
  readable by anyone and are deleted by `api:views:purge` (scheduled daily with Symfony Scheduler).

::: warning
The filters of a shared view are visible to every user who may read it, as saved, even when they refuse them (a
parent node out of a reader's chroot shows its id): do not share a view whose filter values are personal data (an
email searched in users, for instance) or identify items some readers must not know about.
:::

When a listed entity class is renamed, update the views in the migration that renames it:
`UPDATE api_views SET resource_class = 'App\\Entity\\NewName' WHERE resource_class = 'App\\Entity\\OldName'`.

### Bulk actions

`POST /api/admin/{listing}/bulk/{action}` runs an action on several items of a listing, selected by `ids` **or** by
the `filters` of the listing (every item it lists for the user: "select all"), with the action `parameters` (see
[Writes](#writes)):

```bash
curl -X POST 'https://example.com/api/admin/nodes/bulk/publish?dryRun=1' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"filters": {"parent": "12", "status": ["draft"]}}'
```

```json
{
    "action": "publish",
    "dryRun": true,
    "matched": 3,
    "accepted": 2,
    "refused": 1,
    "refusedIds": [15],
    "changes": {
        "nodes/13/status": {"from": "DRAFT", "to": "PUBLISHED"},
        "nodes/14/status": {"from": "DRAFT", "to": "PUBLISHED"}
    },
    "warnings": []
}
```

| Listing     | Actions                                                                    | Parameters                         |
|-------------|----------------------------------------------------------------------------|------------------------------------|
| `nodes`     | `publish`, `reject`, `review`, `archive`, `unarchive`, `delete` (descendants included, to the trash), `undelete` | none                               |
| `nodes`     | `show`, `hide` (`NodeVoter::EDIT_STATUS` on each node)                       | none                               |
| `nodes`     | `tag` (after the node's own tags), `untag` (`NodeVoter::EDIT_TAGS` on each node) | `tags`: tag ids (`404` if not readable, `403` without `TagVoter::ATTACH` for `tag`) |
| `nodes`     | `translate` (`NodeVoter::TRANSLATE` on each node and on each of its blocks or descendants) | `to`, `from`, `blocks`, `offspring`, see [Node translation](#node-translation) |
| `documents` | `link_folders`, `unlink_folders`                                           | `folders`: folder ids (`404` if not readable, `403` without `FolderVoter::ATTACH`) |
| `documents` | `delete` (raw copies included, `DocumentVoter::DELETE`; a warning for each document still used) | none                               |
| `documents` | `private`, `public` (`DocumentVoter::TOGGLE_PRIVATE`, i.e. `ROLE_ACCESS_DOCUMENTS_PRIVACY`) | none                               |
| `tags`      | `show`, `hide` (`TagVoter::EDIT` on each tag)                               | none                               |
| `tags`      | `delete` (descendants included, `TagVoter::DELETE`: a locked tag or one with a locked descendant is refused; a warning counts the tagged nodes) | none |
| `redirections` | `delete` (`RedirectionVoter::DELETE`)                                   | none                               |
| `custom_form_answers` | `delete` (`CustomFormAnswerVoter::DELETE_ANSWERS` on the custom form, then `DELETE`; `filters.customForm` is required) | none |
| `users`     | `enable`, `disable` (`UserVoter::EDIT_SECURITY`), `delete` (`UserVoter::DELETE`): deleting its own account, or the last active superadmin, is refused; disabling or deleting a selection holding every active superadmin is a `422`, dry run included | none |
| `custom_forms` | `delete` (fields, answers and attachments included, `CustomFormVoter::DELETE`, and `CustomFormAnswerVoter::DELETE_ANSWERS` for a custom form with answers; warnings count them and the nodes losing it) | none |
| `attributes` | `delete` (node values included, `AttributeVoter::DELETE`, i.e. `ROLE_ACCESS_ATTRIBUTES_DELETE`; a warning counts the values) | none |
| `webhooks` | `delete` (`WebhookVoter::DELETE`; `ids` are UUIDs)                      | none                               |

- **Each item is voted** with the rights of the user (the voters of the back-office bulk actions): granted items are
  changed, refused ones are left unchanged and counted in `refused`. An item where the action changes nothing (a node
  already in the target status or visibility, a locked node, a node that already has the tags) is accepted, without
  change.
- **Nothing is disclosed**: a requested id that does not exist or that the user may not read (node outside the
  chroot, form attachment) is counted in `refused`, without its id. `refusedIds` only lists readable items.
- `ids` are typed as the identifiers of the listing items: integers, or UUID strings (webhooks); another value is a
  `422`.
- `filters` are those of the listing (see [Listings](#listings)), as JSON values: an unknown filter or a value of the
  wrong shape is a `422`, an invalid value a `400`, a filter on an item the user cannot read a `404`.
- At most **200 items** per request (requested ids, or items matching the filters): beyond, a `422`. The limit
  counts selected items, not the items an action reaches: deleting a node also deletes its descendants, as in the
  back-office.
- `translate` also creates at most **1000 node-sources** per request, blocks and descendants included: beyond, a `422`,
  dry run included. A node already translated is accepted, without change; a node selected with its parent is translated
  once. A node is refused when one of its blocks or descendants is. Translate the pages still to do in German with
  `{"filters": {"translationState": {"de": "missing,partial"}}, "parameters": {"to": "de", "blocks": true}}`: once
  translated, they no longer match the filter.
- A dry run answers the same document as a run, with `"dryRun": true`. A selection the action refuses as a whole is a
  `422` with its violations, in a dry run as in a run, and changes nothing.
- The listing must be granted to the user (`403`), an unknown action is a `404`, a body with both or none of `ids`
  and `filters` a `422`.

#### Adding a bulk action

::: warning Experimental
`AdminBulkActionInterface` may still change.
:::

A bulk action is a service implementing `AdminBulkActionInterface` (autoconfigured), tied to a listing by its static
`getResourceClass()` and `getOperation()`, with the action names of `getNames()`. It wraps an application service of
your project (check and apply for an `Actor`): `resolveParameters()` validates the parameters once,
`findReadable()` loads the requested ids the actor may read (integers, or RFC 4122 strings for UUID identifiers),
`isGranted()` votes one item, `check()` returns what `apply()` would change on the granted items, and `apply()` changes
them in one transaction. As listings, it votes for the given `Actor` only.

For a `delete` action whose application service checks and deletes items one by one, extend `AbstractDeleteBulkAction`
(optional): implement `getResourceClass()`, `findReadable()` (the protected `granted()` keeps the items granted a read
attribute), `checkDelete()` and `delete()`, which call your service. `isGranted()` accepts an item unless
`checkDelete()` has violations or throws an `AccessDeniedException`: `checkDelete()` must vote the deletion for the
actor, and `delete()` again. The base provides the rest: the `delete` name, no parameter, a check merging those of the
items, and an `apply()` deleting them in one transaction. Implement the interface alone when the action takes
parameters, has other names, checks the selection as a whole (`users` refuses one holding every active superadmin), or
deletes items together. The base is a `readonly` class: a class extending it must be `readonly` too, and call
`parent::__construct()` when it has a constructor.

Then declare the operation on the listing path (it becomes the `bulkPath` of the listing in `/api/admin/listings`, and
the action names its `bulkActions`):

```yaml
# config/api_resources/event_bulk.yaml
resources:
    RZ\Roadiz\ApiBundle\Admin\Resource\AdminBulkResult:
        operations:
            admin_events_bulk:
                class: ApiPlatform\Metadata\Post
                uriTemplate: /admin/events/bulk/{action}
                uriVariables: [action]
                security: "is_granted('ROLE_ACCESS_EVENTS')"
                input: RZ\Roadiz\ApiBundle\Admin\Bulk\AdminBulkInput
                read: false
                status: 200
                processor: RZ\Roadiz\ApiBundle\Admin\State\AdminBulkProcessor
                extraProperties:
                    roadiz_api.admin: true
                    roadiz_api.dry_run: true
                    roadiz_api.listing:
                        class: App\Entity\Event
```

### Batch

`POST /api/admin/batch` runs several admin writes in order, **all or nothing**: creating a page and its blocks, then
tagging the page, either happens entirely or not at all. A later operation may refer to the response of a former one
with <code v-pre>{{n.property}}</code>, `n` being its index:

```bash
curl -X POST 'https://example.com/api/admin/batch' \
    -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
    -d '{"operations": [
        {"method": "POST", "path": "/api/admin/nodes/12/children", "body": {"nodeType": "Page", "title": "News"}},
        {"method": "POST", "path": "/api/admin/nodes/{{0.id}}/children", "body": {"nodeType": "BasicBlock"}},
        {"method": "PUT", "path": "/api/admin/nodes/{{0.id}}/tags", "body": {"tags": [7]}}
    ]}'
```

```json
{
    "results": [
        {"status": 201, "body": {"id": 345, "nodeType": "Page", "…": "…"}, "location": "/api/admin/nodes/345"},
        {"status": 201, "body": {"id": 346, "parent": 345, "…": "…"}, "location": "/api/admin/nodes/346"},
        {"status": 200, "body": {"id": 345, "tags": [{"id": 7, "…": "…"}], "…": "…"}}
    ]
}
```

- Each operation is `{method, path, body?, headers?}`: `POST`, `PUT`, `PATCH` (sent as
  `application/merge-patch+json`) or `DELETE` on an admin operation, `path` under `/api/admin/` (query string
  allowed, no fragment), `headers` limited to `If-Match`. A `GET`, a path outside `/api/admin/` or with a `#`,
  another header or a batch inside a batch is a `422`. At most `roadiz_api.admin.batch_max_operations` operations (50 by
  default): beyond, a `422`.
- **Each operation is handled as if it were sent alone**, with the same token: the `access_control` rules of the
  project (a rule not granted, or a `requires_channel` other than the scheme of the batch request, is a `403`), its
  own security, voters, validation, `dryRun` and `If-Match` apply, and its result is its status, its JSON `body`, and
  its `etag` and `location` headers when sent. Send the ETag of each item in the `If-Match` of its operation: a stale
  one is a `412` that rolls back the batch. The `etag` of a result is the one the next `GET` of the item answers once
  the batch is committed (see [Concurrency](#concurrency)).
- **The first operation answering `400` or more rolls back the whole batch**: nothing is written, and the effects of
  the former operations (webhooks, cache purges, search indexing, emails) are dropped. The batch answers the status
  of that operation, as a problem locating it (`operationIndex`) and holding its own `problem`:

```json
{
    "type": "/errors/403",
    "title": "Forbidden",
    "status": 403,
    "detail": "Operation 2 failed, the batch was rolled back: Access Denied.",
    "operationIndex": 2,
    "problem": {"type": "/errors/403", "title": "An error occurred", "status": 403, "detail": "Access Denied."}
}
```

- <code v-pre>{{n.property}}</code> reads a top-level scalar property (`id`, `nodeName`…) of the response body of
  operation `n`, which must come before. In a path, the value is URL-encoded; a body string made of one reference only
  gets the value with its JSON type (<code v-pre>"sibling": "{{0.id}}"</code> sends a number), otherwise it is inserted
  in the string. A reference to a later operation or to a missing property is a `422` for the referring operation.
- `?dryRun=1` (see [Writes](#writes)) replaces the `dryRun` parameters of every operation, which must support it. It
  answers `200` with `results`, as a real run, the `body` of each one holding its planned `changes` and `warnings`. A
  dry run creates nothing to refer to: a batch dry run with a reference is a `422`.
- A batch of N operations counts as N writes for the [rate limit](#security-model).
- An operation declaring `extraProperties: {roadiz_api.batch: false}` cannot be batched (`422`): the document
  creations (`POST /api/admin/documents`, `/import`, `/embed`), the file replacement
  (`POST /api/admin/documents/{id}/file`) and the documents archive (`POST /api/admin/documents/download`), whose
  uploads and downloads must not hold the batch transaction, the cache clears (`POST /api/admin/cache/clear`,
  `/cache/assets/clear`) and the Solr reindex (`POST /api/admin/solr/reindex`), which cannot be rolled back. Declare it
  on your own operations for the same reasons.
- Once an operation has written, later operations read the shared caches (offsprings of a node, used for the chroot
  of a user; realm decisions; node-source URLs; redirections; Doctrine result cache) from the database, which sees the
  batch's changes, and store nothing in them until the batch ends: a chrooted user may refer to a node created earlier
  in the batch. The caches are purged once the batch commits.

### Solr reindex {#solr-reindex}

With RoadizSolrBundle registered, `POST /api/admin/solr/reindex` queues a full reindex, as `bin/console solr:reindex`
without option: a Messenger worker empties the Solr index, then indexes every document, node-source and
[entity declared by a bundle](./solr-bundle.md#index-content). It follows the
[long-running operations](#async-operations) convention: `202` with what it queued, `200` with `"status": "checked"`
and nothing queued with `?dryRun=1`. A full reindex takes time and empties the index first: search results are
incomplete until it ends. Solr is only contacted by the worker, never by the request: the outcome is logged, a
failure is retried by Messenger, then kept in its failure transport (`failed` in the default configuration). A
reindex queued while another one runs is skipped (see the
[Solr bundle](./solr-bundle.md#index-content)).

```shell
curl -X POST 'https://example.com/api/admin/solr/reindex' -H "Authorization: Bearer $API_TOKEN"
```

```json
{"status": "queued", "dryRun": false, "queued": ["solr"]}
```

Only `ROLE_SUPERADMIN` may queue it (`403` otherwise). It is never part of a [batch](#batch) (`422`): a queued message
cannot be rolled back. Without RoadizSolrBundle, the route does not exist.

### Inbox

The inbox holds entries raised for **one** user by *inbox producers*: services that watch something and tell
the user it needs attention. An entry has a `type` declared by its producer (for instance `signal` or `assignment`),
a reference to its source entity (`sourceId`), an optional `count`, a `priority` (`low`, `normal`, `high`, copied
from the source when the entry is opened) and dates. It holds **no item data**: its `label` and `href` are computed
by its producer when the entry is read, with the reader's rights. An entry whose source the user may no longer read is
left out of the collection and answers `404`.

```shell
# Unread, high-priority entries of the current user, newest first
curl 'https://example.com/api/admin/me/inbox?unread=true&priority[]=high' -H "Authorization: Bearer $API_TOKEN"
# Mark one as read (200 with the entry), or all of them
curl -X POST https://example.com/api/admin/me/inbox/42/read -H "Authorization: Bearer $API_TOKEN"
curl -X POST https://example.com/api/admin/me/inbox/read-all -H "Authorization: Bearer $API_TOKEN"
```

| Filter        | Values                         | Effect                                                                      |
|---------------|--------------------------------|-----------------------------------------------------------------------------|
| `archived`    | `true`, `false` (default)      | Archived entries are only listed with `archived=true`                       |
| `unread`      | `true`, `false`                | Entries without or with `readAt`                                            |
| `resolved`    | `true`, `false`                | Entries whose producer resolved them (`resolvedAt`), or still open          |
| `type[]`      | entry types                    | Entries of these types                                                      |
| `priority[]`  | `low`, `normal`, `high`        | Entries of these priorities; another value is a `400`                      |
| `sourceId`    | source identifier              | Entries of one source; needs a single `type` (else `400`)                   |

A user only ever sees and marks their own entries: another user's entry answers `404`. Marking is a write without
[dry run](#writes), refused to read-only tokens (`403`).

An entry is an *episode*: at most one entry is open per user, type and source (a unique key in the database). Raised
again while open, only its count changes; resolved then raised again within `roadiz_api.inbox.reopen_window` hours,
the same entry is reopened (back from the archive, read state kept); later, a new entry is opened. The
`inbox:purge` command, scheduled daily, deletes entries resolved for more than
`roadiz_api.inbox.retention_days` days (archived or not) and entries whose source no
longer exists.

Only entries of a declared type and source class are listed and counted. The `unread` count also includes entries
whose producer hides them from the reader (source no longer readable), which the collection leaves out.

#### Adding an inbox producer

A producer is a service implementing `InboxProducerInterface` (autoconfigured, experimental): a unique `getType()`
(at most 64 characters), the `getSourceClass()` of its sources (a Doctrine entity with a single integer identifier), and
`describe()`, which returns the `label` and `href` of an entry for the reading actor, or `null` when the actor may no
longer read the source. The producer decides who receives an entry and writes through `InboxManager`:

```php
use RZ\Roadiz\ApiBundle\Inbox\InboxManager;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Inbox\InboxRaise;

// Opens an entry, or updates the count of the open one
if (InboxRaise::CREATED === $inboxManager->raise($user, 'event_review', $event, count: 3, priority: InboxPriority::HIGH)) {
    // New episode: notify the user by the channel of your choice
}
// Closes the open entry of the user
$inboxManager->resolve($user, 'event_review', $event);
// In the transaction deleting $event: deletes the entries of every user
$inboxManager->removeForSource('event_review', $event);
```

An undeclared type, a source of another class or a source without an integer identifier (e.g. a UUID) throws an
`\InvalidArgumentException`. Two concurrent `raise()` calls creating the same entry make the second one throw a
`UniqueConstraintViolationException`, which closes the EntityManager: call `raise()` outside of your business
transaction (e.g. after it commits), or tolerate that exception. A migration renaming a source
entity class must also update `api_inbox_entries.source_class`, as it updates `log.entity_class`.

### Signals

A **signal** is a [saved view](#saved-views) that should stay empty. It is evaluated for each of its recipients
**with the recipient's own rights** (roles, chroot): while the listing of the view has items for a recipient, their
[inbox](#inbox) holds an open entry of type `signal` (source: the view, `count`: their number of items, `priority`:
the signal's); when it has none, the entry is resolved. A recipient who may not read the view or its listing, or whose
account is disabled, locked or expired, or whose password expired, gets no entry. Two recipients of different chroots
thus get different counts. The entry is read with the reader's token: a
[token without administration](#tokens-without-administration) does not see the entry of a view whose listing needs an
administration role (e.g. users), counted with the recipient's roles.

```http
PUT /api/admin/views/12/signal
Content-Type: application/json

{"frequency": "daily", "priority": "high", "users": [3, 7], "groups": [2]}
```

- **Recipients**: the targeted `users`, the members of the targeted `groups`, and the users who subscribed, minus
  the users who muted it, read in one query whatever the size of the groups. With no user nor group, the signal
  targets the current user.
- **Rights**: a signal is created, redefined or deleted by whoever may edit its view (`ViewVoter::EDIT`). The signal
  of a personal view only targets its owner (`422` otherwise); targeting other users or groups needs a shared view
  and `ROLE_ACCESS_SHARED_VIEWS` (`403` otherwise), checked before the targeted ids are looked up. Targeting grants
  no right. Any reader of the view may read the signal (its `users` and `groups` only when they may edit the view),
  `subscribe` to it, or `mute` it: muting resolves their open entry and holds when the targets change;
  subscribing again unmutes it.
- **Evaluation**: `api:signals:evaluate`, scheduled every 5 minutes with Symfony Scheduler, dispatches one
  `EvaluateSignalMessage` (asynchronous) per signal due according to its `frequency` (`hourly`, `daily`, `weekly`),
  which evaluates it for every recipient and resolves the entries of former recipients. Each run dispatches every
  due signal, by batches of 200. A new signal is due at once; afterwards, each signal runs on its own minute of the
  period (derived from its id: an hourly signal at a fixed minute of each hour, a daily one at a fixed time of each
  day, in UTC), so that signals of the same frequency are spread over the period instead of all being due together.
  Changing the frequency keeps the signal due no later than one period of the new frequency after its last run. When the
  evaluation of a recipient fails, the recipients whose entry was opened are still notified, then the message fails and
  Messenger retries it (an evaluation is idempotent). `POST /api/admin/views/{id}/signal/evaluate` evaluates it at once
  for the current user only, and returns their `count`. It is limited per user by the `roadiz_api_signal_evaluate`
  limiter (10 per minute by default, see [Security model](#security-model)): beyond, a `429` with `Retry-After`.
  Deleting a signal, or its view, deletes its inbox entries.
- **Read-only tokens**: `subscribe`, `mute` and `evaluate` have no [dry run](#writes), so they are refused (`403`).
- **Limit**: the views a user owns carry at most 20 signals. Adding a signal to another of their views is a `422`
  (dry run included); redefining an existing signal is not limited.

#### Notifying recipients

Roadiz sends no email. When an evaluation creates entries (an entry reopened within `reopen_window` is a bounce and is
not notified), it dispatches a `SignalRaisedMessage` (asynchronous, after the entries are committed) with the view id,
the signal name (the view name), the ids of the recipients whose entry was opened, and the API path of the view items.
It carries no item nor count. The bundle only logs it; add your own handler to notify the recipients by the channel of
your choice, for instance with Symfony Notifier. The name is user input: escape it.

```php
use RZ\Roadiz\ApiBundle\Message\SignalRaisedMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SignalRaisedNotifier
{
    public function __invoke(SignalRaisedMessage $message): void
    {
        // Load the users of $message->recipientIds, check they are still enabled, then notify them that
        // the signal "$message->signalName" has items to check.
    }
}
```

## Extending the admin API from a bundle

A bundle (or a project) adds its own resources under `/api/admin/` with plain API Platform metadata. Every
operation flagged `roadiz_api.admin: true` gets the surface conventions without any other configuration:

- the `api_admin` firewall and its startup guard, and the [security model](#security-model) (back-office users only,
  stateless);
- [read-only tokens](#read-only-tokens) refused on unsafe methods, except operations declaring `roadiz_api.safe` or
  `roadiz_api.dry_run` (with `dryRun=1`);
- the read and write rate limiters;
- `Cache-Control: no-store, private`, `application/problem+json` errors, serialized nulls, `properties[]` and capped
  [pagination](#pagination);
- `PATCH` operations declaring no format accept `application/merge-patch+json`, whatever your
  `api_platform.patch_formats`.

Only the classes listed in [Public API for bundles](#public-api) are meant to be used by a bundle; the others are
`@internal`.

### Registering the resources

Admin resources must only exist when the surface is enabled. Add their directory to `api_platform.mapping.paths`
from your extension's `prepend()`, checked with `RoadizApiExtension::isAdminEnabled()` (the
`roadiz_api.admin.enabled` parameter does not exist yet at that point; the method returns `false` when the API
bundle is not registered). When `roadiz/api-bundle` is an optional dependency of your bundle, keep the `class_exists()`
guard: the class is missing from projects without it.

```php
namespace Acme\EventsBundle\DependencyInjection;

use RZ\Roadiz\ApiBundle\DependencyInjection\RoadizApiExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

final class AcmeEventsExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        if (!class_exists(RoadizApiExtension::class) || !RoadizApiExtension::isAdminEnabled($container)) {
            return;
        }
        $container->prependExtensionConfig('api_platform', [
            'mapping' => ['paths' => [\dirname(__DIR__, 2).'/config/admin_resources']],
        ]);
    }

    // load()…
}
```

The same directory may hold attribute-mapped classes instead of YAML files. Keep admin resources out of your
regular mapping paths: when the surface is disabled, they would still be routed.

### Declaring a resource

An admin resource is a DTO implementing `AdminResourceInterface` (`getEntity()` returns the entity the voters check),
whose operations are flagged `roadiz_api.admin: true` and served under `/admin/`. A flagged operation outside
`/admin/` or on a class without the interface throws a `LogicException` when the metadata is built (cache warmup).
Name operations `admin_<plural>_<action>`.

Type the `id` of the resource `int` or `string`, as the identifier of the entity: with `int|string`, API Platform casts a
UUID of the URL to an integer, and the item is a `404`.

```yaml
# config/admin_resources/events.yaml
resources:
    Acme\EventsBundle\Api\Admin\AdminEvent:
        shortName: AdminEvent
        extraProperties:
            roadiz_api.admin: true
        operations:
            admin_events_get_collection:
                class: ApiPlatform\Metadata\GetCollection
                uriTemplate: /admin/events
                security: "is_granted('ROLE_ACCESS_EVENTS')"
                provider: Acme\EventsBundle\Api\Admin\State\AdminEventCollectionProvider
                extraProperties:
                    roadiz_api.listing:
                        class: Acme\EventsBundle\Entity\Event
            admin_events_get:
                class: ApiPlatform\Metadata\Get
                uriTemplate: /admin/events/{id}
                requirements: { id: '\d+' }
                security: "is_granted('READ', object.getEntity())"
                provider: Acme\EventsBundle\Api\Admin\State\AdminEventItemProvider
            admin_events_patch:
                class: ApiPlatform\Metadata\Patch
                uriTemplate: /admin/events/{id}
                requirements: { id: '\d+' }
                security: "is_granted('EDIT', object.getEntity())"
                processor: Acme\EventsBundle\Api\Admin\State\AdminEventProcessor
                extraProperties:
                    roadiz_api.dry_run: true
```

Security expressions follow the rules the bundle's own resources are [audited](#auditing-your-resources) against:

- an item operation (`Get`, `Put`, `Patch`, `Delete`, `POST /{id}/{verb}`) votes on the entity:
  `is_granted('<ATTRIBUTE>', object.getEntity())`, optionally `and`-ed with a role. Never a role alone on the object
  (`RoleVoter` ignores the subject), a negation (`not`) or a disjunction (`or`);
- a creation (`Post` without URI variables) votes in `securityPostDenormalize`, on `object`;
- a collection or an aggregate sets a subject-less `security` (an attribute or a role), is served by a provider
  implementing `AdminFilteredCollectionProviderInterface` (which filters every item by the user's rights in the
  query), and declares the [listing](#listings) it serves (`roadiz_api.listing`);
- an unsafe operation declares `roadiz_api.dry_run` (its processor runs the check alone with `dryRun=1`) or
  `roadiz_api.safe` (allowed to a read-only token, e.g. a self-revocation); otherwise read-only tokens get a `403`.

### Writing admin resources {#writing-admin-resources}

A write processor maps the request to the input of the entity's application service (a Core `*Manager` or
`*Updater`, or your own) and answers the item: the service votes each change, validates, flushes and logs. The
processor resolves references itself (an id to an entity): a reference the user cannot read is a `404`, as an unknown
one.

#### Creation

A creation (`Post` without URI variables) votes in `securityPostDenormalize`, once the body is denormalized into the
input DTO. Give the DTO a `getEntity()` returning a new entity built from the body, never persisted: the voter then
decides on the same kind of subject as for the item operations.

```php
namespace Acme\EventsBundle\Api\Admin;

use Acme\EventsBundle\Entity\Event;
use Symfony\Component\Validator\Constraints as Assert;

final class AdminEventCreationInput
{
    #[Assert\NotBlank]
    public string $title = '';

    /** The event to create, not persisted: the subject of the CREATE vote. */
    public function getEntity(): Event
    {
        return new Event()->setTitle($this->title);
    }
}
```

```yaml
admin_events_post:
    class: ApiPlatform\Metadata\Post
    uriTemplate: /admin/events
    input: Acme\EventsBundle\Api\Admin\AdminEventCreationInput
    securityPostDenormalize: "is_granted('CREATE', object.getEntity())"
    processor: Acme\EventsBundle\Api\Admin\State\AdminEventCreateProcessor
    extraProperties:
        roadiz_api.dry_run: true
```

The processor creates the entity through the service and answers `201` with the item.

When projects may replace the entity class, the input does not know theirs: `getEntity()` returns your base class, and
the `CREATE` vote receives it. Write the voter for the interface or the base class (`supportsType()` with `is_a()`,
`supports()` with `instanceof`), and create the entity of the configured class in the processor.

#### Update (merge-patch) {#update-merge-patch}

`PATCH` takes `application/merge-patch+json` ([RFC 7396](https://www.rfc-editor.org/rfc/rfc7396)): an absent
property is unchanged, `null` clears a nullable property (a `422` otherwise), an unknown property is ignored, and an
object or array value replaces the property as a whole. Declare `deserialize: false` and `validate: false` (the
processor receives the item of the provider, the service validates), and apply the body to the service input with
`AdminMergePatch`, restricted to the writable properties:

```php
final readonly class AdminEventProcessor implements ProcessorInterface
{
    private const array FIELDS = ['title', 'description', 'startsAt', 'status'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminMergePatch $mergePatch,
        private EventManager $eventManager,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminEvent|JsonResponse
    {
        $actor = $this->adminAuthentication->getActor();
        $event = $data->getEntity();
        $input = $this->mergePatch->apply(EventInput::fromEvent($event), AdminMergePatch::body($context['request'] ?? null), self::FIELDS);

        return AdminDryRun::run(
            $context,
            fn () => $this->eventManager->check($actor, $event, $input),
            fn () => AdminEvent::fromEvent($this->eventManager->update($actor, $event, $input)),
        );
    }
}
```

Values are read as JSON: dates in any `DateTime` format (ISO 8601 recommended), backed enums by value, scalars
without coercion (`"1"` is not an integer). Dates are converted to the time zone of the server, in the bodies API
Platform deserializes too (`POST`): Doctrine stores them without their offset. A value that does not fit its
property is a `422` with a violation on that property. The node settings `PATCH` (`/api/admin/nodes/{id}`) predates this
convention: a `null` property is unchanged there.

#### Dry run

A write processor supports `dryRun=1` with `AdminDryRun::run($context, $check, $write)`: `$check` returns a
`CheckResult` (`changes` and `warnings`, or violations answered `422`), `$write` performs the change (see
[Writes](#writes) for the answers). Declare `roadiz_api.dry_run: true`: a read-only token may then dry run the
operation.

#### Moving among siblings {#moving-among-siblings}

Order the entities of a bundle with `POST /api/admin/{resource}/{id}/move`, as attribute values and custom form fields:

```json
{ "position": "before", "sibling": 14 }
```

`position` is `first`, `last`, `before` or `after`; `sibling`, an id of the same collection, is required with the last
two. Nodes, tags and folders, which also change parent, keep [their own body](#node-move).

```yaml
admin_event_dates_move:
    class: ApiPlatform\Metadata\Post
    uriTemplate: /admin/event_dates/{id}/move
    uriVariables: [id]
    requirements: { id: '\d+' }
    status: 200
    throwOnNotFound: true
    security: "is_granted('EDIT', object.getEntity())"
    input: RZ\Roadiz\ApiBundle\Admin\Resource\AdminPlacementInput
    provider: Acme\EventsBundle\Api\Admin\State\AdminEventDateItemProvider
    processor: Acme\EventsBundle\Api\Admin\State\AdminEventDateMoveProcessor
    extraProperties:
        roadiz_api.dry_run: true
```

The processor receives the validated `AdminPlacementInput`, and the item in `previous_data`. It looks for the sibling
among those of the item only, and gives a `RZ\Roadiz\CoreBundle\Model\PositionPlacement` to your service, which votes,
saves and logs:

```php
public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminEventDate|JsonResponse
{
    $date = $context['previous_data']->getEntity();
    $sibling = $date->getEvent()->getDates()->findFirst(
        fn (int $key, EventDate $other) => $other !== $date && $other->getId() === $data->sibling,
    );
    $placement = match ($data->position) {
        PositionPlacement::FIRST => PositionPlacement::first(),
        PositionPlacement::LAST => PositionPlacement::last(),
        default => match (true) {
            null === $sibling => throw new ValidationException(new ConstraintViolationList([
                new ConstraintViolation('The sibling must be another date of the same event.', null, [], $data, 'sibling', $data->sibling),
            ])),
            PositionPlacement::BEFORE === $data->position => PositionPlacement::before($sibling),
            default => PositionPlacement::after($sibling),
        },
    };
    $actor = $this->adminAuthentication->getActor();

    return AdminDryRun::run(
        $context,
        fn () => $this->eventDateManager->checkMove($actor, $date, $placement),
        fn () => AdminEventDate::fromEventDate($this->eventDateManager->move($actor, $date, $placement)),
    );
}
```

`ValidationException` is `ApiPlatform\Validator\Exception\ValidationException`.

- `PositionPlacement::before()` and `after()` take a `PositionedInterface` and `PersistableInterface` entity.
  `resolvePosition()` gives a position between two siblings (`2.5`): set it, flush, then renumber the siblings from 1.

**Integer positions** (Gedmo Sortable): keep the same body and errors, with `AdminPlacementInput` and the
`PositionPlacement::FIRST`… constants, but do not build a `PositionPlacement`: `2.5` does not fit the column, and Gedmo
renumbers the siblings itself. Give the item and the sibling to your service, which computes the index. Gedmo first
takes the item out, so the index of a sibling placed after it decreases by one:

```php
$down = null !== $sibling && $sibling->getPosition() > $item->getPosition();
$item->setPosition(match ($input->position) {
    PositionPlacement::FIRST => 0,
    PositionPlacement::BEFORE => $sibling->getPosition() - ($down ? 1 : 0),
    PositionPlacement::AFTER => $sibling->getPosition() + ($down ? 0 : 1),
    default => -1, // Gedmo Sortable: the last position
});
```

| Status | When                                                                                                  |
|--------|-------------------------------------------------------------------------------------------------------|
| `200`  | Moved: the item, or `changes` with `dryRun=1`                                                         |
| `400`  | No `position`, or a value of the wrong type                                                           |
| `403`  | The vote refuses the move, or a read-only token without `dryRun=1`                                    |
| `404`  | The item is unknown or not readable                                                                   |
| `422`  | On `position`: another value; on `sibling`: missing with `before` or `after`, the item itself, or not one of its siblings (an unknown id gets the same answer) |

#### Status codes

| Status | When                                                                                                 |
|--------|------------------------------------------------------------------------------------------------------|
| `400`  | The body is not a JSON object                                                                        |
| `401`  | The token is missing, invalid, expired or revoked                                                    |
| `403`  | A vote refuses the write, or a read-only token writes without `dryRun=1`                             |
| `404`  | The item or a referenced entity is unknown or not readable: never a `403` for what the user cannot see |
| `412`  | An `If-Match` precondition fails: the item changed since it was read (see [Concurrency](#concurrency)) |
| `422`  | Invalid values (violations by property), `null` on a non-nullable property, a refused state change   |
| `429`  | A rate limit is exhausted, with `Retry-After` (see [Security model](#security-model))                |

Every error is `application/problem+json` (see [Errors](#errors)).

### Declaring behaviours {#declaring-behaviours}

`/usage` (and `/usage_counts`), `/logs`, `/versions`, `/translations` and `/preview-url` are behaviours any admin entity can have.
Declare them on the item `Get` of its resource, in a YAML resource file: the operations are generated before API
Platform builds the metadata, with the admin conventions, the security expressions and the generic providers of the core
resources, so they follow the [audit](#auditing-your-resources) rules by construction.

```yaml
admin_events_get:
    class: ApiPlatform\Metadata\Get
    uriTemplate: /admin/events/{id}
    requirements: { id: '\d+' }
    security: "is_granted('READ', object.getEntity())"
    provider: Acme\EventsBundle\Api\Admin\State\AdminEventItemProvider
    extraProperties:
        roadiz_api.behaviors:
            usage: ~
            logs: ~
            versions: ~
            translations: ~
            preview_url: { attribute: EDIT }
```

| Behaviour      | Generated operations (`admin_event_…`)                                       | Served by                     | Security (operation)                    |
|----------------|------------------------------------------------------------------------------|-------------------------------|-----------------------------------------|
| `usage`        | `usage_get`: `GET /admin/events/{id}/usage` (`AdminUsage`)                   | `AdminUsageProvider`          | `is_granted('READ', object.getEntity())` |
|                | `counts`: `usage_counts_get`, `GET /admin/events/usage_counts` (`AdminUsageCounts`, see [Usage counts](#usage-counts)) | `AdminUsageCountsProvider` | `is_granted('ROLE_BACKEND_USER')` |
| `logs`         | `logs_get_collection`: `GET /admin/events/{id}/logs` (`AdminLog`)            | `AdminLogProvider`            | `is_granted('ROLE_BACKEND_USER')`       |
| `versions`     | `versions_get_collection`: `GET …/versions`, `version_get`: `GET …/versions/{version}` (`AdminVersion`) | `AdminVersionProvider` | `is_granted('ROLE_BACKEND_USER')` |
|                | `revert`: `version_revert`, `POST …/versions/{version}/revert`, only when a reverter supports the entity (see [Reverting a version](#reverting-a-version)) | `AdminVersionProvider`, `AdminVersionRevertProcessor` | `is_granted('EDIT', object.getEntity())` |
| `translations` | `translations_get`: `GET …/translations` (`AdminEntityTranslations`), `translation_patch` and `translation_delete`: `PATCH`, `DELETE …/translations/{locale}` (on your resource) | `AdminTranslationsProvider`, `AdminTranslationsProcessor` | `READ`, then `EDIT` on `object.getEntity()` |
| `preview_url`  | `get`: `preview_url_get`, `GET …/preview-url`, see [Preview URLs](#preview-url-behaviour) | `PreviewUrlProvider` | the declared `attribute` on `object.getEntity()` |

Each behaviour takes the subject options of its provider (`security`, `logs_security`, `versions_security`, see
[Usage](#usage), [Adding logs](#adding-logs-to-your-entity), [Adding versions](#adding-versions-to-your-entity)), and:

- `class`: the entity (default: the return type of your resource `getEntity()`; an interface mapped by
  `resolve_target_entities` is resolved);
- `operations`: per generated operation, by the key before the colon in the table, the `security`, `description` or
  `extraProperties` (merged) to override, e.g. a role checked before the provider, `TRANSLATE` instead of `EDIT`:

  ```yaml
  roadiz_api.behaviors:
      logs:
          operations:
              get_collection: { security: "is_granted('ROLE_ACCESS_EVENTS')" }
      translations:
          operations:
              patch: { security: "is_granted('TRANSLATE', object.getEntity())" }
              delete: { security: "is_granted('TRANSLATE', object.getEntity())" }
  ```

- `uri` and `name`: the item path the operations are appended to (default: the declaring item's) and the operation
  name prefix (default: `admin_` and the singular of the last path segment, `admin_event`). A list of option maps
  declares several subjects, e.g. the versions of a sub-entity without its own item, as the core node item does for
  node-sources:

  ```yaml
  versions:
      - ~
      - uri: /admin/event_dates/{id}
        class: Acme\EventsBundle\Entity\EventDate
        security: "is_granted('READ', object.getEvent())"
  ```

`translations` is only declared on the item itself: its `PATCH` answers the item, as its `GET`. With
`translations: {delete: false}`, no `DELETE` is generated, for translations removed with their entity only. Behaviours
are not expanded from PHP attributes or XML: a `roadiz_api.behaviors` declaration there throws a `LogicException` when
the metadata is built.

#### Preview URLs {#preview-url-behaviour}

`preview_url` gives the [preview URL](#preview-url) of an entity with its own public page:

```yaml
roadiz_api.behaviors:
    preview_url:
        attribute: EDIT
        route: acme_event_object
```

- `attribute` is mandatory: the vote on the entity allowing to issue the URL, whose token unveils **every** draft of the
  site. Ask for the right to edit, not to read. The metadata does not build without it, or with a role
  (`LogicException`), and an attribute no voter supports is refused.
- `security` is the read vote answering `404`, as for the other behaviours (default `is_granted('READ', object)`).
- `route` is the route name your router answers to, with the entity in the `_route_object` parameter
  (`RouteObjectInterface::ROUTE_OBJECT`). Default: `cmf_routing_object`, as for node-sources.

The router must belong to the Symfony CMF chain (`router` tag). It receives `_locale` when the client sends `?locale=`,
and adds the other parameters (`token`, `_preview`) to the query string. When it throws a Symfony routing exception (no
route for this type, unsupported locale, missing slug), the API answers `404`. Roadiz applies `customPreviewScheme` or
`customPublicScheme` to the path it returns.

Read-only tokens, chrooted users and users without the preview role are always refused (`403`), whatever the entity.

In a back-office controller, `RZ\Roadiz\CoreBundle\Preview\PreviewUrlGenerator::generate($event, $locale, $routeName)`
returns the same URL, and throws `NodeSourceNotReachableException` without one. It votes nothing on the entity: check the
rights first.

#### Writing logs {#writing-logs}

Log through the `app` channel (the autowired `LoggerInterface`) with the entity in the context, e.g. from your
application service once the change is flushed:

```php
$this->logger->info('Event published', ['entity' => $event]);
```

The Doctrine log handler of the project (the `custom` handler of a Roadiz skeleton, on the `app` channel) stores the
entity class and id, and the result of `getTitle()`, `getName()` or `__toString()` as its title. The entity must
implement `RZ\Roadiz\Core\AbstractEntities\PersistableInterface`: other values of `entity` are ignored. These logs are
then listed by the `logs` behaviour, and by `/api/admin/logs`. The entity identifier is an integer or a UUID.

#### Making an entity versioned {#versioned-entities}

Mark the entity `Gedmo\Loggable(logEntryClass: UserLogEntry::class)` and its recorded properties `Gedmo\Versioned`
(see [Adding versions to your entity](#adding-versions-to-your-entity)): Roadiz's loggable listener records the versions
of any entity with the user of the request, and the `versions` behaviour reads them. Another log entry class is not
read. Without an `AdminVersionNormalizerInterface`, a version `data` is the recorded values by property name. The revert
operation needs an `AdminVersionReverterInterface`.

#### Writing translations {#translations-handler}

The `translations` behaviour implements the [translation write convention](#translation-writes) for any entity: locale
checks (unknown `404`, disabled `422` on `PATCH` but deletable, default locale not deletable), `dryRun`, merge-patch,
`201`/`200` answers with the item, `204` deletions, flush, and logs
(`Translation updated: translations/{locale}/{field}`, with the entity). You only provide the storage, with a service
implementing `AdminTranslationsHandlerInterface` (autoconfigured, experimental):

```php
namespace Acme\EventsBundle\Api\Admin;

use Acme\EventsBundle\Entity\Event;
use Acme\EventsBundle\Entity\EventTranslation;
use RZ\Roadiz\ApiBundle\Admin\Translation\AdminTranslationsHandlerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class EventTranslationsHandler implements AdminTranslationsHandlerInterface
{
    public function __construct(
        private ValidatorInterface $validator,
    ) {
    }

    public function supports(object $subject): bool
    {
        return $subject instanceof Event;
    }

    /** One entry per translation with its `locale`; the default locale is sorted first for you. */
    public function getTranslations(object $subject): array
    {
        return $subject->getTranslations()->map(fn (EventTranslation $translation) => [
            'locale' => $translation->getLocale(),
            'title' => $translation->getTitle(),
        ])->getValues();
    }

    /** Applies the patch (absent property unchanged), validates; with $dryRun, changes nothing. Never flushes. */
    public function upsert(object $subject, string $locale, array $patch, bool $dryRun): bool
    {
        $translation = $subject->getTranslation($locale);
        $title = \array_key_exists('title', $patch) ? $patch['title'] : $translation?->getTitle();
        $violations = $this->validator->startContext()
            ->atPath('title')->validate($title, [new Assert\NotBlank(), new Assert\Length(max: 255)])
            ->getViolations();
        if (\count($violations) > 0) {
            throw new ValidationFailedException($patch, $violations);
        }
        if (!$dryRun) {
            ($translation ?? $subject->addTranslation($locale))->setTitle($title);
        }

        return null === $translation;
    }

    public function delete(object $subject, string $locale): void
    {
        $subject->removeTranslation($locale);
    }
}
```

The handler is called after the votes: return only values the entity item exposes. A `ValidationFailedException`
answers `422` with its violations. `changes` and logs list the translated properties of the patch (those of the
`getTranslations()` entries, `id` and `locale` excepted) whose value differs from the entry, `null` and `''` being
both empty; other keys are ignored.

When an application service already writes the translations (votes, flushes and logs, as the Core `*Manager` and
`*Updater` services do), implement `AdminServiceTranslationsHandlerInterface` instead: the processor then neither
flushes nor logs, so each write is logged once, by the service. It still checks the locale and answers:

- `check()` answers a dry run with the service check (`CheckResult`): its `changes` and `warnings` are reported as
  they are, side effects included (e.g. a folder name following its default label), and its violations are a `422`;
- `upsert()` (never called with `$dryRun` by the processor) and `delete()` write through the service.

Apply the patch to the service input with [`AdminMergePatch`](#update-merge-patch), in both methods.

```php
public function check(object $subject, string $locale, array $patch): CheckResult
{
    $translation = $this->translationRepository->findOneByLocaleAndAvailable($locale);
    $input = $this->mergePatch->apply(EventTranslationInput::fromEvent($subject, $translation), $patch, ['title']);

    return $this->eventManager->checkTranslation($this->adminAuthentication->getActor(), $subject, $translation, $input);
}
```

#### Gedmo Translatable entities {#gedmo-translatable}

An entity translated by `Gedmo\Translatable` holds the values of one locale at a time. Its handler implements
`AdminServiceTranslationsHandlerInterface`, never the plain `AdminTranslationsHandlerInterface`: the processor flushes
after `upsert()`, so a plain handler must either leave the entity in the written locale, and what is flushed later in
the request (a [batch](#batch)) overwrites the values of another one, or flush by itself, without the votes, the
events and the logs of your application service.

- **Only the locale of the Gedmo listener counts** (`TranslatableListener::setTranslatableLocale()`), for reads as for
  writes. A locale set on the entity only counts when Gedmo reads its `#[Gedmo\Locale]` property: it does not see a
  private one in a parent class which is not mapped.
- **Read the entity again after changing the locale**: `find()` returns the entity already loaded in another one. Set
  the locale of the listener, then `find()` and `refresh()`, in `check()` and `upsert()`, before filling the input of
  the service.
- **Set the locale in your providers and processors too**, to the default translation of the site
  (`TranslationRepository::findDefault()`): the listener follows the locale of the request, or that of the previous
  write. The item provider also refreshes the entity: the translation `PATCH` answers the item it gives.
- **Two default locales**: Gedmo stores the values of its own default locale (usually `kernel.default_locale`) in the
  table of the entity, the others in its translation table. The default translation of the site is a setting and may be
  another locale. `getTranslations()` reads both tables; `delete()` refuses the default locale of Gedmo with a `422`, as
  the processor only refuses that of the site.
- **A value equal to the fallback is not stored by Gedmo**: with the translation fallback enabled, the entity already
  holds it, so Doctrine sees no change, and the value follows the default locale later. Persist yourself the missing
  (or `null`) translations of the fields present in the patch.
- **Delete translations through the entity manager**, never with a DQL `DELETE`: Gedmo reuses the translations still
  managed, and a later write of the same [batch](#batch) is lost.
- A listing filters and sorts the columns of the entity, in the default locale of Gedmo, unless its
  [`createQuery()`](#adding-a-listing) sets the `TranslationWalker` hint.

### Reusing the generic endpoints

Your entities can join the generic features through autoconfigured contributors and operations on the bundle's
resources:

- [usage](#adding-a-usage-group) (`AdminUsageContributorInterface`, the `usage` behaviour);
- [search](#adding-a-search-group) (`AdminSearchContributorInterface`);
- [logs](#adding-logs-to-your-entity) (`AdminLogScopeInterface`, the `logs` behaviour) and
  [versions](#adding-versions-to-your-entity) (`AdminVersionNormalizerInterface`, the `versions` behaviour);
- [reports](#adding-a-report) (`AdminReportInterface`);
- [listings and facets](#adding-a-listing) (`AdminListingInterface`, `AdminFacetedListingInterface`), with saved
  views and signals;
- [bulk actions](#adding-a-bulk-action) (`AdminBulkActionInterface`, `…/bulk/{action}` served by
  `AdminBulkProcessor`);
- the [inbox](#adding-an-inbox-producer) (`InboxProducerInterface`).

Their examples use `config/api_resources/`: in a bundle, put these operations in the directory you prepend.
Prefer [behaviours](#declaring-behaviours) to operations written by hand on `AdminUsage`, `AdminLog` and
`AdminVersion`.

An overridable entity, declared by an interface mapped with Doctrine `resolve_target_entities`, may be named by its
interface: in the subject `class` of usage, logs and versions operations, and in the `classname` of a node-type
field (relation field candidates). The API resolves it to the configured entity.

### Auditing your resources

`AdminSurfaceAuditor` checks the rules above on every admin operation, and a few more: usage, logs, versions, preview URL and
bulk operations served by their generic provider or processor, every route under `/api/admin/` or `/api/cli/` served by
API Platform, every Gedmo loggable entity with a versions collection, and every admin item of an entity
(`GET /admin/{resource}/{id}`) with its logs (declare the `logs` and `versions` behaviours). Roadiz runs it on its own
resources; run it in your test suite by extending `AdminSurfaceAuditTestCase`. It only reports violations whose class
(resource, entity, route controller) starts with one of your namespaces:

```php
namespace Acme\EventsBundle\Tests;

use RZ\Roadiz\ApiBundle\Test\AdminSurfaceAuditTestCase;

final class AdminSurfaceAuditTest extends AdminSurfaceAuditTestCase
{
    protected static function getAuditedNamespaces(): array
    {
        return ['Acme\EventsBundle\\'];
    }
}
```

The test boots the usual `KernelTestCase` kernel (`KERNEL_CLASS`, or override `getKernelClass()`), which must enable
the administration surface. The classes of `RZ\Roadiz\ApiBundle\Test` extend PHPUnit: add `phpunit/phpunit` (or
`symfony/test-pack`) to your dev dependencies. `AdminUsageContributorTestCase`, in the same namespace, tests the
security contract of a [usage contributor](#adding-a-usage-group).

`AdminApiTokenTrait` issues the personal token your functional tests send, for a persisted user holding
`ROLE_BACKEND_USER`:

```php
use RZ\Roadiz\ApiBundle\Test\AdminApiTokenTrait;

final class AdminEventTest extends WebTestCase
{
    use AdminApiTokenTrait;

    public function testCollection(): void
    {
        $client = static::createClient();
        ['secret' => $secret] = static::issueAdminApiToken($this->createEditor(), readOnly: true);
        $client->request('GET', '/api/admin/events', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);

        self::assertResponseIsSuccessful();
    }
}
```

When an operation must break a rule, lift it next to the operation with its reason, ideally naming the test that
covers the access control:

```yaml
admin_events_calendar_get_collection:
    class: ApiPlatform\Metadata\GetCollection
    uriTemplate: /admin/events/calendar
    # …
    extraProperties:
        roadiz_api.audit:
            listing: 'calendar grid of the events, not a filtered listing: tests/Api/EventsCalendarTest.php'
```

| Exemption       | Lifts                                                                                    |
|-----------------|------------------------------------------------------------------------------------------|
| `subjectless`   | the vote on `object.getEntity()` and, on a collection, the filtered provider: a read protected by a role whose items every holder of the role may see, or a write without URI variable whose subject is the whole site (a cache clear) |
| `listing`       | the listing of a `GetCollection`                                                         |
| `read_only`     | `roadiz_api.dry_run` or `roadiz_api.safe`: the operation is refused to read-only tokens  |
| `logs_coverage` | the logs of an admin item of an entity                                                   |

A route under `/api/admin/` or `/api/cli/` not served by API Platform states its reason in
`options: {roadiz_api.audit: {route: '…'}}`. A missing reason, an unknown rule, or an exemption lifting a rule the
operation already follows (or that does not apply) is itself a violation.

### Public API for bundles {#public-api}

A bundle may rely on the classes below. Every other class of `RZ\Roadiz\ApiBundle` is marked `@internal`: specific
providers and processors, repositories, normalizers, controllers, resource classes, listeners and the built-in
listings, bulk actions, reports and contributors may change in any release. The HTTP contract of the endpoints they
serve is the one documented on this page, whatever their class. The classes below marked `@experimental` are public
too, but their contract may still change in a later release.

| Kind | Classes |
|------|---------|
| Bundle setup | `RoadizApiBundle`, `RoadizApiExtension::isAdminEnabled()`, `AdminResourceInterface` |
| Contributors (autoconfigured) | `AdminUsageContributorInterface`, `AdminUsageCounterInterface`, `AdminReferrerDescriberInterface` (with `AdminReferenceRepository`), `AdminSearchContributorInterface` (with `AdminSearchQuery`), `AdminGroupContributorInterface`, `AdminLogScopeInterface`, `AdminVersionNormalizerInterface`, `AdminVersionReverterInterface`, `AdminTranslationsHandlerInterface`, `AdminServiceTranslationsHandlerInterface`, `AdminReportInterface` (with `AdminReportListingTrait`, `NodeReportScope`), `AdminExtensionInterface`, `InboxProducerInterface` (with `InboxManager`, `InboxRaise`, `InboxPriority`, `InboxEntryDescription`) |
| Listings and bulk actions | `AdminListingInterface`, `AdminFacetedListingInterface`, `AbstractQueryBuilderListing`, `QueryBuilderFacetsTrait`, `AdminListingFilter`, `AdminListingFilters`, `AdminListingQuery`, `AdminListingRegistry` (`EXTRA_PROPERTY`, `forOperation()`), `AdminBulkActionInterface`, `AbstractDeleteBulkAction`, `AdminBulkInput` |
| Operations on generic resources | `AdminUsage`, `AdminUsageCounts`, `AdminLog`, `AdminVersion`, `AdminEntityTranslations`, `AdminBulkResult`, and the providers and processors named in their operations, by class name and `EXTRA_PROPERTY` constant: `AdminUsageProvider`, `AdminUsageCountsProvider`, `AdminLogProvider`, `AdminVersionProvider`, `AdminVersionRevertProcessor`, `AdminTranslationsProvider`, `AdminTranslationsProcessor`, `AdminBulkProcessor` |
| Operations on a user | `AdminUser` with its provider `UserProvider`, to add an operation under `/api/admin/users/{id}`, as RoadizTwoFactorBundle does |
| Your own providers and processors | `AdminPlacementInput`, `AdminFilteredCollectionProviderInterface`, `AdminAuthentication`, `AdminSubject`, `AdminListingCollection`, `AdminPagination`, `AdminQueryFilters`, `AdminDryRun`, `AdminMergePatch`, `AdminReferences`, `AdminDocumentNormalizer::reference()`, `AdminDocumentReferences`, `AdminFolderReferences`, `AdminNodeReferences`, `AdminTagReferences`, `ProblemJsonResponse` |
| Metadata constants | `ReadOnlyTokenListener::SAFE` (`roadiz_api.safe`), `ReadOnlyTokenListener::DRY_RUN` (`roadiz_api.dry_run`), and the `roadiz_api.*` extra properties documented on this page |
| Security | `ApiTokenHandler`, `CliTokenSuccessHandler`, `CliLoginFailureHandler` (firewall configuration), `ViewVoter` attributes |
| Entities and messages | the entities of `RZ\Roadiz\ApiBundle\Entity` (`InboxEntry`, `Signal`, `View`…) with `SignalFrequency` and `ApiTokenOrigin`, `SignalRaisedMessage`, `EvaluateSignalMessage`, `ApiTokenIssuedMessage` |
| Tests | `AdminSurfaceAuditTestCase`, `AdminUsageContributorTestCase`, `AdminApiTokenTrait`, `AdminSurfaceAuditor` (with `AdminSurfaceViolation`) |

The Core classes used with them, such as `Actor`, `ActorAuthorizationChecker`, `CheckResult`, `TransactionRunner`,
`PositionPlacement`, `PreviewUrlGenerator` (with `PreviewUrl` and `NodeSourceNotReachableException`),
`ReadOnlyActorException` and `BackofficeMenuProviderInterface`, belong to `roadiz/core-bundle` and are public.

## Configuration reference

```yaml
# config/packages/roadiz_api.yaml
roadiz_api:
    admin:
        enabled: false
        token_default_lifetime: 30
        token_max_lifetime: 90
        tree_max_nodes: 1000
        preferences_max_size: 65536
        batch_max_operations: 50
        token_retention_days: 90
        administration_roles: [ROLE_SUPERADMIN, ROLE_ACCESS_USERS, …] # see Tokens without administration
        extra_administration_roles: []
        download_max_documents: 100
        download_max_size: 268435456
        csv_export_max_sources: 5000
        cors_allow_origins: []
        web_redirect_uris: []
        web_cookie_redirect_uris: []
        web_bearer_rotation: false
        web_token_lifetime: 15
        web_session_max_lifetime: 24
    inbox:
        retention_days: 90
        reopen_window: 24
```

| Option                                     | Default | Description                                                                                                                          |
|--------------------------------------------|---------|--------------------------------------------------------------------------------------------------------------------------------------|
| `roadiz_api.admin.enabled`                 | `false` | Enables the administration surface (`/api/admin/*`, `/api/cli/*`). Static value, read when the container is built: environment variables are not supported |
| `roadiz_api.admin.token_default_lifetime`  | `30`    | Lifetime of a personal token, in days, when none is requested. Cannot exceed `token_max_lifetime`                                     |
| `roadiz_api.admin.token_max_lifetime`      | `90`    | Maximum lifetime of a personal token, in days                                                                                        |
| `roadiz_api.admin.token_retention_days`    | `90`    | Personal tokens expired or revoked for longer than this number of days are deleted by `api:tokens:purge` |
| `roadiz_api.admin.tree_max_nodes`          | `1000`  | Maximum number of loaded items of a tree response (`/tree`, `/nodes/{id}/tree`, `/nodes/{id}/children` with `depth`, `/nodes/{id}/export`, folder and tag trees, `/tags/{id}/export`, `/folders/{id}/export` with its documents): beyond, `422` |
| `roadiz_api.admin.preferences_max_size`    | `65536` | Maximum size, in bytes, of the JSON preferences of a user (`/api/admin/me/preferences`): beyond, `422` |
| `roadiz_api.admin.batch_max_operations`    | `50`    | Maximum number of operations of a [batch](#batch) (`/api/admin/batch`): beyond, `422` |
| `roadiz_api.admin.administration_roles`    | see [Tokens without administration](#tokens-without-administration) | Roles never granted to a token issued without administration, nor any role reaching one of them. Replaces the default list; never empty, `ROLE_SUPERADMIN` is always added |
| `roadiz_api.admin.extra_administration_roles` | `[]` | Roles added to `administration_roles`, default or not |
| `roadiz_api.admin.download_max_documents`  | `100`   | Maximum number of documents of a zip archive (`POST /api/admin/documents/download`): beyond, `422` |
| `roadiz_api.admin.download_max_size`       | `268435456` | Maximum size, in bytes, of the files of a zip archive (256 MiB): beyond, `422` |
| `roadiz_api.admin.csv_export_max_sources`  | `5000`  | Maximum number of node-sources of a CSV export (`GET /api/admin/nodes/export/csv`), all loaded in memory: beyond, `422` |
| `roadiz_api.admin.cors_allow_origins`      | `[]`    | Exact origins of browser applications allowed to call `/api/admin/*` and `/api/cli/*` from another origin, see [Browser applications (CORS)](#cors). Static value |
| `roadiz_api.admin.web_redirect_uris`       | `[]`    | Exact redirect URIs of browser applications using the [browser application login](#web-login); their origins must be listed in `cors_allow_origins`. Static value |
| `roadiz_api.admin.web_cookie_redirect_uris` | `[]`   | Same as `web_redirect_uris`, for applications on the same site as the API, which renew their token with a [refresh cookie](#refresh-cookie). Static value |
| `roadiz_api.admin.web_bearer_rotation`     | `false` | Allows the applications of `web_redirect_uris` to [rotate their token](#token-rotation) with the token itself |
| `roadiz_api.admin.web_token_lifetime`      | `15`    | Lifetime, in minutes (5 to 1440), of a token issued to a browser application, see [Sessions of browser applications](#web-sessions) |
| `roadiz_api.admin.web_session_max_lifetime` | `24`   | Maximum lifetime, in hours (1 to 168) from the consent, of a browser application session, at least `web_token_lifetime` |
| `roadiz_api.inbox.retention_days`          | `90`    | Inbox entries resolved for longer than this number of days are deleted by `inbox:purge`                                    |
| `roadiz_api.inbox.reopen_window`           | `24`    | Hours during which a resolved inbox entry raised again is reopened instead of a new one                                              |
