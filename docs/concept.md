Symfony Recorder – Concept

·

Summary

Recorder is a recording layer for Symfony: every request, command and message produces one trace made of spans and snapshots, complete in dev and lean in prod. The toolbar, AI agents and external backends all read from the same recording.

The idea comes from Johannes and Robin Chalas. Status: concept, the spike is still to be built.

Key decisions:

A small abstraction of our own. No hard dependency on open-telemetry/*. OpenTelemetry is one exporter among several.

Adopt the conventions, not the library. Attribute names follow the OTel semantic conventions, IDs follow the W3C Trace Context format.

Stores and exporters are separate. Stores read and write (filesystem, Redis), exporters only write (Sentry, OTLP). Configuration by DSN.

The profiler writes into Recorder. Stage A needs no change to collectors, stage B is an opt-in interface for structured data.

One instrumentation point per data source. Collectors become views on spans, so nothing lands in the trace twice.

Agent access through Mate. CLI commands instead of a server of its own.

Where things stand

Symfony has no open, first-party tool that records runtime data in prod. Everything available is either dev-only or comes from outside.

The profiler is a dev tool by design. The docs warn explicitly against enabling it in prod. An issue from 2018 (#28957) proposed making a small subset of profiler data available in prod. The project went the other way: the matcher configuration was removed because the profiler has no place in prod (#24077).

Agent-readable data exists only in dev. Symfony Mate gives coding agents access to the profiler, logs and container. Community packages add to that, such as the profiler MCP bundle or the performance extension for Mate. All of them sit on top of the existing profiler.

Laravel closed the gap, but with a paid service.

Tool

Use

Data

Hosting

Telescope

Local

Every event, full detail

The app's own database

Pulse

Prod

Pre-aggregated metrics

Your own database

Nightwatch

Prod

Full detail per event, MCP server for agents

Hosted service by Laravel

Sources: comparison, Nightwatch MCP. An open, self-hosted option with full detail does not exist there.

OpenTelemetry for Symfony is fragmented. The official package needs the PHP extension. Several bundles sit next to it, for example traceway/opentelemetry-symfony without the extension. In core, an RFC for observability components (#46225) has been open since 2022. As far as our research shows, no component came out of it.

Two precedents for the pattern. Shopware has a profiler abstraction that hands measurements to interchangeable backends, among them the Symfony toolbar and OpenTelemetry. In Symfony AI, an OpenTelemetry bridge is in review, but it serves a different purpose (tracing platform, agent and toolbox calls).

Goals and non-goals

Recorder must be able to run in prod without anything being lost in dev.

Goals

One data model for dev and prod, with different levels of detail.

Fit for prod: bounded overhead, sampling, redaction, no web access.

Agent-readable: structured data with stable field names instead of serialized PHP objects.

Interchangeable stores and exporters that work out of the box (filesystem, Redis, Sentry).

The existing profiler keeps working, including the toolbar and third-party panels.

Compatible with OpenTelemetry without depending on it.

Non-goals

Not an APM service with dashboards, alerting or long-term metrics. Sentry, Grafana and others cover that.

Not a replacement for Blackfire or Xdebug. Recorder measures operations, not function calls.

No new toolbar in the first step. The existing one is re-pointed, not rebuilt.

No server or daemon of its own. Recorder is a library inside the application process.

Not a replacement for the OTel bridge in Symfony AI. Alignment follows after the spike.

Architecture

Recorder sits between instrumentation and storage. Each data source writes into it once, and every consumer reads from the same recording.

Instrumentations and the profiler bridge write spans and snapshots into Recorder. It hands the finished trace to one store, which the toolbar and agents read from, and to any number of exporters, which push to external backends.

Data model

A trace describes exactly one operation (a request, a command or a message). It consists of spans for everything that takes time and snapshots for state.

Trace

Field

Content

traceId

32 hex characters, W3C Trace Context

type

http, console or messenger

start, duration

Start time and duration of the whole operation

status

ok or error

level

Detail level used for recording (minimal or full)

resource

Fixed facts about the application: service.name, service.version, deployment.environment.name

spans

List of spans

snapshots

List of snapshots

Span

Field

Content

spanId, parentId

16 hex characters. parentId builds the tree

name

Readable name, e.g. GET /articles/{id} or SELECT articles

kind

server, client, internal, producer or consumer

start, duration

Start time and duration

attributes

Key-value pairs, names per the OTel semantic conventions

status

ok or error, with exception.type and exception.message on failure

Snapshot

Field

Content

type

Kind of state, e.g. security, form or collector.<name>

data

Structured data. In stage A of the profiler bridge, the serialized collector object

spanId

Optional, when the state belongs to a specific span

Why OTel names and W3C IDs

Both cost nothing now and save work later. With standard attribute names the OTel export is a plain mapping, and agents find the same fields everywhere. With W3C IDs the trace ID can travel in the traceparent header to HttpClient and Messenger, so a worker keeps writing to the same trace.

Detail levels

Dev and prod write the same spans. The level only decides which attributes are set. The split below is a proposal.

Source

minimal (prod)

added at full (dev)

HTTP request

Method, route, status, duration

Headers, query parameters, session

Doctrine

SQL without parameters, connection, duration

Parameters, types, backtrace

HttpClient

Method, host, status, duration

Full URL, headers

Messenger

Message class, transport, duration

Stamps, payload

Exception

Class, message, file and line

Full stack trace

Snapshots

none

all (form, security, routing, collectors)

Example

One trace as a single NDJSON line, wrapped here for reading:

Abstraction layer

The public API is two interfaces. Anyone who instruments code only needs to know these.

Use in an instrumentation

Implementations

Recorder: keeps the running trace and the stack of open spans in memory. When the operation ends, it hands the trace to the store and the exporters.

NullRecorder: does nothing and returns a NullSpan. It is active when Recorder is switched off or an operation is not sampled. Instrumentations can call isRecording() to skip expensive preparation.

Rules for the core

No dependency beyond symfony/contracts and PSR interfaces.

The recorder implements ResetInterface, so in worker mode (FrankenPHP, RoadRunner, Messenger workers) no trace leaks into the next operation.

A cap on spans per trace protects memory. Once it is reached, further spans are counted but no longer stored.

A failure inside Recorder must never break the request. Exceptions from stores and exporters are caught and logged.

Stores and exporters

Stores and exporters are two separate roles: an exporter only writes, a store can also read. The toolbar and agents need a store because they have to fetch traces again.

Criteria filters by time range, type, route, status and minimum duration, and limits the count. find() returns summaries only; read() fetches the full trace.

Planned backends

Backend

Role

Use

Note

Filesystem

Store

Dev, local

One trace per line (NDJSON), an index file for find()

Redis

Store

Prod

TTL per trace, sorted sets as index

Doctrine

Store

Prod without Redis

Later, not in the spike

Sentry

Exporter

Prod

Mapping onto Sentry's span model

OTLP

Exporter

Prod

For Grafana, Datadog and other OTel backends

In-memory

Store

Tests

For assertions on recorded spans

Configuration

By DSN, as with Mailer and Messenger. One store, any number of exporters.

Custom backends plug in through one factory per DSN scheme, the same way transport factories do.

Write path

Spans collect in memory during the operation. No I/O per span.

Writing happens once at the end: on kernel.terminate, on console.terminate, or after a message has been handled. By then the response is already with the client.

The store and the exporters run one after another. If one fails, the others still run.

Retention belongs to the store: a TTL in Redis, a maximum count or age on the filesystem.

Profiler integration

The profiler puts its data into Recorder in two stages. Stage A works for every existing collector on day one; stage B makes a collector agent-readable and fit for prod.

Stage A: the profiler storage writes into Recorder

A RecorderProfilerStorage implements the existing ProfilerStorageInterface and replaces the file storage.

On write(), each collector of the profile becomes one snapshot of type collector.<name>, attached to the running trace.

The profiler token is the trace ID, so X-Debug-Token and the toolbar URL keep working.

On read(), the storage rebuilds the Profile from those snapshots. Panels and Twig templates stay untouched.

find() and purge() delegate to the Recorder store.

No collector has to change, including third-party ones (Doctrine, Sulu, API Platform and others).

Stage A is dev-only. Collector data is serialized PHP, which the toolbar can render but an agent can hardly read, and it is unfiltered.

Stage B: collectors provide structured data

A collector opts in by implementing one extra interface:

record() writes structured snapshots, or nothing at all when an instrumentation already produces spans for that data.

The bridge skips the serialized snapshot for any collector that implements the interface.

The collector honours $recorder->level(), so it can run in prod at minimal.

The toolbar is a view

The toolbar and the profiler pages keep reading a Profile by token. With stage A that profile comes from the Recorder store. As collectors move to stage B, their panels read from spans and structured snapshots instead. The old file storage can be removed once the bridge is the default.

No duplicate data

The rule: one instrumentation point per data source, and the collector becomes a view on the spans instead of a second source. Doctrine is the worked example.

1. Only one middleware measures

Today the Doctrine debug middleware feeds the DebugDataHolder, and the collector reads from it. A Recorder middleware next to it would capture every query twice. So the Recorder middleware replaces the debug middleware whenever Recorder is active.

2. The bridge skips what already exists as spans

The stage A bridge writes a snapshot for every collector unless it is marked as covered. There are two ways to mark it:

The collector implements RecordableCollectorInterface. Then there is no serialized snapshot.

For collectors we do not own, the instrumentation declares what it replaces:

3. The panel reads from the spans

The existing Doctrine panel keeps working through a collector that builds its data from the spans when the profile is loaded. getQueries() returns the same structure as before; only the origin changes. The Twig template stays as it is.

4. More detail in dev is not a second record

Dev needs parameters, types and a backtrace. Those are extra attributes on the same span, set when the level is full.

What is not duplicated and stays

The Doctrine collector also holds state that is not queries: entity mappings, schema errors, cache statistics. That remains a snapshot. replaces should therefore cover only the query part of a collector, and the collector supplies the rest through record().

HttpClient, Messenger and Cache follow the same four steps.

Fit for prod

Recorder differs from "the profiler in prod" in four ways: it has an overhead budget, it samples, it redacts, and it has no web interface.

Overhead

No I/O during the request. Spans are plain objects in memory, written once after the response.

No debug decorators. The Traceable* classes depend on kernel.debug and are too expensive for prod. Recorder uses its own thin instrumentations.

No serialization of object graphs at minimal. Attributes are scalars and short strings.

The budget per request is not set yet. The spike measures the overhead with and without Recorder and sets the target from that.

Sampling

Because the whole trace sits in memory until the operation ends, the decision to keep it can be made at the end:

Always keep traces with an error.

Always keep traces slower than a configured threshold.

Keep a configured share of the rest.

A trace that is dropped costs only the memory it used. Operations excluded up front (health checks, asset routes) get the NullRecorder and cost nothing.

Redaction

At minimal, values that can carry personal or secret data are not recorded at all: SQL parameters, request bodies, cookies, session content.

Headers go through an allowlist. Authorization, Cookie and Set-Cookie are never recorded.

Query strings and URLs pass a redactor that masks configured parameter names (token, password, api_key and so on).

A RedactorInterface lets applications add their own rules. It runs before anything reaches a store or exporter.

Access

No routes in prod. Recorder registers no controller outside dev.

Reading goes through the store: the CLI on the server, or the backend an exporter writes to.

The toolbar and profiler pages stay bound to kernel.debug, as today.

Agent access

Agents read traces through a standalone reader that needs only the store DSN, not the booted application. Mate calls it directly,CLI commands that Mate exposes, backed by the configured store. The same commands work locally and againston a prod server.

Reading without the app

Reader in the core. It builds the store from a DSN and provides find(), read() and the findings. No kernel, no container.

Two entry points. A Mate extension calls the reader directly, and vendor/bin/recorder offers the same as a CLI. The recorder:* console commands are thin wrappers around it.

Local. Mate reads the filesystem store through a file:// DSN.

Remote. Either a read-only Redis user, or ssh <host> vendor/bin/recorder for the filesystem store. No port and no route is opened.

Consequences. The storage format is a versioned public contract, redaction must be complete on write, and the reader never unserializes stage A snapshots.

Commands (proposal)

Command

Returns

recorder:traces

Summaries of recent traces. Filters: --type, --route, --status, --slower-than, --since, --limit

recorder:trace <id>

One trace: root span, span tree with durations, derived findings

recorder:trace <id> --span=<spanId>

One span with all attributes

recorder:trace <id> --snapshot=<type>

One snapshot

recorder:stats

Aggregates over a time range: slowest routes, most frequent queries, error counts

Output

JSON by default when called by an agent, a readable table for people (--format).

Two tiers: a compact summary first, full detail only on request. A trace with 400 spans must not flood the context of an agent.

Stable field names, identical to the data model above.

Derived findings

Recorder computes a few findings when a trace is read, so the agent does not have to rediscover them:

N+1 candidates: the same normalized SQL repeated above a threshold under one parent span.

Slowest spans: the top spans by own time, excluding children.

Duplicate HTTP calls: identical outgoing requests within one trace.

Skill

A skill shipped with the package tells the agent when to use which command: start with recorder:traces --slower-than for a performance question, with --status=error for a bug report, then drill into one trace.

Spike

The spike proves one claim: a single recording can feed the toolbar in dev and an agent in prod, at an overhead that is acceptable in prod.

Scope

Core: RecorderInterface, SpanInterface, Recorder, NullRecorder, Trace model

Kernel listener: one root span per request, flush on kernel.terminate

Doctrine middleware: one span per query, replacing the debug middleware

HttpClient decorator: one span per outgoing call

Filesystem store (NDJSON) and Redis store

Stage A bridge: RecorderProfilerStorage, toolbar reads from the Recorder store

Stage B example: the Doctrine panel reads its queries from spans

Two commands: recorder:traces and recorder:trace <id>, callable through Mate

Sampling: rate, always on error, slow threshold

Benchmark: the same requests with Recorder off, at minimal and at full

Left out on purpose

Sentry and OTLP exporters, Messenger and Console instrumentation, trace propagation across processes, redaction beyond "do not record at minimal", any new UI.

Success criteria

The toolbar and the Doctrine panel work unchanged in dev, with data coming from the Recorder store.

No query appears twice in a trace.

The benchmark gives a number for the overhead at minimal, and that number is small enough to argue for prod use.

An agent finds an N+1 problem from a trace recorded in the prod environment, using only the two commands.

Demo

A small app with a deliberate N+1 on one route. Run it in prod mode with Redis as the store, send traffic, then ask a coding agent why the route is slow. The agent lists slow traces, opens one, reads the finding and proposes the fix.

Roadmap after the spike

Each step is useful on its own, and nobody loses anything on day one.

Spike. Core, three instrumentations, two stores, stage A bridge, benchmark. Lives in its own repository.

Align with Symfony AI. Talk to Christopher Hertel about the OTel bridge in Symfony AI. That bridge needs to ship with symfony/ai 1.0 and currently does something different, so this follows the spike. The aim is shared attribute names and one way to propagate the trace ID.

RFC in symfony/symfony. Reference #46225 and #28957, link the spike and the benchmark numbers. Position Recorder as a recording layer, not as the profiler in prod.

Remaining instrumentations. Messenger, Console, Cache, Mailer, Twig, Security. Trace propagation through traceparent to HttpClient and Messenger.

Exporters. Sentry first, then OTLP.

Stage B for core collectors. One collector at a time, each following the Doctrine pattern.

Bridge becomes the default. RecorderProfilerStorage replaces the file storage; the old storage is deprecated.

Open questions and risks

The largest risk is acceptance in core, not the technology. The documented position is that the profiler never runs in prod.

Open questions

Where does the code live after the spike: its own repository, symfony/ai next to Mate, or a component in symfony/symfony?

Component or bundle? The core could be a component (symfony/recorder), the wiring a part of FrameworkBundle.

What is the overhead target for minimal? The spike has to supply the number.

Is Criteria enough for find(), or do agents need free-form queries on attributes?

How does replaces address part of a collector (queries only) rather than the whole collector?

How are sub-requests modelled: child spans of the main request, or separate traces linked by ID?

Messenger: does a handled message continue the trace of the dispatching request, or start a new trace with a link?

Does the Sentry exporter build on the Sentry SDK, or send through OTLP?

How does Recorder relate to Stopwatch? Options: Stopwatch events become spans, or Stopwatch stays separate.

Should tests get an assertion API on recorded spans (in-memory store), similar to the profiler in functional tests?

Risks

Risk

Mitigation

Core team sees it as "the profiler in prod"

Different name, different positioning, benchmark numbers, no web access in prod

Third-party collectors never move to stage B

Stage A keeps them working indefinitely in dev; stage B is only needed for prod and agents

Two tracing approaches in the ecosystem (Recorder and the Symfony AI bridge)

Align attribute names and propagation after the spike

Sensitive data leaks into a store

Nothing sensitive recorded at minimal, allowlists, redactor before any write

The abstraction drifts away from OTel

OTel names and W3C IDs from day one, OTLP exporter as a conformance check

Memory growth on long-running workers

Span cap per trace, reset after every operation

Name

The name is Recorder. It fits Symfony's plain component names (Mailer, Messenger, Scheduler), says what it does, and works for dev and prod alike. The working title was Inspector.

Candidate

Verdict

Reason

Recorder

Chosen

Only very small packages use the word, e.g. the Latta Symfony Recorder

Inspector

Dropped

Taken by Inspector (inspector.dev), a monitoring tool with a Symfony bundle, and by symfony/ux-inspector

Witness

Dropped

in-toto Witness (supply-chain security) and Witness Observe by WitnessAI, a commercial product close to AI and observability

Telemetry

Dropped

Too generic, and already used by the Flow PHP telemetry bundle and by the telemetry namespace in the Symfony AI bridge

Two caveats. Many developers link "record and replay" with HTTP mocking (php-vcr), so the tagline should draw the line. And nobody has yet checked Packagist and GitHub directly for symfony/recorder, or run a trademark search.

Sources

The facts in "Where things stand" and "Name" come from a web search on 4 December 2026. The linked pages were found through search results; they have not all been read in full.

Symfony Profiler documentation

symfony/symfony #28957: expose app metrics in production

symfony/symfony #24077: deprecate the profiler matcher option

symfony/symfony #46225: RFC observability components

Symfony blog: Mate, an agent's way into your runtime

Laravel Nightwatch FAQ

chr-hertel/ai #71: telemetry, feedback and evaluation with Symfony AI

Shopware profiling documentation