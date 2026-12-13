# PoC: Agent findet den N+1 aus einer Prod-Aufnahme

Aufbau: `evidence/poc/run-traffic.sh` startet die Demo-App mit `APP_ENV=prod APP_DEBUG=0`, schickt 30x /empty, 12x /nplus1, 3x /fail.
Ein frischer Sonnet-Agent bekam nur die Frage "Route /nplus1 ist langsam, warum?" und durfte nur
`recorder:traces` und `recorder:trace <id>` ausführen. Kein Code lesen, kein ls, kein grep.
Das Transkript des Agenten zeigt genau zwei Bash-Aufrufe (geprüft):

1. `symfony php bin/console recorder:traces --route=nplus1 --format=json`
2. `symfony php bin/console recorder:trace bc341484d2c2e05b681d93f5d5dd9d34 --format=table`

Antwort des Agenten (Auszug, unverändert in der Aussage):

- Diagnose: klassisches N+1. 42 Spans, 41 Queries pro Trace. Finding `n_plus_one`: `40 x SELECT t0.id, t0.body, t0.article_id FROM Comment t0 WHERE t0.article_id = ?`.
- Ort: `App\Controller\DemoController::nPlusOne`, `src/Controller/DemoController.php`, Zeile 32 (aus `code.file.path` und `code.line.number` der Aufnahme).
- Fix: `leftJoin` mit `addSelect('c')`, alternativ eager oder `IN (...)`.
- Einschränkung des Agenten: Die Route ist in dieser Aufnahme nicht langsam (8 bis 9 ms, die 41 Queries zusammen etwa 0,5 ms).
  Das Muster ist real, die Beschwerde erklärt es nur bei größeren Daten oder Netzwerklatenz zur DB.

Bewertung: Erfolgsmaßstab "Agent findet N+1 mit nur zwei Befehlen aus einer Prod-Aufnahme" ist für SQLite und die Demo belegt.
Nicht belegt: Redis als Store, Remote-Zugriff, eine Route, bei der der N+1 wirklich die Latenz dominiert.

## Lauf 2 (nach den Review-Korrekturen, andere Span-Namen)

Gleiche Aufgabe, neuer Agent, wieder genau zwei Bash-Aufrufe:
`recorder:traces --route=nplus1 --format=json`, dann `recorder:trace <id> --format=table`.
Ergebnis gleich: n_plus_one mit 40 x `SELECT ... FROM Comment ... WHERE article_id = ?`, `DemoController::nPlusOne`, Zeile 32, Fix per Fetch-Join.
Der Agent merkt an, dass die Queries nur etwa 0,4 ms der 9 ms ausmachen. Das ist richtig.
Die Demo hat nur 40 Artikel auf SQLite. Dass der N+1 die Latenz dominiert, ist damit nicht gezeigt.
Hinweis: Im Tabellenformat zeigte `slowest_spans` zuerst keinen Inhalt. Behoben und im Code getestet ist nur das JSON-Format, die Tabelle nur von Hand geprüft.
