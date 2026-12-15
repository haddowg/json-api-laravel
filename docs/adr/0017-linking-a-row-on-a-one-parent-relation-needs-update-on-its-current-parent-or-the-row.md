# Linking a row on a one-parent relation needs update on its current parent or the row

On a relation whose foreign key is on the related row (`HasMany`, `HasOne` and their morph variants), adding a row to a parent also takes it from whoever holds it, so checking only the URL parent's `update` let a client take rows from parents it couldn't touch. An add or replace that moves a row passes when the caller passes the relation's mutate ability (or the type's `update` policy) for the parent the row leaves, or the related type's `update` policy for the row: either is what the caller would need to make the same change directly. A row no parent holds needs `update` on the row, and a parent of another type, which a polymorphic relation can name, answers to its own type's `update`. With no policy every check passes, and the bundle applies the same rule.

## Considered Options

Requiring `update` on the parent the row leaves, whatever the relation declares, refused a caller the relation's own ability lets remove that row at the parent's relationship endpoint, and allowed one it refuses there.
