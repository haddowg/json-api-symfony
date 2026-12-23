# A relation read through an association entity is lazy like any other to-many

The Doctrine load-state predicate reported a relation as loaded whenever its name was not a collection association on the parent ([ADR 0011](0011-relationship-load-state-is-a-predicate-that-never-initialises-a-collection.md)), which is every `belongsToMany` declared with `through()` or a stored pivot field that isn't named after the parent's link collection. Such a relation rendered its linkage and `meta.pivot`, and ran its pivot query, on every read, while the same relation named after an association, or a plain to-many, rendered links only. The predicate now reports it unloaded, so it renders `data` when it is included or declared `withData()`, and for the response of a write that set its members, which the persister records because no collection on the parent shows it.

## Consequences

- An application that relied on the linkage rendering unasked declares the relation `withData()`.
- A relation the predicate still cannot reason about keeps counting as loaded: any value on a model that isn't a managed entity. An `extractUsing()` relation counted as loaded too until [ADR 0131](0131-a-computed-relation-is-lazy-until-something-asks-for-it.md). An identified `MorphTo` or `MorphToMany` always renders its stored pairs, which is core's rule.
