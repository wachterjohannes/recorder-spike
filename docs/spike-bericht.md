# Spike-Bericht: Symfony Recorder

Stand: 2026-12-13, Nachtrag vom 2026-12-14. Rohdaten unter `bench/results/`, Belege unter `evidence/`.

**Gültige Overhead-Zahlen stehen im [Nachtrag](#nachtrag-2026-12-14-die-lücke-zwischen-mikro-benchmark-und-end-to-end).** Mit korrektem Prod-Setup kostet der Dateistore bei minimal +0,23 ms CPU je Request. Die Overhead-Tabellen im ersten Teil stammen aus einem Lauf ohne Classmap und sind um 0,1 bis 0,2 ms zu hoch.

## Maschine

MacBook Pro, Apple M1 Pro, 10 Kerne, 32 GB, macOS 23.2.0 (Darwin). PHP 8.4.15 NTS, OPcache an, JIT aus, kein Xdebug (`bench/php.ini`).
nginx 1.31 und php-fpm (pm=static, 8 Worker) auf dem Host. wrk 4.2.0, k6 2.4.0. Redis 7 und Postgres 17 in Docker Desktop.
Es ist ein Laptop. Keine festen Kerne, kein dedizierter Rechner. Nebenher lief nichts Schweres, aber Thermik und Hintergrunddienste sind nicht kontrolliert.
Das A/A-Paar (A2 gegen A) zeigt das Rauschen: CPU ±0,02 ms, Durchsatz ±200 req/s (c=8), p50 ±0,1 ms.

## Erfolgsmaßstäbe

| # | Maßstab | Stand | Beleg |
|---|---|---|---|
| 1 | Toolbar und Doctrine-Panel unverändert in dev, Daten aus dem Recorder-Store | belegt, nur bei Level full | `evidence/phase2/*.png`, `ProfilerBridgeTest` |
| 2 | Keine Query doppelt | belegt | `testEveryQueryAppearsExactlyOnce`, Parity-Test gegen die echte Debug-Middleware |
| 3 | Zahl für den Overhead bei minimal | belegt, siehe unten. Über der vorgeschlagenen Schwelle | `bench/results/e2e/` |
| 4 | Agent findet den N+1 aus einer Prod-Aufnahme mit zwei Befehlen | belegt, 3 blinde Läufe (2 im PoC, 1 in der Prod-Demo mit Redis) | `evidence/poc/agent-n1.md`, `evidence/phase3/agent-prod-demo.md` |

## Overhead bei minimal (`/typical`: 10 Queries + 1 HTTP-Call, A = Bundle nicht geladen)

Überholt: Lauf vom 2026-12-13 ohne Classmap. Die gültigen Zahlen stehen im Nachtrag.

Differenz zu A, gepaart, 10 Wiederholungen, Mittel ± 95 %-Intervall. Variante: B aus, C Sampling 0, D Dateistore, E Redis (neue Verbindung je Request), E2 Redis persistent, F Level full + Datei.

| | CPU ms/Request | Durchsatz c=8 | Durchsatz c=32 | p50 fix 600 req/s | p95 fix 600 req/s |
|---|---|---|---|---|---|
| B | +0,09 ± 0,03 | −4 % | −11 % | +0,10 ms | Rauschen |
| C | +0,30 ± 0,02 | −12 % | −17 % | +0,25 ms | Rauschen |
| D | +0,41 ± 0,02 | −15 % | −18 % | +0,17 ms | Rauschen |
| E | +0,57 ± 0,02 | −37 % | Port-Erschöpfung | +0,57 ms | Rauschen |
| E2 | +0,61 ± 0,01 | −36 % | −36 % | +0,32 ms | +9,6 ± 8 ms (Dockerlast) |
| F | +0,54 ± 0,04 | −26 % | −23 % | +0,25 ms | +25 ± 11 ms |

Absolut: A braucht 2,3 ms CPU je Request. D braucht 2,7 ms.
Mixed-Traffic (90/8/2 `/typical`, `/nplus1`, `/fail`) bei 600 req/s: D CPU +0,43 ms, p50 +0,18 ms.
`/nplus1` (201 Queries): D +2,3 ms CPU auf 15,5 ms (+15 %), in `/empty`: +0,26 ms.

### Gegen die vorgeschlagenen Schwellen der Findings

| Kriterium | Schwelle | Gemessen | Ergebnis |
|---|---|---|---|
| CPU bei minimal (D gegen A) | < 0,3 ms | +0,32 bis +0,43 ms | nicht erfüllt |
| p95 bei fester Rate | im Rauschen | D im Rauschen (+1,3 ± 2,5 ms), F nicht | erfüllt für D |
| Durchsatzverlust bei Sättigung (D, E) | < 2 % | D −15 %, E2 −36 % | nicht erfüllt |
| Peak-Memory zusätzlich, `/typical` | < 100 KB | D +56 KB | erfüllt |
| Peak-Memory am Span-Cap, `/heavy` | < 1 MB | D +1,39 MB | nicht erfüllt |
| Speicher-Steigung im Worker-Modus | 0 über 100.000 | 0 (A, D, E), simulierte Schleife | erfüllt, nur simuliert |
| Kosten wenn ausgeschaltet (B gegen A) | im Rauschen | +0,09 ms CPU, −4 % Durchsatz | nicht erfüllt, klein |
| Ausfall des Recorders ändert eine Antwort | nie | 0 Nicht-200 in allen Fehlerläufen | erfüllt |

Einordnung: Die Route ist mit 2,3 ms sehr leicht. Der Verlust von 15 % im geschlossenen Lasttest ist die Kehrseite von 0,4 ms auf 2,3 ms. Bei einer Route mit 50 ms Laufzeit wären es 1 %. Das ist eine Rechnung, keine Messung.
C zeigt: Von den 0,41 ms bei D entfallen 0,30 ms auf das Aufnehmen selbst und nur 0,11 ms auf das Schreiben der Datei.

### Abweichung zum Mikro-Benchmark

Der Mikro-Benchmark (`bench/results/micro/`) misst 0,91 µs je Span und 1,5 µs je Query. `/typical` hat etwa 25 Spans. Das ergäbe unter 0,05 ms. Gemessen sind 0,30 ms (C).
Die Lücke ist nicht erklärt. Hypothese, nicht geprüft: feste Kosten je Request (Klassen laden, Objekte bauen, Container) sind im Schleifen-Benchmark unsichtbar.
Die Annahmen der Findings (0,75 µs, 640 B je Span) ließen sich nicht bestätigen: gemessen 0,91 µs und 750 bis 800 B. 0,75 µs ergab sich im Nachbau nur mit Xdebug.

## Ausfälle des Stores (Redis hinter Toxiproxy, 8 Verbindungen, 8 s, je 3 Läufe)

Antworten: in jedem Lauf alle 200. Logzeilen je Lauf: 0 bis 8 (Plan: eine). Der Schutzschalter greift prozessübergreifend über eine Marker-Datei. Mehrere Worker können im selben Moment auslösen.
Durchsatz mit Fehler liegt über dem Normalbetrieb, weil Schreiben entfällt. Der größte Client-Wert war 260 ms (ein Timeout, `timeout=0,25`) beim Auslösen des Schutzschalters, wenn alle Worker in `kernel.terminate` hängen.

| Fall | Durchsatz Median | Max-Latenz Client |
|---|---|---|
| normal | 1785 req/s | 55 ms |
| +500 ms Latenz | 2315 | 260 ms |
| Timeout (Blackhole) | 2336 | 260 ms |
| Verbindung zurückgesetzt | 2495 | 9 ms |
| Redis aus | 2469 | 36 ms |

Weitere Fälle, alle mit Test: Store wirft, Müll, langsamer Store, Fatal Error (Trace wird trotzdem geschrieben), 50 Worker schreiben in eine Datei, schreibgeschütztes Verzeichnis (eine Logzeile, keine PHP-Warnung), Client-Abbruch (300 Clients, 301 Requests bedient, 301 Traces, keine Duplikate). Postgres: `pg_sleep` behält die echte Dauer, `statement_timeout` ergibt Fehler-Span, Unique-Verletzung ohne Wert im Trace, Slow-Sampling hält den Trace trotz Rate 0.
Nicht getestet: voll gelaufene Platte (nur schreibgeschütztes Verzeichnis), Exporter (nicht im Umfang).

## Was im Konzept nicht trägt

1. Der Profiler-Token lässt sich nicht der Trace-ID gleichsetzen. `Profiler::collect` erzeugt ihn inline mit `random_bytes(3)`. Der Spike ordnet über den Snapshot `profile` und `symfony.profiler.token` zu.
2. `static` merkt sich unter php-fpm nichts. Jede Funktion über Requests hinweg (Schutzschalter, Log-Drossel) braucht geteilten Zustand. Der Spike nutzt eine Marker-Datei (`Store\Gate`).
3. Redis ohne persistente Verbindung erschöpft die Ports bei etwa 1500 req/s auf dem Mac. Ergebnis: Variante E bricht bei c=32 ein. `persistent=1` löst es und ist ein DSN-Parameter.
4. Minimal ist nicht minimal, sobald der Profiler mitschreibt. Collector-Dumps enthalten Body, Cookies, Header und Doctrine-Logzeilen mit Parametern. Der Spike speichert sie nur bei Level full. Folge: Toolbar und Panels gehen nur bei full.
5. Ein Stacktrace gehört nicht ohne eigene Entfernung der Argumente nach minimal (`zend.exception_ignore_args` ist hier Off). Der Spike baut einen eigenen Trace ohne Argumente.
6. `getQueries()` verlangt 0-basierte Parameter-Keys. Das Panel rechnet das im `SpanDebugDataHolder` um.
7. `http.route` als Template fehlt. Es gibt nur `symfony.route.name`. Ein Cache-Warmer wäre nötig.
8. Redis-Index: Filter greifen nach dem Cap (500, mit Filter 5000). Alte Fehler hinter vielen guten Requests sind sonst unsichtbar. Der Token hat jetzt einen eigenen Schlüssel.

## Bekannte Grenzen des Spikes

- Sub-Request-Profile gehen verloren (Fehlerseite bei `handle_all_throwables`). Exception-Panel und "previous token" liefern dann 404.
- Doctrine-Panel: Transaktionen (START, COMMIT) und Stopwatch fehlen. ORM-Mapping ist beim Lesen leer. `max_spans` 1000 kappt Queries. Minimal plus Profiler zeigt Panel ohne Parameter.
- HttpClient: nur `http_client`, keine Scoped Clients. `base_uri` fehlt im Span-Namen, wenn sie im Transport sitzt.
- `unserialize` der Snapshots: Wer in den Store schreiben kann, kann Objekte einschleusen. Der Store muss so vertraut sein wie die App.
- Console-Profile (`--profile`) gehen verloren, weil kein Trace läuft.
- Mate: `symfony/ai-mate` ist installierbar (v1.0.0-BETA1). Eine Extension ist nicht gebaut. Der Zugang läuft über `bin/recorder`.

## Abweichungen vom Plan

Kein dedizierter Rechner. Kein FrankenPHP (braucht `php-zts` aus einem nicht vertrauten Tap, verworfen). Soak als simulierte Worker-Schleife im CLI, nicht echter Worker-Modus. Redis über Docker Desktop (Portweiterleitung bläht die Latenz auf, E2 und F-Werte gelten für dieses Setup). Nur Predis getestet, nicht `ext-redis`.
Die ersten E-Werte (neue Verbindung je Request, c≥8) sind durch Port-Erschöpfung verzerrt und bleiben als Rohdaten erhalten. Gültig sind E2 und die Läufe unter `redis-persistent-*`.

## Nachtrag 2026-12-14: die Lücke zwischen Mikro-Benchmark und End-to-End

Frage: Der Mikro-Benchmark ließ unter 0,05 ms erwarten, gemessen waren 0,30 ms (C) und 0,41 ms (D). Woher kommt der Rest?
Skripte unter `bench/gap/`, Rohdaten unter `bench/results/gap-*` und `bench/results/e2e/classmap-20261214-170812/`.

### Ergebnis

Die Lücke hat drei Ursachen. Die größte war ein Fehler im Benchmark-Setup, nicht im Recorder.

1. **Autoloader ohne Classmap (Setup-Fehler).** Die Demo-App lief ohne `composer dump-autoload --classmap-authoritative`. Der Recorder lädt auf `/typical` 23 Dateien mehr als die Basis. Jede kostete etwa 4 µs. Mit Classmap fällt der Aufschlag von C im php-fpm von +222 µs auf +133 µs je Request. Die Basis selbst fällt von 1,50 ms auf 0,89 ms.
2. **Heiße Schleife unterschätzt.** Der Mikro-Benchmark maß 1,5 µs je Query auf einem wiederverwendeten Statement. Der Pfad des ORM (neues Statement je Query) kostet in der heißen Schleife 1,8 µs. Im echten Request sind es 5,9 µs ± 0,15 (`/nplus1`, gepaart, 400 Requests). Ein Test mit Fremdarbeit zwischen den Queries hebt den Wert von 2,0 auf 2,6 µs (50 µs PHP-Arbeit) bis 13 µs (16 MB Speicher berührt). Die Richtung ist damit belegt. Die genaue Größe im echten Request ist nicht einzeln zugeordnet.
3. **Feste Kosten je Request, die keine Schleife sieht.** Gepaart in einem Prozess, Klassen schon geladen: `/empty` +16 µs (Listener, Root-Span, Abschluss). Auf `/typical` +81 µs. Davon 26 µs der HttpClient-Dekorator für einen Call, 24 µs die zehn Query-Spans, 15 µs die Statement-Wrapper, 16 µs fest. Die Datei zu schreiben kostet weitere 43 bis 67 µs, nach der Antwort.

Ausgeschlossen: der Garbage Collector (mit `gc_disable()` gleiche Differenz) und Klassen laden nach Preload (bringt nur noch etwa 10 µs).

### Neu gemessen mit korrektem Prod-Setup (`/typical`, c=8, 10 Wiederholungen, gepaart gegen A)

| | CPU ms/Request | Durchsatz | p50 fix 600 req/s | p95 fix 600 req/s |
|---|---|---|---|---|
| A absolut, Classmap | 1,20 | 5248 req/s | 1,17 ms | 1,41 ms |
| B (aus) | 0,000 ± 0,007 | im Rauschen | | |
| C (aufnehmen, nicht schreiben) | +0,146 ± 0,015 | −9 % | +0,11 ms | +0,12 ms |
| D (Dateistore) | +0,230 ± 0,006 | −14 % | +0,10 ms | +0,12 ms |
| D mit Classmap und Preload | +0,225 ± 0,008 | −15 % | nicht gemessen | nicht gemessen |

A/A-Rauschen in diesem Lauf: CPU ±0,005 ms, Durchsatz ±63 req/s.

### Gegen die Schwellen

- **CPU bei minimal unter 0,3 ms:** jetzt erfüllt. D kostet 0,23 ms, C 0,15 ms.
- **Kosten wenn ausgeschaltet:** jetzt erfüllt. `enabled: false` registriert keine Doctrine-Middleware mehr. B ist von A nicht zu unterscheiden.
- **Durchsatzverlust unter 2 %:** weiter nicht erfüllt (−14 %). Die Route braucht nur 1,2 ms CPU. 0,23 ms sind davon 19 %. Die Schwelle ist für eine so leichte Route nicht erreichbar. Als absolute Zahl taugt sie besser.
- **p95 bei fester Rate:** +0,12 ms, außerhalb des Rauschens (±0,02 ms), aber klein.

Die Tabellen weiter oben stammen aus dem Lauf ohne Classmap. Sie bleiben als Rohdaten gültig, die Deltas sind aber um etwa 0,1 bis 0,2 ms zu hoch.

### Was sich noch holen ließe (nicht umgesetzt, Schätzung aus den Einzelmessungen)

- HttpClient-Dekorator: 26 µs je Call durch `AsyncResponse`. Ein schlanker Response-Wrapper wie beim `TraceableHttpClient` wäre billiger.
- Dateistore: 43 bis 67 µs je Request. Zwei `stat`-Aufrufe und `LOCK_EX` je Schreibvorgang.
- Query-Pfad: Regex und Zähler je Query (etwa 1,5 µs von 5,9 µs) ließen sich je SQL-Text cachen oder auf den Abschluss verschieben.
- Auf Linux unbekannt: `random_bytes` je Span ist dort ein Syscall. Gemessen wurde nur macOS.

## Qualität

PHPUnit: 66 Tests, 762 Assertions, grün (davon 4 gegen Postgres und 4 gegen Redis). PHPStan Level 8 ohne Fehler. php-cs-fixer sauber.
