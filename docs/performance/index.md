Performance
===========

With PHP-FPM every request starts from scratch: the container is booted, the schema is
rebuilt and the query is parsed and validated again.

Document cache
--------------

Parsing and validating a query costs more than executing it for most small and medium
queries, and clients usually send the same few documents over and over. The document
cache stores the parsed document between requests and skips the validation rules that only
depend on the schema for documents that already passed them:

```yaml
framework:
    cache:
        pools:
            graphql.document_cache:
                adapter: cache.adapter.apcu
                default_lifetime: 3600

overblog_graphql:
    document_cache:
        pool: graphql.document_cache
        # validation: ~               # true / false, see below
        # lifetime: ~                 # in seconds, null to use the default of the pool
        # max_document_length: 16384  # longer documents are never cached
```

`document_cache: graphql.document_cache` is the short form, `document_cache: false` (the default)
switches it off. It is a feature of the executor of the bundle: it cannot be combined with a
custom `services.executor`.

What is stored, and when:

- A document is stored **the second time it comes** (within 10 minutes). Documents sent once,
  typically with values written in the document instead of variables, only leave a small marker.
- Only documents made of operations and fragments, without syntax or validation errors.
- A stored document takes about 30 times its length (a 16 KB document: around 0.6 MB serialized).
  `max_document_length` bounds a single entry, the pool has to bound their number.
- Entries belong to one build of the container (`container.build_id`): after a deployment,
  nothing validated against the previous schemas, classes or libraries is reused. The cache
  therefore starts empty after each deployment.

Things to know before enabling it:

- **Give it a pool of its own, with a bounded size.** Whoever can send documents decides what
  is stored: a filesystem pool can be filled up, and an APCu segment shared with the other caches
  of the application (the system cache of Symfony uses APCu too) evicts their entries when full.
- A pool that cannot be created or reached (APCu on the command line without
  `apc.enable_cli`, ...) does not prevent from executing documents: they are just not cached, and
  a warning is logged.
- Values written in a document are stored with it, in clear text, in the pool.
- Rules whose result depends on the request still run on every request: `QueryComplexity`
  (it depends on the variables) and every rule added with `DocumentValidator::addRule()`.
  `QueryDepth` and `DisableIntrospection` only depend on the document, their settings are
  part of the cache key.
- The nodes of a document served from the cache have no source and no tokens
  (`$node->loc->source`, `startToken`, `endToken`): positions (`start`, `end`) and error
  locations are the same.

### Fields hidden from some users

What validation says about a document is only reusable when the schema is the same for everybody.
With the `public` option (see [Fields public control](../security/fields-public-control.md)) a
field exists for some users only, so by default (`validation: ~`) the bundle looks at the types:

- no type hides a field with a `public` expression: the result of the validation is cached;
- otherwise only parsing is cached, every document is validated on every request.

`validation: false` forces the second behaviour: use it if the schema differs between requests
in another way (a config processor or a `graphql.type_loaded` listener of yours adding or
removing fields depending on the user). `validation: true` forces the first one: a field hidden
from the current user and requested through a cached document is then left out of the response
instead of being reported as unknown (its resolver is not called, no data is exposed).
