# Pagination

Every collection a resource serves — the primary `GET /{type}` listing and each
related-collection endpoint — is paginated by a **paginator**: a core
[`PaginatorInterface`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md)
strategy that reads the request's `page[…]` parameters and renders the matching
`links` + `meta.page`. The bundle owns *where* a paginator comes from (the
resource/server resolution and the built-in default) and *who executes the window*
(the data provider); the strategies themselves — their parameters, defaults, and
the `meta.page`/`links` shape — are core's.

This page covers the count-based strategies briefly (they are documented in full by
core) and then the **cursor (keyset)** strategy in depth, because the keyset
execution — the push-down, the NULL ordering, the staleness contract — lives in the
bundle's two data providers.

## The default: every collection is paginated

You configure nothing to get pagination. The bundle gives every server a **default
paginator** — a core
[`PagePaginator`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#the-four-strategies)
(`page[number]` / `page[size]`) whose client-controlled `page[size]` is capped at
[`json_api.pagination.max_per_page`](configuration.md#paginationmax_per_page)
(default `100`). So a collection with no per-resource `pagination()` is paginated
out of the box and protected from a page-size DoS. Set the cap to `0` to install no
built-in default (those collections then render unpaginated). The cap and the
resolution chain are detailed on
[configuration → `pagination.max_per_page`](configuration.md#paginationmax_per_page)
and
[data-layer → the effective paginator](data-layer.md).

The effective paginator follows core's **resource → server default** chain. Your
`pagination()` receives the resolved server default and its **return value is the
single source of truth**: return it (or don't override) to inherit the server
default, return a paginator to pin one for this resource, or return `null` to
**disable pagination** (the collection is fetched whole — see "No pagination" below).

```php
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;

final class AlbumResource extends AbstractResource
{
    // 25 per page, capped at 50, for this resource only.
    public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
    {
        return PagePaginator::make()->withDefaultPerPage(25)->withMaxPerPage(50);
    }
}
```

> ### Pagination is count-free by default
>
> A paginated collection **windows without running the expensive `COUNT`** unless
> counting is asked for. So by default a paged response carries no `meta.page.total`
> and no `links.last` — the `next` link is driven by a cheap "is there another row?"
> probe, not a total. Opt into the total either as the **author** —
> `PagePaginator::make()->withCount()` makes *this* paginator count on every paged
> request — or let a **client** ask per request with `?withCount=_self_` on a
> [`countable()`](#counting-the-primary-collection-withcount_self_) resource under the
> negotiated Countable profile. When a total is computed it is rendered once in both
> `meta.total` (the universal cardinality slot) and `meta.page.total`.

## The count-based strategies (briefly)

Three of core's four strategies are **count-based**: they may emit a total and a
`last` link. They differ only in their wire parameters and key conventions — core's
[pagination → The four strategies](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#the-four-strategies)
is the reference; the summary:

| Strategy | Parameters | Notes |
| --- | --- | --- |
| [`PagePaginator`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#the-four-strategies) | `page[number]` / `page[size]` | The built-in default. Page-number windowing. |
| [`OffsetPaginator`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#the-four-strategies) | `page[offset]` / `page[limit]` | The same shape with row-offset semantics. |
| [`FixedPagePaginator`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#the-four-strategies) | `page[number]` only | Server-fixed page size; the client cannot set it. |

On both bundle providers a count-based collection renders `meta.page` (with a total
where the strategy emits one) and the `first`/`prev`/`next`/`last` links core's
strategy defines; the Doctrine provider pushes the window down as a SQL
`LIMIT`/`OFFSET`. Nothing about these strategies is bundle-specific beyond that
push-down, so they are not re-documented here.

> A **related** to-many collection (`GET /{type}/{id}/{rel}`) paginates count-free
> unless the relation is `countable()` — a count-based strategy still omits the
> total/`last` for a non-countable relation. See
> [relationships → counting relations](relationships.md#counting-relations-countable-and-withcount).

## Included relationships show their first page

Every to-many whose linkage renders, because it is included or declared `withData()`,
renders the **first page** of its members under its effective paginator: the relation's
own `paginate()`, else its related resource's `pagination()`, else the server default.
The relationship object carries the page's links against the relationship endpoint
(`first`, `next` and, when the page is counted, `last`), and `included` holds exactly the
members its linkage lists. `GET /albums/1?include=tracks` renders the album's first two
tracks, not its whole tracklist:

```json
"tracks": {
  "links": {
    "self": "…/albums/1/relationships/tracks",
    "related": "…/albums/1/tracks",
    "first": "…/albums/1/relationships/tracks?page%5Bnumber%5D=1&page%5Bsize%5D=2",
    "next": "…/albums/1/relationships/tracks?page%5Bnumber%5D=2&page%5Bsize%5D=2"
  },
  "data": [ { "type": "tracks", "id": "1" }, { "type": "tracks", "id": "3" } ]
}
```

The page is the one the related endpoint serves first: in the relation's default order,
narrowed by the filter defaults its endpoint folds in. A page is counted when the
paginator counts (`withCount()`) or the request names the relation in
[`?withCount`](relationships.md#counting-relations-countable-and-withcount); a
`countable()` relation then also carries `meta.total`. A page counted because the
request asked for it carries `withCount=_self_` in its links, so the pages they reach
are counted too. A polymorphic to-many's links address its related endpoint, since its
relationship endpoint renders the whole linkage. Each level of a nested include
(`?include=tracks.playlists`) is cut under its own relation's paginator, and so is the
include of a singleton, of a related collection and of an atomic result. A
[`relatedQuery`](relationships.md) sort or filter reorders or narrows the same first page.

Every rendered to-many gets its first page whatever serves its parent. A relation the
parent model can't hold, such as one on a singleton a custom provider serves, declares
a [foreign key](relationships.md#relations-read-through-a-foreign-key), and the related
type's provider cuts every parent's first page from one query.

A relation keeps its whole set when it is declared `withoutPagination()`, or when it
exposes neither its relationship nor its related endpoint, which leaves its pages
nothing to link to:

```php
HasMany::make('tags', 'tags')->withoutPagination(),
```

### Windowed includes are bounded (`window_functions`)

The Doctrine provider reads a relation's first pages for the whole page of parents in ONE
bounded native `ROW_NUMBER() OVER (PARTITION BY parent …)` query per relation, fetching
only about one page **per parent** and, when counted, the **real** per-parent total. The
related type's query extensions run inside that query, and a relation with no default
order is cut in its association's mapped `#[ORM\OrderBy]`, as a lazy load lists it.

> [!IMPORTANT]
> The default (`json_api.doctrine.window_functions: true`) requires SQL window
> functions: **MySQL ≥ 8, MariaDB ≥ 10.2, SQLite ≥ 3.25, or any PostgreSQL**. On an
> older engine the first windowed include throws a `500` (logged, with a message
> naming these floors). The one-line fix is to switch to the per-parent bounded
> fallback:
>
> ```yaml
> # config/packages/json_api.yaml
> json_api:
>     doctrine:
>         window_functions: false
> ```
>
> The fallback issues one real `LIMIT`/`OFFSET` query per parent (bounded, no window
> function) and renders byte-identical documents. There is no auto-detection — the
> switch is explicit.

A [filtered](relationships.md) first page (`relatedQuery[<rel>][filter][…]`) is one bounded
native query as well, carrying the filter through the same DQL filter executor the
related endpoint uses. Relations over one association read with the same page, order and
count share one query. Only a relation declared `withoutPagination()` uses the
unbounded `WHERE fk IN (…)` read. See
[the Doctrine eager-loading section](doctrine.md#eager-loading-includes-no-n1). A pivot
`belongsToMany` include is one bounded query per relation too, carrying each member's
pivot values (see [doctrine → `belongsToMany` pivot data](doctrine.md#belongstomany-pivot-data)).

## Cursor (keyset) pagination

The fourth strategy,
[`CursorPaginator`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#the-four-strategies),
pages by an opaque **cursor** rather than a page number or offset, executed as a
real **keyset (seek) window** on both providers. It is the
strategy to reach for on a large, deep, or live collection: a cursor page never
computes a total (so there is no `COUNT`), and it does not skip-and-scan rows the
way an `OFFSET` does, so a deep page costs the same as a shallow one and a row
inserted mid-collection cannot shift a client's window past an unseen row.

It is aligned to the published
[cursor-pagination profile](https://jsonapi.org/profiles/ethanresnick/cursor-pagination/),
which the rendered page advertises.

### Enabling it

A cursor paginator is wired exactly like any other — there is no separate switch.
Return a `CursorPaginator` from a resource's `pagination()`:

```php
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;

final class WidgetResource extends AbstractResource
{
    public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
    {
        // Cursor pagination, 15 items per page (the default), capped at 100.
        return CursorPaginator::make();
    }
}
```

> The cursor strategy pages without a total, so it has no `withCount()` and never
> emits `meta.page.total` or a `last` link. A client's `?withCount=_self_` on a
> `countable()` collection still counts it: the total renders as the top-level
> `meta.total` alone. The count-free default flip above leaves it unchanged.

`CursorPaginator::make()` defaults to **15 per page**, capped at **100**. Tune both
with the withers:

```php
return CursorPaginator::make()
    ->withDefaultSize(25)   // default page size when the client sends no page[size]
    ->withMaxPerPage(50);   // clamp an over-large page[size] down to 50 (0 = uncapped)
```

To make cursor pagination a **server's** default for every collection that does not
declare its own `pagination()`, register it as the server default paginator service
instead of per resource — see
[configuration → customising the server default paginator](configuration.md#customising-the-server-default-paginator):

```yaml
# config/services.yaml
services:
    haddowg.json_api.default_paginator:
        class: haddowg\JsonApi\Pagination\CursorPaginator
```

A resource's own `pagination()` still wins over the server default, as always.

### On a related collection

A **related** to-many endpoint (`GET /{type}/{id}/{rel}`) pages by cursor exactly
like a primary collection. The effective paginator resolves through the usual
3-tier chain — the relation's own `paginate()`, else the related resource's
`pagination()`, else the server default — so either declaration turns the related
endpoint into a keyset walk:

```php
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\Field\HasMany;

HasMany::make('widgets', 'widgets')
    ->paginate(CursorPaginator::make()->withDefaultSize(25));
```

The keyset executes **inside the parent scope** on both providers (the Doctrine
parent predicate rides the `WHERE` alongside the filters; in memory the members
are read off the parent first), the `first`/`prev`/`next` links are scoped to the
related URL, and everything else on this page — the active-sort keyset, the
opaque tokens, the count-free `meta.page`, the `400`s — applies verbatim. The
dual-provider
[`RelatedCursorConformanceTestCase`](../tests/Functional/RelatedCursorConformanceTestCase.php)
asserts this over the `cursorShelves` → `widgets` fixture.

A **pivot-backed `belongsToMany`** related endpoint pages by cursor too.
Over the Doctrine provider the keyset executes as the same single
association-entity query that reads the pivot values, so each member still
renders its `meta.pivot` and a **pivot field is a sortable keyset column** —
`?sort=position` walks the pivot column with the far entity's primary key as the
tiebreak, and the boundary tokens snapshot the pivot value. Everything else is
identical to a plain related cursor page. The in-memory provider is not
pivot-aware (the documented pivot boundary), so the same declaration pages
through the plain keyset there: identical page walks, no pivot vocabulary or
meta. The dual-provider
[`PivotRelatedCursorConformanceTestCase`](../tests/Functional/PivotRelatedCursorConformanceTestCase.php)
asserts both halves over the `cursorShelves` → `pivotWidgets` fixture.

### On a relationship (linkage) endpoint

The relationship endpoint (`GET /{type}/{id}/relationships/{rel}`) windows by
cursor under the same relation-declared (or inherited) `CursorPaginator`.
The linkage `data` is the keyset page of resource **identifiers**, and
the boundary-cursor links ride the document's `links` at the relationship URL —
`first`, `prev` (`page[before]=…`) and `next` (`page[after]=…`), never `last`
(count-free by design). The body stays **links-only**: a linkage document carries
no `meta.page` (see core's [responses](https://github.com/haddowg/json-api/blob/main/docs/responses.md)); the windowing page is attached to the response
only so the cursor-pagination **profile is advertised** (`jsonapi.profile` + the
`Content-Type` `profile` parameter), byte-identical to the related endpoint's
advertisement. A pivot relation's linkage page additionally carries each
identifier's `meta.pivot` over the Doctrine provider, exactly as the related
endpoint does. The dual-provider
[`LinkageCursorConformanceTestCase`](../tests/Functional/LinkageCursorConformanceTestCase.php)
asserts this over the same `cursorShelves` fixtures.

### The wire parameters

A cursor page reads three `page[…]` parameters:

| Parameter | Meaning |
| --- | --- |
| `page[size]` | The page size — the number of items to return. Clamped to the paginator's max-per-page; omitted falls back to the default size. |
| `page[after]` | An opaque cursor token: return the page **after** this position (the `next` link's token). |
| `page[before]` | An opaque cursor token: return the page **before** this position (the `prev` link's token). |

You do **not** mint `page[after]`/`page[before]` by hand — they are opaque tokens
the server emits in the page's `next`/`prev` links. A client starts with no cursor
(`GET /widgets?page[size]=…`) and follows the links. If **both** `page[after]` and
`page[before]` are supplied, `page[before]` wins.

### The cursor follows the active sort

A cursor page is a window over a **total order**, so the cursor is built from the
request's active `?sort` — the same sort vocabulary a count-based collection
validates (an unknown sort key is the same `400` either way; see
[core fields → sortable](https://github.com/haddowg/json-api/blob/main/docs/fields.md)).
When `?sort` is omitted, the resource's `defaultSort()` applies; when neither is
present, the keyset is the primary key alone.

The bundle **automatically appends the primary key** as the final tiebreaker
column, so the order is total even when every requested sort column ties — a
non-unique sort (e.g. `?sort=category`) cannot skip or repeat a row across pages.
If the client already sorts by the id, that directive terminates the keyset and no
duplicate tiebreaker is added. The appended primary key follows the direction of
the last sort directive, so a trailing `?sort=-name` keeps the tiebreak descending
too.

### Nullable sort columns

Sorting by a **nullable** column is fully supported. NULLs are ordered as the
**largest** value, so under an ascending sort they sort **last** and under a
descending sort they sort **first** — and a page boundary can land inside the null
bucket and page into and out of it with no skipped or repeated row. Both providers
enforce this identical NULL=largest order (the Doctrine provider via a forced
`ORDER BY` with a leading `IS NULL` term, the in-memory provider via the matching
comparator), so a nullable cursor sort behaves the same on either data layer.

### Sort families and custom sorts

A [sort family](https://github.com/haddowg/json-api/blob/main/docs/sorts.md#sort-families-keys-matched-by-prefix)
key pages like any other: `?sort=-value.cap` resolves to its concrete sort first, and
the cursor token stores the boundary value under the full key `value.cap`. A token
minted under one key is stale under another, so switching from `?sort=value.cap` to
`?sort=value.ends` mid-walk is the usual `400`.

A family that resolves to a field sort needs nothing more. One that resolves to a
custom sort, or any custom sort, orders a cursor page only when the sort implements
core's `KeysetSortInterface` and, on Doctrine, its arm implements
`DoctrineKeysetSortArmInterface`; see
[custom sorts under a cursor](doctrine.md#custom-sorts-under-a-cursor). The level then
follows the same NULL=largest order as a nullable column. A declared sort without both
fails `cache:warmup`. A family resolves its sorts per request, so one that resolves to
such a sort is a `500` `UnsupportedSort` when a request uses it.

### The cursor token is opaque

A cursor token is a URL-safe, base64url-encoded snapshot of the boundary row's
sort-column values plus the keyset's direction — it is **opaque**: do not parse,
construct, or store it as anything but an immutable string. It is **not signed or
encrypted** (mirroring Laravel's cursor): treat it as a position token, not a
secret. Tampering is not cryptographically detected — it surfaces as a malformed or
stale `400` (below).

### What a cursor page renders

A cursor page needs no total to page, which shapes both its links and its meta:

- **Links:** `first`, `prev`, `next` — and **no `last`**. Computing the last page
  would require a total count, which defeats the purpose of cursors. `next` is
  present only when more items follow; `prev` only when items precede; `first`
  always resets to the head of the list. Follow these links rather than building
  cursor URLs.
- **`meta.page`:** `perPage` (the resolved page size), `from` and `to` (the ids of
  the first and last row on the page, omitted on an empty page), and `hasMore` (a
  boolean — whether a further forward page exists, the same signal as the presence
  of `next`).

**Totals are off by default**, and a cursor paginator has no `withCount()` to turn
them on for every request. A client that wants the size of a `countable()`
collection asks with `?withCount=_self_` under the Countable profile. The server then
runs one `COUNT` over the filtered collection, with its scopes and without the cursor
bounds or the page size, and renders it as the top-level `meta.total` on every page,
the related and relationship endpoints included. A cursor page never carries
`meta.page.total` or a `last` link, counted or not. (A related to-many's count in a
relationship object is a separate, relationship-level concern, governed by
`countable()`; see
[relationships](relationships.md#counting-relations-countable-and-withcount).)

### Worked example

A `widgets` resource paginating with `CursorPaginator`, sorted by `priority`
ascending with an `id` tiebreaker, two per page:

```http
GET /widgets?sort=priority,id&page[size]=2
Accept: application/vnd.api+json
```

```json
{
  "data": [
    { "type": "widgets", "id": "2", "attributes": { "category": "guide", "priority": 10 } },
    { "type": "widgets", "id": "7", "attributes": { "category": "guide", "priority": 10 } }
  ],
  "meta": {
    "page": {
      "perPage": 2,
      "from": "2",
      "to": "7",
      "hasMore": true
    }
  },
  "links": {
    "first": { "href": "https://example.test/widgets?sort=priority,id&page[size]=2", "describedby": "/docs.json#/paths/~1widgets/get" },
    "next": { "href": "https://example.test/widgets?sort=priority,id&page[after]=eyJwcmlvcml0eSI6MTAsImlkIjo3LCJfcG9pbnRzVG9OZXh0SXRlbXMiOnRydWUsIl9kIjp7InByaW9yaXR5IjpmYWxzZSwiaWQiOmZhbHNlfX0&page[size]=2", "describedby": "/docs.json#/paths/~1widgets/get" }
  }
}
```

The first page carries no `prev` (it is the head of the list) and no `last` (no
total). Following the `next` link's `href` returns the next two rows; the cursor token is
opaque — the client just follows the link. The illustrative token above decodes to
the boundary row's `priority`/`id` values and the keyset direction; the exact bytes
are an implementation detail you never depend on.

This is the worked shape the dual-provider
[`CursorConformanceTestCase`](../tests/Functional/CursorConformanceTestCase.php)
asserts byte-identical on the in-memory and Doctrine-sqlite kernels over the
`cursorWidgets` fixture.

### Cursor errors (`400`)

A cursor request fails with a `400` (rendered as a JSON:API error document with the
offending `page[…]` named in `source.parameter`) in two cases:

| Error code | When | Detail |
| --- | --- | --- |
| `CURSOR_MALFORMED` | The supplied `page[after]`/`page[before]` token cannot be decoded — not base64url, not JSON, or not the expected boundary shape. | A garbage or hand-built token. |
| `CURSOR_STALE` | A well-formed token whose keyset no longer matches the request's active `?sort` — the client **changed the sort columns** *or* **flipped a sort direction** (e.g. `?sort=name` → `?sort=-name`) while holding a cursor minted under the old order. | The token was built for a different ordering and cannot be honoured against the new one. |

Both are owned by the executing provider (it resolves the active sort to keyset
columns, so it is the only place the mismatch is visible) and are byte-identical on
both providers. The fix for a stale cursor is to restart paging from the first page
under the new sort. Note the staleness check pins **direction**, not just the column
set: flipping `?sort=category` to `?sort=-category` while reusing a cursor is stale,
because the cursor was minted under the opposite order.

## Offering a menu of strategies (`page[kind]`)

A resource can offer **several** pagination strategies and let the client pick one
per request — page-number for a browsing UI, cursor for a stable deep-scroll export.
Return a [`MultiPaginator`](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#offering-a-menu-of-strategies)
from `pagination()` (or a relation's `paginate()`); because it is itself a
`PaginatorInterface`, nothing else in the bundle changes:

```php
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;

public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
{
    return MultiPaginator::make(
        PagePaginator::make()->withDefaultPerPage(20),
        CursorPaginator::make(),
    )->default('cursor');
}
```

The client selects with `page[kind]=page` (or `=cursor`); a strategy-**unique** key
selects without a kind (`page[after]`/`page[before]` → cursor, `page[offset]`/
`page[limit]` → offset), a **shared** key (`page[size]`/`page[number]`) needs
`page[kind]`, and an absent `page` uses the declared `default()`. An unknown kind is
a `400 PAGINATION_KIND_UNKNOWN` naming `page[kind]` in `source.parameter`. The bundle
resolves the wrapper to its concrete child once, up front, so the count-based and
cursor render paths behave exactly as they do for a single strategy — the OpenAPI
document projects the menu as a single `page` deepObject whose schema is a `oneOf`
discriminated by `kind`.

An included relation renders its first page. A cursor strategy works there too: an
include carries no cursor token, so a cursor-resolved include renders the **first**
cursor page per parent (`next` carries the minted
`page[after]`, no `prev`/`last`), minted through the same per-parent keyset fetch the
related endpoint runs — and the document advertises the cursor-pagination profile even
when the primary collection is page-based.

## Partitioned pages (`page[partition]`)

A partitioned page answers "the first page of tracks of each of albums 1, 2 and 3" in one
request. The client names a list filter in `page[partition]` and sends its values as usual:

```http
GET /tracks?filter[album]=1,3,2&page[partition]=album&page[size]=10
```

The collection opts in per key with `partitionableBy()` on its paginator. Each key must
name a filter the type declares whose value is a comma-separated list:

```php
public function filters(): array
{
    return [WhereIdIn::make('album')->acceptsList()];
}

public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
{
    return PagePaginator::make()->withDefaultPerPage(10)->partitionableBy('album');
}
```

The bundle checks the keys at `cache:warmup` through core's `PartitionKeyValidator`, so a
key naming no filter, or a filter that takes a single value, fails the build. On a
`MultiPaginator`, `partitionableBy()` opts in every child that can partition, and the
strategy the request picks cuts the page.

`data` holds every partition's members, each once, and `meta.partitions` lists each
requested value, empty ones included, with its member ids and the strategy's own page meta.
Top-level `links` carry `self` only. A partition's next page is the plain filtered read,
`filter[album]=3&page[number]=2`. Core's
[partitioned pages](https://github.com/haddowg/json-api/blob/main/docs/pagination.md#partitioned-pages)
section has the document shape and the rules, and the
[Partitioned Pages profile](https://github.com/haddowg/json-api/blob/main/docs/profiles/partitioned-pages.md)
specifies it. In short:

- the request's other filters and its sort apply within each partition;
- `page[number]=2` is page 2 of every partition, but a cursor strategy serves the first
  page only, and `page[after]` or `page[before]` beside `page[partition]` is a `400`
  `PAGE_PARTITION_CURSOR_UNSUPPORTED`;
- a counted strategy, or `?withCount=_self_`, counts each partition, and the document has
  no top-level `meta.total`;
- a key the paginator doesn't offer is a `400` `PAGE_PARTITION_UNRECOGNIZED`, and a key
  without its filter a `400` `PAGE_PARTITION_FILTER_MISSING`;
- includes, `?withCount` relationship counts and Relationship Queries windows run over the
  union of the partitions' members, as they run over an ordinary page.

Only the collection endpoint partitions. A relation that inherits the related type's
paginator drops its partition keys, so a related or relationship read ignores
`page[partition]` as it ignores any `page[...]` member it doesn't read.

### The cap (`pagination.max_partitions`)

A request may ask for 50 values. More is a `400` `PAGE_PARTITION_LIMIT_EXCEEDED`. Change the
cap for every server in config:

```yaml
json_api:
    pagination:
        max_partitions: 20
```

### Advertising the profile

A response to a partitioned read applies the Partitioned Pages profile when the server
registers it. It isn't one of the default profiles, so add it to `json_api.profiles` beside
the built-ins (see [configuration](configuration.md)):

```yaml
json_api:
    profiles:
        - haddowg\JsonApi\Pagination\CursorPaginationProfile
        - haddowg\JsonApi\Schema\Profile\CountableProfile
        - haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile
        - haddowg\JsonApi\Schema\Profile\NestedFieldsetsProfile
        - haddowg\JsonApi\Schema\Profile\PartitionedPagesProfile
```

Without it the document is the same, but `jsonapi.profile` and the `Content-Type` don't
name the profile.

### How a provider reads one

The handler hands the page to the type's provider in one call when the provider implements
`FetchesPartitionsInterface`, and otherwise reads one collection per value through
`fetchCollection()`, logging that at debug level. See
[custom data providers](custom-data-providers.md#reading-a-partitioned-page).

The Doctrine provider reads every partition in one query when the partition filter compares
a column it can read on each row:

- a `WhereIn` on a column or to-one association of the entity, such as
  `WhereIn::make('album', 'album')`;
- an id filter on a relation one hop away, such as `WhereIdIn::make('album')` or
  `WhereIdIn::make('playlist')->through('playlists')`. The relation is joined, restricted to
  the requested ids under the related type's [query extensions](custom-data-providers.md),
  so a track on two playlists comes back once for each.

The filtered query is wrapped in a `ROW_NUMBER() OVER (PARTITION BY ...)` window, as a
[windowed include](#windowed-includes-are-bounded-window_functions) is, ordered by the
request's sort and then the id, and a counted page reads each partition's total off
`COUNT(*) OVER`. Anything else reads one query per value: `window_functions: false`, any
other partition filter, a sort through a relation or with a custom arm, a cursor page with
`?withCount=_self_`, or a filter value whose stored form doesn't map back to the value sent.

## No pagination (fetch-all)

Return `null` from `pagination()` to **disable pagination** for a resource — its
collection is then **fetched whole**:

```php
public function pagination(?PaginatorInterface $serverDefault): ?PaginatorInterface
{
    return null;   // no pagination — fetch the whole collection
}
```

Because the whole collection is materialised, its size is already in hand, so a
fetch-all collection renders **`meta.total` unconditionally** (no extra `COUNT`
query) and carries **no `meta.page`** (there is no pagination). This keeps "no
pagination" honest: you always know the size, because you fetched all of it.

## Counting the primary collection (`?withCount=_self_`)

A paged collection is count-free by default. To let a **client** request the total
per request, mark the resource `countable()` and have them negotiate the Countable
profile and send `?withCount=_self_`:

```php
final class AlbumResource extends AbstractResource
{
    public function __construct()
    {
        $this->countable();   // opt the primary collection into ?withCount=_self_
    }
}
```

```http
Accept: application/vnd.api+json;profile="https://haddowg.github.io/json-api/profiles/countable/"

GET /albums?page[size]=2&withCount=_self_
  → meta.total: N  AND  meta.page.total: N  AND  links.last
```

`_self_` is the reserved token meaning "the primary collection". A `?withCount=_self_`
against a resource that is **not** `countable()` is rejected with a `400`
(`RELATIONSHIP_COUNT_NOT_ALLOWED`). For the author-always alternative, return
`PagePaginator::make()->withCount()` from `pagination()` — then every paged request
counts, no profile or param needed.

The generated OpenAPI examples follow the same rule. A collection whose paginator was
built with `withCount()` shows its total and `last` link with no `withCount` parameter,
whether the paginator comes from the relation, the resource or the server default. A
menu counts when its default strategy does.

## See also

- Core [pagination](https://github.com/haddowg/json-api/blob/main/docs/pagination.md)
  — the strategies, their parameters/defaults, and capping the page size.
- [configuration → `pagination.max_per_page`](configuration.md#paginationmax_per_page)
  and [→ customising the server default paginator](configuration.md#customising-the-server-default-paginator).
- [data-layer](data-layer.md) — how the handler resolves the effective paginator and
  the provider executes the window.
- [relationships → counting relations](relationships.md#counting-relations-countable-and-withcount)
  — related-collection pagination and `countable()`.
