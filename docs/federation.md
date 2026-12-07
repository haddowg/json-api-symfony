# Federation: remote types

Several services can each own some resource types and still read as one API. A server renders
a type another server owns as a **remote type**: its resources link to and include that type's
resources, and the bundle reads them from their **owner** with the caller's own credentials.
Core's [federation guide](https://haddowg.github.io/json-api/federation/) covers the model:
descriptors, the passthrough serializer, include push-down and the error codes. This page
covers what the bundle adds: the remote data provider, the transport to the owners, and the
configuration that wires them.

Writes across servers are out of scope. A relation to a remote type is read-only, and
Atomic Operations can't reach one.

## Importing a descriptor

A remote type is registered from a descriptor that core's CLI writes from the owner's OpenAPI
document. Commit it beside your config:

```bash
vendor/bin/json-api remote:import https://catalog.internal/docs.json \
    --types=favorites --owner=catalog --out=config/remote/admin/
```

`--owner` is a name, not a URL. The bundle maps it to how its reads are sent (below). Check
the committed descriptors against the owner's current document in CI with
`vendor/bin/json-api remote:verify`.

## Configuration

```yaml
json_api:
    federation:
        # Per server name, descriptor files or directories of *.json descriptors.
        remote_types:
            default: ['%kernel.project_dir%/config/remote/default']
            admin: ['%kernel.project_dir%/config/remote/admin/favorites.json']

        # Per owner name: an HTTP base URI, or a PSR-15 handler serving it in process.
        owners:
            catalog:
                base_uri: 'https://catalog.internal'
                timeout: 2.5        # seconds a read may sit idle (optional)
                max_duration: 10    # seconds a read may take in all (optional)
            billing:
                handler: app.billing_owner

        # Optional: a RemoteTransportInterface service that replaces the one built from `owners`.
        transport: ~

        # The longest path and query one read sends; longer id lists are split. Default 6144.
        max_url_length: 6144

        # The most parents one partitioned read asks for. Default 50, the owner's default cap.
        max_partitions: 50
```

The build reads every descriptor and fails on one it can't read, a server name that isn't
configured, a type registered twice on one server, or an owner no `owners` entry configures.
A changed descriptor file rebuilds the container in debug mode.

Each server registers its own remote types. A type can be remote on one server and owned by
another server of the same application: the remote provider claims a type only for the
server the request runs on, so the owning server keeps reading it through its own provider.

Each relation to a remote type is declared read-only:

```php
HasMany::make('favorites', 'favorites', 'user')->readOnly(),
BelongsTo::make('pinnedFavorite', 'favorites')->readOnly(),
```

A cache warmer runs core's `RemoteRelationValidator` over every server and fails the build on
a writable relation to a remote type, a foreign key the owner can't filter by, or
`admitsLinkage()` on a relation to no remote type.

## The transport

An owner with a `base_uri` is read over HTTP with `symfony/http-client`, which the bundle
suggests but doesn't require:

```bash
composer require symfony/http-client
```

The bundle uses the application's `http_client` service when FrameworkBundle defines one, so
its retry, proxy and TLS settings apply, and otherwise a default client. Each read is a `GET`
of `/{type}` or `/{type}/{id}` under the base URI, with `Accept: application/vnd.api+json`.
The reads one batch needs are all started before any answer is read, so they run
concurrently. A read that times out or can't connect counts as an owner that didn't answer.

An owner with a `handler` is read in process through core's `InProcessTransport`, which hands
each read to that PSR-15 request handler service. To serve an owner that is another server
of the same application, use `HttpKernelRequestHandler` over a kernel instance of its own:

```yaml
services:
    app.catalog_owner:
        class: haddowg\JsonApiBundle\Federation\HttpKernelRequestHandler
        arguments:
            $kernel: !service_closure '@app.catalog_kernel'
            $responses: '@Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory'
            # $basePath: '/catalog'  when the owner's routes are mounted under a prefix

    app.catalog_kernel:
        class: App\Kernel
        arguments: ['%kernel.environment%', '%kernel.debug%']
```

The second kernel handles each read as a main request, through its own routing, firewall,
scopes and query extensions, as a deployed owner would. It must be a kernel instance of its
own: the bundle keeps per-request state in shared services, so a read nested in the kernel
already handling the request would overwrite that request's state. The handler refuses a
kernel that is handling a request. The music-catalog example serves its admin server's remote
`favorites` this way.

To send reads some other way, implement core's `RemoteTransportInterface` and name the
service in `transport`. It receives a list of reads and answers one `RemoteDocument` per read,
in order.

## Forwarded headers

Every read carries the caller's own `Authorization`, `traceparent`, `tracestate` and
`Accept-Language` headers, and nothing else. The owner applies its own access and tenant
rules to the caller's token, so a remote read returns exactly what the caller could read
from the owner directly. A service credential is never used.

`FederationContextListener` captures those headers from each main request into the
`FederationContextHolder` service. A read made with a request in hand forwards that
request's headers; one made without, such as `fetchOne()`, forwards the holder's.

## How remote types are read

`RemoteDataProvider` serves every remote type. The bundle routes relations into a remote type
through it, as it routes any relation whose related provider scopes its reads:

- A to-many declared with a foreign key, `HasMany::make('favorites', 'favorites', 'user')`,
  is read as a [partitioned page](pagination.md#partitioned-pages-pagepartition):
  `GET /favorites?filter[user]=1,2,3&page[partition]=user&page[number]=1&page[size]=15`, one
  read for a page of parents, each parent's members and count taken from the owner's
  `meta.partitions`. The foreign key names one of the owner's list filters. When the owner
  doesn't partition by it, each parent is read on its own, in one batch.
- A relation whose parent holds the remote ids reads the included targets by id:
  `GET /favorites?filter[id]=4,7`. The model returns a `RemoteResourceObject::identifier()`,
  an id, or a list of either from the relation's getter.
- A related endpoint reads the same way, with the remote resources as primary data.
- `fetchOne()` reads `GET /{type}/{id}`. `fetchCollection()` is refused, since a remote type
  has no endpoints here.

An included read sends the owner the part of the include path below the hop that the owner
can finish itself, with the request's `fields[...]` for those types, so `?include=favorites.user`
on a server that serves `public-profiles` itself asks the owner for the favorites and loads the
profiles locally from the linkage the owner returned.

Every parent is answered, an empty one included. Ids and filter values are split across reads
so that no read's path and query exceed `max_url_length`. Every resource of a remote type an
owner's answer held is kept for the rest of the request, so a later lookup of the same
resource sends nothing.

### Linkage and `admitsLinkage()`

A relation whose parent holds the remote id renders that id as linkage without a remote read
when the request doesn't include it. The id shows even if the caller may not read the resource
it names. When that matters, declare `admitsLinkage()`:

```php
BelongsTo::make('pinnedFavorite', 'favorites')->readOnly()->withData()->admitsLinkage(),
```

The provider then asks the owner which of the ids the caller may read, with an id-only read
(`GET /favorites?filter[id]=4&fields[favorites]=`), before the linkage renders, and the others
render as `null` or are left out. That costs a remote read whenever the linkage renders, even
when nothing is included.

## Failures

A federated read fails closed:

| The owner answered | The caller answers |
|---|---|
| nothing, a timeout, or a `5xx` | `502 REMOTE_UNAVAILABLE` |
| `401` | `401 AUTHENTICATION_REQUIRED` |
| any other `4xx` | `502 REMOTE_CONTRACT_MISMATCH` |

When the read loaded an include path, the error carries `source.parameter` `include` and the
path in `meta.include`. Neither error names the owner. A contract mismatch means the descriptor
no longer matches the owner, so the provider logs it at error level with the owner, its status,
the read's path and the owner's errors. Run `remote:verify` and import the descriptor again.

Scopes are checked twice, on purpose. With [scope enforcement](scopes.md) on, an include hop
into a remote type the token can't read is refused with `403 INSUFFICIENT_SCOPE` before any
remote read, using the scopes the descriptor copied from the owner. The owner checks the
forwarded token again on its side.

## The OpenAPI document

A server's document carries each remote type's components as the owner emits them, stamped
`x-remote: <owner>`, and no operations for the type. Relations to it project like relations to
a [related-only type](resources.md#relatedonly-a-type-with-no-endpoints-of-its-own). In a
combined document, a type one of the servers owns keeps its own definition.

## Next / See also

- [Custom data providers](custom-data-providers.md#remote-types): the provider in the SPI
- [Pagination](pagination.md#partitioned-pages-pagepartition): partitioned pages
- [OAuth scopes](scopes.md)
- [Named servers](configuration.md#named-servers-json_apiservers)
