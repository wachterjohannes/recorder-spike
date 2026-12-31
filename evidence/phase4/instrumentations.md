# Console, Messenger, Cache, Mailer, Twig and Security

Setup: the Grafana demo of `grafana-export.md` (nginx, php-fpm, `APP_ENV=prod`, level `minimal`, Redis store, Postgres behind Toxiproxy with 1 ms latency, OTLP export through a Messenger worker).
New in the demo app: `/checkout/{id}`, `/admin/orders` behind HTTP basic, the message `OrderPlaced` with a handler that sends a mail, and the command `app:report`.
Script: `bench/demo/run-grafana.sh`. Run of 2026-12-30, 22:52.

## What ran

- 236 requests, plus one from `stack.sh` that waits for the start. Among them 32 `/checkout` and 13 `/admin/orders`.
- 4 commands (`app:report`), one of them with a query that fails.
- After that 241 export messages and 32 `OrderPlaced` messages were waiting. Nothing was handled inside a request.
- The worker needed two rounds. Each handled `OrderPlaced` is a trace of its own and adds one export message. Both queues were empty at the end.

## What Tempo holds

Counted with TraceQL searches through the Grafana data source, limited to the time of the run.

| Query | Traces | Expected |
| --- | --- | --- |
| `{ kind = server }` | 237 | 236 requests and the one from `stack.sh` |
| `{ kind = consumer }` | 34 | 32 messages, 2 of them retried once |
| `{ kind = consumer && status = error }` | 4 | 2 messages for an article that does not exist, 2 attempts each |
| `{ span.symfony.console.command != nil }` | 4 | 4 commands |
| the same with `status = error` | 1 | `app:report broken` |
| `{ name = "authenticate" }` | 11 | 6 right passwords, 3 wrong ones, 2 right ones without the role |
| the same with `span.recorder.security.result = "failure"` | 3 | the 3 wrong passwords |
| `{ span.recorder.security.access_denied = true }` | 4 | 2 without the role, 2 without credentials |
| `{ name = "send mail" }` | 30 | 32 messages minus the 2 that fail before the mail |
| `{ name =~ "cache miss .*" }` | 10 | ten cache keys |
| `{ span.recorder.cache.cache.app.hits > 0 }` | 22 | 32 checkouts minus 10 misses |
| `{ name =~ "render .*" }` | 62 | 32 pages and 30 mails |
| `{ name =~ "dispatch .*OrderPlaced" }` | 32 | 32 checkouts |

Every count matches.

## Pictures

- `grafana-dashboard-instrumentations.png`: the dashboard with the seven new panels below the five of the first run.
- `grafana-trace-checkout.png`: one `GET checkout`, 9 spans. The cache miss with its query, the dispatch with the `INSERT` of the Doctrine transport, the page and its include.
- `grafana-trace-worker.png`: the worker trace of that message. Query, mail template, the mail leaving. Under "References" the second line is the link to the checkout request above (trace `2443a0c0…`, span `4c5f561f…`). The first line with span id `0000000000000000` comes from Grafana, Tempo stores no parent for this span.

## What each one records

| Source | Span or trace | At `minimal` | Added at `full` |
| --- | --- | --- | --- |
| Console | one trace per command, type `console` | command name, exit code | the command line |
| Messenger, dispatch | one span inside the running trace | message class, transport, handled or not | nothing yet |
| Messenger, worker | one trace per consumed message, type `messenger` | message class, transport, link to the dispatching span | the exception message |
| Cache | counters on the root span, one span per miss that computes a value | pool name | the key |
| Mailer | one client span per mail that leaves | transport, number of recipients, message id | subject, recipients |
| Twig | one span per rendered template | template name | nothing yet |
| Security | one span around the authentication, a flag on the root span when access is denied | firewall, authenticator, result, exception class of a failure | the user identifier |

## Limits

- Measured on two routes (`bench/results/e2e/instrumented-20261231-074540`). On `/typical`, which uses none of the six, they cost −0.003 ± 0.017 ms CPU per request. On `/checkout/3`, with one cache read, one dispatched message and two templates, +0.036 ± 0.006 ms. Not measured: a command, a worker, a mail and an authentication. They are on by default.
- The profiler panels of these six still read their own collectors. Stage B of the bridge, where a panel reads the spans, exists for Doctrine only. In dev the data is there twice.
- The link between a request and its worker trace is a span link, not a shared trace id. The concept plans `traceparent` propagation. That is not built, also not for HttpClient.
- A message handled in the same process is recorded as a producer span with `symfony.messenger.handled = true`. Its kind should be internal.
- Cache hits are only counted. A slow hit on a remote cache does not show up as a span.
- Cache pools below `cache.system` are not wrapped, tag aware pools are not wrapped either: the pool they sit on is.
- Twig blocks and macros are not recorded, only templates.
- Security records the authentication and a denied access. Single voter decisions are not recorded.
- A command that runs longer than a request is still one trace that is written at the end. Long running commands other than `messenger:consume` are not handled.
- Stamps and the payload of a message, listed for `full` in the concept, are not recorded.
- `/admin/orders` with a right password takes about 70 to 90 ms, nearly all of it in the `authenticate` span. That is the bcrypt hash of the demo user on every stateless request.
