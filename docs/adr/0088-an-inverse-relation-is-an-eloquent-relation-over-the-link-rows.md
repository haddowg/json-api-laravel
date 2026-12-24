# An inverse relation is an Eloquent relation over the link rows

`BelongsToMany::inverseOf()` lists the owners whose link rows point at a model, and no model method describes that: the rows hold the member as a type alias and an id, and the forward relation declares both. The Eloquent provider builds the relation itself, as a `BelongsToMany` subclass whose join table is the link-row table, so paging, windows, cursors, counts, pivot filters and sorts and the `EXISTS` of a filter run through the code a native `belongsToMany` already uses. A model method of the same name is never called, since it could disagree with the declaration.

The owner type's provider always reads it, as with a foreign key, because only that provider knows which owners exist for the caller. Its scopes join the query before it is paged or counted.

## Consequences

- Several rows can link one owner to one member, so every query keeps the row with the least key of each pair, through a grouped subquery on the row table. A native `belongsToMany` still lists a duplicate once per row.
- The stored key takes several forms: either case of a UUID, or a wire id. A page of members groups its rows by the id column, by its lower case, or by a `CASE` over each member's forms.
- A filter compares columns, and SQL can't decode a wire id. For a member type with an id encoder, the filter first reads the distinct ids that match no key from the rows of the owners it admits, decodes them in PHP and adds the members as one `IN` list. A type with no encoder runs no extra query.
- That list binds a value per member linked by a wire id, so a filter matching more of them than the database's parameter limit, 65,535 on MySQL and PostgreSQL, fails. Splitting the list would not help, since every part is in the same statement. An application with that many stores the key.
- The global scopes of the row model apply from both ends, so a soft-deleted link row is missing from both.

## Considered options

- Asking for a native `morphToMany` on the model: it repeats the row class, the columns and the type map, resolves the alias through the morph map instead of the `typeMap`, and matches one form of the key.
- Pairing each stored wire id with its key inside the `EXISTS`: every member is compared with every pair for every row, which took 12 seconds for 2,000 ids on SQLite.
- Querying the link rows and loading their owners afterwards: a scope that hides an owner would leave pages short and counts wrong.
