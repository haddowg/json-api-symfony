# Include levels are planned before they run

The include batcher used to load each relation and descend into it before the next relation of the level started, so one request's reads to several remote owners queued behind each other. Each level is now planned as a list of steps, one per relation; a step over a type whose provider implements `DefersBatchesInterface` runs in a PHP fiber and pauses on the `Deferred` its read returns, and once every step of the level has started the batcher settles each such provider, which sends all its queued reads at once, then descends into the waiting steps' targets as one level. Steps over other types run as plain calls and descend at once, so a tree of local relations loads in the same order with the same queries as before.

## Considered options

- A deferred result in the provider SPI's return types (a promise of a `RelatedBatch` or a row list). Every SPI method, the read router and the windowed first-page reader consume a batch as soon as they get it, so each would have needed a split into "start" and "finish", and a custom provider's methods would have changed signature. A fiber lets a read wait where it stands and keeps the SPI as it is.
- Descending every step of a level only after the level settles, local ones included. That changes the order of local queries and what the walk already knows when it reaches a relation, so a local tree could run different queries.
- An interface in core, shared with Laravel. Core has no include batcher and no data provider SPI to attach it to, and each adapter's deferral is tied to its own SPI and HTTP client, so the interface stays in the bundle; core's list-in, list-out `RemoteTransportInterface` is the shared part.
