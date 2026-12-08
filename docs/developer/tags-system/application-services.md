---
title: Tag services
---

# Tag services

Since Roadiz 2.8, Core services change tags on behalf of an explicit actor, whatever the current security token. The
back-office uses them: use them in your own controllers, commands and message handlers instead of calling the tag
factory or the tag handler, flushing and dispatching events by hand.

| Service | Namespace | Purpose |
| --- | --- | --- |
| [`TagManager`](#managing-tags) | `RZ\Roadiz\CoreBundle\Tag` | Create, edit, translate, move and delete tags, find or create them from a path |
| [`TagTranslationVersionReverter`](#restoring-a-translation-version) | `RZ\Roadiz\CoreBundle\Tag` | Preview and restore a translation version |

## Common contract {#contract}

These services follow the same contract as the
[document and folder services](../documents-system/application-services.md#contract):

- **`RZ\Roadiz\CoreBundle\Security\Actor`** is who performs the operation: `Actor::fromToken($token)` for a security
  token, `Actor::system()` for console commands and imports (never voted on). An `Actor` controller argument is
  resolved from the request token. Build it per request or message, never keep it in a service property.
- **`check…()`** has no side effect. It votes the actor first (`AccessDeniedException`), then returns a
  `RZ\Roadiz\CoreBundle\Effect\CheckResult` with validation `violations`, planned `changes` by property path
  (`tags/{id}/tagName`, `tags/new/{tagName}`…) and non-blocking `warnings`.
- **The writing method** refuses a read-only actor (`ReadOnlyActorException`, 403), runs the same checks
  (`Symfony\Component\Validator\Exception\ValidationFailedException` on violations), then writes in one
  `TransactionRunner::run()`. It dispatches the events inside the transaction and writes a history entry.

## Managing tags {#managing-tags}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `TagInput`, `?Tag $parent` | `TagVoter::CREATE` on the parent (`ROLE_ACCESS_TAGS` at the root) | `TagCreatedEvent` after the flush |
| `checkCreateMany()`, `createMany()` | `list<string> $names`, `?Tag $parent` | As `create()` | `TagCreatedEvent` for each tag |
| `checkUpdate()`, `update()` | `Tag`, `TagInput` | `EDIT` | `TagUpdatedEvent` after the flush |
| `checkTranslation()`, `updateTranslation()` | `Tag`, `TranslationInterface`, `TagTranslationInput` | `EDIT`, and `DocumentVoter::ATTACH` on each added document | `TagUpdatedEvent` after the flush |
| `checkMove()`, `move()` | `Tag`, `LeafMoveInput` | `EDIT` on the tag, `CREATE` on the new parent (`ROLE_ACCESS_TAGS` at the root) | `TagUpdatedEvent` after the flush |
| `checkDelete()`, `delete()` | `Tag` | `DELETE` on the tag and on each descendant | `TagDeletedEvent` before the flush |
| `checkFindOrCreateByPath()`, `findOrCreateByPath()` | `string $path` (`parent/child`) | None to find; as `create()` for the missing tags | As `create()` |

All events are dispatched inside the transaction.

### Creating tags {#creating-tags}

`TagInput` holds the editable settings of a tag: tag name, visibility, lock, color and children order.
`TagInput::fromTag()` builds the current values.

- **Validation**: the tag name is stored as a slug, which must not be blank and must be unique.
- **Position**: a new tag is placed after the last child of its parent.
- **Translation**: a new tag gets a translation in the default translation, named after the given tag name.
- **`createMany()`** creates one tag per name, in the given order, or none: a blank list, a name already used or two
  names with the same slug are violations.

```php
use RZ\Roadiz\CoreBundle\Tag\TagInput;

$input = new TagInput('Events');
if ($tagManager->checkCreate($actor, $input, $parentTag)->isValid()) {
    $tag = $tagManager->create($actor, $input, $parentTag);
}

$tags = $tagManager->createMany($actor, ['Concert', 'Exhibition'], $tag);
```

### Translating a tag {#translating-a-tag}

`TagTranslationInput` holds the translated `name`, `description` and the ordered `documents` of a tag translation.
`TagTranslationInput::fromTranslation()` builds the current values.

- **Missing translation**: `updateTranslation()` creates it. Opening the back-office translation page no longer creates
  it.
- **Tag name**: in the default translation, the tag name follows the translated name, unless the tag is locked or the
  new tag name is already used.
- **Documents**: documents already linked to the translation are kept without any vote; each added document is voted
  `DocumentVoter::ATTACH`. The list order becomes the document positions.

```php
use RZ\Roadiz\CoreBundle\Tag\TagTranslationInput;

$tagTranslation = $tagTranslationRepository->findOneByTagAndTranslation($tag, $translation);
$input = null !== $tagTranslation
    ? TagTranslationInput::fromTranslation($tagTranslation)
    : new TagTranslationInput($tag->getTagName());
$input->name = 'Concerts';
$input->documents = [...$input->documents, $poster];

$tagManager->updateTranslation($actor, $tag, $translation, $input);
```

### Moving a tag {#moving-a-tag}

`RZ\Roadiz\CoreBundle\Model\LeafMoveInput` describes where to move a tree item (tag, folder or node): the new parent
(null for the root), and a `position`, or an `after` / `before` sibling, which must be another child of the new parent.

- **Validation**: moving a tag under itself or one of its descendants is a violation, and so is a parent or sibling
  that is not a tag.
- **Positions**: the siblings of the moved tag are renumbered.

```php
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;

$input = new LeafMoveInput(parent: $newParent, after: $previousSibling);
if ($tagManager->checkMove($actor, $tag, $input)->isValid()) {
    $tagManager->move($actor, $tag, $input);
}
```

### Deleting a tag {#deleting-a-tag}

- **Descendants**: they are deleted with the tag, with their translations. A descendant the actor may not delete, such
  as a locked tag, is a violation: the back-office used to delete it.
- **Nodes**: tagged nodes are kept, without the deleted tags. `checkDelete()` warns how many nodes lose them.
- **Events**: `TagDeletedEvent` once for the deleted tag, before the flush while it still has its id. The back-office
  bulk deletion dispatches it too: it skips locked tags and tags with a descendant that cannot be deleted.

### Creating tags from a path {#creating-tags-from-a-path}

`findOrCreateByPath()` returns the tag named after the last segment of a `parent/child` path, and creates the missing
ones.

- **Finding**: each segment is looked up by its tag name or translated name, wherever it is in the tree. The deepest
  existing segment is returned without any vote, even for a read-only actor. A path without any segment returns null.
- **Creating**: the segments after the deepest existing one are created as `create()` does, each one under the
  previous, voting `TagVoter::CREATE` on that deepest existing tag (`ROLE_ACCESS_TAGS` at the root). One
  `TagCreatedEvent` is dispatched for each created tag.
- **Validation**: empty segments (`a//b`) are ignored; a segment with a blank slug (`!!!`) or two segments with the
  same slug are violations, and nothing is created. `checkFindOrCreateByPath()` lists the tags it would create.

```php
if ($tagManager->checkFindOrCreateByPath($actor, 'Events/Concerts')->isValid()) {
    $tag = $tagManager->findOrCreateByPath($actor, 'Events/Concerts');
}
```

The back-office Ajax tag creation answers 422 for an invalid path. The bulk tagging of node lists checks every path
before creating any tag, and tags nothing when one is invalid; users without `ROLE_ACCESS_TAGS` can still only link
existing tags.

## Restoring a translation version {#restoring-a-translation-version}

```php
TagTranslationVersionReverter::versionInput(Actor $actor, TagTranslation $tagTranslation, int $version): ?TagTranslationInput
TagTranslationVersionReverter::check(Actor $actor, TagTranslation $tagTranslation, int $version): CheckResult
TagTranslationVersionReverter::revert(Actor $actor, TagTranslation $tagTranslation, int $version): TagTranslation
```

The actor needs `ROLE_ACCESS_VERSIONS`, then what `TagManager::updateTranslation()` votes. `versionInput()` reads the
versioned values without touching the translation (null for an unknown version), `revert()` saves them through
`TagManager`, which creates a new version. Only the name and description are versioned: documents are kept.

## Back-office forms {#back-office-forms}

`RZ\Roadiz\RozierBundle\Form\TagTranslationType` binds a `TagTranslationInput` instead of a `TagTranslation`. Its
`tagTranslationDocuments` field keeps its name and holds a list of documents (`DocumentCollectionType`), and its name
constraints moved to `TagManager`. Form extensions mapping `TagTranslation` properties, and code passing a
`TagTranslation` to this form, must be updated.

```php
$input = TagTranslationInput::fromTranslation($tagTranslation);
$form = $this->createForm(TagTranslationType::class, $input, [
    'tagName' => $tag->getTagName(),
]);
$form->handleRequest($request);
if ($form->isSubmitted() && $form->isValid()) {
    $tagManager->updateTranslation($actor, $tag, $translation, $input);
}
```

`TagType` is bound to a `TagInput` by the back-office through its `data_class` option.

## Back-office controllers {#back-office-controllers}

The back-office tag controllers now delegate to these services. For projects that redefine them with explicit
arguments, or reuse their traits:

- `TagController` no longer takes `HandlerFactoryInterface`, `EventDispatcherInterface` nor `LogTrail`, no longer uses
  `VersionedControllerTrait` nor implements `ResetInterface`: `getDoctrine()`, `createNamedFormBuilder()`,
  `onPostUpdate()`, `getPostUpdateRedirection()` and `tagNameExists()` are removed, and `tags/add.html.twig` no longer
  gets a `tag` variable;
- `TagMultiCreationController` no longer takes `TagFactory`, `EventDispatcherInterface` nor `LogTrail`;
- `AjaxTagsController` no longer takes `HandlerFactoryInterface`;
- `NodeBulkActionTrait::handleTagNodesForm()` and `tagNodes()` take a `TagManager` argument, before the `Actor`: add it
  to the arguments of the action that handles the form.
