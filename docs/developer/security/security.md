# Roadiz security system

Roadiz uses Symfony's security component to manage user authentication and authorization. It provides an administrable
`User` entity that implements the `UserInterface` and `PasswordAuthenticatedUserInterface`. And an administrable `Group`
entity to manage roles in bulk.
This user entity can be used in classic session firewall, in API authentication with JWT tokens or even with OpenID (openid user must match a local user).

```yaml
# config/packages/security.yaml
security:
    # https://symfony.com/doc/current/security.html#registering-the-user-hashing-passwords
    password_hashers:
        Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'
    # https://symfony.com/doc/current/security.html#loading-the-user-the-user-provider
    providers:
        jwt:
            lexik_jwt: ~
        openid_user_provider:
            id: RZ\Roadiz\OpenId\Authentication\Provider\OpenIdAccountProvider
        roadiz_user_provider:
            entity:
                class: RZ\Roadiz\CoreBundle\Entity\User
                property: username
        all_users:
            chain:
                providers: [ 'roadiz_user_provider', 'openid_user_provider' ]
```

## Back-office firewall

The `roadiz/skeleton` ships this firewall pre-configured. If you integrate Roadiz
manually (without the skeleton), declare the back-office firewall yourself: it
uses the `all_users` provider defined above and the `RozierAuthenticator` custom
authenticator, and restricts everything under `/rz-admin` to `ROLE_BACKEND_USER`
(the login page stays public).

```yaml
# config/packages/security.yaml
security:
    firewalls:
        dev:
            pattern: ^/(_(profiler|wdt)|css|images|js)/
            security: false
        main:
            lazy: true
            provider: all_users
            switch_user: { role: ROLE_SUPERADMIN, parameter: _su }
            logout:
                path: logoutPage
            custom_authenticator:
                - RZ\Roadiz\RozierBundle\Security\RozierAuthenticator
    access_control:
        - { path: ^/rz-admin/login, roles: PUBLIC_ACCESS }
        - { path: ^/rz-admin, roles: ROLE_BACKEND_USER }
```

To also allow OpenID SSO login on the back office, append the
`roadiz_rozier.open_id.authenticator` to `custom_authenticator` and configure
the provider in `roadiz_rozier.open_id` (see
[Configuration](../first-steps/manual_config.md#openid-sso-authentication)).

### "Keep me logged in" cookies and logout

With the default `remember_me` configuration, Symfony signs the cookie and stores nothing on the server. Logging out
removes the cookie from the browser, but does not revoke it: a copy of the cookie, or a request in progress during the
logout, can still open a session until the end of its `lifetime`. Changing the user password makes all their cookies
invalid.

To revoke them at logout, store them in the database with the `token_provider` option, see the
[Symfony documentation](https://symfony.com/doc/current/security/remember_me.html#storing-remember-me-tokens-in-the-database).
It requires an additional table, therefore a migration in your project. You can also reduce `lifetime`.

## Built-in roles
Roadiz comes with a set of built-in roles that can be used to manage access control in your back office.
These roles are defined in the `config/packages/security.yaml` file.

| Role name                              | Description                                                          |
|:---------------------------------------|:---------------------------------------------------------------------|
| `ROLE_SUPERADMIN`                      | Inherits all roles in application                                    |
| `ROLE_BACKEND_USER`                    | Only grants access to the back office and its user account           |
| `ROLE_ACCESS_VERSIONS`                 | Grants tags, documents, and nodes-sources versioning                 |
| `ROLE_ACCESS_ATTRIBUTES`               | Grants attributes creation and updates                               |
| `ROLE_ACCESS_ATTRIBUTES_DELETE`        | Grants attributes deletion                                           |
| `ROLE_ACCESS_CUSTOMFORMS`              | Grants custom-forms creation, updates and answers management         |
| `ROLE_ACCESS_CUSTOMFORMS_RETENTION`    | Grants custom-forms maximum retention date (feature flag)            |
| `ROLE_ACCESS_CUSTOMFORMS_DELETE`       | Grants custom-forms deletion                                         |
| `ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS`     | Grants custom-forms webhooks configuration                           |
| `ROLE_ACCESS_DOCTRINE_CACHE_DELETE`    | Grants server caches clearing action                                 |
| `ROLE_ACCESS_DOCUMENTS`                | Grants documents uploading, embedding, updating and folders          |
| `ROLE_ACCESS_DOCUMENTS_LIMITATIONS`    | Grants access to documents copyright validation dates (feature flag) |
| `ROLE_ACCESS_DOCUMENTS_DELETE`         | Grants documents deletion                                            |
| `ROLE_ACCESS_DOCUMENTS_PRIVACY`        | Grants changing whether a document is private                        |
| `ROLE_ACCESS_DOCUMENTS_CREATION_DATE`  | Grants access to document creation date (feature flag)               |
| `ROLE_ACCESS_GROUPS`                   | Grants user groups management                                        |
| `ROLE_ACCESS_NODE_ATTRIBUTES`          | Grants nodes attributes management (feature flag)                    |
| `ROLE_ACCESS_NODES`                    | Grants nodes-sources creation and edition                            |
| `ROLE_ACCESS_NODES_DELETE`             | Grants nodes and nodes-sources deletion                              |
| `ROLE_ACCESS_NODES_MOVE`               | Grants moving nodes in tree, without editing their settings          |
| `ROLE_ACCESS_NODES_SETTING`            | Grants nodes settings edition and position in tree                   |
| `ROLE_ACCESS_NODES_STATUS`             | Grants node publication (status)                                     |
| `ROLE_ACCESS_NODETYPES`                | Grants node-types decoration and access definitions (Typescript)     |
| `ROLE_ACCESS_REDIRECTIONS`             | Grants access to redirections                                        |
| `ROLE_ACCESS_SETTINGS`                 | Grants access to settings                                            |
| `ROLE_ACCESS_TAGS`                     | Grants tags creation and updates, and nodes tagging                  |
| `ROLE_ACCESS_TAGS_DELETE`              | Grants tags deletion                                                 |
| `ROLE_ACCESS_TRANSLATIONS`             | Grants translations management                                       |
| `ROLE_ACCESS_USERS`                    | Grants users administration                                          |
| `ROLE_ACCESS_USERS_DELETE`             | Grants users deletion                                                |
| `ROLE_ACCESS_USERS_DETAIL`             | Grants users details edition (feature flag)                          |
| `ROLE_ACCESS_WEBHOOKS`                 | Grants webhooks management                                           |
| `ROLE_ACCESS_LOGS`                     | Grants logs access on dashboard and on nodes history                 |
| `ROLE_ACCESS_REALMS`                   | Grants realms management (creation, update, deletion)                |
| `ROLE_ACCESS_REALM_NODES`              | Grants attaching nodes to existing realms                            |
| `ROLE_ACCESS_PREVIEW`                  | Grants preview mode (inherited by `ROLE_BACKEND_USER`)               |
| `ROLE_ACCESS_LIVE_PREVIEW`             | Grants live preview next to the node-source form (feature flag)      |
| `ROLE_ALLOWED_TO_SWITCH`               | Grants right to impersonate another user (Symfony default), see [Impersonation](#impersonation) |

## Impersonation {#impersonation}

The `switch_user` option of a firewall names the role allowed to impersonate users: `ROLE_SUPERADMIN` in the example
above, `ROLE_ALLOWED_TO_SWITCH` for a narrower right. Whatever this role, Roadiz refuses (`403`) a target holding a role
the original user does not hold, or whose node chroot is not inside its own: `UserVoter::IMPERSONATE`
(`USER_IMPERSONATE`) is voted on the target, with the rules of the other user actions. Superadmins impersonate anyone,
and only they impersonate a superadmin. Leaving an impersonation always works. No configuration is needed.

## Users and groups

You can attach these roles directly to user accounts or create **Groups** to manage roles in bulk. To change users,
groups and their roles from your own code, use the [user and group services](./user-services.md).

## Custom voters

### Node and NodesSources voter

We recommend using the `NodeVoter` to check permissions on **nodes** and **nodes-sources** in controllers and API operations,
it supports user *chroot* feature. This voter allows you to check permissions on nodes and nodes-sources with the following actions:

- `CREATE`
- `DUPLICATE`
- `CREATE_AT_ROOT`
- `SEARCH`
- `READ`
- `READ_AT_ROOT`
- `EMPTY_TRASH`
- `READ_LOGS`
- `EDIT_CONTENT`: granted on user *chroot* itself
- `EDIT_BASE_CONTENT`: node-source title and publication dates, denied on user *chroot* itself
- `TRANSLATE`: create new node-source translations, denied on user *chroot* itself
- `EDIT_TAGS`
- `EDIT_REALMS`
- `EDIT_SETTING`
- `EDIT_STATUS`
- `EDIT_ATTRIBUTE`
- `DELETE`
- `PUBLISH`, `UNPUBLISH`, `ARCHIVE` (`EDIT_CONTENT` and `EDIT_STATUS`)
- `UNDELETE` (`EDIT_CONTENT` and `DELETE`)
- `MOVE` (`EDIT_SETTING`; also check `CREATE` on the destination, or `CREATE_AT_ROOT`)
- `EDIT_HOME` (`EDIT_SETTING`, refused to chrooted users)
- `TRANSTYPE` (`EDIT_SETTING`)
- `TRANSLATE` (`EDIT_CONTENT`)

```php
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;

#...

$this->denyAccessUnlessGranted(NodeVoter::EDIT_CONTENT, $node);
```

### Creating nodes for an explicit actor

`NodeCreator` creates a node with its first node-source for an actor granted `NodeVoter::CREATE` on the parent
(`CREATE_AT_ROOT` without parent). Setting a status or display flags other than the defaults on the new node needs
the status role on the parent, and tagging it needs `ROLE_ACCESS_TAGS` and `TagVoter::ATTACH`. `NodeCreatedEvent`
and `NodesSourcesCreatedEvent` are dispatched after the flush, inside the transaction. A unique title is generated
when none is given.

```php
use RZ\Roadiz\CoreBundle\Node\NodeCreationInput;

$source = $nodeCreator->create($actor, new NodeCreationInput(
    nodeType: $nodeType,
    translation: $translation,
    parent: $parent,
    title: 'About us',
));
```

### Moving nodes for an explicit actor

`NodeMoverService` moves a node for an actor granted `NodeVoter::MOVE` on the node and `CREATE` on the new parent
(`CREATE_AT_ROOT` without parent). It refuses locked nodes, moves under the node itself or one of its descendants,
and `after`/`before` references that are not children of the new parent. `NodePathChangedEvent`, `NodeUpdatedEvent`
and `NodesSourcesUpdatedEvent` are dispatched after the flush, inside the transaction. `check()` does the same votes
and lists the parent and position changes without writing anything.

```php
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;

$input = new LeafMoveInput(parent: $newParent, after: $previousSibling);
if ($nodeMoverService->check($actor, $node, $input)->isValid()) {
    $nodeMoverService->move($actor, $node, $input);
}
```

### Duplicating nodes for an explicit actor

`NodeDuplicatorService` duplicates a node with its children for an actor granted `NodeVoter::DUPLICATE` on the source
and `CREATE` on the copy parent (`CREATE_AT_ROOT` without parent). The copy is a draft (its copied descendants keep
their status), keeps the realms of its source, and is created next to the source unless a `LeafMoveInput` placement
is given. Locked sources are refused.
`NodeCreatedEvent` then `NodeDuplicatedEvent` are dispatched after the flush, inside the transaction.

```php
$copy = $nodeDuplicatorService->duplicate($actor, $node);
$pasted = $nodeDuplicatorService->duplicate($actor, $node, new LeafMoveInput(parent: $target, position: 0));
```

### Transtyping nodes for an explicit actor

`NodeTranstyperService` changes the node type of a node for an actor granted `NodeVoter::TRANSTYPE`. Each node-source
is replaced by a node-source of the new type, which keeps the values of the fields of the same name and type, its
documents (position, hotspot and crop alignment included), URL aliases and redirections. The same node type and a node
type without generated node-source class are violations. `check()` writes nothing and warns, per translation, about
each non-empty value that will be lost, about an unpublication date the new type does not manage, and when the new
type is not proposed under the parent node. `NodesSourcesDeletedEvent` is dispatched for each old node-source before
its removal, `NodeUpdatedEvent` and `NodesSourcesUpdatedEvent` after the flush, inside the transaction.

```php
$result = $nodeTranstyperService->check($actor, $node, $nodeType);
if ($result->isValid()) {
    $nodeTranstyperService->transtype($actor, $node, $nodeType);
}
```

### Updating node settings for an explicit actor

`NodeUpdater` changes the settings of a node (name, display and lock flags, home, children order, TTL) from a
`NodeSettingsInput`. Only changed fields are voted: `EDIT_STATUS` for `visible`, `hideChildren`, `locked` and `shadow`,
`EDIT_HOME` for `home`, `EDIT_SETTING` for the others. A node name already used by another node or URL alias is a
violation on `nodeName`. `check()` reports violations and changes without any effect. `NodePathChangedEvent` (when the
node URLs changed), `NodeVisibilityChangedEvent` (when visibility changed) and `NodeUpdatedEvent` are dispatched after
the flush, inside the transaction. `addStackType()` and `removeStackType()` require `EDIT_SETTING` and dispatch
`NodeUpdatedEvent`.

```php
$input = NodeSettingsInput::fromNode($node);
$input->visible = false;
$nodeUpdater->update($actor, $node, $input);
```

### Translating nodes for an explicit actor

`NodeTranslatorService` translates a node, with its descendants (`offspring`) or only the blocks of the page (`blocks`),
for an actor granted `NodeVoter::TRANSLATE` on each of them. Each new node-source is a copy of the node-source in the `from`
translation, else of the default translation one, else of the first one: `check()` warns about this fallback and
writes nothing. A node already translated is a violation, unless descendants or blocks are translated too: existing
node-sources are then skipped, so that an interrupted translation can be resumed. `checkMany()` and `translateMany()` do
the same for several nodes in one transaction, skipping those already translated. `NodesSourcesCreatedEvent` then
`NodesSourcesUpdatedEvent` are dispatched for each new node-source after the flush, inside the transaction. An optional
closure fills each new node-source before the flush, as the back-office translate assistant does.

```php
use RZ\Roadiz\CoreBundle\Node\NodeTranslationInput;

$input = new NodeTranslationInput(from: $defaultTranslation, to: $translation, offspring: true);
if ($nodeTranslatorService->check($actor, $node, $input)->isValid()) {
    $created = $nodeTranslatorService->translate($actor, $node, $input);
}
```

### Node workflow transitions for an explicit actor

To change node statuses, use `NodeStatusTransitioner`: it votes the actor on every node it touches (descendants
included with `$recursive`), runs the transitions in one transaction, then dispatches `NodeDeletedEvent` or
`NodeUndeletedEvent` for each given node after the flush. `check()` does the same votes and lists the planned status
changes without writing anything; `applyMany()` and `checkMany()` skip nodes where the transition is not enabled.

```php
use RZ\Roadiz\CoreBundle\Node\NodeStatusTransitioner;
use RZ\Roadiz\CoreBundle\Security\Actor;

$result = $nodeStatusTransitioner->check($actor, $node, 'publish', recursive: true);
if ($result->isValid()) {
    $nodeStatusTransitioner->apply($actor, $node, 'publish', recursive: true);
}
$nodeStatusTransitioner->applyMany(Actor::system(), $nodes, 'delete', recursive: true);
```

At a lower level, the node workflow guards (`NodeStatusGuardListener`) vote on the current security token. To apply a
transition on behalf of another actor (a message handler, an API service) without transaction nor events, use
`NodeTransitionApplier` with an `Actor`: it votes the transition attribute with the actor token on the node (and on
each descendant with `applyRecursively()`), then applies the transition without voting again on the current token. `Actor::system()` (console, imports) is not voted; a
read-only actor is refused with a `ReadOnlyActorException`. A locked node is still refused. It does not flush.

```php
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Workflow\NodeTransitionApplier;

$nodeTransitionApplier->apply(Actor::fromToken($token), $node, 'publish');
$nodeTransitionApplier->applyRecursively(Actor::system(), $node, 'delete');
$entityManager->flush();
```

An authenticator whose credentials only allow reading must always set the `Actor::READ_ONLY_ATTRIBUTE` token
attribute: a token without it is writable.

### Emptying the node trash

`TrashManager` permanently removes deleted nodes, with their children and node-sources, for an actor granted
`NodeVoter::EMPTY_TRASH` (never a chrooted user). `check()` only reports how many deleted nodes the trash holds and
how many would stay; `emptyTrash()` removes the deleted root nodes in one transaction and returns how many it removed.
Pass a limit to work in batches, as the `nodes:empty-trash` command does with `Actor::system()`.

A deleted root whose subtree holds a user chroot is never removed: it stays in the trash, and `check()` returns a
warning naming it and the user ids it restricts. The `users.chroot_id` foreign key restricts deletion too, so any
other path that deletes a chroot node fails instead of lifting the user's restriction.

```php
use RZ\Roadiz\CoreBundle\Node\TrashManager;
use RZ\Roadiz\CoreBundle\Security\Actor;

$trashManager->check($actor)->changes; // ['nodes/trash/count' => ['from' => 12, 'to' => 2]]
while (0 < $trashManager->emptyTrash(Actor::system(), 100)) {
    $entityManager->clear();
}
```
