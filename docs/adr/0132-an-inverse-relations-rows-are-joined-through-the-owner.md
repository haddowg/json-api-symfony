# An inverse relation's rows are joined through the owner

`BelongsToMany::inverseOf()` lists the owners whose link rows point at the parent, and those rows hold the parent as a stored type and id, not an association Doctrine can join. We read it through the pivot queries a `belongsToMany` already uses, rooted on the owner entity with the rows joined from it, and changed only how a row names its parent (`PivotParents`). The owner type's query extensions then run on the query root as they do for any related read, before paging and counting, so an inverse gets full pages, exact counts, windows and cursor pages from the same code. A second set of queries rooted on the link rows would have had to repeat all of that.

## Consequences

- One parent's key can be stored in several forms (either case of a uuid, or its wire id), so a page of parents groups its rows by the column, by the lower-cased column, or by a `CASE` over each parent's forms. The `WHERE` always compares the plain column, so an index on the row's type and id fields serves it.
- A filter crossing the relation starts from a row SQL holds, not a parent PHP does, and SQL can't decode a wire id. For a member type with an id encoder, the filter first reads the distinct ids that match no key from the rows of the owners it admits, decodes them in PHP and adds the members as one `IN` list. A type with no encoder runs no extra query.
- That list binds a value per member linked by a wire id, so a filter matching more of them than the database's parameter limit, 65,535 on MySQL and PostgreSQL, fails. Splitting the list would not help, since every part is in the same statement. An application with that many stores the key.
- `RelationsRegistry` calls each provider's `relations()` once per container, so a relation bound to its forward declaration is the same object in every lookup.

## Considered options

- Pairing each stored wire id with its key inside the `EXISTS`: a condition per id is too deep for SQLite at 500 of them, and compares every member with every pair.
