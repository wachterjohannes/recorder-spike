# Export to Grafana through OTLP and Messenger

Setup: the prod demo of phase 3 (nginx, php-fpm, APP_ENV=prod, level minimal, Redis store, Postgres behind Toxiproxy with 1 ms latency).
Added: the exporter `otlp://127.0.0.1:36262` (Tempo 2.6.1), Messenger with the Doctrine transport, routing of `ExportTraceMessage` to that transport.
Script: `bench/demo/run-grafana.sh`. Run of 2026-12-30.

Steps and result:

- 191 mixed requests, plus one request from `stack.sh`, which waits for the start.
- After the requests 192 messages were in `messenger_messages`. So nothing was exported inside a request.
- The worker (`messenger:consume recorder_export`) handled all 192. The queue was empty afterwards.
- Tempo returns the traces through its search. Checked in the first run: 191 traces, of which 120 `GET typical`, 41 `GET empty`, 24 `GET nplus1`, 6 `GET fail`. In the first run one message was left over, because the script counted the queue wrongly. That is fixed.

Images:

- `grafana-dashboard.png`: the dashboard `bench/grafana/dashboards/recorder.json`. Five panels, all from TraceQL: requests by route, p95 by route, N+1 candidates, slow requests, failures.
- `grafana-trace-nplus1.png`: one `GET nplus1` as a waterfall. 202 spans, 476 ms. The 200 `SELECT` run one after the other.

Limits:

- The p95 panel shows 1.07 s for `GET nplus1`. The requests take 410 to 510 ms. Tempo estimates quantiles from power-of-two buckets.
- Dispatching the message costs +0.113 ± 0.016 ms CPU per request on `/typical`, measured on 2026-12-30 with an in-memory transport (`bench/results/e2e/instrumented-20261230-230311`). The write to a real queue comes on top and is not measured.
- Not run: the export directly in `kernel.terminate` against Tempo. That path is only covered by tests (`ExportTest`, `OtlpExporterTest`).
- At minimal Grafana sees what was recorded: SQL text with placeholders, no parameters, for outgoing calls only method and host.
- Snapshots (profiler collectors) are not exported.
- If an exporter fails in the worker, Messenger retries the message. Exporters that already succeeded get the trace a second time.
- The demo app now has `symfony/messenger` installed. The overhead numbers of 2026-12-14 were measured without Messenger.
