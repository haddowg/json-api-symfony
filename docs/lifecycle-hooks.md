# Lifecycle hooks: author seams around every operation

The bundle drives every JSON:API request through one generic
[`CrudOperationHandler`](../src/Operation/CrudOperationHandler.php) (see
[lifecycle](lifecycle.md)). **Lifecycle hooks** are the author seam *into* that
flow: fixed points before and after each operation where your code runs — to
authorize a request, guard a delete, stamp an audit field, run imperative
validation the declarative bridge can't express, or shape a custom response —
without writing or decorating a handler.

> For **authorization specifically**, the bundle ships a declarative layer built on
> these hooks: declare a Symfony Security expression on `#[AsJsonApiResource(security:
> …)]` and the bundle gates the operation for you. See [authorization](authorization.md);
> reach for a hook directly only when an expression can't express the rule.

There are two equivalent ways to hook in, and you can mix them freely:

1. **A Symfony event subscriber** — listen to the hook event classes. Best for a
   **cross-cutting** concern that spans types (an audit log, an authorization
   gate).
2. **A resource hook method** — implement `ResourceLifecycleHooksInterface` on a
   resource and override the hooks you want. Best for a **per-type** concern that
   belongs with the resource (a delete-guard for *this* type, a default value on
   create). The methods are sugar over the events: a built-in subscriber routes
   each event to the matching method.

> Hooks require `symfony/event-dispatcher` (it ships with `symfony/framework-bundle`,
> so it is present in every Symfony app). Absent a dispatcher the seam is simply
> inert.

## The hook set and firing order

The full set, in the order each fires:

```
serving                                                        (once per request, before any operation)

create:  serving → BeforeMemberMove (per moved member) → BeforeSave → BeforeCreate → [persist] → AfterCreate → AfterSave
update:  serving → BeforeApplyUpdate → BeforeMemberMove (per moved member) → [apply body] → BeforeRelationshipCommit (per body relationship) → BeforeSave → BeforeUpdate → [commit]  → AfterUpdate → AfterSave
delete:  serving → BeforeDelete → [delete] → AfterDelete
PATCH/POST/DELETE …/relationships/{rel}:
         serving → BeforeApplyRelationship → BeforeMemberMove (per moved member) → BeforeRelationshipMutate → [apply] → BeforeRelationshipCommit → [commit] → AfterRelationshipMutate
GET /{type}/{id}:  serving → AfterFetchOne
GET /{type}:       serving → AfterFetchCollection
```

`serving` is a **server-level** gate fired once per request inside
`Server::dispatch()`, *before* the operation runs — the natural place for a
request-wide authorization gate. The aggregate `BeforeSave` / `AfterSave` pair
wraps **both** create and update (a `creating` flag distinguishes them), so a
concern that applies to every write lives in one place; the more specific
`BeforeCreate`/`BeforeUpdate` (and their `After` twins) fire inside that wrap.

`BeforeApplyUpdate` is an event only (no resource hook method): it fires once the
update's target is loaded, before validation or any of the body is applied, carrying
the entity as stored. The bundle's security subscriber evaluates `securityUpdate`
there as well as at `BeforeSave`.

`BeforeApplyRelationship` is its twin on the relationship endpoints, also an event
only. It fires once the parent is loaded and the linkage validated, before any related
id is looked up or anything is applied, carrying the parent as stored. The bundle's
security subscriber gates the relationship write there, so a caller it refuses learns
nothing about which related ids exist.

`BeforeRelationshipCommit` is an event only as well. It fires once a relationship
change has been applied to the parent and before it commits: on the relationship
endpoints, and once for each relationship a whole-resource update body sets, ahead of
that update's `BeforeSave`. Throwing from a subscriber aborts the write.

A create or update whose body carries `data.relationships` also dispatches
`BeforeEmbeddedRelationshipWriteEvent` (an event only, no hook method) once per
relationship, before the persister applies it. The bundle's security subscriber uses
it to enforce a relation's `security(mutate:)`.

### Hooks run after the security gates

The bundle's [security expressions](authorization.md) are checked before any hook. A
caller a gate refuses gets the `403` and nothing else: no resource hook method runs, and
neither does a listener of yours at the default priority. So a hook never reads, writes,
calls out or throws on behalf of a caller who wasn't allowed to make the request.

Each gate listens at `ResourceSecuritySubscriber::PRIORITY` (`256`) on the first event
of its step:

| Operation | Gate | Event |
|---|---|---|
| create | `securityCreate` on the hydrated entity | `BeforeSave` |
| update | `securityUpdate` on the stored entity | `BeforeApplyUpdate` |
| update | `securityUpdate` on the changed entity | `BeforeSave` |
| update | a body relationship's `mutate` expression | `BeforeEmbeddedRelationshipWrite`, `BeforeRelationshipCommit` |
| delete | `securityDelete` | `BeforeDelete` |
| relationship write | the relation's `mutate`, else `securityUpdate`, on the stored parent | `BeforeApplyRelationship` |
| relationship write, create, update | [moving a member](#moving-a-member-between-parents) out of another parent | `BeforeMemberMove` |
| single read | `securityRead` | `AfterFetchOne` |
| related or relationship read | the relation's `read`, else `securityRead` on the parent | `BeforeFetchRelated`, `BeforeFetchRelationship`, else `AfterFetchOne` |
| collection read | `securityList` | `BeforeFetchCollection` |
| action | the action's `security` | `BeforeAction` |

The same order holds for every operation in an [Atomic Operations](atomic-operations.md)
batch.

An application listener's priority decides where it runs relative to a gate on the same
event. At the default `0`, or anywhere below `256`, it runs after the gate and only for
callers the gate let through. Above `256` it runs first and sees every request,
including ones the gate is about to refuse, so keep anything there free of side effects
a refused caller shouldn't trigger. A listener on a later event, such as
`BeforeCreate`, `BeforeUpdate` or `BeforeRelationshipMutate`, runs after the gate whatever
its priority.

A delete's meta-only body is validated on `BeforeDeleteEvent` too, by
`DeleteMetaSubscriber` at `DeleteMetaSubscriber::PRIORITY` (`128`), below the delete gate. A
caller the gate refuses gets its `403` even when the body is invalid, and a valid body's typed
`meta` is on the event's request before your listeners at the default priority and the
resource's `beforeDelete()` hook run. A listener above `128` sees the body unvalidated and an
empty `writtenMeta()`.

One check has to come after a hook. On a relationship endpoint the changed parent is
checked again at `BeforeRelationshipCommit`, which needs the change applied, so it runs
after `BeforeRelationshipMutate`. By then the caller has passed the gate on the parent
as stored. A refusal there rolls back the change and anything the hook wrote, but
whatever else the hook did has already happened. `serving` fires before the operation
loads anything, so it runs ahead of every gate.

### `beforeUpdate` carries the pre-change snapshot

The update *before* hook is the one with an extra argument: its signature is
`beforeUpdate(object $entity, object $original, HookContext $context)`. `$entity` is
the already-hydrated, mutable target the patch has been applied to; `$original` is a
**pre-change snapshot** taken *before* hydration, so a hook can diff old against new
— e.g. record exactly which fields changed, or reject a change to an immutable field:

```php
public function beforeUpdate(object $entity, object $original, HookContext $context): void
{
    \assert($entity instanceof Album && $original instanceof Album);
    if ($entity->isrc !== $original->isrc) {
        throw /* a 422/409 — the ISRC is immutable once set */;
    }
}
```

The same snapshot rides the event: `BeforeUpdateEvent` exposes `$original` alongside
`$entity` (the other before events carry only the entity, since there is nothing yet
to diff against). The other hook methods differ only in what comes before the
`HookContext`:

- `beforeSave` and `afterSave` take `(object $entity, bool $creating, HookContext $context)`.
- `afterFetchCollection` takes `(array $items, HookContext $context)`, the fetched items.
- `beforeRelationshipMutate` and `afterRelationshipMutate` take the parent entity.
- The rest take `(object $entity, HookContext $context)`.

`HookContext::writtenMeta()`, and `writtenMeta()` on the write events a subscriber receives,
return the typed `meta` the write sent: `->document` for its top-level `meta` and `->resource`
for its `data.meta`, each validated against what the type declares in
`requestDocumentMeta()` and `resourceMeta()`. They are empty for a write that sent none.
`->document` is empty for a write whose type declares no request `meta` for it, as an
action's `requestMeta()` is, and `->resource` is empty for a write whose type declares no
`resourceMeta()` for it. The `meta` and `data.meta` as sent stay on the request's parsed
body.

## Relationship writes reach the database after the before hooks

A write applies its relationships to the models before the before hooks run, so a
`BeforeSave`, `BeforeCreate`, `BeforeUpdate` or `BeforeRelationshipCommit` hook sees the
new members. Hooks run before any relationship write reaches the database. On Doctrine the
rows a write adds, removes or moves change in the parent's collections and the unit of
work, and nothing is flushed, so a hook can compare a `PersistentCollection`'s
`getSnapshot()` with its current members, or read a row's original data, to see what the
write changes. A query the hook runs against the database reads the rows as they were.

The writes go out after the last before hook: in the persister's `update()` or `create()`,
or after `BeforeRelationshipCommit` on the relationship endpoints, inside the write's
transaction and before the [before-commit checks](#checking-before-the-commit). Positions
are written in passes that keep a unique owner and position key, as
[positioned relations](relationships.md#members-kept-in-position-order-positionedby)
describe. A foreign key another type's persister writes waits as well: the parent's persister
holds it and runs it with its own writes, in the same transaction. In an
[Atomic Operations](atomic-operations.md) batch each operation writes its own before the next
starts, so a later operation reads what an earlier one wrote.

Entity validation and the security gates run before the write too, so everything your code
runs ahead of it reads the database as it was. A constraint that inspects the entity's
collections sees the new members, since they are applied in memory, but one that queries
storage reads the relationships as they were. Put a rule that needs the stored result in a
[before-commit check](#checking-before-the-commit), which runs after every write of the
request.

A hook that flushes the `EntityManager` itself writes the pending changes in that flush,
with no passes. Leave the flush to the persister when the write moves positioned members.
A custom persister takes part by implementing `DefersRelationshipWritesInterface`; one that
doesn't is handed `$flush = true` on the relationship endpoints and writes the change as it
applies it.

## Moving a member between parents

On a relation where a related row has one parent, such as the inverse side of a one-to-many,
adding a row to a parent takes it from the parent that holds it. `BeforeMemberMoveEvent` is
the place for your own rule about such a move: a locked row that must stay where it is, a
parent that is closed to new members, an audit entry for every transfer.

### When it fires

The event fires once for each row an add or replace would give a new parent: a row another
parent holds, and a row no parent holds. It fires on every write path that names members:

- `POST` and `PATCH` on a relationship endpoint;
- a create or update whose `data.relationships` names the relation;
- each of those as an operation in an [Atomic Operations](atomic-operations.md) batch.

A remove moves nothing, and neither does a row the parent already holds, so neither fires
it. On a relation the persister writes, the type's persister has to report moves
(`ReportsMovedMembersInterface`), as the Doctrine one does for the inverse side of a
one-to-many. The in-memory persister reports none. A persister of your own whose to-one can
take a row from another parent reports it through `ReportsMovedToOneMemberInterface`; the
Doctrine persister has no such to-one, since Doctrine stores nothing for the inverse side of a
one-to-one. A relation
[declared with a foreign key](relationships.md#relations-read-through-a-foreign-key) fires it
whatever the persister. A relation written by a `fillUsing()` hook fires it from the linkage
the request sends, before the hook runs. A relation declared with both a foreign key and a
hook is exempt, since nothing moves through its key, and so is a many-to-many or pivot
relation, whose members no single parent holds.

The event comes before every other Before* event of the write, inside the
[write's transaction](#hooks-run-inside-the-writes-transaction) and before anything is
stored. On a create the parent in the event is the new entity, not stored yet. The bundle's
own [security check](doctrine.md#moving-a-child-between-parents) on the move listens to the
same event at priority `256`, so a listener at the default priority runs only for a move
that check allows.

### A member that may not change parent

The related type can say a row never changes parent by declaring its own to-one back to the
parent `cannotReplace()`. That holds on this side too. A write that would move such a row is
refused with `403` `MEMBER_MOVE_PROHIBITED` before the authorization check on the move and
before `BeforeMemberMoveEvent`, so no listener sees it:

```php
// ChapterResource::fields()
BelongsTo::make('book', 'books')->cannotReplace(),

// BookResource::fields()
HasMany::make('chapters', 'chapters', 'book'),
```

`POST /books/2/relationships/chapters` naming a chapter of book `1` is now a `403`, as a
`PATCH` of that chapter's own `book` would be. A `cannotReplace(fn …)` predicate is asked
about the request and the row, and a to-one that is read-only for the request refuses too. A
row no parent holds is refused as well, because its own endpoint also refuses to set that
to-one. The row's own create still sets its parent.

The response carries one error per row that may not move, each pointing at the row's
identifier as the client sent it: `/data/<index>` on a relationship endpoint,
`/data/relationships/<name>/data/<index>` in a create or update, and with the operation's
prefix inside an Atomic Operations batch. A to-one's linkage has no index. A row created
earlier in the same batch has no parent yet, so adding it to a parent's to-many later in the
batch is refused. Set the parent in the row's own `add` operation instead.

The rule applies wherever the event fires, which is on a relation where a row has one parent.
The to-one it reads is the one the relation's foreign key names, or for a relation the
persister writes, the inverse side of a Doctrine one-to-many, the one the persister names.

The rule doesn't apply in three cases. The move is then left to the authorization check and to
your `BeforeMemberMoveEvent` listener:

- the relation has more than one related type;
- the row's to-one back to the parent is hidden;
- the row's type has several to-ones to the parent type and the persister can't name the one
  that holds the parent. The Doctrine persister names it from the association's `mappedBy`. The in-memory persister
can't. A persister of your own names it by
  implementing `IdentifiesInverseRelationInterface`. When the row's type has exactly one
  to-one to the parent type, no persister needs to.

The OpenAPI document lists the code on the relationship's `POST` and `PATCH`, on the parent
type's create and update, and on `POST /operations`, for each relation whose to-one refuses
replacement outright or by a predicate.

### What it carries

| Property | Value |
| --- | --- |
| `type` | The JSON:API type of the parent being written. |
| `request` | The `JsonApiRequestInterface` of the write. |
| `parent` | The parent the member would join. |
| `relation` | The relation being written, a core `RelationInterface`. |
| `member` | The related row that would move. |
| `from` | The parent that holds the member now, or `null` when none does. |
| `fromType` | The JSON:API type of `from`, or `null` when there is none. A polymorphic foreign key can make it another type than `type`. |
| `serverName` | The name of the server handling the request. |

### Refusing a move

A listener refuses a move by throwing. Nothing has been written, and inside a batch the whole
batch rolls back. Throw a JSON:API exception to choose the error the client gets:

```php
use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Exception\ErrorDescriptor;
use haddowg\JsonApi\Exception\ErrorScope;

final class ChapterLocked extends AbstractJsonApiException implements DescribedErrorInterface
{
    public function __construct()
    {
        parent::__construct('A locked chapter cannot move to another book.', self::describe()->status);
    }

    public static function describe(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: 'CHAPTER_LOCKED',
            status: 409,
            title: 'Chapter locked',
            scope: ErrorScope::on('books', 'create', 'update', 'updateRelationship.chapters', 'addRelationship.chapters'),
        );
    }

    public function getErrors(): array
    {
        return [self::describe()->toError(detail: $this->getMessage())];
    }
}
```

```php
use App\Entity\Chapter;
use haddowg\JsonApiBundle\Event\BeforeMemberMoveEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class KeepLockedChapters
{
    public function __invoke(BeforeMemberMoveEvent $event): void
    {
        if ($event->member instanceof Chapter && $event->member->locked) {
            throw new ChapterLocked();
        }
    }
}
```

Moving a locked chapter into `books/2` is now a `409` `CHAPTER_LOCKED`, whichever write path
asked for it, and the chapter stays in the book that holds it.

The descriptor's `scope` puts the code in the OpenAPI document on the operations that can
move a chapter, and on `POST /operations` when the batch can run them. Put the class under an
[`error_codes` path](errors.md#documenting-your-own-error-codes) or register it, and see
[scoping a code](errors.md#scoping-a-code-to-the-operations-that-raise-it) for the operation
names.

## Two semantics: *before* aborts, *after* replaces

- A **before** hook (`serving`, `BeforeSave`, `BeforeCreate`, `BeforeUpdate`,
  `BeforeDelete`, `BeforeRelationshipMutate`, and the event-only
  `BeforeRelationshipCommit`) receives the entity **mutable** and
  runs *before* the persister commits. Two things you can do:
  - **Mutate the entity** — a field you set is persisted by the ensuing flush.
  - **Abort** — `throw` a core `JsonApiExceptionInterface`. The route-scoped
    [`ExceptionListener`](errors.md) renders it as the status it carries, and
    nothing commits, including anything an earlier before hook wrote (see
    [hooks run inside the write's transaction](#hooks-run-inside-the-writes-transaction)). Use a `403` for an authorization/guard failure, `422` for an
    imperative-validation failure, `409` for a conflict.
- An **after** hook (`AfterSave`, `AfterCreate`, `AfterUpdate`, `AfterDelete`,
  `AfterRelationshipMutate`, `AfterFetchOne`, `AfterFetchCollection`) runs
  **post-commit** and may **replace** the response value object (custom-action
  shaping). On the event, call `setResponse(...)`; on a resource method, `return`
  the replacement (or `null` to keep the handler's response). A replacement
  `DataResponse` that renders other resources has their relations loaded through
  their providers as a read would, so its linkage and `included` are scoped the same.
  `AfterDelete` may also answer a meta-only `MetaResponse`, which is filled with the
  [delete's typed meta](openapi.md#typed-document-meta).

`serving` is before-only — it carries no response. Request-wide response shaping
belongs to the per-operation after hooks.

`AfterFetchCollectionEvent` also exposes `$paginator`, the paginator that paged the
collection, already resolved for the request. A `MultiPaginator` arrives as the
child the client selected, so `$event->paginator->kind()` names the concrete
strategy (`page`, `offset`, `cursor` and so on). It is `null` when no pagination
ran, either because the resource's `pagination()` returned `null` or because a
singular filter collapsed the collection. The resource hook method doesn't receive
it, so subscribe to the event when a response replacement depends on it.

## Hooks run inside the write's transaction

Every create, update, delete and relationship write runs in one transaction on its
type's persister, when the persister implements
[`TransactionalDataPersisterInterface`](data-layer.md#optional-persister-capabilities)
as the Doctrine and in-memory ones do. The transaction opens before the write's first
step and commits once the persister has written:

| Write | Inside the transaction |
| --- | --- |
| create | the body's relationships, hydration, entity validation, `BeforeSave`, `BeforeCreate`, the persister's `create()` |
| update | `BeforeApplyUpdate`, validation, the body's relationships, hydration, entity validation, `BeforeSave`, `BeforeUpdate`, `BeforeRelationshipCommit`, the persister's `update()` |
| delete | `BeforeDelete`, then the persister's `delete()` or the resource's [`DeletesEntityInterface::delete()`](doctrine.md#deleting-without-the-persister) |
| relationship endpoints | `BeforeApplyRelationship`, the linkage checks, `BeforeMemberMove`, `BeforeRelationshipMutate`, the apply, entity validation, `BeforeRelationshipCommit` |

Once the write has been applied, the [before-commit checks](#checking-before-the-commit)
run, still inside the transaction.

A before hook that writes joins the transaction. A flush it makes on the same connection
is undone if a later hook, a validation or the persister's own write throws, so a hook
that has to flush early, for example to give a new row its id, needs no transaction of
its own to stay undoable.

On Doctrine a `beforeCreate` hook may persist the new entity itself and flush it, to read
a generated id or to let a derived key be built. The persister sees that the
`EntityManager` already manages the entity and stores it as usual, rather than
reading the row the hook flushed as a client id that is taken. A client id another row
holds is still refused: with a `409` when the persister's flush inserts it, or with the
database's unique violation, a `500`, when the hook's own flush does, since the
persister checks the id only after the hooks have run.

The after hooks run once the transaction has committed, after
any [after-commit callbacks](#running-code-after-the-commit): what they read is durable,
and a throw from one fails the response without undoing the write.
The response is rendered after the commit too, so a failure while serializing it returns an
error with the write already stored.

There is no switch to turn this off. Inside an [Atomic Operations](atomic-operations.md)
batch the batch's transaction covers the write instead, and a persister that can't
transact runs the write without one. [Custom actions](actions.md#transactions) called
with `POST`, `PATCH`, `PUT` or `DELETE` run in one too.

A hook may still open its own transaction. It nests inside the write's: on Doctrine it
becomes a savepoint, and committing it closes that level only. Open it on the
`EntityManager` or its connection, which the rollback below handles in full; a hook that
calls `beginTransaction()` on the persister instance itself must also close it, because the
persister can't tell that level from the write's own. If the write fails, the
rollback also closes a transaction the hook opened and has not committed, so the
connection is never left mid-transaction for the next request a worker serves.

On Doctrine the rollback then lets go of what the write touched. Every entity the
`EntityManager` managed before the transaction began stays managed, such as the security
user, and one the write changed is reloaded from the database. Everything the write
loaded, persisted, inserted or deleted is detached, so no later flush in the same request
writes any of it again. See
[what a rollback leaves managed](doctrine.md#what-a-rollback-leaves-managed). When the
failure is a flush, Doctrine has already closed the manager, so nothing can be detached
and every entity you hold from it is detached already. Symfony's `kernel.reset` gives the
next request a fresh manager. Don't keep using managed entities after a write whose flush
failed.

Since 2.17 a before hook can't keep a write of its own when it throws. Whatever it, or
any earlier hook, wrote is rolled back with the rest of the write. A hook that rejects a
write and needs a record of the rejection has to make it outside the transaction: from a
`kernel.terminate` listener once the response has gone, or through a second DBAL
connection. An [action](actions.md#recording-a-rejection) can instead return its error
as a response, which commits.

A rollback undoes only what went through the connection. A message dispatched to a
queue, an email sent or an HTTP call made from a before hook has already happened. Defer
that work until the write commits with [`AfterCommit`](#running-code-after-the-commit), or
send messages through a transport that writes to the same database connection, such as
Symfony Messenger's Doctrine transport, so the rollback discards them too.

## Checking before the commit

Some rules hold only for the state a whole request leaves behind. A parent with "exactly
one entry whose kind is `main`" is broken halfway through a batch that adds its entries
one by one, and a before hook on any one entry sees only that halfway state. A
before-commit check runs once every write of the request has been applied, inside the
transaction, so a failure rolls all of it back.

Implement `haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface` on the resource
whose rule it is, and throw any `JsonApiExceptionInterface` to fail the request:

```php
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiBundle\Validation\ValidationFailed;

final class PlaylistResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public function __construct(private readonly PlaylistEntries $entries) {}

    public function validateBeforeCommit(object $playlist, HookContext $context): void
    {
        \assert($playlist instanceof Playlist);

        if ($this->entries->countFeatured($playlist) !== 1) {
            throw new ValidationFailed([new Error(
                status: '422',
                title: 'A playlist needs exactly one featured entry',
                source: ErrorSource::fromPointer('/data/relationships/entries'),
            )]);
        }
    }
}
```

The check runs for every playlist a create, an update or a relationship write changed. A
rule about a parent usually breaks when a child changes, so the child's resource names
the parents to check by implementing `NamesParentsToValidateInterface`:

```php
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\NamesParentsToValidateInterface;

final class PlaylistEntryResource extends AbstractResource implements NamesParentsToValidateInterface
{
    public function parentsToValidate(object $entry, HookContext $context): iterable
    {
        \assert($entry instanceof PlaylistEntry);

        return $entry->playlist !== null ? [$entry->playlist] : [];
    }
}
```

`parentsToValidate()` is called whenever an entry is created, updated, deleted or has a
relationship written. An update or a relationship write calls it with the entry as it was
and again as it is, so moving an entry from one playlist to another checks both. On an
update the first call gets the same snapshot `beforeUpdate()` receives as `$original`. A
delete calls it once, before the entry is deleted.

A write to the playlist's own to-many moves entries too, so it calls `parentsToValidate()`
the same way on each entry it adds or removes: at the `entries` relationship endpoint, in
an atomic relationship operation, or with `entries` in a create or update body. Adding an
entry that belonged to another playlist checks that playlist as well. An entry counts only
when the write changes its membership: the bundle compares the linkage with the playlist's
current entries, and reads them only when the related type implements
`NamesParentsToValidateInterface`.

A hook or an action can also queue an entity the bundle didn't write itself:
`$context->validateBeforeCommit($playlist)` on the `HookContext` a before hook receives,
or on the [`ActionContext`](actions.md#checking-before-the-commit) of a writing action.

The rules:

- The checks run after the write's last step and before its transaction commits: in a
  single write once the persister has written, in an
  [Atomic Operations](atomic-operations.md#checks-before-the-batch-commits) batch once
  every operation has run.
- On Doctrine the `EntityManager` is flushed first, so a query in the check sees every
  row the request wrote.
- Each entity is checked once per request or batch, however often it was written or
  named, in the order it was first added. A write adds the parents named before its change
  first, then the entity it wrote, then the parents named after the change. An entity the
  request deleted is never checked.
- The `HookContext` a check receives carries the request in force when its entity was
  added: in a batch, the request of the operation that added it.
- Every check runs even after one fails. The client gets one error document with every
  failure, and the whole request rolls back.
- Point errors at the entity's own resource document, as `/data/attributes/title` or
  `/data/relationships/entries`. The bundle keeps the pointer when the entity is the
  resource a create or update sent, and drops it otherwise, since the request has no
  document for it. Each error gains `meta.resource` naming the entity as
  `{"type": "playlists", "id": "7"}`.
- The check only validates. A change it makes to the entity is not written.
- A throw that isn't a `JsonApiExceptionInterface` rolls back and answers `500`, as from
  any other hook.
- The check needs a transaction to roll back. A type that implements either interface on
  a persister that doesn't implement `TransactionalDataPersisterInterface` fails
  `cache:warmup`. An entity queued during a write that runs without a transaction, such as
  a `GET` action, fails the request with a `\LogicException`.

`ValidatesBeforeCommitInterface` is sugar over `haddowg\JsonApiBundle\Event\BeforeCommitEvent`,
dispatched once for each entity to check with its type, the entity and a `HookContext`. A
subscriber sees the entities a write changed whose type implements the interface, and
every entity named or queued, whatever its type. A named or queued entity is checked as
the type that serves its class, resolved as a polymorphic relationship's target is. A
class that backs several types and can't be told apart by their resources' `getType()`
fails with a `\LogicException` naming the class.

## Running code after the commit

`haddowg\JsonApiBundle\DataPersister\AfterCommit` is a service you can inject anywhere a
write runs: a before hook, a persister, an action handler. `register()` takes a callable
and runs it once the current write has committed:

```php
use haddowg\JsonApiBundle\DataPersister\AfterCommit;
use haddowg\JsonApiBundle\Event\BeforeCreateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class IndexNewArticles
{
    public function __construct(private AfterCommit $afterCommit, private MessageBusInterface $bus) {}

    #[AsEventListener]
    public function __invoke(BeforeCreateEvent $event): void
    {
        if ($event->type !== 'articles') {
            return;
        }

        $article = $event->entity;
        // The id is read when the callback runs, once the persister has stored the article.
        $this->afterCommit->register(fn () => $this->bus->dispatch(new IndexArticle($article->id)));
    }
}
```

The rules:

- A callback registered during a write runs once that write's transaction commits, after
  the persister's write and before the after hooks and the response. Callbacks run in the
  order they were registered.
- A write that rolls back drops its callbacks. So does a write that throws without a
  transaction to roll back.
- A write with no transaction, on a persister that can't transact or a `GET` action,
  runs its callbacks once it returns.
- Inside an [Atomic Operations](atomic-operations.md#lifecycle-hooks-under-a-batch) batch,
  callbacks wait for the batch to commit and are dropped if it rolls back.
- A write nested in another, such as one a handler starts itself, hands its callbacks to
  the outer write. Only the outermost commit runs them.
- Registered outside any write, from an after hook or a read, a callback runs at once.
- A callback that throws is logged at error level through the `logger` service, and the
  rest still run. The write is already committed, so the response goes out as normal.
- The bundle only knows about the transactions it opens. If your own code opens a Doctrine
  transaction and runs a bundle write inside it, say from a console command or a test, the
  callbacks run when the bundle's write returns, before your transaction commits. Doctrine
  has no hook for the outer commit, so work that has to wait for it is yours to schedule.

A callback runs before the after hooks, so it sees the committed write but not what an
after hook changes. The service is reset between the requests a worker serves.

## Mechanism 1 — an event subscriber (cross-cutting)

Every hook is a plain event under
[`haddowg\JsonApiBundle\Event`](../src/Event). Subscribe with an ordinary Symfony
`EventSubscriberInterface` (autoconfigured — no manual tag):

```php
<?php

declare(strict_types=1);

namespace App\JsonApi;

use haddowg\JsonApiBundle\Event\AfterSaveEvent;
use haddowg\JsonApiBundle\Event\ServingEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class AuditSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly AuditLog $log) {}

    public static function getSubscribedEvents(): array
    {
        return [
            ServingEvent::class => 'onServing',
            AfterSaveEvent::class => 'onAfterSave',
        ];
    }

    public function onServing(ServingEvent $event): void
    {
        // A request-wide gate: throw to abort before any operation runs.
        // (The throw is rendered by the ExceptionListener as its status.)
    }

    public function onAfterSave(AfterSaveEvent $event): void
    {
        $verb = $event->creating ? 'created' : 'updated';
        $this->log->record($event->type, $verb, $event->entity);
    }
}
```

Each event carries the context for its point: the resource `type`, the live
`JsonApiRequestInterface` `request`, the `entity` (or `parent` + `relation` +
`linkage` + `mode` for the relationship pair, or `items` for the collection read),
the `serverName`, and `creating` on the save pair. `BeforeUpdateEvent` additionally
carries the pre-change `$original` snapshot (above) for diffing. The after events
expose `setResponse(...)` / `response()`.

## Mechanism 2 — resource hook methods (per-type)

Implement `ResourceLifecycleHooksInterface` on a resource and `use
ResourceLifecycleHooksTrait` for no-op defaults, then override only what you need:

```php
<?php

declare(strict_types=1);

namespace App\Resource;

use haddowg\JsonApi\Exception\AbstractJsonApiException;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApiBundle\Hook\HookContext;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiBundle\Hook\ResourceLifecycleHooksTrait;
use App\Entity\Album;

final class AlbumResource extends AbstractResource implements ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    public static string $type = 'albums';

    public function fields(): array { /* … */ }

    // Stamp a server-owned field on create — the mutation is persisted.
    public function beforeCreate(object $entity, HookContext $context): void
    {
        \assert($entity instanceof Album);
        $entity->createdAt = new \DateTimeImmutable();
    }

    // Guard the delete: a 409 when the album is still referenced.
    public function beforeDelete(object $entity, HookContext $context): void
    {
        \assert($entity instanceof Album);
        if ($entity->tracks->count() > 0) {
            throw new class extends AbstractJsonApiException {
                public function __construct() { parent::__construct('Album still has tracks', 409); }
                public function getErrors(): array { return []; }
            };
        }
    }
}
```

The built-in [`ResourceHookSubscriber`](../src/EventListener/ResourceHookSubscriber.php)
listens to every lifecycle event, resolves the resource for the event's type, and
— when it implements the interface — calls the matching method, passing the entity
and a [`HookContext`](../src/Hook/HookContext.php). The context is a readonly value
object with public properties, not getters: `$context->request`,
`$context->serverName`, `$context->type`, and for the relationship hooks
`$context->relation`, `$context->linkage` and `$context->mode`. The method signatures
are listed [above](#beforeupdate-carries-the-pre-change-snapshot). `$context->request`,
like an event's `request`, is the request as the client sent it, a whole number sent as
`5.0` included. The typed, normalised values are on the hydrated entity, in the values a
field's `fillUsing()` or `deserializeUsing()` hook receives, and in an action's
`requestMeta()`. A before method throws to abort; an
after method returns a response to replace it. A resource that does not implement the
interface (or a bare serializer/hydrator pair with no resource) is untouched.

> **See it in the example app.** The
> [`PlaylistResource`](../examples/music-catalog-symfony/src/Resource/PlaylistResource.php)
> implements `ResourceLifecycleHooksInterface` with a `beforeCreate` (stamps a
> server-owned field, persisted by the ensuing flush) and a `beforeDelete` guard
> (a `409` when the playlist is non-empty); the cross-cutting
> [`AuditLogSubscriber`](../examples/music-catalog-symfony/src/EventListener/AuditLogSubscriber.php)
> subscribes to `ServingEvent`/`AfterSaveEvent`/`BeforeDeleteEvent`/`AfterDeleteEvent`.
> Both are exercised end to end by
> [`LifecycleHooksTest`](../examples/music-catalog-symfony/tests/LifecycleHooksTest.php).

### Building and deleting the model

Two more resource interfaces replace a persister step for one type rather than
wrapping it. `InstantiatesEntityInterface::instantiate()` builds the model a create
hydrates, and `DeletesEntityInterface::delete()` deletes in place of the persister.
See [Instantiation](doctrine.md#instantiation) and
[Deleting without the persister](doctrine.md#deleting-without-the-persister).

## Hooks vs. the other seams

| Seam | Reach | Use it for |
| --- | --- | --- |
| **Lifecycle hooks** (this page) | One point in one operation | Authz, guards, audit, imperative validation, response shaping |
| The [Validator bridge](validation.md) | Declarative `422` before hydration | Field rules core can express (`required`, length, enum, cross-field) |
| A custom [`DataProvider`/`DataPersister`](custom-data-providers.md) | The whole fetch/persist for a type | Non-Doctrine storage, bespoke query scoping |
| [Handler decoration](custom-serializers-hydrators.md) | The entire dispatch | Wholesale replacement of the engine (rare) |

Reach for a hook before decorating the handler: a hook is scoped to exactly the
point you care about and composes with every other hook, where a decorator owns the
whole flow.

**Next:** [Validation bridge →](validation.md)
