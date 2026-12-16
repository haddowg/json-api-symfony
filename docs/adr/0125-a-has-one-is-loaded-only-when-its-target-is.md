# A `HasOne` is loaded only when its target is

The Doctrine load-state predicate reported every to-one as loaded ([ADR 0011](0011-relationship-load-state-is-a-predicate-that-never-initialises-a-collection.md)), so a `HasOne`, which core treats as lazy, always rendered its identifier, while the Laravel adapter renders links only for one nothing loaded. The predicate now answers for a `HasOne` from what the entity holds: the inverse side of a one-to-one is loaded, because Doctrine can't proxy it and loads it as it hydrates the parent, and the owning side is loaded once its proxy is initialised. An owner-side `BelongsTo` or `MorphTo` still always renders its identifier.

## Consequences

- Only a `HasOne` declared over the owning side of an association changes: it renders links only until it is included, declared `withData()`, set by the write or loaded by something else.
- The inverse side keeps rendering, and keeps costing one query per parent, since that query is Doctrine's hydration and runs whether or not the relation renders. Rendering links only there would hide data already paid for. The Laravel adapter renders links only for the same shape, because Eloquent loads nothing until asked, so the two adapters share the rule and still differ on that shape.
