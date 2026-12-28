---
title: Site configuration services
---

# Site configuration services

Since Roadiz 2.8, Core services change settings, translations, webhooks, redirections, realms and node-type
decorators, and clear caches, on behalf of an explicit actor, whatever the current security token. The back-office and
the `translations:*` commands use them: use them in your own controllers, commands and message handlers instead of
flushing entities and dispatching events by hand.

| Service | Namespace | Purpose |
| --- | --- | --- |
| [`SettingManager`](#settings) | `RZ\Roadiz\CoreBundle\Setting` | Create, edit and delete settings and setting groups; import and export settings |
| [`TranslationManager`](#translations) | `RZ\Roadiz\CoreBundle\Translation` | Create, edit, make default and delete translations |
| [`WebhookManager`](#webhooks) | `RZ\Roadiz\CoreBundle\Webhook` | Create, edit, delete and manually trigger webhooks |
| [`RedirectionManager`](#redirections) | `RZ\Roadiz\CoreBundle\Redirection` | Create, edit and delete redirections |
| [`RealmManager`](#realms) | `RZ\Roadiz\CoreBundle\Realm` | Create, edit and delete realms |
| [`NodeTypeDecoratorManager`](#node-type-decorators) | `RZ\Roadiz\CoreBundle\NodeType` | Create, edit and delete node-type decorators |
| [`CacheManager`](#caches) | `RZ\Roadiz\CoreBundle\Cache` | Clear the application caches and the document thumbnails |

## Common contract {#contract}

These services follow the [contract of the application services](../documents-system/application-services.md#contract),
input objects included (`SettingInput`, `TranslationInput`, `WebhookInput`, `RedirectionInput`, `RealmInput`,
`NodeTypeDecoratorInput`): an `Actor`, a `check…()` without side effect, then the writing method. Planned `changes` are
keyed `settings/{id}/value`, `translations/new/locale`…

## Settings {#settings}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `SettingInput` | `SettingVoter::CREATE`, `READ` on its group, `DocumentVoter::ATTACH` on a document value | `SettingCreatedEvent` after the flush |
| `checkUpdate()`, `update()` | `Setting`, `SettingInput` | `EDIT` before and after the change, `READ` on a new group, `DocumentVoter::ATTACH` on a new document value | `SettingUpdatedEvent` after the flush |
| `checkDelete()`, `delete()` | `Setting` | `DELETE` | `SettingDeletedEvent` before the flush |
| `checkCreateGroup()`, `createGroup()` | `SettingGroupInput` | `CREATE` on the new group | None |
| `checkUpdateGroup()`, `updateGroup()` | `SettingGroup`, `SettingGroupInput` | `EDIT` before and after the change | None |
| `checkDeleteGroup()`, `deleteGroup()` | `SettingGroup` | `DELETE` | None |
| `checkImport()`, `import()` | `string $json` | `ROLE_ACCESS_SETTINGS`, then as `create()` / `update()` and the group methods for each entry | As `create()` / `update()` |
| `export()` | `?SettingGroup` | `ROLE_ACCESS_SETTINGS`, `READ` on the group | None |

`SettingVoter` grants these attributes with `ROLE_ACCESS_SETTINGS`, hidden settings included. Only a superadmin creates,
edits, renames (to or from), imports or deletes the `openid_default_roles` setting, whose value
[grants roles](../first-steps/manual_config.md#openid-sso-authentication) to OpenID accounts.

### Setting values {#setting-values}

`SettingInput` holds the name, description, visibility, type, group, default values, raw value and `secret` flag of a
setting.

- **Name**: normalized as `Setting::setName()` does (lowercase ASCII, other characters replaced by `_`), and unique.
- **Type**: one of `Setting::$availableTypes`.
- **Value**: a new value, or the value of a setting whose type changes, must match the type: email, integer, decimal,
  date-time (ATOM), JSON, YAML, one of the default values of an enumeration, or the id of an existing document.
  Stored values that predate these rules are kept as long as they are not changed.
- **Reading values**: values are readable by every user granted `ROLE_ACCESS_SETTINGS`, except
  [secret](#secret-settings) ones, and never written to the history.
- **Caches**: for every setting event, yours included, `SettingSubscriber` resets the settings bag right away, so that
  the rest of the request reads the new values (and again on rollback). Once the change is committed, it clears the
  Doctrine result cache and dispatches a `CachePurgeRequestEvent`.

```php
use RZ\Roadiz\CoreBundle\Setting\SettingInput;

$input = SettingInput::fromSetting($setting);
$input->value = 'contact@example.com';
if ($settingManager->checkUpdate($actor, $setting, $input)->isValid()) {
    $settingManager->update($actor, $setting, $input);
}
```

### Secret settings {#secret-settings}

The value of a secret setting (`Setting::isSecret()`) is write-only: the back-office shows an empty password field, and
no check result, violation, history entry or export holds it. Twig and the settings bag still read it.

- **A value is given** when `SettingInput::$valueGiven` is `true`, or when the value differs from the stored one. It is
  always validated, and reported as a `{from: null, to: null}` change, equal to the stored one or not. Set
  `$valueGiven` whenever the value comes from the user.
- **Without a given value**, the stored one is kept, and never validated. It is cleared when the setting is made
  non-secret or changes type. An import follows the same rule.

```php
$input = SettingInput::fromSetting($setting);
$input->secret = false;
$input->value = $submittedValue; // without it, the value is cleared
$input->valueGiven = true;
$settingManager->update($actor, $setting, $input);
```

### Document settings {#document-settings}

A document setting stores a document id. `SettingManager` checks that the document exists and votes
`DocumentVoter::ATTACH` on it: an unknown document and a refused one are the same violation on `value`. It does not
upload files. Upload the file with
[`DocumentUploader`](../documents-system/application-services.md), which requires `ROLE_ACCESS_DOCUMENTS`, then save
its id, in the same transaction:

```php
$transactionRunner->run(function () use ($actor, $setting, $file, $documentUploader, $settingManager): void {
    $input = SettingInput::fromSetting($setting);
    $input->value = $documentUploader->upload($actor, $file)->getId();
    $settingManager->update($actor, $setting, $input);
});
```

The back-office settings pages do exactly this: an empty file field keeps the current document, and the *Remove the
document* checkbox (`settings.remove_document`) clears it.

### Setting groups {#setting-groups}

`SettingGroupInput` holds the name and the `inMenu` flag of a group. Groups dispatch no event. Deleting a group keeps
its settings, without group: `checkDeleteGroup()` warns how many.

### Importing and exporting settings {#import-export}

`export()` returns the settings of a group, or every setting, as JSON. **Values are not exported.** `import()` reads
the same format, a list of entries:

```json
[
    {
        "name": "contact_email",
        "description": "Main contact address",
        "visible": true,
        "type": 8,
        "defaultValues": null,
        "secret": false,
        "settingGroup": { "name": "Contact", "inMenu": true },
        "value": "contact@example.com"
    }
]
```

- **Validation first**: the file structure (`name` required; `type` among the available setting types; other keys
  optional), each setting as `create()` / `update()` would check it (typed values, existing documents voted
  `ATTACH`), and duplicate names in the file. Violation paths start with the index of the entry (`[2][value]`).
- **All or nothing**: everything is saved in one transaction, or nothing when one entry is invalid
  (`ValidationFailedException`). Events are dispatched after the flush, for each created or changed setting, and
  the caches are purged once after the commit.
- **Matching**: a setting is matched by its normalized name, a group by its name as the database compares it (case,
  accents and trailing spaces ignored); a matched group keeps its stored name.
- **Missing keys keep the stored value**: an absent key, or a `null` `visible`, `type` or `settingGroup`, keeps what
  is stored. An explicit `null` `description` or `defaultValues` clears it.
- **`value` only initializes new settings**: re-importing a file, during `bin/console install` for instance, never
  overwrites a stored value.

`RZ\Roadiz\CoreBundle\Importer\SettingsImporter` (used by the installation command and fixtures) imports as
`Actor::system()` through `SettingManager::import()`, and throws `ValidationFailedException` on an invalid file.
The back-office import shows each violation on the file field and saves nothing until the whole file is valid.

## Translations {#translations}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `TranslationInput` | `TranslationVoter::CREATE` | `TranslationCreatedEvent` after the flush |
| `checkUpdate()`, `update()` | `Translation`, `TranslationInput` | `EDIT` before and after the change | `TranslationUpdatedEvent` after the flush |
| `checkMakeDefault()`, `makeDefault()` | `Translation` | `MAKE_DEFAULT` | `TranslationUpdatedEvent` after the flush |
| `checkDelete()`, `delete()` | `Translation` | `DELETE` | `TranslationDeletedEvent` before the flush |

`TranslationInput` holds the name, locale, availability and override locale. Whether a translation is the default one
only changes with `makeDefault()`, which unsets every other default translation in the same transaction.

- **Locale**: a new locale must be one of `Translation::$availableLocales`; existing translations may keep a locale
  outside the list. Name, locale and override locale are unique.
- **Override locale**: an empty override locale is stored as `null`.
- **Default translation**: it cannot be disabled nor deleted, and an unavailable translation cannot become the
  default one (`translation.%name%.default_cannot_be_disabled`,
  `translation.%name%.cannot_delete_default_translation`, `translation.%name%.unavailable_cannot_be_default`).
- **Last translation**: it cannot be deleted (`translation.%name%.last_cannot_be_deleted`).
- **Deletion**: the node-sources and the tag, document and folder translations of the translation are deleted with
  it. `checkDelete()` warns how many of each. `TranslationDeletedEvent` is dispatched before the flush, while the
  translation still has its id. With the Solr bundle, the Solr documents of the deleted locale are removed once the
  deletion is committed.

```php
use RZ\Roadiz\CoreBundle\Translation\TranslationInput;

$translation = $translationManager->create($actor, new TranslationInput('Deutsch', 'de'));
if ($translationManager->checkMakeDefault($actor, $translation)->isValid()) {
    $translationManager->makeDefault($actor, $translation);
}
```

The `translations:create`, `translations:enable`, `translations:disable` and `translations:delete` commands use
`TranslationManager` as `Actor::system()`: they print the violations and exit with `1`, and they dispatch the
translation events.

## Webhooks {#webhooks}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `WebhookInput` | `WebhookVoter::CREATE`, `NodeVoter::READ` on the root node | None |
| `checkUpdate()`, `update()` | `Webhook`, `WebhookInput` | `EDIT` before and after the change, `NodeVoter::READ` on a new root node | None |
| `checkDelete()`, `delete()` | `Webhook` | `DELETE` | None |
| `checkTrigger()`, `trigger()` | `Webhook` | `TRIGGER` | None |

`WebhookInput` holds the message type, description, URI, payload, secret, throttle delay, `automatic` flag and root
node. The message type must be one of the configured message types (`roadiz_core.webhook.message_types`). The service
dispatches no event: it writes a history entry.

### Write-only secret {#webhook-secret}

The secret signs outbound payloads. It is never read back:

- `WebhookInput::fromWebhook()` leaves `secret` to `null`; a check result reports a given secret as a
  `{from: null, to: null}` change, equal to the stored one or not.
- On update, a `null` secret keeps the current one, an empty string removes it, any other value replaces it.
- `RZ\Roadiz\CoreBundle\Form\WebhookType` shows it as a password field, empty, and keeps the current secret when left
  empty. With the `allow_secret_removal` option, a `removeSecret` checkbox removes it.

```php
use RZ\Roadiz\CoreBundle\Webhook\WebhookInput;

$input = WebhookInput::fromWebhook($webhook);
$input->secret = ''; // removes the secret; null would keep it
$webhookManager->update($actor, $webhook, $input);
```

### Triggering a webhook {#triggering-a-webhook}

`checkTrigger()` only looks at the throttle delay since the last trigger. `trigger()` also consumes the webhook rate
limiter: a refusal is a `ValidationFailedException` (`webhook.too_many_triggered_in_period`). The last trigger date is
saved right away, and the webhook message is sent once the transaction is committed. A network error or an error status (5xx, 408, 425, 429) is
retried as the Messenger transport retry strategy says, then the message goes to the failure transport; other 4xx
statuses are not retried. Automatic webhooks are still
triggered by content events, without any vote.

### Automatic webhooks {#automatic-webhooks}

`RZ\Roadiz\CoreBundle\Webhook\AutomaticWebhookDispatcher` triggers the automatic webhooks. Core calls it on node, tag
and document changes; a bundle calls it from a listener of its own events, so that a change of its entities also
rebuilds a static front-end:

```php
use RZ\Roadiz\CoreBundle\Webhook\AutomaticWebhookDispatcher;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class EventWebhookListener
{
    public function __construct(
        private AutomaticWebhookDispatcher $automaticWebhookDispatcher,
    ) {
    }

    #[AsEventListener]
    public function onEventUpdated(EventUpdatedEvent $event): void
    {
        $this->automaticWebhookDispatcher->dispatch();
    }
}
```

`dispatch()` without argument triggers every automatic webhook. `dispatch($node)` only triggers those without a root
node or whose root node contains `$node`. A throttled webhook is skipped silently, and messages are sent once the
current transaction is committed.

## Redirections {#redirections}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `RedirectionInput` | `RedirectionVoter::CREATE` | `PostCreatedRedirectionEvent` after the flush |
| `checkUpdate()`, `update()` | `Redirection`, `RedirectionInput` | `EDIT` before and after the change | `PostUpdatedRedirectionEvent` after the flush |
| `checkDelete()`, `delete()` | `Redirection` | `DELETE` | `PostDeletedRedirectionEvent` after the flush |

`RedirectionInput` holds the query, the target (`redirectUri` or `redirectNodeSource`) and the type, `301` or `302`.
The query is unique.

- **Redirections to a node-source**: `NodeVoter::EDIT_BASE_CONTENT` on the target node-source is enough on its own, as
  its URL is base content. Otherwise the actor needs the `RedirectionVoter` attribute **and** `NodeVoter::READ` on the
  target node-source.
- **Path of another page**: redirections are matched before pages. Without the `RedirectionVoter` attribute, a new query
  which is the path of a published page the actor may not edit (`EDIT_BASE_CONTENT`), home page included, is a
  violation on `query`. The path is resolved as a request would be: the last segment is the node name or alias, in any
  case, with or without trailing slash, locale prefix or parent segments. A query is stored and compared as is, to the
  decoded path of the request.
- **Deletion**: `PostDeletedRedirectionEvent` is dispatched after the flush: the redirection no longer has an id.

```php
use RZ\Roadiz\CoreBundle\Redirection\RedirectionInput;

$input = new RedirectionInput(query: '/old-page', redirectNodeSource: $nodeSource, type: 301);
if ($redirectionManager->checkCreate($actor, $input)->isValid()) {
    $redirectionManager->create($actor, $input);
}
```

Both the redirections page and the node SEO page use `RedirectionManager`.

## Realms {#realms}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `RealmInput` | `RealmManagementVoter::CREATE` | None |
| `checkUpdate()`, `update()` | `Realm`, `RealmInput` | `EDIT` before and after the change | None |
| `checkDelete()`, `delete()` | `Realm` | `DELETE` | None |

`RealmInput` holds the name, type, behaviour, password, role, serialization group and users of a
[realm](../security/realms.md). On update, only the changed values are validated, and the credential of a changed type.

- **Password**: write-only. `RealmInput::fromRealm()` leaves it to `null`; `null` or an empty string keeps the stored
  one, any other value replaces it, hashed. A check result reports a given one as a `{from: null, to: null}` change.
- **Role**: a new role must be in the role hierarchy and held by the actor; a stored one is kept. The system actor sets
  any role.
- **Serialization group**: only superadmins change it, and it is unique (`Realm` entity constraint). It is never derived
  from the name: without a given group, a new realm has none.
- **Deletion**: the nodes leave the realm, inherited ones included. `checkDelete()` warns how many.
- **Caches**: realm decisions and the HTTP cache of the nodes holding the realm are purged after the commit.

## Node-type decorators {#node-type-decorators}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `NodeTypeDecoratorInput` | `NodeTypeDecoratorVoter::CREATE` | None |
| `checkUpdate()`, `update()` | `NodeTypeDecorator`, `NodeTypeDecoratorInput` | `EDIT` before and after the change | None |
| `checkDelete()`, `delete()` | `NodeTypeDecorator` | `DELETE` | None |

`NodeTypeDecoratorInput` holds the path, property and value of a
[node-type decorator](../nodes-system/node_type_decorators.md).

- **Path**: a new path must name an existing node-type and, for a field property, one of its fields. A path has one
  decorator per property.
- **Value**: typed by the property (boolean, integer, `#rrggbb` colour, or text of at most 255 characters), and only
  checked when it or the property changes. A boolean property needs a value.
- **Node-types**: `DecoratedNodeTypes` is reset after each change: the rest of the request reads it.

## Caches {#caches}

| Methods | Votes | Events |
| --- | --- | --- |
| `check()` | `ROLE_ACCESS_DOCTRINE_CACHE_DELETE` | none |
| `clear()` | same | `CachePurgeRequestEvent`, then the Symfony cache pools are cleared |
| `clearAssets()` | same | `CachePurgeAssetsRequestEvent` (document thumbnails) |

There is no input nor transaction: a cache clear cannot be rolled back. `clear()` returns the dispatched
`CachePurgeRequestEvent`, whose `getMessages()` and `getErrors()` hold what each purge subscriber (OPcache, node-source
URLs, reverse proxies, Cloudflare, your own) reported. Both writing methods refuse a read-only actor and write a
history entry. The back-office cache pages and `POST /api/admin/cache/clear` use `CacheManager`.

### Shared caches in a transaction {#transaction-caches}

Inside `TransactionRunner::run()`, once changes are flushed, a shared cache may hold values older than what the
connection reads, and must not store values that could be rolled back.
`RZ\Roadiz\CoreBundle\Cache\TransactionAwareCachePool` wraps a pool for this: until the run ends
(`DeferredEffects::hasUncommittedWrites()`), every item is a miss and saving does nothing; deletions still reach the
pool. Node offspring, node-source URLs and paths, redirections and the Doctrine result cache go through it, and realm
decisions follow the same rule.

The service of this name wraps `cache.app`. Inject it in your services caching data that voters or application services
read:

```yaml
# config/services.yaml
services:
    App\Calendar\CachedVenueResolver:
        arguments:
            $cache: '@RZ\Roadiz\CoreBundle\Cache\TransactionAwareCachePool'
```

Clear your own caches with `DeferredEffects::afterCommit()`. The HTTP cache purges of API Platform
(`CompactTagPurger`) also leave after the commit, never on rollback; a purge that fails is logged and does not fail the
request. Pass `httpPurge: true` to `afterCommit()` or `defer()` for your own HTTP cache purges: they leave once every
local cache is cleared, so that no response computed from a former local cache is stored again. When the outcome of the
commit is unknown (connection lost during the `COMMIT`), caches are cleared and purged, and the other effects of
`defer()` are dropped.

## Back-office forms {#back-office-forms}

The back-office binds these forms to the input objects, through their `data_class` option:

| Form | Bound to | Default `data_class` |
| --- | --- | --- |
| `RZ\Roadiz\CoreBundle\Form\SettingType` | `SettingInput` | `Setting` (unchanged) |
| `RZ\Roadiz\RozierBundle\Form\SettingGroupType` | `SettingGroupInput` | `SettingGroup` (unchanged) |
| `RZ\Roadiz\RozierBundle\Form\TranslationType` | `TranslationInput` | `Translation` (unchanged) |
| `RZ\Roadiz\RozierBundle\Form\RedirectionType` | `RedirectionInput` | `Redirection` (unchanged) |
| `RZ\Roadiz\CoreBundle\Form\WebhookType` | `WebhookInput` | **`WebhookInput`** (was the `Webhook` entity) |
| `RZ\Roadiz\CoreBundle\Form\RealmType` | `RealmInput` | **`RealmInput`** (was the `Realm` entity) |
| `RZ\Roadiz\RozierBundle\Form\NodeTypeDecoratorType` | `NodeTypeDecoratorInput` | **`NodeTypeDecoratorInput`** (was the `NodeTypeDecorator` entity) |

Form extensions mapping entity properties that the input does not have are no longer saved by the back-office. With a
`SettingInput`, the `value` field of a document setting is an unmapped file field, plus an unmapped `removeDocument`
checkbox when a document is set. `RealmType` no longer holds uniqueness constraints: `RealmManager` checks them.

```php
$input = WebhookInput::fromWebhook($webhook);
$form = $this->createForm(WebhookType::class, $input, [
    'allow_secret_removal' => null !== $webhook->getSecret(),
]);
$form->handleRequest($request);
if ($form->isSubmitted() && $form->isValid()) {
    $webhookManager->update($actor, $webhook, $input);
}
```

## Back-office controllers {#back-office-controllers}

The back-office controllers now delegate to these services. For projects that redefine them with explicit arguments:

- `SettingController` takes `SettingManager`, `DocumentUploader` and `TransactionRunner`, no longer
  `EventDispatcherInterface` nor `LogTrail`, and its `resetSettingsCache()` method is removed;
- `SettingGroupController` takes `SettingManager` as its first argument;
- `SettingUtilsController` takes `SettingManager` instead of `SerializerInterface` and `SettingsImporter`;
- `TranslationController` takes `TranslationManager` instead of `HandlerFactoryInterface`, and no longer
  `EventDispatcherInterface` nor `LogTrail`;
- `WebhookController` takes `WebhookManager` instead of `WebhookDispatcher`;
- `RedirectionController` takes `RedirectionManager` as its first argument;
- `RealmController` takes `RealmManager` as its first argument; it is now final, and extends `AbstractAdminController`
  instead of `AbstractAdminWithBulkController` (no `FormFactoryInterface`);
- `NodeTypeDecoratorController` takes `NodeTypeDecoratorManager` as its second argument;
- `TranslationsCreationCommand`, `TranslationsEnableCommand`, `TranslationsDisableCommand` and
  `TranslationsDeleteCommand` take `TranslationManager` as their second argument;
- `SettingsImporter` takes `SettingManager` only.

The add and edit pages of redirections, setting groups and webhooks always use their own form type: a `_type` route
default no longer replaces it.

Template overrides: `translations/delete.html.twig` gets a `warnings` variable (contents deleted with the translation),
`realms/delete.html.twig` too (nodes leaving the realm), and `translations/list.html.twig` only shows the *make default*
button on available translations.

`AbstractAdminWithBulkController` has a new `publishBulkConfirmMessage()` hook: override it to only show the
confirmation of each bulk-altered item when a service already logs the change.
