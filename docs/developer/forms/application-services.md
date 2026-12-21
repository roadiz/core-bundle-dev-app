---
title: Custom form and attribute services
---

# Custom form and attribute services

Since Roadiz 2.8, Core services change custom forms, their fields and answers, attributes and attribute groups on
behalf of an explicit actor, whatever the current security token. The back-office uses them: use them in your own
controllers, commands and message handlers instead of flushing entities by hand.

| Service | Namespace | Purpose |
| --- | --- | --- |
| [`CustomFormManager`](#custom-forms) | `RZ\Roadiz\CoreBundle\CustomForm` | Create, edit, duplicate and delete custom forms; configure their CRM webhook; create, edit, order and delete their fields; process, delete and export their answers |
| [`AttributeManager`](#attributes) | `RZ\Roadiz\CoreBundle\Attribute` | Create, edit and delete attributes and attribute groups; import and export attributes |

The attribute values of a node are managed by `RZ\Roadiz\CoreBundle\Node\NodeAttributeManager`.

## Common contract {#contract}

These services follow the same contract as the
[document and folder services](../documents-system/application-services.md#contract):

- **`RZ\Roadiz\CoreBundle\Security\Actor`** is who performs the operation: `Actor::fromToken($token)` for a security
  token, `Actor::system()` for console commands and imports (never voted on). An `Actor` controller argument is
  resolved from the request token. Build it per request or message, never keep it in a service property.
- **`check…()`** has no side effect. It votes the actor first (`AccessDeniedException`), then returns a
  `RZ\Roadiz\CoreBundle\Effect\CheckResult` with validation `violations`, planned `changes` by property path
  (`custom_forms/{id}/displayName`, `custom_form_fields/new/name`, `attributes/{id}/translations/fr/label`…) and
  non-blocking `warnings`.
- **The writing method** refuses a read-only actor (`ReadOnlyActorException`, 403), runs the same checks
  (`Symfony\Component\Validator\Exception\ValidationFailedException` on violations), then writes in one
  `TransactionRunner::run()` and logs the change. Files and messages are handled after the commit.
- **No events**: neither service dispatches an event.
- **Inputs**: each service reads the new values from an input object, validated on a detached copy of the entity.
  `…Input::from…()` builds the current values. An update without any change writes nothing.
- **Uniqueness**: a uniqueness violation found only on the edited entity itself is ignored, so that a change of case
  or accents accepted by the database collation is not refused.

From a controller, with the actor resolved from the request:

```php
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormInput;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Security\Actor;

public function closeAction(CustomForm $customForm, Actor $actor, CustomFormManager $customFormManager): Response
{
    $input = CustomFormInput::fromCustomForm($customForm);
    $input->open = false;

    $check = $customFormManager->checkUpdate($actor, $customForm, $input);
    if (!$check->isValid()) {
        return $this->json($check->violations, Response::HTTP_UNPROCESSABLE_ENTITY);
    }
    $customFormManager->update($actor, $customForm, $input);

    return $this->json($check->changes);
}
```

From a console command, as the system actor:

```php
use RZ\Roadiz\CoreBundle\Attribute\AttributeInput;
use RZ\Roadiz\CoreBundle\Attribute\AttributeTranslationInput;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;

$input = new AttributeInput(code: 'color', type: AttributeInterface::ENUM_T);
$input->translations = [new AttributeTranslationInput($translation, 'Color', ['red', 'green'])];
$attribute = $attributeManager->create(Actor::system(), $input);
```

## Custom forms {#custom-forms}

| Methods | Input | Votes |
| --- | --- | --- |
| `checkCreate()`, `create()` | `CustomFormInput` | `CustomFormVoter::CREATE` on the new custom form, `EDIT_RETENTION` when a retention time is set |
| `checkUpdate()`, `update()` | `CustomForm`, `CustomFormInput` | `EDIT`, `EDIT_RETENTION` when the retention time changes |
| `checkDuplicate()`, `duplicate()` | `CustomForm` | `DUPLICATE` on the source, `CREATE` on the copy |
| `checkDelete()`, `delete()` | `CustomForm` | `DELETE`, and `CustomFormAnswerVoter::DELETE_ANSWERS` when it has answers |
| `checkUpdateWebhook()`, `updateWebhook()` | `CustomForm`, `CustomFormWebhookInput` | `EDIT_WEBHOOK` |

`CustomFormVoter` grants these attributes with `ROLE_ACCESS_CUSTOMFORMS`, except `EDIT_WEBHOOK`
(`ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS`) and `EDIT_RETENTION` (`ROLE_ACCESS_CUSTOMFORMS_RETENTION`);
`DELETE_ANSWERS` requires `ROLE_ACCESS_CUSTOMFORMS_DELETE`.

- **`CustomFormInput`** holds the display name, description, notification emails (separated by commas, each one
  validated), retention time, `open` flag, close date and color (hexadecimal). On edition, only changed values are
  validated: a value stored before its constraint existed never blocks other edits.
- **Technical name**: derived from the display name on creation, then fixed, as answers, exports and integrations refer
  to it. `update()` keeps it; call `CustomForm::setName()` to rename it on purpose. It is unique.
- **Retention time**: a `RZ\Roadiz\CoreBundle\CustomForm\CustomFormRetentionTime` case (`P7D`, `P14D`, `P1M`, `P3M`,
  `P6M`, `P1Y`, `P2Y`), or `null` to keep answers forever. See [Personal data](#personal-data).
- **Duplication**: the copy gets the fields, the retention time and the webhook of the source, not its answers. Its
  name and display name get a unique suffix. An enabled webhook is a warning. The copy is not validated, so that a
  custom form saved before its constraints existed can still be duplicated.
- **Deletion**: the fields, the answers and their private attachments are deleted with the custom form, and nodes lose
  it. The check warns how many answers, attachments and nodes. Attachment files are removed after the commit.

### CRM webhook {#webhook}

`CustomFormWebhookInput` holds the `enabled` flag, the `provider`, the `fieldMapping` (provider field by custom form
field name) and the `extraConfig` of the provider, which may hold credentials (a `#[\SensitiveParameter]`).

- An unknown provider, an enabled webhook without provider, and a missing required configuration key of the provider
  are violations.
- A mapping of a field the custom form does not have is a violation, unless it is already stored: the mapping of a
  removed or renamed field is dropped on save. Provider field names hold letters, digits, dots, hyphens and
  underscores, at most 255 characters.
- `givenKeys` lists the `extraConfig` keys the user gives, rather than those read from the stored configuration: the
  check result always reports them as `{from: null, to: null}` changes, equal to the stored value or not.

The webhook message itself is sent when an answer is submitted: see [Answers](#answers) and
[custom forms webhooks](../../extensions/webhook-system.md).

## Fields {#fields}

| Methods | Input | Votes |
| --- | --- | --- |
| `checkCreateField()`, `createField()` | `CustomForm`, `CustomFormFieldInput` | `CustomFormVoter::EDIT` on the custom form, `CREATE` on the field |
| `checkUpdateField()`, `updateField()` | `CustomFormField`, `CustomFormFieldInput` | `EDIT` on the field |
| `checkMoveField()`, `moveField()` | `CustomFormField`, `PositionPlacement`, optional group name | `EDIT` on the custom form |
| `checkDeleteField()`, `deleteField()` | `CustomFormField` | `DELETE` on the field (`ROLE_ACCESS_CUSTOMFORMS_DELETE`) |

`CustomFormVoter` also votes a field on its custom form: `READ` on a field needs `READ` on its custom form, `CREATE` and
`EDIT` need `EDIT` on it. A voter restricting a custom form thus restricts the edition of its fields too. `DELETE` on a
field only needs `ROLE_ACCESS_CUSTOMFORMS_DELETE`.

- **`CustomFormFieldInput`** holds the label, description, placeholder, type (one of
  `CustomFormField::$availableTypes`), `required` and `expanded` flags, default values, group name, autocomplete and an
  optional explicit `name`.
- **Name**: without an explicit name, it is derived from the label on creation, with a numeric suffix when the custom
  form already has it (`email`, then `email2`), and kept on edition. An explicit name must be unused in the custom form.
- **Label**: two fields of a custom form never share a label, as answers are exported by label.
- **Validation**: on edition, only changed values are validated, as for custom forms: a value stored before its constraint existed (a
  type no longer offered, a label shared by two fields) never blocks other edits.
- **Type**: changing the type of a field that has answer values is a warning; the values are kept.
- **Deletion**: the answer values of the field and their private attachments are deleted with it; the check warns how
  many. Its webhook field mapping is removed, so that a field later created with the same name does not inherit it.
- **Ordering**: `RZ\Roadiz\CoreBundle\Model\PositionPlacement::first()`, `last()`, `before($field)` or
  `after($field)`. The reference must be another field of the same custom form; positions are renumbered from 1.
  A group name moves the field to that group, an empty one out of any group, and `null` (the default) keeps its group.

```php
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;

$customFormManager->moveField($actor, $field, PositionPlacement::after($otherField));
$customFormManager->moveField($actor, $field, PositionPlacement::first(), 'Contact details');
```

## Answers {#answers}

| Methods | Input | Votes |
| --- | --- | --- |
| `checkProcessAnswer()`, `processAnswer()`, `unprocessAnswer()` | `CustomFormAnswer` | `CustomFormAnswerVoter::PROCESS` (`ROLE_ACCESS_CUSTOMFORMS`) |
| `checkDeleteAnswer()`, `deleteAnswer()` | `CustomFormAnswer` | `CustomFormAnswerVoter::DELETE` (`ROLE_ACCESS_CUSTOMFORMS_DELETE`) |
| `exportAnswers()` | `CustomForm` | `CustomFormAnswerVoter::EXPORT_ANSWERS` (`ROLE_ACCESS_CUSTOMFORMS`) |

- **Processing**: `processAnswer()` marks the answer as handled: `processedAt` is now and `processedBy` the user
  identifier of the actor (`system` for the system actor). `unprocessAnswer()` clears both. Both are idempotent:
  processing an answer that already is keeps its first date and user, and logs nothing. The change is one conditional
  `UPDATE`, so of concurrent calls only one writes and logs. `checkProcessAnswer($actor, $answer, false)` checks the
  unprocessing.
- **Retention of `processedBy`**: only a local account is named (`system` for the console, `null` for a user without
  local account, such as an OpenID account), and only while the account exists. It follows a renamed user, and becomes
  `null` when the user is deleted (back office, API or console alike): the answer stays processed, by an unknown user.
- **Deletion**: the values and private attachments of the answer are deleted with it, files after the commit.
- **Export**: `exportAnswers()` returns the column headers (`ip`, `submitted.date`, then one column per field, then
  `locale` once the custom form is translated) and the rows, latest answer first, read one by one while iterated. It
  logs the number of exported answers. A field column is its label, with a ` (field)` suffix when the label is
  `ip`, `submitted.date` or `locale`, or is already used by a previous field: no value is overwritten. A documents
  field holds one back-office download URL per attachment, or its document identifier when the `documentsDownloadPage`
  route is not installed (without RoadizRozierBundle).

```php
[$headers, $rows] = $customFormManager->exportAnswers($actor, $customForm);
foreach ($rows as $row) {
    // one array per answer, keyed by header
}
```

**Submitted answers** are not created by this service but by the public form or API (`CustomFormHelper`).
`CustomFormAnswerSubmittedEvent` is dispatched once the answer is flushed, so that listeners get its id.
`CustomFormWebhookSubscriber` defers the webhook message with `DeferredEffects`: it is sent after the commit, never for
a rolled-back answer. Code dispatching this event itself must flush the answer first.

## Personal data {#personal-data}

Custom form answers hold personal data. The services keep it out of their side channels:

- **Logs and check results** of answers hold answer identifiers and counts only, never values, IP addresses nor
  emails. An export is logged with the custom form name and the number of answers.
- **Webhook configuration** values are never logged nor part of a check result.
- **Attachments** are private documents, deleted with their answer, field or custom form.

**Retention**: `custom-form-answer:prune` deletes, for each custom form with a retention time, the answers submitted
before now minus that time, with their values and their attachments not used elsewhere (a document also used by a
node-source or another answer is kept). Each custom form is purged in one transaction, files removed after the commit;
only counts are logged. The command runs every day at 3:00 through Symfony Scheduler, as long as your workers consume
the scheduler transport. Run it by hand with `--dry-run` to only count what would be deleted.

## Attributes {#attributes}

| Methods | Input | Votes |
| --- | --- | --- |
| `checkCreate()`, `create()` | `AttributeInput` | `AttributeVoter::CREATE` on the new attribute, `READ` on its group, `DocumentVoter::ATTACH` on each document |
| `checkUpdate()`, `update()` | `Attribute`, `AttributeInput` | `EDIT`, `READ` on a new group, `DocumentVoter::ATTACH` on each added document |
| `checkDelete()`, `delete()` | `Attribute` | `DELETE` (`ROLE_ACCESS_ATTRIBUTES_DELETE`) |
| `checkCreateGroup()`, `createGroup()` | `AttributeGroupInput` | `CREATE` on the new group |
| `checkUpdateGroup()`, `updateGroup()` | `AttributeGroup`, `AttributeGroupInput` | `EDIT` |
| `checkDeleteGroup()`, `deleteGroup()` | `AttributeGroup` | `DELETE` |
| `checkImport()`, `import()` | `string $json` | `ROLE_ACCESS_ATTRIBUTES`, then as the methods above for each attribute and group |
| `export()` | None | `ROLE_ACCESS_ATTRIBUTES` |

`AttributeVoter` grants these attributes with `ROLE_ACCESS_ATTRIBUTES`, except `DELETE` on an attribute.

- **`AttributeInput`** holds the code, group, color, type (one of `AttributeInput::TYPES`), `searchable` flag,
  weight, default realm, translations (`AttributeTranslationInput`: translation, label, options) and documents, in
  their order.
- **`AttributeGroupInput`** holds the canonical name and the translated names (`AttributeGroupTranslationInput`).
- **Translations**: one entry per translation (a second one is a violation). Existing translations are updated in
  place, missing ones are removed.
- **Documents**: documents already linked are kept without any vote; the list is replaced, in its order, when it
  changes.
- **Uniqueness**: the code, the group canonical name, and a translated group name in its translation (compared as the
  database collation does, case and accents ignored).
- **Type**: changing the type of an attribute that has node values is a warning; the values are kept as entered.
- **Deletion**: deleting an attribute deletes its node values (the check warns how many, on how many nodes); deleting a
  group keeps its attributes, without group (the check warns how many).
- **Search index**: with the Solr bundle, the nodes holding a value of an attribute are reindexed once the change is
  committed, when the attribute is deleted or its code, type or `searchable` flag changes (whatever saves it).

```php
use RZ\Roadiz\CoreBundle\Attribute\AttributeInput;

$input = AttributeInput::fromAttribute($attribute);
$input->documents = [...$input->documents, $document];
if ($attributeManager->checkUpdate($actor, $attribute, $input)->isValid()) {
    $attributeManager->update($actor, $attribute, $input);
}
```

### Importing and exporting attributes {#import-export}

`export()` returns every attribute with its group and translations as JSON. `import()` reads the same format, a list
of attributes:

```json
[
    {
        "code": "color",
        "type": 15,
        "color": "#ff0000",
        "weight": 0,
        "searchable": true,
        "group": {
            "canonicalName": "appearance",
            "attributeGroupTranslations": [{ "name": "Appearance", "translation": { "locale": "en" } }]
        },
        "attributeTranslations": [
            { "label": "Color", "options": ["red", "green"], "translation": { "locale": "en" } }
        ]
    }
]
```

- **Validation first**: the file structure (`code` required, `type` among `AttributeInput::TYPES`), each attribute and
  group as `create()` / `update()` would check them, duplicate codes, and duplicate translated group names in the
  file. An unknown locale is a violation. Violation paths start with the index of the attribute (`[2][code]`,
  `[2][attributeTranslations][0][translation][locale]`).
- **All or nothing**: everything is saved in one transaction, or nothing when one entry is invalid
  (`ValidationFailedException`). Each created or changed attribute and group is logged.
- **Matching**: an attribute is matched by its code, a group by its canonical name. A new one is created, an existing
  one is updated; translations in other locales and documents are kept.
- **Missing keys keep the stored value**: an absent `type`, `color`, `weight`, `searchable`, `group` or `options` keeps
  what is stored. An explicit `null` `color` or `options` clears it. A translation without label is skipped.

`RZ\Roadiz\CoreBundle\Importer\AttributeImporter` (used by `bin/console app:install`) imports as `Actor::system()`
through `AttributeManager::import()`, and throws `ValidationFailedException` on an invalid file. The back-office import
shows each violation on the file field and saves nothing until the whole file is valid.

## Back-office forms {#back-office-forms}

The back-office binds these forms to the input objects, their new default `data_class`. Field names are unchanged.

| Form | Bound to | Notes |
| --- | --- | --- |
| `RZ\Roadiz\RozierBundle\Form\CustomFormType` | `CustomFormInput` | `custom_form` option: the edited custom form (`null` at creation), on which `EDIT_RETENTION` is voted to show the retention field |
| `RZ\Roadiz\RozierBundle\Form\CustomFormWebhookType` | `CustomFormWebhookInput` | `custom_form` option: the edited custom form, no longer read from the form data (without it, the form has no field); the mapping follows its fields, the configuration fields follow the submitted provider |
| `RZ\Roadiz\RozierBundle\Form\CustomFormFieldType` | `CustomFormFieldInput` | `customForm` option: suggests its group names |
| `RZ\Roadiz\CoreBundle\Form\AttributeType` | `AttributeInput` | |
| `RZ\Roadiz\CoreBundle\Form\AttributeTranslationType` | `AttributeTranslationInput` | |
| `RZ\Roadiz\CoreBundle\Form\AttributeGroupType` | `AttributeGroupInput` | |
| `RZ\Roadiz\CoreBundle\Form\AttributeGroupTranslationType` | `AttributeGroupTranslationInput` | |

Form extensions mapping entity properties that the input does not have are no longer saved by the back-office.

```php
$input = CustomFormWebhookInput::fromCustomForm($customForm);
$form = $this->createForm(CustomFormWebhookType::class, $input, ['custom_form' => $customForm]);
$form->handleRequest($request);
if ($form->isSubmitted() && $form->isValid()) {
    $customFormManager->updateWebhook($actor, $customForm, $input);
}
```

## Back-office controllers {#back-office-controllers}

For projects that redefine these services with explicit arguments:

- `CustomFormAnswerController` and `CustomFormFieldController` take `CustomFormManager` instead of `LogTrail`;
- `CustomFormUtilsController` takes `CustomFormManager` instead of `CustomFormAnswerSerializer` and `LogTrail`;
- `AjaxCustomFormFieldsController` no longer takes `HandlerFactoryInterface` nor uses `UpdatePositionTrait`;
- `AttributeController` takes `AttributeManager` instead of `SerializerInterface` and `AttributeImporter`;
- `CustomFormController` and `AttributeGroupController` get `CustomFormManager` and `AttributeManager` from their
  service locator;
- `AttributeImporter` takes `AttributeManager` only, `CustomFormAnswerPurgeCommand` takes a `TransactionRunner`, and
  `CustomFormWebhookSubscriber` takes `DeferredEffects` instead of `ManagerRegistry`.

The add, edit and delete pages of custom forms, attributes and attribute groups no longer call the
`AbstractAdminController` event hooks (`createCreateEvent()`, `createUpdateEvent()`…).

Template overrides: `custom-forms/delete.html.twig`, `custom-form-fields/delete.html.twig`,
`attributes/delete.html.twig` and `attributes/groups/delete.html.twig` get a `warnings` variable (what is deleted or
kept with the entity).
