---
title: Realms — access-restricted content areas
---

# Realms

A **Realm** is a named access-control zone applied to one or more nodes in the content tree.
When a node belongs to a realm, the API `WebResponse` endpoint reports which realms govern it
and whether the current request is allowed to see them — so your frontend can decide whether to
render restricted content, hide blocks, or redirect the user to an authentication screen.

::: tip Where realms are enforced
Realm authentication is enforced wherever `WebResponseDataTransformerInterface` is used:
on the **API WebResponse** endpoint, and on any **Twig-rendered controller** that extends or
invokes `DefaultNodeSourceController` (which calls the same transformer internally).
DENY-behaviour realms are also enforced for every Twig page routed by `NodeRouter`, before its
controller runs (`NodesSourcesRealmSubscriber`, 401 with the realm `WWW-Authenticate` challenge).
Custom Twig controllers that do **not** go through `DefaultNodeSourceController` must still check
`HIDE_BLOCKS` realms themselves (`RealmResolver::isGranted()`).
:::

---

## Core concepts

### Authentication types

Each realm uses one of three mechanisms to decide whether a visitor is granted access:

| Type constant | Value | How access is granted |
|---|---|---|
| `TYPE_PLAIN_PASSWORD` | `plain_password` | Visitor provides the shared password in the request |
| `TYPE_ROLE` | `bearer_role` | Visitor's JWT/session token includes the required Symfony role |
| `TYPE_USER` | `bearer_user` | Visitor's JWT/session token matches one of the realm's allowed users |

### Behaviour modes

When access is **denied**, a realm's behaviour controls what happens:

| Behaviour constant | Value | Effect |
|---|---|---|
| `BEHAVIOUR_NONE` | `none` | Realm presence is reported but no access restriction is enforced |
| `BEHAVIOUR_DENY` | `deny` | API responds with **401 Unauthorized** |
| `BEHAVIOUR_HIDE_BLOCKS` | `hide_blocks` | API responds normally but `hidingBlocks: true` is set in WebResponse; blocks are not rendered by the transformer |

### Inheritance types

When you attach a realm to a node you choose how it propagates to child nodes:

| Inheritance constant | Value | Behaviour |
|---|---|---|
| `INHERITANCE_NONE` | `none` | Realm applies to the exact node it is attached to (and its blocks, see below) |
| `INHERITANCE_AUTO` | `auto` | Realm node written by Roadiz on nodes inheriting a realm; it cannot be chosen when attaching a node |
| `INHERITANCE_ROOT` | `root` | Realm marks the root of an inheritance subtree: every descendant inherits it |

Inherited realm nodes (`auto`) are written in the same request as the change:

- every descendant of a node holding a realm as `root` inherits it, including nodes created, moved or pasted
  later under it;
- blocks (nodes whose node-type is not reachable) of a node in a `deny` or `hide_blocks` realm inherit it, whatever
  the inheritance type, as they are part of the node.

Changing a realm behaviour from `none` to `deny` or `hide_blocks` writes, in the same request, the inherited realm
nodes of the blocks of the nodes holding the realm as `none`. Changing it back to `none` removes them, walking the
whole subtree of these nodes.

Symfony Messenger messages (`ApplyRealmNodeInheritanceMessage`, `CleanRealmNodeInheritanceMessage`) then reconcile
inherited realm nodes asynchronously, and remove the ones no longer inherited when a node leaves a realm or is moved
out of a protected subtree.

Inherited realm nodes of existing descendants are written in bulk SQL during the flush. When the flush does not run
in a transaction, they are written right before it: if the flush then fails, they stay and over-protect nodes until
`realms:inheritance:rebuild --prune` runs. Bulk writes skip realm nodes written meanwhile by another process (MySQL and
MariaDB only).

### Rebuilding inherited realm nodes

`realms:inheritance:rebuild` writes every missing inherited realm node of the whole node tree. It is idempotent and
writes one tree level at a time in bulk, each statement committed on its own, so it can be stopped and run again. Run
it after upgrading, or if Messenger messages were lost. Use `--dry-run` to list the missing realm nodes without
writing them.

Without `--prune` it never removes a realm node. With `--prune` it also removes the `auto` realm nodes no longer
inherited, with the rule used when a node leaves a realm. An `auto` realm node added by hand in earlier versions
cannot be told apart from an inherited one, so it is removed too: give such nodes a `none` realm node instead.
Combine with `--dry-run` to list them first.

```shell
bin/console realms:inheritance:rebuild --dry-run
bin/console realms:inheritance:rebuild
bin/console realms:inheritance:rebuild --prune --dry-run
bin/console realms:inheritance:rebuild --prune
```

---

## Managing realms in the back office

### Required roles

| Role | What it grants |
|---|---|
| `ROLE_ACCESS_REALMS` | Create, edit and delete realm definitions |
| `ROLE_ACCESS_REALM_NODES` | Attach and detach nodes from existing realms |

### Creating a realm

1. Navigate to **Realms** in the back-office sidebar.
2. Click **Add a realm** and fill in the form:
   - **Name** — unique human-readable identifier
   - **Type** — choose `plain_password`, `bearer_role` or `bearer_user`
   - **Behaviour** — choose `none`, `deny` or `hide_blocks`
   - **Password** — (plain_password type only) the shared secret that clients must send
   - **Role** — (bearer_role type only) the Symfony role string, e.g. `ROLE_PREMIUM`
   - **Users** — (bearer_user type only) one or more Roadiz users
   - **Serialization group** — optional and unique, editable by superadmins only; when set, extra API fields gated behind this group name are exposed only to granted visitors

Deleting a realm makes its nodes leave it, inherited ones included: they are no longer protected. The confirmation page
tells how many.

In your own code, create and edit realms with
[`RealmManager`](../site-configuration/application-services.md#realms), as the back-office and the
[administration API](../optional-bundles/api-bundle.md#realms) do.

### Attaching a node to a realm

1. Open any node in the node tree editor.
2. Go to the **Realms** tab on the node settings panel.
3. Select the realm and choose the inheritance type (`root` or `none`).
4. Save — the back office fires `NodeJoinedRealmEvent` and writes the inherited realm nodes of the node descendants.

To detach, click the delete button next to the realm entry on the same tab.
This fires `NodeLeftRealmEvent` and triggers cleanup of inherited realm nodes.

---

## How authentication works in API requests

### Plain-password realms

Clients must provide the shared password on every request. Two methods are supported:

**Preferred — `Authorization` header** (password never appears in server logs):

```http
GET /api/web_response_by_path?path=/members-area
Authorization: PasswordQuery mysecretpassword
```

**Legacy — query parameter** (avoid; passwords appear in access logs and browser history):

```http
GET /api/web_response_by_path?path=/members-area&password=mysecretpassword
```

The `Authorization` header scheme name (`PasswordQuery`) is the value returned by
`Realm::getAuthenticationScheme()` and is also present in the `WWW-Authenticate` challenge
sent with 401 responses.

::: warning Security note
Passwords are stored as **bcrypt hashes** in the database. The plain-text value is
never retrievable after saving. Existing passwords set before this hashing was introduced
remain working via a timing-safe comparison fallback — re-save them through the admin UI
to upgrade them to bcrypt hashes.
:::

### Bearer-role realms

The visitor must be authenticated (e.g. via JWT) and their token must carry the required role.
No extra header is needed — `RealmVoter` consults Symfony's `AccessDecisionManager`.

```http
GET /api/web_response_by_path?path=/premium-content
Authorization: Bearer <jwt-token>
```

### Bearer-user realms

Same as bearer-role: the visitor must be authenticated and their user identifier must match
one of the realm's configured users.

```http
GET /api/web_response_by_path?path=/vip-section
Authorization: Bearer <jwt-token>
```

---

## WebResponse integration

When a node has realms attached, the `WebResponse` payload includes a `realms` array and a
`hidingBlocks` flag:

```json
{
    "@context": "/api/contexts/WebResponse",
    "@id": "/api/web_response_by_path?path=/members-area",
    "@type": "WebResponse",
    "item": { ... },
    "blocks": [],
    "realms": [
        {
            "@type": "Realm",
            "@id": "/api/realms/1",
            "type": "plain_password",
            "behaviour": "hide_blocks",
            "name": "Members area",
            "authenticationScheme": "PasswordQuery"
        }
    ],
    "hidingBlocks": true
}
```

- `realms` — the realms attached to this node that the current visitor has **not** been
  granted access to. If the visitor is granted, the realm does not appear here.
- `hidingBlocks` — `true` when at least one `hide_blocks` realm denied the visitor. Your
  frontend should render a paywall or login prompt instead of the block content.

### Enabling realms on a custom WebResponse

Your `WebResponse` model must implement `RealmsAwareWebResponseInterface`:

```php
<?php

declare(strict_types=1);

namespace App\Api\Model;

use RZ\Roadiz\CoreBundle\Api\Model\BlocksAwareWebResponseInterface;
use RZ\Roadiz\CoreBundle\Api\Model\RealmsAwareWebResponseInterface;
use RZ\Roadiz\CoreBundle\Api\Model\WebResponseInterface;
use RZ\Roadiz\CoreBundle\Api\Model\WebResponseTrait;

final class WebResponse implements
    WebResponseInterface,
    BlocksAwareWebResponseInterface,
    RealmsAwareWebResponseInterface
{
    use WebResponseTrait;
}
```

Your `DataTransformer` must then call `injectRealms()` from
`RealmsAwareWebResponseOutputDataTransformerTrait` during the transform step.
This method:

1. Resolves all realms attached to the node.
2. For each realm, calls `RealmResolver::isGranted()` — which invokes `RealmVoter`.
3. Collects **denied** realms into `WebResponse::$realms`.
4. Sets `hidingBlocks = true` if any denied realm has `BEHAVIOUR_HIDE_BLOCKS`.
5. Throws `UnauthorizedHttpException` (401) if any denied realm has `BEHAVIOUR_DENY`.

---

## Serialization groups

A realm can carry an optional **serialization group** name, unique among realms and stored as a lowercase
slug. The back-office, `RealmManager` and the administration API never derive it from the realm name; only
`Realm::setName()`, called directly on a realm without group, still does. When a visitor is **granted** access to such a realm, that group name is
added to the API normalization context by `RealmSerializationGroupNormalizer`.

This lets you gate additional API fields behind realm access:

```yaml
# config/api_resources/web_response.yaml
resources:
    App\Api\Model\WebResponse:
        operations:
            page_get_by_path:
                normalizationContext:
                    groups:
                        - nodes_sources
                        - web_response
                        # 'members_area' group fields are injected automatically
                        # when the visitor is granted the 'Members area' realm
```

Define your node-type fields under the custom serialization group using `#[Groups(['members_area'])]`
on the relevant properties. Unauthenticated visitors will receive the response without those fields.

### Search indexing

Search results and their highlighting do not follow serialization groups. A node-type field
whose serialization groups are **all** realm serialization groups is therefore never indexed
by Solr, whatever node-source holds it. Keep such fields to realm groups only: a field holding
`members_area` and another group that is not a realm group (`premium_extra`, used by no API
context) is only served to realm members, yet it is indexed.

Creating or deleting a realm, or changing its serialization group, reindexes the node-sources
of the node-types holding the old or new group. Deleting a realm or renaming its group makes the
fields holding only its former group indexable again (the API serves them to nobody then).
After changing the serialization groups of a node-type field, run `bin/console solr:reindex`.

---

## Events

| Event class | Fired when |
|---|---|
| `RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent` | A node is attached to a realm |
| `RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent` | A node is detached from a realm |

Both events expose the `RealmNode` entity via `$event->getRealmNode()`.

```php
<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use RZ\Roadiz\CoreBundle\Event\Realm\NodeJoinedRealmEvent;
use RZ\Roadiz\CoreBundle\Event\Realm\NodeLeftRealmEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class RealmSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            NodeJoinedRealmEvent::class => 'onNodeJoinedRealm',
            NodeLeftRealmEvent::class   => 'onNodeLeftRealm',
        ];
    }

    public function onNodeJoinedRealm(NodeJoinedRealmEvent $event): void
    {
        $realmNode = $event->getRealmNode();
        // $realmNode->getNode(), $realmNode->getRealm(), $realmNode->getInheritanceType()
    }

    public function onNodeLeftRealm(NodeLeftRealmEvent $event): void
    {
        $realmNode = $event->getRealmNode();
    }
}
```

---

## Frontend integration example

The following shows a minimal Nuxt 3 / Vue 3 pattern for handling realm-gated pages.

```typescript
// composables/useWebResponse.ts
const route = useRoute()
const config = useRuntimeConfig()

const { data, error } = await useFetch('/api/web_response_by_path', {
    params: { path: route.path },
    headers: realmPassword
        ? { Authorization: `PasswordQuery ${realmPassword}` }
        : {},
})

if (error.value?.statusCode === 401) {
    // Prompt the visitor for the realm password
}

if (data.value?.hidingBlocks) {
    // Render a paywall instead of block content
}
```

The `realms` array in the response tells you which realms are blocking access and their
`authenticationScheme` tells you how to authenticate (`PasswordQuery` vs `Bearer`):

```typescript
for (const realm of data.value?.realms ?? []) {
    if (realm.authenticationScheme === 'PasswordQuery') {
        // Show a password input
    } else {
        // Redirect to login / JWT refresh
    }
}
```
