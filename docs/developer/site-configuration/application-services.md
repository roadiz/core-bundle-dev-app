---
title: Site configuration services
---

# Site configuration services

Since Roadiz 2.8, Core services change settings, translations, webhooks and redirections, and clear caches, on behalf of an explicit
actor, whatever the current security token. The back-office and the `translations:*` commands use them: use them in
your own controllers, commands and message handlers instead of flushing entities and dispatching events by hand.

| Service | Namespace | Purpose |
| --- | --- | --- |
| [`SettingManager`](#settings) | `RZ\Roadiz\CoreBundle\Setting` | Create, edit and delete settings and setting groups; import and export settings |
| [`TranslationManager`](#translations) | `RZ\Roadiz\CoreBundle\Translation` | Create, edit, make default and delete translations |
| [`WebhookManager`](#webhooks) | `RZ\Roadiz\CoreBundle\Webhook` | Create, edit, delete and manually trigger webhooks |
| [`RedirectionManager`](#redirections) | `RZ\Roadiz\CoreBundle\Redirection` | Create, edit and delete redirections |
| [`CacheManager`](#caches) | `RZ\Roadiz\CoreBundle\Cache` | Clear the application caches and the document thumbnails |

## Common contract {#contract}

These services follow the same contract as the
[document and folder services](../documents-system/application-services.md#contract):

- **`RZ\Roadiz\CoreBundle\Security\Actor`** is who performs the operation: `Actor::fromToken($token)` for a security
  token, `Actor::system()` for console commands and imports (never voted on). Build it per request or message, never
  keep it in a service property.
- **`check…()`** has no side effect. It votes the actor first (`AccessDeniedException`), then returns a
  `RZ\Roadiz\CoreBundle\Effect\CheckResult` with validation `violations`, planned `changes` by property path
  (`settings/{id}/value`, `translations/new/locale`…) and non-blocking `warnings`.
- **The writing method** refuses a read-only actor (`ReadOnlyActorException`, 403), runs the same checks
  (`Symfony\Component\Validator\Exception\ValidationFailedException` on violations), then writes in one
  `TransactionRunner::run()`. It dispatches the events inside the transaction and writes a history entry.
- **Inputs**: each service reads the new values from an input object (`SettingInput`, `TranslationInput`,
  `WebhookInput`, `RedirectionInput`), validated on a detached copy of the entity. `…Input::from…()` builds the
  current values. An update without any change writes nothing and dispatches nothing.
- **Uniqueness**: a uniqueness violation found only on the edited entity itself is ignored, so that a change of case
  or accents accepted by the database collation is not refused.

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

`SettingVoter` grants these attributes with `ROLE_ACCESS_SETTINGS`, hidden settings included.

### Setting values {#setting-values}

`SettingInput` holds the name, description, visibility, type, group, default values and raw value of a setting.

- **Name**: normalized as `Setting::setName()` does (lowercase ASCII, other characters replaced by `_`), and unique.
- **Type**: one of `Setting::$availableTypes`.
- **Value**: a new value, or the value of a setting whose type changes, must match the type: email, integer, decimal,
  date-time (ATOM), JSON, YAML, one of the default values of an enumeration, or the id of an existing document.
  Stored values that predate these rules are kept as long as they are not changed.
- **Reading values**: values are readable by every user granted `ROLE_ACCESS_SETTINGS`, and never written to the history.
- **Caches**: once the change is committed, `SettingSubscriber` reloads the settings bag, clears the Doctrine result
  cache and dispatches a `CachePurgeRequestEvent`, for every setting event, yours included.

```php
use RZ\Roadiz\CoreBundle\Setting\SettingInput;

$input = SettingInput::fromSetting($setting);
$input->value = 'contact@example.com';
if ($settingManager->checkUpdate($actor, $setting, $input)->isValid()) {
    $settingManager->update($actor, $setting, $input);
}
```

### Document settings {#document-settings}

A document setting stores a document id. `SettingManager` checks that the document exists and votes
`DocumentVoter::ATTACH` on it; it does not upload files. Upload the file with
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

- `WebhookInput::fromWebhook()` leaves `secret` to `null`; a check result only tells whether a secret is set.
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
saved right away, and the webhook message is sent once the transaction is committed. Automatic webhooks are still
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
| `checkRemoval()`, `remove()` | `Redirection` | `DELETE` | `PostDeletedRedirectionEvent` after the flush |

`RedirectionInput` holds the query, the target (`redirectUri` or `redirectNodeSource`) and the type, `301` or `302`.
The query is unique.

- **Redirections to a node-source**: `NodeVoter::EDIT_BASE_CONTENT` on the target node-source is enough on its own, as
  its URL is base content. Otherwise the actor needs the `RedirectionVoter` attribute **and** `NodeVoter::READ` on the
  target node-source.
- **Deletion**: `PostDeletedRedirectionEvent` is dispatched after the flush: the redirection no longer has an id.

```php
use RZ\Roadiz\CoreBundle\Redirection\RedirectionInput;

$input = new RedirectionInput(query: '/old-page', redirectNodeSource: $nodeSource, type: 301);
if ($redirectionManager->checkCreate($actor, $input)->isValid()) {
    $redirectionManager->create($actor, $input);
}
```

Both the redirections page and the node SEO page use `RedirectionManager`.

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

## Back-office forms {#back-office-forms}

The back-office binds these forms to the input objects, through their `data_class` option:

| Form | Bound to | Default `data_class` |
| --- | --- | --- |
| `RZ\Roadiz\CoreBundle\Form\SettingType` | `SettingInput` | `Setting` (unchanged) |
| `RZ\Roadiz\RozierBundle\Form\SettingGroupType` | `SettingGroupInput` | `SettingGroup` (unchanged) |
| `RZ\Roadiz\RozierBundle\Form\TranslationType` | `TranslationInput` | `Translation` (unchanged) |
| `RZ\Roadiz\RozierBundle\Form\RedirectionType` | `RedirectionInput` | `Redirection` (unchanged) |
| `RZ\Roadiz\CoreBundle\Form\WebhookType` | `WebhookInput` | **`WebhookInput`** (was the `Webhook` entity) |

Form extensions mapping entity properties that the input does not have are no longer saved by the back-office. With a
`SettingInput`, the `value` field of a document setting is an unmapped file field, plus an unmapped `removeDocument`
checkbox when a document is set.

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
- `TranslationsCreationCommand`, `TranslationsEnableCommand`, `TranslationsDisableCommand` and
  `TranslationsDeleteCommand` take `TranslationManager` as their second argument;
- `SettingsImporter` takes `SettingManager` only.

The add and edit pages of redirections, setting groups and webhooks always use their own form type: a `_type` route
default no longer replaces it.

Template overrides: `translations/delete.html.twig` gets a `warnings` variable (contents deleted with the translation),
and `translations/list.html.twig` only shows the *make default* button on available translations.

`AbstractAdminWithBulkController` has a new `publishBulkConfirmMessage()` hook: override it to only show the
confirmation of each bulk-altered item when a service already logs the change.
