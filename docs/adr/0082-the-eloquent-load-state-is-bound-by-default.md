# The Eloquent load state is bound by default

The package used a relationship load state only when the application bound `RelationshipLoadStateInterface`, and nothing told it to, so a default install counted every relation as loaded and rendered every to-many's linkage on every read, one batched query per relation, while the Symfony bundle rendered links only. The service provider now binds `EloquentRelationshipLoadState` unless the application bound one first: a to-many of an Eloquent model renders links only until it is included, declared `withData()`, loaded on the model or written by the same request. Binding `EveryRelationLoaded` restores the old rendering.

## Consequences

- Every relation of a model that isn't Eloquent counts as loaded. So did a relation computed by `extractUsing()` with no Eloquent relation method, until [ADR 0087](0087-a-computed-relation-is-lazy-until-something-asks-for-it.md). A relation read through a foreign key stays lazy whatever serves its parent, as in the bundle.
- The persister unsets a relation once it is stored, so it notes each to-many a write set and the load state reads the note. The response to that write renders the linkage, which a default install always did.
- `HasOne` is lazy here and reads `relationLoaded()`. The bundle applies the same rule to what Doctrine holds. Doctrine loads the inverse side of a one-to-one as it hydrates the parent, so a `HasOne` over that side always renders there, and renders links only here until something loads it.
