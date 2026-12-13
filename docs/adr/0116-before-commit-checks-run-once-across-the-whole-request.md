# Before-commit checks run once across the whole request

A rule over several rows, such as a parent holding exactly one main entry, is broken halfway through a batch that builds the parent and then adds its entries, so a before hook on any one write can't enforce it. The bundle collects the entities each write touches and checks them once after the last write, inside the transaction, flushing Doctrine first so a check's queries see the request's rows. In a batch that happens at the start of the backend's `commit()`, before any persister commits. Every check runs and the failures come back together in one `BeforeCommitValidationFailed`, located at the operation that last wrote each entity, or the first that named it, with `meta.resource` naming it by `lid` or `id`.

## Consequences

- A child names the parents to check through `NamesParentsToValidateInterface`, called on the state before and after an update or relationship write, so a move checks both parents. A to-many write on the parent itself checks the parent, not the former parents of the children it moved.
- `BeforeCommitEvent` fires for every entity in the set. An entity a write changed joins the set only when its type implements `ValidatesBeforeCommitInterface`, so a plain write pays for no flush and no dispatch; a named or queued entity joins whatever its type.
- A named or queued entity is checked as the type serving its class, resolved through the declared entity map and then the resources' `getType()`. A class backing several types that `getType()` can't tell apart fails with a `\LogicException`. There is no API to name the type.
- A check needs a rollback. A type implementing either interface on a persister that can't transact fails `cache:warmup`, and a write without a transaction that leaves entities to check fails with a `\LogicException`.
- An error keeps its pointer in a single write only for the resource whose document a create or update sent. A relationship endpoint's document is linkage and an action's is its input, so their errors keep only `meta.resource`.
