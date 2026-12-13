# PoC: Befunde des adversarialen Reviews (Sonnet, nur lesend)

Behoben und mit Tests belegt (28 Tests, PHPStan Level 8 ohne Fehler):
- Exception-Meldungen der DB-Treiber können Datenwerte enthalten: bei DB-Spans nur noch `exception.type`.
- `getTraceAsString()` enthält Argumente, wenn `zend.exception_ignore_args=Off` (hier der Fall): eigener Stacktrace ohne Argumente, höchstens 30 Frames, nur auf der Root-Span.
- Listener ohne try/catch und Store-Bau beim ersten Request: alle Handler fangen Fehler, der Store wird erst bei terminate gebaut (Test mit `redis://` als DSN, Antwort bleibt 200).
- `Router::getRouteCollection()` bei jedem Request: entfernt. `http.route` als Template fehlt dadurch. Es gibt `symfony.route.name`. Offen für Phase 2.
- Spans nach `kernel.response` wurden zu Waisen: Root endet jetzt in `kernel.terminate`.
- 404 und andere Client-Fehler (HttpException unter 500) sind keine Fehler-Traces mehr.
- `query()` und `exec()` speichern Werte inline: SQL wird dort beim Schreiben normalisiert. Auch die Caller-Zählung greift jetzt für diese Pfade.
- `strtok` im Hot Path veränderte den globalen Zustand der App: durch `preg_match` ersetzt.
- Roher Pfad in Span-Name und `url.path`: entfernt, Name ist `GET <Routenname>`.

Offen, bewusst nicht im PoC:
- `Level::Full` wird nirgends ausgewertet. `enabled: false` registriert keinen NullRecorder (Autowiring bricht dann).
- Filesystem-Store: keine Retention, `find()` liest alles, eine abgeschnittene Zeile bei voller Platte verdirbt die Folgezeile.
- SQL-Normalizer: `1e5`, `0x1F`, MySQL-`"abc"`, Kommentar oder `WITH` vor `SELECT` werden nicht erkannt.
- Gruppenknoten im Baum zeigen Status nur des ersten Eintrags.
- Fatal Error ohne kernel.terminate verliert die Trace (Designfrage aus den Findings).
