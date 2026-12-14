# Atomic Operations

The [JSON:API Atomic Operations extension](https://jsonapi.org/ext/atomic/) lets a
client send a **batch of write operations in one request**, applied in order, **all
or nothing**: either every operation commits, or the first failure rolls the whole
batch back. A later operation can reference a resource an earlier one created — by a
client-assigned **local id** (`lid`) — so you can create a parent and its children,
or wire up relationships, in a single transactional request.

It is **opt-in** and **off by default**. When enabled, each [server](multi-server-and-testing.md)
gains one endpoint:

```
POST /operations
```

## Enabling it

```yaml
# config/packages/json_api.yaml
json_api:
    atomic_operations:
        enabled: true        # default: false
        path: /operations    # default: /operations
```

`path` is the single literal path the endpoint is served at, per server. It must not
equal any resource's collection path (`/{uriType}`) — that would shadow the type's
`POST` Create. The [route loader](routing.md) **fails fast at boot** with a clear
error naming the colliding type if it does, so you cannot ship the shadow by accident.

## The request

The request `Content-Type` **and** `Accept` must both carry the atomic extension's
media-type parameter:

```
Content-Type: application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"
Accept: application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"
```

A request missing the `ext` on `Content-Type` is a `415`; missing it on `Accept` is a
`406`. The body carries an ordered `atomic:operations` array:

```json
{
  "atomic:operations": [
    {
      "op": "add",
      "data": {
        "type": "authors",
        "lid": "new-author",
        "attributes": { "name": "Margaret Hamilton" }
      }
    },
    {
      "op": "add",
      "data": {
        "type": "articles",
        "attributes": { "title": "Apollo guidance" },
        "relationships": {
          "author": { "data": { "type": "authors", "lid": "new-author" } }
        }
      }
    }
  ]
}
```

Each operation's `op` is `add`, `update`, or `remove`, and it targets its endpoint by:

- a **`ref`** — `{type, id}` (or `{type, lid}`), optionally with a `relationship` to
  target the relationship-linkage endpoint;
- an **`href`** — a URL matched against your JSON:API routes (the same route defaults a
  direct call resolves); or
- for a resource `add` with neither, the resource object's own `data.type`.

`op` maps to the CRUD verb: a resource `add`/`update`/`remove` is a create / `PATCH` /
delete; a relationship `add`/`update`/`remove` is an add-to / replace / remove-from.

An `href` names one target, so the executor checks every `href` before it writes
anything. An `add` takes a collection URL, an `update` or `remove` takes a single
resource URL, and any op can take a `/relationships/` URL. Any other `href` refuses the
whole batch with a `400` pointed at that operation's `href` member. This covers an
`href` with a query string or fragment, a related-resource URL, a custom action URL, and
a collection URL on an `update` or `remove`, so `remove` at `/articles?filter[...]` can't
delete a filtered set. These answer `ATOMIC_HREF_INVALID`. An `href` that matches no
JSON:API route answers `ATOMIC_HREF_UNRESOLVABLE`.

A [singleton type](resources.md#singleton-types)'s `href` carries no id: `/me` for the
resource and `/me/relationships/{relationship}` for its linkage. The executor resolves
the caller's id once per batch, as the route does, from the batch request. A caller the
type names no resource for fails that operation with a `404` pointed at it, and an
`add` aimed at `/me` is `ATOMIC_HREF_INVALID`, since a singleton has no create. A `ref`
of `{type, id}` reaches a singleton like any other type, and its data layer's scope
decides whether the row is there.

An `update` whose resource object names another `id` than the one its `ref` or `href`
addresses is a `409` `RESOURCE_ID_CONFLICT`, pointed at that operation's `data/id`, as
the same `PATCH` would be.

### Local ids (`lid`)

A create may carry a `lid` — a client-assigned handle for the not-yet-created
resource. A later operation references it (in a `ref`, in relationship linkage, or in a
resource object's `relationships`); the executor resolves it to the real, store-assigned
id after the create runs. An `update` of that resource names it by the same `lid` in its
resource object, which must carry an `id` or a `lid` as every update body does. References are **backward only**: an operation that references
a `lid` no earlier operation registered is a `400` `LOCAL_ID_NOT_FOUND`, and a duplicate
`lid` is a `400` `LOCAL_ID_CONFLICT` — each located at the failing operation's pointer.

## The response

On success, `200 OK` with an `atomic:results` array — one result per operation, in
order, each a `{data?, meta?}` fragment. An operation with nothing to return (a
`remove`, or an `update` that yields no body) is the **empty result object** `{}`:

```json
{
  "atomic:results": [
    { "data": { "type": "authors", "id": "3", "attributes": { "name": "Margaret Hamilton" } } },
    { "data": { "type": "articles", "id": "9", "attributes": { "title": "Apollo guidance" } } }
  ]
}
```

The response always advertises the extension on its `Content-Type`
(`ext="https://jsonapi.org/ext/atomic"`).

!!! note "Always `200`, never `204`"
    A batch where every result is empty is still `200` with an `atomic:results` array of
    empty objects — the bundle deliberately does not return a `204`. One consistent
    success shape is simpler than a status that varies by the batch's content.

!!! tip "Try it in the example app"
    The [music-catalog example app](https://github.com/haddowg/json-api-symfony/tree/main/examples/music-catalog-symfony)
    enables atomic operations (`atomic_operations.enabled: true`), so `POST /operations`
    is live there. Every entity type is served by the one shared Doctrine persister, so a
    batch over them is fully atomic. A self-contained batch you can run as-is:

    ```json
    {
      "atomic:operations": [
        { "op": "add", "data": { "type": "playlists", "attributes": { "title": "Morning Run", "public": true } } },
        { "op": "add", "data": { "type": "playlists", "attributes": { "title": "Late Night Coding", "public": false } } }
      ]
    }
    ```

    sent with both `Content-Type` and `Accept` set to
    `application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"`, returns `200` with an
    `atomic:results` array of the two created playlists, each with its server-minted UUID.

## What a batch can write

A batch writes only what its own server routes directly. A type registered only on
another server is a `404` `ATOMIC_TARGET_TYPE_UNKNOWN`, even when an `href` names that
server's URL. Each operation also needs the matching entry in the type's
[operations](resources.md#the-operation-allow-list): `add` needs `Create`, `update` needs `Update`, `remove`
needs `Delete`, and every relationship operation needs `Update`. Anything else is a
`403` `ATOMIC_OPERATION_NOT_EXPOSED`, so a `readOnly: true` type can't be written
through a batch.

A type can also stay out of batches altogether while keeping its own write endpoints.
Declare it `#[AsJsonApiResource(atomic: false)]` when a write has to run in a request of its
own, for example because it calls an outside service that can't be rolled back. A batch
naming that type, in an operation's `ref`, `href` or resource object, is refused up front
with a `403` `ATOMIC_OPERATIONS_NOT_SUPPORTED`, the same refusal a type whose persister is
not transactional gets (see below). A batch may still link to such a type from another
type's relationships, because that writes nothing of the linked type.

`atomic: false` governs the type only as the target of an operation. A relation written
through a foreign key into such a type still writes its rows inside the batch, and its
persister joins the batch's transaction as it does for any other type.

The [OpenAPI document](openapi.md) follows both refusals. A type declared `atomic: false`,
or written through a persister that is not transactional, has no `<Type>AtomicAdd` or
`<Type>AtomicUpdate`, no branch in the `AtomicAddOperation`, `AtomicUpdateOperation` or
`AtomicResult` unions, and no error codes on `POST /operations` from its writes. The shared
remove and relationship operations refuse a `ref` naming it with a `not` on its `type`. It
keeps its `<Type>AtomicIdentifier`, so another type's operations can still link to it, and
`ATOMIC_OPERATIONS_NOT_SUPPORTED` stays documented on the endpoint. The schemas only refuse
an operation that names the type in its `ref`: one that addresses it by `href` still
matches, and the batch refuses it at runtime. A type that takes writes but has no persister
at all is left out the same way, and a batch naming it gets a `404`
`ATOMIC_TARGET_TYPE_UNKNOWN`. When every type taking a write can join a batch, the document
is the same as it always was, and when one can't, the document's `x-generator` contract
rises to the tier that describes these schemas.

## All or nothing

The whole batch runs inside one transaction opened on every participating
[persister](data-layer.md). A write outside a batch runs in a transaction of its own
(see [lifecycle hooks](lifecycle-hooks.md#hooks-run-inside-the-writes-transaction)); inside
one, each operation runs in the batch's. The **first** operation that fails — a validation `422`, an
authorization or mutability `403`, a missing target `404`, a `lid` error `400` — rolls
back the entire batch and returns a single error document. Each error's `source.pointer`
is prefixed with the failing operation's index, e.g.
`/atomic:operations/1/data/attributes/title`.

An error from the atomic endpoint declares the extension on its `Content-Type` only when
the request named it, in the `Content-Type` `ext` or in the `ext` of any `Accept` range.
The listener reads the headers itself, because some errors come before negotiation runs,
such as a `405` for `GET /operations` or a firewall `401`. A request that never named the
extension gets a plain `application/vnd.api+json` error. A `415` or `406` never declares
it, because negotiation failed. A rolled-back batch always declares it, since a batch only
runs once both headers have named it.

!!! warning "Atomicity needs a transactional persister"
    Every type a batch touches must be backed by a persister that implements
    `TransactionalDataPersisterInterface` (the Doctrine reference persister does). A batch
    touching a type whose persister is not transactional is **refused up front** with a
    `403` `ATOMIC_OPERATIONS_NOT_SUPPORTED`, before any write — so a partial,
    non-rolled-back batch can never occur. A type with no registered persister at all is a
    `404` `ATOMIC_TARGET_TYPE_UNKNOWN` (there is no routing step inside a batch to reject an
    unknown type first).

    The all-or-nothing guarantee is scoped to **one transactional persister per batch**.
    The default — one shared Doctrine `EntityManager` across every entity-mapped type — is
    a single persister and is fully atomic. A batch spanning two *distinct* transactional
    persisters commits them in turn; with no two-phase commit across stores, a later commit
    failure cannot undo an earlier durable one. Back a batch's types with one transactional
    persister when you need strict cross-store atomicity.

!!! note "OAuth scopes are checked before anything is written"
    With [scope enforcement](scopes.md#atomic-operations) on, the endpoint's own scopes are
    checked first, then every operation in the batch against the request's grant, before
    the transaction opens. One operation the token can't perform refuses the whole batch
    with a `403` pointing at it.

## Checks before the batch commits

The [before-commit checks](lifecycle-hooks.md#checking-before-the-commit) run once for the
whole batch, after its last operation and before any persister commits. A parent built by
one operation and filled by the next is checked once, as the batch leaves it. Every check
runs, and when any fails the batch rolls back and the error document carries every
failure.

Each error points at the operation the client can fix. For an entity an operation created
or updated, the error moves below the last operation that wrote it, so
`/data/attributes/name` from the check becomes `/atomic:operations/0/data/attributes/name`.
For an entity the batch only named, as a parent of the children it changed, the error
points at the first operation that named it, as `/atomic:operations/2`. `meta.resource`
names the entity by the `lid` the batch created it with, or by its `id`:

```json
{
  "errors": [
    {
      "status": "422",
      "title": "A playlist needs exactly one featured entry",
      "source": { "pointer": "/atomic:operations/0/data/relationships/entries" },
      "meta": { "resource": { "type": "playlists", "lid": "new-playlist" } }
    }
  ]
}
```

A hook that queues an entity during the batch adds it to the batch's checks.

## Lifecycle hooks under a batch

The per-operation [lifecycle hooks](lifecycle-hooks.md) still fire, with one
adjustment: a batched write's **`After*` hooks are deferred** to run *after* the whole
batch commits (so they observe the durably-persisted state), where the **`Before*`**
hooks run inline (they gate the write). Because the batch is the unit of work, a
deferred `After*` hook's response replacement is inert under atomic.

An `After*` hook that **throws** is logged and ignored — the batch has already
committed durably by the time the deferred hooks run, so a throwing post-commit hook
does **not** fail the response or roll anything back. A hook with a hard post-commit
invariant must handle its own errors; it cannot abort a committed batch.

A callback registered on [`AfterCommit`](lifecycle-hooks.md#running-code-after-the-commit)
during a batch waits for the batch, not for its operation. Every callback the batch's
operations register runs once the whole batch has committed, in the order they were
registered and ahead of the deferred `After*` hooks. A batch that rolls back runs none of
them, including those of the operations that had already succeeded.

## What the atomic endpoint does *not* do

- **No `?include`.** A result object is `{data, meta}` only, with no compound document
  and no `included`. An `?include` query parameter on `/operations` is neither honoured
  nor rejected; it is simply not processed. (An *unrecognized* query parameter is still
  the endpoint's normal `400`.) A `?fields[type]` parameter does narrow each result's
  resource, [selected keys](resources.md#nested-fieldsets) included,
  and a batch that narrows an attribute advertises the Nested Fieldsets profile.
- **Per-operation handler decoration.** A [handler decorator](custom-serializers-hydrators.md)
  wraps the batch as a whole, not each sub-operation.

**Next:** [Routing →](routing.md)
