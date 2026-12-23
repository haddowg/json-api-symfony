# Resources, discovery & the `#[AsJsonApiResource]` attribute

A JSON:API *type* — its id, its attributes, its relations — is described by a
**resource** class extending core's `AbstractResource`. The core docs own that
vocabulary: see [resources](https://github.com/haddowg/json-api/blob/main/docs/resources.md)
for what `AbstractResource` is, [fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md)
and [field-types](https://github.com/haddowg/json-api/blob/main/docs/field-types.md)
for what goes inside `fields()`, [ids](https://github.com/haddowg/json-api/blob/main/docs/ids.md)
for the id field, and [relations](https://github.com/haddowg/json-api/blob/main/docs/relations.md)
for the relation DSL.

This page is about the **Symfony side**: how the bundle *discovers* your resource,
how the `#[AsJsonApiResource]` attribute carries the extra metadata Symfony needs,
and the compile-time guards you may hit while wiring one up. Write the resource the
way core teaches; register it as a service the way this page teaches, and you have
the full endpoint set.

## Zero-config discovery

There is no resource registry to edit and no `Server` to build by hand. Any service
whose class extends `AbstractResource` is **auto-tagged** for the bundle. The
bundle calls `registerForAutoconfiguration(AbstractResource::class)` and attaches
the public tag `haddowg.json_api.resource` (the constant
`JsonApiBundle::RESOURCE_TAG`), so the only thing your app has to do is make the
resource an autoconfigured service.

In the example app that is one stanza — register `src/` as autowired +
autoconfigured services and let discovery do the rest
([`services.yaml`](../examples/music-catalog-symfony/config/services.yaml)):

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    haddowg\JsonApiBundle\Examples\MusicCatalog\:
        resource: '../src/'
        exclude:
            - '../src/Entity/'
            - '../src/MusicCatalogKernel.php'
```

Because resources are ordinary services, they can have real constructor
dependencies — the bundle resolves them through the container, not via `new`.

A minimal fetchable resource looks exactly like its core counterpart — the only
Symfony-specific line is the attribute mapping it to a Doctrine entity
([`ArtistResource`](../examples/music-catalog-symfony/src/Resource/ArtistResource.php)):

```php
#[AsJsonApiResource(entity: Artist::class)]
final class ArtistResource extends AbstractResource
{
    public static string $type = 'artists';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name')->required()->maxLength(120)->sortable(),
            // …
            HasMany::make('albums', 'albums'), // lazy by default
        ];
    }
}
```

Register that, [import the routes](routing.md), and you have `GET /artists`,
`GET /artists/{id}`, `POST /artists`, `PATCH /artists/{id}`,
`DELETE /artists/{id}`, plus the relationship endpoints for `albums`.

### The all-five default

A discovered resource exposes **all five CRUD operations** by default —
`FetchCollection`, `FetchOne`, `Create`, `Update`, `Delete` — and the full set of
relationship endpoints for any relation it declares. You do not opt *in* to
endpoints; you opt *out* of the ones you do not want (the `operations` allow-list,
below, and per-relation exposure, covered in [relationships](relationships.md)).

This "register → get everything" default is specific to `AbstractResource`. A
type assembled from a **standalone serializer** instead defaults to *no*
operations (serialize-only) — that asymmetry, and the rest of the resource-less
model, lives in [capability-composition](capability-composition.md).

## The `#[AsJsonApiResource]` attribute

The attribute is **optional** — discovery already works without it. You add it to
carry metadata Symfony needs that the class itself cannot express: which Doctrine
entity backs the type, which named server(s) expose it, a per-type serializer or
hydrator override, or an operation allow-list. Its signature (abridged here — the
authz and response-header args are documented separately, below) lives in
[`AsJsonApiResource`](../src/Attribute/AsJsonApiResource.php):

```php
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsJsonApiResource
{
    public function __construct(
        public ?string $type = null,
        public string|array|null $server = null,
        public ?string $entity = null,
        public ?string $serializer = null,
        public ?string $hydrator = null,
        public array $operations = [],
        public bool $readOnly = false,
    ) {}
}
```

| Argument | Type | Meaning |
| --- | --- | --- |
| `type` | `?string` | Declaration-site override of the static `$type`. Only needed in the rare case the wire type differs from the class's `$type`; normally omitted. |
| `server` | `string \| list<string> \| null` | The named server(s) exposing this type — a single name, a list, or `null` for the implicit `default` server (see [Server assignment](#server-assignment)). |
| `entity` | `?class-string` | The Doctrine entity the reference data layer reads and writes for this type. Inert unless `doctrine/orm` is installed (see [doctrine](doctrine.md)). |
| `serializer` | `?class-string` | A per-type serializer override — a registered service implementing core's `SerializerInterface` (see [custom serializers & hydrators](custom-serializers-hydrators.md)). |
| `hydrator` | `?class-string` | A per-type hydrator override — a registered service implementing core's `HydratorInterface`. |
| `operations` | `list<Operation>` | The exposed operation allow-list (empty = all five). Mutually exclusive with `readOnly`. |
| `readOnly` | `bool` | Shorthand for "suppress every write": restricts the type to the two fetch operations. Mutually exclusive with a non-empty `operations`. |

> The constructor also carries the declarative-authorization arguments (`security`,
> `securityCreate`, …) documented in [authorization](authorization.md), the
> declarative response-header arguments (`cacheHeaders`, `deprecation`, `sunset`,
> `sunsetLink`, `deprecatedOperations`) documented in [configuration](configuration.md#response-headers-caching-and-deprecation),
> and the per-operation **response-declaration** arguments (`create`, `update`,
> `delete`, `fetchOne`, `fetchCollection`) documented in
> [Per-operation response declarations](#per-operation-response-declarations) below,
> the OpenAPI description arguments (`tags`, `description`, `operationDescriptions`,
> `singular`, `extensions`, `operationExtensions`, `operationExamples`) documented in
> [OpenAPI customisation](openapi.md#customisation), and the per-operation OAuth
> `operationScopes` documented in [scopes](scopes.md#overriding-one-operation) — all
> omitted from the snippet above for brevity.

A second job: the attribute **also tags a class that is *not* an `AbstractResource`
subclass** as a resource. So if you build a type from capabilities rather than the
`AbstractResource` sugar, the attribute is how you still mark the class — discovery
by base class and discovery by attribute are the two entry points.

### Server assignment

When your API runs more than one server (an admin surface alongside the public one,
say), `server` is how a type joins them. The implicit `default` server needs no
mention; name additional servers explicitly. The example's `albums` type is the
multi-server witness — exposed on **both** surfaces
([`AlbumResource`](../examples/music-catalog-symfony/src/Resource/AlbumResource.php)):

```php
#[AsJsonApiResource(entity: Album::class, server: ['default', 'admin'])]
final class AlbumResource extends AbstractResource
```

while `users` is admin-only:

```php
#[AsJsonApiResource(entity: User::class, server: 'admin')]
```

The server names you reference here must be declared under `json_api.servers` (or
be the literal `default`); referencing an undeclared server is a build-time
`LogicException`. Declaring the servers, mounting their routes, and the end-to-end
resolution are covered in [configuration](configuration.md),
[routing](routing.md), and [multi-server & testing](multi-server-and-testing.md)
respectively.

### The serializer / hydrator overrides

The field DSL cannot always express the wire shape you need, or you want a write to
do something the declarative hydrator cannot. Point `serializer`/`hydrator` at a
service and the bundle's single generic handler (the `CrudOperationHandler`, see
[the request lifecycle](lifecycle.md)) drives that type through your class instead of
the field inventory. In the example, `tracks` overrides its serializer and
`playlists` its hydrator:

```php
#[AsJsonApiResource(entity: Track::class, serializer: TrackSerializer::class)]
// …
#[AsJsonApiResource(entity: Playlist::class, hydrator: PlaylistHydrator::class)]
```

Both override services carry real constructor dependencies, bound in
[`services.yaml`](../examples/music-catalog-symfony/config/services.yaml) — a
successful read/write proves the bundle resolved them through the container rather
than `new`-ing them. The mechanics, and registering a serializer/hydrator with no
resource at all, are owned by
[custom serializers & hydrators](custom-serializers-hydrators.md).

### The operation allow-list

`operations` trims which CRUD endpoints a type serves. It takes a list of
[`Operation`](../src/Operation/Operation.php) enum cases (`FetchCollection`,
`FetchOne`, `Create`, `Update`, `Delete`); an empty list (the default for a
resource) means all five. An unexposed verb is simply **unrouted** — the router
404s/405s it before any handler runs. The allow-list *mechanism* — how a case
becomes a route, the per-capability defaults — is owned by [routing](routing.md)
and [capability-composition](capability-composition.md); the attribute here is just
where you declare it.

A list without `FetchOne` leaves `/{type}/{id}` unserved, so nothing points a client
there: the type's resources render no [`self` link](#self-links-by-convention) and a
create answers `201` with no `Location` header.

#### `readOnly`: the suppress-every-write shorthand

The most common trim is "reads only, no writes". `operations` can spell that out, but
it forces an import and a two-element list:

```php
use haddowg\JsonApiBundle\Operation\Operation;

#[AsJsonApiResource(operations: [Operation::FetchCollection, Operation::FetchOne])]
```

`readOnly: true` is the intent-named equivalent — it restricts the type to exactly
those two fetch operations without importing the enum:

```php
#[AsJsonApiResource(readOnly: true)] // GET /{type} and GET /{type}/{id} only
```

A read-only type with relations keeps its relationship read endpoints but gets no
relationship mutation routes, since those follow `Update`.

`operations` stays the precise escape hatch for any other subset (a create-only ingest
endpoint, say). The two are **mutually exclusive**: declaring `readOnly: true`
*and* a non-empty `operations` list is a constructor `\LogicException`, so an
ambiguous declaration never compiles — pick the shorthand or the explicit list, not
both. A read-only type exposes no writes, so it needs only a
[`DataProvider`](data-layer.md) (no persister, no hydrator) to be servable.

#### `relatedOnly`: a type with no endpoints of its own

An empty `operations` list means all five, so it can't say "none". Some types need no
endpoints of their own: they're reached only through another type's relationships and
`?include`, or used as a [custom action's `inputType`](actions.md). Declare them
`relatedOnly`:

```php
#[AsJsonApiResource(relatedOnly: true)]
final class ImprintResource extends AbstractResource
{
    public static string $type = 'imprints';
    // ...
}
```

The route loader emits no CRUD route for the type and none of its own relationship or
related routes, so `/imprints/...` is unrouted. Everything that reaches it through
another type works as before: `GET /records/1/imprint`, `?include=imprint`, and an
action taking it as its request document. Its resources render no `self` link and its
relationship objects no links, since those would point at routes that don't exist; a
relationship object with no links carries its linkage `data` instead. In the
[OpenAPI document](openapi.md) the type has no paths and names no tag, its resource object's links
component lists no `self`, and it still gets its create components when an action takes
it as input.

Declaring `relatedOnly: true` with a non-empty `operations` list or with `readOnly: true`
is a constructor `\LogicException`, and mounting a custom action on a related-only type
fails the container build. A related-only type needs no provider or persister.

#### `atomic: false`: a type kept out of batches

`#[AsJsonApiResource(atomic: false)]` keeps its own endpoints but can't be written inside an
[Atomic Operations](atomic-operations.md#what-a-batch-can-write) batch. A batch naming it is
refused with a `403` `ATOMIC_OPERATIONS_NOT_SUPPORTED` before any write, and the OpenAPI
document leaves it out of the batch's schemas. Use it for a type whose persister is
transactional but whose writes should still run one request at a time. It governs the type
only as a batch target: a relation written through a foreign key into such a type still
writes it inside a batch.

## Singleton types

Some types have one resource per caller: an inbox, a settings record, the signed-in
user's own account. Declare such a type a singleton with core's `$singleton` static and
override `resolveSingletonId()` to name the caller's resource. The example app's
[`AccountResource`](../examples/music-catalog-symfony/src/Resource/AccountResource.php)
serves the signed-in user's account at `/me`:

```php
final class AccountResource extends AbstractResource
{
    public static string $type = 'accounts';
    public static string $uriType = 'me';
    public static bool $singleton = true;

    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    public function resolveSingletonId(SingletonContext $context): ?string
    {
        $user = $context->attribute('user');
        if (!$user instanceof UserInterface) {
            return null;
        }

        $account = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $user->getUserIdentifier()]);

        return $account?->id !== null ? (string) $account->id : null;
    }

    // fields() as usual
}
```

The route loader serves it at `/{uriType}` with no `{id}` segment. `GET /me` reads the
caller's account and `PATCH /me` updates it. Its relationship and related endpoints are
`/me/relationships/{relationship}` and `/me/{relationship}`, and its custom actions
`/me/-actions/{name}`. Nothing else is routed for the type: no collection, no create, no
delete and no `/me/{id}`, so a `POST` or `DELETE` on `/me` is the router's `405`.

The bundle resolves the id once per request, before it builds the operation. The
`SingletonContext` it passes carries the PSR-7 request and two attributes: `user`, the
authenticated Symfony user or `null`, and `request`, the HttpFoundation request. `user`
is always `null` without symfony/security-core. A `null` id answers `404`. Otherwise the
ordinary fetch, update, relationship or action runs with that id, so the data provider,
Doctrine extensions, `security` expressions, lifecycle hooks, the write transaction and
`afterCommit()` callbacks all apply unchanged. A row the provider doesn't find is a
`404` too. A `PATCH` body still carries the resource's `id`, as the spec requires of
every update, and a body naming another id is the same `409` any update answers. The
bundle never fills the id in.

**A singleton's data layer must expose only the caller's row.** Every link into the
type's own endpoints is `/me`, so a scope that lets one caller read another's row would
render that row with a `self` link pointing at the reader's own. The example scopes
`accounts` with a [Doctrine extension](custom-data-providers.md), the same pattern as
[scoping access per user](authorization.md#scoping-access-per-user):

```php
final class OwnAccountExtension implements DoctrineExtensionInterface
{
    public function __construct(private readonly Security $security) {}

    public function supports(string $type): bool
    {
        return $type === 'accounts';
    }

    public function apply(QueryBuilder $builder, ExtensionContext $context): QueryBuilder
    {
        $alias = $builder->getRootAliases()[0];
        $user = $this->security->getUser();
        if ($user === null) {
            return $builder->andWhere('1 = 0');
        }

        return $builder
            ->andWhere(\sprintf('%s.email = :own_account_email', $alias))
            ->setParameter('own_account_email', $user->getUserIdentifier());
    }
}
```

The scope also guards the resolver. If `resolveSingletonId()` ever names someone else's
row, the fetch finds nothing and the caller gets a `404`.

A singleton keeps its real id. Its resource objects carry it, other types link to it as
`{"type": "accounts", "id": "1"}` and include it as usual, and another type's related
endpoint renders it like any other related resource. Only the links into its own
endpoints drop the id.

A singleton serves `FetchOne` and `Update` by default, and `FetchOne` alone under
`readOnly: true`. An explicit `operations` list may name only those two. Its resource
`self` link is `{base}/{uriType}`, the fetch-one route, so a singleton renders it when it
serves `FetchOne`, and an update-only singleton renders none. These fail the container
build:

- an `operations` list naming `FetchCollection`, `Create` or `Delete`, which core's
  `SingletonMisdeclared` refuses;
- a collection-scope action mounted on the type, refused the same way;
- `relatedOnly: true` on a singleton;
- a singleton resource that doesn't override `resolveSingletonId()`.

When the same rows also need a collection or a create, declare a second type over the
same entity. The example's `User` entity backs `users`, `public-profiles` and
`accounts`.

A type composed without a resource declares the singleton on its serializer: a bare
`#[AsJsonApiSerializer]` class implementing core's `SingletonResourceInterface`, with a
static `isSingleton()` returning `true` and its own `resolveSingletonId()`. It serves
`GET /{type}` alone, and `PATCH` too when a hydrator is registered for the type, unless
its `operations` list says otherwise. `#[AsJsonApiResource]` has no `singleton` flag:
core reads the declaration from the classes it registers, so a flag only the bundle
knew would leave the type's links and its OpenAPI paths at `/{uriType}/{id}`.

An Atomic Operations batch reaches a singleton by `ref`, `{type, id}`, or by an `href` of
`/me` or `/me/relationships/{relationship}`; see
[Atomic Operations](atomic-operations.md#the-request). The OpenAPI document projects
the type's paths without `{id}` and names `/me` in the `x-singleton` extension of its
`AccountsResource` component; see core's
[singleton types](https://github.com/haddowg/json-api/blob/main/docs/openapi.md#singleton-types-x-singleton).

## Per-operation response declarations

By default each operation advertises the one success status JSON:API mandates —
`POST` a `201`, `PATCH` a `200`, `DELETE` a `204`, and each read a `200`. When an
operation legitimately answers another way — an async `202`, a client-generated-id
`204` on create, a `303` async-completion redirect — you declare that per operation
on the attribute, and the generated OpenAPI advertises exactly what you serve. Five
arguments, one per operation, each taking a single response object or a **list** of
them (omit one to keep its default):

| Argument | Operation | Response objects |
| --- | --- | --- |
| `create` | `POST /{type}` | `new Created()` (201) · `new NoContent()` (204, client-id) · `new Accepted($jobType)` (202) |
| `update` | `PATCH /{type}/{id}` | `new Ok()` (200) · `new NoContent()` (204) · `new Accepted($jobType)` (202) |
| `delete` | `DELETE /{type}/{id}` | `new NoContent()` (204) · `new MetaResult()` (200, meta-only) |
| `fetchOne` | `GET /{type}/{id}` | `new Ok()` (200) · `new SeeOther()` (303, async completion) |
| `fetchCollection` | `GET /{type}` | `new Ok()` (200) |

The objects live in `haddowg\JsonApi\OpenApi\Metadata`. Each is valid only on the
operations it belongs to — the argument types enforce that, so `new SeeOther()` in a
`create` list is a static-analysis error — and the set is validated at declaration
time (duplicate statuses, more than one `202`) via `OperationResponses::validate()`.
`new Accepted($jobType)` names the **job type** whose document is the `202` body; it
must be a registered type.

```php
use haddowg\JsonApi\OpenApi\Metadata\{Accepted, MetaResult, NoContent, Ok, SeeOther};
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\ResolvesCompletionRedirect;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use haddowg\JsonApiBundle\Operation\Operation;

// A resource whose create is ALWAYS async; delete may answer 204 or a meta-only 200:
#[AsJsonApiResource(
    operations: [Operation::Create, Operation::FetchOne, Operation::FetchCollection, Operation::Delete],
    create: [new Accepted('export-jobs')],          // POST → 202 only (always deferred)
    delete: [new NoContent(), new MetaResult()],    // DELETE → 204 or a 200 meta document
)]
final class CatalogExportResource extends AbstractResource { /* … */ }

// The job/status type: its fetch-one redirects to the produced resource when done.
#[AsJsonApiResource(
    readOnly: true,
    fetchOne: [new Ok(), new SeeOther()],           // GET → 200 while running, 303 when complete
)]
final class ExportJobResource extends AbstractResource implements ResolvesCompletionRedirect { /* … */ }
```

The three async modes fall out of the one argument: **sync** (omit, or `[new Created()]`),
**always-async** (`[new Accepted($jobType)]` — a `202` only), and **maybe-async**
(`[new Created(), new Accepted($jobType)]` — the server may commit inline *or* defer).

The `303` on `fetchOne` is driven at runtime by a resource (or serializer) implementing
`haddowg\JsonApi\Resource\ResolvesCompletionRedirect` — see [asynchronous
writes](async.md), where this `catalog-exports` / `export-jobs` pair is the worked
example. The Laravel package projects a **byte-identical** OpenAPI document for the same
declarations.

## One entity, two resource types

A resource type and the entity behind it are **not** one-to-one. The same entity (or
in-memory domain object) can back **two or more** resource types, each with its own
`type`, fields, and serializer — the same record presented as different *views*. The
classic case is a curated public profile alongside a full admin record:

```php
// The full view — admin-only, every field.
#[AsJsonApiResource(entity: User::class, server: 'admin')]
final class UserResource extends AbstractResource
{
    public static string $type = 'users';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('displayName')->required(),
            Email::make('email')->required(),   // private
            Date::make('birthDate')->nullable(), // private
            // …
        ];
    }
}

// The curated view — same entity, public, display name only.
#[AsJsonApiResource(
    entity: User::class,
    readOnly: true, // GET only — the shorthand for the two fetch operations
)]
final class PublicProfileResource extends AbstractResource
{
    public static string $type = 'public-profiles';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('displayName')->required(),
            // email / birthDate / … are simply NOT declared here
        ];
    }
}
```

Both resources name `User::class`. The bundle's `type → entity` map is keyed by
**type**, so two types mapping to one entity is fine — the compile-time guard only
rejects one *type* mapping to two different entities (see
[doctrine § Activation: the entity map](doctrine.md#activation-the-entity-map)). A type is always supplied by
**context**: the route resolves it for primary data (`/public-profiles/1` is a
`public-profiles`, `/admin/users/1` is a `users`), and a relation's declaration
resolves it for linkage (below). There is no reverse `entity → type` map, so the same
`User` row renders as `public-profiles` under one route and `users` under another,
each its own serializer and field inventory.

The curation is the **field inventory**, not a runtime filter: a field the curated
view does not declare cannot be resurfaced by a sparse fieldset, an `?include`, or a
relationship — `fields[public-profiles]=email` is rejected (the member is unknown to
that type), and `email` simply never renders. Pair the narrower view with an
[operation allow-list](#the-operation-allow-list) (e.g. read-only) and a
[server assignment](#server-assignment) (the public view on the default server, the
full view admin-only) to keep the privileged surface separate.

### Defaults on create

`default()` declares what a create stores for an attribute the request leaves out. The
example's playlists are private unless the client says otherwise:

```php
Boolean::make('public')->default(false),
```

The value is in the request before validation, so its constraints, your `Before*` hooks and
the entity all see it. An atomic `add` and an action's document input take it too. It is
`default` in the create schema only, and a `PATCH` never applies it. The persister builds a
new entity without running its constructor, so this also covers a default that lives on a
constructor parameter. Core's
[fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md#default-on-create-default)
covers which fields take one.

### Sparse-by-default attributes

Curation is all-or-nothing per type — a field is either declared (always eligible to
render) or absent. For the middle ground — a field that *is* part of the type but is
**too expensive to render every time** — mark it `sparseByDefault()` (core field DSL):

```php
Integer::make('relevanceScore')->sparseByDefault(),
```

It is then omitted from the default response and rendered **only** when the client
explicitly names it in `fields[type]`:

```
GET /articles/1                                       → no relevanceScore
GET /articles/1?fields[articles]=title,relevanceScore → relevanceScore included
```

Because the field is dropped before its value hook runs, the expensive computation is
skipped on every request that does not ask for it. It stays a fully declared member
(a valid `fields[type]` name, documented in the schema), so — unlike a curated-out
field — naming it is *not* rejected. This is the opt-in inverse of the usual sparse
fieldset (present unless excluded), and is orthogonal to `hidden()` / `writeOnly()`
(never rendered even when named). Applies to relations too. Witnessed over HTTP in
`tests/Functional/SparseByDefaultFieldTest.php` (see core's [fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md)).

### Nested fieldsets

A data table showing one column per key of the same object attribute reads a few keys
for every row. An `Obj` or a `Map` declaring `nestedFieldset()` lets the request
name those keys alone, as `<attribute>.<key>` members of `fields[type]`. The example's
`AlbumResource` does it for `credits`, keyed by role:

```php
Obj::make('credits')->nullable()
    ->additionalProperties(Str::make('*'))
    ->nestedFieldset(pattern: '[a-z][a-z_]*'),
```

```
GET /albums/1?fields[albums]=title,credits.producer,credits.artwork
```

The album renders `title` and a `credits` object holding only `producer` and
`artwork`. `nestedFieldset()` also takes a predicate,
`fn (string $key, JsonApiRequestInterface $request): bool`, alone or with the pattern.
An `extractUsing()` hook on the field receives the selected keys as a fourth
`?NestedFieldset $fieldset` argument, so a reader can load only those, and the value is
trimmed to them whatever it returns. Doctrine still loads the entity and its `json`
column whole; only a hook can read less.

A key whose own object declares `nestedFieldset()` can be narrowed in turn, one key per
level. With an `address` declared as

```php
Obj::make('address')->nullable()
    ->fields(
        Str::make('street'),
        Str::make('postcode'),
        Obj::make('geo')->fields(Decimal::make('lat'), Decimal::make('lng'))->nestedFieldset(pattern: 'lat|lng'),
    )
    ->nestedFieldset(pattern: '[a-z]+'),
```

`fields[people]=address.geo.lat` renders `address` holding only `geo`, and `geo` holding
only `lat`; the street, the postcode and `lng` stay out. Listing a key whole beside a path
into it, `address.geo,address.geo.lat`, renders all of `geo`. An object that declares no
nested fieldset is selected whole, and a longer path below it is an unknown member. The
hook's `NestedFieldset` carries the nested fieldset inside each key: `$fieldset->nested('geo')` is
the nested fieldset inside `geo`, and `$fieldset->paths()` lists every selected path, such as
`postcode` and `geo.lat`.

A list reaches every item through `*` when its element is an `Obj` declaring
`nestedFieldset()`. The example's `editions` does it for a discography table:

```php
ArrayList::make('editions')->nullable()
    ->of(Obj::make('edition')->fields(
        Str::make('format'),
        Integer::make('year'),
        Str::make('label'),
    )->nestedFieldset(pattern: 'format|year|label')),
```

```
GET /albums/1?fields[albums]=title,editions.*.format,editions.*.year
```

renders every edition, in order, each holding only `format` and `year`. The element's
declaration decides the keys after `*`, and a path keeps going through nested objects and
lists, as `<attribute>.*.<key>.<key>`. `editions.*` alone is read as `editions`: it
selects the whole list, narrows nothing and brings no profile. Listing `editions` whole
beside a wildcard path renders every item whole. `*` on a scalar,
an object, a list of scalars or a list whose element declares no nested fieldset is an
unknown member, as is an index such as `editions.0`. A list's hook receives a
`NestedFieldset` holding `*`, whose `items()` is the nested fieldset inside every item.

A `OneOf` takes keys wherever it sits, as an attribute, a child of an object or the items
of a list, once a variant opts in. Each variant declares its keys on its own `Obj`, given to
`variant()` as the one `Obj` named for the variant or returned from `variants()` for a
discriminator bound to an enum. A key is accepted when one variant accepts it, and every
value renders its discriminator and the selected keys its own variant accepts, so
`fields[panels]=hero.src` renders an image hero's `kind` and `src` and only a video hero's
`kind`. A variant that declares no nested fieldset renders only its discriminator under a
nested fieldset.

The bundle applies the request rules core defines everywhere the type renders: primary
data, `included`, related endpoints, a write answering with the resource, and atomic
results. Listing the attribute itself as well renders all of it. A key the declaration
rejects, a dotted member on any other field, a path past a key that declares no nested fieldset, a
`*` anywhere but after a list whose element declares one, an index into a list and an empty key are the
`400`
`FIELDSET_MEMBER_UNRECOGNIZED` an [unknown member](configuration.md#unknown-sparse-fieldset-members)
is. Request bodies are unchanged. A type whose resource names a `serializer:` override
is narrowed the same way, against the resource's fields, as
[custom serializers](custom-serializers-hydrators.md) describes.

`fields[type]` lists field names in JSON:API 1.1, so a response that narrows an
attribute applies core's [Nested Fieldsets profile](https://haddowg.github.io/json-api/profiles/nested-fieldsets/).
A client never sends it. The bundle registers the profile by default, so a narrowed
response's `Content-Type` carries `profile="https://haddowg.github.io/json-api/profiles/nested-fieldsets/"`
and its `jsonapi.profile` lists the URI, while a request narrowing nothing gets the
response it always did. The generated OpenAPI document lists the profile with the others
and gives each `fields[type]` parameter an `anyOf` of the member enum and one pattern per
attribute with a nested fieldset, nested path or path through a list, such as
`^address\.geo\.(?:lat|lng)$` and `^editions\.\*\.(?:format|year|label)$`. Witnessed over HTTP on both providers
in `tests/Functional/NestedFieldsetsConformanceTestCase.php` and in the example's
[`NestedFieldsetsTest`](../examples/music-catalog-symfony/tests/NestedFieldsetsTest.php);
core's [field types](https://github.com/haddowg/json-api/blob/main/docs/field-types.md#nested-fieldsets)
cover the declaration.

### Choosing a relationship's target type

A relation declares the resource type it points at as the mandatory second argument
to `make()`. A monomorphic
relation (one declared type) renders its targets as **that** type, regardless of what
else the entity could be. So a relation can deliberately point at the *curated* view
of an entity that is also exposed in full:

```php
// On the playlist: its owner, as the public profile (not the admin `users` type).
BelongsTo::make('publicOwner', 'public-profiles')->storedAs('owner'),
```

`storedAs('owner')` reads the same `owner` association the entity already has, but the
linkage, the `relationships`/`related` endpoints, and `?include=publicOwner` all render
the owner as `public-profiles` — the curated view — while a sibling
`BelongsTo::make('owner', 'users')` off the same column points at the full type.
You choose the view per relation; the declared type wins.

The worked case lives in the example app: `PublicProfileResource` is the
`public-profiles` view of the `User` entity (admin-only `UserResource` is the full
`users` view), and `PlaylistResource` declares `publicOwner → public-profiles` beside
`owner → users` — exercised end-to-end in
[`MultiTypeEntityTest`](../examples/music-catalog-symfony/tests/MultiTypeEntityTest.php)
and as dual-provider conformance in `tests/Functional/MultiTypeEntityConformanceTestCase.php`.

## `$type` vs `$uriType`

A resource's JSON:API **type** (the `type` member in every document) and its **URL
segment** are separate. `$type` is mandatory; `$uriType` (a core static on
`AbstractResource`, defaulting to `$type`) lets a `book` type be served at `/books`
without changing the document type. Both are read **statically** during the
compile pass — your resource is never instantiated to discover them — so they must
be static properties, not computed at runtime.

You rarely set `$uriType`. When you do, the route loader emits the URL with the URI
segment while keeping route *names* keyed on the JSON:API type; that route-emission
consequence, and the worked `book → /books` case, are owned by
[custom serializers & hydrators](custom-serializers-hydrators.md).

## Self links by convention

Two spec-recommended `self` links render by convention with no configuration:

- **Resource self** — every resource object (primary data *and* every `?include`'d
  resource) carries `data.links.self = {base_uri}/{uriType}/{id}`. It uses the URI
  segment, so a `book` type with `$uriType = 'books'` links to `/books/{id}` while
  the `type` member stays `book`. It is skipped when the id is empty (a
  not-yet-persisted echo) or when a hand-written `getLinks()` already supplies a
  `self` (which wins). Opt a resource out by overriding `emitsSelfLink(): bool` to
  return `false` — that resource then has no `data.links.self`, while the top-level
  document self is unaffected. A type whose
  [operations](#the-operation-allow-list) leave out `FetchOne` on a server renders none
  there either,
  wherever its resources appear, since nothing is served at that URL. Its relationship
  links and a `self` from `getLinks()` still render. The OpenAPI document
  [describes either type without one](openapi.md#links-and-describedby).
- **Top-level document self** — every data/resource document (single, collection,
  related, relationship, meta — but **not** error documents) carries
  `links.self` = the request URI. On a paginated collection the page's own self
  (carrying the resolved page params) wins, with `first`/`prev`/`next`/`last`
  preserved alongside.

Both links are storage-agnostic — they derive from the base URI (your configured
`base_uri`, or the request's own scheme+host when it is empty, the default — see
[configuration](configuration.md)), the `uriType`/type, the id and the request URI —
so they are identical on every provider. The behaviour lives in core; the bundle witnesses it
across the dual-provider conformance suites.

## Declared links

A link that every resource of a type carries, and that clients should find in the
OpenAPI document, belongs in `links()`, next to `fields()`. Core renders it and the
[generated document](openapi.md#links-and-describedby) lists it by name with its `meta`
members. The API is core's; read its
[declared links](https://github.com/haddowg/json-api/blob/main/docs/links-and-meta.md#declared-links)
page for every builder method.

A resource is a container service, so the closures can use whatever you inject. A file
whose bytes go to a signed upload URL is the usual case. The URL, the method, the
headers and the expiry belong in the file's `links`, not its attributes:

```php
use App\Entity\File;
use App\Storage\UploadSigner;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\ArrayHash;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Link\DeclaredLink;
use haddowg\JsonApiBundle\Attribute\AsJsonApiResource;
use Symfony\Bundle\SecurityBundle\Security;

#[AsJsonApiResource(entity: File::class)]
final class FileResource extends AbstractResource
{
    public static string $type = 'files';

    public function __construct(
        private readonly UploadSigner $uploads,
        private readonly Security $security,
    ) {}

    public function fields(): array { /* … */ }

    public function links(): array
    {
        return [
            DeclaredLink::make('upload')
                ->describedAs('Where to PUT the file\'s bytes, until it is uploaded.')
                ->meta(
                    Str::make('method')->in(['PUT'])->guaranteed()
                        ->describedAs('The HTTP method to upload with.')->example('PUT'),
                    ArrayHash::make('headers')->guaranteed()
                        ->describedAs('Headers the upload must send.')->example(['Content-Type' => 'image/png']),
                    DateTime::make('expiresAt')->guaranteed()
                        ->describedAs('When the URL stops working.')->example('2026-10-26T12:00:00+00:00'),
                )
                ->linkUsing(function (mixed $file, JsonApiRequestInterface $request): ?array {
                    \assert($file instanceof File);
                    if ($file->isUploaded() || !$this->security->isGranted('EDIT', $file)) {
                        return null;
                    }
                    $signed = $this->uploads->sign($file);

                    return [
                        'href' => $signed->url,
                        'meta' => ['method' => 'PUT', 'headers' => $signed->headers, 'expiresAt' => $signed->expiresAt],
                    ];
                })
                ->example('https://uploads.example.com/f-1?signature=abc'),
            DeclaredLink::make('download')
                ->hrefUsing(fn(mixed $file): ?string => $file instanceof File && $file->isUploaded()
                    ? '/files/' . $file->id . '/content'
                    : null)
                ->example('https://api.example.com/files/f-1/content'),
        ];
    }
}
```

A `null` href leaves the link out of that resource's `links`, which is how you hide one
per viewer or per state. A relative href gets the server's `base_uri`, and a `DateTime`
meta member renders in the server's [output zone](configuration.md#output_timezone), so a resource on
two servers renders each with that server's base and zone. A link with no meta and no
static member such as `type()` or `title()` is a bare URL string; anything else is a link
object on every response.

Declared links render wherever the resource does, on every data provider: primary data,
`included` and related endpoints. On Doctrine that includes the members of a
[pivot relation](relationships.md#pivot-belongstomany-data), whose serializer passes the
links through. A name `getLinks()` returns wins over a declared link, and a declared link wins
over an [action link](actions.md#exposing-an-action-as-a-resource-link-aslink) of the same
name, though the OpenAPI document refuses that last clash. `self` can't be declared.

The music catalog declares two. `albums` has a bare `store` link and `tracks` a `preview`
link object with a media type and `format`/`expiresAt` meta, left out for a track with no
duration
([`AlbumResource`](../examples/music-catalog-symfony/src/Resource/AlbumResource.php),
[`TrackResource`](../examples/music-catalog-symfony/src/Resource/TrackResource.php)).
`tracks` reads through a hand-written serializer, which has to render the links itself;
see [custom serializers](custom-serializers-hydrators.md#declared-links-on-an-overriding-serializer).

## Sourcing the resource id

Where a new resource's `id` comes from is governed by two orthogonal axes on the
`Id` field. **By default** a `POST` carrying a client `data.id` is rejected with a
`403`, and a `POST` *without* one is **store-provided** — the bundle sets nothing on
the entity and the store/DB assigns the id (a Doctrine `#[ORM\GeneratedValue]`
column, a database default). This replaces the old "stamp a UUID on every create"
behaviour: a plain `Id::make()` over an auto-increment entity just works, and the
`201` response (and `Location`) carry the id the database assigned.

**Axis 1 — client-id acceptance** (default: forbidden):

| Call | Effect |
| --- | --- |
| *(default)* | a client `data.id` is rejected — `403 ClientGeneratedIdNotSupported` |
| `allowClientId()` | a client `data.id` is *optional* — used (and format-validated) when supplied, generated otherwise |
| `requireClientId()` | a client `data.id` is *mandatory* — a create without one is `403 ClientGeneratedIdRequired` |

**Axis 2 — the fallback when the client supplies no id** (default: store-provided):

| Call | Effect |
| --- | --- |
| *(default)* | store-provided — the bundle sets nothing; the store/DB assigns the id |
| `generated()` | the bundle mints one from the declared format — `uuid()` → a v4 UUID, `ulid()` → a Crockford-base32 ULID (`generated()` on a non-self-generating format is a build-time `\LogicException`) |
| `generateUsing(fn(): string)` | a closure returns the storage key directly (full control; the result is set as-is, never decoded) |

```php
Id::make()                                          // store-provided (DB assigns)
Id::make()->uuid()->generated()                     // the app mints a v4 UUID
Id::make()->ulid()->generated()                     // the app mints a ULID
Id::make()->generateUsing(fn() => Id::generateUuid()) // a UUID, no route/format pin
Id::make()->requireClientId()                       // a natural key the client supplies
Id::make()->uuid()->allowClientId()->generated()    // client UUID if given, else minted
```

> **Validate the ids you accept.** `allowClientId()` / `requireClientId()` *without* a
> declared id format (`uuid()`, `ulid()`, `matchAs('…')`, …) accepts **any** non-empty
> client-supplied string unvalidated — the same format pins both client-supplied ids and
> the ids carried in relationship linkage. Declare a format unless free-form natural keys
> are intentional.

> Migrating from the old auto-UUID? A non-`GeneratedValue` string-id entity that
> must keep minting an id needs `generated()` (or `generateUsing()`); otherwise it
> will persist a blank id. Use `generateUsing(fn() => Id::generateUuid())` rather
> than `uuid()->generated()` when the entity already holds non-UUID ids you must not
> reject (the format shortcuts also pin the route `{id}` and add a format
> constraint).

### Id format validation

The `uuid()`/`ulid()`/`numeric()`/`pattern()` shortcuts declare a format constraint
the [Symfony Validator bridge](validation.md) enforces in **both directions** on a
write — *before* any decode:

- a client-supplied `data.id` is validated against the **owning** resource's id
  format (a violation is a `422` at `/data/id`); and
- every relationship **linkage** id (`{ "type": T, "id": X }`) is validated against
  the **related** type `T`'s id format (a violation is a `422` at
  `/data/relationships/<rel>/data[/<n>]/id`). For a polymorphic relation the format
  is resolved from each linkage's own `type`.

This needs `symfony/validator` installed (the bridge is a `suggest` dependency); a
type whose id declares no format passes any id.

## Encoded resource ids

The JSON:API `id` a client sees need not be the key your entity is stored under.
Attach an encoder to the `Id` field — `Id::make()->encodeUsing($codec)` — and the
rendered `id` (and every link) becomes `encode(storageKey)`, while the entity keeps
holding the real storage key (an integer PK, a binary UUID, …). `Id::matchAs($regex)`
(or the `uuid()`/`ulid()`/`numeric()`/`pattern()` shortcuts) constrains the route
`{id}` so a malformed id `404`s at routing. Encoders are user-supplied, and the
decode happens entirely in the reference Doctrine layer (the in-memory provider has
no encoder); the full storage-vs-wire boundary lives in
[doctrine § Encoded resource ids](doctrine.md#encoded-resource-ids-storage-key--wire-id).
When the id lives in a unique column other than the primary key, point the `Id` at it,
`Id::make('identifier')`: see [doctrine § The id is an alternate key](doctrine.md#the-id-is-an-alternate-key).

## Compile-time guards

The bundle validates your wiring at **container build time**, not on a request, so
a misconfiguration fails the cache warm-up with a `\LogicException` that names the
fix rather than surfacing as a confusing 500 later. The ones you may hit from a
resource declaration:

| Failure | Raised when | Fix |
| --- | --- | --- |
| Unregistered override | `serializer`/`hydrator` names a class that is not a registered service | Register the override service so the container can resolve it (with its dependencies). |
| Wrong override type | the override class does not implement core's `SerializerInterface` / `HydratorInterface` | Make the class implement the right core contract. |
| Write without a hydrator | the type exposes `Create`/`Update` but has no hydrator | Add a hydrator (the resource's own, an override, or a standalone [`#[AsJsonApiHydrator]`](capability-composition.md#the-three-standalone-attributes)), or drop the write operations. |
| Unknown server | `server` references a name not declared under `json_api.servers` | Declare the server, or remove the reference. |
| Entity-mapping faults | `entity` is missing, undeterminable, or two types map to one entity | See [doctrine](doctrine.md), which owns the entity-map guards. |
| Read/write without a data layer | a read operation has no `DataProvider`, or a write has no `DataPersister`, supporting the type | Map an `entity`, register the SPI service, or drop the operation. |
| Missing/duplicate Id | a resource does not declare exactly one `Id` field | Add `Id::make()` (or remove the duplicate). |
| Non-discriminating polymorphic candidate | a polymorphic relation lists a candidate resource that does not override `getType()` (so it would silently claim siblings' members). A relation declared with `identifiedBy()`, `identifiedByColumns()` or `identifiedByRows()` is exempt, since its stored pair names each target's type | Override `getType()` on that resource to discriminate the member by class (e.g. with `instanceof`). |
| Unresolvable traversal path | a `WhereThrough` or `WhereThroughIn` path, on the resource or a relation, ends on a polymorphic relation, or a relationship-ending `WhereThrough` declares a non-equality operator or `deserializeUsing()` | End the path on a monomorphic relation or a field, or compare by `=` / `!=` only. |
| Misdeclared request or resource meta | a resource's `requestDocumentMeta()`, `resourceMeta()` or `documentMeta()` for a relationship write or a `202`, or an action handler's `requestDocumentMeta()`, declares a member twice, a member named `*` or two `AdditionalProperties` entries; a resource overrides the deprecated `getMeta()` while declaring `resourceMeta()`; or an action taking a raw body declares request meta | Rename or remove the member, move what `getMeta()` returns into an `AdditionalProperties` entry, or declare no request meta on a raw-body action. See [typed request meta](openapi.md#typed-request-and-resource-object-meta). |
| Clashing document meta | a resource's `documentMeta()` declares a member twice, a [`FetchCollection` member](openapi.md#typed-document-meta) named `page` or `total`, which the bundle writes into every collection, or an action's members both on its response and in its handler's `documentMeta()` | Rename the member, or declare it in one place. |
| Unresolvable morph filter | a `WhereMorph` names a relation the type doesn't declare, or one that isn't a `MorphTo` or `MorphToMany` | Name the polymorphic relation by its storage name, or use `WhereThrough` for a relation over one type. |
| Unkeyable cursor sort | a collection that may page by cursor, the type's own or a to-many's related collection, declares a custom sort that does not implement core's `KeysetSortInterface`, or on Doctrine whose arm does not implement `DoctrineKeysetSortArmInterface` | Implement both halves ([custom sorts under a cursor](doctrine.md#custom-sorts-under-a-cursor)), or page the collection by number or offset. |

The write-without-hydrator guard lives in `ResourceLocatorPass::validateWriteCapability()`;
the override and server guards alongside it in the same pass. The provider/persister/Id,
polymorphic-discrimination, traversal-path, document-meta, declared-meta and cursor-sort checks run at
**cache warm-up** in the non-optional `ServableResourceWarmer`. Doctrine adds its own warm-up guards — sortable /
filterable columns must resolve to a real field/association, and a pivot `belongsToMany`
must resolve its association entity (see [doctrine § Build-time faults](doctrine.md#build-time-faults)).
Because they all run at build time, CI catches them before deployment.

## Beyond a resource

`AbstractResource` is the on-ramp, not the only road. You can override a single
capability (a custom serializer or hydrator, above), declare relations
independently of any resource, or skip the resource class entirely and assemble a
type from a serializer + hydrator + relations + provider + persister. That model —
and *why* a type is really just a bag of independent capabilities — is the subject
of [capability-composition](capability-composition.md).

## Next / See also

- [capability-composition](capability-composition.md) — compose a type from
  independent capabilities (and the serialize-only default).
- [routing](routing.md) — import the routes, the generated route set, and the
  operation allow-list mechanism.
- [doctrine](doctrine.md) — what the `entity` mapping wires up.
- [configuration](configuration.md) — declaring servers and the optional
  dependencies.
- Core: [resources](https://github.com/haddowg/json-api/blob/main/docs/resources.md),
  [fields](https://github.com/haddowg/json-api/blob/main/docs/fields.md),
  [relations](https://github.com/haddowg/json-api/blob/main/docs/relations.md) —
  what goes *inside* the resource.
