# Agent in prod: the N+1 from one recording, with only two commands

Setup: nginx + php-fpm, APP_ENV=prod, APP_DEBUG=0, level minimal, Redis store (prefix `demo:`).
Postgres behind Toxiproxy with 1 ms latency per answer. 191 mixed requests (`bench/demo/run-demo.sh`).
The agent (Sonnet, blind) was only allowed to run `recorder traces` and `recorder trace <id>` with `--dsn=redis://…`.
It needed 2 commands: `traces --limit=50` and `trace cddc0d36…`.

Answer of the agent (model text, shortened):

- Route `nplus1`, 406 to 512 ms. `typical` 25 to 43 ms, `fail` 19 ms, `empty` 1 ms.
- 201 queries. 200 times `SELECT … FROM Comment WHERE article_id = ?`, together 428.6 ms of 457.6 ms (94 %).
- Place: `app/src/Controller/DemoController.php`, line 41, `DemoController::nPlusOne`.

Cross-check: line 41 is `$article->getComments()->count()` inside the loop. That is the lazy load. The place is right.

Limit: the recording only holds the finding `n_plus_one` with the caller of the third repetition. The agent derived the fix (join or IN) by itself.
A first attempt ran against a broken setup (a table was missing, every answer was a 500). The agent reported that correctly as a failure, not as slowness.
