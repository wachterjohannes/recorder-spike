# Agent in Prod: N+1 aus einer Aufnahme, nur zwei Befehle

Aufbau: nginx + php-fpm, APP_ENV=prod, APP_DEBUG=0, Level minimal, Store Redis (Prefix `demo:`).
Postgres hinter Toxiproxy mit 1 ms Latenz pro Antwort. 191 gemischte Requests (`bench/demo/run-demo.sh`).
Der Agent (Sonnet, blind) durfte nur `recorder traces` und `recorder trace <id>` mit `--dsn=redis://…` ausführen.
Er hat 2 Befehle gebraucht: `traces --limit=50` und `trace cddc0d36…`.

Antwort des Agents (Modelltext, gekürzt):

- Route `nplus1`, 406 bis 512 ms. `typical` 25 bis 43 ms, `fail` 19 ms, `empty` 1 ms.
- 201 Queries. 200 Mal `SELECT … FROM Comment WHERE article_id = ?`, zusammen 428,6 ms von 457,6 ms (94 %).
- Stelle: `app/src/Controller/DemoController.php`, Zeile 41, `DemoController::nPlusOne`.

Gegenprobe: Zeile 41 ist `$article->getComments()->count()` in der Schleife. Das ist der Lazy-Load. Die Stelle stimmt.

Grenze: Die Aufnahme enthält nur den Befund `n_plus_one` mit der Aufruferstelle der dritten Wiederholung. Der Agent hat die Lösung (Join oder IN) selbst abgeleitet.
Ein erster Versuch lief gegen ein kaputtes Setup (Tabelle fehlte, alle Antworten 500). Der Agent hat das korrekt als Fehler statt als Langsamkeit gemeldet.
