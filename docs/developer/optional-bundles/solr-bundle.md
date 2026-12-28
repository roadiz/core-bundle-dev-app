# Solr Bundle

The Roadiz Solr Bundle provides full-text search engine integration using Apache Solr. It allows you to index and search NodesSources and Documents with advanced search capabilities.

::: info
**Since version 2.6**, Roadiz moved Apache Solr from its Core bundle to a separate optional bundle. It supports both _Solr standalone core_ and _SolrCloud mode_ with collections.
:::

## Installation

Install the bundle using Composer:

```bash
composer require roadiz/solr-bundle
```

If you're not using Symfony Flex, you'll need to manually enable the bundle in `config/bundles.php`:

```php
// config/bundles.php

return [
    // ...
    \RZ\Roadiz\SolrBundle\RoadizSolrBundle::class => ['all' => true],
];
```

## Configuration

### Environment Variables

Add the following variables to your `.env` or `.env.local` file:

```dotenv
###> nelmio/solarium-bundle ###
SOLR_HOST=solr
SOLR_PORT=8983
SOLR_PATH=/
SOLR_CORE_NAME=roadiz
# For Solr Cloud, use the collection name instead of core name
SOLR_COLLECTION_NAME=roadiz
SOLR_COLLECTION_NUM_SHARDS=1
SOLR_COLLECTION_REPLICATION_FACTOR=1
SOLR_SECURE=0
###< nelmio/solarium-bundle ###
```

### Solarium Configuration

Configure the Solarium client in `config/packages/nelmio_solarium.yaml`:

```yaml
# config/packages/nelmio_solarium.yaml
nelmio_solarium:
    endpoints:
        default:
            host: '%env(SOLR_HOST)%'
            port: '%env(int:SOLR_PORT)%'
            path: '%env(SOLR_PATH)%'
            # Use core for standalone Solr
            core: '%env(SOLR_CORE_NAME)%'
            # Or use collection for SolrCloud
            #core: '%env(SOLR_COLLECTION_NAME)%'
    clients:
        default:
            endpoints: [default]
            # You can customize the http timeout (in seconds) here. The default is 5sec.
            adapter_timeout: 5
```

Configure fuzzy search options in `config/packages/roadiz_solr.yaml`:

```yaml
# config/packages/roadiz_solr.yaml
roadiz_solr:
    search:
        fuzzy_proximity: 2
        fuzzy_min_term_length: 3
    schema:
        # Stemmer applied to text_fr by solr:init: light | minimal | none
        french_stemmer: minimal
        ascii_folding: true
        # Words fixed before stemming (lowercase, without accents)
        french_stemmer_overrides:
            chateaux: chateau
            bateaux: bateau
```

::: tip
You can use Solr in 2 ways:
- **Standalone core**: Set the `core` parameter to `SOLR_CORE_NAME`
- **SolrCloud collection**: Set the `core` parameter to `SOLR_COLLECTION_NAME` and configure shards/replication
:::

Fuzzy search options are configured in `roadiz_solr.search`.
For backward compatibility, `roadiz_core.solr.search` is still read as a fallback during migration.

### Schema options

Schema options in `roadiz_solr.schema` are applied by `bin/console solr:init` (see [Initializing the Solr schema](#initializing-the-solr-schema)):
- `french_stemmer`: `minimal` (default) is less aggressive than Solr's default `light` stemmer (`valerie` → `valeri` instead of `val`). Use `none` to disable French stemming.
- `ascii_folding`: adds an `asciiFolding` filter (keeping the original token) to `text_de`, `text_en`, `text_fr`, `text_it` and `text_es`, so `chateau` matches `château`. Set it to `false` to remove `asciiFolding` filters from these field types.
- `french_stemmer_overrides`: fixes words the stemmer gets wrong. `frenchMinimalStem` turns every `-aux` into `-al` (`chateaux` → `chateal`), so `chateaux: chateau` makes plural and singular match. Write words lowercase and without accents, they are applied after `asciiFolding`. Overrides are stored as a Solr managed synonyms resource (`french_stemmer_overrides`), one word to one word only. Words removed from the configuration are removed from Solr on the next `solr:init`.

### Initializing the Solr schema

`solr:init` prepares the Solr schema for Roadiz. It works with a **standalone core** (e.g. `solr-precreate` in Docker) and with a **SolrCloud collection**: the Solr mode is detected automatically.

```shell
bin/console solr:init
bin/console solr:reindex
```

It:
1. creates the collection (SolrCloud only, a standalone core must already exist);
2. adds `asciiFolding`, configures the French stemmer and its overrides, adds the `rdate` field type and the `*_dtr` dynamic field;
3. reloads the core or collection, so the stemmer overrides are applied.

Apart from `*_dtr`, the fields Roadiz indexes rely on the dynamic fields of Solr's `_default` configset (`*_i`, `*_is`, `*_s`, `*_ss`, `*_txt`, `*_txt_fr`, …), which `solr:init` does not add. Node-source realm filtering, for instance, indexes and filters on `node_realm_ids_is` (`*_is`, multi-valued integers). A core built from a custom or trimmed configset must declare these dynamic fields too, or Solr rejects the documents and filter queries that use them.

`solr:init` is never run automatically, by Roadiz or at deploy time. It is safe to run several times: what already exists is skipped. It exits with a failure code when a schema update fails or the core or collection cannot be reloaded.

::: warning Run `solr:init` then `solr:reindex`…
- on the **first deployment** of each environment (dev, staging, production);
- after **changing `roadiz_solr.schema`** (stemmer, ASCII folding or overrides);
- after the **Solr data volume is recreated** (`solr-precreate` creates a new core from Solr's `_default` configset);
- after a **Roadiz or project update** that changes what `solr:init` applies (see the upgrade notes).

`solr:reindex` is required each time: already indexed documents keep the previous analysis until they are reindexed.
:::

::: tip
Without `solr:init`, a standalone core created by `solr-precreate` still works, but with Solr's default schema (`frenchLightStem`, no ASCII folding, no `*_dtr` date ranges). Search results are then less relevant, and nothing reports it.
:::

To check what an environment currently uses, query the Solr schema API (replace `roadiz` with your core or collection name):

```shell
# French stemmer in use
docker compose exec app curl -s http://solr:8983/solr/roadiz/schema/fieldtypes/text_fr | grep -io '"name":"[a-z]*stem"'
# Stemmer overrides in place
docker compose exec app curl -s http://solr:8983/solr/roadiz/schema/analysis/synonyms/french_stemmer_overrides
```

### Query parser

Search queries are parsed by Solr's
[eDisMax](https://solr.apache.org/guide/solr/latest/query-guide/edismax-query-parser.html)
parser. The query string carries the user words only — which fields are searched
and how they are weighted is declared separately, so you no longer have to
rewrite the whole query string to tune relevance:

| eDisMax parameter | Built by                | Default                                        |
|-------------------|-------------------------|------------------------------------------------|
| `q`               | `buildQuery()`          | every word, fuzzified per `fuzzy_proximity`     |
| `qf`              | `buildQueryFields()`    | `title^10 collection_txt^2` (+ `tags_txt`, + `slug_s` for node-sources) |
| `pf` / `ps`       | `buildPhraseFields()`   | `title^20 collection_txt^2`, slop `2`          |
| `mm`              | `getMinimumMatch()`     | `100%` — every word must match                 |
| `boost`           | `getBoostFunction()`    | none, set by `boostByPublicationDate()` & co.  |

Override any of these on your own handler to change relevance. `nativeSearch()`
is shared by every handler: to add your own document type, implement
`getResultFields()` and `createSearchQueryEvent()` rather than reimplementing the
Solr round-trip.

`getFormattedQuery()` — which returned the exact/fuzzy/wildcard triple for the
standard Lucene parser — is **deprecated**: eDisMax builds those clauses itself.
It still works for handlers that compose their own query string, but declare
your fields through `buildQueryFields()` / `buildPhraseFields()` instead.

::: warning
`qf` and `pf` should only name fields that the document type actually indexes.
A field the schema does not know at all makes Solr reject the whole request;
one that merely stays empty — like `slug_s`, indexed for node-sources but not
for document translations — silently dilutes the query instead. Suffixed names
such as `slug_s` or `tags_txt` resolve through the `*_s` / `*_txt` dynamic
fields, so they fail the quiet way rather than the loud one.
:::

### API Platform Integration

Expose the full-text search endpoint by declaring the `SearchResultItem` resource.
It is a **virtual, read-only** API resource: it has no identifier and no item
operation, so API Platform serializes every result with a unique
[skolem IRI](https://api-platform.com/docs/core/serialization/#embedding-the-json-ld-context)
(`/.well-known/genid/...`) instead of reusing the same `@id`. The operation is
served at `/api/search` and wraps each matched resource together with its Solr
highlighting.

```yaml
# config/api_resources/search.yml
resources:
    RZ\Roadiz\SolrBundle\SearchResultItem:
        shortName: SearchResultItem
        description: 'A single Solr search result, wrapping a matched resource and its highlighting.'
        types:
            - SearchResultItem
        # Virtual, read-only resource: no identifier and no item operation, so each
        # member is serialized with a unique skolem IRI (`/.well-known/genid/...`).
        stateless: true
        operations:
            search_collection:
                class: ApiPlatform\Metadata\GetCollection
                method: 'GET'
                uriTemplate: '/search'
                controller: RZ\Roadiz\SolrBundle\Controller\NodesSourcesSearchController
                read: false
                normalizationContext:
                    groups:
                        - get
                        - nodes_sources_base
                        - nodes_sources_default
                        - urls
                        - tag_base
                        - translation_base
                        - document_display
                openapi:
                    summary: Search NodesSources resources
                    description: |
                        Search all website NodesSources resources using **Solr** full-text search engine
                    tags:
                        - Search
                    parameters:
                        -   type: string
                            name: search
                            in: query
                            required: true
                            description: Search pattern
                            schema:
                                type: string
                        -   name: tag_name
                            in: query
                            required: false
                            description: |
                                Filter search results on one or more visible tag names (matches the
                                `facet_tags_ss` facet). Repeat the param to filter on several tags.
                            schema:
                                type: array
                                items:
                                    type: string
                            style: form
                            explode: true
                        -   name: node_type
                            in: query
                            required: false
                            description: |
                                Filter search results on one or more node types (matches the
                                `node_type_s` facet). Only node types within the endpoint allowlist
                                are returned. Repeat the param to filter on several node types.
                            schema:
                                type: array
                                items:
                                    type: string
                            style: form
                            explode: true
```

::: warning Migrating from `/nodes_sources/search`
Previous versions exposed the search operation on the `NodesSources` resource at
`/api/nodes_sources/search`. It is now a dedicated `SearchResultItem` resource at
`/api/search`. Update your front-end calls accordingly, and note that each
`hydra:member` now carries a skolem `@id` instead of a `NodesSources` IRI — the
matched entity is nested under the `item` property, next to `highlighting`.
:::

#### Content visibility

The search endpoint only returns **published** content by default. The handler
automatically applies `node_status_i:PUBLISHED`,
`published_at_dt:[* TO NOW/MINUTE]` and `(*:* -unpublished_at_dt:[* TO NOW/MINUTE])`,
so drafts, pending, not-yet-published (embargoed) and expired content stay hidden. When a valid **preview** token is present
(see [`PreviewResolverInterface`](../../developer/security/security.md)),
`NodesSourcesSearchController::getCriteria()` widens the query to
`status <= PUBLISHED`, letting previewers see **draft, pending and published**
content, including embargoed items.

::: tip
The temporal filter is rounded with `NOW/MINUTE` (instead of an exact
per-request timestamp) so that consecutive requests share the same filter query
string and benefit from Solr's filter cache.
:::

#### Aggregated text {#aggregated-text}

The document of a reachable node-source (a page) also holds, in `collection_txt`, the shown titles and the texts of its blocks,
nested ones included, and of its reachable children. It stops there: the blocks of a child page are only aggregated in
the document of that child page. Creating, editing, moving or deleting a block or a child page reindexes the page
aggregating it (the former one too after a move), once the change is committed.

The visibility filters read the dates of the page, not those of the blocks and children it aggregates. So:

- a block or child page **with an end date** (`unpublishedAt`, past or future) is never aggregated, nor its own children:
  its text could still be found and highlighted in the page after its expiration. Remove the end date to make the page
  searchable by this text. The block keeps its own document, filtered on its dates;
- a block or child page **to be published later** (`publishedAt` in the future) is not aggregated either. Nothing is
  indexed when the date is reached: its text is found from the next indexing of the page, when the page or the block is
  saved, or by the next full reindex ([nightly](#automated-indexing) by default). Run `solr:reindex` more often if
  scheduled blocks must be found earlier.

#### Realms

Every node-source document holds the ids of its node's realms (inherited ones included) in
`node_realm_ids_is`. For users who are not back-office users, searches add filter queries on this field: node-sources
gated by a DENY realm the user is not granted are left out, and so are blocks (non-reachable node-types) gated by such
a HIDE_BLOCKS realm.

Reachable node-sources in a DENY or HIDE_BLOCKS realm are indexed with their full text. A node-source in a DENY realm
only aggregates the children whose content-hiding realms are all among its DENY realms; one in a HIDE_BLOCKS realm
aggregates no children. Blocks in such realms stay indexed by their title. Indexing does not depend on the realms of
the user running it.

::: danger Query Solr through `NodeSourceSearchHandler`
Only `NodeSourceSearchHandler` (used by `GET /api/search`) adds the realm filter queries, through
`NodeSourceSearchQueryEvent`. Project code querying Solr directly (Solarium client, custom handler, autocomplete) returns
the text of realm-gated node-sources to anyone unless it adds the same filter queries, with the ids of the DENY and
HIDE_BLOCKS realms the user is not granted:

```text
*:* -node_realm_ids_is:(<denied DENY realm ids, OR-separated>)
*:* -(node_realm_ids_is:(<denied HIDE_BLOCKS realm ids, OR-separated>) AND node_reachable_b:false)
```
:::

::: warning Schema prerequisite: the `*_is` dynamic field
`node_realm_ids_is` resolves through the `*_is` dynamic field (multi-valued integers). Solr's `_default` configset
declares it, but `solr:init` does not add it: a project with its own schema must declare it. Without it:

- Solr rejects every update request holding a node-source whose node is in a realm (`unknown field
  'node_realm_ids_is'`): these node-sources, and the documents sent in the same request, are not indexed. Node-sources
  without any realm send no value and are indexed as before;
- as soon as a DENY or HIDE_BLOCKS realm is denied to the current user, every search fails (`undefined field
  node_realm_ids_is`).

Check the schema, add the dynamic field if missing, then run `bin/console solr:reindex` (replace `roadiz` with your core
or collection name):

```shell
docker compose exec app curl -s 'http://solr:8983/solr/roadiz/schema/dynamicfields/*_is'
docker compose exec app curl -s -X POST -H 'Content-Type: application/json' \
    --data '{"add-dynamic-field": {"name": "*_is", "type": "pints", "indexed": true, "stored": true, "multiValued": true}}' \
    http://solr:8983/solr/roadiz/schema
```

The `pints` field type must exist too (it does in the `_default` configset). Roadiz also relies on the `*_i`, `*_b`,
`*_s`, `*_ss`, `*_dt` and `*_txt` dynamic fields.
:::

### Faceted search

Search responses embed a `facets` object alongside `hydra:member`, so you can
build faceted navigation UIs without a second request. Facets are computed over
the current query domain (`q` + filter queries), so counts always reflect the
published/visible documents actually returned.

::: info JSON Facet API
Roadiz uses Solr's [JSON Facet API](https://solr.apache.org/guide/solr/latest/query-guide/json-facet-api.html)
(`json.facet`), not the legacy `facet=true`/`facet.field` parameters. Keep that
in mind when adding your own facets: they must be declared as JSON facet types
(`terms`, `range`, `query`, nested sub-facets…), and responses come back as
`{ "buckets": [ { "val": …, "count": … } ] }`.
:::

```json
{
    "@context": "/api/contexts/SearchResultItem",
    "@id": "/api/search",
    "@type": "hydra:Collection",
    "hydra:totalItems": 31,
    "hydra:member": [
        {
            "@id": "/.well-known/genid/xxxxxxxx",
            "@type": "SearchResultItem",
            "item": { "@id": "/api/pages/2222", "@type": "Page", "title": "…" },
            "highlighting": { "title_txt_en": ["<span class=\"solr-highlight\">Test</span> page"] }
        }
    ],
    "facets": {
        "node_type": { "buckets": [ { "val": "Page", "count": 18 } ] },
        "document_type": { "buckets": [ { "val": "NodesSources", "count": 31 } ] },
        "tag_name": { "buckets": [ { "val": "Category 1 EN", "count": 3 } ] }
    }
}
```

Under the hood:

- **`NodeSourceSearchFacetSubscriber`** subscribes to `NodeSourceSearchQueryEvent`
  and registers JSON facet terms for `node_type` (`node_type_s`), `document_type`
  (`document_type_s`) and `tag_name` (`facet_tags_ss`).
- Facets are exposed to the API through `FacetedSearchResultsInterface`. Any
  search result set implementing it (such as `SolrSearchResults`) returns its
  facets via `getFacets()`, and the `FacetedCollectionNormalizer` decorator
  appends them to the Hydra collection output.
- Two dedicated Solr fields back the tag facet and are populated by
  `DefaultNodesSourcesIndexingSubscriber`: `facet_tags_ss` (localized tag names)
  and `facet_tags_slugs_ss` (tag slugs). Both only contain **visible** tags, so
  hidden/technical tags never appear in facets.

#### Why the tag facet exposes translated names, not slugs

The `tag_name` facet is built on `facet_tags_ss`, which holds the **translated
tag names** for the document's locale — not the tag slugs. This is a deliberate
tradeoff imposed by Solr's faceting model.

A Solr JSON facet bucket is a flat `{ "val": <field value>, "count": <n> }`
pair. There is **no way to attach metadata to a bucket** — you cannot store a
translated name as the *label* and a slug as the *value*. Each bucket carries a
single string, and that same string is what a client must send back to filter on
it. So you have to pick one:

- **Facet on translated names** (what Roadiz does): buckets are display-ready and
  the `tag_name` filter round-trips the exact string shown in the UI. The
  frontend can render the facet **as-is** and echo the selected value straight
  back into `?tag_name=...`.
- **Facet on slugs**: filter values would be stable and language-neutral, but the
  frontend could no longer display facets as-is — it would need a second lookup
  to resolve each slug into a localized label.

Because documents are indexed per translation, `facet_tags_ss` already contains
names in the current locale, so the display-first option works transparently for
each language.

::: warning Localized filter values
The consequence is that **facet filtering is done with the localized tag string**
(e.g. `?tag_name=Actualités` in French, `?tag_name=News` in English). This can
feel odd — the filter value is not a stable identifier and changes per locale, so
a filter URL is language-bound. It is an accepted limitation: Solr facet buckets
cannot hold both a label and a value, and `facet_tags_slugs_ss` is indexed
alongside mainly for slug-based queries, not to correlate names with slugs inside
a facet response (the two facets are independent bucket lists and cannot be
reliably joined).
:::

### Filtering search results

The endpoint accepts optional filter query params, each backed by an event
subscriber listening to `NodeSourceSearchQueryEvent`:

- **`tag_name`** — `NodeSourceSearchTagsFilterSubscriber` restricts results to the
  selected visible tag names (`facet_tags_ss`).
- **`node_type`** — `NodeSourceSearchNodeTypeFilterSubscriber` restricts results to
  the selected node types (`node_type_s`).

Both params accept a single value (`?node_type=Page`) or several
(`?node_type[]=Page&node_type[]=Article`). Values are escaped with Solarium's
`Helper::escapePhrase()` before being turned into filter queries.

::: info Allowlisted node types
`NodesSourcesSearchController::getAllowedNodeTypes()` already emits an allowlist
filter query. Because Solr **ANDs** separate filter queries, the `node_type`
param can only *narrow within* that allowlist — requesting a disallowed type
yields no results rather than exposing restricted content.
:::

You can add your own filters by subscribing to `NodeSourceSearchQueryEvent` and
appending filter queries or facets on the Solarium query:

```php
use RZ\Roadiz\SolrBundle\Event\NodeSourceSearchQueryEvent;
use Solarium\Core\Query\Helper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class CustomSearchFilterSubscriber implements EventSubscriberInterface
{
    public function __construct(private RequestStack $requestStack)
    {
    }

    public function onQuery(NodeSourceSearchQueryEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();
        $value = $request?->query->get('my_field');
        if (!is_string($value) || '' === trim($value)) {
            return;
        }

        $helper = new Helper();
        $event->getQuery()->createFilterQuery('my_field')
            ->setQuery('my_field_s:'.$helper->escapePhrase($value));
    }

    public static function getSubscribedEvents(): array
    {
        return [NodeSourceSearchQueryEvent::class => 'onQuery'];
    }
}
```

### Monolog Configuration

Configure a separate log file for Solr operations:

```yaml
# config/packages/monolog.yaml
monolog:
    handlers:
        solr:
            type: stream
            path: "%kernel.logs_dir%/solr.%kernel.environment%.log"
            level: debug
            channels: ["searchEngine"]
```

## Running Solr with Docker Compose

### Standalone Server

For a simple standalone Solr server:

```yaml
services:
    solr:
        image: solr:9-slim
        volumes:
            - solr:/var/solr
        command:
            - solr-precreate
            - ${SOLR_CORE_NAME}

volumes:
    solr:
```

### SolrCloud with Zookeeper

For a production-ready SolrCloud cluster:

```yaml
services:
    solr:
        image: solr:9-slim
        volumes:
            - solr:/var/solr
        environment:
            ZK_HOST: "zookeeper:2181"
        depends_on: [ zookeeper ]

    zookeeper:
        image: zookeeper:3.9
        volumes:
            - zookeeper-data:/data
            - zookeeper-datalog:/datalog
            - zookeeper-logs:/logs
        environment:
            ZOO_4LW_COMMANDS_WHITELIST: mntr,conf,ruok

volumes:
    solr:
    zookeeper-data:
    zookeeper-datalog:
    zookeeper-logs:
```

## Usage

### Initialize Solr

For SolrCloud mode, create the collection:

```bash
bin/console solr:init
```

This command creates the collection and configures fields and filters. It dispatches a `SolrInitializationEvent` that you can listen to for customization.

### Index Content

Index all NodesSources and Documents:

```bash
bin/console solr:reindex
```

With RoadizApiBundle and its administration surface enabled, a superadmin may also queue a full reindex from the API
(`POST /api/admin/solr/reindex`), run by a Messenger worker: see
[Solr reindex](./api-bundle.md#solr-reindex).

Two full reindexes never run at once: `solr:reindex` (without `--nodes` nor `--documents`) and the API reindex take the
`solr-full-reindex` lock. One finding it taken leaves the index untouched: the command prints a warning and exits with
`1`, the worker logs a warning. The lock lives in the store of `LOCK_DSN`: the default `flock` store only covers
processes of the same host, so set a shared store (`LOCK_DSN=redis://redis:6379`, for instance) when your workers and
cron run on several hosts or containers. The lock expires after 3 hours if a reindex crashes.

A full reindex empties the whole index, then rebuilds documents and node-sources. If your bundle or project indexes other
entities, declare them, otherwise they disappear from the search results until they are saved again:

```php
use RZ\Roadiz\SolrBundle\Indexer\ReindexedEntitiesProviderInterface;

final readonly class EventReindexedEntitiesProvider implements ReindexedEntitiesProviderInterface
{
    public function getReindexedEntities(): iterable
    {
        yield Event::class;
    }
}
```

The service is tagged by autoconfiguration. Your `IndexerFactoryInterface` must return an indexer for each class: all of
them are resolved before the index is emptied, so a missing one fails without losing any document.

### Drop Collection

To delete a SolrCloud collection:

```bash
bin/console solr:drop
```

## Automated Indexing

The bundle provides a Symfony Scheduler cron task that runs nightly at 3:30 AM to keep your index up to date:

```php
#[AsCronTask(
    expression: '30 3 * * *',
    jitter: 120,
    arguments: '--no-debug -n -q',
)]
```

::: tip
Check your scheduled tasks with:
```bash
bin/console debug:scheduler
```
:::

## Extending Solr Configuration

You can customize Solr field definitions and filters by subscribing to the `SolrInitializationEvent`:

```php
use RZ\Roadiz\SolrBundle\Event\SolrInitializationEvent;
use RZ\Roadiz\SolrBundle\EventListener\AbstractSolrInitializationSubscriber;

final readonly class CustomSolrInitializationSubscriber extends AbstractSolrInitializationSubscriber
{
    // getSubscribedEvents() is already implemented by the abstract class,
    // no need to override it unless you want a different priority.

    public function onSolrInitialization(SolrInitializationEvent $event): void
    {
        // Add a filter to an existing field type's analyzer
        $this->addFilterToFieldType($event->io, $event->baseUrl, $event->solrCollectionName, 'text_general', [
            'name' => 'lowercase',
        ]);

        // Call the Solr Schema API directly for anything else (new field, new field type…)
        $this->requestSchemaApi($event->io, $event->baseUrl, $event->solrCollectionName, [
            'add-field' => [
                'name' => 'custom_field',
                'type' => 'text_general',
                'indexed' => true,
                'stored' => true,
            ],
        ]);
    }
}
```

::: tip
See `RZ\Roadiz\SolrBundle\EventListener\DefaultSolrInitializationFieldsSubscriber` for a real example (ASCII folding filter, French stemmer swap, `DateRangeField` type).
:::

## More Information

For complete documentation on using Apache Solr with Roadiz, see the [Use Apache Solr](../first-steps/use_apache_solr.md) guide and the [Extending Solr](../../extensions/extending_solr.md) guide.
