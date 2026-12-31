# Benchmark results

Raw results of every run, as the scripts wrote them. Host name and local paths are replaced by `localhost` and `<repo>`.

| Path | Run | Status |
| --- | --- | --- |
| `micro/20261213-153231/` | PHPBench: cost per span and per query in a hot loop | Valid as a lower bound. A real request costs about three times more per query |
| `e2e/20261213-154730/` | First end-to-end run, all variants | Superseded. The demo app ran without an authoritative classmap, so all deltas are 0.1 to 0.2 ms too high. Variant E at 8 connections and more is also distorted by port exhaustion |
| `e2e/redis-persistent-20261213-173942/` | Redis store with a persistent connection (variant E2) | Same setup as the first run, without classmap. Deltas too high |
| `e2e/classmap-20261214-170812/` | Variants A, B, C, D with authoritative classmap, and D with preload | Valid for the code and the demo app of that day: three instrumentations, Symfony 8.2.1, no SecurityBundle, Mailer or Messenger. The only run on a quiet machine |
| `e2e/classmap-redis-20261230-214244/` | Redis store with a persistent connection (E2) with authoritative classmap, next to A and D | Valid for CPU per request, with more noise than the run above. Wall time and throughput of E2 include the slow network path into Docker Desktop |
| `micro/20261230-230235/` | PHPBench again after six more instrumentations | Valid. Within 4 % of the first run, the filesystem write 4 to 9 % faster |
| `e2e/instrumented-20261230-230311/` | Variants DN, D, DX, E2, F on `/typical` after six more instrumentations | Valid only between these five, see `setup.txt`. Every difference to A is invalid: A, B and C ran stale containers. Stopped early |
| `e2e/instrumented-20261231-074540/` | Full run on the current code: nine variants on `/typical`, five on `/checkout/3`, fixed rate | Valid. These are the numbers to quote. The machine was busy, the noise is ±0.018 ms CPU |
| `soak/20261213-172036/` | 100,000 requests in a simulated worker loop, variants A, D, E | Valid. Simulated in the CLI, not a real worker mode |
| `faults/persistent-r1` to `r3` | Redis behind Toxiproxy: latency, timeout, reset, Redis down | Valid |
| `faults/client-abort.json` | 300 clients close the connection mid-request | Valid |
| `gap-*.json`, `gap-*.jsonl` | Analysis of the gap between micro benchmark and end to end | Valid |

Variants: A bundle not registered, B installed and disabled, C recording with sampling rate 0, D filesystem store,
E Redis store with a new connection per request, E2 Redis store with a persistent connection, F level `full` with the
filesystem store, A2 a second baseline for the noise floor, DN is D without the six newer instrumentations, DX is D plus
an exporter whose message goes to an in-memory transport.

Machine: MacBook Pro, Apple M1 Pro, 10 cores, 32 GB, macOS. PHP 8.4.15 NTS, OPcache on, JIT off, no Xdebug
(`bench/php.ini`). nginx 1.31 and php-fpm with 8 static workers on the host. Redis 7 and Postgres 17 in Docker Desktop.
