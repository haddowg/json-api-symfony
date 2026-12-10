# Doctrine list reads pick ids, then load the rows by id

Every Doctrine list read runs as two queries. The ids query is the read's own query, with its extensions, filters, scopes, sort, keyset bound and window, selecting only the root id and the values its order or cursor reads. The load query then fetches those ids with the type's extensions applied again and no filter, sort or window. One query hydrating whole entities makes the database sort every selected column when no index matches the `ORDER BY`, and MySQL fails the request with "Out of sort memory" once a single row is wider than its sort buffer. The library can't know which entities carry wide JSON or text columns, so the split is always on rather than an option. It costs one more query per page, and an empty page skips the load. It also fills every page under a to-many fetch-join, which `LIMIT` used to cut short.

## Consequences

- Extensions run on both queries and learn which from `ExtensionContext::$phase`: `ExtensionPhase::Ids`, `Load`, or `Combined` for every query that does both. One that ignores the phase stays correct. A fetch-join belongs on the load query, since the ids query drops its selected columns.
- Only an extension's join can repeat a row, because filters use `EXISTS` and sorts join only to-ones. The ids query selects `DISTINCT` rows, with each order term selected beside the id, only when it joins a to-many association or an entity by a condition of its own. `DISTINCT` can cost a temporary table, so it isn't the default.
- An ids query with no order is ordered by the id. A query selecting only ids may read a narrower index than the table and return rows in that index's order.
- The load reports the ids query's purpose, so an extension that fetch-joins under `FetchRelatedCollection` still preloads an inverse one-to-many include. The many-to-many and owning-side include's load keeps `QueryPurpose::IncludeHydration`.
- Whether a further page exists is decided from the ids query's rows, so a row deleted before its load makes the page one short without losing the next link.
- A cursor mints from the ids query's rows, which select every keyset value, never from the loaded entities. A page whose rows were all deleted before their load still links to the next page, and a row updated in between mints the values it was ordered by.
- An id the ids query returns twice, from an extension ordering by its own to-many join, is kept once where it first falls in every list and in each parent's slice of an include, and the page comes back short by the repeats.
- The windowed `ROW_NUMBER` batches select the parent, the related id and the sort values in their inner query rather than whole rows. Unwindowed reads select every sorted id and load the rows a thousand at a time.
- `fetchOne`, a to-one load by ids read off the parents, and a `COUNT` stay single queries. The count is taken from the ids query. A row deleted between the two queries drops out of the page.
