# Upgrade guide

- [Upgrade to 2.8](#upgrade-to-28)
- [Upgrade to 2.7](#upgrade-to-27)
- [Upgrade to 2.6](#upgrade-to-26)
- [Upgrade to 2.5](#upgrade-to-25)
- [Upgrade to 2.4](#upgrade-to-24)
- [Upgrade to 2.3](#upgrade-to-23)
- [Upgrade to 2.2](#upgrade-to-22)
- [Upgrade to 2.1](#upgrade-to-21)

# Upgrade to 2.8

Roadiz 2.8 is built from 2.7. It ships **Doctrine ORM 3**, **PHP 8.5** support, a built-in **`unpublishedAt`** field
on node-sources, entity voters for back-office actions, node, node-source, document, folder, tag, site configuration,
user, group, custom form and attribute application services acting for an explicit actor, deferred external effects,
stateless services and the optional
**`roadiz/api-bundle`**. The back-office interface is the same as in 2.7.

- [Done by the bundles](#done-by-the-bundles)
- [To do in your project](#to-do-in-your-project)
- [Behaviour changes in 2.8](#behaviour-changes-in-28)
- [Optional `roadiz/api-bundle`](#optional-roadizapi-bundle)
- [Deprecations in 2.8](#deprecations-in-28)

## Done by the bundles

Nothing to change in your project for these, once the packages are updated:

- **Migrations**: `RoadizCoreBundle` registers its own migrations directory, so `bin/console doctrine:migrations:migrate`
  runs the ORM 3 migrations (`user_log_entries.data` converted from PHP-serialized to JSON, column types), the
  `unpublishedAt` one (`nodes_sources.unpublished_at` column and indexes), the `users.chroot_id` foreign key one (see
  [A node that is a user chroot cannot be deleted](#a-node-that-is-a-user-chroot-cannot-be-deleted)), the custom form
  translations one (`custom_form_translations`, `custom_form_field_translations` tables and
  `custom_form_answers.locale` column) and a unique index on `attribute_value_translations` (`translation_id`,
  `attribute_value`): duplicate rows are deleted first, keeping the oldest one, which Roadiz already read and updated.
- **Expired content is hidden**: on the public side, a node-source whose `unpublishedAt` is reached is filtered out by
  the node-source repository, the API Platform query extensions, the Solr default filter and `NodesSources::isPublished()`.
  Preview mode bypasses it, as for `publishedAt`.
- **API filters keep their names** (`unpublishedAt[after]`, `unpublishedAt[before]`…): frontends that already filtered
  on a custom `unpublishedAt` field need no change.
- **Existing column and index are kept**: the migration does not add `nodes_sources.unpublished_at` when it already
  exists, and replaces a legacy `nsapp_unpublished_at` index with the built-in `ns_unpublished_at`.

## To do in your project

### ⚠ Doctrine ORM 3

Roadiz 2.8 requires **Doctrine ORM 3**, **Doctrine DBAL 4** and **Doctrine Persistence 4**.

A project that requires `doctrine/orm` `^2.20` or `~2.20.0` stays on Roadiz 2.7 on `composer update`, even with a
`^2.7` constraint on Roadiz packages: moving to 2.8 is always a deliberate change of your `composer.json`.
A third-party bundle that requires `doctrine/orm` 2 blocks the upgrade until it supports ORM 3.

#### Updated packages

| Package | Old version | New version |
|---------|------------|-------------|
| `doctrine/orm` | `~2.20.0` | `^3.6` |
| `doctrine/dbal` | `^3.10` | `^4.4` |
| `doctrine/persistence` | `^3.4` | `^4.2` |
| `doctrine/doctrine-bundle` | `^2.8` | `^2.19` |
| `doctrine/doctrine-fixtures-bundle` | `^3.6` | `^4.3` |
| `scienta/doctrine-json-functions` | `^4.2` | `^6.0` |

Update your `composer.json` accordingly:

```diff
 "require": {
-    "doctrine/doctrine-bundle": "^2.8.1",
-    "doctrine/orm": "~2.20.0",
-    "scienta/doctrine-json-functions": "^4.2",
+    "doctrine/doctrine-bundle": "^2.19",
+    "doctrine/orm": "^3.6",
+    "scienta/doctrine-json-functions": "^6.0",
 },
 "require-dev": {
-    "doctrine/doctrine-fixtures-bundle": "^3.6",
+    "doctrine/doctrine-fixtures-bundle": "^4.3",
 }
```

#### Doctrine configuration changes

Remove `enable_lazy_ghost_objects` from your `config/packages/doctrine.yaml` (always-on in ORM 3):

```diff
 doctrine:
     orm:
         auto_generate_proxy_classes: true
-        enable_lazy_ghost_objects: true
```

Register the backward-compatible `array` Doctrine DBAL type. The built-in `array` type was removed in DBAL 4, but `gedmo/doctrine-extensions` `AbstractLogEntry` still references it. Roadiz now ships a replacement type that extends `JsonType` (always writes JSON, reads both JSON and legacy PHP-serialized data):

```diff
 doctrine:
     dbal:
         url: '%env(resolve:DATABASE_URL)%'
+        types:
+            array:
+                class: RZ\Roadiz\CoreBundle\Doctrine\DBAL\Types\ArrayType
```

The reference configuration shipped in `vendor/roadiz/core-bundle/config/packages/doctrine.yaml` is up to date.
If your mappings still use `type: annotation`, switch them to `type: attribute`: ORM 3 removed the annotation driver.

#### Code changes required in your project

**1. Replace `$this->_em` with `$this->getEntityManager()` in custom repositories**

The protected `$_em` property is no longer accessible on `ServiceEntityRepository`. Use `$this->getEntityManager()` instead.

```diff
-$query = $this->_em->createQuery('...');
+$query = $this->getEntityManager()->createQuery('...');
```

**2. Remove `cascade: ['merge']` and `cascade: ['all']` from entity mappings**

The `merge` cascade operation is removed in ORM 3. Replace:
- `cascade: ['persist', 'merge']` with `cascade: ['persist']`
- `cascade: ['all']` with explicit cascades: `cascade: ['persist', 'remove']` (or just `cascade: ['persist']` for ManyToOne)

**3. Replace `ClassMetadataInfo` with `ClassMetadata`**

`Doctrine\ORM\Mapping\ClassMetadataInfo` is removed. Use `Doctrine\ORM\Mapping\ClassMetadata` instead.

**4. Replace `EntityManager::detach()` calls**

`EntityManager::detach()` is removed in ORM 3. Use `$em->clear()` for batch processing memory management, or extract entity data into plain arrays before removal.

**5. Remove `JoinTable` from inverse ManyToMany sides**

ORM 3 rejects `#[ORM\JoinTable]` on the inverse side (`mappedBy`) of a ManyToMany relationship. Only the owning side (`inversedBy`) should define the join table.

**6. Replace `setParameters(array)` with individual `setParameter()` calls**

`QueryBuilder::setParameters()` no longer accepts plain arrays. Use chained `setParameter()` calls instead:

```diff
-$qb->setParameters([
-    'foo' => $foo,
-    'bar' => $bar,
-]);
+$qb->setParameter('foo', $foo)
+   ->setParameter('bar', $bar);
```

**7. Replace `setFirstResult(null)` with `setFirstResult(0)`**

`Query::setFirstResult()` no longer accepts `null`.

**8. Remove legacy Doctrine Cache API usage**

`Configuration::getResultCacheImpl()` and `Doctrine\Common\Cache\CacheProvider` are removed. Use `Configuration::getResultCache()` (PSR-6) instead:

```diff
-use Doctrine\Common\Cache\CacheProvider;
-if ($configuration->getResultCacheImpl() instanceof CacheProvider) {
-    $configuration->getResultCacheImpl()->deleteAll();
-}
+$resultCache = $configuration->getResultCache();
+$resultCache?->clear();
```

**9. Remove `@throws` annotations for `ORMException` and `OptimisticLockException`**

These classes are no longer `Throwable` in ORM 3. Remove any `@throws` PHPDoc annotations referencing them.

Then run PHPStan with `phpstan/phpstan-doctrine` to find the remaining calls to removed APIs.

### Built-in `unpublishedAt` field

`NodesSources` now has a nullable `unpublishedAt` date-time (`nodes_sources.unpublished_at`), symmetrical to
`publishedAt`. A node-source is publicly visible only when:

```
node.status = PUBLISHED
AND publishedAt <= now
AND (unpublishedAt IS NULL OR unpublishedAt > now)
```

`unpublishedAt` defaults to `null` (*never expires*), so existing content is not affected.

#### Every project

1. Regenerate your node-source entities, then run the migrations:

   ```bash
   bin/console generate:nsentities
   bin/console doctrine:migrations:migrate
   ```

   Generated `NS*` classes now implement `isUnpublishable()`. Classes that are not regenerated inherit the
   `NodesSources` method, which throws a `RuntimeException`.
2. Add `unpublishable: true` to the node-types (`config/node_types/*.yaml`) that should show the unpublication date
   field in the back-office, as you do with `publishable`.
3. If you implement `NodeTypeInterface` yourself, add the new `isUnpublishable(): bool` method
   (`roadiz/nodetype-contracts` `^4.0.0`).

#### ⚠ Projects that already declared an `unpublished_at` node-type field

`unpublishedAt` is now a **reserved field name** and a property of `NodesSources`. A project that keeps a custom
`unpublished_at` field **breaks when it updates**: its node-type file is rejected when node-types are loaded, and the
generated `NS*` class would map `unpublishedAt` a second time. Migrate together with the update:

1. Remove the `unpublished_at` field from your node-type YAML files and add `unpublishable: true` to these node-types.
2. Regenerate the entities: `bin/console generate:nsentities`.
3. Keep your data:
   - With `single_table` inheritance (the default), the column already is `nodes_sources.unpublished_at`:
     data is kept, nothing more to do.
   - With `joined` inheritance, add a project migration that copies the per-type column before it is dropped.
     Adapt the table names to your node-types:

     ```php
     public function up(Schema $schema): void
     {
         // The bundle migration skips the column when it already exists, whichever runs first.
         if (!$schema->getTable('nodes_sources')->hasColumn('unpublished_at')) {
             $this->addSql('ALTER TABLE nodes_sources ADD unpublished_at DATETIME DEFAULT NULL');
         }
         if ($schema->hasTable('ns_article') && $schema->getTable('ns_article')->hasColumn('unpublished_at')) {
             $this->addSql('UPDATE nodes_sources ns INNER JOIN ns_article a ON a.id = ns.id SET ns.unpublished_at = a.unpublished_at WHERE a.unpublished_at IS NOT NULL');
             $this->addSql('ALTER TABLE ns_article DROP unpublished_at');
         }
     }
     ```
4. Run the migrations and check the schema:

   ```bash
   bin/console doctrine:migrations:migrate
   bin/console doctrine:schema:validate
   ```
5. Remove the project code that filtered expired content (a query extension, a Doctrine SQL filter, a Solr filter):
   the bundles now do it.

A legacy field declared `universal: true` was shared across translations. The built-in field is set per translation:
existing values are kept, but editors now set the date in each language.

### ⚠ Node forms, controllers and events

The back-office now creates, duplicates, moves, updates, deletes and publishes nodes through the
[node application services](#node-application-services). Check the following if your project extends these pages,
listens to node events or deletes nodes from its own code.

#### Custom `node_form` bound to `NodeSettingsInput`

The node settings form (`roadiz_rozier.node_form`, default `RZ\Roadiz\RozierBundle\Form\NodeType`) is now bound to
`RZ\Roadiz\CoreBundle\Node\NodeSettingsInput` instead of the `Node` entity, and receives the edited node in a required
`node` option. `NodeController::editAction()` saves it through `NodeUpdater`.

- **Who**: projects that set `roadiz_rozier.node_form` to their own form type.
- **What to do**: bind the form to `NodeSettingsInput` (or extend `NodeType`) and read the node from `$options['node']`.
  Fields that are not `NodeSettingsInput` properties are no longer saved: move them to another form.

```diff
 public function buildForm(FormBuilderInterface $builder, array $options): void
 {
-    $node = $builder->getData();
+    $node = $options['node'];
 }

 public function configureOptions(OptionsResolver $resolver): void
 {
-    $resolver->setDefaults(['data_class' => Node::class]);
+    $resolver->setDefaults(['data_class' => NodeSettingsInput::class]);
+    $resolver->setRequired('node');
+    $resolver->setAllowedTypes('node', Node::class);
 }
```

#### New votes in `AbstractSingleNodeTypeController`

Node-type admin controllers extending `AbstractSingleNodeTypeController` now vote for the current user:

- `addAction()` requires `NodeVoter::CREATE` on the shadow container, also when displaying the form: the user needs
  `ROLE_ACCESS_NODES` and the shadow container inside their chroot, besides `getRequiredCreationRole()`.
- `createFromDuplication()` goes through `NodeDuplicatorService`: it requires `DUPLICATE` on the template node and
  `CREATE` on its parent, refuses a locked template (`ValidationFailedException`), and now dispatches `NodeCreatedEvent`
  and `NodeDuplicatedEvent`. It still keeps the positions of the copy siblings untouched.
- Bulk publish, unpublish and delete go through `NodeStatusTransitioner`: every node they touch, descendants included,
  is voted before anything is written.

An `AccessDeniedException` is thrown otherwise (403). **Who**: node-type admin users without `ROLE_ACCESS_NODES`, or
whose chroot does not contain the shadow container. **What to do**: grant `ROLE_ACCESS_NODES` to these users, or keep
your own checks by overriding the actions.

#### Node events dispatched after the flush

The events below are now dispatched **after** the flush, inside the operation's database transaction:

- `NodeDeletedEvent` and `NodeUndeletedEvent` (delete and restore pages, status endpoint, bulk delete, node-type admin
  bulk delete): they were dispatched before the status change. The node already has its new status.
- The events returned by `AbstractSingleNodeTypeController::createCreateEvent()`: they were dispatched before the flush.
  Listeners now get a node with an id.
- The creation, duplication, move and settings events (`NodeCreatedEvent`, `NodesSourcesCreatedEvent`,
  `NodeDuplicatedEvent`, `NodePathChangedEvent`, `NodeUpdatedEvent`, `NodesSourcesUpdatedEvent`,
  `NodeVisibilityChangedEvent`), which already followed a flush, are now dispatched inside the transaction too.
- The events of the node tags, realms, SEO, attributes, node type and translate pages (see
  [⚠ Other node pages](#-other-node-pages)):
  - `NodesSourcesCreatedEvent` when translating a node (page and translation assistant), `NodeTaggedEvent` on the
    node tags page and `NodeJoinedRealmEvent` were dispatched before the flush: a new node-source now has its id;
  - `NodeUpdatedEvent` and `NodesSourcesUpdatedEvent` after a node type change were dispatched after the commit;
  - `UrlAlias*Event`, `Post*RedirectionEvent` and the `NodesSourcesUpdatedEvent` of an attribute value already
    followed a flush;
  - `NodeLeftRealmEvent` stays before the removal is flushed.

**Who**: listeners that read the previous status of a deleted or restored node, or that throw to cancel an operation.
**What to do**: read the previous state elsewhere (workflow events still run during the transition). A listener that
throws still cancels the operation, as the transaction is rolled back, but the entity manager is then closed for the
rest of the request. External effects (webhooks, purges, Solr, emails) are sent after the commit (see
[Deferred external effects](#deferred-external-effects)).

#### A node that is a user chroot cannot be deleted

A Core migration recreates the `users.chroot_id` foreign key with `ON DELETE RESTRICT` instead of `SET NULL`
(`User::$chroot` is mapped with `onDelete: 'RESTRICT'`): deleting a chroot node now fails instead of lifting the user
restriction, whether the node is removed directly or with its parent.

- **Who**: projects that remove nodes from their own code (scripts, imports,
  `NodeHandler::removeWithChildrenAndAssociations()`).
- **What to do**: run `bin/console doctrine:migrations:migrate`, and change or clear the user's chroot before removing
  such a node. Emptying the trash keeps these nodes (see [Back-office node pages](#back-office-node-pages)).

### ⚠ Node-source forms

The back-office node-source and SEO forms now save through the
[node-source application service](#node-source-application-service). Check the following if your project builds these
forms, extends them or lets editors attach documents.

#### `NodeSourceType` and `NodeSourceSeoType` bound to `NodesSourcesInput`

`NodeSourceType` (`RZ\Roadiz\RozierBundle\Form\NodeSource`) is now bound to
`RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput` instead of the node-source entity: each field maps to
`values[field_name]`, and the edited node-source is passed in a new required `nodeSource` option. `NodeSourceSeoType` is
bound to a `NodesSourcesInput` too. Both forms carry no validation constraint and write nothing anymore: the values are
checked by `NodesSourcesUpdater::check()` and saved by `NodesSourcesUpdater::update()`.

- **Who**: projects that build either form in their own controllers, or that add a form type extension or a form
  listener reading their data as a `NodesSources`.
- **What to do**: bind the form to a `NodesSourcesInput`, pass `nodeSource`, then check and update for an `Actor`, as
  `NodesSourcesController::editSourceAction()` does. A form bound to the entity and then flushed no longer saves
  anything, and `isValid()` alone no longer checks the field rules.

```diff
-$form = $this->createForm(NodeSourceType::class, $source, [
+$input = NodesSourcesInput::fromNodeSource($source, $nodeType);
+$form = $this->createForm(NodeSourceType::class, $input, [
     'class' => $nodeSourceClass,
     'nodeType' => $nodeType,
+    'nodeSource' => $source,
 ]);
+$input->values = []; // the form has read the current values: only save the fields it submits
 $form->handleRequest($request);
 if ($form->isSubmitted() && $form->isValid()) {
-    $entityManager->flush();
+    $check = $nodesSourcesUpdater->check($actor, $source, $input);
+    // add $check->violations to the form fields, show $check->warnings
+    if ($check->isValid()) {
+        $nodesSourcesUpdater->update($actor, $source, $input);
+    }
 }
```

The documents, nodes and custom forms field types (`NodeSourceDocumentType`, `NodeSourceNodeType`,
`NodeSourceCustomFormType`) no longer write relations on `POST_SUBMIT`: the service writes them, only when they change.
An invalid submission writes nothing anymore. These types, `NodeSourceType` and `UniversalDataDuplicator` have new
constructors (see [Voters and services in your PHP code](#voters-and-services-in-your-php-code)).

#### Field votes and refused references

Saving a node-source, from the back-office form or the service, now votes on what is sent:

- `NodeTypeFieldVoter::VIEW` on each node-type field sent, even unchanged. Fields the user cannot view are not part of
  the form and are kept; sending one to the service anyway is a 403.
- An item the user may not reference (unpublished node they cannot read, document, custom form, user…) is a field error
  (`This value is not valid.`, 422 for JSON requests), the same as an unknown item, instead of a 403.
- A new `User` reference in a many-to-many or many-to-one field requires `UserVoter::VIEW` (`USER_VIEW`).
- A new document requires `DocumentVoter::ATTACH` and `READ`, both requiring `ROLE_ACCESS_DOCUMENTS`, as the document
  explorer already did.

Documents already referenced are kept without vote. **Who**: editors referencing users they cannot view, or project
code saving node-sources for users without these rights. **What to do**: grant the missing roles.

#### Attaching custom form answer attachments

Since 2.7.63, `DocumentVoter::ATTACH` on a custom form answer attachment, or on a document derived from it, is
delegated to `CustomFormAnswerVoter::READ` on the answer, as `READ` already was: attaching such a document to a
node-source, an attribute or a tag translation requires `ROLE_ACCESS_CUSTOMFORMS`. The attribute and tag translation
document forms now vote `ATTACH` on newly attached documents (403 when refused) and keep the documents already attached.
In 2.8, `ATTACH` requires `ROLE_ACCESS_DOCUMENTS` on every document, public ones included (2.7.63 only required it for
private documents).

- **Who**: editors without `ROLE_ACCESS_CUSTOMFORMS` or `ROLE_ACCESS_DOCUMENTS` who attach documents.
- **What to do**: grant them these roles if they need to attach such documents.

### ⚠ Other node pages

The back-office node tags, realms, SEO, attributes, node type and translate pages, the bulk tag actions of node lists,
version restore and the translation assistant now go through the
[node tags, realms, SEO, attributes, versions, node type and translation services](#node-tags-realms-seo-attributes-versions-node-type-and-translation-services).
Their events move after the flush (see [Node events dispatched after the flush](#node-events-dispatched-after-the-flush)).

#### Copied controllers, `NodeBulkActionTrait` and template overrides

The controllers of these pages no longer write, dispatch events nor log by themselves: they call the services with an
`Actor` action argument. Their constructors changed (see
[Voters and services in your PHP code](#voters-and-services-in-your-php-code)), and:

- `NodesSourcesController` no longer uses `VersionedControllerTrait` nor implements `ResetInterface`: `isReadOnly()`,
  `setIsReadOnly()`, `reset()`, `getDoctrine()`, `onPostUpdate()` and `createNamedFormBuilder()` are removed. A version
  is previewed and restored by `VersionReverter`.
- `NodeTagController` binds `NodesTagsType` to an array (`['nodesTags' => …]`, `data_class: null`) instead of the node.
- `AjaxAttributeValuesController` no longer uses `UpdatePositionTrait`.
- `nodes/attributes/edit.html.twig` gets a new `attribute_values` variable: the value forms are bound to detached
  copies, so `attribute_value_translation_form.vars.data.attributeValue` has no id. Use
  `attribute_values[loop.index0]`.
- `NodeBulkActionTrait::handleTagNodesForm()` takes `NodeTagger` and `Actor` (see below).

**Who**: projects that copied these controllers, use `NodeBulkActionTrait` in their own controllers, or override
`nodes/attributes/edit.html.twig`. **What to do**: inject the services and an `Actor`, call `check()` then the writing
method, as the bundled controllers do, and read the attribute value from `attribute_values`.

#### New validation constraints

- `RealmNode::$inheritanceType` must be `root`, `auto` or `none` (`RealmInterface::INHERITANCE_*`).
- `Redirection::$type` must be `301` or `302`, the two choices of the back-office form.

**Who**: projects that create realm nodes or redirections with other values (imports, scripts, API). **What to do**:
fix these rows before editing them, or map other redirection codes to `301` or `302`. The services refuse them as
violations.

#### Translation assistant messages

`TranslateNodeMessage` carries the id of the user who asked for the translation (`getUserId()`), and
`TranslateNodeMessageHandler` translates through `NodeTranslatorService` for that user, voted again for each node.
A message without user, or whose user no longer exists, is disabled, locked, expired or may no longer translate the
node, is refused without retry.

- **Who**: every project using the translation assistant. Messages queued before the upgrade carry no user and are
  refused. Users without a `User` entity (an OpenID account without local user, for instance) get a form error when
  they choose the assistant; synchronous translation still works for them.
- **What to do**: let the workers empty the queue before upgrading, or translate the refused nodes again from the
  back-office after it. Code that dispatches `TranslateNodeMessage` itself must pass the user id.

#### Translating into a language the node already has

The translate page now shows a form error when the node already has a node-source in the chosen language and offspring
is not translated (it did nothing before). With offspring, existing node-sources are still skipped, and `TRANSLATE` is
now voted on every descendant, not only on the node: one refused descendant gives a **403**.

**Who**: projects with a `NodeVoter` subclass that refuses `TRANSLATE` on some nodes (the bundled voter grants it on
the whole subtree of a node it grants). **What to do**: nothing, unless editors relied on translating such subtrees.

#### Attribute values

- `AttributeValueTranslationType` no longer carries the length and email constraints: `NodeAttributeManager` checks the
  value by attribute type. A project form using this type must check values with the service, or add its own
  constraints.
- `AttributeValueTranslation::setValue(null)` now stores `null` for every type: it stored `''`, or threw for an email
  attribute.

**Who**: projects that build attribute value forms or set attribute values in their own code, or read `''` as an empty
value. **What to do**: save through `NodeAttributeManager::setValue()`, and treat `null` as empty.

### Voters and services in your PHP code

- A `NodeVoter` subclass overriding `voteOnAttribute()` must handle the new attributes (see
  [Node workflow](#node-workflow)), or delegate the attributes it does not know to `parent::voteOnAttribute()`.
- `GroupVoter` takes the access decision manager as an optional third constructor argument (wired by Roadiz): a
  subclass or a manual instantiation without it denies `GROUP_EDIT_ROLES` and `GROUP_DELETE`.
- `NodeStatusGuardListener` gets a new `PreAuthorizedNodeTransitions` constructor argument (autowired).
- `DocumentVoter`, `FolderVoter`, `CustomFormAnswerVoter` and `TagVoter` now decide `isGranted()` calls on a
  `Document`, `Folder`, `CustomFormAnswer` or `Tag` subject. With Symfony's default `affirmative` strategy, a project
  voter on the same attributes and subjects can still grant an access these voters deny, but can no longer deny alone
  an access they grant: switch to the `unanimous` strategy or decorate the voter if you relied on it.
- New back-office voters decide entity actions (see [Back-office entity voters](#back-office-entity-voters)). A project
  that overrides the listed controllers or templates keeps its own role checks until it votes these attributes.
- An authenticator whose credentials only allow reading must set the `rz_read_only` token attribute
  (`Actor::READ_ONLY_ATTRIBUTE`) to `true`: a token without it is writable for the
  [node application services](#node-application-services).
- Constructor changes, for projects that redefine these services with explicit arguments:
  - `NodesEmptyTrashCommand` takes `TrashManager` instead of `HandlerFactory`, and its `createNodeQueryBuilder()`
    method is removed;
  - `NodeController` no longer takes `NodeMover`, `Registry`, `HandlerFactoryInterface`, `UniqueNodeGenerator`,
    `NodeOffspringResolverInterface` nor `EventDispatcherInterface`;
  - `AjaxNodesController` no longer takes `NodeNamePolicyInterface`, `LoggerInterface`, `NodeMover`, `Registry`,
    `NodeTypes`, `EventDispatcherInterface` nor `LogTrail`;
  - `NodeDuplicateController` no longer takes `NodeNamePolicyInterface`, `ManagerRegistry` nor
    `EventDispatcherInterface`;
  - `NodeTreeController` and `SearchController` no longer take `HandlerFactoryInterface`, `Registry` nor `LogTrail`;
  - `NodeTagController`, `SeoController` and `NodeAttributeController` no longer take `EventDispatcherInterface` nor
    `LogTrail`;
  - `RealmNodeController` only takes `TranslatorInterface`, and `TranstypeController` only `DecoratedNodeTypes` and
    `TranslatorInterface`;
  - `NodesSourcesController` no longer takes `ManagerRegistry`, `EventDispatcherInterface` nor `LogTrail`;
  - `TranslateController` no longer takes `NodeTranslator`;
  - `TranslateNodeMessageHandler` takes `NodeTranslatorService` instead of `NodeTranslator` and a new
    `AllStatusesNodesSourcesRepository`, no longer `EventDispatcherInterface`;
  - `NodeSourceType` takes `Security` and `NodeSourceEditableFields`, no longer `ManagerRegistry` nor
    `AllStatusesNodesSourcesRepository`;
  - `NodeSourceDocumentType` no longer takes `NodeFieldRelationWriter`, `DocumentRepository` nor
    `AuthorizationCheckerInterface`, `NodeSourceNodeType` no longer takes `NodeFieldRelationWriter` nor
    `AuthorizationCheckerInterface`, and `NodeSourceCustomFormType` no longer takes `NodeFieldRelationWriter`;
  - `UniversalDataDuplicator` takes a new `NodeSourceEditableFields` argument;
  - `AttributeDocumentType` and `TagTranslationDocumentType` take a new `AuthorizationCheckerInterface` argument (since
    2.7.63).
- `NodeBulkActionTrait::bulkDeleteAction()` and `bulkStatusAction()` take two more arguments, `NodeStatusTransitioner`
  and `Actor`, resolved by the controller argument resolvers. `handleTagNodesForm()`, `tagNodes()` and `untagNodes()`
  take `NodeTagger` and `Actor` too (add them to the arguments of the action that handles the form), and the trait no
  longer needs a `logTrail` property. `handleTagNodesForm()` and `tagNodes()` also take a `TagManager` (see Tags below).

### ⚠ Documents and folders

- ⚠ **`ROLE_ACCESS_DOCUMENTS_PRIVACY` is now required** to change whether a document is private, even when your role
  hierarchy does not declare it: the 2.7 fallback on `ROLE_ACCESS_DOCUMENTS` is removed. Declare it under
  `ROLE_SUPERADMIN` in `config/packages/role_hierarchy.yaml` (else nobody can), and grant it to the groups that need it.
- `DocumentVoter` and `DocumentEditType` no longer take the `$rolesHierarchy` constructor argument.
- ⚠ Code reusing `DocumentEditType` binds a `DocumentUpdateInput`, passes the `document` option and saves with
  `DocumentUpdater` ([example][doc-document-forms]).
- Never register `RZ\Roadiz\Documents\Events\DocumentLifeCycleSubscriber` with Core: Core's own
  `DocumentStorageSubscriber` replaces it ([details][doc-document-files]).
- Remove the dropped constructor arguments from redefined document and folder controllers and from
  `DocumentPublicListController` subclasses ([list][doc-document-controllers]).

### ⚠ Tags

- ⚠ Code reusing `TagTranslationType` binds a `TagTranslationInput` instead of a `TagTranslation` and saves with
  `TagManager::updateTranslation()`; update form extensions mapping `TagTranslation` properties
  ([example][doc-tag-forms]).
- Pass a `TagManager` to `NodeBulkActionTrait::handleTagNodesForm()`, before the `Actor`: add it to the arguments of
  the action that handles the form.
- In redefined tag controllers, drop the removed constructor arguments, and do not rely on `TagController` using
  `VersionedControllerTrait` or implementing `ResetInterface` ([list][doc-tag-controllers]).

### ⚠ Settings, translations, webhooks and redirections

- In redefined setting, setting group, translation, webhook and redirection controllers, `translations:*` commands and
  `SettingsImporter`, update the constructor arguments ([list][doc-config-controllers]).
- The add and edit pages of redirections, setting groups and webhooks ignore a `_type` route default: override the
  controller to use another form type.
- Form extensions of `RedirectionType`, `TranslationType`, `SettingType` and `SettingGroupType` only save the
  properties of the input the back-office binds them to (`RedirectionInput`, `TranslationInput`, `SettingInput`,
  `SettingGroupInput`) ([details][doc-config-forms]).
- **Webhooks**: ⚠ code reusing `WebhookType` binds a `WebhookInput` (its new default `data_class`, was the `Webhook`
  entity) and saves with `WebhookManager`; the secret is an empty password field, kept when left empty
  ([example][doc-config-forms]).
- **Translations**: ⚠ the default translation can no longer be disabled or deleted, an unavailable translation can no
  longer become the default one, and the last translation cannot be deleted, `translations:*` commands included
  (exit code `1`): in scripts and deployment steps, make another available translation default first.
- **Translations**: an empty `overrideLocale` is stored as `null`: code comparing it with `''` must also accept
  `null`.
- **Settings**: ⚠ uploading the file of a document setting now requires `ROLE_ACCESS_DOCUMENTS` (and `ATTACH` on the
  document): grant it to the groups that edit document settings.
- **Settings import**: ⚠ a file `value` only initializes a new setting, and an invalid file imports nothing
  (`ValidationFailedException`, `bin/console install` included): set stored values in the back-office or with
  `SettingManager::update()`, and fix the fixture files the import refuses ([details][doc-config-import]).

### ⚠ Users, groups and two-factor authentication

- ⚠ Code reusing `UserType`, `AddUserType`, `UserDetailsType`, `UserSecurityType` or `GroupType` binds `UserInput`,
  `UserDetailsInput`, `UserSecurityInput` or `GroupInput` (was the entity) and saves with `UserManager` or
  `UserGroupManager`; `UserType` takes a `user` option and no longer a password hasher ([details][doc-user-forms]).
- In redefined user, user security, user role, user group and group utils controllers, `users:*` commands and
  `GroupsImporter` (now `UserGroupManager` only), update the constructor arguments ([list][doc-user-controllers]).
  `UserController` no longer has its own constructor (its `$useGravatar` argument is gone): subclasses call the parent
  one.
- `roadiz/user-bundle` sign-up: `UserSignedUp` and `PasswordlessUserSignedUp` are dispatched once the user is
  persisted, inside the sign-up transaction (listeners get a user with an id, their changes are committed with it), and
  the validation email leaves after the commit. `UserSignupProcessor` and `PasswordlessUserSignupProcessor` take a
  `TransactionRunner`, `UserValidationTokenManager` an optional `DeferredEffects` (autowired).
- ⚠ Changing one's own email, username or password requires the current password (`UserInput::$currentPassword`),
  except for accounts without password (SSO).
- ⚠ An operation leaving no active superadmin (enabled, not locked, not expired) is refused, `users:*` commands
  included (exit code `1`): in scripts and deployment steps, create or enable another superadmin first.
- ⚠ `users:create` and `users:password` validate the password like the back-office (12 characters minimum, medium
  strength, not compromised): `users:password --length` below 12 fails, and on servers without outbound access to
  HaveIBeenPwned set `framework.validation.not_compromised_password: false`.
- `UserJoinedGroupEvent` and `UserLeavedGroupEvent` are dispatched by `UserGroupManager` and `UserManager::create()`
  for every membership change, group pages and group deletion included: `UserGroupController` no longer dispatches
  them itself, and code calling the services must not dispatch them again.
- Template overrides of `users/security.html.twig` must render the new `actions` variable to show the two-factor reset
  button.

### ⚠ Custom forms and attributes

- ⚠ The technical `name` of a custom form, or of a custom form field, follows its display name, or label, only until
  it is first saved: renaming a saved form or field keeps the name that answers, exports, webhook mappings and
  front-ends use (call `setName()` to change it). A new field whose name is taken in its form gets a numeric suffix
  (`email2`).
- Two fields of a custom form cannot share a label (answers are exported by label) nor a name, whoever saves them:
  `CustomFormManager` reports a violation (only the back-office form checked labels; a duplicate name was a database
  error).
- ⚠ Deleting a custom form that has answers requires `ROLE_ACCESS_CUSTOMFORMS_DELETE`
  (`CustomFormAnswerVoter::DELETE_ANSWERS`), bulk deletion included: grant it to the groups that delete such forms.
  Ordering fields now votes `EDIT` on the custom form (it required `ROLE_ACCESS_CUSTOMFORMS_DELETE`).
- Setting or changing a retention time votes `CustomFormVoter::EDIT_RETENTION` in `CustomFormManager`, for every
  caller (the back-office only hid the field).
- ⚠ An attribute import, `AttributeImporter` and `bin/console app:install` included, saves everything or nothing
  (`ValidationFailedException`): an unknown locale is a violation (it failed after saving the previous entries).
  Translation `options` are now imported, and keys missing from the file keep the stored values. Fix the fixture files
  the import refuses ([details][doc-cfa-import]).
- ⚠ Code reusing `CustomFormType`, `CustomFormWebhookType`, `CustomFormFieldType`, `AttributeType`,
  `AttributeTranslationType`, `AttributeGroupType` or `AttributeGroupTranslationType` binds the matching input (their
  new default `data_class`, was the entity) and saves with `CustomFormManager` or `AttributeManager`;
  pass the edited custom form in the `custom_form` option of `CustomFormWebhookType` ([details][doc-cfa-forms]).
- Code dispatching `CustomFormAnswerSubmittedEvent` itself must flush the answer first: `CustomFormWebhookSubscriber`
  no longer flushes to get its id, and sends the CRM webhook message after the commit.
- In redefined custom form and attribute controllers, `AttributeImporter`, `custom-form-answer:prune` and
  `CustomFormWebhookSubscriber`, update the constructor arguments; delete template overrides get a `warnings` variable
  ([list][doc-cfa-controllers]).
- Custom forms can be translated ([details][doc-cf-translations]). Headless front-ends pass `?_locale=xx` to
  `/api/custom_forms/{id}/definition` and `/api/custom_forms/{id}/post` to render a form in the visitor's language.
  Overrides of `custom-forms/edit.html.twig` or `custom-form-fields/editBase.html.twig` include
  `@RoadizRozier/custom-forms/translationBar.html.twig` to show the language bar.
- Code inserting `attribute_value_translations` rows directly must not insert a second row for the same attribute
  value and translation (new unique index).

[doc-cf-translations]: https://docs.roadiz.io/developer/forms/custom_forms.html#translating-a-custom-form

## Behaviour changes in 2.8

These changes need no action unless your project relies on the previous behaviour.

### Users and groups voters

`UserVoter` gains `USER_VIEW`, `USER_EDIT_ROLES`, `USER_EDIT_GROUPS`, `USER_EDIT_CHROOT`, `USER_EDIT_SECURITY` and
`USER_DELETE`, voted by the back-office user pages. Acting on another user still requires holding every role of that
user and a node chroot at least as wide as its own. For non-superadmin users:

- nobody changes the security (enabled, locked, expiration dates), roles or groups of their **own** account anymore,
  including through the bulk enable and disable actions;
- editing another user's details (`USER_EDIT_DETAIL`) also requires holding every role of that user and a chroot at
  least as wide as its own;
- the user security page shows the chroot field to users granted `USER_EDIT_CHROOT` (superadmins only, as before);

`GroupVoter` gains `GROUP_EDIT`, `GROUP_EDIT_ROLES`, `GROUP_EDIT_USERS`, `GROUP_DELETE` (all requiring
`ROLE_ACCESS_GROUPS`) and `GROUP_ASSIGN` (give a group to a user from the user pages), voted with the group as subject.
Giving a group, changing its roles or members, or deleting it requires holding every role the group reaches: being a
member is not enough. Changing its roles or deleting it also requires `USER_EDIT_GROUPS` on each of its other members;
adding or removing a member requires `USER_EDIT_GROUPS` on that member. For non-superadmin group managers:

- they cannot change the roles of a group nor delete it when one of its members holds a role they lack, is a
  superadmin or is outside their chroot;
- they cannot add or remove such a user, nor themselves, from a group's members page anymore (adding any user was
  possible before).

### Back-office entity voters

New or extended voters decide back-office actions on an entity subject, with the roles the back-office already
required: **grants are unchanged**. Rozier pages vote these attributes on the subject, item by item for bulk actions,
and show their action buttons from them. A project that overrides the listed controllers or templates keeps its own
role checks until it votes these attributes.

| Voter | Subject | Attributes (role) | Overrides keeping their own checks |
| --- | --- | --- | --- |
| `TagVoter` | `Tag` | `CREATE` (on the parent tag), `EDIT` (`ROLE_ACCESS_TAGS`), `DELETE` (`ROLE_ACCESS_TAGS_DELETE`, denied on a locked tag), `ATTACH` (`ROLE_ACCESS_NODES` or `ROLE_ACCESS_TAGS`) | Tag pages, tag position, node tagging (node tags form, bulk tagging); delete buttons check `is_granted('DELETE', tag)` |
| `RedirectionVoter` (new) | `Redirection` | `READ`, `CREATE`, `EDIT`, `DELETE` (`ROLE_ACCESS_REDIRECTIONS`) | `RedirectionController` |
| `TranslationVoter` (new) | `Translation` | `READ`, `CREATE`, `EDIT`, `DELETE`, `MAKE_DEFAULT` (`ROLE_ACCESS_TRANSLATIONS`) | `TranslationController` |
| `SettingVoter` (new) | `Setting`, `SettingGroup` | `READ`, `CREATE`, `EDIT`, `DELETE` (`ROLE_ACCESS_SETTINGS`), hidden settings included | `SettingController`, `SettingGroupController`, `SettingUtilsController` |
| `WebhookVoter` (new) | `Webhook` | `READ`, `CREATE`, `EDIT`, `DELETE`, `TRIGGER` (manual trigger) (`ROLE_ACCESS_WEBHOOKS`) | `WebhookController`, `admin/webhooks/actionsMenu.html.twig` |
| `RealmManagementVoter` (new) | `Realm` | `READ`, `CREATE`, `EDIT`, `DELETE` (`ROLE_ACCESS_REALMS`) | `RealmController`, `nodes/realms.html.twig` |
| `NodeTypeDecoratorVoter` (new) | `NodeTypeDecorator` | `READ`, `CREATE`, `EDIT`, `DELETE` (`ROLE_ACCESS_NODETYPES`) | Decorator routes, `node-types-decorators/actionsMenu.html.twig` |
| `CustomFormVoter` (new) | `CustomForm` | `READ`, `CREATE`, `EDIT`, `DELETE`, `DUPLICATE` (`ROLE_ACCESS_CUSTOMFORMS`), `EDIT_WEBHOOK` (`ROLE_ACCESS_CUSTOMFORMS_WEBHOOKS`), `EDIT_RETENTION` (`ROLE_ACCESS_CUSTOMFORMS_RETENTION`) | `CustomFormController`, retention field of `CustomFormType`, `custom-forms/navBar.html.twig` |
| `CustomFormVoter` (new) | `CustomFormField` | `READ`, `CREATE`, `EDIT` (`ROLE_ACCESS_CUSTOMFORMS`), `DELETE` (`ROLE_ACCESS_CUSTOMFORMS_DELETE`) | `custom-form-fields/actionsMenu.html.twig` |
| `CustomFormAnswerVoter` | `CustomFormAnswer` | `DELETE` (`ROLE_ACCESS_CUSTOMFORMS_DELETE`); `READ` unchanged | `CustomFormAnswerController`, `CustomFormFieldAttributeController`, `CustomFormUtilsController` |
| `CustomFormAnswerVoter` | `CustomForm` | `EXPORT_ANSWERS` (`ROLE_ACCESS_CUSTOMFORMS`, all the answers of the form), `DELETE_ANSWERS` (`ROLE_ACCESS_CUSTOMFORMS_DELETE`, deleting a form that has answers) | Same as above |
| `AttributeVoter` (new) | `Attribute`, `AttributeGroup` | `READ`, `CREATE`, `EDIT`, `DELETE` (`ROLE_ACCESS_ATTRIBUTES`; `DELETE` on an `Attribute`: `ROLE_ACCESS_ATTRIBUTES_DELETE`) | `attributes/actionsMenu.html.twig`, `attributes/attribute_row.html.twig` |
| `DocumentVoter`, `FolderVoter` | `Document`, `Folder` | Existing attributes, now decided on the subject; Rozier document and folder controllers vote on the subject | See the voting strategy note in [Voters and services in your PHP code](#voters-and-services-in-your-php-code) |

- `CREATE` is voted on the entity to create (on the parent tag for tags). Listing, opening a creation form, and
  importing or exporting attributes still check the role without subject; so does creating a tag at root. A settings
  import checks the role, then votes each imported setting and group (see
  [Site configuration services](#site-configuration-services)).
- `TagVoter::ATTACH` gives a tag to a node; the node itself is checked with `NodeVoter::EDIT_TAGS`.
- `RedirectionVoter` does not check the node-source a redirection points to: `RedirectionManager` does (see
  [Site configuration services](#site-configuration-services)).
- `TranslationVoter` grants `DELETE` on the default translation: `TranslationManager` refuses its deletion with a
  violation.
- `WebhookVoter`: automatic webhooks are still dispatched without any vote.
- `RealmManagementVoter` does not decide the lowercase `read` attribute, which `RealmVoter` still decides for the access
  to realm-protected content. Joining or leaving a realm on a node still votes `EDIT_REALMS` on the node only.
- `NodeTypeDecoratorVoter` does not decide `VIEW`, which `NodeTypeFieldVoter` still decides on a `NodeTypeField`.
- `CustomFormAnswerVoter`: the answer detail page votes `READ` on the answer, and an unknown answer gives a 404 instead
  of an error.
- `AttributeVoter`: attribute values of a node are still decided by `NodeVoter::EDIT_ATTRIBUTE`. Both attribute
  controllers are final and pick the attribute from the called action (`deleteAction`, `bulkDeleteAction`), whatever
  the route name.
- New `LogVoter` decides `READ` on a `Log` subject: an entry of a node or a node-source needs `NodeVoter::READ_LOGS` on
  its node (`ROLE_ACCESS_NODES` or `ROLE_ACCESS_LOGS`, inside the user chroot but not on it; `ROLE_ACCESS_LOGS` without
  chroot when the node or node-source no longer exists), any other entry `ROLE_ACCESS_LOGS` or being its author. The
  back-office history pages keep their checks (`ROLE_ACCESS_LOGS`, `UserVoter::VIEW_HISTORY`,
  `NodeVoter::READ_LOGS`) and do not filter their lists entry by entry: nothing changes for projects overriding them.

### Node workflow

- `NodeVoter` decides new workflow attributes, with the roles the back-office already requires. Existing attributes and
  the back-office are unchanged.

  | Attribute | Requires |
  | --- | --- |
  | `PUBLISH`, `UNPUBLISH`, `ARCHIVE` | `EDIT_CONTENT` and `EDIT_STATUS` |
  | `UNDELETE` | `EDIT_CONTENT` and `DELETE` |
  | `MOVE` | `EDIT_SETTING`, and `CREATE` on the destination |
  | `TRANSTYPE` | `EDIT_SETTING` |
  | `EDIT_HOME` | `EDIT_SETTING`, refused to chrooted users |

- The new `NodeTransitionApplier` service applies a node workflow transition for an `Actor` (see
  [Node application services](#node-application-services)): `apply(Actor $actor, Node $node, string $transition)`, or
  `applyRecursively()` with the same arguments on a node and its descendants; `check()` votes the same way and returns
  the transition blockers without applying anything. On each node, it votes for the actor the attributes the workflow
  guards vote (`EDIT_CONTENT` and `EDIT_STATUS`, or `DELETE`; `EDIT_STATUS` and `DELETE` stay denied on the user chroot)
  plus the transition attribute. It then marks the transition as pre-authorized in the new
  `PreAuthorizedNodeTransitions` service (reset between requests), so that `NodeStatusGuardListener` does not vote again
  on the current token. `apply()` refuses a read-only actor, `Actor::system()` is not voted on, and locked nodes are
  still refused. Prefer `NodeStatusTransitioner`, which also flushes and dispatches the node events.

### Node application services

New Core services in `RZ\Roadiz\CoreBundle\Node` change nodes on behalf of an explicit actor, whatever the current
security token. The back-office and the `nodes:empty-trash` command use them; use them in your own controllers,
commands and message handlers instead of `NodeHandler` or hand-written workflow calls.

- **`RZ\Roadiz\CoreBundle\Security\Actor`** is who performs the operation: `Actor::fromToken($token)` for a security
  token, `Actor::system()` for console commands and imports (never voted on, never read-only). An `Actor` controller
  argument is resolved from the request token; an anonymous request is denied, never run as the system. Build it per
  request or message, never keep it in a service property.
- **Read-only actors**: an actor is read-only when its token carries the `rz_read_only` attribute
  (`Actor::READ_ONLY_ATTRIBUTE`) with a value other than `false`. It may call `check()`, and every writing method throws
  `ReadOnlyActorException` (403). Back-office sessions do not carry it and are writable.
- **`check()` then apply**: every service has a side-effect-free `check()` that votes the actor first
  (`AccessDeniedException`), then returns a `RZ\Roadiz\CoreBundle\Effect\CheckResult`: validation `violations`, planned
  `changes` by property path (`nodes/{id}/status`…) and non-blocking `warnings`. The writing method refuses read-only
  actors, runs the same checks (`ValidationFailedException` on violations), then writes in one
  `TransactionRunner::run()`: it flushes, dispatches the node events after the flush inside the transaction, and writes
  a history entry. External effects are sent after the commit.
- `ActorAuthorizationChecker` votes for an actor (`isGranted()`, `denyAccessUnlessGranted()`, `denyUnlessWritable()`)
  on its own token, never on the token storage.

| Service | Methods | Votes | Events after the flush |
| --- | --- | --- | --- |
| `NodeStatusTransitioner` | `check()`, `checkMany()`, `apply()`, `applyMany()` (`$actor`, node or nodes, transition, `$recursive = false`) | The transition attributes on every node touched, descendants included, before any write | `NodeDeletedEvent`, `NodeUndeletedEvent` for each given node |
| `TrashManager` | `check(Actor)`, `emptyTrash(Actor, ?int $limit = null): int` | `EMPTY_TRASH` | None |
| `NodeMoverService` | `check()`, `move()` (`Actor`, `Node`, `LeafMoveInput`) | `MOVE` on the node, `CREATE` on the new parent (`CREATE_AT_ROOT` without parent) | `NodePathChangedEvent`, `NodeUpdatedEvent`, `NodesSourcesUpdatedEvent` |
| `NodeDuplicatorService` | `check()`, `duplicate()` (`Actor`, source `Node`, `?LeafMoveInput $placement = null`; `duplicate()` also `bool $cleanPositions = true`) | `DUPLICATE` on the source, `CREATE` on the copy parent | `NodeCreatedEvent`, `NodeDuplicatedEvent` |
| `NodeCreator` | `check()`, `create()` (`Actor`, `NodeCreationInput`; `create()` also optional `$build` and `$events` closures) | `CREATE` on the parent (`CREATE_AT_ROOT` without parent); the status role when status or display flags differ from the defaults; `ROLE_ACCESS_TAGS` and `TagVoter::ATTACH` for a tag | `NodeCreatedEvent`, `NodesSourcesCreatedEvent` |
| `NodeUpdater` | `check()`, `update()` (`Actor`, `Node`, `NodeSettingsInput`); `addStackType()`, `removeStackType()` (`Actor`, `Node`, `NodeType`) | Changed fields only: `EDIT_STATUS` (`visible`, `hideChildren`, `locked`, `shadow`), `EDIT_HOME` (`home`), `EDIT_SETTING` (the others, stack types) | `NodePathChangedEvent`, `NodeVisibilityChangedEvent`, `NodeUpdatedEvent` |

- `NodeStatusTransitioner::apply()` is strict (a transition that is not enabled is a violation); `applyMany()` skips
  the nodes where it is not enabled. Publishing a node whose node-source has a past `unpublishedAt` gives a translated
  warning, shown by the back-office status pages.
- `TrashManager::emptyTrash()` removes up to `$limit` deleted root nodes (all when `null`) with their children and
  node-sources, and returns how many roots it removed. A deleted root whose subtree holds a user chroot stays in the
  trash: `check()` reports in `nodes/trash/count` how many deleted nodes there are and how many will stay, with one
  warning per kept root.
- `RZ\Roadiz\CoreBundle\Model\LeafMoveInput`, shared with folders and tags, takes the new parent and either a
  `position` or an `after` / `before` sibling, which must be another child of the new parent. A locked node, a parent or
  sibling that is not a node, and a move under the node itself or one of its descendants are violations.
- `NodeDuplicatorService` creates a draft copy, with its children, keeping the realms of its source, next to the source
  or at the given placement; a locked source is a violation. `NodeDuplicatedEvent` gains a `$cleanPositions` flag
  (default `true`): `NodeDuplicationSubscriber` only renumbers the copy siblings when it is true.
- `NodeCreationInput` takes the node type, translation, parent, title, tag, `pushToTop`, and optionally a new `Node`
  prepared by the caller (status and display flags).
- `NodeSettingsInput::fromNode()` builds the settings of a node: name, dynamic name, home, display and lock flags,
  children order and TTL. A node name already used by another node or URL alias is a violation on `nodeName`.
- Repositories and helpers: `AllStatusesNodeRepository::countDeleted(?array $ids = null)` and
  `findDeletedRoots(?int $limit = null, array $excludedIds = [])`, `UserRepository::findChrooted()`,
  `LeafMoveInput::createsCycle()`.

### Node-source application service

New Core service `RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesUpdater` changes the fields of a node-source, or removes
one translation of a node, for an `Actor`. It follows the contract of the
[node application services](#node-application-services) (votes first, `check()` then write, read-only actors refused,
one transaction, one history entry, external effects after the commit). The back-office node-source, SEO and
translation removal pages use it.

| Methods | Votes | Events |
| --- | --- | --- |
| `check()`, `update()` (`Actor`, `NodesSources`, `NodesSourcesInput`) | `EDIT_CONTENT` on the node-source; `NodeTypeFieldVoter::VIEW` on each node-type field sent; on changed values only, `EDIT_BASE_CONTENT` for base fields and the new references below | `NodesSourcesPreUpdatedEvent` before the flush, `NodesSourcesUpdatedEvent` after it |
| `checkRemoval()`, `remove()` (`Actor`, `NodesSources`) | `NodeVoter::DELETE` on the node-source | `NodesSourcesDeletedEvent` before the removal is flushed |

- **Input**: `NodesSourcesInput` is a merge-patch by field name, the base fields (`NodesSourcesInput::BASE_FIELDS`:
  `title`, `publishedAt`, `unpublishedAt`, `metaTitle`, `metaDescription`, `noIndex`) then node-type field names. A
  missing key keeps its value, `null` clears it; values are JSON values or their PHP form.
  `NodesSourcesInput::fromNodeSource()` reads the current values, documents, nodes and custom forms relations left out.
  An unknown field, `publishedAt` on a node-type that is not publishable (`unpublishedAt`: not unpublishable), or a
  universal field changed on a translation where universal fields are not edited is a violation. Hidden and
  children-nodes fields sent are ignored with a warning.
- **References**: only items newly referenced are voted: `READ` on unpublished nodes, `DocumentVoter::ATTACH` and
  `READ` on documents, `CustomFormVoter::READ` on custom forms, `UserVoter::VIEW` on users, `READ` on other
  many-to-many and many-to-one entities when a voter supports them (new
  `ActorAuthorizationChecker::denyAccessUnlessGrantedWhenVoted()`), the role of a role-aware explorer provider. A refused
  reference is the same violation as an unknown one.
- **Rules**: the new `NodeSourceFieldRules` checks `required` on the final state of every field the actor may view, or
  only on the fields sent when `NodesSourcesInput::$requiredOnSentFieldsOnly` is `true` (as the SEO form does). The
  other rules (item counts, text lengths, node-types allowed in a nodes field, choices, email, country, colour, JSON,
  YAML, hotspots) are only checked on changed values, so that existing contents can still be saved. Violation paths
  start with the field name.
- **Values**: the new `NodeSourceFieldDenormalizer` stores values as their setters do. Decimals are rounded half up to
  3 decimals, with at most 15 integer digits; date-time values are converted to the PHP default time zone, dates keep
  their day; impossible or relative dates (`2024-02-30`, `now`) are refused; `title` is trimmed, `metaTitle` and
  `metaDescription` are trimmed and `null` is saved as `''`.
- **Saving**: `update()` writes nothing, dispatches no event and logs nothing when no value changes. Otherwise both
  events are dispatched inside the transaction, and the history entry is
  `node_source.%node_source%.updated.%translation%`. Changing a nodes or custom forms field of a node with several
  translations gives a warning: these relations are shared by all translations.
- `CheckResult::$changes` holds JSON-compatible values by property path (`nodes/{id}/sources/{locale}/{field}`), lists
  of ids included, not only scalars.
- **Removal**: the last node-source of a node cannot be removed (violation). `NodesSourcesDeletedEvent` is still
  dispatched before the removal is flushed, while the node-source has its id, now inside the transaction.
  `AbstractSingleNodeTypeController` still dispatches it itself.
- `NodeSourceEditableFields` lists the node-type fields edited on a node-source: visible ones, universal fields only on
  the default translation or when the node has no default translation node-source. New
  `AllStatusesNodesSourcesRepository::hasDefaultTranslationSource(Node)` and `countByNode(Node)`.

### Node tags, realms, SEO, attributes, versions, node type and translation services

More Core services follow the contract of the [node application services](#node-application-services). Their events
are dispatched after the flush, inside the transaction, unless stated otherwise.

| Service | Does | Votes | Events |
| --- | --- | --- | --- |
| `Node\NodeTagger` | `setTags()` replaces the tags of a node; `applyMany()` links and unlinks tags on several nodes | `EDIT_TAGS` on each node, `TagVoter::ATTACH` on each newly linked tag | `NodeTaggedEvent` for each node whose tags changed |
| `Node\NodeRealmManager` | `join()` a realm (`root` inheritance by default), `leave()` it; joining twice or an unknown inheritance type is a violation | `EDIT_REALMS` on the node | `NodeJoinedRealmEvent`; `NodeLeftRealmEvent` before the removal is flushed |
| `Node\NodeSeoManager` | Adds, updates and removes the URL aliases of a node-source: slugified, not blank, at most 250 characters, not used by another alias or node name | `EDIT_BASE_CONTENT` on the node-source | `UrlAliasCreatedEvent`, `UrlAliasUpdatedEvent`, `UrlAliasDeletedEvent` |
| `Redirection\RedirectionManager` | Creates, updates and removes redirections from a `RedirectionInput` (unique query, type `301` or `302`) | `EDIT_BASE_CONTENT` on the target node-source, else `RedirectionVoter` `CREATE`, `EDIT` (before and after the change) or `DELETE`, and `NodeVoter::READ` on the target node-source | `PostCreatedRedirectionEvent`, `PostUpdatedRedirectionEvent`, `PostDeletedRedirectionEvent` (after the removal flush) |
| `Node\NodeAttributeManager` | Adds, sets (`AttributeValueInput`: value, realm), resets, removes and moves (`Model\PositionPlacement::first()`, `last()`, `before()`, `after()`) the attribute values of a node; checks values by type (at most 254 characters except dates, email, enum options); a node type that is not attributable or a placement next to another node's value is a violation | `EDIT_ATTRIBUTE` on the node | `NodesSourcesUpdatedEvent` when a value is set, nothing otherwise |
| `NodeSource\VersionReverter` | `versionInput()` previews a node-source version without touching the entity; `revert()` saves it with `NodesSourcesUpdater` as one update and a new version | `ROLE_ACCESS_VERSIONS`, then `NodesSourcesUpdater` votes on the restored values (`EDIT_BASE_CONTENT` only when a base field changes) | Those of `NodesSourcesUpdater` |
| `Node\NodeTranstyperService` | `transtype()` (`Actor`, `Node`, `NodeType`); the same node type or a node type without generated node-source class is a violation | `TRANSTYPE` | `NodesSourcesDeletedEvent` for each previous node-source before its removal, then `NodeUpdatedEvent` and `NodesSourcesUpdatedEvent` |
| `Node\NodeTranslatorService` | `translate()` (`Actor`, `Node`, `NodeTranslationInput` with `from`, `to`, `offspring`, and an optional closure called on each new node-source before the flush) | `TRANSLATE` on every translated node | `NodesSourcesCreatedEvent` then `NodesSourcesUpdatedEvent` (Solr indexes the new node-source) for each new node-source |

- `VersionReverter` only restores the values that differ from the current ones, and checks `required` on them only.
  Values that can no longer be edited (field removed, hidden, universal outside the translation where universal fields
  are edited, not viewable by the actor, publication date the node type does not manage) are skipped with a warning.
- `NodeTranstyperService::check()` writes nothing (`NodeTranstyper` wrote and deleted a test node and translation),
  and warns, per translation, about each value that will be lost, an `unpublishedAt` the new node type does not
  manage, and a node type not proposed under the parent node.
- A node type change now keeps the position, hotspot and crop alignment of the documents, and `unpublishedAt` when the
  new node type is unpublishable (`NodesSources::withNodesSources()` copies it). Code that persists
  `NodesSourcesDocuments` by hand before calling `NodeTranstyper` in the same unit of work must also add them to the
  node-source's `getDocumentsByFields()`: a usage missing from it can save the previous node-source again by cascade.
- `NodeTranslatorService` copies the node-source in `from`, else the default translation one, else the first one, and
  `check()` warns about this fallback. Without `offspring`, a node already translated into `to` is a violation; with
  it, existing node-sources are skipped, so that an interrupted translation can be resumed.
- Repositories: `AllStatusesNodeRepository::findByIds()`, `RealmNodeRepository::findByNode()`,
  `RedirectionRepository::findByNode()`, `AttributeValueTranslationRepository::findOneByValueAndTranslation()`,
  `UserLogEntryRepository::findVersionState()`.

### Back-office node pages

The back-office node pages use the services above. Apart from node-type admin controllers (see
[New votes in `AbstractSingleNodeTypeController`](#new-votes-in-abstractsinglenodetypecontroller)), they refuse the
same users as before; some answers and events change.

- Users granted the status or delete role but not `EDIT_CONTENT` on the node get a **403** on the status endpoint and
  on the delete, restore and publish-all pages (a 400 or a redirection with an error message before).
- Bulk deletion from node lists (node tree, search, nodes list) dispatches `NodeDeletedEvent` for each selected node;
  it dispatched none.
- `AbstractAdminWithBulkController::bulkAction()` alters all the selected items in one transaction: nothing is
  committed when one item fails, and the events dispatched by its callables are dispatched inside it. This applies to
  your own admin controllers extending it.
- Node-type admin bulk unpublish no longer fails on a draft node: it only clears its publication date.
- The node tree position endpoint refuses (422) a `prevId` / `nextId` that is not another child of the new parent.
- The duplicate page votes on display (403) and duplicates on submit. Node paste and duplicate answer 400 on a locked
  source (a 500 before).
- Node add, add-child and quick creation also dispatch `NodesSourcesCreatedEvent`.
- The settings form also dispatches `NodeVisibilityChangedEvent`, and shows the `check()` violations on its fields
  (node name already used…). Stack type changes dispatch `NodeUpdatedEvent`. The `visible`, `locked` and
  `hideChildren` toggles only dispatch events when the value changes.
- Emptying the trash (back-office page and `nodes:empty-trash`) keeps the deleted roots that hold a user chroot and
  shows a warning for each. `nodes:empty-trash` runs as `Actor::system()` in batches of 100 root nodes, one transaction
  per batch.
- `warning` flash messages are now shown as toasts, as `confirm` and `error` ones already were.
- The node-source and SEO forms save through `NodesSourcesUpdater` (see
  [⚠ Node-source forms](#-node-source-forms)): rule violations are shown on their fields and service warnings as warning
  flashes. Base fields posted without `EDIT_BASE_CONTENT` are ignored. Saving without any change dispatches no
  node-source event and writes no history entry.
- Both forms are logged once, by the service (`node_source.%node_source%.updated.%translation%`): the SEO form no longer
  logs `node.seo.updated` (it remains its confirmation message), and now dispatches `NodesSourcesPreUpdatedEvent` before
  `NodesSourcesUpdatedEvent`.
- Removing a translation goes through the service: its confirmation message and history entry now name the removed
  translation instead of the remaining one. Removing the last translation still answers 400.
- Node pickers (node explorer drawer, node-source reference fields, user chroot, webhook root node) list deleted nodes
  with a *Deleted* label. Saving such a form no longer drops values pointing at a node in the trash, a user chroot
  included.
- Bulk tag and untag (node tree, search, nodes list) dispatch `NodeTaggedEvent` for each node whose tags changed (they
  dispatched none), and vote every node before creating a missing tag. The node tags page only dispatches it when the
  tags change.
- Deleting a redirection from the node SEO page dispatches `PostDeletedRedirectionEvent` (it dispatched
  `PostCreatedRedirectionEvent`). The global redirections page also goes through `RedirectionManager` (see
  [Site configuration services](#site-configuration-services)).
- The node attributes page no longer saves empty value translations when it is displayed, shows the value rules on
  its fields, and logs attribute moves.
- Previewing a version (`?version=N` on the node-source page) no longer changes the node-source in memory; an unknown
  version is a 404. Restoring it shows the skipped values as warnings.
- The node type page votes `TRANSTYPE` instead of `EDIT_SETTING` (same users: `TRANSTYPE` requires `EDIT_SETTING`).
- The translate and node type pages show the service warnings (base translation fallback, lost values) as warning
  flashes once saved.

### Document and folder services

New Core services upload, embed, replace, edit, delete and file documents, and manage folders, for an `Actor`, with
the `check()` then apply contract of the [node application services](#node-application-services). The back-office uses
them ([reference][doc-document-services]).

- Each changed value is voted (`RENAME`, `TOGGLE_PRIVATE`, `EDIT_CREATION_DATE`, `ATTACH`…). Deleting a folder needs
  `DELETE` on each descendant; deleting a document also deletes its raw document.
- `DocumentUpdatedEvent`, `DocumentTranslationUpdatedEvent`, `DocumentInFolderEvent` and `DocumentOutFolderEvent` are
  dispatched after the flush, inside the transaction, the folder events only for documents actually changed.
  `DocumentDeletedEvent` is also dispatched by bulk deletions; reusing a file or media dispatches no
  `DocumentCreatedEvent`.
- Document files follow the transaction: a moved file is copied during the flush, the previous one deleted after the
  commit, the new copy deleted on rollback (new `DeferredEffects::onRollback()`). A replaced file always gets a new URL
  ([details][doc-document-files]).
- MIME types are detected from the file content, and a replaced file gets a new hash. An existing file or media is
  reused only if the actor may read it (and edit it): otherwise an upload creates a duplicate, an embed is denied (403).
- Back-office folder position endpoint: an unknown parent is a 404 (was moved to the root), a sibling outside the new
  parent a 422.
- Opening a document translation no longer creates it. Document and folder actions are logged by the services.

[doc-document-services]: https://docs.roadiz.io/developer/documents-system/application-services.html
[doc-document-forms]: https://docs.roadiz.io/developer/documents-system/application-services.html#back-office-forms
[doc-document-files]: https://docs.roadiz.io/developer/documents-system/application-services.html#stored-files-and-transactions
[doc-document-controllers]: https://docs.roadiz.io/developer/documents-system/application-services.html#back-office-controllers

### Tag services

New Core services create, edit, translate, move and delete tags, and restore tag translation versions, for an `Actor`,
with the `check()` then apply contract of the [node application services](#node-application-services). The back-office
uses them ([reference][doc-tag-services]).

- Creating votes `TagVoter::CREATE` on the parent (`ROLE_ACCESS_TAGS` at the root), moving `EDIT` and `CREATE` on the
  new parent, translating `EDIT` and `DocumentVoter::ATTACH` on each added document, deleting `DELETE` on each
  deleted tag.
- A tag with a locked descendant can no longer be deleted (the descendant used to be deleted); bulk deletions skip it.
- `TagCreatedEvent` and `TagUpdatedEvent` are dispatched after the flush, inside the transaction; `TagDeletedEvent`
  once per deleted tree, before the flush, bulk deletions included.
- Opening a tag translation no longer creates it: it is created on save.
- Back-office Ajax tag creation and bulk node tagging create missing tags with `TagManager::findOrCreateByPath()`,
  which checks every path first: an invalid path is a 422, or tags nothing ([details][doc-tag-paths]).

[doc-tag-services]: https://docs.roadiz.io/developer/tags-system/application-services.html
[doc-tag-forms]: https://docs.roadiz.io/developer/tags-system/application-services.html#back-office-forms
[doc-tag-controllers]: https://docs.roadiz.io/developer/tags-system/application-services.html#back-office-controllers
[doc-tag-paths]: https://docs.roadiz.io/developer/tags-system/application-services.html#creating-tags-from-a-path

### Site configuration services

New Core services manage settings, translations, webhooks and redirections for an `Actor`, with the `check()` then
apply contract of the [node application services](#node-application-services). The back-office and the
`translations:*` commands use them ([reference][doc-config-services]).

- `SettingManager` creates, edits and deletes settings and setting groups, imports and exports settings: votes
  `SettingVoter`, `READ` on a new group, `DocumentVoter::ATTACH` on a new document value.
- `TranslationManager` creates, edits, makes default and deletes translations: votes `TranslationVoter`
  (`MAKE_DEFAULT` included).
- `WebhookManager` creates, edits, deletes and triggers webhooks: votes `WebhookVoter`, and `NodeVoter::READ` on a new
  root node.
- `RedirectionManager` now also serves the global redirections page: a redirection to a node-source needs
  `EDIT_BASE_CONTENT` on it, or `RedirectionVoter` and `NodeVoter::READ` on it, on both pages. `ROLE_ACCESS_REDIRECTIONS`
  alone no longer edits a redirection to a node-source the user cannot read.

Behaviour changes:

- **Events**: `SettingCreatedEvent`, `SettingUpdatedEvent` and `PostDeletedRedirectionEvent` (global page) are
  dispatched after the flush (they were dispatched before); `TranslationDeletedEvent` before the removal flush (it was
  after), with the translation id. Setting groups and webhooks dispatch no event. The `translations:*` commands
  now dispatch the translation events.
- **Settings**: new values, and values of a retyped setting, are checked against their type (email, integer, decimal,
  date-time, JSON, YAML, choice, existing document). Values are never logged. The settings bag, the Doctrine result
  cache and a `CachePurgeRequestEvent` are cleared or sent after the commit, on every setting event
  (`SettingSubscriber`). Saving a document setting without a new file keeps its document (it was cleared).
- **Settings import**: checked first and saved in one transaction, with setting events and a single cache purge; a
  missing key keeps the stored value (description, visibility, type and default values were reset). File values were
  silently ignored before; exports still hold no value ([details][doc-config-import]).
- **Translations**: deleting one warns how many node-sources and tag, document and folder translations are deleted
  with it; with the Solr bundle, its locale documents are removed after the commit. A new locale must be one of
  `Translation::$availableLocales`.
- **Webhooks**: the secret is write-only, never displayed by the back-office (*Remove the secret* checkbox); the
  message type must be a configured one.
- Back-office actions on these entities are logged by the services, bulk deletions included.

[doc-config-services]: https://docs.roadiz.io/developer/site-configuration/application-services.html
[doc-config-forms]: https://docs.roadiz.io/developer/site-configuration/application-services.html#back-office-forms
[doc-config-controllers]: https://docs.roadiz.io/developer/site-configuration/application-services.html#back-office-controllers
[doc-config-import]: https://docs.roadiz.io/developer/site-configuration/application-services.html#import-export

### User and group services

New services manage users, groups and two-factor resets for an `Actor`, with the `check()` then apply contract of the
[node application services](#node-application-services): `UserManager` and `UserGroupManager` (Core),
`TwoFactorResetter` (`roadiz/two-factor-bundle`). The back-office and the `users:*` commands use them
([reference][doc-user-services]).

- Only roles and groups the actor holds can be given or taken away; a chrooted manager can only invite new users
  (no password, email or username set for others); a username cannot be another account's email, and conversely.
- Nobody deletes their own account (the system actor can). A refused bulk action or `users:inactive --purge` changes
  nothing.
- A user granted `USER_EDIT_SECURITY` resets another user's two-factor authentication from the user security page
  (`users:2fa:disable` too): logged, personal API tokens revoked, user emailed after the commit.
- Changes are logged by the services, `users:*` commands included. The `user.%name%.role_removed` message now
  receives the username (it received the role).

[doc-user-services]: https://docs.roadiz.io/developer/security/user-services.html
[doc-user-forms]: https://docs.roadiz.io/developer/security/user-services.html#back-office-forms
[doc-user-controllers]: https://docs.roadiz.io/developer/security/user-services.html#back-office-controllers

### Custom form and attribute services

New Core services manage custom forms and attributes for an `Actor`, with the `check()` then apply contract of the
[node application services](#node-application-services). The back-office uses them ([reference][doc-cfa-services]).

- `CustomFormManager` creates, edits, duplicates and deletes custom forms, configures their CRM webhook, creates, edits,
  orders and deletes their fields, and deletes and exports their answers: votes `CustomFormVoter` and
  `CustomFormAnswerVoter`.
- `AttributeManager` creates, edits and deletes attributes and attribute groups, imports and exports attributes: votes
  `AttributeVoter`, `READ` on a newly given group and `DocumentVoter::ATTACH` on each added document.
- Neither dispatches events. Changes and answer exports (with their number of answers) are logged by the services;
  logs and check results never hold answer values nor webhook configuration values.
- Delete checks warn about what goes too: answers, private attachments (files removed after the commit) and nodes
  losing a custom form, answer values of a field, node values of an attribute.
- The answer list of an unknown custom form is a 404. `custom-form-answer:prune` purges each custom form in one
  transaction.
- Custom form translations are opt-in: without translation rows, forms, answers, exports and webhooks are unchanged.
  Once translated, a form is rendered in the request translation (empty values fall back to the default one; choice
  values stay the same, only their labels change), new answers store their locale, the CSV export gets a trailing
  `locale` column, CRM webhooks a `_locale` metadata key, and notification emails use the recipients of the answer
  language.

[doc-cfa-services]: https://docs.roadiz.io/developer/forms/application-services.html
[doc-cfa-forms]: https://docs.roadiz.io/developer/forms/application-services.html#back-office-forms
[doc-cfa-controllers]: https://docs.roadiz.io/developer/forms/application-services.html#back-office-controllers
[doc-cfa-import]: https://docs.roadiz.io/developer/forms/application-services.html#import-export

### Deferred external effects

Webhook messages, reverse proxy and Cloudflare URL purges of node-sources, Solr indexing, realm inheritance and
document processing messages, and the email changed, password changed and welcome emails no longer leave before the
changes they depend on are committed.

- They wait in the new `RZ\Roadiz\CoreBundle\Effect\DeferredEffects` service (reset between requests) until the next
  Doctrine flush outside a database transaction or, failing that, the end of the request (`kernel.terminate`), console
  command or worker message.
- A flush that fails closes the entity manager: pending effects are then dropped instead of sent.
- Inside the new `TransactionRunner::run()` (explicit transaction; nested runs share the outermost one), effects run
  after the outermost commit and are dropped on rollback. Like `EntityManager::wrapInTransaction()`, a failed run
  closes the entity manager at every level: an outer run whose inner run failed fails too, and the rolled-back changes
  cannot be flushed later in the request. The outermost run refuses to start inside a database transaction it did not
  open (`LogicException`).
- Webhook throttling, `TooManyWebhookTriggeredException` and `lastTriggeredAt` are still handled right away; only the
  message waits, so a rolled-back trigger still consumes a rate limiter token.
- When the outermost COMMIT itself fails, its outcome is unknown: neither the deferred effects nor the rollback
  compensations of the run are executed, the failure is logged and rethrown.
- Cache-clearing requests (`CachePurgeRequestEvent`) are unchanged.
- An effect that throws is logged and does not prevent the others from running: a messenger transport failure no
  longer fails the request after the flush.
- Code that triggers these effects without any flush (dispatching node or document events by hand, then reading the
  messenger transport) sees them at the end of the request, or after calling `DeferredEffects::drain()`.
- Your own listeners that send messages, emails or HTTP requests on entity events can defer them the same way with
  `DeferredEffects::defer(\Closure $effect, ?string $key = null)` (effects with the same key run once). Build messages
  and read identifiers before deferring.
- The migrated services get a new optional `DeferredEffects` constructor argument (autowired; without it, effects are
  sent right away as before), and so do `RedirectionCacheSubscriber`, `NodesSourcesUrlsCacheEventSubscriber`,
  `CachedNodeOffspringEventSubscriber`, `TranslationSubscriber` and `RealmCacheInvalidationSubscriber` (see below).

#### Local caches cleared after the commit

The redirections cache (`RedirectionPathResolver::CACHE_KEY`), node-source URLs, node offspring, the Doctrine result
cache on translation changes and realm decisions are cleared after the commit when their event is dispatched inside
`TransactionRunner::run()`, right away otherwise, with the new
`DeferredEffects::afterCommit(\Closure $effect, ?string $key = null)` (effects with the same key run once, dropped on
rollback). Cleared before the commit, a concurrent request could cache again the state being replaced.

- Listeners running inside the transaction (after the flush, before the commit) still read the previous cached
  values.
- **Who**: projects with their own subscribers clearing a local cache on node, node-source, redirection, translation
  or realm events, now dispatched inside the transaction by the services and the back-office. **What to do**: clear
  through `afterCommit()`. Keep `defer()` for messages, emails and HTTP requests.

### Translated service messages

Core ships the translations of its own log, warning and violation messages (`messages` and `validators` domains), so
they are translated without the back-office bundle, which keeps its copies. Violations and warnings returned by Core
application services are translated in the current locale: code (or API clients) matching on their English text should
match on `messageTemplate`, the translation key or `propertyPath` instead.

### Stateless services

More services keep no state between two requests or Messenger messages of the same worker, after the 2.7.62 changes
(see [Long-running workers](#long-running-workers-since-2762)):

- The document factory is stateless: `AbstractDocumentFactory` (`DocumentFactory`, `PrivateDocumentFactory`) gains
  `createFromFile(File $file, ?FolderInterface $folder = null, bool $allowDuplicates = false)`, `createEmpty()` and
  `replaceFile(DocumentInterface $document, File $file)`. The previous stateful methods still work, their state is
  cleared between requests (see [Deprecations in 2.8](#deprecations-in-28)).
  - Core no longer calls `getFileName()`, `getDocument()` or `updateDocument()`: a factory subclass overrides
    `createFromFile()` / `replaceFile()` instead.
  - Embed and podcast finders (`createDocumentFromFeed()`) no longer use a folder set with `setFolder()`: attach the
    folder to the returned document.
- `NodeDuplicator` is a service: inject it and call `duplicate(Node $node)`. Constructing it with a node then calling
  `duplicate()` still works. It neither votes nor dispatches events: use `NodeDuplicatorService` (see
  [Node application services](#node-application-services)) to duplicate for a user.
- New `NodeFieldRelationWriter` service replaces the documents, nodes or custom forms of a node-type field
  (`replaceDocuments()`, `replaceNodes()`, `replaceCustomForms()`): prefer it to `setNodeSource()` / `setNode()` then
  `clean…` / `add…ForField()` on a shared handler.

## Optional `roadiz/api-bundle`

New optional bundle `RZ\Roadiz\ApiBundle\RoadizApiBundle`: an administration REST surface under `/api/admin/*` for
scripts, command-line clients, CI jobs and browser applications acting on behalf of a back-office user. Full reference:
[API Bundle documentation](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html).

### Installation

- Registering the bundle changes nothing until its administration surface is enabled: `roadiz_api.admin.enabled` is
  `false` by default and is a static value (environment variables are rejected). Your `security.yaml` can stay
  unchanged while it is disabled.
- Import its routes in `config/routes.yaml`; the loader returns no route while the surface is disabled:
  ```yaml
  roadiz_api:
      resource: .
      type: roadiz_api
  ```
- Run its migrations: they create the `api_tokens` (personal API tokens, `ON DELETE CASCADE` on `users`),
  `api_authorization_codes` (browser login), `api_user_preferences`, `api_views` (saved views), `api_inbox_entries`
  and `api_signals*` tables, even while the surface is disabled. They live in the
  `RZ\Roadiz\RoadizApiBundle\Migrations` namespace and must run after Core migrations:
  - the supported setup compares migrations **by class-name timestamp** (a comparator such as the development app's
    `App\Doctrine\ProjectVersionComparator`, set as the `Doctrine\Migrations\Version\Comparator` service in
    `doctrine_migrations.yaml`);
  - Doctrine's default comparator also runs them after Core migrations (the namespace sorts after
    `RZ\Roadiz\Migrations`), but it already runs your own `DoctrineMigrations` before Core's;
  - with another comparator, make sure the bundle's migrations still run after Core's.
- The bundle requires `league/commonmark`, and `nelmio/cors-bundle` for browser applications (see below).

### Enabling the administration surface

Set `roadiz_api.admin.enabled: true`, then add the `api_cli` and `api_admin` firewalls **before** the `api` firewall,
and their `access_control` rules before the `^/api` rules. The container does not compile when the surface is enabled
and `/api/cli/` and `/api/admin/` are not served by these firewalls as below (both stateless, User entity reloaded,
Core's `UserChecker`; `api_cli`: throttled `json_login` with the bundle handlers only; `api_admin`: personal tokens read
from the `Authorization` header only).

```yaml
security:
    firewalls:
        # …dev, api_login…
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
        - { path: ^/api/cli/, roles: ROLE_BACKEND_USER }
        # Signed preview URLs of private images: without this rule, previews answer 401
        - { path: ^/api/admin/documents/[0-9]+/preview$, roles: PUBLIC_ACCESS }
        - { path: ^/api/admin/, roles: ROLE_BACKEND_USER }
        # …^/api rules
```

Add the new `ROLE_ACCESS_SHARED_VIEWS` role (sharing saved views) under `ROLE_SUPERADMIN` in your
`config/packages/role_hierarchy.yaml`, and grant it to the groups that manage team views.

### Browser applications

A browser application served from another origin (a separate administration front-end) needs, in
`config/packages/roadiz_api.yaml` (static values, empty by default: nothing changes until set):

- `roadiz_api.admin.cors_allow_origins`: its exact origins. It requires `nelmio/cors-bundle` and overrides your
  `nelmio_cors` configuration for `/api/admin/*` and `/api/cli/*` only
  ([details](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#cors)).
- `roadiz_api.admin.web_redirect_uris`: its exact redirect URIs, to log in with the authorization code + PKCE flow.
  Their tokens (`createdFrom: web`) live `roadiz_api.admin.web_token_lifetime` hours (default 8, max 24)
  ([details](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#web-login)).

### Inbox and signals

The bundle schedules `inbox:purge` (daily) and `api:signals:evaluate` (every 5 minutes) with Symfony Scheduler: run a
Scheduler worker (`messenger:consume scheduler_default`) and the `async` transport. The purge deletes inbox entries
resolved for more than `roadiz_api.inbox.retention_days` days (default 90) and entries whose source no longer exists.
Roadiz sends no notification itself: handle `SignalRaisedMessage` in your project (for instance with Symfony Notifier)
to notify the recipients of a signal
([details](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#signals)). Inbox producers
(`InboxProducerInterface`, experimental) take sources with a single integer identifier; a migration renaming an entity
used as an inbox source must also update `api_inbox_entries.source_class`
([details](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#inbox)).

### Personal tokens

- `/api/admin/*` only accepts personal tokens (`Authorization: Bearer rzp_…`), never a JWT nor a session cookie.
- Issue one with `bin/console api:token:create <username> --name <name> [--expires <days>] [--read-only]`. The secret
  is shown once; only its SHA-256 hash is stored. `roadiz_api.admin.token_default_lifetime` (30 days) and
  `token_max_lifetime` (90 days) bound its lifetime.
- `POST /api/cli/token` exchanges a back-office user's password (and `_auth_code` when two-factor authentication is
  enabled) for a personal token (`createdFrom: password`), for command-line clients. Users without `ROLE_BACKEND_USER`
  get `403`; every credential or account failure gets the same `401` problem document.
- Command-line clients can also log in through the browser (authorization code with PKCE): the client opens
  `/rz-admin/cli/authorize`, the user approves it, and the client exchanges the code at `POST /api/cli/token/exchange`
  (`createdFrom: browser`). Without the `^/api/cli/token/exchange$` rule above, the exchange is denied (`401`).
- Back-office users can create a token from the `/rz-admin/cli/tokens` page (`createdFrom: page`), shown once, after
  typing their password again (accounts without a password: a sign-in of less than 5 minutes instead).
- Both pages use your back-office firewall (`main`) and its `^/rz-admin` rule, with no extra configuration. They
  require a full sign-in (not remember-me) of less than 15 minutes and refuse impersonated sessions.
- List and revoke your own tokens with `GET /api/admin/me/tokens` and `DELETE /api/admin/me/tokens/{id}`.
- Every issued token (console, CLI login) sends an email to its owner through Messenger (`ApiTokenIssuedMessage`, an
  `AsyncMessage`): run a worker on your `async` transport.
- Every token of a user is revoked when the `User` entity's password, email, `enabled` (disabling) or `locked`
  (locking) changes through Doctrine's unit of work (back-office, password reset, `users:password`, API), and when
  two-factor authentication is activated or disabled (new Core event `UserTwoFactorChangedEvent`, dispatched by
  `roadiz/two-factor-bundle`). Writes that bypass the unit of work (DQL or SQL updates of `users`) and account or
  credentials expiration dates do not revoke tokens: expired accounts are refused by the `UserChecker` instead.

### Conventions and limits

- Every operation flagged `roadiz_api.admin: true` (third-party ones included) follows the administration conventions,
  whatever your API Platform defaults: `application/problem+json` errors on `/api/admin/*` and `/api/cli/*`
  (authentication failures and unknown routes included), `Cache-Control: no-store, private`, null values serialized,
  `properties[]` field selection, and `page` / `itemsPerPage` pagination (bounded by the operation's
  `paginationMaximumItemsPerPage`, else 100).
- `/api/admin/*` is rate limited per user (`429` with `Retry-After`), with separate budgets: reads by the
  `roadiz_api_admin_read` limiter (sliding window, 600 requests per minute), writes (`POST`, `PUT`, `PATCH`, `DELETE`,
  `dryRun=1` included) by `roadiz_api_admin_write` (60 per minute). Raise them in your `framework.rate_limiter`
  configuration for imports, automations or functional test suites. They use the `cache.rate_limiter` pool
  (`cache.app` by default): share it between servers and workers.
- Two more limiters can be overridden in `framework.rate_limiter`: `roadiz_api_cli_exchange` (code exchange, 10 per
  minute per IP) and `roadiz_api_sudo` (password typed again, 5 per 15 minutes per user).
- `roadiz_api.admin.tree_max_nodes` (default 1000) bounds tree and export responses, and
  `roadiz_api.admin.preferences_max_size` (default 65536 bytes) the user preferences document: beyond, a `422`.

### Endpoints

The administration API contract is versioned on its own (`apiVersion`, returned by `GET /api/admin/me` and
`GET /api/admin/capabilities`); 2.8 ships contract `0.16.0`. Writes are limited to personal tokens, preferences, saved
views and their signals, inbox read states and bulk actions. See the
[endpoint reference](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#endpoint-reference).

| Family | Main endpoints |
| --- | --- |
| Current user and rights | `/api/admin/me`, `/api/admin/me/tokens[/{id}]`, `/api/admin/me/preferences`, `/api/admin/me/inbox[/{id}]`, `/api/admin/capabilities[?node={id}]` |
| Schema | `/api/admin/translations[/{id}]`, `/api/admin/node_types[/{name}]`, `/api/admin/node_types/{name}/fields/{field}/candidates`, `/api/admin/node_types/{name}/parents` |
| Nodes | `/api/admin/nodes[/{id}]`, `/api/admin/tree`, `/api/admin/nodes/{id}/tree`, `/api/admin/nodes/{id}/children`, `/api/admin/nodes/{id}/export`, `/api/admin/nodes/{id}/translation_diff`, `/api/admin/nodes/bulk/{action}` |
| Documents, folders, tags | `/api/admin/documents[/{id}]`, `/api/admin/folders[/{id}]`, `/api/admin/tags[/{id}]`, `/api/admin/{folders,tags}[/{id}]/tree`, `/api/admin/{folders,tags}/{id}/export`, `/api/admin/documents/{id}/preview`, `/api/admin/documents/bulk/{action}` |
| Usage | `/api/admin/{documents,nodes,tags,custom_forms}/{id}/usage` |
| Search and statistics | `/api/admin/search?search=`, `/api/admin/stats` |
| Listings and views | `/api/admin/listings`, `/api/admin/listings/{key}/facets`, `/api/admin/views[/{id}]`, `/api/admin/views/{id}/items`, `/api/admin/views/{id}/signal` |
| Reports | `/api/admin/reports`, `/api/admin/reports/{key}` |
| History and versions | `/api/admin/logs`, `/api/admin/{nodes,documents,folders,tags,translations}/{id}/logs`, `/api/admin/{nodes,node_sources,document_translations,tag_translations}/{id}/versions[/{version}]` |

Projects extend the surface with `AdminUsageContributorInterface`, `AdminSearchContributorInterface`,
`AdminLogScopeInterface`, `AdminVersionNormalizerInterface` and `AdminReportInterface` services, and with `AdminUsage`,
`AdminLog` and `AdminVersion` operations served by `AdminUsageProvider`, `AdminLogProvider` and `AdminVersionProvider`.
Reports vote and run for an explicit `Actor` (`ActorAuthorizationChecker`), and are called with a `$limit` of `0` to
count only. The experimental `AdminListingInterface`, `AdminFacetedListingInterface` and `AdminBulkActionInterface`
back listings, facets and bulk actions on your own entities
([details](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#listings)). When a migration renames an entity
class used by a listing, it must also update `api_views.resource_class`
([details](https://docs.roadiz.io/developer/optional-bundles/api-bundle.html#saved-views)).

Node items list each node-source with its `publishedAt` and `unpublishedAt` dates (`sources`), and node-source
versions return both in `data`.

## Deprecations in 2.8

| Deprecated | Use instead |
| --- | --- |
| Voting with a `Group` object as attribute (`is_granted(group)`) | `GROUP_EDIT` (group pages) or `GROUP_ASSIGN` (group choices), with the group as subject |
| `SolariumSubscriber::postFlush()`, `send()` and `reset()` | `DeferredEffects` (they delegate to it) |
| `AbstractDocumentFactory::setFile()`, `setFolder()`, `getFile()`, `getFolder()`, `getDocument()`, `updateDocument()` | `createFromFile($file, $folder, $allowDuplicates)`, `createEmpty()`, `replaceFile($document, $file)` |
| `NodeHandler::softRemoveWithChildren()`, `softUnremoveWithChildren()`, `publishWithChildren()`, `archiveWithChildren()` | `NodeStatusTransitioner::apply($actor, $node, $transition, recursive: true)` with `delete`, `undelete`, `publish` or `archive` |
| `NodeHandler::duplicate()` | `NodeDuplicatorService::duplicate($actor, $node)` |
| `UniqueNodeGenerator::generateFromDto()`, `generateFromRequest()`, `NodeControllerTrait::createNode()` | `NodeCreator::create($actor, new NodeCreationInput(…))` |
| `NodeControllerTrait::addStackType()` | `NodeUpdater::addStackType($actor, $node, $nodeType)` |
| `NodeTranslator::translateNode()` (dispatches `NodesSourcesCreatedEvent` before the flush) | `NodeTranslatorService::translate($actor, $node, new NodeTranslationInput($from, $to, $offspring))`, or `NodeTranslator::findBaseSource()` then `createSource()`, which neither vote, dispatch nor flush |
| `NodeTranstyper::transtype()` with `$mock = true`, the default (writes then deletes a test node and translation) | `NodeTranstyperService::transtype($actor, $node, $nodeType)`, or pass `$mock = false` |
| `FolderHandler::removeWithChildrenAndAssociations()` | `FolderManager::delete($actor, $folder)` |
| `FolderRepository::findOrCreateByPath()` (no access check, no runtime notice) | `FolderManager::findOrCreateByPath($actor, $path)` |
| `TagFactory::create()` (no access check nor event) | `TagManager::create($actor, new TagInput($name), $parent)` or `createMany($actor, $names, $parent)` |
| `TagHandler::removeWithChildrenAndAssociations()`, `removeAssociations()` | `TagManager::delete($actor, $tag)` |
| `TagRepository::findOrCreateByPath()` (no access check) | `TagManager::findOrCreateByPath($actor, $path)` |
| `TagTranslationDocumentType`, `TagTranslationDocumentsTransformer` | `TagTranslationType` bound to a `TagTranslationInput`, saved with `TagManager::updateTranslation($actor, $tag, $translation, $input)` |
| Rozier `VersionedControllerTrait` (reverts the managed entity to preview a version) | `VersionReverter`, `DocumentTranslationVersionReverter` or `TagTranslationVersionReverter` |
| `TranslationHandler::makeDefault()` (no access check, accepts an unavailable translation, no event) | `TranslationManager::makeDefault($actor, $translation)` |
| `GroupHandler::diff()` | `UserGroupManager::updateGroup($actor, $group, $input)` and `setGroupRoles($actor, $group, $roles)` |
| `SettingDocumentType` (stores the upload inside the form, without access check nor event, clears the value without file) | `SettingType` bound to a `SettingInput`, file uploaded with `DocumentUploader::upload()`, id saved with `SettingManager::update()` ([example][doc-config-document-settings]) |
| `AttributeDocumentType`, `AttributeDocumentsTransformer` | `AttributeType` bound to an `AttributeInput` (documents in its `attributeDocuments` field), saved with `AttributeManager::update($actor, $attribute, $input)` |
| Denormalizing attributes with `AttributeNormalizer` or `AttributeGroupNormalizer`, `AttributeNormalizer::PERSIST_NEW_ENTITIES` | `AttributeManager::import($actor, $json)` |
| `GroupNormalizer` (group denormalization) | `UserGroupManager::import($actor, $json)` |

[doc-config-document-settings]: https://docs.roadiz.io/developer/site-configuration/application-services.html#document-settings

The `NodeHandler`, `UniqueNodeGenerator`, `NodeControllerTrait`, `NodeTranslator` and `NodeTranstyper` methods and
parameter above trigger a deprecation notice and will be removed in 3.0: they vote on the current security token
through the workflow guards, or not at all.

# Upgrade to 2.7

- [⚠ Breaking changes and required actions](#-breaking-changes-and-required-actions)
- [Behaviour changes](#behaviour-changes)
- [Deprecations](#deprecations)

## ⚠ Breaking changes and required actions

### Dependencies and bundles

- Symfony dependencies are upgraded to 7.4.
- `api-platform/*` **4.2** minimum (`^4.2`) is required, for TypeInfo-based property metadata.
- The obsolete `roadiz/fonts-bundle` is removed, with the `getFontsFilesPath()` and `getFontsFilesBasePath()` methods of
  `RZ\Roadiz\Documents\Models\FileAwareInterface`.
- The `rezozero/liform-bundle` fork is replaced with the official `limenius/liform-bundle`. It ships no Symfony Flex
  recipe, so it is **not** auto-registered: add it to your `config/bundles.php`, or `cache:clear` fails with
  *"Parent definition `Limenius\Liform\Transformer\AbstractTransformer` does not exist"*:
  ```php
  Limenius\LiformBundle\LimeniusLiformBundle::class => ['all' => true],
  ```

### Database, commands and workers

- Run the Doctrine migrations: Core migrations drop `nodes.sterile`, and add `nodes.shadow`, the custom form webhook
  columns and `webhooks.secret` (since 2.7.38).
- **Run `bin/console documents:privatize:derivatives` once after upgrading** (`--dry-run` only lists the changes).
  - It makes private, and moves to the private storage, every public thumbnail or raw copy of a private document that
    no node-source, tag, attribute or setting uses, and purges the processed assets cache of the documents it made
    private. Running it again changes nothing.
  - It only lists, for a manual review, the derivatives also used elsewhere and the public documents linked to custom
    form answers.
  - Documents referenced only by a project entity are not detected as used: review the `--dry-run` output first.
- On standalone Solr cores (e.g. `solr-precreate`), **run `bin/console solr:init` then `bin/console solr:reindex`
  once** (see [Solr](#solr)).
- Password-reset confirmation emails are now sent asynchronously through Messenger: run a worker on your `async`
  transport.

### Configuration

- GraphQL is no longer served by Roadiz: the GraphQL entry point, GraphiQL and GraphQL Playground (including routes
  declared by your project) answer **404**, whatever your configuration.
  - Set `api_platform.graphql.enabled: false` in `config/packages/api_platform.yaml`.
  - Remove any GraphQL route from `config/routes.yaml`.
  - Remove non-empty `graphQlOperations` from your `config/api_resources/*.yml` files, or the whole API answers 500.
- Custom forms and the contact form return a constraint violation list in JSON format
  (`roadiz_core.useConstraintViolationList: true`). To use it, set `roadiz_core.customFormPostOperationName` to your
  custom form operation name.
- Remove `types: [WebResponse]` from the `WebResponse` resource in `config/api_resources/web_response.yml`
  (`shortName: WebResponse` already sets the JSON-LD `@type`). API Platform passes operation `types` down to nested
  objects, so every `AutoChildrenNodeSourceWalker` below the first level of `blocks` was typed `WebResponse`.
- Both `login_link` firewalls of the reference `config/packages/security.yaml` (`api` and `main`) now bind `password`
  into `signature_properties`, so a password change invalidates any outstanding login-link email. The `main` firewall
  link also uses `check_post_only: true`, like the API link: the emailed link opens a small "confirm sign-in" page that
  auto-submits a POST, instead of authenticating on a plain GET. Apply both to your own `security.yaml`.
- Recommended web server change: serve public SVG, HTML and XML documents from `/files/` with
  `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`, as the example
  `docker/nginx/conf.d/default.dev.conf` and `docker/frankenphp/Caddyfile` now do. Apply it to your own nginx or Caddy
  configuration.
- New optional role `ROLE_ACCESS_DOCUMENTS_PRIVACY`: declare it in your `config/packages/role_hierarchy.yaml` (e.g.
  under `ROLE_SUPERADMIN`) and grant it to the groups that should keep this permission. Once declared, only users
  granted with it can change whether a document is private in the back-office document form (the checkbox is
  read-only for others). Until it is declared, `ROLE_ACCESS_DOCUMENTS` still allows it.

### API clients and front-ends

- `POST /api/token` now rejects (401) a 2FA-enabled account authenticating with username and password only: a valid
  TOTP or backup code must be sent as an additional `_auth_code` field in the request body. Update any API client
  (mobile app, SPA, script) authenticating a 2FA-enabled user. Accounts without 2FA are unaffected.
- `POST /api/users/signup` with an already registered email returns the same success response as a fresh signup
  instead of a 422 identifying the email as taken. The existing account holder gets a "someone tried to sign up with
  your email" notification with a password-reset link. Signup forms relying on that 422 must rely on this email instead.
- Users referenced by node-source fields (e.g. a `User` many-to-one or many-to-many field) no longer expose
  `pictureUrl`, `groupNames`, `locale` nor their API IRI (`@id`, or the IRI-only reference), whatever the serialization
  groups declared in your `config/api_resources/*.yml` (`user` group included). Fields from groups you added on purpose
  (`human`, `user_personal`, `user_public`) are kept. Set `roadiz_core.exposeNodesSourcesUsersData: true` to restore
  the previous output.
- Tree-walker `children` (any `RZ\TreeWalker\WalkerInterface`, including your own walkers) no longer get a random `@id`
  skolem IRI (`/api/.well-known/genid/…`): the same content always serializes to the same JSON, cacheable by content
  (ETag). If your project exposes walkers in an array property (e.g. `CommonContent::$menus`), give it
  `#[ApiProperty(genId: false)]` **and** type its elements with your concrete walker class, otherwise top-level walkers
  still get a skolem IRI:
  ```php
  /** @var array<string, MenuNodeSourceWalker>|null */
  #[ApiProperty(genId: false)]
  public ?array $menus = null;
  ```
- Document `altSources` items (entities and DTOs) are normalized with the new minimal `document_source` group (since
  2.7.52): only `mimeType`, `type`, `relativePath` and `publicUrl` remain, as sources only differ by encoding.
  `imageWidth`, `imageHeight`, `mediaDuration`, `hotspot`, `alt`, `embedId`, `embedPlatform`, `imageAverageColor` and
  `processable` are no longer exposed on sources.
- Nodes and node-sources gated by a DENY-behaviour `Realm` are excluded from every API read path (`GET /api/nodes`,
  `/api/nodes_sources`, `/api/pages/{id}`, `/api/articles`, etc.), not only from `GET /api/web_response_by_path`.

### PHP code

- `FolderNormalizer`, `DocumentNormalizer`, `DocumentSourcesNormalizer`, `TagTranslationNormalizer`,
  `CustomFormNormalizer`, `AttributeValueNormalizer`, `NodesSourcesPathNormalizer` and `NodesSourcesTypeNormalizer`
  classes are removed from `RZ\Roadiz\CoreBundle\Serializer\Normalizer` (their service ids remain as deprecated
  aliases, see [Serialization](#api-responses-and-serialization)). Code type-hinting or instantiating them must use the
  matching `RZ\Roadiz\CoreBundle\Serializer\Enricher` class.
- `NodeSourceWalkerContext` requires a new `NodeTypeClassLocatorInterface` service in its constructor.
- `Node::sterile` property and `Node::isSterile()` method are removed.
- Deprecated `Node` status constants are removed in favor of the `NodeStatus` enum.
- Interface **setter** methods return `static` instead of `self`, for fluent interfaces in subclasses. Update your
  method signatures if you implement `AttributeValueInterface`, `AttributeValueTranslationInterface`,
  `BlocksAwareWebResponseInterface`, `ContextualizedDocumentInterface`, `DateTimedInterface`,
  `EntityListManagerInterface`, `LeafInterface`, `PositionedInterface` or `RealmsAwareWebResponseInterface`.
- `AbstractDocumentFinder::findVideosWithFilename()` and `findAudiosWithFilename()` now return arrays (since 2.7.52).
- `NodeVoter::EDIT_CONTENT` now grants access to a chrooted user's chroot node itself. Review your own `EDIT_CONTENT`
  checks (controllers, templates, API operations): use the new `NodeVoter::EDIT_BASE_CONTENT` attribute for actions
  that must exclude the user chroot (see [Nodes](#nodes)).
- Since 2.7.38, outbound webhooks and reverse-proxy (Varnish) and Cloudflare purges shared the private-network-blocking
  `HttpRequestMessage`: purges to a private host (`http://varnish`, a Docker IP) failed silently. Since 2.7.57, core
  purges dispatch the new `CachePurgeHttpRequestMessage`, handled with the raw `http_client`; `HttpRequestMessage` and
  `HttpRequestMessageInterface` keep the private-network guard.
  - If you dispatch `HttpRequestMessage` yourself to a host from your own configuration, switch to
    `CachePurgeHttpRequestMessage`. Never build it from a user-supplied URI.
  - A Node.js worker reading the `async` transport must also accept this new message type.
- Custom `solr:init` subscribers should print benign messages with `writeln()` or `note()`: a warning now makes
  `solr:init` fail. `AbstractSolrInitializationSubscriber` calls `/solr/{name}/schema` instead of
  `/api/collections/{name}/schema` and gains a protected `isFilter()` method.

### Back-office customizations

- The back-office node tree and node explorer are restricted to the user's chroot. A chrooted user can no longer
  browse the tree outside it, and the node explorer only lists nodes inside the chroot plus **published** nodes outside
  it (a shared published page can still be referenced, an unpublished one cannot). Node reference fields refuse newly
  added unpublished nodes outside the chroot; existing references to them are kept and shown as anonymous items. For
  chrooted users, the node explorer search uses the database instead of Solr.
- Twig front-end pages routed by `NodeRouter` (home page included) now apply DENY-behaviour realms like
  `GET /api/web_response_by_path`: a visitor the realm does not grant gets a 401 with the realm `WWW-Authenticate`
  challenge before your controller runs (`NodesSourcesRealmSubscriber`).
  - Controllers that only denied access have nothing to do.
  - Controllers that answered a denied visitor themselves (password form, redirection to a login page) are no longer
    called for that visitor: handle `UnauthorizedHttpException` in a `kernel.exception` listener for
    `cmf_routing_object` routes, or switch the realm to `hide_blocks`/`none` and keep the check in the controller.
  - If a project deliberately rendered a DENY-realm page to everyone, switch that realm to another behaviour.
- Back-office actions `nodesRemoveStackTypePage`, `customFormsDuplicatePage` and `documentsRandomPage` only accept
  `POST` requests with a CSRF token. If your project links to these routes or overrides their templates, use a `POST`
  form with `csrf_token('remove_stack_type')`, `csrf_token('custom_form_duplicate')` or `csrf_token('document_random')`
  in a `_token` field.
- The back-office document upload endpoint (`DocumentController::uploadAction`) requires a valid CSRF token again. The
  built-in Dropzone uploader already sends one in the ajax token header; only a custom uploader built directly against
  this endpoint needs updating.
- `review`, `reject` and `unarchive` node workflow transitions now require `NodeVoter::EDIT_STATUS`.

### Tree-walker and `WebResponse` performance (since 2.7.52)

Tree-walker normalization no longer issues one query per walker item and per documents, nodes reference or URL alias.
`WebResponse` blocks are prefetched automatically by the new `NodesSourcesPrefetcher`. See
[Avoid N+1 queries in tree-walkers][doc-walkers-n1].

[doc-walkers-n1]: https://docs.roadiz.io/developer/api/web_response.html#avoid-n-1-queries-in-tree-walkers

- Regenerate node-source entities (`bin/console generate:nsentities`) to get the new `set{Field}Dtos()` documents
  setters. Until then, documents fields are not prefetched: no error, but a warning is logged on cache warmup.
- If you extend `WebResponseOutputDataTransformer` with your own constructor, forward its new optional
  `$nodesSourcesPrefetcher` argument. Classes using `BlocksAwareWebResponseOutputDataTransformerTrait` directly must
  override `getNodesSourcesPrefetcher()`. Otherwise blocks are not prefetched.
- Call `NodesSourcesPrefetcher::prefetchWalkers()` in your `GetCommonContentController` for menus and footers walkers.
- Review `document_folders` in your `common_content` serialization groups: `DocumentDtoNormalizer` then loads the full
  `Document`, its folders and their translations (3 queries per document). Keep it only if API consumers read
  `folders` on common content documents.
- Nodes reference fields are prefetched through the generic `NodesSourcesRepository`, with the same publication, Realm
  and allowed node-types filters as generated getters. If you override `findByNodesSourcesAndFieldNameAndTranslation()`
  in a node-type repository to add your own filters, they are bypassed for prefetched fields: filter the result in your
  node-source getter instead.
- Tree-walker definitions using `NodeSourceDefinitionTrait::getQueryBuilder()` now fetch-join URL aliases. If your own
  definition paginates this query builder (`setMaxResults()`), a node-source with several URL aliases takes several
  rows.
- `GetWebResponseByPathController` now switches locale-aware services to the resolved item locale. Projects that worked
  around it in a `WebResponseDataTransformerInterface` decorator (calling
  `TranslatableListener::setTranslatableLocale()`) can remove it.

## Behaviour changes

These changes need no action unless your project relies on the previous behaviour.

### Accounts and authentication

- `UserChecker` checks whether an account is enabled after the password is verified (`checkPostAuth()`), no longer
  before (`checkPreAuth()`). On `POST /api/token` and the back-office login, a wrong password gets the same
  "Invalid credentials." answer for a disabled account as for an enabled one; a disabled account with the right
  password is still refused with its dedicated message. Switching to a disabled user (`_su`) is refused too.
- `POST /api/token` for a 2FA-enabled account requires `_auth_code` (see
  [API clients and front-ends](#api-clients-and-front-ends)): Scheb 2FA is session-based and could not run on the
  stateless `api_login` firewall.
- New rate limiters, pre-configured by their bundles: `password_request_email` (`RoadizUserBundle`) caps
  password-reset requests per targeted email address, in addition to the existing per-IP limiter; `two_factor_login`
  (`RoadizTwoFactorBundle`, applied as soon as the bundle is enabled) throttles the `2fa_login_check` step. Each bundle
  prepends its `framework.rate_limiter` entry and its own cache pool (`cache.password_request_email_limiter`,
  `cache.two_factor_login_limiter`), so the container compiles without project changes. Declare a limiter or a pool of
  the same name to override the default (project config takes precedence):
  ```yaml
  # config/packages/framework.yaml — optional, only to override the bundled defaults
  framework:
      rate_limiter:
          password_request_email:
              policy: 'fixed_window'
              limit: 5
              interval: '1 hour'
              cache_pool: 'cache.password_request_email_limiter'
          two_factor_login:
              policy: 'token_bucket'
              limit: 5
              rate: { interval: '1 minutes', amount: 5 }
              cache_pool: 'cache.two_factor_login_limiter'
  ```
- Whenever a user email changes (own profile, back-office user form, API, console command…), the previous address
  receives a notification email (`@RoadizCore/email/users/email_changed_email.*.twig`) once the change is saved. It
  does not show the new address. No email is sent on account creation or when the email stays the same.
- OpenID Connect id_token signatures are now verified (`SignedWith` constraint), and a token asserting
  `email_verified: false` is rejected. Review your IdP's JWKS endpoint and key rotation if you use OpenID login.

### Users and groups

- A chrooted user manager can no longer change another user's email nor username (read-only fields; the password field
  is already hidden since 2.7.58). Its own email and username stay editable, and unchrooted managers are unaffected. The
  form recognizes the current user's own account by entity id, no longer by username or email.

### Nodes

- Chrooted users can edit their chroot content: `NodeVoter::EDIT_CONTENT` grants access to the user chroot itself, no
  need for a neutral parent node anymore. On the chroot, the new `NodeVoter::EDIT_BASE_CONTENT` attribute locks the
  node-source title, publication dates and URL aliases (SEO page), and the new `NodeVoter::TRANSLATE` attribute
  prevents creating new translations.
- Back-office node creation forms only show the *visible* and *hide children* checkboxes to users allowed to edit node
  statuses (`ROLE_ACCESS_NODES_STATUS`), like status, locked and shadow; other users create nodes with the default
  values (visible, children shown). The form asks `NodeVoter::EDIT_STATUS` on the new node's parent before showing
  these fields, so a project voter overriding `EDIT_STATUS` is honoured; creating at root or directly under the user's
  chroot still only requires `ROLE_ACCESS_NODES_STATUS`.
- The node settings form no longer shows the "home" checkbox to chrooted users (`NodeController::editAction`, whatever
  the configured `roadiz_rozier.node_form`): only users without chroot can choose the home page.
- Duplicating a node (`NodeDuplicator`, used by the back-office duplicate and paste actions) copies the realms attached
  to the original node and its duplicated children. Back-office duplication also requires `NodeVoter::CREATE` on the
  original node's parent, or `NodeVoter::CREATE_AT_ROOT`, like pasting already did.
- `UniqueNodeGenerator::generateFromDto()` (back-office node creation, `POST /rz-admin/nodes/create`) requires
  `ROLE_ACCESS_TAGS` when a tag is given, and refuses the creation otherwise. `UniqueNodeGenerator::generate()` is
  unchanged and performs no access check (fixtures, project code).

### Realms

- DENY-behaviour realms apply to every API read path (see [API clients and front-ends](#api-clients-and-front-ends)) and
  to Twig pages (see [Back-office customizations](#back-office-customizations)).
- `GET /api/web_response_by_path` keeps answering 401 with a `WWW-Authenticate` challenge for a realm-protected page,
  including the home page (`/`, `/{locale}`), which no longer answers 404 (new
  `NodesSourcesRepository::findOneHomeByTranslation()`).
- System reads through `AllStatusesNodesSourcesRepository` (universal fields duplication, `nodes:force-universal`,
  translation, reverse-proxy purge, URL path aggregation) are not filtered by realms, so the CLI and Messenger workers,
  where no user is authenticated, still see gated node-sources.
- Cleaning realm inheritance (`CleanRealmNodeInheritanceMessage`, sent when a node leaves a realm or is updated) no
  longer removes a realm still given by a `root` realm node: it does nothing while one of the node ancestors holds the
  realm as `root`, and keeps descendant nodes holding it as `root` along with their own descendants.
- Only superadmins can set a realm serialization group in the back-office realm form (read-only for other realm
  managers), and realms they create no longer get a group derived from their name.

### Documents and uploads

- Document uploads (back-office and public custom-form fields) reject a denylist of web-executable file extensions
  (`.php`, `.phtml`, `.html`, `.js`, `.htaccess`, etc., see `AbstractDocumentFactory::getForbiddenFileExtensions()`).
  SVG uploads are sanitized server-side before storage.
- Back-office document downloads (`DocumentHandler::getDownloadResponse()`) always send
  `X-Content-Type-Options: nosniff`. Only passive types (raster images, audio, video, PDF, plain text) are served
  inline; any other type (HTML, SVG, XML…) is sent as an attachment with `Content-Security-Policy: sandbox`, even when
  inline display is requested.
- Documents attached to custom form answers, and every document derived from them (thumbnails, raw originals), also
  require `ROLE_ACCESS_CUSTOMFORMS` in the back-office (download, preview, edit, adjust, bulk and folder downloads). No
  derived document is created for them anymore, and an uploaded file is never merged with an existing private document.
  A private document that the previous deduplication linked to an answer by mistake becomes inaccessible without this
  role (see `documents:privatize:derivatives` in [required actions](#database-commands-and-workers)).
- Deleting a custom form answer, a custom form field or a whole custom form deletes the private documents attached to
  it, with their thumbnails and raw originals (`CustomFormAttachmentRemoveSubscriber`), unless another answer, a
  node-source, a tag, an attribute or a setting still uses them. Public documents linked to an answer are kept.
  `custom-form-answer:prune` also keeps the documents still used elsewhere, and deletes their thumbnails.
- Private PDF and video documents no longer get a thumbnail (private thumbnails were never displayed). Existing private
  thumbnails are kept.
- Audio and video custom form attachments get their duration and dimensions extracted again (still without thumbnail).
- Every document privacy change is logged through `LogTrail`, like other back-office document actions.
- Deleting a back-office folder requires `ROLE_ACCESS_DOCUMENTS_DELETE`, like deleting a document; the delete buttons
  are hidden for other users.
- The back-office document usage page only lists the node-sources the user can read (`NodeVoter::READ`: chrooted users
  only see usages inside their chroot).
- Document alternative sources (since 2.7.52): `AbstractDocumentFinder::findVideosWithFilename()` and
  `findAudiosWithFilename()` (used by `altSources`, video and audio Twig renderers and back-office preview) only return
  documents of the same type: an `audio/ogg` file is no longer a video source. Video sources accept `.m4v` and no longer
  `.avi` (not playable in browsers, and `video/x-msvideo` was never a Roadiz video). Audio sources accept `.oga`,
  `.opus`, `.flac` and `.weba`. `audio/opus` and `audio/x-flac` are recognized as audio documents.
- `DocumentDto` alternative sources (since 2.7.52): with `roadiz_core.useDocumentDto` enabled, local video and audio
  `DocumentDto` normalized with the `document_display_sources` group expose `altSources`, like `Document` entities, each
  fetched in one query per document without hydrating entities. Sources are looked up with
  `AbstractDocumentFinder::VIDEO_SOURCE_EXTENSIONS` / `AUDIO_SOURCE_EXTENSIONS` in
  `DocumentRepository::findDtoByFilenames()`: a custom `DocumentFinderInterface` implementation is not used for DTOs.

### Back-office

- Redirections after a form (`referer` parameter) only follow local paths: values starting with `//` or `/\`, or
  holding a control character, are ignored.
- Translate assistant endpoints (`translateAssistantTranslate`, `translateAssistantRephrase`) require
  `ROLE_BACKEND_USER` and only accept same-origin browser requests (`Sec-Fetch-Site: same-origin`, or a matching
  `Origin` header when the browser sends no Fetch Metadata).
- CSV exports (custom form answers, nodes, search results) prefix cells starting with `=`, `+`, `-`, `@`, tab or
  carriage return with a single quote, so that spreadsheets display them as text. Set
  `roadiz_rozier.csv_encoder_options.csv_escape_formulas: false` to restore raw values.
- `CustomForm.color` values are validated with an anchored hex-color regex and escaped in the back-office list template.
- Sidebar bookmarks are configurable with `roadiz_rozier.bookmarks`.
- The project admin logo is configurable in `config/packages/roadiz_core.yaml`:
  ```yaml
  roadiz_core:
      projectLogoUrl: '%env(string:APP_PROJECT_LOGO_URL)%'
  ```
- New `RZ\Roadiz\RozierBundle\EntityThumbnail\EntityThumbnailProviderInterface` system to get a thumbnail URL for any
  Roadiz entity.
- Roadiz can integrate with external translation services to translate Markdown fields automatically.
- Roadiz Core and Rozier bundles map their routes with attributes.
- Back-office explorer providers can require a role by implementing the new optional
  `RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface` (`getRequiredRole()`). Other providers still only
  require `ROLE_BACKEND_USER`; built-in providers are unchanged.

### API responses and serialization

- API Platform responses to a request carrying an `Authorization` header (JWT, realm password…) are sent with
  `Cache-Control: private` and without `s-maxage`, whatever the `cache_headers` configuration, so that no shared cache
  or CDN stores them. Anonymous responses keep their public cache headers.
- API Platform's `NotFilter` respects the same `isPropertyEnabled()` allowlist as other filters (parity with
  `IntersectionFilter`): filtering on a non-searchable property is a no-op.
- Core API Platform item normalizer decorators are replaced by `NormalizationEnricherInterface` services run by a single
  `EnrichingItemNormalizer` (since 2.7.51). Each decorator added a layer to every `supportsNormalization()` call, which
  cost about 10% of uncached API request time on block-heavy pages: migrate your own decorators to enrichers to get the
  same gain (see [Deprecations](#deprecations) and
  [Enriching normalized items](https://docs.roadiz.io/developer/api/serialization.html#enriching-normalized-items)).
  - Projects decorating the deprecated normalizer services keep working; to change a core enrichment, decorate or
    replace the matching enricher in `RZ\Roadiz\CoreBundle\Serializer\Enricher`.
  - Core enrichments all run before any project decorator. Before, `NodesSourcesTypeNormalizer` (decoration priority
    -10) ran after project decorators with a higher priority.
  - Nested documents and folders (`document_folders`, `tag_documents`, `attribute_documents`,
    `document_display_sources` groups) are normalized through the Serializer, so project decorators and enrichers apply
    to them too.
  - JSON key order may change for keys added by enrichers. There is no semantic impact, but snapshot tests may need
    updating.

### Webhooks and outbound HTTP

- `Webhook` entities have an optional `secret` field: when set, outbound webhook POSTs carry an
  `X-Roadiz-Signature: sha256=<hmac>` header (HMAC-SHA256 of the raw JSON body), so receivers can verify the payload
  came from this instance. Webhooks without a secret send no header.
- Outbound webhooks go through the private-network-blocking HTTP client already used by media finders (see
  `CachePurgeHttpRequestMessage` in [PHP code](#php-code) for cache purges).
- Embed and podcast feed fetches (`AbstractEmbedFinder`, `AbstractPodcastFinder`) are capped at a 5MB response size and
  a timeout.

### Custom-form webhooks

- A submitted custom form can be dispatched automatically to external systems (CRMs or any HTTP endpoint).
- Submissions emit a `CustomFormAnswerSubmittedEvent`, which dispatches a `CustomFormWebhookMessage` through Symfony
  Messenger, idempotent per `CustomFormAnswer` id. It is not an `AsyncMessage`: route it to your `async` transport
  to send it in the background and retry it on failure.
- Built-in providers: Brevo, Mailchimp, HubSpot, Zoho CRM and generic HTTP; you can plug in custom providers.
- Provider settings and field mapping (form fields to provider-specific fields) are configured per form in the admin UI.

### Solr

- `solr:init` supports standalone Solr cores (e.g. `solr-precreate`), not only SolrCloud. Before, it reported success
  on a standalone core but applied nothing: the core kept Solr's default `frenchLightStem` schema (see
  [required actions](#database-commands-and-workers)).
- French stemming is configurable with `roadiz_solr.schema` (`french_stemmer`, `ascii_folding`,
  `french_stemmer_overrides`), defaulting to `frenchMinimalStem`. SolrCloud collections already initialized keep the
  same schema with the default configuration: no action needed unless you change `roadiz_solr.schema`.
- `solr:init` returns a failure exit code when the core or collection cannot be reloaded (e.g. it does not exist) or
  when any initialization subscriber prints a warning (schema API error, missing field type).
- See [Initializing the Solr schema][doc-solr-schema].

[doc-solr-schema]: https://docs.roadiz.io/developer/optional-bundles/solr-bundle.html#initializing-the-solr-schema

### Long-running workers (since 2.7.62)

Services no longer keep request state between two requests or Messenger messages handled by the same kernel
(FrankenPHP worker mode, or any runtime that reuses the kernel). No configuration change is required.

- Node repositories reset their status flags (`setDisplayingNotPublishedNodes()`, `setDisplayingAllNodesStatuses()`)
  between requests, and `NodeRepository::findOneWithoutSecurity()` restores them before returning. Code relying on a
  flag left by an earlier request must set it explicitly, or inject `NotPublishedNodeRepository`,
  `AllStatusesNodeRepository`, `NotPublishedNodesSourcesRepository` or `AllStatusesNodesSourcesRepository`. A generated
  repository that is not autoconfigured must be tagged `kernel.reset` (method `reset`).
- JWT users are built from each token's payload: the `lexik_jwt` user provider no longer caches users by identifier.
- Loggable versions read the user at flush time: the `Gedmo\Loggable\LoggableListener` service uses
  `RZ\Roadiz\CoreBundle\Doctrine\Loggable\LoggableListener` (username set with `setUsername()`, else the user of
  the security token, else none). `LoggableSubscriber` is deprecated and no longer subscribes to any event.
- Settings and node-type decorators are reloaded on the first use of each request; the document URL generator, Solr
  search handlers and back-office controllers are reset between requests. A subclass of `AbstractSearchHandler`,
  `AbstractAdminController` or a controller using `VersionedControllerTrait` that declares its own `reset()` must keep
  `public function reset(): void` and call `parent::reset()`.
- Realm decisions are cached with a `realms` tag and invalidated as soon as a realm, its nodes or its users are saved
  (they were cached up to 2 hours). `RealmResolver` now takes a `Symfony\Contracts\Cache\TagAwareCacheInterface`
  (autowired to `cache.app.taggable`).

## Deprecations

| Deprecated | Use instead |
| --- | --- |
| `AbstractPathNormalizer` and item normalizer decorators (since 2.7.51) | `NormalizationEnricherInterface` services, run by `EnrichingItemNormalizer` |
| Service ids `FolderNormalizer`, `DocumentNormalizer`, `DocumentSourcesNormalizer`, `TagTranslationNormalizer`, `CustomFormNormalizer`, `AttributeValueNormalizer`, `NodesSourcesPathNormalizer`, `NodesSourcesTypeNormalizer` (class-named ids in `RZ\Roadiz\CoreBundle\Serializer\Normalizer`) and `roadiz_core.serializer.normalizer.{folder,document,document_sources,tag,custom_form,attribute_value,nodes_sources_path}.json` | Now aliases of the `EnrichingItemNormalizer` services: decorate or replace the matching enricher in `RZ\Roadiz\CoreBundle\Serializer\Enricher` |
| `LoggableSubscriber` (since 2.7.62) | Nothing: the `Gedmo\Loggable\LoggableListener` service reads the token at flush time |


# Upgrade to 2.6

- [⚠ Breaking changes](#-breaking-changes)
- [Upgrade your composer.json](#upgrade-your-composerjson)
- [Remove Roadiz CompatBundle](#remove-roadiz-compatbundle)
- [Upgrade you project code base for Symfony 7.3](#upgrade-you-project-code-base-for-symfony-73)
- [Upgrade your Messenger configuration with Scheduler](#upgrade-your-messenger-configuration-with-scheduler)
- [Upgrade your API Platform configuration](#upgrade-your-api-platform-configuration)
- [Enable new DocumentDto](#enable-new-documentdto)
- [Upgrade your Roadiz roles hierarchy](#upgrade-your-roadiz-roles-hierarchy)
- [Upgrade your Roadiz Core bundle configuration](#upgrade-your-roadiz-core-bundle-configuration)
- [Upgrade your captcha protected Form types](#upgrade-your-captcha-protected-form-types)
- [Upgrade your Mailer configuration](#upgrade-your-mailer-configuration)
- [Upgrade your email templates](#upgrade-your-email-templates)
- [Upgrade your Solr configuration](#upgrade-your-solr-configuration)
- [Upgrade rezozero/intervention-request-bundle](#upgrade-rezozerointervention-request-bundle)
- [Use composition instead of inheritance for Abstract entities](#use-composition-instead-of-inheritance-for-abstract-entities)
- [Interface changes](#interface-changes)
- [Removed Themes from routing and events](#removed-themes-from-routing-and-events)

## ⚠ Breaking changes

- **Roadiz requires php 8.3 minimum**
- Upgraded to **ApiPlatform 4.x**
- Upgraded to **Symfony 7.3**
  - New Scheduler component to replace cron jobs with a scheduler worker service
- **Dropped RoadizCompatBundle** and all its classes
- **Dropped Themes\Rozier\RozierApp** and all `Themes\Rozier` namespace. Controllers, templates and services have been moved to `RZ\Roadiz\RozierBundle` namespace.
- **Dropped Roles entity**, use native Symfony Roles hierarchy to define your roles instead
- **Dropped RoleArrayVoter** BC, you cannot use `isGranted` and `denyUnlessGranted` methods with arrays
- New `CaptchaServiceInterface` to make captcha support any provider service.
- All Solr and SearchEngine related logic has been moved to the new `roadiz/solr-bundle` bundle.
- `ThemeAwareNodeRouter` and `ThemeAwareNodeUrlMatcher` classes have been removed
- All deprecated `AbstractField` constants have been removed (in favor of `FieldType` enum)
- `NodesSourcesRepository::findBySearchQuery` method has been removed to remove dependency on SearchEngine
- `NodesSourcesHeadInterface` has been simplified: `getPolicyUrl`, `getHomePageUrl` and `getHomePage` methods have been removed
- Roadiz Core `solr` configuration has been deprecated, use `nelmio/solarium-bundle` configuration instead.
  - All Solr services now depends on `ClientRegistryInterface`
  - All Solr commands must provide a `clientName` argument to `validateSolrState`.
  - `SolrPaginator` renamed to `SearchEnginePaginator`
  - `SolrSearchListManager` renamed to `SearchEngineListManager`
- Removed too technical Roadiz settings in favor of Symfony configuration parameters:

| Old setting name               | Configuration Parameter |
|:-------------------------------|:-------------------------|
| `custom_public_scheme`         | `roadiz_core.customPublicScheme` |
| `custom_preview_scheme`        | `roadiz_core.customPreviewScheme` |
| `force_locale`                 | `roadiz_core.forceLocale` |
| `force_locale_with_urlaliases` | `roadiz_core.forceLocaleWithUrlAliases` |
| `leaflet_map_tile_url`         | `roadiz_core.leafletMapTileUrl` |
| `maps_default_location`        | `roadiz_core.mapsDefaultLocation` |

- `EmailManager` has been deprecated, use symfony/notifier instead.
- `email_sender` Setting has been removed, use `framework.mailer.envelope.sender` configuration parameter instead.
- `EmailManager::getOrigin()` method has been removed, this will use `framework.mailer.envelope.sender` configuration parameter.
- Added `DocumentDto` to expose NodesSources documents in API Platform with contextualized `hotspot` and `imageCropAlignment` properties.
- Added new `ROLE_ACCESS_USERS_DETAIL` role to allow user details edition (GDPR) and moved user language into default UserType form.
- `ContactFormManager::setReceiver` has been renamed to `setRecipients` and accepts an array of `RecipientInterface`.

## Upgrade your composer.json

- Set _roadiz_ packages to `2.6.*`
- Set _symfony_ packages to `7.3.*`
- Allow symfony 7.3 on `extra.symfony.require` key
```diff
    "extra": {
        "symfony": {
            "allow-contrib": false,
-           "require": "6.4.*",
+           "require": "7.3.*",
        }
    }
```
- Remove `symfony/proxy-manager-bridge` and `doctrine/annotations` packages, they are no longer required.
- Remove `roadiz/compat-bundle` and `roadiz/rozier` packages

## Remove Roadiz CompatBundle

- Remove `RZ\Roadiz\CompatBundle\RoadizCompatBundle::class` from your `config/bundles.php` file
- Remove `config/packages/roadiz_compat.yaml` file
- Remove `roadiz/compat-bundle` from your `composer.json`
- Replace all Rozier theme classes with equivalent from `RZ\Roadiz\RozierBundle\` namespace, if your project adds admin controllers and templates
- Run `composer update -o`

## Upgrade you project code base for Symfony 7.3

- Replace `Symfony\Component\Security\Core\Security` with `Symfony\Bundle\SecurityBundle\Security`
- Remove `security.enable_authenticator_manager` option from your `config/packages/security.yaml`
- Doctrine annotation have been removed:
  - Switch all Doctrine entity mappings from `type: annotation` to `type: attribute`
  - Remove any routes using `type: annotation`
- All `Normalizer` classes must comply to the new method signatures for `normalize`, `supportsNormalization`, `supportsDenormalization` methods: `public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null`
```diff
-public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
+public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
```
```diff
-public function supportsNormalization(mixed $data, ?string $format = null): bool
+public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
```
```diff
-public function supportsDenormalization(mixed $data, string $type, ?string $format = null): bool
+public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
```
- Replace `Symfony\Component\Messenger\Handler\MessageHandlerInterface` interface with `Symfony\Component\Messenger\Attribute\AsMessageHandler` attribute on your message handlers.
```diff
+use Symfony\Component\Messenger\Attribute\AsMessageHandler;
-use Symfony\Component\Messenger\Handler\MessageHandlerInterface;

+#[AsMessageHandler]
-final readonly class RenderErroredMessageHandler implements MessageHandlerInterface
+final readonly class RenderErroredMessageHandler
```

## Upgrade your Messenger configuration with Scheduler

- Add `#[AsCronTask(expression: '0 3 * * *', jitter: 60, arguments: '--no-debug -n -q')]` to your project cron tasks to run them with the new Scheduler worker.
- Remove `cron` from your Dockerfile, and compose.yaml
- For Docker users: replace your cron service with a new `scheduler` worker to consume messages
```diff
# compose.yaml
services:
    # ...
-    cron:
-        <<: *app_template
-        entrypoint: 'docker-cron-entrypoint'
-        restart: unless-stopped
-        user: root
+    scheduler:
+        <<: *app_template
+        hostname: scheduler
+        stop_signal: SIGTERM
+        entrypoint: [ "php", "-d", "memory_limit=-1", "/app/bin/console", "messenger:consume", "scheduler_default", "--time-limit=1800" ]
+        restart: unless-stopped
```

## Upgrade your API Platform configuration

Add `formats` and `serializer.hydra_prefix` configuration if not already present in your `api_platform.yaml` file.

```yaml
# config/packages/api_platform.yaml
api_platform:
    # ...
    formats:
        jsonld: ['application/ld+json']
        json: ['application/json']
        x-www-form-urlencoded: ['application/x-www-form-urlencoded']
    serializer:
        hydra_prefix: true
```

And rename `openapiContext` to `openapi` on your api-resources configuration files for each operation.

## Enable new DocumentDto

To expose `hotspot` and `imageCropAlignment` properties in your API Platform, you need to enable the new `DocumentDto`.

```yaml
# config/packages/roadiz_core.yaml
roadiz_core:
    useDocumentDto: true
```

```json
[
  {
    "id": 1222,
    "filename": "associes_groupe_01.jpg",
    "mimeType": "image/jpeg",
    "imageWidth": 2500,
    "imageHeight": 1667,
    "mediaDuration": 0,
    "imageAverageColor": "#8d8a89",
    "relativePath": "501fad4a/associes_groupe_01.jpg",
    "imageCropAlignment": "center",
    "hotspot": {
      "x": 0.55,
      "y": 0.38
    },
    "type": "image",
    "processable": true
  }
]
```

## Upgrade your Roadiz roles hierarchy

Migrations will automatically convert database roles to JSON roles in users and usergroups tables.
But you need to update your `security.yaml` file to define your roles hierarchy.

```yaml
# config/packages/security.yaml
security:
    role_hierarchy:
        ROLE_PASSWORDLESS_USER:
            - ROLE_PUBLIC_USER
        ROLE_EMAIL_VALIDATED:
            - ROLE_PUBLIC_USER
        ROLE_PUBLIC_USER:
            - ROLE_USER
        ROLE_BACKEND_USER:
            - ROLE_USER
        ROLE_SUPERADMIN:
            - ROLE_PUBLIC_USER
            - ROLE_ACCESS_VERSIONS
            - ROLE_ACCESS_ATTRIBUTES
            - ROLE_ACCESS_ATTRIBUTES_DELETE
            - ROLE_ACCESS_CUSTOMFORMS
            - ROLE_ACCESS_CUSTOMFORMS_RETENTION
            - ROLE_ACCESS_CUSTOMFORMS_DELETE
            - ROLE_ACCESS_DOCTRINE_CACHE_DELETE
            - ROLE_ACCESS_DOCUMENTS
            - ROLE_ACCESS_DOCUMENTS_LIMITATIONS
            - ROLE_ACCESS_DOCUMENTS_DELETE
            - ROLE_ACCESS_DOCUMENTS_CREATION_DATE
            - ROLE_ACCESS_GROUPS
            - ROLE_ACCESS_NODE_ATTRIBUTES
            - ROLE_ACCESS_NODES
            - ROLE_ACCESS_NODES_DELETE
            - ROLE_ACCESS_NODES_SETTING
            - ROLE_ACCESS_NODES_STATUS
            - ROLE_ACCESS_NODETYPES
            - ROLE_ACCESS_NODETYPES_DELETE
            - ROLE_ACCESS_REDIRECTIONS
            - ROLE_ACCESS_SETTINGS
            - ROLE_ACCESS_TAGS
            - ROLE_ACCESS_TAGS_DELETE
            - ROLE_ACCESS_TRANSLATIONS
            - ROLE_ACCESS_USERS
            - ROLE_ACCESS_USERS_DELETE
            - ROLE_ACCESS_WEBHOOKS
            - ROLE_BACKEND_USER
            - ROLE_ACCESS_LOGS
            - ROLE_ACCESS_REALMS
            - ROLE_ACCESS_REALM_NODES
            - ROLE_ACCESS_FONTS
            - ROLE_ALLOWED_TO_SWITCH
```

And remove roles routes from your Roadiz Rozier menu entries:

```diff
 # config/packages/roadiz_rozier.yaml
 roadiz_rozier:
     user_system:
         name: 'user.system'
         route: ~
         icon: uk-icon-rz-users
-        roles: ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_ROLES', 'ROLE_ACCESS_GROUPS']
+        roles: ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS']
         subentries:
             manage_users:
                 name: 'manage.users'
                 route: usersHomePage
                 icon: uk-icon-rz-user
                 roles: ['ROLE_ACCESS_USERS']
-            manage_roles:
-                name: 'manage.roles'
-                route: rolesHomePage
-                icon: uk-icon-rz-roles
-                roles: ['ROLE_ACCESS_ROLES']
             manage_groups:
                 name: 'manage.groups'
                 route: groupsHomePage
                 icon: uk-icon-rz-groups
                 roles: ['ROLE_ACCESS_GROUPS']
```

## Upgrade your Roadiz Core bundle configuration

- Add `forceLocale` and `forceLocaleWithUrlAliases` parameters
- Move your Recaptcha configuration to `roadiz_core.recaptcha` parameters
- Replace `$recaptchaPrivateKey` and `$recaptchaPublicKey` constructor arguments with `CaptchaServiceInterface` in your custom services.

```diff
 # config/packages/roadiz_core.yaml
 roadiz_core:
     # ...
+    # Replace your public website URL with a dedicated domain name. It can be useful when using *headless* Roadiz version.
+    customPublicScheme:   null
+    # Replace "?_preview=1" query string to preview website content with a dedicated domain name. It can be useful when using *headless* Roadiz version.
+    customPreviewScheme:  null
+    # Force displaying translation locale in every generated node-source paths.
+    # This should be enabled if you redirect users based on their language on homepage.
+    forceLocale: false
+    # Force displaying translation locale in generated node-source paths even if there is an url-alias in it.
+    forceLocaleWithUrlAliases: false
     # ...
     medias:
         unsplash_client_id: '%env(string:APP_UNSPLASH_CLIENT_ID)%'
         soundcloud_client_id: '%env(string:APP_SOUNDCLOUD_CLIENT_ID)%'
         google_server_id: '%env(string:APP_GOOGLE_SERVER_ID)%'
-        recaptcha_private_key: '%env(string:APP_CAPTCHA_PRIVATE_KEY)%'
-        recaptcha_public_key: '%env(string:APP_CAPTCHA_PUBLIC_KEY)%'
         ffmpeg_path: '%env(string:APP_FFMPEG_PATH)%'
+    captcha:
+        private_key: '%env(string:APP_CAPTCHA_PRIVATE_KEY)%'
+        public_key: '%env(string:APP_CAPTCHA_PUBLIC_KEY)%'
+        verify_url: '%env(string:APP_CAPTCHA_VERIFY_URL)%'
```

## Upgrade your captcha protected Form types

`CaptchaServiceInterface` will simplify your captcha form types and remove the need for `recaptcha_private_key`, `recaptcha_public_key` and `verify_url` parameters.

```diff
     public function __construct(
-        private readonly ?string $recaptchaPrivateKey,
-        private readonly ?string $recaptchaPublicKey,
-        private readonly string $verifyUrl = 'https://www.google.com/recaptcha/api/siteverify',
+        private readonly \RZ\Roadiz\CoreBundle\Captcha\CaptchaServiceInterface $captchaService,
     ) {
     }
 
     public function buildForm(FormBuilderInterface $builder, array $options): void
     {
         $builder->add('email', EmailType::class, [
             'label' => 'newsletter.email',
             'required' => true,
             'attr' => [
                 'autocomplete' => 'email',
             ],
             'constraints' => [
                 new NotBlank(),
                 new Email(),
             ],
         ]);
 
-        if (
-            !empty($this->recaptchaPublicKey)
-            && !empty($this->recaptchaPrivateKey)
-        ) {
-            $builder->add('g-recaptcha-response', RecaptchaType::class, [
-                'mapped' => false,
-                'label' => false,
-                'required' => true,
-                'configs' => [
-                    'publicKey' => $this->recaptchaPublicKey,
-                ],
-                'constraints' => [
-                    new Recaptcha([
-                        'fieldName' => 'g-recaptcha-response',
-                        'privateKey' => $this->recaptchaPrivateKey,
-                        'verifyUrl' => $this->verifyUrl,
-                    ]),
-                ],
-            ]);
-        }
+        if ($this->captchaService->isEnabled()) {
+           $builder->add($this->captchaService->getFieldName(), \RZ\Roadiz\CoreBundle\Form\CaptchaType::class, [
+                'mapped' => false,
+           ]);
+        }
     }
```

## Upgrade your Mailer configuration

```yaml
# config/packages/mailer.yaml
framework:
    # ...
    mailer:
        # Use the default sender address for all emails
        envelope:
            sender: '%env(MAILER_ENVELOP_SENDER)%'
```

```dotenv
###> symfony/mailer ###
MAILER_DSN=smtp://mailer:1025
MAILER_ENVELOP_SENDER="Roadiz Dev Website<roadiz-core-app@roadiz.io>"
###< symfony/mailer ###
```

## Upgrade your email templates

`disclaimer` and `mailContact` variables have been renamed to `email_disclaimer` and `support_email_address` in email templates.
These variables are now automatically provided by RoadizExtension.

## Upgrade your Solr configuration

Roadiz removed *Apache Solr* from its Core bundle. To re-enable it, you need to install the Solr bundle.

```sh
composer require roadiz/solr-bundle
```

- Move your Solr endpoint configuration from `config/packages/roadiz_core.yml` to `config/packages/nelmio_solarium.yaml`
- Use `RZ\Roadiz\SolrBundle\ClientRegistryInterface` to get your Solr client.
- Regenerate your NodesSources entities with `bin/console generate:nsentities` to update repositories `__construct` methods.
- `NodesSourcesRepository::__construct` signature has changed
- `NodesSourcesRepository::findBySearchQuery` method has been removed to remove dependency on SearchEngine.
- All Solr commands have been moved to `RZ\Roadiz\CoreBundle\SearchEngine\Console` namespace.
- `RZ\Roadiz\CoreBundle\Api\ListManager\SolrPaginator` has been renamed to `RZ\Roadiz\CoreBundle\Api\ListManager\SearchEnginePaginator`
- `RZ\Roadiz\CoreBundle\Api\ListManager\SolrSearchListManager` has been renamed to `RZ\Roadiz\CoreBundle\Api\ListManager\SearchEngineListManager`

## Upgrade rezozero/intervention-request-bundle

- Roadiz requires `rezozero/intervention-request-bundle` to `~5.0.1`

## Use composition instead of inheritance for Abstract entities

- All Abstract entities now use composition instead of inheritance.
- Replace extending `AbstractEntity` with `PersistableInterface` and `SequentialIdTrait` in your entities.
- Replace extending `AbstractDateTimed` with `DateTimedInterface` and `DateTimedTrait` in your entities.
- Replace extending `AbstractPositioned` with `PositionedInterface` and `PositionedTrait` in your entities.
- Use `SequentialIdTrait` to provide integer `id` property in your entities.
- Use `UuidTrait` to provide Uuid `id` property in your entities.
- Replace `$this->initAbstractDateTimed();` calls with `$this->initDateTimedTrait();` in your entities.

## Interface changes

- `ExplorerItemInterface::getId()` now returns `string|int|Uuid`

## Removed Themes from routing and events

- `NodesSourcesPathGeneratingEvent` does not have `theme` property anymore.

# Upgrade to 2.5

## Removed node_types and node_type_fields tables

2.5 drops the `node_types` and `node_type_fields` database tables: node-type definitions now live in static configuration files, not in the database. **You cannot jump straight to 2.5** — you must stop on the 2.4 line first to export them, otherwise your node-type definitions are lost with the dropped tables.

1. **Upgrade to v2.4.11 first** (required intermediate stop — do not skip it).
2. Run `bin/console nodetypes:export-files` on 2.4.11 to generate the static node-type configuration files from the database.
3. Commit the generated files.
4. Back up your database (highly recommended before proceeding).
5. Upgrade to 2.5 and run the new migrations, which drop the now-exported tables.

## Removed useless user properties

- Dropped `phone`, `job` and `birthday` columns from users table, they are rarely used and aren't GDPR friendly.

## Upgraded rezozero/intervention-request-bundle

Roadiz requires `rezozero/intervention-request-bundle` to `~4.0.0`
It's possible to remove it from composer.json, and Composer will automatically use the correct version.

## Upgraded jms/serializer-bundle

Roadiz requires `jms/serializer-bundle` to `~5.5.1`
It's possible to remove it from composer.json, and Composer will automatically use the correct version.

## Deprecated Recaptcha validation (since v2.5.30)

Roadiz exposes a new Captcha validation service, which is generic and can be used with any captcha service.

# Upgrade to 2.4

## ⚠ Breaking changes

- **Roadiz requires php 8.2 minimum**
- Upgraded to **ApiPlatform 3.3** - requires config changes
  - Prefix all resource files with `resources:` for example:

```yaml
# config/api_resources/node.yml
resources:
    RZ\Roadiz\CoreBundle\Entity\Node:
        operations:
            ApiPlatform\Metadata\Get:
                method: 'GET'
                normalizationContext:
                    groups:
                        - node
                        - tag_base
                        - translation_base
                        - document_display
                        - document_display_sources
                    enable_max_depth: true
```

- Deleted `Controller::findTranslationForLocale`, `Controller::renderJson`, `Controller::denyResourceExceptForFormats`, `Controller::getHandlerFactory`, `Controller::getPreviewResolver` methods
- Deleted deprecated `AppController::makeResponseCachable`
- Removed _sensio/framework-extra-bundle_, upgraded _sentry/sentry-symfony_ and _doctrine/annotations_
- Upgraded _rollerworks/password-strength-bundle_, removed `Top500Provider.php`
- Removed Embed finder for _Twitch_ (they disabled OEmbed on their API)
- All AbstractEmbedFinder sub-classes require HttpClientInterface, dropped GuzzleRequestMessage, changed HttpRequestMessageInterface
- Changed `WebResponseDataTransformerInterface::transform` signature to allow passing an existing WebResponseInterface
- Changed all node exports to CSV format to be able to stream response.
- Pass NodesSources repository entityClass to parent constructor. Changed NodesSourcesRepository constructor signature.
- `AbstractPathNormalizer::__construct` signature changed (added Stopwatch).


# Upgrade to 2.3

## ⚠ Breaking changes

### Switched to **ApiPlatform 3.2**

Make sure to upgrade `bundles.php` file and `api_platform.yaml` configuration:

* Merge `collectionOperations` and `itemOperations` into `operations` for each resource using `ApiPlatform\Metadata\Get` or `ApiPlatform\Metadata\GetCollection` classes
* Regenerate your api platform resource YAML files, or rename `getByPath` operation to `%entity%_get_by_path`
* `@type` in API responses for NodesSources may contain `NS` prefix: for example for a `Page` node-type, `@type` will be `NSPage`, make sure to upgrade frontend project to support this **or** create a `NodesSourcesTypeNormalizer` in your project which unset `resource_class` from context to avoid this:

```php
/**
 * Roadiz WebResponse::$item and tree-walker items are typed against interfaces
 * (PersistableInterface, Collection). API Platform 3 puts that declared interface
 * into `resource_class`, so embedded NodesSources go through the anonymous JSON-LD
 * context builder, which stamps `@type` from the PHP class short name (e.g. "NSPage"
 * instead of "Page"). Resetting `resource_class` when it is not a NodesSources lets
 * API Platform resolve the real resource and emit the correct `@type`.
 
 * @param array<string, mixed> $context
 *
 * @return array<mixed>|string|int|float|bool|\ArrayObject<int|string, mixed>|null
 */
public function normalize(mixed $object, ?string $format = null, array $context = []): mixed
{
    if (
        $object instanceof NodesSources
        && isset($context['resource_class'])
        && is_string($context['resource_class'])
        && !is_a($context['resource_class'], NodesSources::class, true)
    ) {
        unset($context['resource_class']);
    }

    return $this->decorated->normalize($object, $format, $context);
}
```

### Other changes
* **Solr:** Removed `$proximity` argument from `search` and `searchWithHighlight` SearchHandlerInterface methods
* Make sure you don't have fields with name longer than 50 characters before migrating. Migration can be skipped if so.
* Removed NodeTypeField `id` join column from NodesCustomForms, NodesSourcesDocuments and NodesToNodes relation tables to use `field_name` string column for loose relation. **Make sure to backup your database before performing this migration**.
* `node_type_name` JSON property is no-longer required in node-type JSON export files.
* **Nodes:** NodesSources `metaKeyword` and Node `priority` fields will be dropped.
* **Settings:** Setting encryption and crypto keys have been dropped, migrate all your secrets to symfony:secrets to get only one secure vault.

Remove any crypto configuration from `config/packages/roadiz_core.yml`:

```yaml
    security:
        private_key_name: default
```
* `getResultItems` method will always return `array<SolrSearchResultItem>` no matter item type or highlighting.
* Command constructor signatures changed
* Controller::get and Controller::has methods have been removed

# Upgrade to 2.2

- Requires PHP 8.1 minimum
- Upgraded to Symfony 6.4 LTS

### Logger configuration

Log namespace changed to `RZ\Roadiz\CoreBundle\Logger\Entity\Log`.
Make sure you update `config/packages/doctrine.yaml` with:

```yaml
# config/packages/doctrine.yaml
doctrine:
    dbal:
        url: '%env(resolve:DATABASE_URL)%'
    orm:
        auto_generate_proxy_classes: true
        default_entity_manager: default
        entity_managers:
            # Put `logger` entity manager first to select it as default for Log entity
            logger:
                naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
                mappings:
                    ## Just sharding EM to avoid having Logs in default EM
                    ## and flushing bad entities when storing log entries.
                    RoadizCoreLogger:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/vendor/roadiz/core-bundle/src/Logger/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Logger\Entity'
                        alias: RoadizCoreLogger
            default:
                dql:
                    string_functions:
                        JSON_CONTAINS: Scienta\DoctrineJsonFunctions\Query\AST\Functions\Mysql\JsonContains
                naming_strategy: doctrine.orm.naming_strategy.underscore_number_aware
                auto_mapping: true
                mappings:
                    ## Keep RoadizCoreLogger to avoid creating different migrations since we are using
                    ## the same database for both entity managers. Just sharding EM to avoid
                    ## having Logs in default EM and flushing bad entities when storing log entries.
                    RoadizCoreLogger:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/vendor/roadiz/core-bundle/src/Logger/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Logger\Entity'
                        alias: RoadizCoreLogger
                    App:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/src/Entity'
                        prefix: 'App\Entity'
                        alias: App
                    RoadizCoreBundle:
                        is_bundle: true
                        type: attribute
                        dir: 'src/Entity'
                        prefix: 'RZ\Roadiz\CoreBundle\Entity'
                        alias: RoadizCoreBundle
                    RZ\Roadiz\Core:
                        is_bundle: false
                        type: annotation
                        dir: '%kernel.project_dir%/vendor/roadiz/models/src/Core/AbstractEntities'
                        prefix: 'RZ\Roadiz\Core\AbstractEntities'
                        alias: AbstractEntities
                    App\GeneratedEntity:
                        is_bundle: false
                        type: attribute
                        dir: '%kernel.project_dir%/src/GeneratedEntity'
                        prefix: 'App\GeneratedEntity'
                        alias: App\GeneratedEntity
	            # ...
```


# Upgrade to 2.1

First Roadiz version to use a monorepository structure. All Roadiz components are now in the same `lib` folder (except for nodetype-contracts).

## ⚠ Breaking changes

`roadiz/models` namespace root is now ./src. Change your Doctrine entities path:

```yaml
RZ\Roadiz\Core:
    is_bundle: false
    type: attribute
    dir: '%kernel.project_dir%/vendor/roadiz/models/src/Roadiz/Core/AbstractEntities'
    prefix: 'RZ\Roadiz\Core\AbstractEntities'
    alias: AbstractEntities
```

### ApiPlatform 2.7
You must migrate your `config/api_resources/*.yml` files to use new [ApiPlatform interfaces and resource YML syntax](https://api-platform.com/docs/core/upgrade-guide/#summary-of-the-changes-between-26-and-2730)

- Remove and regenerate your NS entities with `bin/console generate:nsentities` to update namespaces
- Remove and regenerate your Resource configs with `bin/console generate:api-resources`
    - If you do not want to remove existing config, [you'll have to move `itemOperations` and `collectionOperations` to single `operations` node](https://api-platform.com/docs/core/upgrade-guide/#metadata-changes) and add `class` with `ApiPlatform\Metadata\Get` or `ApiPlatform\Metadata\GetCollection`
    - Rename `iri` to `types` and wrap single values into array
    - Rename `path` to `uriTemplate`
    - Rename `normalization_context` to `normalizationContext`
    - Rename `openapi_context` to `openapiContext`
    - Move `shortName` to each `operation`
    - Rename `attributes` to `extraProperties` (for `/archives` endpoints)
    - Add `uriTemplate` for your custom endpoints (for `/archives` endpoints)
    - Prefix all named operations with `api_` to  avoid conflict with non API routes
- All filters and extensions use new interfaces
- Removed all deprecated DataTransformer and Dto classes
- Once everything is migrated changed `metadata_backward_compatibility_layer: false` in `config/packages/api_platform.yaml`
