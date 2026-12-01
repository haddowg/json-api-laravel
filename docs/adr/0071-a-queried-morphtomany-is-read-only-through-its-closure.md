# A queried MorphToMany is read only through its closure

A `MorphToMany` declared with `queriedBy()` is routed through every identified-relation path, but each one that reads a page hands core's `LinkRowQuery` to the closure instead of narrowing it and querying link rows, and neither the include batcher nor the request-scoped linkage reads anything for it. A parent's document needs no linkage and a write's echo comes from the closure, so the Eloquent and in-memory providers never take part and serve the relation exactly as the Symfony bundle does.
