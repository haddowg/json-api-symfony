# A computed relation is lazy until something asks for it

A to-many or `HasOne` declared with `extractUsing()` counted as loaded, on the reasoning that its closure's result is its whole value, so every read of the parent ran the closure and rendered the linkage. The closure can be as costly as any query, no declaration turned it off, and lazy is already the default for every other such relation. The Doctrine load-state predicate now reports a computed relation unloaded, so it renders links only until it is included or declared `withData()`. A write through its `fillUsing()` hook marks it loaded for that response, as a pivot relation's write does, because nothing on the parent shows the write set it.

## Consequences

- An application that relied on the linkage rendering unasked declares the relation `withData()`. The generated document already leaves `data` optional on a relation without it.
- A computed relation with no links to render still renders its data, which is core's rule. One declared over a Doctrine association still follows that association's state, except in the response to a write its hook made, which renders the linkage.
- A model Doctrine doesn't manage, and the in-memory provider, still count every relation as loaded.
