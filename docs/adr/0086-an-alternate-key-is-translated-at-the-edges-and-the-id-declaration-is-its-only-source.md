# An alternate key is translated at the edges, and the Id declaration is its only source

A type whose `Id` reads a column other than its model's `getKeyName()` keeps the primary key for every join, foreign key, stored morph pair, paging query and cursor tiebreak, and the Eloquent layer translates to and from the alternate key only where a wire id enters or leaves: lookups, id filters and sorts, linkage, includes and writes. A `belongsTo` rendered for its linkage alone renders from one `SELECT key, alternate key` per relation per page through the relation method's own query, its constraints and the related model's global scopes included, rather than loading each target, and full rows load only when the document reads past the id. The `Id` declaration decides the column and the package never reads `getRouteKeyName()`, since a route key is a URL-binding choice an application may make for its own controllers; `jsonapi:optimize` warns when the two disagree, and uniqueness stays a documented requirement because Eloquent has no schema metadata to check it against.

## Considered options

- Reading `getRouteKeyName()` as the alternate key: it would change the lookup column of every model that customises its route key for other reasons, silently, and differ from the bundle, which has no equivalent.
- Keying storage by the alternate key: every foreign key and index would move onto a wider, client-chosen value.
