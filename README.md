# Symfony Recorder spike

A spike for Symfony Recorder: one recording layer for requests that feeds the profiler toolbar in dev and an AI agent
in prod. Every request produces one trace made of spans and snapshots. The toolbar, the CLI and agents read the same
recording.

This is a proof of concept, not a package to install. It exists to answer one question with evidence: can a single
recording serve dev and prod at an overhead that is acceptable in prod?

## Documents

| File | Language | Content |
| --- | --- | --- |
| [docs/concept.md](docs/concept.md) | English | The concept: data model, API, stores, profiler integration, roadmap |
| [docs/findings-and-benchmark-plan.md](docs/findings-and-benchmark-plan.md) | English | Findings since the concept and the benchmark plan the spike follows |
| [docs/spike-bericht.md](docs/spike-bericht.md) | German | The spike report: results, what does not hold in the concept, known limits |
| [evidence/](evidence/) | German | Screenshots and agent transcripts for the success criteria |
| [bench/results/](bench/results/README.md) | | Raw benchmark results and which runs are valid |

## Results

The concept names four success criteria.

| Criterion | Result | Evidence |
| --- | --- | --- |
| Toolbar and Doctrine panel work unchanged in dev, data comes from the Recorder store | Shown, at level `full` only | `evidence/phase2/`, `ProfilerBridgeTest` |
| No query appears twice in a trace | Shown | `testEveryQueryAppearsExactlyOnce`, parity test against the Doctrine debug middleware |
| A number for the overhead at `minimal` | Measured, see below | `bench/results/e2e/classmap-20261214-170812/` |
| An agent finds an N+1 from a prod recording with only two commands | Shown, three blind runs | `evidence/poc/agent-n1.md`, `evidence/phase3/agent-prod-demo.md` |

### Overhead at `minimal`

Route `/typical` (10 queries, one outgoing HTTP call), nginx and php-fpm with 8 static workers, OPcache on, authoritative
classmap, 8 connections, 10 repetitions, paired against the baseline without the bundle. The baseline needs 1.20 ms CPU
per request.

| Variant | CPU per request | Throughput at saturation |
| --- | --- | --- |
| Installed, disabled | 0.000 ± 0.007 ms | within noise |
| Recording, nothing written | +0.146 ± 0.015 ms | −9 % |
| Recording, filesystem store | +0.230 ± 0.006 ms | −14 % |

At a fixed rate of 600 requests per second, p50 rises by about 0.10 ms and p95 by 0.12 ms.

Read these numbers with their limits:

- Measured on one laptop (MacBook Pro M1 Pro, macOS, PHP 8.4.15 NTS). No pinned cores, no Linux run.
- The route is very light. 0.23 ms on 1.2 ms is 19 %, which explains the throughput loss.
- An earlier run without the authoritative classmap gave deltas that are 0.1 to 0.2 ms too high. Its raw data is kept
  and marked as superseded.
- Redis and level `full` were not measured again with the classmap.

## Layout

| Path | Content |
| --- | --- |
| `packages/recorder` | The core, without Symfony: recorder, spans, traces, sampler, stores (filesystem, Redis), findings, CLI |
| `packages/recorder-bundle` | The wiring: kernel listener, Doctrine middleware, HttpClient decorator, profiler bridge, commands |
| `app` | Demo app with the routes `/empty`, `/typical`, `/nplus1`, `/heavy`, `/fail` and `/articles` |
| `bench` | Benchmark scripts: micro (PHPBench), end to end (wrk, k6), soak, fault simulation, gap analysis |
| `evidence` | Evidence for the success criteria |

## Requirements

PHP 8.4.1 or newer and Composer. The examples use the [Symfony CLI](https://symfony.com/download) (`symfony php`,
`symfony composer`). Redis and Postgres are needed for some tests and for the prod demo. `compose.yaml` holds both.

The benchmark scripts were written on macOS with Homebrew. They expect nginx, php-fpm 8.4, wrk, k6 and Toxiproxy, and
they use the ports 36260 (Postgres) and 36261 (Redis). Paths can be overridden with `PHP` and `PHP_FPM`.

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

## What is left out

Sentry and OTLP exporters, Messenger and Console instrumentation, trace propagation across processes, redaction beyond
"do not record at `minimal`", and any new UI. The report lists further known limits of the spike.

## License

MIT, see [LICENSE](LICENSE).
