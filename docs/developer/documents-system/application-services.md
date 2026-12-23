---
title: Document and folder services
---

# Document and folder services

Since Roadiz 2.8, Core services change documents and folders on behalf of an explicit actor, whatever the current
security token. The back-office uses them: use them in your own controllers, commands and message handlers instead of
calling the document factory, flushing and dispatching events by hand.

| Service | Namespace | Purpose |
| --- | --- | --- |
| [`DocumentUploader`](#uploading-a-file) | `RZ\Roadiz\CoreBundle\Document` | Create a document from a file |
| [`DocumentEmbedder`](#importing-an-external-media) | `RZ\Roadiz\CoreBundle\Document` | Create documents from an embed URL or a random image |
| [`DocumentFileReplacer`](#replacing-a-document-file) | `RZ\Roadiz\CoreBundle\Document` | Replace the file of a document |
| [`DocumentUpdater`](#editing-a-document) | `RZ\Roadiz\CoreBundle\Document` | Edit metadata, limitations and translations |
| [`DocumentTranslationVersionReverter`](#restoring-a-translation-version) | `RZ\Roadiz\CoreBundle\Document` | Preview and restore a translation version |
| [`DocumentDeleter`](#deleting-documents) | `RZ\Roadiz\CoreBundle\Document` | Delete documents with their raw document |
| [`DocumentFolderLinker`](#adding-documents-to-folders) | `RZ\Roadiz\CoreBundle\Document` | Add documents to folders and remove them |
| [`FolderManager`](#managing-folders) | `RZ\Roadiz\CoreBundle\Folder` | Create, edit, translate, move and delete folders |

## Common contract {#contract}

Every Core application service follows this contract: the services of this page, the node services
(`RZ\Roadiz\CoreBundle\Node`), and those of [tags](../tags-system/application-services.md),
[custom forms and attributes](../forms/application-services.md),
[site configuration](../site-configuration/application-services.md), [users and groups](../security/user-services.md).

- **`RZ\Roadiz\CoreBundle\Security\Actor`** is who performs the operation: `Actor::fromToken($token)` for a security
  token, `Actor::system()` for console commands and imports (never voted on). An `Actor` controller argument is
  resolved from the request token. Build it per request or message, never keep it in a service property.
- **`check…()`** has no side effect. It votes the actor first (`AccessDeniedException`), then returns a
  `RZ\Roadiz\CoreBundle\Effect\CheckResult` with validation `violations`, planned `changes` by property path
  (`documents/{id}/filename`, `folders/new`…) and non-blocking `warnings` (a reused file, a document still used…).
- **The writing method** refuses a read-only actor (`ReadOnlyActorException`, 403), runs the same checks
  (`Symfony\Component\Validator\Exception\ValidationFailedException` on violations), then writes in one
  `TransactionRunner::run()`. It dispatches the events inside the transaction and writes a history entry. Messages and
  other external effects are sent after the commit.
- **Input objects**: the custom form, attribute, site configuration, user and group services read the new values from an
  input object, validated on a detached copy of the entity. `…Input::from…()` builds the current values. An update
  without any change writes nothing and dispatches nothing. A uniqueness violation found only on the edited entity
  itself is ignored, so that a change of case or accents accepted by the database collation is not refused.

```php
use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Security\Actor;

$input = DocumentUpdateInput::fromDocument($document);
$input->filename = 'new-name.jpg';

$check = $documentUpdater->check($actor, $document, $input);
if ($check->isValid()) {
    $documentUpdater->update($actor, $document, $input);
}
```

## Uploading a file {#uploading-a-file}

```php
DocumentUploader::check(Actor $actor, File $file, ?Folder $folder = null, bool $allowDuplicates = false): CheckResult
DocumentUploader::upload(Actor $actor, File $file, ?Folder $folder = null, bool $allowDuplicates = false): Document
DocumentUploader::checkImport(Actor $actor, string $url, ?Folder $folder = null): CheckResult
DocumentUploader::import(Actor $actor, string $url, ?Folder $folder = null, bool $allowDuplicates = false): Document
```

- **Votes**: `ROLE_ACCESS_DOCUMENTS`, and `FolderVoter::ATTACH` on the target folder. `DocumentVoter::CREATE`, voted on
  a new document, needs the same role: callers which authorize on an entity (API resources) vote it.
- **Validation**: a failed upload, a file extension that must never be stored, or an SVG that cannot be sanitized, is a
  violation on `file`. The same rules apply when replacing a file (`DocumentFileRules`).
- **MIME type**: detected from the file content, the type declared by the client being only a fallback. A file keeps
  `image/svg+xml` only once the factory has sanitized it.
- **Duplicates**: unless `$allowDuplicates` is true, a public document already storing the same file (same hash) is
  reused when the actor may `READ` it, and `EDIT` it when a folder is given. Otherwise a new document is created. A
  private document is never reused. `check()` warns when a document is reused.
- **Events**: `DocumentCreatedEvent` for a new document; `DocumentInFolderEvent` for a reused document added to the
  folder (no `DocumentCreatedEvent`). Both after the flush, inside the transaction.
- **Files**: the stored file is deleted if the transaction rolls back. When a document is reused, the uploaded file is
  deleted.
- **Import**: `import()` downloads the URL (`http` or `https`, public addresses only, at most the upload size limit
  and 60 seconds) with `DownloadedFile::fromUrlWithLimits()`, then uploads it as `upload()` does; violations are on `url`.
  `checkImport()` only checks the rights and the URL, without any network request.

## Importing an external media {#importing-an-external-media}

```php
DocumentEmbedder::check(Actor $actor, string $url, ?Folder $folder = null): CheckResult
DocumentEmbedder::embed(Actor $actor, string $url, ?Folder $folder = null): array // list<Document>
DocumentEmbedder::random(Actor $actor, ?Folder $folder = null): Document
```

- **Votes**: `ROLE_ACCESS_DOCUMENTS`, and `FolderVoter::ATTACH` on the target folder.
- **Validation**: `check()` resolves the media platform without any network call. A URL no platform supports is a
  violation on `url`.
- **Reuse**: a media already imported (same platform and embed id) is reused only when the actor may `READ` and `EDIT`
  it, because importing the feed again overwrites its metadata. Otherwise access is denied (403).
- **Results**: `embed()` returns a list, a podcast URL creating one document per episode.
- **Events**: as for uploads, `DocumentCreatedEvent` for new documents, `DocumentInFolderEvent` for reused documents
  added to the folder.
- **Files**: the media feed and thumbnails are downloaded inside the transaction, and stored thumbnails are deleted if
  it rolls back.

## Replacing a document file {#replacing-a-document-file}

```php
DocumentFileReplacer::check(Actor $actor, Document $document, File $file, bool $keepPrevious = false): CheckResult
DocumentFileReplacer::replace(Actor $actor, Document $document, File $file, bool $keepPrevious = false): Document
```

- **Votes**: `DocumentVoter::EDIT` and `READ`.
- **File**: the new file is stored in a new folder, so the document URL always changes. Its MIME type is detected from
  its content and its hash is recomputed: uploading the previous file again no longer reuses the replaced document.
- **`$keepPrevious`**: the previous file is copied to a new `original_…` document, which takes over the raw document
  (the back-office "Adjust" action uses it). This copy dispatches no `DocumentCreatedEvent`, which would process its raw
  document again. The previous file of a custom form attachment is never kept, as its copy would lose its link with the
  answer: `$keepPrevious` is then a violation on `keepPrevious`.
- **Events**: `DocumentFileUpdatedEvent` then `DocumentUpdatedEvent`, after the flush, inside the transaction.
- **Files**: the previous file is deleted once the change is committed; the new files are deleted on rollback (see
  [Stored files and transactions](#stored-files-and-transactions)).

## Editing a document {#editing-a-document}

```php
DocumentUpdater::check(Actor $actor, Document $document, DocumentUpdateInput $input): CheckResult
DocumentUpdater::update(Actor $actor, Document $document, DocumentUpdateInput $input): Document
DocumentUpdater::checkTranslation(Actor $actor, Document $document, TranslationInterface $translation, DocumentTranslationInput $input): CheckResult
DocumentUpdater::updateTranslation(Actor $actor, Document $document, TranslationInterface $translation, DocumentTranslationInput $input): DocumentTranslation
```

`DocumentUpdateInput::fromDocument()` and `DocumentTranslationInput::fromTranslation()` build the current values. The
actor must be granted `DocumentVoter::EDIT` or `EDIT_LIMITATIONS`, then only the changed values are voted:

| Changed value | Attributes voted on the document |
| --- | --- |
| `filename` | `EDIT`, `READ`, `RENAME` |
| `private` | `EDIT`, `READ`, `TOGGLE_PRIVATE` (requires `ROLE_ACCESS_DOCUMENTS_PRIVACY`) |
| `createdAt` | `EDIT`, `READ`, `EDIT_CREATION_DATE` |
| `copyrightValidSince`, `copyrightValidUntil` | `EDIT_LIMITATIONS` only |
| `thumbnails` (public ones: private thumbnails are kept) | `EDIT`, `READ`, and `DocumentVoter::ATTACH` on each added thumbnail |
| `folders` | Through [`DocumentFolderLinker::setFolders()`](#adding-documents-to-folders) |
| Any other field | `EDIT`, `READ` |

- **Validation**: a file name must keep its extension, end with an extension and be unique; a creation date cannot be
  later than now nor than the last update; a thumbnail cannot have thumbnails, and a document cannot be its own
  thumbnail. Renaming or changing the privacy warns that the file URL changes.
- **Translations**: `checkTranslation()` votes `EDIT` and `READ`. A `DocumentTranslation` is created on save only.
- **Events**: `DocumentUpdatedEvent` and `DocumentTranslationUpdatedEvent`, after the flush, inside the transaction.

### Back-office forms {#back-office-forms}

`RZ\Roadiz\RozierBundle\Form\DocumentEditType` binds a `DocumentUpdateInput` and requires the edited document in its
`document` option. Its file name and creation date constraints moved to `DocumentUpdater`.

```php
$input = DocumentUpdateInput::fromDocument($document);
$form = $this->createForm(DocumentEditType::class, $input, [
    'document' => $document,
    'referer' => $request->get('referer'),
    'document_platforms' => $documentPlatforms,
]);
$form->handleRequest($request);
if ($form->isSubmitted() && $form->isValid()) {
    $documentUpdater->update($actor, $document, $input);
}
```

`DocumentLimitationsType` and `DocumentTranslationType` are bound through their `data_class` option
(`DocumentUpdateInput`, `DocumentTranslationInput`), and the folder forms to `FolderInput` and `FolderTranslationInput`.

## Restoring a translation version {#restoring-a-translation-version}

```php
DocumentTranslationVersionReverter::versionInput(Actor $actor, DocumentTranslation $translation, int $version): ?DocumentTranslationInput
DocumentTranslationVersionReverter::check(Actor $actor, DocumentTranslation $translation, int $version): CheckResult
DocumentTranslationVersionReverter::revert(Actor $actor, DocumentTranslation $translation, int $version): DocumentTranslation
```

The actor needs `ROLE_ACCESS_VERSIONS`, then what `DocumentUpdater::updateTranslation()` votes. `versionInput()` reads
the versioned values without touching the translation (null for an unknown version), `revert()` saves them through
`DocumentUpdater`, which creates a new version.

## Deleting documents {#deleting-documents}

```php
DocumentDeleter::check(Actor $actor, Document $document): CheckResult
DocumentDeleter::delete(Actor $actor, Document $document): void
DocumentDeleter::checkMany(Actor $actor, array $documents): CheckResult
DocumentDeleter::deleteMany(Actor $actor, array $documents): void
```

- **Votes**: `DocumentVoter::DELETE` on each document and on its raw document, which is deleted too. Thumbnails are
  kept, without original, except those of a custom form attachment, deleted (and voted) with it unless they are
  still used, public or attached to another answer, and not among the given documents.
- **Warnings**: a document still used by a [declared reference](#declaring-entity-references) (bundles and projects
  included) or by a setting.
- **Events**: `DocumentDeletedEvent` for each deleted document, raw documents and bulk deletions included, before the
  flush while the document still has its id.
- **Files**: deleted once the deletion is committed.

## Declaring entity references {#declaring-entity-references}

An entity is **used** when another entity references it through a declared association. Declarations serve:

- unused documents: the back-office *Unused documents* list, the `documents:prune:unused` command and the `orphan`
  filter of the administration API;
- the "still used" warning when deleting documents (`DocumentDeleter`);
- the usage groups and usage counts of the administration API (`/usage`, `/usage_counts`), for any entity: see
  [Usage](../optional-bundles/api-bundle.md#usage).

Core declares node-source document fields, tag translation documents, attribute documents and custom form answer
documents, node tags, `nodes` fields, `custom-forms` fields, user chroots, webhook root nodes and redirections.

A document is **unused** (`DocumentRepository::unusedCondition()`) when:

- no declared reference uses it;
- no setting of type *documents* stores its id;
- it is not derived from another document (a thumbnail);
- raw copies (the original of a downscaled image) are never listed.

Folders do not make a document used.

When a bundle or a project links its own entities to documents, tags, nodes or to each other, it declares these
associations. Otherwise `documents:prune:unused` deletes the documents they use, and the administration API does not
show them. Implement `EntityReferenceProviderInterface`: the service is tagged automatically.

```php
use App\Entity\Event;
use App\Entity\EventDocument;
use App\Entity\Place;
use RZ\Roadiz\CoreBundle\Reference\EntityReferenceProviderInterface;

final readonly class EventReferenceProvider implements EntityReferenceProviderInterface
{
    public function getEntityReferences(): iterable
    {
        return [
            // referrer entity class => association(s): the referenced class is the association target
            EventDocument::class => 'document', // a join entity (to-one to Document)
            Event::class => ['poster', 'place'], // a to-one to Document, a to-one to Place
        ];
    }
}
```

- Declarations are pairs, never DQL. The referenced class comes from Doctrine metadata. Any association kind works:
  to-one, many-to-many, or one-to-many through a join entity (declare the join entity and its to-one).
- They are checked against Doctrine metadata when they are read: a class which is not a Doctrine entity, or a name
  which is not one of its associations, throws a `\LogicException` naming the provider.
- `EntityReferences::all()` lists every declared reference, `forTarget($class)` the references to an entity class
  (associations to a parent class or an interface included).
- `EntityReferenceQueries` builds the queries: `unusedCondition($alias, $class)` (a DQL condition: no declared
  reference uses the entity), `countReferrers($class, $ids)` (referrers by referrer class, one query per reference),
  `createReferrerQueryBuilder()`. They are not secured: callers filter what the user may read.

## Adding documents to folders {#adding-documents-to-folders}

```php
DocumentFolderLinker::checkLink(Actor $actor, array $documents, array $folders): CheckResult
DocumentFolderLinker::link(Actor $actor, array $documents, array $folders): void
DocumentFolderLinker::checkUnlink(Actor $actor, array $documents, array $folders): CheckResult
DocumentFolderLinker::unlink(Actor $actor, array $documents, array $folders): void
DocumentFolderLinker::checkSetFolders(Actor $actor, Document $document, array $folders): CheckResult
DocumentFolderLinker::setFolders(Actor $actor, Document $document, array $folders): void
```

- **Votes**: `FolderVoter::ATTACH` on each folder added or removed, `DocumentVoter::EDIT` on each document.
  `setFolders()` keeps the current folders the actor cannot `READ`.
- **Events**: `DocumentInFolderEvent` and `DocumentOutFolderEvent`, after the flush, inside the transaction, only for
  the documents actually added or removed.

## Managing folders {#managing-folders}

| Methods | Input | Votes | Events |
| --- | --- | --- | --- |
| `checkCreate()`, `create()` | `FolderInput`, `?Folder $parent` | `FolderVoter::CREATE` on the parent (`ROLE_ACCESS_DOCUMENTS` at the root) | `FolderCreatedEvent` after the flush |
| `checkUpdate()`, `update()` | `Folder`, `FolderInput` | `EDIT` | `FolderUpdatedEvent` after the flush |
| `checkTranslation()`, `updateTranslation()` | `Folder`, `TranslationInterface`, `FolderTranslationInput` | `EDIT` | `FolderUpdatedEvent` after the flush |
| `checkMove()`, `move()` | `Folder`, `LeafMoveInput` | `MOVE` on the folder, `CREATE` on the new parent (`ROLE_ACCESS_DOCUMENTS` at the root) | `FolderUpdatedEvent` after the flush |
| `checkDelete()`, `delete()` | `Folder` | `DELETE` on the folder and on each descendant | `FolderDeletedEvent` before the flush |
| `checkFindOrCreateByPath()`, `findOrCreateByPath()` | `string $path` (`parent/child`) | As `create()`, for each missing folder | As `create()` |

- **Validation**: the folder name is stored as a slug, which must not be blank and must be unique.
- **Moves**: `RZ\Roadiz\CoreBundle\Model\LeafMoveInput` takes the new parent (null for the root) and a `position`, or
  an `after` / `before` sibling, which must be another child of the new parent. Moving a folder under itself or one of
  its descendants is a violation, and so is a parent or sibling that is not a folder.
- **Deletion**: a descendant the actor may not delete, such as a locked folder, is a violation. Documents are kept.
- **Back-office position endpoint**: an unknown parent is a 404, and a sibling outside the new parent a 422.

## Stored files and transactions {#stored-files-and-transactions}

Core's `RZ\Roadiz\CoreBundle\Document\EventSubscriber\DocumentStorageSubscriber` keeps a document file where its
database row says it is:

- When a flush changes where a file lives (rename, privacy change, file replaced in a new folder), the file is copied to
  its new location during the flush. The previous location is deleted only once the change is committed, and the new
  copy is deleted if the transaction rolls back. Renaming and changing the privacy in the same change is supported.
- A document made private is the exception: its public file is deleted during the flush, so that a storage failure fails
  the flush instead of leaving the file publicly served. It is restored from the private copy on rollback. Making a
  document public copies the file, then deletes the private copy after the commit.
- A removed document file is deleted once the removal is committed.
- Outside `TransactionRunner::run()`, deletions run right after a successful flush.
- `AbstractDocumentFactory::replaceFile()` no longer deletes the previous file and always stores the new one in a new
  folder: the listener deletes the previous file.

Your own code can register compensations with
`DeferredEffects::onRollback(\Closure $compensation, ?string $key = null)`: it runs if the current changes are rolled
back (or the current flush fails, outside a run), and is dropped once they are committed. Compensations with the same
key run once, in the reverse order of registration.

```php
$path = $document->getMountPath();
$this->deferredEffects->onRollback(fn () => $this->documentsStorage->delete($path), 'document-file:'.$path);
```

### Projects using `roadiz/documents` without Core {#without-core}

Core no longer registers `RZ\Roadiz\Documents\Events\DocumentLifeCycleSubscriber`. A project using the
`roadiz/documents` package without Roadiz Core keeps registering it: it moves files on rename and privacy changes, and
deletes the previous file of a replaced document when the change is flushed. Never register both listeners.

## Back-office controllers {#back-office-controllers}

The back-office document and folder controllers now delegate to these services. For projects that redefine them with
explicit arguments:

- `DocumentController` no longer takes `DocumentFactory`, `EventDispatcherInterface` nor `LogTrail`;
- `DocumentEditController` no longer takes `DocumentFactory`, `EventDispatcherInterface` nor `LogTrail`;
- `DocumentAdjustController` no longer takes `DocumentFactory` nor `EventDispatcherInterface`;
- `DocumentEmbedController` no longer takes `EmbedFinderFactory`, `RandomImageFinder`, `DocumentFactory`,
  `EventDispatcherInterface`, `LogTrail`, `$googleServerId` nor `$soundcloudClientId` (the last two Rozier bindings
  are removed);
- `DocumentLimitationController` no longer takes `ManagerRegistry`, `LogTrail` nor `EventDispatcherInterface`;
- `DocumentTranslationController` no longer takes `EventDispatcherInterface` nor `LogTrail`, and no longer uses
  `VersionedControllerTrait`;
- `DocumentPublicListController` no longer takes `LogTrail` nor `EventDispatcherInterface`; its `indexAction()` takes
  `DocumentFolderLinker`, `FolderManager`, `DocumentRepository` and `Actor` arguments;
- `FolderController` no longer takes `LogTrail` nor `EventDispatcherInterface`;
- `AjaxFoldersController` no longer takes `HandlerFactoryInterface`.
