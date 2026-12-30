# Symfony Recorder – Concept

Dec 4, 2026 · Johannes Wachter

## Summary

Recorder is a recording layer for Symfony: every request, command and message produces one trace made of spans and snapshots, complete in dev and lean in prod. The toolbar, AI agents and external backends all read from the same recording.

The idea comes from Johannes and Robin Chalas. Status: concept, the spike is still to be built.

Key decisions:

- **A small abstraction of our own.** No hard dependency on `open-telemetry/*`. OpenTelemetry is one exporter among several.
- **Adopt the conventions, not the library.** Attribute names follow the OTel semantic conventions, IDs follow the W3C Trace Context format.
- **Stores and exporters are separate.** Stores read and write (filesystem, Redis), exporters only write (Sentry, OTLP). Configuration by DSN.
- **The profiler writes into Recorder.** Stage A needs no change to collectors, stage B is an opt-in interface for structured data.
- **One instrumentation point per data source.** Collectors become views on spans, so nothing lands in the trace twice.
- **Agent access through Mate.** CLI commands instead of a server of its own.

## Where things stand

Symfony has no open, first-party tool that records runtime data in prod. Everything available is either dev-only or comes from outside.

**The profiler is a dev tool by design.** The [docs](https://symfony.com/doc/current/profiler) warn explicitly against enabling it in prod. An [issue from 2018 (#28957)](https://github.com/symfony/symfony/issues/28957) proposed making a small subset of profiler data available in prod. The project went the other way: the matcher configuration was removed because the profiler has no place in prod ([#24077](https://github.com/symfony/symfony/issues/24077)).

**Agent-readable data exists only in dev.** [Symfony Mate](https://symfony.com/blog/symfony-ai-spotlight-mate-an-agent-s-way-into-your-runtime) gives coding agents access to the profiler, logs and container. Community packages add to that, such as the [profiler MCP bundle](https://packagist.org/packages/lukaszkrakowiak/symfony-profiler-mcp-bundle) or the [performance extension for Mate](https://glama.ai/mcp/servers/skrepr/ai-performance-mate-extension). All of them sit on top of the existing profiler.

**Laravel closed the gap, but with a paid service.**

| Tool | Use | Data | Hosting |
| --- | --- | --- | --- |
| Telescope | Local | Every event, full detail | The app's own database |
| Pulse | Prod | Pre-aggregated metrics | Your own database |
| Nightwatch | Prod | Full detail per event, MCP server for agents | Hosted service by Laravel |

Sources: [comparison](https://dev.to/deploynix/laravel-telescope-vs-pulse-vs-nightwatch-2026-which-should-you-use-3517), [Nightwatch MCP](https://nightwatch.laravel.com/docs/mcp-server). An open, self-hosted option with full detail does not exist there.

**OpenTelemetry for Symfony is fragmented.** The [official package](https://packagist.org/packages/open-telemetry/opentelemetry-auto-symfony) needs the PHP extension. Several bundles sit next to it, for example [traceway/opentelemetry-symfony](https://packagist.org/packages/traceway/opentelemetry-symfony) without the extension. In core, an [RFC for observability components (#46225)](https://github.com/symfony/symfony/issues/46225) has been open since 2022. As far as our research shows, no component came out of it.

**Two precedents for the pattern.** [Shopware](https://developer.shopware.com/docs/guides/hosting/configurations/observability/profiling.html) has a profiler abstraction that hands measurements to interchangeable backends, among them the Symfony toolbar and OpenTelemetry. In Symfony AI, an [OpenTelemetry bridge is in review](https://github.com/chr-hertel/ai/issues/71), but it serves a different purpose (tracing platform, agent and toolbox calls).

## Goals and non-goals

Recorder must be able to run in prod without anything being lost in dev.

**Goals**

- One data model for dev and prod, with different levels of detail.
- Fit for prod: bounded overhead, sampling, redaction, no web access.
- Agent-readable: structured data with stable field names instead of serialized PHP objects.
- Interchangeable stores and exporters that work out of the box (filesystem, Redis, Sentry).
- The existing profiler keeps working, including the toolbar and third-party panels.
- Compatible with OpenTelemetry without depending on it.

**Non-goals**

- Not an APM service with dashboards, alerting or long-term metrics. Sentry, Grafana and others cover that.
- Not a replacement for Blackfire or Xdebug. Recorder measures operations, not function calls.
- No new toolbar in the first step. The existing one is re-pointed, not rebuilt.
- No server or daemon of its own. Recorder is a library inside the application process.
- Not a replacement for the OTel bridge in Symfony AI. Alignment follows after the spike.

## Architecture

Recorder sits between instrumentation and storage. Each data source writes into it once, and every consumer reads from the same recording.

```mermaid
flowchart LR
    subgraph Sources
        I[Instrumentations<br>Kernel, Doctrine, HttpClient]
        B[Profiler bridge<br>collectors]
    end
    R[Recorder<br>spans and snapshots in memory]
    S[(Store<br>filesystem, Redis)]
    E[Exporters<br>Sentry, OTLP]
    T[Toolbar and profiler pages]
    A[Agents through CLI and Mate]
    X[External backends]
    I --> R
    B --> R
    R -->|one trace at the end| S
    R -->|one trace at the end| E
    S --> T
    S --> A
    E --> X
```

Instrumentations and the profiler bridge write spans and snapshots into Recorder. It hands the finished trace to one store, which the toolbar and agents read from, and to any number of exporters, which push to external backends.

## Data model

A trace describes exactly one operation (a request, a command or a message). It consists of spans for everything that takes time and snapshots for state.

**Trace**

| Field | Content |
| --- | --- |
| `traceId` | 32 hex characters, W3C Trace Context |
| `type` | `http`, `console` or `messenger` |
| `start`, `duration` | Start time and duration of the whole operation |
| `status` | `ok` or `error` |
| `level` | Detail level used for recording (`minimal` or `full`) |
| `resource` | Fixed facts about the application: `service.name`, `service.version`, `deployment.environment.name` |
| `spans` | List of spans |
| `snapshots` | List of snapshots |

**Span**

| Field | Content |
| --- | --- |
| `spanId`, `parentId` | 16 hex characters. `parentId` builds the tree |
| `name` | Readable name, e.g. `GET /articles/{id}` or `SELECT articles` |
| `kind` | `server`, `client`, `internal`, `producer` or `consumer` |
| `start`, `duration` | Start time and duration |
| `attributes` | Key-value pairs, names per the OTel semantic conventions |
| `status` | `ok` or `error`, with `exception.type` and `exception.message` on failure |

**Snapshot**

| Field | Content |
| --- | --- |
| `type` | Kind of state, e.g. `security`, `form` or `collector.<name>` |
| `data` | Structured data. In stage A of the profiler bridge, the serialized collector object |
| `spanId` | Optional, when the state belongs to a specific span |

### Why OTel names and W3C IDs

Both cost nothing now and save work later. With standard attribute names the OTel export is a plain mapping, and agents find the same fields everywhere. With W3C IDs the trace ID can travel in the `traceparent` header to HttpClient and Messenger, so a worker keeps writing to the same trace.

### Detail levels

Dev and prod write the same spans. The level only decides which attributes are set. The split below is a proposal.

| Source | `minimal` (prod) | added at `full` (dev) |
| --- | --- | --- |
| HTTP request | Method, route, status, duration | Headers, query parameters, session |
| Doctrine | SQL without parameters, connection, duration | Parameters, types, backtrace |
| HttpClient | Method, host, status, duration | Full URL, headers |
| Messenger | Message class, transport, duration | Stamps, payload |
| Exception | Class, message, file and line | Full stack trace |
| Snapshots | none | all (form, security, routing, collectors) |

### Example

One trace as a single NDJSON line, wrapped here for reading:

```json
{
  "traceId": "4bf92f3577b34da6a3ce929d0e0e4736",
  "type": "http",
  "start": "2026-12-04T15:21:07.412Z",
  "duration": 118.4,
  "status": "ok",
  "level": "minimal",
  "resource": {"service.name": "shop", "deployment.environment.name": "prod"},
  "spans": [
    {"spanId": "00f067aa0ba902b7", "parentId": null, "kind": "server",
     "name": "GET /articles/{id}", "duration": 118.4,
     "attributes": {"http.request.method": "GET", "http.route": "/articles/{id}",
                    "http.response.status_code": 200}},
    {"spanId": "53995c3f42cd8ad8", "parentId": "00f067aa0ba902b7", "kind": "client",
     "name": "SELECT articles", "duration": 11.9,
     "attributes": {"db.system.name": "postgresql",
                    "db.query.text": "SELECT * FROM articles WHERE id = ?"}}
  ],
  "snapshots": []
}
```

## Abstraction layer

The public API is two interfaces. Anyone who instruments code only needs to know these.

```php
interface RecorderInterface
{
    /** Starts a span. Its parent is the span currently open. */
    public function start(string $name, SpanKind $kind = SpanKind::Internal, array $attributes = []): SpanInterface;

    /** Attaches a piece of state to the running trace. */
    public function snapshot(string $type, array $data): void;

    /** Detail level of the running trace. */
    public function level(): Level;

    public function isRecording(): bool;
}

interface SpanInterface
{
    public function set(string $key, mixed $value): void;
    public function fail(\Throwable $e): void;
    public function end(): void;
}
```

### Use in an instrumentation

```php
$span = $this->recorder->start('SELECT articles', SpanKind::Client, [
    'db.system.name' => 'postgresql',
    'db.query.text'  => $sql,
]);

if (Level::Full === $this->recorder->level()) {
    $span->set('db.query.parameters', $params);
}

try {
    return $this->statement->execute();
} catch (\Throwable $e) {
    $span->fail($e);
    throw $e;
} finally {
    $span->end();
}
```

### Implementations

- **`Recorder`**: keeps the running trace and the stack of open spans in memory. When the operation ends, it hands the trace to the store and the exporters.
- **`NullRecorder`**: does nothing and returns a `NullSpan`. It is active when Recorder is switched off or an operation is not sampled. Instrumentations can call `isRecording()` to skip expensive preparation.

### Rules for the core

- No dependency beyond `symfony/contracts` and PSR interfaces.
- The recorder implements `ResetInterface`, so in worker mode (FrankenPHP, RoadRunner, Messenger workers) no trace leaks into the next operation.
- A cap on spans per trace protects memory. Once it is reached, further spans are counted but no longer stored.
- A failure inside Recorder must never break the request. Exceptions from stores and exporters are caught and logged.

## Stores and exporters

Stores and exporters are two separate roles: an exporter only writes, a store can also read. The toolbar and agents need a store because they have to fetch traces again.

```php
interface ExporterInterface
{
    public function export(Trace $trace): void;
}

interface StoreInterface extends ExporterInterface
{
    public function read(string $traceId): ?Trace;

    /** @return iterable<TraceSummary> */
    public function find(Criteria $criteria): iterable;

    public function purge(): void;
}
```

`Criteria` filters by time range, type, route, status and minimum duration, and limits the count. `find()` returns summaries only; `read()` fetches the full trace.

### Planned backends

| Backend | Role | Use | Note |
| --- | --- | --- | --- |
| Filesystem | Store | Dev, local | One trace per line (NDJSON), an index file for `find()` |
| Redis | Store | Prod | TTL per trace, sorted sets as index |
| Doctrine | Store | Prod without Redis | Later, not in the spike |
| Sentry | Exporter | Prod | Mapping onto Sentry's span model |
| OTLP | Exporter | Prod | For Grafana, Datadog and other OTel backends |
| In-memory | Store | Tests | For assertions on recorded spans |

### Configuration

By DSN, as with Mailer and Messenger. One store, any number of exporters.

```yaml
# config/packages/recorder.yaml
recorder:
    store: '%env(RECORDER_STORE)%'
    exporters:
        - '%env(SENTRY_DSN)%'
    message_bus: messenger.default_bus   # false exports inside the request

when@dev:
    recorder:
        level: full
        store: 'file://%kernel.project_dir%/var/recorder'

when@prod:
    recorder:
        level: minimal
        store: 'redis://localhost:6379?ttl=86400'
```

Custom backends plug in through one factory per DSN scheme, the same way transport factories do.

### Write path

- Spans collect in memory during the operation. No I/O per span.
- Writing happens once at the end: on `kernel.terminate`, on `console.terminate`, or after a message has been handled. By then the response is already with the client.
- The store is written first. The exporters follow. If one fails, the others still run.
- Exporters can leave the request, see below.
- Retention belongs to the store: a TTL in Redis, a maximum count or age on the filesystem.

### Packages per backend

The spike ships the Redis store and the OTLP exporter as packages of their own, `recorder/redis-store` and `recorder/otlp-exporter`. The core keeps the filesystem store, so the default works without anything else. Each package brings a factory that says which DSN scheme it supports, the same way `TransportFactoryInterface` works in Messenger and Mailer. A Sentry exporter can then be added without a change to the core.

### Exporting through Messenger

An exporter talks to a remote backend. Doing that on `kernel.terminate` keeps the worker busy after the response is sent. In the spike the Redis store showed the effect: +0.48 ms CPU, but +1.56 ms of worker time per request, most of it waiting on the network.

Recorder therefore follows the Mailer. The exporters get an optional message bus. Without a bus they run directly. With a bus Recorder dispatches an `ExportTraceMessage`, and the Messenger routing decides where it runs.

| Setup | What happens |
| --- | --- |
| Messenger not installed, or `message_bus: false` | Export on `kernel.terminate`, inside the request |
| A bus without routing for the message | The same, through the bus |
| A bus with routing to a transport | A worker exports. The request does not wait |

```yaml
framework:
    messenger:
        routing:
            'Symfony\Component\Recorder\Message\ExportTraceMessage': async
```

- `symfony/messenger` is no hard dependency. The bus argument is nullable, as in `Mailer`.
- The message carries the trace ID, not the trace. The handler reads the trace from the store. That needs a store the worker can reach. Whether a filesystem store on several hosts sends the whole trace instead is open.
- One message per trace means one request per trace to the backend. A batch handler can bundle them.
- Once Recorder instruments Messenger, handling an `ExportTraceMessage` must not produce a trace that is exported again.
- There is no separate export command, as the Mailer has no spool command. A process that drains the store would save the second write per request. It is only worth adding if that write shows up in a measurement.

## Profiler integration

The profiler puts its data into Recorder in two stages. Stage A works for every existing collector on day one; stage B makes a collector agent-readable and fit for prod.

### Stage A: the profiler storage writes into Recorder

A `RecorderProfilerStorage` implements the existing `ProfilerStorageInterface` and replaces the file storage.

- On `write()`, each collector of the profile becomes one snapshot of type `collector.<name>`, attached to the running trace.
- The profiler token is the trace ID, so `X-Debug-Token` and the toolbar URL keep working.
- On `read()`, the storage rebuilds the `Profile` from those snapshots. Panels and Twig templates stay untouched.
- `find()` and `purge()` delegate to the Recorder store.

No collector has to change, including third-party ones (Doctrine, Sulu, API Platform and others).

Stage A is dev-only. Collector data is serialized PHP, which the toolbar can render but an agent can hardly read, and it is unfiltered.

### Stage B: collectors provide structured data

A collector opts in by implementing one extra interface:

```php
interface RecordableCollectorInterface
{
    public function record(RecorderInterface $recorder): void;
}
```

- `record()` writes structured snapshots, or nothing at all when an instrumentation already produces spans for that data.
- The bridge skips the serialized snapshot for any collector that implements the interface.
- The collector honours `$recorder->level()`, so it can run in prod at `minimal`.

### The toolbar is a view

The toolbar and the profiler pages keep reading a `Profile` by token. With stage A that profile comes from the Recorder store. As collectors move to stage B, their panels read from spans and structured snapshots instead. The old file storage can be removed once the bridge is the default.

## No duplicate data

The rule: one instrumentation point per data source, and the collector becomes a view on the spans instead of a second source. Doctrine is the worked example.

### 1. Only one middleware measures

Today the Doctrine debug middleware feeds the `DebugDataHolder`, and the collector reads from it. A Recorder middleware next to it would capture every query twice. So the Recorder middleware replaces the debug middleware whenever Recorder is active.

### 2. The bridge skips what already exists as spans

The stage A bridge writes a snapshot for every collector unless it is marked as covered. There are two ways to mark it:

- The collector implements `RecordableCollectorInterface`. Then there is no serialized snapshot.
- For collectors we do not own, the instrumentation declares what it replaces:

```php
#[AsInstrumentation(replaces: 'db')]
final class DoctrineInstrumentation
{
    // ...
}
```

### 3. The panel reads from the spans

The existing Doctrine panel keeps working through a collector that builds its data from the spans when the profile is loaded. `getQueries()` returns the same structure as before; only the origin changes. The Twig template stays as it is.

### 4. More detail in dev is not a second record

Dev needs parameters, types and a backtrace. Those are extra attributes on the same span, set when the level is `full`.

### What is not duplicated and stays

The Doctrine collector also holds state that is not queries: entity mappings, schema errors, cache statistics. That remains a snapshot. `replaces` should therefore cover only the query part of a collector, and the collector supplies the rest through `record()`.

HttpClient, Messenger and Cache follow the same four steps.

## Fit for prod

Recorder differs from "the profiler in prod" in four ways: it has an overhead budget, it samples, it redacts, and it has no web interface.

### Overhead

- No I/O during the request. Spans are plain objects in memory, written once after the response.
- No debug decorators. The `Traceable*` classes depend on `kernel.debug` and are too expensive for prod. Recorder uses its own thin instrumentations.
- No serialization of object graphs at `minimal`. Attributes are scalars and short strings.
- The budget per request is not set yet. The spike measures the overhead with and without Recorder and sets the target from that.

### Sampling

Because the whole trace sits in memory until the operation ends, the decision to keep it can be made at the end:

- Always keep traces with an error.
- Always keep traces slower than a configured threshold.
- Keep a configured share of the rest.

A trace that is dropped costs only the memory it used. Operations excluded up front (health checks, asset routes) get the `NullRecorder` and cost nothing.

```yaml
recorder:
    sampling:
        rate: 0.05
        always_on_error: true
        slow_threshold: 500ms
        exclude_routes: ['_health', '_wdt']
```

### Redaction

- At `minimal`, values that can carry personal or secret data are not recorded at all: SQL parameters, request bodies, cookies, session content.
- Headers go through an allowlist. `Authorization`, `Cookie` and `Set-Cookie` are never recorded.
- Query strings and URLs pass a redactor that masks configured parameter names (`token`, `password`, `api_key` and so on).
- A `RedactorInterface` lets applications add their own rules. It runs before anything reaches a store or exporter.

### Access

- No routes in prod. Recorder registers no controller outside dev.
- Reading goes through the store: the CLI on the server, or the backend an exporter writes to.
- The toolbar and profiler pages stay bound to `kernel.debug`, as today.

## Agent access

Agents read traces through CLI commands that Mate exposes, backed by the configured store. The same commands work locally and on a prod server.

### Commands (proposal)

| Command | Returns |
| --- | --- |
| `recorder:traces` | Summaries of recent traces. Filters: `--type`, `--route`, `--status`, `--slower-than`, `--since`, `--limit` |
| `recorder:trace <id>` | One trace: root span, span tree with durations, derived findings |
| `recorder:trace <id> --span=<spanId>` | One span with all attributes |
| `recorder:trace <id> --snapshot=<type>` | One snapshot |
| `recorder:stats` | Aggregates over a time range: slowest routes, most frequent queries, error counts |

### Output

- JSON by default when called by an agent, a readable table for people (`--format`).
- Two tiers: a compact summary first, full detail only on request. A trace with 400 spans must not flood the context of an agent.
- Stable field names, identical to the data model above.

### Derived findings

Recorder computes a few findings when a trace is read, so the agent does not have to rediscover them:

- **N+1 candidates:** the same normalized SQL repeated above a threshold under one parent span.
- **Slowest spans:** the top spans by own time, excluding children.
- **Duplicate HTTP calls:** identical outgoing requests within one trace.

### Skill

A skill shipped with the package tells the agent when to use which command: start with `recorder:traces --slower-than` for a performance question, with `--status=error` for a bug report, then drill into one trace.

## Spike

The spike proves one claim: a single recording can feed the toolbar in dev and an agent in prod, at an overhead that is acceptable in prod.

### Scope

- [ ] Core: `RecorderInterface`, `SpanInterface`, `Recorder`, `NullRecorder`, `Trace` model
- [ ] Kernel listener: one root span per request, flush on `kernel.terminate`
- [ ] Doctrine middleware: one span per query, replacing the debug middleware
- [ ] HttpClient decorator: one span per outgoing call
- [ ] Filesystem store (NDJSON) and Redis store
- [ ] Stage A bridge: `RecorderProfilerStorage`, toolbar reads from the Recorder store
- [ ] Stage B example: the Doctrine panel reads its queries from spans
- [ ] Two commands: `recorder:traces` and `recorder:trace <id>`, callable through Mate
- [ ] Sampling: rate, always on error, slow threshold
- [ ] Benchmark: the same requests with Recorder off, at `minimal` and at `full`

### Left out on purpose

Sentry and OTLP exporters, Messenger and Console instrumentation, trace propagation across processes, redaction beyond "do not record at `minimal`", any new UI.

### Success criteria

- The toolbar and the Doctrine panel work unchanged in dev, with data coming from the Recorder store.
- No query appears twice in a trace.
- The benchmark gives a number for the overhead at `minimal`, and that number is small enough to argue for prod use.
- An agent finds an N+1 problem from a trace recorded in the prod environment, using only the two commands.

### Demo

A small app with a deliberate N+1 on one route. Run it in prod mode with Redis as the store, send traffic, then ask a coding agent why the route is slow. The agent lists slow traces, opens one, reads the finding and proposes the fix.

## Roadmap after the spike

Each step is useful on its own, and nobody loses anything on day one.

1. **Spike.** Core, three instrumentations, two stores, stage A bridge, benchmark. Lives in its own repository.
2. **Align with Symfony AI.** Talk to Christopher Hertel about the OTel bridge in Symfony AI. That bridge needs to ship with symfony/ai 1.0 and currently does something different, so this follows the spike. The aim is shared attribute names and one way to propagate the trace ID.
3. **RFC in symfony/symfony.** Reference #46225 and #28957, link the spike and the benchmark numbers. Position Recorder as a recording layer, not as the profiler in prod.
4. **Remaining instrumentations.** Messenger, Console, Cache, Mailer, Twig, Security. Trace propagation through `traceparent` to HttpClient and Messenger.
5. **Exporters.** Sentry first, then OTLP.
6. **Stage B for core collectors.** One collector at a time, each following the Doctrine pattern.
7. **Bridge becomes the default.** `RecorderProfilerStorage` replaces the file storage; the old storage is deprecated.

## Open questions and risks

The largest risk is acceptance in core, not the technology. The documented position is that the profiler never runs in prod.

### Open questions

- [ ] Where does the code live after the spike: its own repository, symfony/ai next to Mate, or a component in symfony/symfony?
- [ ] Component or bundle? The core could be a component (`symfony/recorder`), the wiring a part of FrameworkBundle.
- [ ] What is the overhead target for `minimal`? The spike has to supply the number.
- [ ] Is `Criteria` enough for `find()`, or do agents need free-form queries on attributes?
- [ ] How does `replaces` address part of a collector (queries only) rather than the whole collector?
- [ ] How are sub-requests modelled: child spans of the main request, or separate traces linked by ID?
- [ ] Messenger: does a handled message continue the trace of the dispatching request, or start a new trace with a link?
- [ ] Does the Sentry exporter build on the Sentry SDK, or send through OTLP?
- [ ] How does Recorder relate to Stopwatch? Options: Stopwatch events become spans, or Stopwatch stays separate.
- [ ] Should tests get an assertion API on recorded spans (in-memory store), similar to the profiler in functional tests?

### Risks

| Risk | Mitigation |
| --- | --- |
| Core team sees it as "the profiler in prod" | Different name, different positioning, benchmark numbers, no web access in prod |
| Third-party collectors never move to stage B | Stage A keeps them working indefinitely in dev; stage B is only needed for prod and agents |
| Two tracing approaches in the ecosystem (Recorder and the Symfony AI bridge) | Align attribute names and propagation after the spike |
| Sensitive data leaks into a store | Nothing sensitive recorded at `minimal`, allowlists, redactor before any write |
| The abstraction drifts away from OTel | OTel names and W3C IDs from day one, OTLP exporter as a conformance check |
| Memory growth on long-running workers | Span cap per trace, reset after every operation |

## Name

The name is Recorder. It fits Symfony's plain component names (Mailer, Messenger, Scheduler), says what it does, and works for dev and prod alike. The working title was Inspector.

| Candidate | Verdict | Reason |
| --- | --- | --- |
| Recorder | Chosen | Only very small packages use the word, e.g. the [Latta Symfony Recorder](https://packagist.org/packages/lattaai/latta-symfony-recorder) |
| Inspector | Dropped | Taken by [Inspector (inspector.dev)](https://packagist.org/packages/inspector-apm/inspector-symfony), a monitoring tool with a Symfony bundle, and by [symfony/ux-inspector](https://packagist.org/packages/symfony/ux-inspector) |
| Witness | Dropped | [in-toto Witness](https://github.com/in-toto/witness) (supply-chain security) and [Witness Observe by WitnessAI](https://witness.ai/observe/), a commercial product close to AI and observability |
| Telemetry | Dropped | Too generic, and already used by the [Flow PHP telemetry bundle](https://packagist.org/packages/flow-php/symfony-telemetry-bundle) and by the telemetry namespace in the Symfony AI bridge |

Two caveats. Many developers link "record and replay" with HTTP mocking (php-vcr), so the tagline should draw the line. And nobody has yet checked Packagist and GitHub directly for `symfony/recorder`, or run a trademark search.

## Sources

The facts in "Where things stand" and "Name" come from a web search on 4 December 2026. The linked pages were found through search results; they have not all been read in full.

- [Symfony Profiler documentation](https://symfony.com/doc/current/profiler)
- [symfony/symfony #28957: expose app metrics in production](https://github.com/symfony/symfony/issues/28957)
- [symfony/symfony #24077: deprecate the profiler matcher option](https://github.com/symfony/symfony/issues/24077)
- [symfony/symfony #46225: RFC observability components](https://github.com/symfony/symfony/issues/46225)
- [Symfony blog: Mate, an agent's way into your runtime](https://symfony.com/blog/symfony-ai-spotlight-mate-an-agent-s-way-into-your-runtime)
- [Laravel Nightwatch FAQ](https://nightwatch.laravel.com/docs/faqs)
- [chr-hertel/ai #71: telemetry, feedback and evaluation with Symfony AI](https://github.com/chr-hertel/ai/issues/71)
- [Shopware profiling documentation](https://developer.shopware.com/docs/guides/hosting/configurations/observability/profiling.html)
