# The Provider/Persister SPI and the generic CRUD handler

Every JSON:API endpoint the bundle serves — read, write, related, relationship —
goes through one storage-agnostic data layer. Two tagged SPIs, resolved **per
type**, and a single generic handler that drives both. You never write a
controller, and you never write a per-type operation handler: the bundle ships
one [`CrudOperationHandler`](../src/Operation/CrudOperationHandler.php) that
dispatches the whole [operation set](https://github.com/haddowg/json-api/blob/main/docs/operations.md)
over the SPIs.

This page is the hub for Section D. It is the mental model you need before
reading [the Doctrine reference adapter](doctrine.md) (the zero-config default)
or [writing your own provider](custom-data-providers.md). The core vocabulary
this page builds on — [filters](https://github.com/haddowg/json-api/blob/main/docs/filters.md),
[sorts](https://github.com/haddowg/json-api/blob/main/docs/sorts.md),
[pagination](https://github.com/haddowg/json-api/blob/main/docs/pagination.md),
the [response value objects](https://github.com/haddowg/json-api/blob/main/docs/responses.md) —
is owned by core and linked, not re-explained.

## The two SPIs

Data access is split in half. Reads go through a
[`DataProviderInterface`](../src/DataProvider/DataProviderInterface.php); writes
go through a [`DataPersisterInterface`](../src/DataPersister/DataPersisterInterface.php).
Each is a Symfony service, auto-tagged by autoconfiguration, and resolved per
type by a registry. A type that registers neither has no endpoints; a type with a
provider but no persister is read-only; a type with both is full CRUD. Which
endpoints exist falls out of which capabilities you wire — see
[capability composition](capability-composition.md).

### `DataProviderInterface` — the read SPI

The interface has **nine** methods, and all nine are **mandatory** on the bare
interface — a PHP interface carries no bodies, so implementing
`DataProviderInterface` directly means stubbing every one. The first three answer
the read endpoints (`supports`, `fetchOne`, `fetchCollection`); the other six are
the relationship / batch / match / pivot seams.

Rather than hand-stub the six, extend the
[`AbstractDataProvider`](../src/DataProvider/AbstractDataProvider.php) base class:
it leaves the three read methods abstract and supplies a **neutral default** for the
other six — each the value the caller treats as "this capability is absent". So a
thin provider writes only `supports` / `fetchOne` / `fetchCollection`. A type whose
relations are actually served overrides the relevant seam (see the per-method notes
below — in particular a **filtered to-one** type must override the two
`relatedToOneMatches*` methods). The signatures are elided here for readability;
the [full interface](../src/DataProvider/DataProviderInterface.php) is the
authority:

```php
interface DataProviderInterface
{
    public function supports(string $type): bool;

    public function fetchOne(string $type, string $id): ?object;

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult;

    public function fetchRelatedCollection(/* relatedType, parent, relation, criteria, request */): CollectionResult;

    /** @return array<int|string, int> parentWireId => count */
    public function countRelated(/* type, parents, relation, criteria, request */): array;

    // --- relationship / batch / to-one-match / pivot seams ---
    // (AbstractDataProvider supplies neutral defaults; documented below) ---

    public function fetchRelatedCollectionBatch(/* parentType, parents, relation, criteria, request */): RelatedBatch;

    public function relatedToOneMatches(/* relatedType, related, relation, criteria, request */): bool;

    /** @return array<string, bool> parentWireId => target-matches */
    public function relatedToOneMatchesBatch(/* parentType, parents, relation, criteria, request */): array;

    /** @return array<string, array<string, mixed>> relatedId => [pivotField => wire value] */
    public function fetchRelationshipPivot(string $type, object $parent, RelationInterface $relation): array;
}
```

- `supports()` tells the registry which type(s) this provider answers for.
- `fetchOne()` returns the single resource or `null` — the handler maps `null` to
  a JSON:API `404`.
- `fetchCollection()` receives a fully-resolved `CollectionCriteria` (below) and
  returns a `CollectionResult`.
- `fetchRelatedCollection()` is the related-endpoint twin of `fetchCollection()`:
  the to-many collection reachable from `$parent` through `$relation`, scoped to
  the parent then filtered/sorted/windowed per the **related** type's vocabulary
  ([relationships](relationships.md) covers the endpoint; [doctrine](doctrine.md)
  covers the push-down). It also threads `relation->isCountable()`: a non-countable
  relation paginates **count-free** — a `null` total with
  `windowed: true` and a `hasMore` probe on the `CollectionResult`.
  `fetchRelatedCollection()`'s `AbstractDataProvider` default is an **empty,
  unwindowed `CollectionResult`** (no members, no pagination meta) — override it to
  serve a to-many related endpoint.
- `countRelated()` is the count-only batch seam for `?withCount` and countable
  relations: the cardinality of `$relation` for a whole page of `$parents` as a
  `wireId => count` map — ONE grouped, pushed-down count, no N+1. A pivot relation
  counts its association rows; a polymorphic to-many is counted in memory but
  throws on the Doctrine reference ([relationships](relationships.md) covers
  `countable()`/`?withCount`). The `AbstractDataProvider` default is the **empty
  count map** `[]` (the type reports no cardinalities). Each count must equal the rows
  `fetchRelatedCollection()` would return for that parent with the same criteria, so
  apply the same scoping there: a provider that hides rows from its related reads has
  to leave them out of its counts too.
- `fetchRelatedCollectionBatch()` is the page-at-a-time twin of
  `fetchRelatedCollection()`: it answers a whole page of `$parents` for one relation
  in a single store round-trip, returning a `RelatedBatch` keyed by parent wire id.
  It is what the include batcher (`?include` and always-rendered to-many linkage, no
  N+1) and the windowed-include batch drive — so it serves the same automatic include batching the Doctrine layer does
  ([doctrine → eager-loading includes](doctrine.md#eager-loading-includes-no-n1)). A
  relation a provider cannot batch returns **`RelatedBatch::unsupported()`**, and the
  caller renders that relation's includes lazily — which is also the
  `AbstractDataProvider` default. A paginated to-many's include or linkage is its first
  page, so for one the caller falls back to `fetchRelatedCollection()` per parent
  instead. An empty `new RelatedBatch([])` instead says every
  parent has no members (see
  [custom data providers](custom-data-providers.md#eager-loading-include-is-automatic-no-extension-no-extra-dependency)).
  It is also called on the provider of a relation's related type, when that provider
  scopes its related reads and the parent type has another provider: the parents are
  then of another type, keyed by their own wire ids, and a to-one's target comes from
  the batch, so the parent model needs no getter for it. `unsupported()` keeps that
  relation read one parent at a time
  ([batching a relation into a type you serve](custom-data-providers.md#batching-a-relation-into-a-type-you-serve)).
- `relatedToOneMatches()` / `relatedToOneMatchesBatch()` answer "does this to-one's
  target survive the relation's `?filter`?" for the single-resource (`relatedToOneMatches`)
  and the batched include/primary (`relatedToOneMatchesBatch`) paths. When the answer
  is `false` the handler nulls the to-one — `data: null` on
  `GET /{type}/{id}/{toOneRel}?filter[…]`, null linkage on
  `…/relationships/{toOneRel}?filter[…]`, dropped from `included` on
  `relatedQuery[<toOneRel>][filter]` on a response rendering the relation's parent
  (covered on [relationships](relationships.md)). A `[filter]` is the only `relatedQuery` member a
  to-one accepts — a `[sort]`/`[page]` on a to-one path is a `400`. The
  `AbstractDataProvider` defaults are **all-match** — `relatedToOneMatches()` returns
  `true`, and `relatedToOneMatchesBatch()` returns the full `wireId => true` map —
  because a base provider that does not filter its to-ones must *never* null one:
  `false` (or an empty `[]` map, which the caller reads as no-match for every parent)
  would null a *matching* to-one. **A type whose to-one relations are filtered must
  override both** to probe the target (and, for the batch, to key the map by the
  serializer's wire id rather than the conventional `id` member the default reads).
- `fetchRelationshipPivot()` returns the stored pivot meta for a pivot relation's
  current members (`relatedId => [pivotField => wire value]`), so the validator folds
  a stored row under an incoming partial pivot update. A non-pivot relation, or a
  provider that stores no pivot data, returns `[]`, the `AbstractDataProvider` default;
  the in-memory provider returns the rows it keeps beside the parent.

The interface is `@template-covariant TEntity of object`. A single-type provider
is `DataProviderInterface<Album>`; a multi-type provider (like the Doctrine one)
is `DataProviderInterface<object>`. The covariance lets the registry hold a
heterogeneous set as `DataProviderInterface<object>` while a single-model provider
stays precisely typed.

A provider can also implement five optional interfaces the bundle checks for. The
first four are covered on [custom data providers](custom-data-providers.md#saying-whether-related-reads-are-scoped),
the last on [actions](actions.md#taking-the-types-filters):

| Interface | Method | Answers |
| --- | --- | --- |
| [`ScopesRelatedReadsInterface`](../src/DataProvider/ScopesRelatedReadsInterface.php) | `scopesRelatedReads(RelationInterface $relation): bool` | whether the provider's related reads filter rows, so included and linkage data must be loaded through it rather than read off the parent. `AbstractDataProvider` answers `false`; a provider without the interface counts as scoping every relation. |
| [`AdmitsRowsInterface`](../src/DataProvider/AdmitsRowsInterface.php) | `admitRows(string $type, array $rows, JsonApiRequestInterface $request): array` | which of a set of rows the provider's scope admits, in one probe: used for computed (`extractUsing()`) relations and polymorphic members. Without it each row goes through `fetchOne()`. |
| [`LoadsRowsInterface`](../src/DataProvider/LoadsRowsInterface.php) | `loadRows(array $rows): array`, `loadCollections(array $collections): void` and `identifies(string $type, string $property): bool` | loads what a computed (`extractUsing()`) relation's closure returned that is still unloaded, such as Doctrine proxies and lazy collections, all at once, and leaves out the rows that no longer exist. Used when a document reads the targets past their id, or iterates a collection. Without it they render as the closure returned them. |
| [`FetchesByIdsInterface`](../src/DataProvider/FetchesByIdsInterface.php) | `fetchByIds(string $type, array $ids, JsonApiRequestInterface $request): array` and `scopesFetchByIds(string $type): bool` | the rows for a list of wire ids, in one query: used to load a `MorphTo` declared with `identifiedBy()`. Without it each id goes through `fetchOne()`. |
| [`QueriesFilteredCollectionInterface`](../src/DataProvider/QueriesFilteredCollectionInterface.php) | `queryFiltered(string $type, CollectionCriteria $criteria, ActionDescriptor $action): ?object` and `eachFiltered(string $type, CollectionCriteria $criteria, ActionDescriptor $action, int $batch): iterable` | the rows a collection action's filters select, as a native query and in id-ordered batches. Without it `ActionContext::filtered()` throws. |

The Doctrine provider implements all five; the in-memory one implements
`ScopesRelatedReadsInterface`, `FetchesByIdsInterface` and
`QueriesFilteredCollectionInterface`.

Tagged `haddowg.json_api.data_provider`
([`JsonApiBundle::DATA_PROVIDER_TAG`](../src/JsonApiBundle.php)). Implement the
interface, return `true` from `supports()` for your type, and autoconfiguration
tags the service — no manual registration.

### `DataPersisterInterface` — the write SPI

```php
interface DataPersisterInterface
{
    public function supports(string $type): bool;

    public function instantiate(string $type): object;

    public function create(string $type, object $entity): object;

    public function update(string $type, object $entity): object;

    public function delete(string $type, object $entity): void;

    public function mutateRelationship(
        string $type,
        object $entity,
        RelationInterface $relation,
        ToOneRelationship|ToManyRelationship $linkage,
        Mode $mode,
        bool $flush = true,
    ): object;
}
```

- `instantiate()` hands the handler a blank instance for the hydrator to populate
  on create. The persister owns the storage mapping, so it owns instantiation —
  this is why the [Doctrine persister](doctrine.md) can call a constructor that
  needs no argument and build any other entity without one
  (`ClassMetadata::newInstance()`).
- `create()`/`update()` commit and return the entity; `delete()` returns nothing.
  Entities flow as plain `object` — the handler resolves the persister by type and
  never needs a narrower static type, so (unlike the covariant read provider) this
  contract is not templated.
- `mutateRelationship()` applies a relationship-endpoint mutation. Core has
  already loaded the parent and validated the request shape; the persister
  resolves the linkage's resource-identifier ids to the actual related
  objects/references and mutates the association under the
  [`Mode`](https://github.com/haddowg/json-api/blob/main/docs/relationship-mutation.md)
  — one of `Replace`, `Add` or `Remove` (the
  [handler match block](#the-crudoperationhandler) maps the three relationship
  operations onto these cases). The `ToOneRelationship`/`ToManyRelationship`
  linkage VOs are core's too. The same seam is reused for relationships embedded
  in a whole-resource write — see [relationships](relationships.md) for the
  endpoint, [validation](validation.md) for the write path's validation hooks. For
  a **pivot `belongsToMany`** (an association-entity-backed relation with writable
  pivot fields) the reference Doctrine persister reads each linkage member's pivot
  `meta` off the `ToManyRelationship` here and applies the association-entity diff
  (upsert / reorder-in-place / remove) — Doctrine-only; a custom persister owns its
  own pivot handling (see [doctrine.md](doctrine.md#belongstomany-pivot-data)).
  The handler has already rejected identifiers the related type's provider does not
  serve, so every id the persister gets names a row. When a related type is scoped, a
  `Replace` linkage also carries the current members the scope hides, so applying it as
  given leaves them in place (see
  [relationships → written linkage](relationships.md#written-linkage-is-checked-against-the-related-types-provider)).

#### The `$flush` subtlety

`mutateRelationship()` carries `bool $flush = true`. Relationship **endpoints**
commit per mutation (`$flush = true`). But a **whole-resource write** that embeds
relationships in `data.relationships` applies each one with `$flush = false`, so
the single `create()`/`update()` owns the commit — a not-yet-persisted create
target is never flushed mid-association. You only need this distinction
when writing a custom persister; the handler sets it for you.

A persister that never serves the `…/relationships/{rel}` write endpoints (nor
embeds relationships in whole-resource writes) can extend the
[`AbstractDataPersister`](../src/DataPersister/AbstractDataPersister.php) base class:
it leaves the five write methods abstract and supplies a default
`mutateRelationship()` that **throws** a clear `\LogicException`. The handler calls
`mutateRelationship()` only for a relationship write, so a persister that never
mutates relationships simply never triggers it; one that exposes a writable
relationship overrides it.

#### Optional persister capabilities

Optional interfaces extend a persister:

- [`TransactionalDataPersisterInterface`](../src/DataPersister/TransactionalDataPersisterInterface.php)
  (`beginTransaction()`, `commit()`, `rollback()`) gives every write through the
  persister one transaction. The handler opens it before a create, update, delete or
  relationship write's first step, so the body's relationships, hydration, validation and
  every before hook run in it, and commits it after the persister's write (see
  [lifecycle hooks](lifecycle-hooks.md#hooks-run-inside-the-writes-transaction)). A
  [custom action](actions.md#transactions) called with a writing method runs in one too, and an
  [Atomic Operations](atomic-operations.md) batch runs all its writes in one. A persister
  that doesn't implement it writes without a transaction, and a batch that touches its
  type is refused. `rollback()` has to undo everything since the matching
  `beginTransaction()`, including a transaction a hook opened inside it and left open, and
  must be safe to call after a failed `commit()`. Both shipped persisters do this. The
  Doctrine one also keeps managed what the `EntityManager` held before the transaction
  and detaches what the rolled-back writes touched, so no later flush writes them (see
  [doctrine](doctrine.md#what-a-rollback-leaves-managed)). A persister that has to queue
  work only once the write is durable registers it on
  [`AfterCommit`](lifecycle-hooks.md#running-code-after-the-commit).
- [`DefersRelationshipWritesInterface`](../src/DataPersister/DefersRelationshipWritesInterface.php)
  (`writeDeferred()`, `defer()`) keeps the relationship writes it is handed with `$flush = false` in
  memory until the write's before hooks have run (see
  [lifecycle hooks](lifecycle-hooks.md#relationship-writes-reach-the-database-after-the-before-hooks)).
  The relationship endpoints then hand it `$flush = false` too and call `writeDeferred()`
  after `BeforeRelationshipCommit`. A create or update writes what is held in its own
  `create()` or `update()`, and the handler calls `writeDeferred()` after them as well, so an
  override that skips the held writes loses nothing; `writeDeferred()` does nothing when
  nothing is held. Both shipped persisters implement it, and refuse with a `LogicException`
  to commit a transaction while writes made inside it are still held. A foreign key the
  related type's own persister writes is handed to the parent's persister through `defer()`,
  to run with its other held writes; the in-memory persister runs it at once. Without the
  interface, the relationship endpoints hand the persister `$flush = true` and a foreign key
  is written as it applies.
- [`WritesForeignKeysInterface`](../src/DataPersister/WritesForeignKeysInterface.php)
  (`writeForeignKey()`, `requiresForeignKey()`) writes the foreign key a relation declared
  with one reads through, on the rows of the related type it serves: the handler hands it
  the rows joining the parent and the rows leaving it (see
  [relationships → writing through a foreign key](relationships.md#writing-through-a-foreign-key)).
  [`WritesPolymorphicForeignKeysInterface`](../src/DataPersister/WritesPolymorphicForeignKeysInterface.php)
  extends it with `writePolymorphicForeignKey()`, which writes a foreign key that names a
  `MorphTo`, as `MorphMany` and `MorphOne` declare. It is handed the parent's type, since
  the row's type field has to name it:

  ```php
  public function writePolymorphicForeignKey(string $relatedType, ForeignKey $foreignKey, string $parentType, mixed $parentKey, array $attach, array $detach, bool $flush = true): void
  {
      $morph = $foreignKey->morphColumns();
      foreach ($detach as $note) {
          $note->{$morph->type} = null;
          $note->{$morph->id} = null;
      }
      foreach ($attach as $note) {
          $note->{$morph->type} = $morph->storedValueFor($parentType); // 'posts', or its typeMap key
          $note->{$morph->id} = $parentKey;                             // the parent's decoded wire id
      }
      $this->notes->save([...$attach, ...$detach]);
  }
  ```
- [`ReportsMovedMembersInterface`](../src/DataPersister/ReportsMovedMembersInterface.php)
  (`movedMembers()`) reports each child a to-many add or replace would take from
  another parent, so the handler can dispatch a `BeforeMemberMoveEvent` and the
  security subscriber can check it (see
  [doctrine → moving a child between parents](doctrine.md#moving-a-child-between-parents)).
- [`IdentifiesInverseRelationInterface`](../src/DataPersister/IdentifiesInverseRelationInterface.php)
  (`inverseOf()`) names the related type's to-one that holds the parent of a relation the
  persister writes, so a write that would move a member can respect that to-one's
  `cannotReplace()` (see
  [a member that may not change parent](lifecycle-hooks.md#a-member-that-may-not-change-parent)).
- [`ReportsMovedToOneMemberInterface`](../src/DataPersister/ReportsMovedToOneMemberInterface.php)
  (`movedToOneMember()`) reports the row a to-one replace would take from another parent,
  for a persister whose has-one keeps its key on the related row. The handler gates it the
  same way.
- [`DeclaresWriteRefusalsInterface`](../src/DataPersister/DeclaresWriteRefusalsInterface.php)
  (`canRefuseDetachment()`, `canMissLinkage()`) tells the OpenAPI document which
  relationship write refusals the persister can raise. `canRefuseDetachment()` answers
  whether a write to a relation can be refused for leaving a member without a parent it
  needs, which adds `403` `FULL_REPLACEMENT_PROHIBITED` and `REMOVAL_PROHIBITED`.
  `canMissLinkage()` answers whether the persister can answer `404` for linkage naming a
  related resource; linkage to a related type a provider serves is checked against that
  provider first, so the `404` stays there whatever it returns. A persister without the
  interface gets every one of these codes in its document, since the bundle can't see what
  it does. Both shipped persisters implement it: the Doctrine one answers from the mapping
  and the in-memory one returns `false` for both. A persister that never refuses either
  write says so:

  ```php
  public function canRefuseDetachment(string $type, RelationInterface $relation): bool
  {
      return false; // clearing or replacing a relation always succeeds
  }

  public function canMissLinkage(string $type, RelationInterface $relation): bool
  {
      return false; // every related type it links to is served by a provider
  }
  ```

  A relation declared with a foreign key asks the related type's persister instead,
  through `WritesForeignKeysInterface::requiresForeignKey()`.

A resource can also take instantiation and deletion away from the persister by
implementing `InstantiatesEntityInterface` or `DeletesEntityInterface` (see
[doctrine → instantiation](doctrine.md#instantiation) and [deleting without the persister](doctrine.md#deleting-without-the-persister)).

Tagged `haddowg.json_api.data_persister`
([`JsonApiBundle::DATA_PERSISTER_TAG`](../src/JsonApiBundle.php)).

## Resolution: priority + first-supports-match

Both registries —
[`DataProviderRegistry`](../src/DataProvider/DataProviderRegistry.php) and
[`DataPersisterRegistry`](../src/DataPersister/DataPersisterRegistry.php) —
resolve a type the same way: walk the tagged services in **descending tag
`priority`** order (the standard `tagged_iterator` semantics) and return the
**first** whose `supports()` is `true`.

```php
public function forType(string $type): DataProviderInterface
{
    foreach ($this->providers as $provider) {
        if ($provider->supports($type)) {
            return $provider;
        }
    }

    throw new \LogicException(\sprintf('No JSON:API data provider is registered for type "%s".', $type));
}
```

This is the override recipe. The bundled Doctrine provider and persister register
at **`-128`** — always last, always the fallback. An application provider tagged
at the default priority (`0`) sorts ahead of Doctrine and **shadows** it for the
types its `supports()` claims, with **no configuration at all**. The example app's
[`OverridingArtistProvider`](../examples/music-catalog-symfony/src/Provider/OverridingArtistProvider.php)
is exactly this shape — a default-priority provider for `artists` that wins by
priority over the still-wired Doctrine fallback:

```php
final class OverridingArtistProvider implements DataProviderInterface
{
    public function __construct(private readonly DoctrineDataProvider $doctrine) {}

    public function supports(string $type): bool
    {
        return $type === 'artists';
    }

    public function fetchOne(string $type, string $id): ?object
    {
        if ($id === self::SENTINEL_ID) {
            return new Artist(id: self::SENTINEL_ID, name: self::NAME, slug: self::SENTINEL_ID, trackCount: 0);
        }

        return $this->doctrine->fetchOne($type, $id);
    }

    // …delegate fetchCollection / fetchRelatedCollection to the Doctrine provider
}
```

A couple of things to know:

- **Priority is a tag attribute, not registry behaviour.** The registry trusts the
  injected iteration order; the container sorts. Raise a provider above `0` only if
  it must beat another non-default provider, never to beat Doctrine.
- **No match is a `LogicException`, never a `404`.** A registered type with no data
  source is a wiring bug surfaced at request time, distinct from a `404` (a row
  that does not exist). Compile-time guards catch the common cases earlier — see
  [resources](resources.md) and [capability composition](capability-composition.md).

[Custom providers](custom-data-providers.md) walks through the full override
how-to, including reusing the criteria applier so a shadow stays spec-conformant.

## The collection criteria

A `fetchCollection()` (and `fetchRelatedCollection()`) call receives a
[`CollectionCriteria`](../src/DataProvider/CollectionCriteria.php) — everything the
provider needs to answer, pre-resolved by the handler so providers stay decoupled
from core's `AbstractResource` API:

```php
final readonly class CollectionCriteria
{
    public function __construct(
        public QueryParameters $queryParameters,
        public array $filters = [],     // list<FilterInterface> — the DECLARED vocabulary
        public array $sorts = [],       // list<SortInterface>   — the DECLARED vocabulary
        public ?WindowInterface $window = null,
        public array $defaultSort = [], // list<SortDirective>   — applied only with no ?sort
        public array $aliasOf = [],     // array<string,string>  — bundle-only pivot-alias routing hint
        public bool $wantsCount = false,
        public ?JsonApiRequestInterface $request = null,
    ) {}
}
```

`$filters`/`$sorts` are the **declared** vocabularies (the resource's `filters()`
/ `allSorts()`) — what the requested `filter[…]`/`sort` keys are matched against,
not the request itself. `$defaultSort` is the resource's
[`defaultSort()`](https://github.com/haddowg/json-api/blob/main/docs/sorts.md#defaultsort-the-order-with-no-sort)
directives, or on a related read the relation's default read order (its own
`defaultSort()`, else the related type's), applied by the `CriteriaApplier` **only when the request carries no
`sort`** (an explicit `?sort=` overrides it entirely); each default is matched
against `$sorts` exactly as a requested sort is, so it executes through the same
sort handler. `$window` is the pagination fetch window to push down to the store,
or `null` for an unpaginated fetch; it is the polymorphic `WindowInterface`, and a
count-based provider narrows to the `OffsetWindow` it can execute. `$aliasOf` is a
**bundle-only** routing hint (no core change) mapping a filter/sort key to a
non-root query alias the `CriteriaApplier` applies it on — populated **only** on the
Doctrine pivot paths (pivot keys → the `pivot` join alias, a default directive
naming a pivot field included) and empty (so provably inert) on every other Doctrine
path and **every** in-memory path, where each key resolves to the query root. `$request` is the request the fetch
answers. A [sort family](https://github.com/haddowg/json-api/blob/main/docs/sorts.md#sort-families-keys-matched-by-prefix)
or [filter family](https://github.com/haddowg/json-api/blob/main/docs/filters.md#filter-families-keys-matched-by-prefix)
needs it to resolve a key, so a provider that builds its own criteria should pass it
along. A programmatic fetch with no request can still filter and sort by exact keys.

### `CriteriaApplier` — spec semantics, decided once

[`CriteriaApplier`](../src/DataProvider/CriteriaApplier.php) is the shared half of
a collection fetch. It matches the requested keys against the declared
vocabularies and applies each match to a provider-native query through the
provider's core [filter/sort handlers](https://github.com/haddowg/json-api/blob/main/docs/adapters.md),
threading the query value through (`TQuery` is a `QueryBuilder` for Doctrine, a
`list` in memory):

```php
public function apply(
    CollectionCriteria $criteria,
    mixed $query,
    FilterHandlerInterface $filterHandler,
    SortHandlerInterface $sortHandler,
): mixed
```

Because every provider runs this same matching, the spec semantics are decided in
one place and a provider only ever differs in *execution*:

- declared filter defaults folded into the requested map (an absent key takes its
  filter's declared default; a requested key always wins) via core's
  `FilterDefaults`;
- filter keys match through core's
  [`FilterMatcher`](https://github.com/haddowg/json-api/blob/main/docs/filters.md#matching-requested-filters-filtermatcher),
  so an exact key wins and a filter family answers `<prefix>.<suffix>`, handing the
  handler the concrete filter it resolves to;
- an unknown filter key → `400` (`FilterParamUnrecognized`), and so is a family's bare
  prefix or a suffix its resolver returns `null` for;
- a [list filter's](https://github.com/haddowg/json-api/blob/main/docs/filters.md#declaring-a-list-acceptslist)
  value is read as its list of members: the array form always, the comma form only
  while the list is delimited, and anything else is a `400` (`FilterValueInvalid`);
- sorting against an empty sort vocabulary → `400` (`SortingUnsupported`);
- an unknown sort field → `400` (`SortParamUnrecognized`);
- sort keys match through core's
  [`SortMatcher`](https://github.com/haddowg/json-api/blob/main/docs/sorts.md#reading-the-requested-sorts),
  so an exact key wins and a sort family answers `<prefix>.<suffix>`, handing the
  handler the concrete sort it resolves to;
- with no `sort` requested, the criteria's default directives apply (an explicit
  `?sort=` overrides them); each default is validated against the declared sort
  vocabulary just like a requested sort, and routes through `$aliasOf` like one;
- the `-` prefix → descending; sorts passed as one composite call (they do not
  compose commutatively, so the handler owns the combination).

**Pagination windowing is the provider's job, not the applier's.** The applier
never slices — how a window executes (`LIMIT`/`OFFSET` vs `array_slice`) is the
provider's concern. This is deliberate: it keeps the in-memory provider an
attributable conformance witness for Doctrine (both run the identical applier;
only the window execution differs). A custom provider **should** reuse
`CriteriaApplier` to stay spec-conformant — see
[custom providers](custom-data-providers.md).

While the *slice* is the provider's, the **decision** of what to fetch and how to
shape the `CollectionResult` — no window vs offset window, countable vs count-free,
the `limit + 1` probe that powers a count-free `hasMore` — is centralised in core's
[`WindowExecutor::run()`](https://github.com/haddowg/json-api/blob/main/src/Collection/WindowExecutor.php).
Both bundle providers route their window/count tail through it, supplying only
store-specific closures (`all`/`count`/`page`/`probe` — `QueryBuilder`-backed for
Doctrine, `array_slice`/`count` for in-memory). A custom provider can do the same
rather than re-deriving the countable-vs-count-free branch logic; the cursor (keyset)
window has its own `runCursor()` entry point on the same executor (see
[pagination → cursor](pagination.md#cursor-keyset-pagination)).

### Convenience filters

`Where::make('name', 'name', 'like')` works, but it makes you hand-wire the operator,
the value coercion and the OpenAPI schema yourself — and `Where::make('age', 'age', '>=')`
compares the raw **string** `'18'`, so `'18' >= '5'` is a *string* comparison (a
footgun). The **convenience filter library** ships intent-named strategies that bake
in the operator, a typed value coercion, the matching value constraint *and* the
OpenAPI value schema from one declaration. They run identically on both providers
(the Doctrine handler translates each to push-down DQL, the in-memory handler is the
conformance witness):

```php
use haddowg\JsonApi\Resource\Filter\Contains;
use haddowg\JsonApi\Resource\Filter\StartsWith;
use haddowg\JsonApi\Resource\Filter\EndsWith;
use haddowg\JsonApi\Resource\Filter\GreaterThan;
use haddowg\JsonApi\Resource\Filter\Numeric;
use haddowg\JsonApi\Resource\Filter\Boolean;
use haddowg\JsonApi\Resource\Filter\Range;
use haddowg\JsonApi\Resource\Filter\DateRange;

public function filters(): array
{
    return [
        // Strings — case-insensitive (ASCII) substring / prefix / suffix.
        Contains::make('title'),          // ?filter[title]=comput   (LIKE '%comput%')
        StartsWith::make('sku'),          // ?filter[sku]=AB         (LIKE 'AB%')
        EndsWith::make('domain'),         // ?filter[domain]=.io     (LIKE '%.io')

        // Numbers — coercion + a numeric value constraint, so '18' > '5' is numeric.
        GreaterThan::make('age'),         // also GreaterThanOrEqual / LessThan / LessThanOrEqual
        Numeric::make('rating'),          // = with numeric coercion (kills the string-compare footgun)
        Boolean::make('active', 'is_active'),

        // Structured ranges — min/max in ONE key, either bound optional.
        Range::make('rating', 'averageRating'),   // ?filter[rating][min]=9&filter[rating][max]=10
        DateRange::make('published', 'published_at'), // ?filter[published][min]=1995-01-01T00:00:00Z
    ];
}
```

Need an operator the built-ins don't cover? Author a custom `FilterInterface` and
teach the Doctrine handler to push it down via the **arm seam** —
[`DoctrineFilterArmInterface`](doctrine.md#custom-filters-and-sorts-the-arm-seam)
(the sort twin is `DoctrineSortArmInterface`); an autoconfigured, tagged service the
handler dispatches to before falling back to `UnsupportedFilter`. Registered arms
run identically over the in-memory witness via core's array-arm counterpart.

`Contains`/`StartsWith`/`EndsWith` and the numeric/boolean strategies are thin
`Where` subclasses presetting an operator (the two prefix/suffix operators `starts`/`ends`
are new in this library) — the handler's existing `Where` arm dispatches them. `Range`
and `DateRange` are a **structured** filter: their wire value is nested —
`?filter[<key>][min]=…&filter[<key>][max]=…` (Symfony parses it into `['min' => …, 'max' => …]`),
either bound optional so an open-ended range works (`min` alone is a `>=`, `max` alone
a `<=`, both absent a no-op). A **blank** bound (`filter[rating][max]=`) is treated as
absent, so it is not a `400`. On Doctrine a `Range` is **two push-down `>=`/`<=`
predicates on one query** — no subquery, no fetch, no N+1. `DateRange` coerces each
bound, an RFC 3339 date-time with an offset, to a `\DateTimeImmutable`, so the
comparison is temporal not lexical, and a malformed bound, a bare date or one with no
offset is a clean `400` (see below). Over a column a `Date` field backs, a `DateRange`
compares calendar days instead: each bound is a full date such as `2026-10-01`,
documented as `format: date`, and a date-time bound is the `400`. Declare
`->calendarDays()` yourself for a date column no field of the type backs. All keep the usual `Where` ergonomics
(an optional second arg is the backing column, plus `->describedAs()` / `->example()` /
relation-scoped use).

In the [generated OpenAPI](openapi.md) each filter parameter carries its strategy's
description, and a `Range`/`DateRange` renders as an OAS `deepObject` parameter
(`style: deepObject, explode: true`) with a `{min, max}` object value schema —
documenting the nested wire shape precisely.

### Whether a column is set: `WhereSet`

Read or archived state kept as a nullable timestamp filters with core's
[`WhereSet`](https://github.com/haddowg/json-api/blob/main/docs/filters.md#whether-a-column-is-set-whereset):
`true` matches the rows whose column IS NOT NULL and `false` the rows where it IS NULL.
Its value is always a list of booleans, so a client sends `true,false`, or the array
form, to ask for both, which is how it overrides a default:

```php
use haddowg\JsonApi\Resource\Filter\WhereSet;

WhereSet::make('archived', 'archivedTs')->default(false), // GET /inbox-items leaves archived items out
WhereSet::make('read', 'readTs'),
```

`GET /inbox-items?filter[archived]=true` asks for archived items only, and
`filter[archived]=true,false` for every item. A member that isn't a boolean is a `400`
`FILTER_VALUE_INVALID`, with or without `symfony/validator`, since the filter reads its
own value. On Doctrine it is `IS NULL` or `IS NOT NULL` on the main query, and both
values add no predicate. A relation keeps the related type's default unless it declares
[`withoutFilterDefaults()`](relationships.md), and it works in `relatedQuery[<path>][filter]`
and as a [collection action's filter](actions.md). `WhereNull` and `WhereNotNull` are
unchanged: they apply when the key is present and ignore its value.

A condition the server composes, rather than one column, is a `WhereMatches` toggle:

```php
WhereMatches::make('changed', [WhereColumn::make('revision', '<>', 'publishedRevision')]),
WhereMatches::make('orphaned', [WhereNull::make('label')]),
```

`filter[changed]=true` keeps the rows every child matches and `filter[changed]=false`
every other row, so the two are always the whole collection, a row whose condition is
unknown in SQL included under `false`. Its value is one boolean, and `true,false` is a
`400`. Each child needs no value: `WhereNull`, `WhereNotNull`, `WhereHas`, `WhereColumn`,
a filter pinned with `fixed()`, or a group of those, and a child may reach
`->through()` a relation. `WhereColumn` compares two columns of the row, or with
`->through()` a column of the row with one on the type a path of to-one relations
reaches, scoped like any traversal. Both run on the in-memory and Doctrine providers;
see [Doctrine's translation](doctrine.md#filter-translation-to-dql).

### Validating filter values

A filter is metadata: a key, a target column, an operator. By default any value a
client sends for a declared `filter[<key>]` flows straight to the provider — so a
mistyped value (`filter[age]=banana` on an integer column) reaches the data layer
and gets the provider's unhelpful default: a **silent non-match** in memory and on
a loosely-typed database (sqlite), or — on a **strict driver** such as Postgres —
a PDO type error (a `500`). Either way the client gets no useful signal.

A filter can **declare value constraints** so the bundle rejects a bad value with a
clean `400` *before* it ever reaches the provider. A value-carrying filter
(`Where`, `WhereIn`, `WhereNotIn`, `WhereIdIn`, `WhereIdNotIn`) gains the same
fluent shortcuts the `Id` field's format helper uses — they append the existing
core constraint vocabulary, so no new validator wiring is needed:

```php
use haddowg\JsonApi\Resource\Constraint\In;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;

public function filters(): array
{
    return [
        // Each member of filter[id]=… must be an integer.
        WhereIdIn::make()->integer(),
        // A four-digit year.
        Where::make('year')->pattern('^[0-9]{4}$'),
        // A v4 UUID reference; numeric() / boolean() / uuid() are also available.
        Where::make('ref')->uuid(4),
        // Any core constraint VO via constrain():
        Where::make('status')->constrain(new In(['active', 'archived'])),
    ];
}
```

| Builder              | Appends                                            |
| -------------------- | ------------------------------------------------- |
| `numeric()`          | `Pattern('^-?[0-9]+(?:\.[0-9]+)?$')` (int/decimal) |
| `integer()`          | `Pattern('^-?[0-9]+$')`                            |
| `uuid(?int $v)`      | `UuidFormat($v)` (any version, or pin one)         |
| `boolean()`          | `Pattern('^\s*(?i:true\|false\|1\|0\|on\|off\|yes\|no)\s*$\|^\s*$')` (case-insensitive, surrounding whitespace allowed; truthy `1`/`true`/`on`/`yes`, falsy `0`/`false`/`off`/`no`/`''` via `FILTER_VALIDATE_BOOLEAN`) |
| `pattern($regex)`    | `Pattern($regex)` (an ECMA-262 source)            |
| `constrain(...$c)`   | any core `ConstraintInterface`                     |

A violating value is core's
[`FilterValueInvalid`](https://github.com/haddowg/json-api/blob/main/src/Exception/FilterValueInvalid.php)
— a **`400`** with `source.parameter` on `filter[<key>]`, one error per violation:

```http
GET /articles?filter[id]=banana
```
```json
{
  "errors": [
    {
      "status": "400",
      "code": "FILTER_VALUE_INVALID",
      "title": "Filter value is invalid",
      "detail": "This value should be of type integer.",
      "source": { "parameter": "filter[id]" }
    }
  ]
}
```

It is deliberately a **`400`, not a `422`**: a bad query *parameter* (located by
`source.parameter`), not a document *semantic* error (a `422` located by
`source.pointer` — that is the [validator bridge](validation.md)). The same `400`
is rendered on **both** providers, because the validation runs on the value before
the filter reaches the data layer — turning the provider's unhelpful default (a
silent non-match, or a PDO `500` on a strict driver) into a deliberate client
error with `source.parameter`.

Mechanics, all decided in the handler before the `CollectionCriteria` is built:

- the value is checked through the **same** `ConstraintTranslator` that gives
  attribute constraints teeth (the [validator bridge](validation.md)) — so it is
  **optional** in exactly the same way: with `symfony/validator` absent a
  constrained filter is inert (its constraints are metadata core never executes),
  matching how attribute constraints degrade. A filter with no declared constraints
  is unaffected;
- only **client-supplied** values are validated, never a filter's author-set
  `default()` (a server-trusted value the `FilterDefaults` fold-in supplies);
- a **set** value (`WhereIn`/`WhereIdIn`/…) is split — array members, or the
  delimited string per `delimiter()` — and **each scalar member** is validated, so
  `integer()` applies to every id in `filter[id]=1,banana,3`. A filter declared with
  `acceptsList()` is read through core's `ListValue::values()` instead, so with
  `acceptsList(delimited: false)` each array member is validated whole, commas
  included, and a single string is a `400`. A `WhereIn` or `WhereNotIn` runs its
  `deserializeUsing()` after this check, so the constraints apply to the requested
  values and never to the list it returns;
- a filter that takes a single value refuses an array: `filter[title][]=x` or
  `filter[title][x]=y` on a `Where` is a `400` `FILTER_VALUE_INVALID` at `filter[title]`
  with the detail `filter[title] takes a single value.`, before any constraint runs. The
  set filters and a declared list keep their lists, a `Range` its bounds, a `WhereMorph`
  its `[type]` and `[id]`, and a custom filter that declares a list or describes an
  object, list or styled parameter reads its own value; a group takes an array only when
  every child reading its value does. Core makes the check in
  [`FilterMatcher::directives()`](https://github.com/haddowg/json-api/blob/main/docs/filters.md#a-filter-that-takes-a-single-value),
  so it holds without `symfony/validator` too, and a custom filter that reads a keyed
  value must declare that shape through `DescribesQueryParameter`;
- a requested key resolves through core's `FilterMatcher`, so a
  [filter family's](https://github.com/haddowg/json-api/blob/main/docs/filters.md#filter-families-keys-matched-by-prefix)
  key is validated against the constraints of the filter its resolver returns;
- it covers the **related-collection** endpoint too: a relation-scoped or
  related-resource constrained filter (see [relationships](relationships.md))
  validates its value the same way on `GET /{type}/{id}/{rel}`;
- the [convenience filters](#convenience-filters) **preset** their constraint, so a
  `Numeric`/`Range` rejects a non-numeric value and a `DateRange` a bound that is not an RFC 3339 date-time
  out of the box — for `Range`/`DateRange` each **present, non-blank** bound is
  validated individually (an open `filter[<key>][max]=` is never validated, so it does
  not `400`). A `DateRange` bound is additionally checked for **temporal validity**: a
  value that is shape-valid RFC 3339 but not a real date (`1997-13-99T00:00:00Z`, month
  13 and day 99, which a regex cannot reject) is a clean `400`, so a calendar-invalid bound never
  reaches the data layer where it would compare divergently across providers. Each bad
  bound is one error, and its `detail` is core's message for the date the range takes,
  such as `This value is not a date like 2026-10-01.` over calendar days, with its
  `source.parameter` naming the filter and the range's declared example when it has one.
- a `Where` comparing with an equality or ordering operator, a `WhereIn` and a `WhereNotIn`
  over a `DateTime`, `Date` or `Time` field, of the type or reached with `->through()`, read
  each value or member as that field's date when they declare no constraints of their own,
  so a malformed one is a `400` with the same message, one error per value. A good one is
  read as that field's date: Doctrine binds it as the column's date type, member by member for
  a list, and the in-memory provider compares a date by its day, a time by its time of day and
  a date-time as an instant, so both match the same rows. A bad date
  attribute on a write reads the same way, at its `source.pointer`. The messages are
  translatable, see [date messages](errors.md#date-messages).

See core's filter docs for the full decision.

### `CollectionResult`

A provider answers with a core
[`CollectionResult`](https://github.com/haddowg/json-api/blob/main/src/Collection/CollectionResult.php)
(`haddowg\JsonApi\Collection\CollectionResult`) — the materialized `->items` plus
the three fields that describe how it was windowed:

```php
class CollectionResult
{
    public function __construct(
        public readonly iterable $items,
        public readonly ?int $total = null,
        public readonly bool $windowed = false,
        public readonly bool $hasMore = false,
    ) {}
}
```

- `$total` is non-null **exactly when the fetch was windowed and counted**, and it
  is the count of the whole filtered collection *before* windowing — never
  `count($items)`. The handler needs it to build a count-based page
  (`links.last`/`meta.page.total` derive from it).
- `$windowed` distinguishes a **count-free** windowed page (a non-countable related
  to-many) from a plain unpaginated fetch — both carry a `null`
  total, but a count-free page was sliced to a page and must render
  `meta.page`/`links` *without* `total`/`last`. The handler reads it only when
  `$total` is `null`.
- `$hasMore` drives the count-free page's `next` link without a `COUNT` (the data
  layer typically fetches one item past the window to set it).

An unpaginated fetch leaves all three at their defaults (`null`/`false`/`false`) and
the handler renders a plain collection document. The class moved to core (it is the
data layer's answer on both providers); the count-free `windowed`/`hasMore` fields
power non-countable related-collection pagination — see
[relationships → counting relations](relationships.md#counting-relations-countable-and-withcount).

## The `CrudOperationHandler`

[`CrudOperationHandler`](../src/Operation/CrudOperationHandler.php) is the generic,
zero-per-type-handler CRUD engine. The
[`ServerFactory`](../src/Server/ServerFactory.php) wires it via
`Server::withHandler()`, so `Server::dispatch($operation)` has a target. It
implements core's `OperationHandlerInterface` and dispatches on the operation type:

```php
return match (true) {
    $operation instanceof FetchResourceOperation       => $this->fetch($operation),
    $operation instanceof FetchRelatedOperation         => $this->fetchRelated($operation),
    $operation instanceof FetchRelationshipOperation    => $this->fetchRelationship($operation),
    $operation instanceof CreateResourceOperation       => $this->create($operation),
    $operation instanceof UpdateResourceOperation       => $this->update($operation),
    $operation instanceof DeleteResourceOperation       => $this->delete($operation),
    $operation instanceof UpdateRelationshipOperation   => $this->mutateRelationship($operation, $operation->body(), Mode::Replace),
    $operation instanceof AddToRelationshipOperation    => $this->mutateRelationship($operation, $operation->body(), Mode::Add),
    $operation instanceof RemoveFromRelationshipOperation => $this->mutateRelationship($operation, $operation->body(), Mode::Remove),
    default                                              => ErrorResponse::fromException(new ResourceNotFound()),
};
```

It is constructed with the two registries, the
[`TypeMetadataResolver`](../src/Server/TypeMetadataResolver.php) seam (below), and
an **optional** `ResourceValidator` — `null` when `symfony/validator` is not
installed, in which case a write's values are checked for their JSON types alone. See [validation](validation.md)
for the validator and the silent-absence caveat.

### Reads

`fetch()` resolves the provider, then:

- a single fetch (`/{type}/{id}`) calls `fetchOne()` and maps `null` to a `404`,
  else renders `DataResponse::fromResource()`;
- a collection fetch resolves the resource's `filters()`/`allSorts()`/
  `pagination()` into a `CollectionCriteria`, calls `fetchCollection()`, and
  renders `DataResponse::fromPage()` when paginated (else
  `DataResponse::fromCollection()`).

The effective paginator follows core's `resource → server default` chain. The
bundle gives every server a **default paginator** whose client-controlled
`page[size]` is capped at
[`json_api.pagination.max_per_page`](configuration.md#paginationmax_per_page)
(default `100`), so a collection with no per-resource `pagination()` is paginated
**and protected from a page-size DoS** out of the box; set the cap to `0` to
install no built-in default (those collections render unpaginated), or
[register a custom paginator](configuration.md#customising-the-server-default-paginator)
(e.g. cursor) per server or for all. The cap concept is owned by core — see
[pagination.md → Capping the page size](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#capping-the-page-size).

The **singular-filter collapse**: if the client applied a filter the resource
declares [singular](https://github.com/haddowg/json-api/blob/main/docs/filters.md)
(`SupportsSingular`), the collection collapses to a zero-to-one response — the
first match or `null`, never an array, never paginated. The
example app's `artists` declares a singular `slug` filter; `GET
/artists?filter[slug]=radiohead` renders a single resource, and a no-match renders
`data: null` ([`ReadQueryTest`](../examples/music-catalog-symfony/tests/ReadQueryTest.php)).

### Writes

Writes share one shape: resolve the persister, drive core's per-type hydrator
(`Server::hydratorFor()`), commit, render. The steps from the first write step through
the persister's write run in one transaction when the persister is transactional, and
the after hooks run once it has committed.

- `create()` validates the body, hydrates a fresh `instantiate()` instance, applies
  any embedded relationships, persists, and renders `201`, with a `Location` header
  when the type serves fetch-one.
- `update()` loads the target through the read provider (`404` when absent),
  validates, hydrates onto it, applies relationships, persists, renders `200`.
- `delete()` loads the target (`404` when absent), deletes, renders `204`
  (`NoContentResponse::create()`).

The `Location` is `{base}/{uriType}/{id}`, the URL of the created resource's fetch-one
route. A create sends it only when the type serves that route: a type whose `operations`
leave out `Operation::FetchOne` answers `201` with no `Location`, since nothing is served
at that URL, and the created resource renders no `links.self` for the same reason. Opting out of the resource `self` link with `emitsSelfLink()` doesn't remove
the header. The segment is the resource's `uriType()` (see
[custom serializers/hydrators](custom-serializers-hydrators.md)); a bare pair with no
resource falls back to the type.
[`WriteTest`](../examples/music-catalog-symfony/tests/WriteTest.php) exercises all
three statuses and the `404`s end to end over Doctrine.

#### The relationship-strip subtlety

Core's hydrator populates id + attributes; a `data.relationships` member is **not**
hydrated by core (a scalar linkage id would land on a typed association property).
So the handler:

1. extracts the writable relationships from the body
   (`extractRelationships()`, reapplying core's read-only relationship gate, after
   `ReadOnlyRelationshipGuard` has refused the body when the server
   [rejects read-only relationships](relationships.md#a-read-only-relation-in-a-whole-resource-write));
2. strips `data.relationships` (`withoutRelationships()`) before core hydrates;
3. after hydration, sets each named association through
   `mutateRelationship(… Mode::Replace, flush: false)` so the persister resolves
   the linkage ids to managed references / stored objects;
4. lets the single `create()`/`update()` own the commit.

A whole-resource write that embeds relationships is exercised in
[`RelationshipMutationTest`](../examples/music-catalog-symfony/tests/RelationshipMutationTest.php).

### Relationship endpoints

The related/relationship read arms (`fetchRelated()`, `fetchRelationship()`) and
the three mutation arms all share a parent-load + relation-resolve shape, then
render or mutate. Per-relation endpoint exposure, polymorphic rendering, and the
mutability/cardinality guards are owned by [relationships](relationships.md); the
storage-correct apply rides `mutateRelationship()`, documented above.

### Customizing the handler

There is no per-type handler code to write. Customization composes through:

- a **higher-priority provider/persister** (override the data layer for one type);
- a **per-type serializer/hydrator override** (override the wire shape — see
  [custom serializers/hydrators](custom-serializers-hydrators.md));
- **decorating this handler** (the single global handler is overridable by
  decoration — see [handler decoration](custom-serializers-hydrators.md)).

## `TypeMetadataResolver` — tolerating a bare pair

The handler resolves each type's declarative metadata (its resource, its declared
relations) through the
[`TypeMetadataResolver`](../src/Server/TypeMetadataResolver.php) seam, not directly
off the `Server`. This is the capstone seam that lets the engine stay generic over
**both** a full `AbstractResource` and a **bare serializer/hydrator pair** — the
resource-less [standalone capabilities](capability-composition.md#the-three-standalone-attributes)
registered with just a serializer and hydrator and no field inventory — without
per-type branching.

```php
public function resourceFor(Server $server, string $type): ?AbstractResource
{
    try {
        return $server->resourceFor($type);
    } catch (NoResourceRegistered) {
        return null;
    }
}
```

`resourceFor()` returns `null` for a bare pair. So wherever the handler needs a
field inventory — filters, sorts, pagination, validation — a `null` resource means
those steps are simply skipped on that path: a bare-pair collection fetch passes
empty `$filters`/`$sorts` and no resource-level paginator, and writes through a
bare pair are not validated (a real gap a capability-composition user must know —
see [validation](validation.md)). `relationNamed()` sources relations
resource-first then from the type-keyed
[`RelationsRegistry`](../src/Server/RelationsRegistry.php), so a resource-less type
that declared [standalone relations](capability-composition.md) resolves the same
way as a resource.

## Where the data lives

The bundle ships two implementations of these SPIs, both in `src/` so they are
documented, copyable examples:

| Adapter | Provider / persister | Default priority | Covered in |
| --- | --- | --- | --- |
| Doctrine ORM | `DoctrineDataProvider` / `DoctrineDataPersister` | `-128` (fallback) | [doctrine](doctrine.md) |
| In-memory | `InMemoryDataProvider` / `InMemoryDataPersister` | (registered per type) | [custom providers](custom-data-providers.md) |

The Doctrine adapter is the zero-config default for any `#[AsJsonApiResource(entity:
…)]`-mapped type. The in-memory provider is a reusable worked example and a
conformance witness. Anything else — a static list, a reference dataset, a remote
API, a polymorphic to-many Doctrine cannot scope — is a custom provider over these
same SPIs.

## Next / See also

- [The Doctrine reference data layer](doctrine.md) — the zero-config default: the
  entity map, DQL filter/sort translation, related-collection scoping.
- [Custom providers, query extensions & the in-memory provider](custom-data-providers.md) —
  the override how-to and the in-memory provider construction.
- [Validation](validation.md) — the write path's optional Symfony Validator bridge.
- [Relationships](relationships.md) — the related/relationship endpoints the handler
  serves and `mutateRelationship()` applies.
- Core: [operations](https://github.com/haddowg/json-api/blob/main/docs/operations.md),
  [responses](https://github.com/haddowg/json-api/blob/main/docs/responses.md),
  [filters](https://github.com/haddowg/json-api/blob/main/docs/filters.md) /
  [sorts](https://github.com/haddowg/json-api/blob/main/docs/sorts.md) /
  [pagination](https://github.com/haddowg/json-api/blob/main/docs/pagination.md),
  [adapters](https://github.com/haddowg/json-api/blob/main/docs/adapters.md),
  [hydrators](https://github.com/haddowg/json-api/blob/main/docs/hydrators.md).
