# A computed relation is lazy until something asks for it

A to-many or `HasOne` declared with `extractUsing()` and no Eloquent relation method behind it counted as loaded, on the reasoning that its closure's result is its whole value, so every read of the parent ran the closure and rendered the linkage. The closure can be as costly as any query, no declaration turned it off, and lazy is already the default for every other such relation. The Eloquent load state now reports it unloaded, so it renders links only until it is included or declared `withData()`, as in the Symfony bundle. A write through its `fillUsing()` hook is noted beside the relations the persister stores, because nothing on the model shows the hook wrote it, and that write's response renders the linkage.

## Consequences

- An application that relied on the linkage rendering unasked declares the relation `withData()`. The generated document already leaves `data` optional on a relation without it.
- A computed relation with no links to render still renders its data, which is core's rule. One named after an Eloquent relation still follows `relationLoaded()`, except in the response to a write its hook made, which renders the linkage.
