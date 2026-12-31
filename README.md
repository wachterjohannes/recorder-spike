# Symfony Recorder spike

A spike for Symfony Recorder: one recording layer for requests that feeds the profiler toolbar in dev and an AI agent
in prod. Every request produces one trace made of spans and snapshots. The toolbar, the CLI and agents read the same
recording.

This is a proof of concept, not a package to install. It exists to answer one question with evidence: can a single
recording serve dev and prod at an overhead that is acceptable in prod?

## Documents

| File | Content |
| --- | --- |
| [docs/concept.md](docs/concept.md) | The concept: data model, API, stores, profiler integration, roadmap |
| [docs/findings-and-benchmark-plan.md](docs/findings-and-benchmark-plan.md) | Findings since the concept and the benchmark plan the spike follows |
| [docs/spike-report.md](docs/spike-report.md) | The spike report: results, what does not hold in the concept, known limits |
| [evidence/](evidence/) | Screenshots and agent transcripts for the success criteria |
| [bench/results/](bench/results/README.md) | Raw benchmark results and which runs are valid |

## Results

The concept names four success criteria.

| Criterion | Result | Evidence |
| --- | --- | --- |
| Toolbar and Doctrine panel work unchanged in dev, data comes from the Recorder store | Shown, at level `full` only | `evidence/phase2/`, `ProfilerBridgeTest` |
| No query appears twice in a trace | Shown | `testEveryQueryAppearsExactlyOnce`, parity test against the Doctrine debug middleware |
| A number for the overhead at `minimal` | Measured, see below | `bench/results/e2e/instrumented-20261231-074540/` |
| An agent finds an N+1 from a prod recording with only two commands | Shown, three blind runs | `evidence/poc/agent-n1.md`, `evidence/phase3/agent-prod-demo.md` |

### Overhead at `minimal`

Route `/typical` (10 queries, one outgoing HTTP call), nginx and php-fpm with 8 static workers, OPcache on, authoritative
classmap, 8 connections, 10 repetitions, paired against the baseline without the bundle. The baseline needs 1.32 ms CPU
per request. Run of 2026-12-31 on the current code, with all nine instrumentations.

| Variant | CPU per request | Throughput at saturation |
| --- | --- | --- |
| Installed, disabled | +0.005 ± 0.022 ms | within noise |
| Recording, nothing written | +0.188 ± 0.010 ms | −8 % |
| Recording, filesystem store | +0.201 ± 0.017 ms | −11 % |
| Filesystem store and an export message | +0.324 ± 0.026 ms | −17 % |
| Recording, Redis store | +0.503 ± 0.017 ms | −46 % |
| Level `full`, filesystem store | +0.353 ± 0.020 ms | −20 % |

At a fixed rate of 600 requests per second, p50 rises by 0.10 ± 0.03 ms. For p95 the run gives +0.07 ± 0.09 ms, which
cannot be told from zero.

On `/checkout/3`, a route with a cache read, two templates and a dispatched message, the filesystem store costs
+0.154 ± 0.009 ms on a baseline of 1.08 ms, and −8 % throughput.

The run of 2026-12-14 on a quiet machine gave +0.146 ± 0.015 ms without writing and +0.230 ± 0.006 ms with the
filesystem store, on a baseline of 1.20 ms. The demo app was smaller then, so the two runs are not the same setup.

Read these numbers with their limits:

- Measured on one laptop (MacBook Pro M1 Pro, macOS, PHP 8.4.15 NTS). No pinned cores, no Linux run.
- The machine was busy during the run. The baseline measured against itself varies by ±0.018 ms.
- The route is very light. 0.20 ms on 1.3 ms is 15 %, which explains the throughput loss.
- The Redis numbers include the slow network path into Docker Desktop. The worker waits about 1.2 ms per request.
- An earlier run without the authoritative classmap gave deltas that are 0.1 to 0.2 ms too high. Its raw data is kept
  and marked as superseded.

### Export to Grafana

Added after the four criteria: an OTLP exporter sends every kept trace to Tempo, and a Grafana dashboard reads it. The
export follows the Mailer. Without a message bus it runs on `kernel.terminate`. With Messenger routing the request only
dispatches a message with the trace id, and a worker reads the trace from the store and exports it.

In the demo run 192 requests left 192 messages in the queue and the worker exported all of them. Tempo showed the
traces and the dashboard found the N+1 requests with a TraceQL filter. See `evidence/phase4/`.

Dispatching the export message costs +0.123 ± 0.015 ms CPU per request on `/typical`, measured against the same setup
without an exporter and with an in-memory transport. A real transport adds its own write. Not measured: the export on
`kernel.terminate` against a real backend.

### More than requests

Also added after the four criteria: Console, Messenger, Cache, Mailer, Twig and Security record by themselves, each
only when its component is installed. A command and a consumed message are traces of their own. The trace of a worker
links back to the span that dispatched its message. At `minimal` no cache key, mail address, subject, command argument
or user name is recorded.

In the demo run 236 requests, 4 commands and 32 messages produced 275 traces. Thirteen TraceQL counts against Tempo
match what the script sent, see `evidence/phase4/instrumentations.md`.

On `/typical`, a route that uses none of the six, having them switched on costs −0.003 ± 0.017 ms CPU per request, so
nothing that can be told from zero. On `/checkout/3`, with one cache read, one dispatched message and two templates,
they cost +0.036 ± 0.006 ms. Not measured: Console, a worker, Mailer and Security.

## Layout

| Path | Content |
| --- | --- |
| `packages/recorder` | The core, without Symfony: recorder, spans, traces, sampler, filesystem store, the factories for stores and exporters, findings, CLI |
| `packages/redis-store` | The Redis store, a package of its own (`recorder/redis-store`) |
| `packages/otlp-exporter` | The OTLP exporter, a package of its own (`recorder/otlp-exporter`) |
| `packages/recorder-bundle` | The wiring: kernel and console listeners, Doctrine and Messenger middleware, decorators for HttpClient, cache pools, mailer transport and authenticator manager, a Twig extension, profiler bridge, export through Messenger, commands |
| `app` | Demo app with the routes `/empty`, `/typical`, `/nplus1`, `/heavy`, `/fail` and `/articles` |
| `bench` | Benchmark scripts: micro (PHPBench), end to end (wrk, k6), soak, fault simulation, gap analysis. Tempo and Grafana setup in `bench/grafana` |
| `evidence` | Evidence for the success criteria |

## Requirements

PHP 8.4.1 or newer and Composer. The examples use the [Symfony CLI](https://symfony.com/download) (`symfony php`,
`symfony composer`). Redis and Postgres are needed for some tests and for the prod demo. Tempo and Grafana are needed
for the exporter demo. `compose.yaml` holds all four.

The benchmark scripts were written on macOS with Homebrew. They expect nginx, php-fpm 8.4, wrk, k6 and Toxiproxy, and
they use the ports 36260 (Postgres), 36261 (Redis), 36262 (Tempo, OTLP over HTTP) and 36263 (Grafana). Paths can be
overridden with `PHP` and `PHP_FPM`.

## Running

Install and check:

```sh
symfony composer install
symfony composer test
symfony composer phpstan
symfony composer lint
```

Tests against Redis and Postgres are skipped when the services are not reachable.

Demo app:

```sh
cd app
symfony composer install
symfony php bin/console app:seed
symfony server:start
```

Read traces, as an agent would:

```sh
symfony php bin/console recorder:traces --route=nplus1 --format=json
symfony php bin/console recorder:trace <id> --format=json
```

Benchmarks:

```sh
bench/run-micro.sh      # PHPBench, results in bench/results/micro/
bench/e2e/run-all.sh    # nginx + php-fpm under load, results in bench/results/e2e/
```

Exporter demo, with Tempo and Grafana running:

```sh
bench/demo/run-grafana.sh    # prod stack, 236 requests, 4 commands, a Messenger worker handles and exports
```

Then open `http://127.0.0.1:36263/d/recorder/recorder`.

Stores and exporters that need a backend are packages of their own, as the transports of Messenger and Mailer are.
The core holds the filesystem store and two interfaces, `StoreFactoryInterface` and `ExporterFactoryInterface`. A
package registers its factory as a service, the interface carries the tag, and the DSN scheme picks the factory. A DSN
whose package is missing fails with the `composer require` line to run. `packages/recorder-bundle/tests/BridgeTest.php`
shows a third package doing this.

Enable the exporter in an application, after `composer require recorder/otlp-exporter`:

```yaml
recorder:
    exporters: ['otlp://127.0.0.1:4318']
    message_bus: ~    # the default bus if Messenger is installed, false exports inside the request
    instrument: { console: true, messenger: true, cache: true, mailer: true, twig: true, security: true }

framework:
    messenger:
        routing:
            'Recorder\Bundle\Message\ExportTraceMessage': async
```

## What is left out

A Sentry exporter, trace propagation across processes, profiler panels that read the spans of the six newer
instrumentations, redaction beyond
"do not record at `minimal`", and any new UI. The report lists further known limits of the spike.

## License

MIT, see [LICENSE](LICENSE).
