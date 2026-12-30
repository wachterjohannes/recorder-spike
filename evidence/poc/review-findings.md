# PoC: findings of the adversarial review (Sonnet, read-only)

Fixed and covered by tests (28 tests, PHPStan level 8 without errors):
- Exception messages of the database drivers can contain data values: database spans only keep `exception.type`.
- `getTraceAsString()` contains arguments when `zend.exception_ignore_args=Off` (the case here): an own stack trace without arguments, at most 30 frames, only on the root span.
- Listeners without try/catch and the store being built on the first request: every handler catches errors, the store is only built at terminate (test with `redis://` as the DSN, the answer stays 200).
- `Router::getRouteCollection()` on every request: removed. `http.route` as a template is missing because of that. There is `symfony.route.name`. Open for phase 2.
- Spans after `kernel.response` became orphans: the root now ends in `kernel.terminate`.
- 404 and other client errors (HttpException below 500) are no longer error traces.
- `query()` and `exec()` store values inline: the SQL is normalized there on write. The caller count now covers these paths too.
- `strtok` in the hot path changed global state of the app: replaced by `preg_match`.
- The raw path in the span name and in `url.path`: removed, the name is `GET <route name>`.

Open, left out of the PoC on purpose:
- `Level::Full` is not evaluated anywhere. `enabled: false` registers no NullRecorder (autowiring then breaks).
- Filesystem store: no retention, `find()` reads everything, a line cut off by a full disk spoils the next line.
- SQL normalizer: `1e5`, `0x1F`, MySQL `"abc"`, a comment or `WITH` before `SELECT` are not recognized.
- Group nodes in the tree only show the status of their first entry.
- A fatal error without kernel.terminate loses the trace (a design question from the findings).
