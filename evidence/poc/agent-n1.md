# PoC: an agent finds the N+1 from a prod recording

Setup: `evidence/poc/run-traffic.sh` starts the demo app with `APP_ENV=prod APP_DEBUG=0` and sends 30x /empty, 12x /nplus1, 3x /fail.
A fresh Sonnet agent only got the question "Route /nplus1 is slow, why?" and was only allowed to run
`recorder:traces` and `recorder:trace <id>`. No reading of code, no ls, no grep.
The transcript of the agent shows exactly two Bash calls (checked):

1. `symfony php bin/console recorder:traces --route=nplus1 --format=json`
2. `symfony php bin/console recorder:trace bc341484d2c2e05b681d93f5d5dd9d34 --format=table`

Answer of the agent (excerpt, unchanged in what it says):

- Diagnosis: a classic N+1. 42 spans, 41 queries per trace. Finding `n_plus_one`: `40 x SELECT t0.id, t0.body, t0.article_id FROM Comment t0 WHERE t0.article_id = ?`.
- Place: `App\Controller\DemoController::nPlusOne`, `src/Controller/DemoController.php`, line 32 (from `code.file.path` and `code.line.number` of the recording).
- Fix: `leftJoin` with `addSelect('c')`, or eager loading, or `IN (...)`.
- Caveat of the agent: the route is not slow in this recording (8 to 9 ms, the 41 queries together about 0.5 ms).
  The pattern is real. It only explains the complaint with more data or with network latency to the database.

Verdict: the success criterion "an agent finds the N+1 with only two commands from a prod recording" is shown for SQLite and the demo.
Not shown: Redis as the store, remote access, a route where the N+1 really dominates the latency.

## Run 2 (after the review fixes, other span names)

Same task, new agent, again exactly two Bash calls:
`recorder:traces --route=nplus1 --format=json`, then `recorder:trace <id> --format=table`.
Same result: n_plus_one with 40 x `SELECT ... FROM Comment ... WHERE article_id = ?`, `DemoController::nPlusOne`, line 32, fix by fetch join.
The agent notes that the queries are only about 0.4 ms of the 9 ms. That is correct.
The demo has only 40 articles on SQLite. So it does not show that the N+1 dominates the latency.
Note: in the table format `slowest_spans` first showed no content. Only the JSON format is fixed and covered by a test, the table was only checked by hand.
