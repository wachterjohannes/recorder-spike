# Export nach Grafana über OTLP und Messenger

Aufbau: wie die Prod-Demo aus Phase 3 (nginx, php-fpm, APP_ENV=prod, Level minimal, Store Redis, Postgres hinter Toxiproxy mit 1 ms Latenz).
Dazu: Exporter `otlp://127.0.0.1:36262` (Tempo 2.6.1), Messenger mit Doctrine-Transport, Routing von `ExportTraceMessage` auf diesen Transport.
Skript: `bench/demo/run-grafana.sh`. Lauf vom 30.12.2026.

Ablauf und Ergebnis:

- 191 Requests gemischt, dazu ein Request von `stack.sh`, der auf den Start wartet.
- Nach den Requests lagen 192 Nachrichten in `messenger_messages`. Im Request wurde also nichts exportiert.
- Der Worker (`messenger:consume recorder_export`) hat alle 192 verarbeitet. Danach war die Queue leer.
- Tempo liefert die Traces über die Suche. Aus dem ersten Lauf geprüft: 191 Traces, davon 120 `GET typical`, 41 `GET empty`, 24 `GET nplus1`, 6 `GET fail`. Im ersten Lauf blieb eine Nachricht liegen, weil das Skript die Queue falsch gezählt hat. Das ist behoben.

Bilder:

- `grafana-dashboard.png`: das Dashboard `bench/grafana/dashboards/recorder.json`. Fünf Felder, alle aus TraceQL: Requests je Route, p95 je Route, N+1-Kandidaten, langsame Requests, Fehler.
- `grafana-trace-nplus1.png`: ein `GET nplus1` als Wasserfall. 202 Spans, 476 ms. Die 200 `SELECT` laufen nacheinander.

Grenzen:

- Das p95-Feld zeigt für `GET nplus1` 1,07 s. Die Requests dauern 410 bis 510 ms. Tempo schätzt Quantile aus Zweierpotenz-Klassen.
- Nicht gemessen: was das Versenden der Nachricht je Request kostet. Der Request schreibt jetzt zweimal: in den Store und in die Queue.
- Nicht gelaufen: der Export direkt in `kernel.terminate` gegen Tempo. Dieser Weg ist nur durch Tests gedeckt (`ExportTest`, `OtlpExporterTest`).
- Bei minimal sieht Grafana, was aufgenommen wurde: SQL-Text mit Platzhaltern, keine Parameter, bei ausgehenden Aufrufen nur Methode und Host.
- Snapshots (Profiler-Collectors) werden nicht exportiert.
- Schlägt ein Exporter im Worker fehl, wiederholt Messenger die Nachricht. Exporter, die schon Erfolg hatten, bekommen den Trace dann ein zweites Mal.
- Die Demo-App hat jetzt `symfony/messenger` installiert. Die Overhead-Zahlen vom 14.12. sind ohne Messenger gemessen.
