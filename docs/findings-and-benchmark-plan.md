# Symfony Recorder – Findings and benchmark plan

Dec 13, 2026 · Johannes Wachter

Recording at `minimal` costs about 0.75 µs and 640 bytes per span in a first micro-benchmark, so a PHP extension is not needed and the real risks are span count and the flush. This page collects the findings since the [concept](concept.md) and describes how to measure overhead and failure behaviour properly in the spike.

## Overhead

A typical request with 20 to 100 spans costs under 0.1 ms while it runs and about the same again after the response. The numbers come from a synthetic micro-benchmark and are a lower bound.

| Spans per trace | Recording | Memory | JSON encode | NDJSON append |
| --- | --- | --- | --- | --- |
| 100 | 0.07 ms | 62 KB | 0.05 ms | 0.03 ms |
| 1,000 | 0.74 ms | 621 KB | 0.5–0.9 ms | 0.27 ms |
| 10,000 | 8.6–9.0 ms | 6.4 MB | 7.4–7.7 ms | 3.6–3.8 ms |

Setup: PHP 8.3.6 CLI with OPcache in a cloud container, two runs. Each span is a plain object with a random ID, two `hrtime()` calls and four attributes. The benchmark has no Doctrine wrapper, no redaction and no Redis. On disk a span takes about 350 bytes.

### Where the cost really sits

- **Span count.** Imports, batch commands and long handlers produce tens of thousands of queries. With a cap of 1,000 spans a trace stays under 1 MB.
- **Strings kept alive.** The 640 bytes do not include the SQL text, because PHP only references it. The span keeps it in memory until the flush, so `db.query.text` needs a length limit for bulk inserts.
- **The flush blocks the worker.** After `kernel.terminate` the client has its response, but the FPM or FrankenPHP worker is still busy. This costs throughput, not latency. A Redis write probably takes 0.2 to 1 ms (not measured).
- **Tail sampling only saves the flush.** Every request pays for recording, even when the trace is dropped afterwards.
- **`full` is a different class.** Backtraces, parameters and serialized collector snapshots cost many times more. That equals today's profiler and stays in dev.
- **Work that belongs on the read path.** SQL normalization for the N+1 finding and all aggregation should run when a trace is read, not when it is written.

## PHP extension

Recorder stays pure userland for the spike and the RFC. An extension, in C or Rust, would bring three things, and Recorder needs none of them.

| Benefit | Why it does not matter here |
| --- | --- |
| Cheaper spans, perhaps 0.1 instead of 0.75 µs (estimate) | Saves about 0.06 ms at 100 spans |
| Auto-instrumentation through function hooks | Symfony has clean extension points: DBAL middleware, HttpClient decorators, events |
| Flush outside the worker | The only real gain, but it needs a background thread or a sidecar, and "no daemon" is a non-goal |

The cost is acceptance. The concept itself names the extension requirement of the official OpenTelemetry package as a problem. A core component that requires an extension would hardly pass an RFC, and it would need maintenance per PHP version, thread-safety mode and platform.

Rust is feasible in principle: `ext-php-rs` exists, and the Datadog PHP profiler is written in Rust. That does not change the calculation.

The door stays open if `RecorderInterface` is cut so that an optional native implementation can take over when it is loaded. Whether that is ever needed is a result of the benchmark below.

## Minimal level for agents

`minimal` is enough for most performance and error questions, because the agent also has the code. Route, span tree with durations and SQL without parameters, combined with the repository, usually give the diagnosis. In dev, Mate gets `full` anyway, so this only concerns prod.

| Question | Works at `minimal` | Reason |
| --- | --- | --- |
| N+1 and slow queries | Yes | Needs only normalized SQL and duration |
| Where the time goes | Yes | Database, external call or own code, read from the span tree |
| Locating an error | Yes | Exception class, message, file and line lead to the code |
| Patterns across many traces | Yes | Slowest routes, most frequent queries, error rates |
| Bugs that depend on input | No | No parameters, body or query values to reproduce the case |
| "Why did user X see this" | No | Security, form and session state are snapshots, absent at `minimal` |
| Queries slow only for some values | No | Without values the difference is invisible |

### Three gaps to close

All three are cheap and carry no sensitive data.

1. **Origin of a query.** In the spike, 30 identical queries hang directly under the root span and the agent has to guess which code issues them. Put the controller on the root span (`code.function`) and record one caller frame from the n-th repetition of the same statement. The backtrace is then paid only where an N+1 is likely.
2. **Stack trace on exceptions.** The concept moves it to `full`. Without arguments it holds no personal data, and PHP has already built it when the exception is thrown. It should be part of `minimal`.
3. **Log correlation.** The trace ID as a Monolog field, so the agent gets from a trace to the log lines of the same request.

Open question for the concept: a targeted upgrade, where one route or one request is recorded at `full` with redaction for a limited time. Not part of the spike.

## Scope and effort

The minimal PoC is about one person-day, the full spike 8 to 12. Both figures are estimates from the scope in the concept.

**Minimal PoC** proves the agent path only: an agent finds an N+1 from a trace recorded in prod mode.

- Core as concrete classes (`Recorder`, `Span`, `Trace`), level `minimal` only
- Kernel listener: root span per request, flush on `kernel.terminate`
- Doctrine middleware: one span per query
- Filesystem store: one NDJSON line per trace, no index
- `recorder:traces` and `recorder:trace <id>` with JSON output and the N+1 finding

**Full spike** adds the toolbar side and the numbers.

| Building block | Days | Note |
| --- | --- | --- |
| Core with interfaces, `NullRecorder`, levels, span cap, reset | 1 |  |
| Kernel listener | 0.25 |  |
| Doctrine middleware replacing the debug middleware | 0.5–1 | Needs a compiler pass against the DoctrineBundle wiring |
| HttpClient decorator | 0.5 |  |
| Filesystem store with index, Redis store | 1–1.5 |  |
| Stage A bridge (`RecorderProfilerStorage`) | 1–2 | Sub-requests and parent/child profiles are not modelled yet |
| Stage B example: Doctrine panel from spans | 1–2 | Largest uncertainty: `getQueries()` must return the old structure exactly |
| Two commands, N+1 finding, Mate | 1 |  |
| Sampling | 0.5 |  |
| Benchmark | 0.5–1 | See the plan below |
| Demo app | 0.5 |  |

Dropping the Redis store and the HttpClient decorator saves about 1.5 days without losing a success criterion, as long as the demo runs on the filesystem store. The recommended order is minimal PoC, then stage A, then the Doctrine panel.

## Benchmark plan

The benchmark measures three layers separately, because an end-to-end number alone does not say where the cost comes from, and a micro-benchmark alone does not say whether it matters.

| Layer | What runs | Tool | Answers |
| --- | --- | --- | --- |
| Micro | Recorder alone: `start()`, `end()`, attributes, encode, `NullRecorder` | PHPBench | Cost per span in µs and bytes |
| Component | Doctrine middleware and HttpClient decorator, with and without Recorder, against SQLite in memory and `MockHttpClient` | PHPBench | Cost the wrappers add per call |
| End to end | Demo app in prod mode under load | k6 with constant arrival rate | Effect on latency, throughput, CPU and memory |

### Variants

Every end-to-end run compares the same build in these configurations.

| Variant | Configuration | Isolates |
| --- | --- | --- |
| A | Bundle not installed | Baseline |
| B | Installed, disabled (`NullRecorder`) | Cost of the instrumentation wiring |
| C | `minimal`, sampling keeps nothing | Recording without flush |
| D | `minimal`, keeps everything, filesystem store | Recording plus file flush |
| E | `minimal`, keeps everything, Redis store | Recording plus network flush |
| F | `full` | Dev cost, for comparison with today's profiler |

### Routes

| Route | Content | Purpose |
| --- | --- | --- |
| `/empty` | No query, small response | Fixed cost per request |
| `/typical` | 10 queries, one outgoing HTTP call | The number for the RFC |
| `/nplus1` | 200 queries in a loop | Many spans, the demo case |
| `/heavy` | 5,000 queries | Span cap and memory |
| `/fail` | Throws after 5 queries | Error path, see fault simulation |

### Metrics

- **Latency** as p50, p95 and p99 at a fixed rate of about half the capacity. A constant arrival rate avoids the error of closed-loop tools such as `ab`, which slow down with the server and hide the slow requests.
- **Maximum throughput** at saturation. The flush runs after the response, so latency does not show it. Throughput does.
- **CPU time per request** from the PHP-FPM access log (`%C`), independent of Recorder's own timing.
- **Peak memory per request** from the PHP-FPM access log (`%M`). In worker mode, call `memory_reset_peak_usage()` at request start and log the peak at the end.
- **Memory over time.** A soak run of 100,000 requests in FrankenPHP worker mode, recording `memory_get_usage()` after each reset and the resident memory of the worker. The slope must be zero.
- **Stored size** per trace in bytes, on disk and in Redis.

### Load profiles

Latency and throughput need different load models. Parallel users in a closed loop, as `ab` produces them, are the right model for throughput and the wrong one for latency.

| Profile | Load | Tool | Yields |
| --- | --- | --- | --- |
| Fixed rate | Constant arrival at about half the capacity | k6 `constant-arrival-rate` | Latency percentiles |
| Concurrency sweep | 1, 2, 4, 8, 16, 32 and 64 parallel users, 60 s each | `ab -k -c N -t 60`, or k6 `constant-vus` | Maximum throughput and the saturation point per variant |
| Overload | Four times as many users as workers | Same as the sweep | Queueing, and how long the flush holds workers |
| Mixed traffic | 90 % `/typical`, 8 % `/nplus1`, 2 % `/fail` | k6 | A realistic blend. `ab` cannot do this, it requests one URL |

- Fix the number of workers (`pm = static`, for example 8), so saturation is defined and comparable between variants.
- One user gives the cost per request without contention. The higher steps show contention, for example on the file lock of the filesystem store, which a single user never hits.
- `ab` is single-threaded. On `/empty` it can become the bottleneck itself. Check its CPU usage and switch to `wrk` if it is at 100 %.

### Method

1. Run on a dedicated machine with pinned CPU cores. Load generator, PHP and database each get their own cores. Numbers from a laptop or a shared container are only good for relative comparison.
2. Use prod settings: `APP_ENV=prod`, OPcache on with `validate_timestamps=0`, no Xdebug, the same dataset for every run.
3. Test both runtimes: PHP-FPM behind nginx, and FrankenPHP in worker mode.
4. Start with an A/A test, baseline against itself. The difference it shows is the noise floor. No claim below that floor is valid.
5. Warm up before every run, then interleave the variants (A, D, A, D) so drift hits all of them equally.
6. Run each variant at least 10 times. Report the median and the spread, and the difference to baseline with a confidence interval.
7. Commit the scripts, configuration and raw results to the spike repository, so anyone can repeat the run.

## Fault simulation

Two kinds of faults need tests: errors in the application, which Recorder must record correctly, and failures inside Recorder, which must never reach the user.

### Tooling

- **Fault routes in the demo app.** Each application fault is a route or a query parameter, so tests and load scripts trigger it by URL.
- **Toxiproxy** in front of Redis, the database and a stub HTTP upstream. It injects latency, timeouts and connection resets without code changes.
- **A `FaultyStore` decorator** that throws, sleeps or returns garbage on demand. A matching fake exporter does the same.
- **Functional tests with the in-memory store** for correctness. The same faults also run inside the load test, to see the behaviour under concurrency.

### Application faults

| Fault | How to trigger | Expected recording |
| --- | --- | --- |
| Exception in a controller | `/fail` throws | Trace status `error`, exception attributes set, always kept by sampling |
| Database error | Invalid SQL or a unique constraint violation | Query span has status `error`, the trace continues |
| Slow query | `SELECT pg_sleep(0.5)` | Trace kept by the slow threshold |
| Query timeout | `pg_sleep` above `statement_timeout` | Span ends with an error and the real duration |
| Upstream returns 500 | Stub upstream | HttpClient span has status `error` and the status code |
| Upstream hangs or resets | Toxiproxy timeout and reset | Span ends with an error, no open span remains |
| Exception in a sub-request | Fragment that throws | Recorded according to the sub-request model, still an open question |
| Fatal error | Exceed `memory_limit` or `max_execution_time` | `kernel.terminate` never runs. The test documents whether the trace is lost |
| Client aborts | Close the connection mid-request | Trace is still written once |

The fatal error case is a design question, not only a test. If traces of crashed requests matter, Recorder needs a fallback flush in a shutdown function, and those are exactly the traces an agent wants.

### Failures inside Recorder

| Fault | How to trigger | Expected behaviour |
| --- | --- | --- |
| Store unreachable | Stop Redis | Response unchanged, one log entry, flush gives up within a short connect timeout |
| Store slow | Toxiproxy adds 500 ms | Worker blocked at most for the configured timeout. Measure the throughput loss |
| Store throws | `FaultyStore` | Exporters still run, response unchanged |
| Exporter throws | Fake exporter | Store and other exporters still run |
| Directory read-only or disk full | Small tmpfs, `chmod` | Response unchanged, logged once and not once per request |
| Concurrent writes | 50 workers append to one file | Every line parses as JSON, the trace count equals the request count |
| Span cap reached | `/heavy` with a cap of 1,000 | 1,000 spans stored, the dropped count is correct, memory stays flat |
| Span never ended | Instrumentation without `finally` | Recorder closes open spans at flush and marks them |
| State leaks between requests | `/fail`, then `/typical`, in worker mode | Second trace has a new ID and no spans from the first |
| Attribute cannot be encoded | Binary data or invalid UTF-8 in SQL | Trace is still written, the value is substituted |

The log entry on store failure needs a rate limit. Otherwise an outage of Redis turns into a flood of log lines, which is its own incident.

## Pass criteria

The thresholds below are a proposal. The concept leaves the overhead budget open until the spike has numbers, and the first full run should confirm or correct them.

| Criterion | Proposed threshold | Measured on |
| --- | --- | --- |
| CPU time added at `minimal` | Under 0.3 ms per request | `/typical`, variant D against A |
| p95 latency added at `minimal` | Within the noise floor | `/typical`, fixed rate |
| Throughput lost at saturation | Under 2 % | `/typical`, variants D and E against A |
| Peak memory added | Under 100 KB | `/typical` |
| Peak memory added at the span cap | Under 1 MB | `/heavy`, cap of 1,000 |
| Memory slope in worker mode | Zero over 100,000 requests | Soak run |
| Cost when disabled | Within the noise floor | Variant B against A |
| Recorder failure changes a response | Never | All faults in the table above |
| Error traces kept | 100 % | `/fail` under load |
| Worker blocked by a dead store | At most the configured timeout | Store unreachable and store slow |

### Report

The benchmark report for the RFC contains:

- Hardware, PHP version, runtime and configuration
- The noise floor from the A/A test
- One table per route with all variants: latency percentiles, throughput, CPU time, peak memory
- The memory curve of the soak run
- The result of every fault as pass or fail, with the observed behaviour
- The micro-benchmark numbers per span, to explain the end-to-end result
