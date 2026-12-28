# Changelog

## [2.35.2](https://github.com/haddowg/json-api-laravel/compare/v2.35.1...v2.35.2) (2026-12-28)


### Bug Fixes

* answer 400 to a cursor value the database refuses ([#422](https://github.com/haddowg/json-api-laravel/issues/422)) ([06afc33](https://github.com/haddowg/json-api-laravel/commit/06afc33dd00c7f45b1d02b5ae602d6c202b9a95e))
* carry a column's stored value in every cursor ([#419](https://github.com/haddowg/json-api-laravel/issues/419)) ([3e111f3](https://github.com/haddowg/json-api-laravel/commit/3e111f3f51f0a5d54b9b0db6b0e34e895d4aaae3))

## [2.35.1](https://github.com/haddowg/json-api-laravel/compare/v2.35.0...v2.35.1) (2026-12-28)


### Bug Fixes

* walk cursor pages sorted by any date, time or interval column ([#417](https://github.com/haddowg/json-api-laravel/issues/417)) ([47afc4e](https://github.com/haddowg/json-api-laravel/commit/47afc4ef02a5a8fd9364383952b04f1ca67e1818))


### Performance Improvements

* reuse the parsed document between schema conformance assertions ([#420](https://github.com/haddowg/json-api-laravel/issues/420)) ([68e9f44](https://github.com/haddowg/json-api-laravel/commit/68e9f4424cea20d4ed90bfdbb355b30e4d0e63b0))

## [2.35.0](https://github.com/haddowg/json-api-laravel/compare/v2.34.2...v2.35.0) (2026-12-23)


### Features

* apply a field's default before a create is validated ([#415](https://github.com/haddowg/json-api-laravel/issues/415)) ([3b5d496](https://github.com/haddowg/json-api-laravel/commit/3b5d496f59d93bd9f50e9be13703f706def694bb))


### Miscellaneous Chores

* match the bundle example's create defaults in the workbench ([#413](https://github.com/haddowg/json-api-laravel/issues/413)) ([9b4af3d](https://github.com/haddowg/json-api-laravel/commit/9b4af3db5edce6a27a8b311b36f1ff9edf88a747))

## [2.34.2](https://github.com/haddowg/json-api-laravel/compare/v2.34.1...v2.34.2) (2026-12-23)


### Bug Fixes

* render a relation its fill hook wrote in the write's response ([#411](https://github.com/haddowg/json-api-laravel/issues/411)) ([0144d49](https://github.com/haddowg/json-api-laravel/commit/0144d49405554da7224bc660ab24af6761585845))

## [2.34.1](https://github.com/haddowg/json-api-laravel/compare/v2.34.0...v2.34.1) (2026-12-23)


### Bug Fixes

* leave a computed relation's data out until something asks for it ([#409](https://github.com/haddowg/json-api-laravel/issues/409)) ([bc832b6](https://github.com/haddowg/json-api-laravel/commit/bc832b68f2485fd118ee7f3efe93d910aa7de7a3))

## [2.34.0](https://github.com/haddowg/json-api-laravel/compare/v2.33.0...v2.34.0) (2026-12-22)


### Features

* add self-applying Eloquent sorts, WhereMatches and WhereColumn ([#403](https://github.com/haddowg/json-api-laravel/issues/403)) ([37e5ec5](https://github.com/haddowg/json-api-laravel/commit/37e5ec5e92c225f37b0639f5052799fc9e6af92f))
* look an alternate-key id up by its own column ([#404](https://github.com/haddowg/json-api-laravel/issues/404)) ([8312702](https://github.com/haddowg/json-api-laravel/commit/83127022a486743073600e0b33a3a3190dd4dd9a))


### Bug Fixes

* sort null as the largest value on every Eloquent page ([#405](https://github.com/haddowg/json-api-laravel/issues/405)) ([84f5244](https://github.com/haddowg/json-api-laravel/commit/84f5244f4a058cf9cff8242c567924745af1ead5))


### Miscellaneous Chores

* keep generated SQL alias stems distinct ([#408](https://github.com/haddowg/json-api-laravel/issues/408)) ([95b3e69](https://github.com/haddowg/json-api-laravel/commit/95b3e69e9471ec0e0b0ecff1dac6dd6c7471840e))
* keep new examples out of real applications' domains ([#401](https://github.com/haddowg/json-api-laravel/issues/401)) ([fd9481e](https://github.com/haddowg/json-api-laravel/commit/fd9481e20cd89692cd42b00956b8dbf2e7e7e285))

## [2.33.0](https://github.com/haddowg/json-api-laravel/compare/v2.32.1...v2.33.0) (2026-12-20)


### Features

* describe relation writes and self links as the server serves them ([#398](https://github.com/haddowg/json-api-laravel/issues/398)) ([6bc03ba](https://github.com/haddowg/json-api-laravel/commit/6bc03ba3c26a9934fe959cfc613ffed8f293859f))


### Bug Fixes

* send a create's Location only when the type serves its fetch-one ([#399](https://github.com/haddowg/json-api-laravel/issues/399)) ([2b646b4](https://github.com/haddowg/json-api-laravel/commit/2b646b4532ce83e6c939f26514ab034bc97f9096))

## [2.32.1](https://github.com/haddowg/json-api-laravel/compare/v2.32.0...v2.32.1) (2026-12-16)


### Bug Fixes

* judge an update-only rule only on a value the update sends ([381a488](https://github.com/haddowg/json-api-laravel/commit/381a4889cbe89e3a6092c1902c74d59d48a85d08))

## [2.32.0](https://github.com/haddowg/json-api-laravel/compare/v2.31.0...v2.32.0) (2026-12-16)


### Features

* dispatch BeforeMemberMoveEvent when a write gives a row a new parent ([#388](https://github.com/haddowg/json-api-laravel/issues/388)) ([b53a960](https://github.com/haddowg/json-api-laravel/commit/b53a9604e3010fa597708d0bdc868ba76699e33b))
* let a server reject a read-only relationship in a write body ([#387](https://github.com/haddowg/json-api-laravel/issues/387)) ([0c9085f](https://github.com/haddowg/json-api-laravel/commit/0c9085f312ef36a3e1f52981f981e72d513165bf))
* refuse a write that would move a member that may not change parent ([#389](https://github.com/haddowg/json-api-laravel/issues/389)) ([8b4452b](https://github.com/haddowg/json-api-laravel/commit/8b4452b06378adca65e1da7ca602d106926c4b58))


### Bug Fixes

* bind the Eloquent load state by default ([1831a4f](https://github.com/haddowg/json-api-laravel/commit/1831a4f8a011dd24b1902dbd199a59bc04a7d532))
* drop unreferenced schemas after the build-time decorators ([#394](https://github.com/haddowg/json-api-laravel/issues/394)) ([973d13e](https://github.com/haddowg/json-api-laravel/commit/973d13e5a00ee8f0c40d69d7de63e6fd268b7157))
* point a relationship refusal at the linkage in a relationship endpoint's body ([#393](https://github.com/haddowg/json-api-laravel/issues/393)) ([4bed729](https://github.com/haddowg/json-api-laravel/commit/4bed72996f6c8b3def31f856a5826b5d1d207394))

## [2.31.0](https://github.com/haddowg/json-api-laravel/compare/v2.30.0...v2.31.0) (2026-12-14)


### Features

* leave types a batch can't write out of the Atomic Operations schemas; a type whose persister isn't transactional, or declared #[AsJsonApiResource(atomic: false)], drops out of the atomic schemas, and atomic: false also refuses a batch naming it with 403 ATOMIC_OPERATIONS_NOT_SUPPORTED ([8a8ed10](https://github.com/haddowg/json-api-laravel/commit/8a8ed10a36a40fea7708b75ec132dd6d2681e3b4))
* let fillUsing() write a MorphToMany declared with identifiedByRows(); a fill hook now owns every write of such a relation, a foreign-key relation with a fill hook is now written by the hook instead of through its key, relations written by a fill hook or identified MorphToManys no longer advertise REMOVAL_PROHIBITED or FULL_REPLACEMENT_PROHIBITED, and move checks now run for relations a fill hook writes, judged against the request's linkage ([4e4b65b](https://github.com/haddowg/json-api-laravel/commit/4e4b65bcaa5220e4e17ea0f0f92d44e6628583b0))


### Bug Fixes

* decide a polymorphic related endpoint's includes from the relation's types; a MorphTo related endpoint over several types now recognises a nested include any of its types declares while holding the target to its own type's safeguards, and a MorphToMany related page applies every type's allowed and excluded include paths and the smallest of their maximum include depths ([5b6e632](https://github.com/haddowg/json-api-laravel/commit/5b6e632b58bd78aaa624ab52b20dcc6e56bf3122))
* guard every type of an identified relation with its own read check; an identified MorphTo that declares its own read permission now loads its targets for linkage on every type, and a target no row holds renders as null instead of its stored pair ([98c6969](https://github.com/haddowg/json-api-laravel/commit/98c6969bcc5144f8668a8b1ab09074f1e97e22fb))
* refuse an array for a filter that takes a single value; a list or keyed array sent to such a filter now answers 400 FILTER_VALUE_INVALID instead of filtering on the array ([3a0a142](https://github.com/haddowg/json-api-laravel/commit/3a0a1425c4592196877cb90d44aea92040570f6f))
* write relationships after the before-save hooks; every relationship write, including syncs, positions and foreign keys, now reaches the database after the before-save and before-update hooks and the relationship endpoint's checks, so hooks, policies and entity constraints read the database as it was, and a constraint that queries storage for the new state belongs in before-commit validation ([8015523](https://github.com/haddowg/json-api-laravel/commit/80155235f2848e4bd4193780dcc7800fb28d3e31))

## [2.30.0](https://github.com/haddowg/json-api-laravel/compare/v2.29.1...v2.30.0) (2026-12-13)


### Features

* validate entities before a write commits ([#374](https://github.com/haddowg/json-api-laravel/issues/374)) ([2e373c9](https://github.com/haddowg/json-api-laravel/commit/2e373c98a825e63316e272012976aa983f484ea3))

## [2.29.1](https://github.com/haddowg/json-api-laravel/compare/v2.29.0...v2.29.1) (2026-12-11)


### Bug Fixes

* refuse a versioned UUID without the RFC variant ([#371](https://github.com/haddowg/json-api-laravel/issues/371)) ([21d6bc3](https://github.com/haddowg/json-api-laravel/commit/21d6bc333148d7113295b73ba0ddd3a3185f8e64))
* validate any-version UUIDs as strictly as the bundle ([#373](https://github.com/haddowg/json-api-laravel/issues/373)) ([105a024](https://github.com/haddowg/json-api-laravel/commit/105a0240a4a837200cdfc3a54a7b1abaf7e78a56))

## [2.29.0](https://github.com/haddowg/json-api-laravel/compare/v2.28.0...v2.29.0) (2026-12-10)


### Features

* let a filter or sort arm implement JoinsWithoutRepeatingRows so the keys query skips DISTINCT for its joins ([379a11b](https://github.com/haddowg/json-api-laravel/commit/379a11b5d98af717567e9a916b3e6ee7c211130f))
* read Eloquent list pages by key, then load the rows by key, so a sort never carries whole rows past MySQL's sort buffer; each list page runs one more query ([379a11b](https://github.com/haddowg/json-api-laravel/commit/379a11b5d98af717567e9a916b3e6ee7c211130f))


### Bug Fixes

* keep a model's default withCount subselects off the keys query unless the read sorts by them ([379a11b](https://github.com/haddowg/json-api-laravel/commit/379a11b5d98af717567e9a916b3e6ee7c211130f))
* keep a sort refusal on in-memory reads under a default sort ([#370](https://github.com/haddowg/json-api-laravel/issues/370)) ([91288df](https://github.com/haddowg/json-api-laravel/commit/91288dfe15815206f55113ecdb57e45f32de99ee))
* mint a custom keyset sort's cursor from its SQL expression's value rather than keysetValue() ([379a11b](https://github.com/haddowg/json-api-laravel/commit/379a11b5d98af717567e9a916b3e6ee7c211130f))
* number distinct keys per parent in windowed includes, so a join that repeats rows can't repeat a resource on an included page; a counted include takes its total from the window ([379a11b](https://github.com/haddowg/json-api-laravel/commit/379a11b5d98af717567e9a916b3e6ee7c211130f))
* order tied rows by key on the in-memory provider's sorted foreign-key reads, as the Eloquent provider does ([733c649](https://github.com/haddowg/json-api-laravel/commit/733c649a57757a6211164673bf86ce1542ba9e97))
* return a list with no sort in key order, and order rows with equal sort values by key on offset pages ([379a11b](https://github.com/haddowg/json-api-laravel/commit/379a11b5d98af717567e9a916b3e6ee7c211130f))

## [2.28.0](https://github.com/haddowg/json-api-laravel/compare/v2.27.0...v2.28.0) (2026-12-08)


### Features

* batch-load the relations a computed relation reads; when a document level renders a computed (extractUsing()) relation, the level's Eloquent models get relationship autoloading, so a closure's lazy relation read loads for the whole level in one query. Autoloading stays on for the rest of the request and batches other lazy relation reads on those models, a batched read is not reported by preventLazyLoading, and a lazy relation a closure autoloaded now renders its linkage. illuminate/* now requires ^12.10 || ^13.0 ([4dc2bff](https://github.com/haddowg/json-api-laravel/commit/4dc2bff486402ecc2b2ceed31607c1fbb9122911))
* let a custom persister declare which write refusals it can raise; EloquentDataPersister::canMissLinkage() now takes the type first, so a subclass that overrides it with the old one-argument signature must widen its parameters ([a34401a](https://github.com/haddowg/json-api-laravel/commit/a34401adedd1428a72d295374f7800b1f63b6f15))
* read each computed closure once per parent per request on every read path, and skip it for a relation the caller may not read ([4dc2bff](https://github.com/haddowg/json-api-laravel/commit/4dc2bff486402ecc2b2ceed31607c1fbb9122911))


### Bug Fixes

* build on core 2.32 and expect its required identifier meta ([#364](https://github.com/haddowg/json-api-laravel/issues/364)) ([1c09b82](https://github.com/haddowg/json-api-laravel/commit/1c09b822dc2b055cc546f8879ed9bdc53ac86bf0))
* build the windowed result from linkage that is never empty ([#358](https://github.com/haddowg/json-api-laravel/issues/358)) ([8f41275](https://github.com/haddowg/json-api-laravel/commit/8f412759fc2b3915d853dc0a2ca3e310fd69ac83))
* refuse a trailing newline in pattern-constrained values; a value with a trailing newline that used to pass a pattern() or a pattern-checked filter is now refused (422 or 400), patterns count characters rather than bytes, and a value that isn't valid UTF-8 fails the pattern ([993f1ce](https://github.com/haddowg/json-api-laravel/commit/993f1ce884dade98a0f8fb844b52a5058a5b6bc0))
* render a computed to-many with a default sort in that order on Eloquent ([4dc2bff](https://github.com/haddowg/json-api-laravel/commit/4dc2bff486402ecc2b2ceed31607c1fbb9122911))
* trim only spaces and tabs from set filter members; a set filter member with a newline is now refused rather than trimmed ([899ffdf](https://github.com/haddowg/json-api-laravel/commit/899ffdf436fbfc40de83c103243604ed44f614ea))


### Miscellaneous Chores

* pin the bundle's documents to 2.28.0 ([#365](https://github.com/haddowg/json-api-laravel/issues/365)) ([f1fe94b](https://github.com/haddowg/json-api-laravel/commit/f1fe94bc6ee9a4d17ea5eb84880cdfbeac7e078e))

## [2.27.0](https://github.com/haddowg/json-api-laravel/compare/v2.26.0...v2.27.0) (2026-12-02)


### Features

* declare which relationships the authorization layer can withhold; a withData() or identified to-many relation that no caller can be refused now requires data in the OpenAPI document, which moves the document to generator contract 50 ([e3cc360](https://github.com/haddowg/json-api-laravel/commit/e3cc360237bd96e05519cd18dbb55ce86f81abef))
* serve a queriedBy() MorphToMany through its closure ([e3cc360](https://github.com/haddowg/json-api-laravel/commit/e3cc360237bd96e05519cd18dbb55ce86f81abef))


### Bug Fixes

* advertise include paths through a relation loop up to two re-entries; existing applications with relation loops now advertise more include paths in their OpenAPI documents, up to two re-entries of each type within the include depth cap ([e3cc360](https://github.com/haddowg/json-api-laravel/commit/e3cc360237bd96e05519cd18dbb55ce86f81abef))

## [2.26.0](https://github.com/haddowg/json-api-laravel/compare/v2.25.0...v2.26.0) (2026-11-28)


### Features

* declare supportsPivot, fetchRelatedPivotCollection and fetchRelatedPivotMap on PivotAwareProviderInterface as the bundle does, which a custom provider implementing it must now add ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* deprecate QueriesPivotColumnsInterface with the Eloquent provider's queriesPivotColumns and pivotMapOf, which the package no longer consults; filter, sort and page by pivot fields through supportsPivot and fetchRelatedPivotCollection ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* pass the served parent type first to fetchRelatedPivotMap, a signature change a custom PivotAwareProviderInterface implementation must follow ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))


### Bug Fixes

* fail the boot and jsonapi:optimize for a relation with stored pivot fields whose Eloquent parent model's relation method is not a belongsToMany ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* fail the boot and jsonapi:optimize for a relation with stored pivot fields whose related provider doesn't implement PivotAwareProviderInterface ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* fail the render with a reported 500 for a member of a stored pivot relation that has no pivot row ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* find a pivot row whose provider keys it by the stored id behind an id encoder ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* match a uuid-shaped value in either case on Where, WhereIn and WhereNotIn over a plain column ([15d7989](https://github.com/haddowg/json-api-laravel/commit/15d7989764344c0a79e0cb7503d86b401b51422e))
* name the relation and the parent's provider when the Eloquent provider is asked for the pivot rows of a parent that isn't an Eloquent model ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* read stored pivot values from the related type's provider on the related and relationship endpoints, as a document's linkage does ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* render an empty meta.pivot object for a member whose every pivot field is hidden ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))
* store pivot rows in the in-memory provider and render their stored fields on every path ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))


### Performance Improvements

* skip the profile window for a relation the sparse fieldset leaves out ([80bee3b](https://github.com/haddowg/json-api-laravel/commit/80bee3bc50d40c813f78a6077ed3f1619086389c))


### Miscellaneous Chores

* pin the bundle's documents to 2.26.0 ([#349](https://github.com/haddowg/json-api-laravel/issues/349)) ([f8a42d5](https://github.com/haddowg/json-api-laravel/commit/f8a42d51142a1366d453ab04e5e159223d500bbc))

## [2.25.0](https://github.com/haddowg/json-api-laravel/compare/v2.24.0...v2.25.0) (2026-11-27)


### Features

* a belongsToMany that names a pivot side in through which its Eloquent relation does not key now fails route registration and jsonapi optimize ([4bda5ae](https://github.com/haddowg/json-api-laravel/commit/4bda5ae9882fb953a698e8e108f5007dbcbae657))
* read a custom provider's stored pivots on includes through PivotAwareProviderInterface ([d05b7c4](https://github.com/haddowg/json-api-laravel/commit/d05b7c457fa6eeb3a5c3b067a35889b217ad1c39))


### Bug Fixes

* an in-memory to-many now removes a member whose id is an object and no longer duplicates one that is added again ([4bda5ae](https://github.com/haddowg/json-api-laravel/commit/4bda5ae9882fb953a698e8e108f5007dbcbae657))
* find a uuid-shaped id in either case on every lookup by id, filter, write and atomic operation ([2958a83](https://github.com/haddowg/json-api-laravel/commit/2958a830accacb1569614b76f32e330f5d2f652d))
* forward a pivot member's resolver, links, self-link toggle and nested fieldsets ([d05b7c4](https://github.com/haddowg/json-api-laravel/commit/d05b7c457fa6eeb3a5c3b067a35889b217ad1c39))
* keep a notSparseField pivot relation in the document when fields leaves it out ([7f34c90](https://github.com/haddowg/json-api-laravel/commit/7f34c907d77f8bce8a7e281e299c38d0771fb8a1))
* load an action's 202 job resource relations through the include walk like a read ([7f34c90](https://github.com/haddowg/json-api-laravel/commit/7f34c907d77f8bce8a7e281e299c38d0771fb8a1))
* match a pivot batch read to parents whose key is behind a value-object cast ([d05b7c4](https://github.com/haddowg/json-api-laravel/commit/d05b7c457fa6eeb3a5c3b067a35889b217ad1c39))
* match a pivot or child row whose foreign key holds its parent key in another case on the package's eager loads ([2958a83](https://github.com/haddowg/json-api-laravel/commit/2958a830accacb1569614b76f32e330f5d2f652d))
* render a uuid-shaped id with no encoder in lower case in every provider map, count and pivot map ([2958a83](https://github.com/haddowg/json-api-laravel/commit/2958a830accacb1569614b76f32e330f5d2f652d))
* render an included identifiedBy MorphTo or MorphToMany whose target keys are stored in capitals ([2958a83](https://github.com/haddowg/json-api-laravel/commit/2958a830accacb1569614b76f32e330f5d2f652d))
* render meta.pivot on custom action responses and their included resources at every include depth ([7f34c90](https://github.com/haddowg/json-api-laravel/commit/7f34c907d77f8bce8a7e281e299c38d0771fb8a1))
* render pivot meta on included pivot relations at every depth ([d05b7c4](https://github.com/haddowg/json-api-laravel/commit/d05b7c457fa6eeb3a5c3b067a35889b217ad1c39))
* render pivot meta on the includes of related endpoint, polymorphic page, write and atomic responses ([d05b7c4](https://github.com/haddowg/json-api-laravel/commit/d05b7c457fa6eeb3a5c3b067a35889b217ad1c39))
* render pivots below a MorphTo or MorphToMany declared with identifiedBy when its types encode their ids ([7f34c90](https://github.com/haddowg/json-api-laravel/commit/7f34c907d77f8bce8a7e281e299c38d0771fb8a1))
* write a MorphTo declared with identifiedByColumns through update and the relationship endpoint ([2958a83](https://github.com/haddowg/json-api-laravel/commit/2958a830accacb1569614b76f32e330f5d2f652d))


### Miscellaneous Chores

* pin the bundle's documents to 2.24.0 ([#339](https://github.com/haddowg/json-api-laravel/issues/339)) ([c2a0c07](https://github.com/haddowg/json-api-laravel/commit/c2a0c07122ba394550f06c700c42a654b6f4ce1f))
* pin the bundle's documents to 2.25.0 ([#345](https://github.com/haddowg/json-api-laravel/issues/345)) ([0476e1a](https://github.com/haddowg/json-api-laravel/commit/0476e1a26253f6270ffd4aa3895ade1e8d558982))

## [2.24.0](https://github.com/haddowg/json-api-laravel/compare/v2.23.1...v2.24.0) (2026-11-24)


### Features

* list a related read's collection gates as additional gates in the catalogue ([#335](https://github.com/haddowg/json-api-laravel/issues/335)) ([c4bfb9e](https://github.com/haddowg/json-api-laravel/commit/c4bfb9e879a89ffdb2db6e0bdd07b9131b38413c))
* support a HasMany, HasOne, MorphMany or MorphOne whose foreign key names a MorphTo identified by columns or a native morphTo, checking the type column too ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))


### Bug Fixes

* convert keys between their wire, PHP and stored forms on every Eloquent path ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))
* judge a to-many related read in the catalogue by every gate its endpoint applies ([#333](https://github.com/haddowg/json-api-laravel/issues/333)) ([9ae74c7](https://github.com/haddowg/json-api-laravel/commit/9ae74c7f8602b64dc55d3530358e6bf47fe88a02))
* match a polymorphic id whatever form it is stored in and however its target keeps its key ([#336](https://github.com/haddowg/json-api-laravel/issues/336)) ([d4f4270](https://github.com/haddowg/json-api-laravel/commit/d4f4270e6e18b2ad9657a87c5ce17736f1f13317))
* match nothing instead of failing on PostgreSQL when a filter value can't be an integer or uuid ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))
* no longer resolve a non-canonical integer id such as 01 on a read, matching writes ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))
* refuse at warm-up a foreign key naming the bare id or type field of a polymorphic relation, which existing applications must change to name the MorphTo ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))
* render a uuid-shaped stored polymorphic id in lower case and match it stored in either case ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))
* stop a foreign key naming a native morphTo from reading rows of another type that share an id ([decd5e3](https://github.com/haddowg/json-api-laravel/commit/decd5e31b35d46283685f89e89a9084c7e423a1f))
* treat a malformed UUID or ULID as a missing row instead of sending it to the database ([#337](https://github.com/haddowg/json-api-laravel/issues/337)) ([51b115a](https://github.com/haddowg/json-api-laravel/commit/51b115a2e5ad923cf5947b1191f0e9e9eb9bebf1))

## [2.23.1](https://github.com/haddowg/json-api-laravel/compare/v2.23.0...v2.23.1) (2026-11-24)


### Bug Fixes

* refuse a write that leaves out or empties a required relationship ([#330](https://github.com/haddowg/json-api-laravel/issues/330)) ([6146014](https://github.com/haddowg/json-api-laravel/commit/61460141c66278cda4bf2fd8b16cfc8f470ef63b))

## [2.23.0](https://github.com/haddowg/json-api-laravel/compare/v2.22.2...v2.23.0) (2026-11-23)


### Features

* report every bad date with core's translatable message for its kind ([#327](https://github.com/haddowg/json-api-laravel/issues/327)) ([b4c48f7](https://github.com/haddowg/json-api-laravel/commit/b4c48f7d70f105905c17c40a6d6326d012c92974))

## [2.22.2](https://github.com/haddowg/json-api-laravel/compare/v2.22.1...v2.22.2) (2026-11-23)


### Bug Fixes

* answer a malformed range filter value with the range's own single error ([#326](https://github.com/haddowg/json-api-laravel/issues/326)) ([d71f288](https://github.com/haddowg/json-api-laravel/commit/d71f28889bdf113900d55d9e7041409affa9bdaf))

## [2.22.1](https://github.com/haddowg/json-api-laravel/compare/v2.22.0...v2.22.1) (2026-11-23)


### Bug Fixes

* refuse a range filter value that is not an object of its bounds ([#324](https://github.com/haddowg/json-api-laravel/issues/324)) ([7b92033](https://github.com/haddowg/json-api-laravel/commit/7b92033a6cae9bd2e8faa41f596a8bb15244bbc6))

## [2.22.0](https://github.com/haddowg/json-api-laravel/compare/v2.21.1...v2.22.0) (2026-11-21)


### Features

* narrow an object attribute to the keys a nested fieldset names ([26cdaf5](https://github.com/haddowg/json-api-laravel/commit/26cdaf596f6aab578dadf6a0ba946c85e76cd4e5))
* run filters and sorts that reach through relations ([26cdaf5](https://github.com/haddowg/json-api-laravel/commit/26cdaf596f6aab578dadf6a0ba946c85e76cd4e5))
* run pivot segments in paths that reach through relations ([26cdaf5](https://github.com/haddowg/json-api-laravel/commit/26cdaf596f6aab578dadf6a0ba946c85e76cd4e5))
* type the in-memory provider's closures on the class of its rows ([#312](https://github.com/haddowg/json-api-laravel/issues/312)) ([1e4decd](https://github.com/haddowg/json-api-laravel/commit/1e4decdcf45451835969023ae769ec665f6342bc))
* validate and fill typed request and resource object meta ([26cdaf5](https://github.com/haddowg/json-api-laravel/commit/26cdaf596f6aab578dadf6a0ba946c85e76cd4e5))


### Bug Fixes

* cast a pivot value for the write that creates or keeps its row ([#311](https://github.com/haddowg/json-api-laravel/issues/311)) ([0e8afcd](https://github.com/haddowg/json-api-laravel/commit/0e8afcd02119f803b4e46af9a62f3d9838305095))
* check the relationships and pivot values an action's input document carries ([9357f47](https://github.com/haddowg/json-api-laravel/commit/9357f471394974db209f1b56bf18f193cad29f79))
* compare an action's input membership with the resource it was called on ([#315](https://github.com/haddowg/json-api-laravel/issues/315)) ([6194af3](https://github.com/haddowg/json-api-laravel/commit/6194af3cdaada46b3e0dadac65eb38978d4a8696))
* compare and store each written number in its field's type ([9357f47](https://github.com/haddowg/json-api-laravel/commit/9357f471394974db209f1b56bf18f193cad29f79))
* declare the relation parameter on every documentMeta implementation ([#320](https://github.com/haddowg/json-api-laravel/issues/320)) ([28f4890](https://github.com/haddowg/json-api-laravel/commit/28f489016fa3ac356649afd3b3de1e21aab6775b))
* guard the warmer's action loop with a null check on the registry ([#310](https://github.com/haddowg/json-api-laravel/issues/310)) ([4081915](https://github.com/haddowg/json-api-laravel/commit/408191570bceda65b68f464e27729a8e17cf7663))
* hold the related models in an action input's relationships ([#314](https://github.com/haddowg/json-api-laravel/issues/314)) ([503d51c](https://github.com/haddowg/json-api-laravel/commit/503d51c3c0955e59168e9cdd91cd520612955556))
* keep the fraction of every whole float in a served or exported document ([#317](https://github.com/haddowg/json-api-laravel/issues/317)) ([8541977](https://github.com/haddowg/json-api-laravel/commit/85419770bd5a74a7d1c9ddf6c67d4b6ba13e973b))
* leave a foreign-key to-many to the handler when an action input has nowhere to hold it ([#318](https://github.com/haddowg/json-api-laravel/issues/318)) ([632d76d](https://github.com/haddowg/json-api-laravel/commit/632d76dc3c864c31e8a5128749298db31edc1b76))
* leave the membership of an action input a factory builds to the factory or handler ([#319](https://github.com/haddowg/json-api-laravel/issues/319)) ([96dcf9a](https://github.com/haddowg/json-api-laravel/commit/96dcf9adec29fbeb865415142bf2e26ea4a14633))
* load a notSparseField relation the fieldset leaves out ([#299](https://github.com/haddowg/json-api-laravel/issues/299)) ([34395ec](https://github.com/haddowg/json-api-laravel/commit/34395ec15220227edf26cea827ee1a405fd9e263))
* read an action input's locked members as a PATCH of the resource does ([#316](https://github.com/haddowg/json-api-laravel/issues/316)) ([b99c12f](https://github.com/haddowg/json-api-laravel/commit/b99c12fad18940ceec278e6749edc94837447b33))
* refuse filters that reach through relations the caller cannot read ([26cdaf5](https://github.com/haddowg/json-api-laravel/commit/26cdaf596f6aab578dadf6a0ba946c85e76cd4e5))
* serve the workbench's playlist owner read-only on the default server ([26cdaf5](https://github.com/haddowg/json-api-laravel/commit/26cdaf596f6aab578dadf6a0ba946c85e76cd4e5))
* validate a PATCH action's input in the update context ([#300](https://github.com/haddowg/json-api-laravel/issues/300)) ([1965f12](https://github.com/haddowg/json-api-laravel/commit/1965f1206b6f5cb6fcfa3919dca3029a77501126))

## [2.21.1](https://github.com/haddowg/json-api-laravel/compare/v2.21.0...v2.21.1) (2026-11-18)


### Bug Fixes

* let jsonapi:optimize pass a to-many no request reads ([#295](https://github.com/haddowg/json-api-laravel/issues/295)) ([bf52183](https://github.com/haddowg/json-api-laravel/commit/bf52183b6ecb9f6d669c189a9e4fdc1cd567d418))

## [2.21.0](https://github.com/haddowg/json-api-laravel/compare/v2.20.0...v2.21.0) (2026-11-18)


### Features

* fill and check typed top-level document meta ([ca3ba7c](https://github.com/haddowg/json-api-laravel/commit/ca3ba7c99a8e600ea8f1568f64933de65e36149b))
* read and write relations through a foreign key on the related type ([ca3ba7c](https://github.com/haddowg/json-api-laravel/commit/ca3ba7c99a8e600ea8f1568f64933de65e36149b))


### Bug Fixes

* hold client dates to the RFC 3339 shape core accepts ([ca3ba7c](https://github.com/haddowg/json-api-laravel/commit/ca3ba7c99a8e600ea8f1568f64933de65e36149b))
* let jsonapi:optimize accept an identified polymorphic relation ([#289](https://github.com/haddowg/json-api-laravel/issues/289)) ([f2cf502](https://github.com/haddowg/json-api-laravel/commit/f2cf50275a213dd2217632783a80ee85aa923a25))
* read a cursor sort's value from the query, check it at optimize ([#294](https://github.com/haddowg/json-api-laravel/issues/294)) ([ce9e19a](https://github.com/haddowg/json-api-laravel/commit/ce9e19a1f37a07dbd7f896665b6f7451d0cb69f7))

## [2.20.0](https://github.com/haddowg/json-api-laravel/compare/v2.19.0...v2.20.0) (2026-11-16)


### Bug Fixes

* render an included to-many's first page ([0ee1e8c](https://github.com/haddowg/json-api-laravel/commit/0ee1e8c3e489cd2dabc99b985f1de0b1fecd1ca2))

## [2.19.0](https://github.com/haddowg/json-api-laravel/compare/v2.18.0...v2.19.0) (2026-11-16)


### Features

* run the WhereMorph and WhereSet filters ([2b2fa75](https://github.com/haddowg/json-api-laravel/commit/2b2fa757ade1bc99fa0c4cd3249b15552efbd3bf))
* serve singleton resources at their type's path ([2b2fa75](https://github.com/haddowg/json-api-laravel/commit/2b2fa757ade1bc99fa0c4cd3249b15552efbd3bf))


### Bug Fixes

* accept a new model a before hook already saved ([#286](https://github.com/haddowg/json-api-laravel/issues/286)) ([8e2dc24](https://github.com/haddowg/json-api-laravel/commit/8e2dc24cc90778ae4c226a76403a18cfbad0112c))
* check policies before every lifecycle event ([#285](https://github.com/haddowg/json-api-laravel/issues/285)) ([58b110f](https://github.com/haddowg/json-api-laravel/commit/58b110fb1fcaa3fc751f119fc01a27512e51b50d))
* keep a pivot relationship's links on its type's own path ([2b2fa75](https://github.com/haddowg/json-api-laravel/commit/2b2fa757ade1bc99fa0c4cd3249b15552efbd3bf))
* refuse an atomic update whose resource names another id ([2b2fa75](https://github.com/haddowg/json-api-laravel/commit/2b2fa757ade1bc99fa0c4cd3249b15552efbd3bf))
* resolve an atomic update's own lid to its id ([#282](https://github.com/haddowg/json-api-laravel/issues/282)) ([4c1183b](https://github.com/haddowg/json-api-laravel/commit/4c1183b160faeb5bee0c418d2d1188e5d3ed8199))

## [2.18.0](https://github.com/haddowg/json-api-laravel/compare/v2.17.0...v2.18.0) (2026-11-15)


### Features

* run callbacks after a write commits ([#278](https://github.com/haddowg/json-api-laravel/issues/278)) ([90d1dba](https://github.com/haddowg/json-api-laravel/commit/90d1dbaad01f13c438b32fee87868d07010cb075))

## [2.17.0](https://github.com/haddowg/json-api-laravel/compare/v2.16.0...v2.17.0) (2026-11-15)


### Features

* run every single write in one transaction ([#275](https://github.com/haddowg/json-api-laravel/issues/275)) ([4be1aa6](https://github.com/haddowg/json-api-laravel/commit/4be1aa62d0da4c17defa44db782315250bf8fad2))

## [2.16.0](https://github.com/haddowg/json-api-laravel/compare/v2.15.0...v2.16.0) (2026-11-15)


### Bug Fixes

* refuse linkage to a missing resource on every relationship write ([e3dd802](https://github.com/haddowg/json-api-laravel/commit/e3dd8021e2b088a02389ad0e8deefb650a15cad4))

## [2.15.0](https://github.com/haddowg/json-api-laravel/compare/v2.14.1...v2.15.0) (2026-11-14)


### Features

* filter a pivot relation by the pivot row's own associations ([#271](https://github.com/haddowg/json-api-laravel/issues/271)) ([d6e5aa4](https://github.com/haddowg/json-api-laravel/commit/d6e5aa4c70a251d112611b1b8aa35531cbbbcd83))


### Bug Fixes

* filter pivots through belongsTo leaves and encoded keys ([#270](https://github.com/haddowg/json-api-laravel/issues/270)) ([02a629c](https://github.com/haddowg/json-api-laravel/commit/02a629c514d3f04ae02f1e2db9623b9c5df55823))

## [2.14.1](https://github.com/haddowg/json-api-laravel/compare/v2.14.0...v2.14.1) (2026-11-13)


### Bug Fixes

* require core 2.18.1 so relatedQuery filters keep their enum types ([#267](https://github.com/haddowg/json-api-laravel/issues/267)) ([b53be68](https://github.com/haddowg/json-api-laravel/commit/b53be68f6603da6facb05709eed2ba17b3edd159))

## [2.14.0](https://github.com/haddowg/json-api-laravel/compare/v2.13.0...v2.14.0) (2026-11-13)


### Features

* adopt haddowg/json-api 2.18 ([#265](https://github.com/haddowg/json-api-laravel/issues/265)) ([9da7f27](https://github.com/haddowg/json-api-laravel/commit/9da7f2727a1406ceeb07fccec621c02793d68b48))

## [2.13.0](https://github.com/haddowg/json-api-laravel/compare/v2.12.0...v2.13.0) (2026-11-13)


### Features

* read relatedQuery wherever core 2.17 documents it ([#263](https://github.com/haddowg/json-api-laravel/issues/263)) ([4472507](https://github.com/haddowg/json-api-laravel/commit/4472507b1cec9108fc20b71a644ce7b569ac81b6))

## [2.12.0](https://github.com/haddowg/json-api-laravel/compare/v2.11.0...v2.12.0) (2026-11-12)


### Features

* offer each error code only where the package can raise it ([#261](https://github.com/haddowg/json-api-laravel/issues/261)) ([fd4c561](https://github.com/haddowg/json-api-laravel/commit/fd4c5613a109e343ad5d3680709134adcd8892c2))

## [2.11.0](https://github.com/haddowg/json-api-laravel/compare/v2.10.0...v2.11.0) (2026-11-12)


### Features

* adopt haddowg/json-api 2.15 ([#259](https://github.com/haddowg/json-api-laravel/issues/259)) ([aeaeb9f](https://github.com/haddowg/json-api-laravel/commit/aeaeb9f91f24825e130bec7a1580b44dd00c2cee))

## [2.10.0](https://github.com/haddowg/json-api-laravel/compare/v2.9.0...v2.10.0) (2026-11-12)


### Features

* document the trashed filters as presence filters ([ec42915](https://github.com/haddowg/json-api-laravel/commit/ec4291554b7486e2b4455571e274a7658779e186))
* report sort examples and dropped filter defaults ([ec42915](https://github.com/haddowg/json-api-laravel/commit/ec4291554b7486e2b4455571e274a7658779e186))


### Bug Fixes

* count each member's relations on a mixed-type response ([ec42915](https://github.com/haddowg/json-api-laravel/commit/ec4291554b7486e2b4455571e274a7658779e186))
* count the target of a MorphTo related endpoint ([#256](https://github.com/haddowg/json-api-laravel/issues/256)) ([6c71958](https://github.com/haddowg/json-api-laravel/commit/6c719580e19f8d3665a69606e00c588f1b34400a))

## [2.9.0](https://github.com/haddowg/json-api-laravel/compare/v2.8.0...v2.9.0) (2026-11-11)


### Features

* let a relation drop its related type's filter defaults ([#254](https://github.com/haddowg/json-api-laravel/issues/254)) ([08e362c](https://github.com/haddowg/json-api-laravel/commit/08e362c48e56dfdad7416db6ff26915a7109ca21))

## [2.8.0](https://github.com/haddowg/json-api-laravel/compare/v2.7.2...v2.8.0) (2026-11-11)


### Features

* batch reads through a related type's own provider ([#252](https://github.com/haddowg/json-api-laravel/issues/252)) ([88ffad5](https://github.com/haddowg/json-api-laravel/commit/88ffad5644a2eeacc284b177bfcf2c88dc7dda3e))

## [2.7.2](https://github.com/haddowg/json-api-laravel/compare/v2.7.1...v2.7.2) (2026-11-10)


### Bug Fixes

* scope the linkage and includes of an action's response ([#250](https://github.com/haddowg/json-api-laravel/issues/250)) ([1de882f](https://github.com/haddowg/json-api-laravel/commit/1de882f1b10a82db4724afa4463cb3b6c999348e))

## [2.7.1](https://github.com/haddowg/json-api-laravel/compare/v2.7.0...v2.7.1) (2026-11-10)


### Bug Fixes

* never render a provider-read to-many's linkage off the model ([#248](https://github.com/haddowg/json-api-laravel/issues/248)) ([0cde429](https://github.com/haddowg/json-api-laravel/commit/0cde4299caa1133ebbea44a75d39a4b17ed5994c))

## [2.7.0](https://github.com/haddowg/json-api-laravel/compare/v2.6.1...v2.7.0) (2026-11-10)


### Features

* match a list through a relationship path and compare related ids ([#244](https://github.com/haddowg/json-api-laravel/issues/244)) ([55f1c1d](https://github.com/haddowg/json-api-laravel/commit/55f1c1d5bb2f5fb4a1e1dab16180fab3a551bf95))

## [2.6.1](https://github.com/haddowg/json-api-laravel/compare/v2.6.0...v2.6.1) (2026-11-10)


### Bug Fixes

* render withCount=_self_ totals on cursor pages ([#242](https://github.com/haddowg/json-api-laravel/issues/242)) ([6269e43](https://github.com/haddowg/json-api-laravel/commit/6269e435fc7517e9c6c697f0c84162fe91c65383))

## [2.6.0](https://github.com/haddowg/json-api-laravel/compare/v2.5.0...v2.6.0) (2026-11-10)


### Features

* validate Union fields and store their values ([#239](https://github.com/haddowg/json-api-laravel/issues/239)) ([6efed7d](https://github.com/haddowg/json-api-laravel/commit/6efed7d7ba623b3a4ccc7f996702ece9ad46bc24))

## [2.5.0](https://github.com/haddowg/json-api-laravel/compare/v2.4.2...v2.5.0) (2026-11-10)


### Features

* give an identified MorphToMany pivot fields on its link rows ([#235](https://github.com/haddowg/json-api-laravel/issues/235)) ([23a1cce](https://github.com/haddowg/json-api-laravel/commit/23a1cce58bf28e62112cdae61da21797228dd917))
* keep a positioned to-many in the order its linkage sets ([#236](https://github.com/haddowg/json-api-laravel/issues/236)) ([dabef33](https://github.com/haddowg/json-api-laravel/commit/dabef337021981907bb91f08e352c2e34a363480))
* let a to-many relation fix its members with cannotChangeMembership ([#233](https://github.com/haddowg/json-api-laravel/issues/233)) ([c2d531a](https://github.com/haddowg/json-api-laravel/commit/c2d531a2b4596aa6f8a38da3ae81b4982a639df5))
* read a to-many in its relation's default order on every path ([#234](https://github.com/haddowg/json-api-laravel/issues/234)) ([a4447e7](https://github.com/haddowg/json-api-laravel/commit/a4447e7d16d034d97333c0c9017e3acfe77d5cbc))

## [2.4.2](https://github.com/haddowg/json-api-laravel/compare/v2.4.1...v2.4.2) (2026-11-09)


### Bug Fixes

* **validation:** reject write values whose JSON type does not match the field ([#231](https://github.com/haddowg/json-api-laravel/issues/231)) ([aba8267](https://github.com/haddowg/json-api-laravel/commit/aba82670dc6e3903d1d889b9d10e9e9e23667f78))

## [2.4.1](https://github.com/haddowg/json-api-laravel/compare/v2.4.0...v2.4.1) (2026-11-09)


### Bug Fixes

* **validation:** require the core release that validates write-hooked values ([#229](https://github.com/haddowg/json-api-laravel/issues/229)) ([53e1493](https://github.com/haddowg/json-api-laravel/commit/53e14930ae5ff4a04db8f9da86dbab05a27eb6eb))

## [2.4.0](https://github.com/haddowg/json-api-laravel/compare/v2.3.1...v2.4.0) (2026-11-09)


### ⚠ BREAKING CHANGES

* **actions:** require an inputType for document input

### Features

* **actions:** require an inputType for document input ([1ceabcb](https://github.com/haddowg/json-api-laravel/commit/1ceabcbd1cb13dce7222f5bdd30a80a5edd4d293))
* **openapi:** project the identifier meta a relation declares ([#224](https://github.com/haddowg/json-api-laravel/issues/224)) ([d72907e](https://github.com/haddowg/json-api-laravel/commit/d72907e0a881e84765ab3c1fa11c4000ae1c9e0a))
* **pivot:** render computed pivot fields without pivot columns ([#225](https://github.com/haddowg/json-api-laravel/issues/225)) ([c91b0f1](https://github.com/haddowg/json-api-laravel/commit/c91b0f16c87b32b1c923d876211412d5bff01eeb))
* **resources:** add relatedOnly types ([1ceabcb](https://github.com/haddowg/json-api-laravel/commit/1ceabcbd1cb13dce7222f5bdd30a80a5edd4d293))
* support list filters and filter families ([#222](https://github.com/haddowg/json-api-laravel/issues/222)) ([e778026](https://github.com/haddowg/json-api-laravel/commit/e77802648f085a14c8ed74c3227d9c6d2bda2c28))
* validate the members of open objects ([#227](https://github.com/haddowg/json-api-laravel/issues/227)) ([4ecebaa](https://github.com/haddowg/json-api-laravel/commit/4ecebaadc36a4beb2720d6882bb2f33a22a518d9))

## [2.3.1](https://github.com/haddowg/json-api-laravel/compare/v2.3.0...v2.3.1) (2026-11-09)


### Bug Fixes

* **actions:** hide action links the token lacks scopes for ([#220](https://github.com/haddowg/json-api-laravel/issues/220)) ([c5199d7](https://github.com/haddowg/json-api-laravel/commit/c5199d772859fc5d4a364f7c3415bf7f69791c9b))
* **validation:** enforce to-many minItems and maxItems ([#219](https://github.com/haddowg/json-api-laravel/issues/219)) ([4cc4584](https://github.com/haddowg/json-api-laravel/commit/4cc458467649f073ffedd230f80aea8e1bb40fdb))

## [2.3.0](https://github.com/haddowg/json-api-laravel/compare/v2.2.1...v2.3.0) (2026-11-08)


### Features

* let an action declare that it answers 201 Created ([#217](https://github.com/haddowg/json-api-laravel/issues/217)) ([f70d2a5](https://github.com/haddowg/json-api-laravel/commit/f70d2a5499e6a1a2db89257886833a994d6a6e2b))

## [2.2.1](https://github.com/haddowg/json-api-laravel/compare/v2.2.0...v2.2.1) (2026-11-08)


### Bug Fixes

* **atomic:** refuse an href the operation cannot target ([#215](https://github.com/haddowg/json-api-laravel/issues/215)) ([b7e3925](https://github.com/haddowg/json-api-laravel/commit/b7e3925aac46d27ece8cacb1b7eb852e0985d971))

## [2.2.0](https://github.com/haddowg/json-api-laravel/compare/v2.1.0...v2.2.0) (2026-11-08)


### Features

* let collection actions take their type's filters ([#213](https://github.com/haddowg/json-api-laravel/issues/213)) ([eb9bb26](https://github.com/haddowg/json-api-laravel/commit/eb9bb26444bb6653d9a15d5f15221e76cbf24ee6))

## [2.1.0](https://github.com/haddowg/json-api-laravel/compare/v2.0.0...v2.1.0) (2026-11-07)


### Features

* catalogue tagged error sources and scope error codes to the operations that raise them ([#210](https://github.com/haddowg/json-api-laravel/issues/210)) ([fcbb573](https://github.com/haddowg/json-api-laravel/commit/fcbb57320565f729e4060956ea2d175ebc7fae89))

## [2.0.0](https://github.com/haddowg/json-api-laravel/compare/v1.28.0...v2.0.0) (2026-11-07)


### ⚠ BREAKING CHANGES

* the package now requires haddowg/json-api ^2.0. An undeclared attribute in a write body is rejected rather than ignored, and a OneOf that relied on the implicit `type` discriminator must name it.

### Features

* require haddowg/json-api 2.0 ([#208](https://github.com/haddowg/json-api-laravel/issues/208)) ([13908ff](https://github.com/haddowg/json-api-laravel/commit/13908ff9d4da5ff40cb9d3375bee2a9ae6204391))

## [1.28.0](https://github.com/haddowg/json-api-laravel/compare/v1.27.0...v1.28.0) (2026-11-06)


### Features

* mark deprecated types, operations and actions in openapi ([#206](https://github.com/haddowg/json-api-laravel/issues/206)) ([3ae7471](https://github.com/haddowg/json-api-laravel/commit/3ae747197cd3d7c9703bd0d901b1b009c511e9a7))

## [1.27.0](https://github.com/haddowg/json-api-laravel/compare/v1.26.0...v1.27.0) (2026-11-06)


### Features

* serve the OpenAPI document as YAML ([#201](https://github.com/haddowg/json-api-laravel/issues/201)) ([aff2893](https://github.com/haddowg/json-api-laravel/commit/aff2893af14276fba1f86ee0d69f8e5347614edf))


### Bug Fixes

* keep empty lists as lists in exported yaml ([#203](https://github.com/haddowg/json-api-laravel/issues/203)) ([45181f1](https://github.com/haddowg/json-api-laravel/commit/45181f1867d12834f2a922af9f5d97a6beeec7ff))
* let an authored composite constraint skip the translator ([#205](https://github.com/haddowg/json-api-laravel/issues/205)) ([ff7862c](https://github.com/haddowg/json-api-laravel/commit/ff7862c81d9af79ba4104ae86149a7924048bea9))

## [1.26.0](https://github.com/haddowg/json-api-laravel/compare/v1.25.3...v1.26.0) (2026-11-06)


### Features

* key operation extensions by operation name ([#199](https://github.com/haddowg/json-api-laravel/issues/199)) ([66b2d77](https://github.com/haddowg/json-api-laravel/commit/66b2d771e4eea399e4232738f7d5b63e60253e86))

## [1.25.3](https://github.com/haddowg/json-api-laravel/compare/v1.25.2...v1.25.3) (2026-11-05)


### Bug Fixes

* title a 429 error Too Many Requests ([#197](https://github.com/haddowg/json-api-laravel/issues/197)) ([8f1186f](https://github.com/haddowg/json-api-laravel/commit/8f1186f460d9621315088712e09ad5d9cd320fe4))

## [1.25.2](https://github.com/haddowg/json-api-laravel/compare/v1.25.1...v1.25.2) (2026-11-05)


### Bug Fixes

* keep http exception headers on json:api error responses ([#195](https://github.com/haddowg/json-api-laravel/issues/195)) ([4767bf0](https://github.com/haddowg/json-api-laravel/commit/4767bf0bd436bf28bdc012b7f5e06fa53a803fc3))

## [1.25.1](https://github.com/haddowg/json-api-laravel/compare/v1.25.0...v1.25.1) (2026-11-03)


### Bug Fixes

* render json-stored dates inside composite attributes ([#193](https://github.com/haddowg/json-api-laravel/issues/193)) ([9529206](https://github.com/haddowg/json-api-laravel/commit/9529206e1d408ec93cbcfd13385b7ef6b21c7553))

## [1.25.0](https://github.com/haddowg/json-api-laravel/compare/v1.24.0...v1.25.0) (2026-11-03)


### Features

* validate each element of a structured list ([#191](https://github.com/haddowg/json-api-laravel/issues/191)) ([d955bab](https://github.com/haddowg/json-api-laravel/commit/d955bab57353fc88de919bfcfd5f487fbabba313))

## [1.24.0](https://github.com/haddowg/json-api-laravel/compare/v1.23.0...v1.24.0) (2026-11-03)


### Features

* support sort families and custom sorts under a cursor ([#189](https://github.com/haddowg/json-api-laravel/issues/189)) ([219f35c](https://github.com/haddowg/json-api-laravel/commit/219f35c848b1359fbd1b968697f077a62062679b))

## [1.23.0](https://github.com/haddowg/json-api-laravel/compare/v1.22.1...v1.23.0) (2026-11-02)


### Features

* honour excluded include paths ([#187](https://github.com/haddowg/json-api-laravel/issues/187)) ([6a0cb8f](https://github.com/haddowg/json-api-laravel/commit/6a0cb8f673862f8cff717717907b51bad5896b49))

## [1.22.1](https://github.com/haddowg/json-api-laravel/compare/v1.22.0...v1.22.1) (2026-11-02)


### Bug Fixes

* compare and store client date-times in the app timezone ([#184](https://github.com/haddowg/json-api-laravel/issues/184)) ([bd7d67d](https://github.com/haddowg/json-api-laravel/commit/bd7d67d49fd8ff1742df5c6b99e59fd295552ae1))

## [1.22.0](https://github.com/haddowg/json-api-laravel/compare/v1.21.0...v1.22.0) (2026-11-01)


### Features

* expose the resolved paginator on the after-fetch-collection event ([#182](https://github.com/haddowg/json-api-laravel/issues/182)) ([1103d44](https://github.com/haddowg/json-api-laravel/commit/1103d441aed485af1ba6284cf5233e9a02aab952))

## [1.21.0](https://github.com/haddowg/json-api-laravel/compare/v1.20.0...v1.21.0) (2026-10-31)


### Features

* follow core's discriminated resource unions and typed included ([#180](https://github.com/haddowg/json-api-laravel/issues/180)) ([76e73ad](https://github.com/haddowg/json-api-laravel/commit/76e73ad2be5dfbced9ae0fdbe8938d20cbdb2151))
* run entity-level constraints after relationship writes ([#178](https://github.com/haddowg/json-api-laravel/issues/178)) ([c56ab32](https://github.com/haddowg/json-api-laravel/commit/c56ab32896e368d4e11c413d6dcf40027f145baa))
* serve an identified MorphToMany from its stored pairs ([#181](https://github.com/haddowg/json-api-laravel/issues/181)) ([6696bd9](https://github.com/haddowg/json-api-laravel/commit/6696bd925baa6d51e867d3c78ee33cfa1a4f01eb))

## [1.20.0](https://github.com/haddowg/json-api-laravel/compare/v1.19.1...v1.20.0) (2026-10-28)


### Features

* let each server declare its own response-header defaults ([#175](https://github.com/haddowg/json-api-laravel/issues/175)) ([c8b2a12](https://github.com/haddowg/json-api-laravel/commit/c8b2a12ca6149dd0ac6b9bfe418c2514794c65b5))

## [1.19.1](https://github.com/haddowg/json-api-laravel/compare/v1.19.0...v1.19.1) (2026-10-28)


### Bug Fixes

* stop a batched read from emptying a relation it did not load ([#172](https://github.com/haddowg/json-api-laravel/issues/172)) ([99e3515](https://github.com/haddowg/json-api-laravel/commit/99e351562f7c7e0dd4f507ecd5d8ad8348e92200))

## [1.19.0](https://github.com/haddowg/json-api-laravel/compare/v1.18.2...v1.19.0) (2026-10-28)


### Features

* load an identified MorphTo's targets through each type's provider ([#171](https://github.com/haddowg/json-api-laravel/issues/171)) ([0e13c16](https://github.com/haddowg/json-api-laravel/commit/0e13c16acb730321717f7e3646f747a9c86d9a07))

## [1.18.2](https://github.com/haddowg/json-api-laravel/compare/v1.18.1...v1.18.2) (2026-10-27)


### Bug Fixes

* declare the atomic ext on an error only when the request named it ([#169](https://github.com/haddowg/json-api-laravel/issues/169)) ([4c74a75](https://github.com/haddowg/json-api-laravel/commit/4c74a75a16b0b791642c1671b0e156dd868deba4))

## [1.18.1](https://github.com/haddowg/json-api-laravel/compare/v1.18.0...v1.18.1) (2026-10-27)


### Bug Fixes

* declare the atomic ext on errors raised before the batch runs ([#167](https://github.com/haddowg/json-api-laravel/issues/167)) ([9fc8fcf](https://github.com/haddowg/json-api-laravel/commit/9fc8fcf341f0cfa59185ee1fecc884a3fea47923))

## [1.18.0](https://github.com/haddowg/json-api-laravel/compare/v1.17.1...v1.18.0) (2026-10-27)


### Features

* add a --compact option to the export commands ([#164](https://github.com/haddowg/json-api-laravel/issues/164)) ([4d3ac01](https://github.com/haddowg/json-api-laravel/commit/4d3ac015508a9fbc9d9ee321f418ac35d0f92200))

## [1.17.1](https://github.com/haddowg/json-api-laravel/compare/v1.17.0...v1.17.1) (2026-10-27)


### Bug Fixes

* render a 405 on a JSON:API path as a JSON:API error ([#162](https://github.com/haddowg/json-api-laravel/issues/162)) ([f34d43d](https://github.com/haddowg/json-api-laravel/commit/f34d43d7e4bb4078728ada5a9d137b614e4b8657))

## [1.17.0](https://github.com/haddowg/json-api-laravel/compare/v1.16.1...v1.17.0) (2026-10-27)


### Features

* render a resource's conditional action links ([#160](https://github.com/haddowg/json-api-laravel/issues/160)) ([8e39f1c](https://github.com/haddowg/json-api-laravel/commit/8e39f1cf73c96b9bcb5634e29e6b21b45929783b))

## [1.16.1](https://github.com/haddowg/json-api-laravel/compare/v1.16.0...v1.16.1) (2026-10-27)


### Bug Fixes

* build action links on the server's link base ([#158](https://github.com/haddowg/json-api-laravel/issues/158)) ([7b9c5f4](https://github.com/haddowg/json-api-laravel/commit/7b9c5f461cdd116aa454dd7cefeeb10a21778b20))

## [1.16.0](https://github.com/haddowg/json-api-laravel/compare/v1.15.2...v1.16.0) (2026-10-27)


### Features

* let a custom action answer with a URL ([#156](https://github.com/haddowg/json-api-laravel/issues/156)) ([03266d7](https://github.com/haddowg/json-api-laravel/commit/03266d756d168406c7ec096730fe56491eb07be3))

## [1.15.2](https://github.com/haddowg/json-api-laravel/compare/v1.15.1...v1.15.2) (2026-10-27)


### Bug Fixes

* list no include paths through a single-type morph relation ([#154](https://github.com/haddowg/json-api-laravel/issues/154)) ([e8b7d3a](https://github.com/haddowg/json-api-laravel/commit/e8b7d3ab560321b7ae15cb4c0224930b01b8760e))

## [1.15.1](https://github.com/haddowg/json-api-laravel/compare/v1.15.0...v1.15.1) (2026-10-27)


### Bug Fixes

* serve a single-type morph relation as polymorphic ([#152](https://github.com/haddowg/json-api-laravel/issues/152)) ([2f842cc](https://github.com/haddowg/json-api-laravel/commit/2f842ccfbbd1abebf4014ad1c720871de52db29b))

## [1.15.0](https://github.com/haddowg/json-api-laravel/compare/v1.14.0...v1.15.0) (2026-10-27)


### Features

* enforce, document and catalogue OAuth scopes per operation ([#150](https://github.com/haddowg/json-api-laravel/issues/150)) ([104b3e4](https://github.com/haddowg/json-api-laravel/commit/104b3e418170792ac4039bec56f8a5318923908e))

## [1.14.0](https://github.com/haddowg/json-api-laravel/compare/v1.13.0...v1.14.0) (2026-10-26)


### Features

* declare action safety and per-action extensions ([#148](https://github.com/haddowg/json-api-laravel/issues/148)) ([7336f9c](https://github.com/haddowg/json-api-laravel/commit/7336f9c86862ea62bc557269cbd8bb35ee71625f))

## [1.13.0](https://github.com/haddowg/json-api-laravel/compare/v1.12.0...v1.13.0) (2026-10-26)


### Features

* render and document declared resource links ([#146](https://github.com/haddowg/json-api-laravel/issues/146)) ([d284362](https://github.com/haddowg/json-api-laravel/commit/d284362f2cf9689bc10684f6e885039bb3dbd0c4))

## [1.12.0](https://github.com/haddowg/json-api-laravel/compare/v1.11.0...v1.12.0) (2026-10-26)


### Features

* show always-counted pages and relation example ids in examples ([#144](https://github.com/haddowg/json-api-laravel/issues/144)) ([06861f1](https://github.com/haddowg/json-api-laravel/commit/06861f13e47aace8fffe152b4cb8b33c78bad2fc))

## [1.11.0](https://github.com/haddowg/json-api-laravel/compare/v1.10.1...v1.11.0) (2026-10-26)


### Features

* generate OpenAPI operation examples from field examples ([#142](https://github.com/haddowg/json-api-laravel/issues/142)) ([1486b29](https://github.com/haddowg/json-api-laravel/commit/1486b29f726d30dc700f463cae7898ecdb39346d))

## [1.10.1](https://github.com/haddowg/json-api-laravel/compare/v1.10.0...v1.10.1) (2026-10-26)


### Bug Fixes

* require core 1.12.1 for correct text body schemas ([#140](https://github.com/haddowg/json-api-laravel/issues/140)) ([20fa0b2](https://github.com/haddowg/json-api-laravel/commit/20fa0b29a75bf4e31cb1a6dd9ca5bc428556f713))

## [1.10.0](https://github.com/haddowg/json-api-laravel/compare/v1.9.2...v1.10.0) (2026-10-26)


### Features

* add a binary UUID id encoder for Eloquent keys ([#127](https://github.com/haddowg/json-api-laravel/issues/127)) ([9f8286b](https://github.com/haddowg/json-api-laravel/commit/9f8286b363890d4a0e219da04880b206ce85b44e))
* add summary and description to custom actions ([#131](https://github.com/haddowg/json-api-laravel/issues/131)) ([9a60878](https://github.com/haddowg/json-api-laravel/commit/9a608783372fe924b4d7998084aeaae649aa13c0))
* check uniqueness among the rows the caller can see ([#138](https://github.com/haddowg/json-api-laravel/issues/138)) ([b2b36c0](https://github.com/haddowg/json-api-laravel/commit/b2b36c0a3fd44d37257d57fd52684864b4dce0a5))
* let a custom action answer with a raw response body ([#135](https://github.com/haddowg/json-api-laravel/issues/135)) ([7372227](https://github.com/haddowg/json-api-laravel/commit/7372227b7a14b5f8b37e22f96c3c860701c012bd))
* let a server refuse read-only attributes in write bodies ([#134](https://github.com/haddowg/json-api-laravel/issues/134)) ([ad331c3](https://github.com/haddowg/json-api-laravel/commit/ad331c3ef0e051d7bf3eaa0704434bcba23c97e6))
* let an app extend the Eloquent persister ([#130](https://github.com/haddowg/json-api-laravel/issues/130)) ([be105b5](https://github.com/haddowg/json-api-laravel/commit/be105b5a0e7dc4d51a699e689b310c4ad8a3c24a))
* project accepted request bodies through core ([#137](https://github.com/haddowg/json-api-laravel/issues/137)) ([d3d3aa6](https://github.com/haddowg/json-api-laravel/commit/d3d3aa6f9a7b7769989a56df82e09a3b4cca0d7f))


### Bug Fixes

* require haddowg/json-api 1.11 ([#132](https://github.com/haddowg/json-api-laravel/issues/132)) ([942c5e4](https://github.com/haddowg/json-api-laravel/commit/942c5e48ebb708d9137fdef8ffe7641f77f5cf0b))
* require the JSON:API content type on writes ([#133](https://github.com/haddowg/json-api-laravel/issues/133)) ([9cd8f35](https://github.com/haddowg/json-api-laravel/commit/9cd8f353ec143bf0a37114f70c1853dee502ac5f))
* take a bodyless JSON:API POST on any action ([#136](https://github.com/haddowg/json-api-laravel/issues/136)) ([abae531](https://github.com/haddowg/json-api-laravel/commit/abae5311e0829b429681a0ffef4ec8752ace352a))
* write a relation through its fillUsing hook ([#128](https://github.com/haddowg/json-api-laravel/issues/128)) ([aaa5430](https://github.com/haddowg/json-api-laravel/commit/aaa5430b90a0923c211c5c93ef8a618d8fcf5b29))

## [1.9.2](https://github.com/haddowg/json-api-laravel/compare/v1.9.1...v1.9.2) (2026-10-25)


### Bug Fixes

* rescan discovery when optimize rewrites the snapshot ([#126](https://github.com/haddowg/json-api-laravel/issues/126)) ([8e19e26](https://github.com/haddowg/json-api-laravel/commit/8e19e26ad3fe72d9944e7c0d800834f1021566ec))
* store the resolved model map in the discovery snapshot ([#124](https://github.com/haddowg/json-api-laravel/issues/124)) ([aa4ccb3](https://github.com/haddowg/json-api-laravel/commit/aa4ccb3d0c11aa739b42fa1b2b5ba54721bb4bfe))

## [1.9.1](https://github.com/haddowg/json-api-laravel/compare/v1.9.0...v1.9.1) (2026-10-25)


### Bug Fixes

* decode wire ids with the dispatching server's id encoder ([#123](https://github.com/haddowg/json-api-laravel/issues/123)) ([2253a5e](https://github.com/haddowg/json-api-laravel/commit/2253a5e0026b18fc2c15bfa2fa0c07ef7ea1f4dc))
* key authorization by server and type ([#120](https://github.com/haddowg/json-api-laravel/issues/120)) ([530375c](https://github.com/haddowg/json-api-laravel/commit/530375c106aa6f87cfd55f0cbf1186faf42c8323))
* key response headers and action tags by server and type ([#122](https://github.com/haddowg/json-api-laravel/issues/122)) ([8d9982d](https://github.com/haddowg/json-api-laravel/commit/8d9982da17d0edf838b3a15a047cdc2f019c64c6))

## [1.9.0](https://github.com/haddowg/json-api-laravel/compare/v1.8.2...v1.9.0) (2026-10-25)


### Features

* authorize the relation data core renders and flattened writes ([#109](https://github.com/haddowg/json-api-laravel/issues/109)) ([080d479](https://github.com/haddowg/json-api-laravel/commit/080d4793d7cef5ebece75ffca764f8350266eb65))
* let a relation declare its own read permission ([#115](https://github.com/haddowg/json-api-laravel/issues/115)) ([fc7a34a](https://github.com/haddowg/json-api-laravel/commit/fc7a34a6fbf0a4cfe0dd154c3aed19397254ae36))
* narrow a polymorphic to-many per member type instead of refusing it ([#119](https://github.com/haddowg/json-api-laravel/issues/119)) ([fd65f4a](https://github.com/haddowg/json-api-laravel/commit/fd65f4ada11baca7e0596f72ae7096e7c1c1e6f2))


### Bug Fixes

* answer 404 at the endpoints of a relation hidden from the caller ([#107](https://github.com/haddowg/json-api-laravel/issues/107)) ([56ee98a](https://github.com/haddowg/json-api-laravel/commit/56ee98a1a116dda05f8e3f5a90bb3786681d714c))
* apply relation queries to a to-one related resource's relations ([#118](https://github.com/haddowg/json-api-laravel/issues/118)) ([5e778fc](https://github.com/haddowg/json-api-laravel/commit/5e778fc2a9b8026285e88163f5d55c0dff020647))
* check the update gate on the stored and the changed resource ([#111](https://github.com/haddowg/json-api-laravel/issues/111)) ([3b93be2](https://github.com/haddowg/json-api-laravel/commit/3b93be20e9f8f17a1329e6df180777ba82eb516b))
* count a computed to-many on the Eloquent provider ([#116](https://github.com/haddowg/json-api-laravel/issues/116)) ([ff2475e](https://github.com/haddowg/json-api-laravel/commit/ff2475e6ab211807d65e52c79092fb799e03fd54))
* gate related lists by their type's list check, not per row ([#114](https://github.com/haddowg/json-api-laravel/issues/114)) ([9f87029](https://github.com/haddowg/json-api-laravel/commit/9f87029a6d369ece728b462bf409adf10e456909))
* hide a related row its own type's view policy refuses ([#110](https://github.com/haddowg/json-api-laravel/issues/110)) ([60610e7](https://github.com/haddowg/json-api-laravel/commit/60610e78e5156967f8da658e62fac7244abd7bf3))
* **openapi:** count any JSON:API route when deciding a server is mounted ([#113](https://github.com/haddowg/json-api-laravel/issues/113)) ([3d1cd8e](https://github.com/haddowg/json-api-laravel/commit/3d1cd8e38aa48f2878a5e06fed15e84d17237e74))
* require core 1.9 so read-only relations refuse relationship writes ([#106](https://github.com/haddowg/json-api-laravel/issues/106)) ([2adf41d](https://github.com/haddowg/json-api-laravel/commit/2adf41d914e2779bffaaf29a1607d66ab73b6efc))
* require update on a row no parent holds before linking it ([#112](https://github.com/haddowg/json-api-laravel/issues/112)) ([0e4c56f](https://github.com/haddowg/json-api-laravel/commit/0e4c56fa2973d6b77563f1ff33ef314887f6c377))
* window an included computed to-many in PHP on Eloquent ([#117](https://github.com/haddowg/json-api-laravel/issues/117)) ([8bbfada](https://github.com/haddowg/json-api-laravel/commit/8bbfadacf3892a3ad5e43b5b800b5bc08aec2c64))

## [1.8.2](https://github.com/haddowg/json-api-laravel/compare/v1.8.1...v1.8.2) (2026-10-24)


### Bug Fixes

* apply a relation's mutate ability to embedded relationship writes ([#103](https://github.com/haddowg/json-api-laravel/issues/103)) ([e1f107a](https://github.com/haddowg/json-api-laravel/commit/e1f107a30273019021c647f350d564ed1135d61f))
* check the current parent before moving a has-many row ([#105](https://github.com/haddowg/json-api-laravel/issues/105)) ([b38d6ca](https://github.com/haddowg/json-api-laravel/commit/b38d6ca48dfd25a8027b54ed5274fd8b7ff044d5))
* **openapi:** only warn about a missing docs route for servers that serve API routes ([#101](https://github.com/haddowg/json-api-laravel/issues/101)) ([79614a6](https://github.com/haddowg/json-api-laravel/commit/79614a6a58abac309a81d4332ea23daa8d2872e4))
* scope Atomic Operations to the batch's own server ([#104](https://github.com/haddowg/json-api-laravel/issues/104)) ([1dcff6c](https://github.com/haddowg/json-api-laravel/commit/1dcff6cd859912ca6695c8d5347d166a19e14e0e))

## [1.8.1](https://github.com/haddowg/json-api-laravel/compare/v1.8.0...v1.8.1) (2026-10-24)


### Bug Fixes

* **openapi:** find a custom docs route for describedby and warn when none serves the document ([#99](https://github.com/haddowg/json-api-laravel/issues/99)) ([bf6215c](https://github.com/haddowg/json-api-laravel/commit/bf6215c1be799dec8cfea49a24b4a50c719339f9))

## [1.8.0](https://github.com/haddowg/json-api-laravel/compare/v1.7.2...v1.8.0) (2026-10-24)


### Features

* **openapi:** default the ReDoc viewer to 3.0.1 with telemetry off ([2fe9459](https://github.com/haddowg/json-api-laravel/commit/2fe94599fedad4287a4e299e6911276fef343642))
* **openapi:** let a resource declare its singular noun ([2fe9459](https://github.com/haddowg/json-api-laravel/commit/2fe94599fedad4287a4e299e6911276fef343642))


### Bug Fixes

* **testing:** follow an allOf-wrapped reference when relaxing a fieldset ([2fe9459](https://github.com/haddowg/json-api-laravel/commit/2fe94599fedad4287a4e299e6911276fef343642))

## [1.7.2](https://github.com/haddowg/json-api-laravel/compare/v1.7.1...v1.7.2) (2026-10-24)


### Bug Fixes

* reject an empty string wherever a minimum length or pattern is declared ([ca8de78](https://github.com/haddowg/json-api-laravel/commit/ca8de78cef1d841b78466cdccb0b6d04c21d83de))

## [1.7.1](https://github.com/haddowg/json-api-laravel/compare/v1.7.0...v1.7.1) (2026-10-24)


### Bug Fixes

* reject an empty string on a minLength attribute ([3b16ff3](https://github.com/haddowg/json-api-laravel/commit/3b16ff3e18df561429e654319d18da0a1a3fbb23))


### Miscellaneous Chores

* **example:** mirror the renamed public-owner relation and artist slug rules ([3b16ff3](https://github.com/haddowg/json-api-laravel/commit/3b16ff3e18df561429e654319d18da0a1a3fbb23))

## [1.7.0](https://github.com/haddowg/json-api-laravel/compare/v1.6.1...v1.7.0) (2026-10-24)


### Features

* adopt core generator contract 8 ([37c35d9](https://github.com/haddowg/json-api-laravel/commit/37c35d926ccc0b277b2cc0a3df2f0b00f421114b))


### Bug Fixes

* page and query a pivot relationship endpoint like the related endpoint ([#90](https://github.com/haddowg/json-api-laravel/issues/90)) ([4597d67](https://github.com/haddowg/json-api-laravel/commit/4597d6746c6e2d5dd4a92703e2ad772b1ad08c5a))
* render pivot dates in their field's format ([37c35d9](https://github.com/haddowg/json-api-laravel/commit/37c35d926ccc0b277b2cc0a3df2f0b00f421114b))

## [1.6.1](https://github.com/haddowg/json-api-laravel/compare/v1.6.0...v1.6.1) (2026-10-24)


### Bug Fixes

* leave write-only pivot fields out of responses ([#88](https://github.com/haddowg/json-api-laravel/issues/88)) ([56915de](https://github.com/haddowg/json-api-laravel/commit/56915de66f445b6bc07b3fdc1e8c7cee8905ba3f))

## [1.6.0](https://github.com/haddowg/json-api-laravel/compare/v1.5.2...v1.6.0) (2026-10-24)


### Features

* **openapi:** declare vendor extensions on a standalone serializer ([#86](https://github.com/haddowg/json-api-laravel/issues/86)) ([5781c4f](https://github.com/haddowg/json-api-laravel/commit/5781c4f1773b0144b6740f60ac422087e8151ba4))


### Bug Fixes

* page a to-many relationship endpoint by default ([#85](https://github.com/haddowg/json-api-laravel/issues/85)) ([d21b1c6](https://github.com/haddowg/json-api-laravel/commit/d21b1c68b9391139a1eda349a2f3814857b63678))

## [1.5.2](https://github.com/haddowg/json-api-laravel/compare/v1.5.1...v1.5.2) (2026-10-24)


### Bug Fixes

* persist a write through a flattened attribute to its related model ([#66](https://github.com/haddowg/json-api-laravel/issues/66)) ([60d32ca](https://github.com/haddowg/json-api-laravel/commit/60d32cab19d3824e63d1e1686ba2debad7f5985a))

## [1.5.1](https://github.com/haddowg/json-api-laravel/compare/v1.5.0...v1.5.1) (2026-10-24)


### Bug Fixes

* **openapi:** apply cache_control to the viewer page ([#82](https://github.com/haddowg/json-api-laravel/issues/82)) ([3e32085](https://github.com/haddowg/json-api-laravel/commit/3e3208581e0f781551cd01d1d2abe5c0f0c6a509))

## [1.5.0](https://github.com/haddowg/json-api-laravel/compare/v1.4.0...v1.5.0) (2026-10-24)


### Features

* **openapi:** customise the served document per request ([#79](https://github.com/haddowg/json-api-laravel/issues/79)) ([5def6b8](https://github.com/haddowg/json-api-laravel/commit/5def6b8c6d9d59216ca01a02823206356c8f324b))
* point built links at their operation in the served OpenAPI document ([944081a](https://github.com/haddowg/json-api-laravel/commit/944081a0f569add983ce227556d3cf6522916485))

## [1.4.0](https://github.com/haddowg/json-api-laravel/compare/v1.3.3...v1.4.0) (2026-10-24)


### Features

* declare OpenAPI vendor extensions on a resource ([38132c6](https://github.com/haddowg/json-api-laravel/commit/38132c6d649901452d76a2b2e2271545b2e925e6))


### Bug Fixes

* describe a related collection's page with the paginator serving it ([#74](https://github.com/haddowg/json-api-laravel/issues/74)) ([cdeae48](https://github.com/haddowg/json-api-laravel/commit/cdeae480336b8e84729f81b044db66db2410163c))
* let a required nullable field accept an explicit null on update ([#70](https://github.com/haddowg/json-api-laravel/issues/70)) ([fd064a7](https://github.com/haddowg/json-api-laravel/commit/fd064a7e59c4927ebc587483d1ba358ad60825a0))
* never read a write-only relation ([#72](https://github.com/haddowg/json-api-laravel/issues/72)) ([ba946ae](https://github.com/haddowg/json-api-laravel/commit/ba946aedeb9936fe5028ee305b5652b6dbb9aead))

## [1.3.3](https://github.com/haddowg/json-api-laravel/compare/v1.3.2...v1.3.3) (2026-10-24)


### Bug Fixes

* enforce a declared ability even when nothing defines it ([#73](https://github.com/haddowg/json-api-laravel/issues/73)) ([1427577](https://github.com/haddowg/json-api-laravel/commit/14275779699c9facf696b5ccb170e5090ad1c113))


### Miscellaneous Chores

* **example:** require a track number on create ([#76](https://github.com/haddowg/json-api-laravel/issues/76)) ([01c6119](https://github.com/haddowg/json-api-laravel/commit/01c611902714c19f9c6b81a83ee00b8e04f37118))
* **example:** require a track's genres on create ([#77](https://github.com/haddowg/json-api-laravel/issues/77)) ([d736e5c](https://github.com/haddowg/json-api-laravel/commit/d736e5c5cef6f6acea1720d7ea957f850ebe2a64))
* mark the example's always-set attributes guaranteed ([#69](https://github.com/haddowg/json-api-laravel/issues/69)) ([b94c870](https://github.com/haddowg/json-api-laravel/commit/b94c87015c4f7523ab7f428660146f81bc81f913))

## [1.3.2](https://github.com/haddowg/json-api-laravel/compare/v1.3.1...v1.3.2) (2026-10-23)


### Bug Fixes

* resolve related ids in writes through the related type's scope ([#67](https://github.com/haddowg/json-api-laravel/issues/67)) ([239a19f](https://github.com/haddowg/json-api-laravel/commit/239a19f05fc45cb09a8f213c4f2c037a78f5c7f5))

## [1.3.1](https://github.com/haddowg/json-api-laravel/compare/v1.3.0...v1.3.1) (2026-10-23)


### Bug Fixes

* load rendered members of a scoped related type through its provider ([3f7d573](https://github.com/haddowg/json-api-laravel/commit/3f7d573367c407132b37afb36e929cb014eb4a13))
* render a to-one target only while its own provider serves it ([3f7d573](https://github.com/haddowg/json-api-laravel/commit/3f7d573367c407132b37afb36e929cb014eb4a13))


### Miscellaneous Chores

* **deps:** require haddowg/json-api ^1.4 ([3f7d573](https://github.com/haddowg/json-api-laravel/commit/3f7d573367c407132b37afb36e929cb014eb4a13))

## [1.3.0](https://github.com/haddowg/json-api-laravel/compare/v1.2.0...v1.3.0) (2026-10-23)


### Features

* give 401 and 403 errors their stable codes ([cf3b88f](https://github.com/haddowg/json-api-laravel/commit/cf3b88f5ec63da5d4f1127b85258345a09093eb6))
* render date-time attributes in a configured output timezone ([cf3b88f](https://github.com/haddowg/json-api-laravel/commit/cf3b88f5ec63da5d4f1127b85258345a09093eb6))
* **testing:** validate included resources against their own type's schema ([fd581b0](https://github.com/haddowg/json-api-laravel/commit/fd581b0945558e7e6f2bcbbb302dbc2c18f8bf5c))


### Bug Fixes

* accept {} for an attribute whose shape requires an object ([e898083](https://github.com/haddowg/json-api-laravel/commit/e898083abc04dde69a160eb3a029686906fd1d13))
* give each server its own instance of a shared resource ([cf3b88f](https://github.com/haddowg/json-api-laravel/commit/cf3b88f5ec63da5d4f1127b85258345a09093eb6))
* keep a stored empty map from failing a partial update ([e898083](https://github.com/haddowg/json-api-laravel/commit/e898083abc04dde69a160eb3a029686906fd1d13))
* keep empty maps as objects in atomic:results ([e898083](https://github.com/haddowg/json-api-laravel/commit/e898083abc04dde69a160eb3a029686906fd1d13))
* read JSON:API query parameters from the raw query string ([54edb82](https://github.com/haddowg/json-api-laravel/commit/54edb82ff089e99d75887cd1ab0dc4295f6e6a08))
* read JSON:API request bodies from the raw content ([f4dcdbd](https://github.com/haddowg/json-api-laravel/commit/f4dcdbd43f154fe9952c8063988b5f5cb9a6ef7e))
* **testing:** accept sparse fieldset responses in schema conformance ([fd581b0](https://github.com/haddowg/json-api-laravel/commit/fd581b0945558e7e6f2bcbbb302dbc2c18f8bf5c))
* **testing:** fill in schema conformance failure messages ([f4dcdbd](https://github.com/haddowg/json-api-laravel/commit/f4dcdbd43f154fe9952c8063988b5f5cb9a6ef7e))


### Miscellaneous Chores

* **deps:** require haddowg/json-api ^1.2 ([cf3b88f](https://github.com/haddowg/json-api-laravel/commit/cf3b88f5ec63da5d4f1127b85258345a09093eb6))
* **deps:** require haddowg/json-api ^1.2.1 ([e898083](https://github.com/haddowg/json-api-laravel/commit/e898083abc04dde69a160eb3a029686906fd1d13))

## [1.2.0](https://github.com/haddowg/json-api-laravel/compare/v1.1.0...v1.2.0) (2026-10-22)


### Features

* describe the JSON:API route a request matched ([#55](https://github.com/haddowg/json-api-laravel/issues/55)) ([970ed53](https://github.com/haddowg/json-api-laravel/commit/970ed53478e61f40408a59494ca1479ca436607c))

## [1.1.0](https://github.com/haddowg/json-api-laravel/compare/v1.0.0...v1.1.0) (2026-10-22)


### Features

* **openapi:** advertise a server's route prefix in servers ([5ec7c5a](https://github.com/haddowg/json-api-laravel/commit/5ec7c5a309f8e7bc8e8c54d8d55a9c3726a4dacb))
* **openapi:** document the application's own error codes ([e98d718](https://github.com/haddowg/json-api-laravel/commit/e98d7185fca17a5cfe8cf1ee8c46c49a38f1d680))


### Bug Fixes

* base an empty base_uri on the server's route prefix ([5ec7c5a](https://github.com/haddowg/json-api-laravel/commit/5ec7c5a309f8e7bc8e8c54d8d55a9c3726a4dacb))
* **openapi:** register every type a related endpoint returns ([e98d718](https://github.com/haddowg/json-api-laravel/commit/e98d7185fca17a5cfe8cf1ee8c46c49a38f1d680))


### Miscellaneous Chores

* add openapi and atomic-operations to composer keywords ([#48](https://github.com/haddowg/json-api-laravel/issues/48)) ([11f7065](https://github.com/haddowg/json-api-laravel/commit/11f70655efd7bff4776545ef363458cc67dc3c2f))
* **deps:** require haddowg/json-api ^1.1.1 ([5ec7c5a](https://github.com/haddowg/json-api-laravel/commit/5ec7c5a309f8e7bc8e8c54d8d55a9c3726a4dacb))

## 1.0.0 (2026-07-13)


### Features

* add serializer/hydrator override params to #[AsJsonApiResource] ([#12](https://github.com/haddowg/json-api-laravel/issues/12)) ([6637a7f](https://github.com/haddowg/json-api-laravel/commit/6637a7f3186435f658cd90037882d22513217bbf))
* async write seam (202 Accepted / 303 See Other) ([#22](https://github.com/haddowg/json-api-laravel/issues/22)) ([5efb5a3](https://github.com/haddowg/json-api-laravel/commit/5efb5a3599b2a2e1abb6ea270870ad4ee73bee42))
* cursor (keyset) pagination on related-collection endpoints ([#15](https://github.com/haddowg/json-api-laravel/issues/15)) ([cd724e2](https://github.com/haddowg/json-api-laravel/commit/cd724e29ea0f3a338d5218ca64a2f8233c455b89))
* decode encoded resource ids on read and linkage writes (Eloquent) ([#13](https://github.com/haddowg/json-api-laravel/issues/13)) ([3b9f51d](https://github.com/haddowg/json-api-laravel/commit/3b9f51d64bf301b285567fcb96ba090b65744723))
* default-register the built-in profiles and make the set the full configurable list ([#38](https://github.com/haddowg/json-api-laravel/issues/38)) ([dba62a2](https://github.com/haddowg/json-api-laravel/commit/dba62a25b47d79550cfee4c7a75b6546cc270cb6))
* first-class soft deletes for the Eloquent reference layer ([#29](https://github.com/haddowg/json-api-laravel/issues/29)) ([39ea7f9](https://github.com/haddowg/json-api-laravel/commit/39ea7f93eb4f20858625cbaaaaf9b24d7c00e1a1))
* full domain parity, OpenAPI byte-compatibility, docs, and demo (phase 5) ([#7](https://github.com/haddowg/json-api-laravel/issues/7)) ([1db0699](https://github.com/haddowg/json-api-laravel/commit/1db06992eac70b46d61e474e0ba125ac8f7bcd8c))
* full reads on Eloquent with dual-provider conformance (phase 1) ([#3](https://github.com/haddowg/json-api-laravel/issues/3)) ([1d39352](https://github.com/haddowg/json-api-laravel/commit/1d39352c6efef7d82c3dcd1b978478447b1c298f))
* localize the error catalogue via the Laravel translator ([#31](https://github.com/haddowg/json-api-laravel/issues/31)) ([b64ce65](https://github.com/haddowg/json-api-laravel/commit/b64ce65e51e38daa8d403abc974a43a3a058e4c5))
* native Laravel rule and self-applying Eloquent filter carriers ([#27](https://github.com/haddowg/json-api-laravel/issues/27)) ([e4993c3](https://github.com/haddowg/json-api-laravel/commit/e4993c3f559390809b081bf5cdef065bf6a06d3f))
* OpenAPI, actions, atomic operations, events, headers, and testing kit (phase 4) ([#6](https://github.com/haddowg/json-api-laravel/issues/6)) ([a482934](https://github.com/haddowg/json-api-laravel/commit/a4829345f71c2cccd22971cabe44410db3fd3169))
* package skeleton and in-memory read path (phase 0) ([#1](https://github.com/haddowg/json-api-laravel/issues/1)) ([1c02c92](https://github.com/haddowg/json-api-laravel/commit/1c02c92b9b75827b7358900c842806731af00659))
* per-operation OpenAPI response declarations ([#28](https://github.com/haddowg/json-api-laravel/issues/28)) ([db8db40](https://github.com/haddowg/json-api-laravel/commit/db8db4090cba1790d512ab39a767e4d7b0702b36))
* pivot-related and linkage cursor pages via core's hoisted keyset ([#16](https://github.com/haddowg/json-api-laravel/issues/16)) ([21c55ff](https://github.com/haddowg/json-api-laravel/commit/21c55ff7a43bb5aee059b8766c42ac2c89a873bd))
* relationships — reads, mutations, pivots, and windowed queries (phase 3) ([#5](https://github.com/haddowg/json-api-laravel/issues/5)) ([6a6c4a8](https://github.com/haddowg/json-api-laravel/commit/6a6c4a820926644d82bb49fbaf71770ffaffc1ba))
* render cursor pagination on batched includes ([#35](https://github.com/haddowg/json-api-laravel/issues/35)) ([31b1499](https://github.com/haddowg/json-api-laravel/commit/31b14999dbb3d4c9bb9a8d882576bbac20300326))
* standalone #[AsJsonApiHydrator] for a type without a resource ([#19](https://github.com/haddowg/json-api-laravel/issues/19)) ([cbb24da](https://github.com/haddowg/json-api-laravel/commit/cbb24da5c432e7dba47e22834d87532f83fa9c89))
* support client-selectable pagination menus ([#34](https://github.com/haddowg/json-api-laravel/issues/34)) ([24cc3d1](https://github.com/haddowg/json-api-laravel/commit/24cc3d13a51d4c4f1ce6d5b8792747bcc30ea790))
* three-tier resource-to-model mapping with an auto-registered Eloquent pair ([#20](https://github.com/haddowg/json-api-laravel/issues/20)) ([6aa50c0](https://github.com/haddowg/json-api-laravel/commit/6aa50c094730199b8e48c3559f8bc07d3afae391))
* validate composite attribute types (Obj, OneOf, Shape) ([#9](https://github.com/haddowg/json-api-laravel/issues/9)) ([2893a6a](https://github.com/haddowg/json-api-laravel/commit/2893a6afa5658f62ecf803876d246334b2c21c9b))
* **workbench:** port the bundle's cross-cutting AuditLogSubscriber (parity F2) ([#18](https://github.com/haddowg/json-api-laravel/issues/18)) ([b47b032](https://github.com/haddowg/json-api-laravel/commit/b47b0321714b919c5abf0e6536b9988cab141794))
* writes, always-on validation, and policy authorization (phase 2) ([#4](https://github.com/haddowg/json-api-laravel/issues/4)) ([8e2c35e](https://github.com/haddowg/json-api-laravel/commit/8e2c35e54895d87ee3a25139c021af1e27b9e8ea))


### Bug Fixes

* include standalone-serializer types in schema export and warmer ([#11](https://github.com/haddowg/json-api-laravel/issues/11)) ([4ace1d5](https://github.com/haddowg/json-api-laravel/commit/4ace1d5a6c76aa48ac13792f08aec0429719c2a4))
* **warmer:** stop false-flagging extractUsing/storedAs relations ([#17](https://github.com/haddowg/json-api-laravel/issues/17)) ([c892dfc](https://github.com/haddowg/json-api-laravel/commit/c892dfc12096b66bc06e0e1bae759e1156cd95c3))


### Performance Improvements

* collapse cursor-resolved includes to a single window query ([#39](https://github.com/haddowg/json-api-laravel/issues/39)) ([51da684](https://github.com/haddowg/json-api-laravel/commit/51da68415b8d1690edf08f2fa839e76b871df0de))


### Miscellaneous Chores

* close the consistency gaps from the bundle-merge parity audit ([#8](https://github.com/haddowg/json-api-laravel/issues/8)) ([c7b5395](https://github.com/haddowg/json-api-laravel/commit/c7b5395c666890b05fa63f767f84513daa5ed0fb))
* exclude non-runtime files from the Composer dist archive ([#45](https://github.com/haddowg/json-api-laravel/issues/45)) ([307d694](https://github.com/haddowg/json-api-laravel/commit/307d6941f452b431f0700ac68742faf4fb3148a3))
* remove build plan and prepare docs for release ([#44](https://github.com/haddowg/json-api-laravel/issues/44)) ([48cb883](https://github.com/haddowg/json-api-laravel/commit/48cb8830769e2c28c940353f6efba6bae7740991))
* scaffold repo ([d5309d5](https://github.com/haddowg/json-api-laravel/commit/d5309d5bf3ca9e6ad0c5d899ae320d60fe8fb020))
* tag releases as v-prefixed versions for Packagist ([#46](https://github.com/haddowg/json-api-laravel/issues/46)) ([814459b](https://github.com/haddowg/json-api-laravel/commit/814459b2e38d9d91efe86db50a32441759eb68fd))


### Build System

* depend on the published core release (^1.0) ([#47](https://github.com/haddowg/json-api-laravel/issues/47)) ([2938424](https://github.com/haddowg/json-api-laravel/commit/293842413a1bd3c8624c0ac4ac3a2a0e992b5f98))
