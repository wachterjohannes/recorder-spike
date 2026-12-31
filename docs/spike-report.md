# Spike report: Symfony Recorder

As of 2026-12-13, with an addendum of 2026-12-14. Raw data under `bench/results/`, evidence under `evidence/`.

**The valid overhead numbers are in the [addendum](#addendum-2026-12-14-the-gap-between-micro-benchmark-and-end-to-end).** With a correct prod setup the file store at minimal costs +0.23 ms CPU per request. A second run on 2026-12-31, with nine instrumentations and on a busy machine, gives +0.20 ± 0.02 ms. The overhead tables in the first part come from a run without a classmap and are 0.1 to 0.2 ms too high.

## Machine

MacBook Pro, Apple M1 Pro, 10 cores, 32 GB, macOS 23.2.0 (Darwin). PHP 8.4.15 NTS, OPcache on, JIT off, no Xdebug (`bench/php.ini`).
nginx 1.31 and php-fpm (pm=static, 8 workers) on the host. wrk 4.2.0, k6 2.4.0. Redis 7 and Postgres 17 in Docker Desktop.
It is a laptop. No pinned cores, no dedicated machine. Nothing heavy ran next to it, but thermals and background services are not controlled.
The A/A pair (A2 against A) shows the noise: CPU ±0.02 ms, throughput ±200 req/s (c=8), p50 ±0.1 ms.

## Success criteria

| # | Criterion | State | Evidence |
|---|---|---|---|
| 1 | Toolbar and Doctrine panel unchanged in dev, data from the Recorder store | shown, only at level full | `evidence/phase2/*.png`, `ProfilerBridgeTest` |
| 2 | No query twice | shown | `testEveryQueryAppearsExactlyOnce`, parity test against the real debug middleware |
| 3 | A number for the overhead at minimal | shown, see below. Above the proposed threshold | `bench/results/e2e/` |
| 4 | An agent finds the N+1 from a prod recording with two commands | shown, 3 blind runs (2 in the PoC, 1 in the prod demo with Redis) | `evidence/poc/agent-n1.md`, `evidence/phase3/agent-prod-demo.md` |

## Overhead at minimal (`/typical`: 10 queries + 1 HTTP call, A = bundle not loaded)

Outdated: run of 2026-12-13 without a classmap. The valid numbers are in the addendum.

Difference to A, paired, 10 repetitions, mean ± 95 % interval. Variants: B off, C sampling 0, D file store, E Redis (new connection per request), E2 Redis persistent, F level full + file.

| | CPU ms/request | Throughput c=8 | Throughput c=32 | p50 fixed 600 req/s | p95 fixed 600 req/s |
|---|---|---|---|---|---|
| B | +0.09 ± 0.03 | −4 % | −11 % | +0.10 ms | noise |
| C | +0.30 ± 0.02 | −12 % | −17 % | +0.25 ms | noise |
| D | +0.41 ± 0.02 | −15 % | −18 % | +0.17 ms | noise |
| E | +0.57 ± 0.02 | −37 % | port exhaustion | +0.57 ms | noise |
| E2 | +0.61 ± 0.01 | −36 % | −36 % | +0.32 ms | +9.6 ± 8 ms (Docker load) |
| F | +0.54 ± 0.04 | −26 % | −23 % | +0.25 ms | +25 ± 11 ms |

Absolute: A needs 2.3 ms CPU per request. D needs 2.7 ms.
Mixed traffic (90/8/2 `/typical`, `/nplus1`, `/fail`) at 600 req/s: D CPU +0.43 ms, p50 +0.18 ms.
`/nplus1` (201 queries): D +2.3 ms CPU on 15.5 ms (+15 %), on `/empty`: +0.26 ms.

### Against the thresholds proposed in the findings

| Criterion | Threshold | Measured | Result |
|---|---|---|---|
| CPU at minimal (D against A) | < 0.3 ms | +0.32 to +0.43 ms | not met |
| p95 at a fixed rate | within noise | D within noise (+1.3 ± 2.5 ms), F not | met for D |
| Throughput loss at saturation (D, E) | < 2 % | D −15 %, E2 −36 % | not met |
| Extra peak memory, `/typical` | < 100 KB | D +56 KB | met |
| Peak memory at the span cap, `/heavy` | < 1 MB | D +1.39 MB | not met |
| Memory slope in worker mode | 0 over 100,000 | 0 (A, D, E), simulated loop | met, only simulated |
| Cost when switched off (B against A) | within noise | +0.09 ms CPU, −4 % throughput | not met, small |
| A failure of Recorder changes an answer | never | 0 non-200 in all fault runs | met |

Reading: with 2.3 ms the route is very light. The loss of 15 % in the closed load test is the other side of 0.4 ms on 2.3 ms. On a route that takes 50 ms it would be 1 %. That is a calculation, not a measurement.
C shows: of the 0.41 ms of D, 0.30 ms go to the recording itself and only 0.11 ms to writing the file.

### Deviation from the micro-benchmark

The micro-benchmark (`bench/results/micro/`) measures 0.91 µs per span and 1.5 µs per query. `/typical` has about 25 spans. That would give less than 0.05 ms. Measured are 0.30 ms (C).
The gap is not explained. Hypothesis, not checked: fixed costs per request (loading classes, building objects, the container) are invisible in a loop benchmark.
The assumptions of the findings (0.75 µs, 640 B per span) could not be confirmed: measured 0.91 µs and 750 to 800 B. 0.75 µs only showed up in the rebuild with Xdebug.

## Store failures (Redis behind Toxiproxy, 8 connections, 8 s, 3 runs each)

Answers: all 200 in every run. Log lines per run: 0 to 8 (plan: one). The circuit breaker works across processes through a marker file. Several workers can trip it at the same moment.
Throughput with the fault is above normal operation, because the write is skipped. The largest client value was 260 ms (one timeout, `timeout=0.25`) when the breaker trips while all workers hang in `kernel.terminate`.

| Case | Throughput median | Max client latency |
|---|---|---|
| normal | 1785 req/s | 55 ms |
| +500 ms latency | 2315 | 260 ms |
| timeout (blackhole) | 2336 | 260 ms |
| connection reset | 2495 | 9 ms |
| Redis down | 2469 | 36 ms |

More cases, all with a test: the store throws, garbage, a slow store, a fatal error (the trace is written anyway), 50 workers write to one file, a read-only directory (one log line, no PHP warning), client abort (300 clients, 301 requests served, 301 traces, no duplicates). Postgres: `pg_sleep` keeps the real duration, `statement_timeout` gives an error span, a unique violation leaves no value in the trace, slow sampling keeps the trace despite rate 0.
Not tested: a full disk (only a read-only directory), exporters (not in scope).

## What does not hold in the concept

1. The profiler token cannot be set equal to the trace ID. `Profiler::collect` creates it inline with `random_bytes(3)`. The spike maps the two through the snapshot `profile` and `symfony.profiler.token`.
2. `static` remembers nothing under php-fpm. Every function across requests (circuit breaker, log throttle) needs shared state. The spike uses a marker file (`Store\Gate`).
3. Redis without a persistent connection exhausts the ports at about 1500 req/s on the Mac. Result: variant E collapses at c=32. `persistent=1` solves it and is a DSN parameter.
4. Minimal is not minimal once the profiler writes along. Collector dumps contain body, cookies, headers and Doctrine log lines with parameters. The spike only stores them at level full. Consequence: toolbar and panels only work at full.
5. A stack trace does not belong at minimal unless the arguments are removed by own code (`zend.exception_ignore_args` is Off here). The spike builds its own trace without arguments.
6. `getQueries()` requires 0-based parameter keys. The panel converts that in `SpanDebugDataHolder`.
7. `http.route` as a template is missing. There is only `symfony.route.name`. It would need a cache warmer.
8. Redis index: filters apply after the cap (500, with a filter 5000). Old errors behind many good requests are invisible otherwise. The token now has a key of its own.

## Known limits of the spike

- Sub-request profiles are lost (error page with `handle_all_throwables`). The exception panel and "previous token" then return 404.
- Doctrine panel: transactions (START, COMMIT) and the stopwatch are missing. The ORM mapping is empty on read. `max_spans` 1000 cuts off queries. Minimal plus profiler shows the panel without parameters.
- HttpClient: only `http_client`, no scoped clients. `base_uri` is missing in the span name when it sits in the transport.
- `unserialize` of the snapshots: whoever can write to the store can inject objects. The store has to be as trusted as the app.
- Console profiles (`--profile`) are lost, because no trace is running.
- Mate: `symfony/ai-mate` can be installed (v1.0.0-BETA1). No extension is built. Access goes through `bin/recorder`.

## Deviations from the plan

No dedicated machine. No FrankenPHP (needs `php-zts` from an untrusted tap, rejected). Soak as a simulated worker loop in the CLI, not real worker mode. Redis through Docker Desktop (port forwarding inflates the latency, the E2 and F values hold for this setup). Only Predis tested, not `ext-redis`.
The first E values (new connection per request, c≥8) are distorted by port exhaustion and stay as raw data. Valid are E2 and the runs under `redis-persistent-*`.

## Addendum 2026-12-14: the gap between micro-benchmark and end-to-end

Question: the micro-benchmark suggested less than 0.05 ms, measured were 0.30 ms (C) and 0.41 ms (D). Where does the rest come from?
Scripts under `bench/gap/`, raw data under `bench/results/gap-*` and `bench/results/e2e/classmap-20261214-170812/`.

### Result

The gap has three causes. The largest was a mistake in the benchmark setup, not in Recorder.

1. **Autoloader without a classmap (setup mistake).** The demo app ran without `composer dump-autoload --classmap-authoritative`. On `/typical` Recorder loads 23 files more than the baseline. Each one cost about 4 µs. With a classmap the surcharge of C in php-fpm falls from +222 µs to +133 µs per request. The baseline itself falls from 1.50 ms to 0.89 ms.
2. **The hot loop underestimates.** The micro-benchmark measured 1.5 µs per query on a reused statement. The path of the ORM (a new statement per query) costs 1.8 µs in the hot loop. In a real request it is 5.9 µs ± 0.15 (`/nplus1`, paired, 400 requests). A test with other work between the queries lifts the value from 2.0 to 2.6 µs (50 µs of PHP work) up to 13 µs (16 MB of memory touched). That shows the direction. The exact size in a real request is not attributed piece by piece.
3. **Fixed costs per request that no loop sees.** Paired in one process, classes already loaded: `/empty` +16 µs (listener, root span, finish). On `/typical` +81 µs. Of that 26 µs for the HttpClient decorator for one call, 24 µs for the ten query spans, 15 µs for the statement wrappers, 16 µs fixed. Writing the file costs another 43 to 67 µs, after the answer.

Ruled out: the garbage collector (the same difference with `gc_disable()`) and loading classes after preload (only about 10 µs more).

### Measured again with a correct prod setup (`/typical`, c=8, 10 repetitions, paired against A)

| | CPU ms/request | Throughput | p50 fixed 600 req/s | p95 fixed 600 req/s |
|---|---|---|---|---|
| A absolute, classmap | 1.20 | 5248 req/s | 1.17 ms | 1.41 ms |
| B (off) | 0.000 ± 0.007 | within noise | | |
| C (record, do not write) | +0.146 ± 0.015 | −9 % | +0.11 ms | +0.12 ms |
| D (file store) | +0.230 ± 0.006 | −14 % | +0.10 ms | +0.12 ms |
| D with classmap and preload | +0.225 ± 0.008 | −15 % | not measured | not measured |

A/A noise in this run: CPU ±0.005 ms, throughput ±63 req/s.

### Measured again on 2026-12-31, with nine instrumentations (`/typical`, c=8, 10 repetitions, paired against A)

The demo app is larger now: SecurityBundle, Mailer, Messenger, Symfony 8.2.3. The machine was busy during the run.

| | CPU ms/request | Throughput | p50 fixed 600 req/s | p95 fixed 600 req/s |
|---|---|---|---|---|
| A absolute | 1.32 | 4903 req/s | 1.23 ms | 1.51 ms |
| B (off) | +0.005 ± 0.022 | within noise | | |
| C (record, do not write) | +0.188 ± 0.010 | −8 % | +0.13 ms | +0.15 ms |
| D (file store) | +0.201 ± 0.017 | −11 % | +0.10 ms | +0.07 ± 0.09 ms |
| DX (file store, export message) | +0.324 ± 0.026 | −17 % | not measured | not measured |
| E2 (Redis, persistent) | +0.503 ± 0.017 | −46 % | not measured | not measured |
| F (full, file store) | +0.353 ± 0.020 | −20 % | not measured | not measured |

A/A noise in this run: CPU ±0.018 ms, throughput ±136 req/s. C and D are closer together than on 2026-12-14. The run
does not say why.

### Against the thresholds

- **CPU at minimal below 0.3 ms:** now met. D costs 0.23 ms, C 0.15 ms.
- **Cost when switched off:** now met. `enabled: false` no longer registers a Doctrine middleware. B cannot be told apart from A.
- **Throughput loss below 2 %:** still not met (−14 %). The route only needs 1.2 ms CPU. 0.23 ms are 19 % of that. The threshold cannot be reached for a route this light. It works better as an absolute number.
- **p95 at a fixed rate:** +0.12 ms, outside the noise (±0.02 ms), but small.

The tables further up come from the run without a classmap. They stay valid as raw data, but the deltas are about 0.1 to 0.2 ms too high.

### What could still be gained (not done, estimate from the single measurements)

- HttpClient decorator: 26 µs per call through `AsyncResponse`. A thin response wrapper as in `TraceableHttpClient` would be cheaper.
- File store: 43 to 67 µs per request. Two `stat` calls and `LOCK_EX` per write.
- Query path: the regex and counters per query (about 1.5 µs of 5.9 µs) could be cached per SQL text or moved to the finish.
- Unknown on Linux: `random_bytes` per span is a syscall there. Only macOS was measured.

## Quality

PHPUnit: 66 tests, 762 assertions, green (4 of them against Postgres and 4 against Redis). PHPStan level 8 without errors. php-cs-fixer clean.
