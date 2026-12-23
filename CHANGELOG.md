# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com), versioning: [SemVer](https://semver.org).

## [Unreleased]

## [2.0.4] - 2026-12-23

### Fixed
- The page stays where the reader is. The end of an import or of a request test no longer scrolls or pushes the page: a toast says it, and leads to the result, which has a fixed place. The chaos buttons answer with a toast too.
- The log stands still while you scroll back in it (it jumped to the end, or the lines ran away); new lines wait behind *Latest*.
- After a reload during an import, the result no longer lists the reasons of every earlier run as its own.

## [2.0.3] - 2026-12-23

### Fixed
- Uses slimfony/core 2.0.3: every worker accepts a rotated key of the identity provider at once, and the log hides `password => x`.
- Kubernetes: the liveness probe of the relay and the importers no longer restarts a healthy worker while the database is down (a turn of the loop takes about 15 seconds then; the probe waited for 5).
- The Kubernetes README says when the address rule of the ingress does not protect: behind a load balancer that hides the client's address.

## [2.0.2] - 2026-12-23

Fixes from a security and enterprise-use review, on slimfony/core 2.0.2. The database role and the new index exist on a fresh database only: an existing stack keeps working as it was, and needs `docker compose down -v` once to get them.

### Security
- The services log in to PostgreSQL as a role that is neither a superuser nor the owner of the tables, and the superuser has no password (it can be used inside the container only).
- Kubernetes: the ingress lets private addresses in only (the demo gives tokens to anybody), and only Prometheus reaches the metrics port of the workers.
- The rate limits count an IPv6 client by its /64 network.

### Fixed
- **An importer that was too slow no longer disturbs the one that took its batch over.** It could put the batch back into the queue, close it, or report the other one's statements as duplicates. Every write now names the claim it belongs to, and is refused when the batch has been taken over.
- Published outbox rows are deleted after `RETENTION_HOURS`; they were kept for ever.
- Kubernetes: a relay or an importer that hangs is restarted (its port stayed open, so nothing noticed); the image tag is 2.0.2 (it had stayed at 2.0.0).

### Changed
- Uses slimfony/core 2.0.2: a request that cannot be read (`?limit=abc`) is a 400 instead of a 500, the log hides secrets in more spellings, `X-HTTP-Method-Override` is ignored, and the keys of the identity provider are renewed between requests.
- Dependabot watches the images of `compose.yaml`. The first round: PostgreSQL 17.12, PgBouncer 1.26.2, NATS 2.15.4, Prometheus 3.17.0 and Grafana 12.4.17.
- The Kubernetes README says what the live events do with several web pods, and the README what the retention does to the check for duplicates.

## [2.0.1] - 2026-12-22

### Changed
- Uses slimfony/core 2.0.1 (the container that a Kernel compiles at boot resolves `%env()%` placeholders; the demo's images use the compiled cache and were not affected).

## [2.0.0] - 2026-12-22

PHP 8.6 is the minimum now (the image runs 8.6.1 on FrankenPHP 1.14.2), on slimfony/core 2.0 with the Symfony 8.2 components.

### Changed
- Requires PHP 8.6 and slimfony/core 2.0 (`^2.0`); the image is FrankenPHP 1.14.2 with PHP 8.6.1, and APCu 5.2.0 is built from its checked source.
- The addresses of the other services (`API_URL`, `IDP_URL`, `PROMETHEUS_URL`, `NATS_MONITOR_URL`, `MERCURE_URL`) are parsed as URLs (RFC 3986) when a process starts: a value that is not a plain http or https URL stops it at boot with the name of the setting, and request addresses are built and encoded by the parser.
- Uploads are inspected and unpacked in memory (`ZipArchive::openString()`): no temporary file is written for a ZIP.
- A request that waits more than 5 seconds for a free PHP thread is answered at once instead of queueing (`max_wait_time`), and on shutdown the server gives the requests in flight 30 seconds.
- Answers are compressed with zstd, Brotli or gzip, whichever the browser takes first; the HTTPS port also speaks HTTP/3 (UDP 8443 is published).
- Every answer carries `Cross-Origin-Resource-Policy: same-origin` and a `Permissions-Policy` that turns off every device API; the page adds `Cross-Origin-Embedder-Policy: require-corp` and names its script and style sources in the CSP; the identity provider refuses bodies over 1 KB at the edge.
- PHP: `zend.assertions=-1`, 128 MB per thread (was 256 MB), 32 MB of interned strings, OPcache and the JIT for the command line services too, APCu evicts idle entries instead of wiping a full cache, strict session settings, and the deprecated `assert.exception` is gone.
- The image has a health check (`/healthz`), pins its composer version, and the PHP services in `compose.yaml` have a process limit; the Kubernetes manifests point at the image tag 2.0.0 and set `PHP_THREADS` and `PHP_WORKERS`.
- Dependabot also watches the browser tests' npm packages.
- Code: PHP 8.5 and 8.6 features where they make the code shorter or safer (pipes and partial application, `clamp()`, `array_first()`, `#[\NoDiscard]` on results that must be used, closures as parameter defaults), a `BatchStatus` enum, and the standards of the core: PHPStan with bleeding edge and the deprecation rules, PER-CS 3.0 with the PHP 8.5 migration rules, stricter PHPUnit settings and more architecture rules.

## [1.2.0] - 2026-12-17

A security, hardening and speed release after a vulnerability review (see the README, *Known limits of the demo*). The new indexes exist on a fresh database only: an existing stack needs `docker compose down -v` once to get them, and the ports are now reachable from this machine only unless `BIND_ADDRESS` says otherwise.

### Fixed
- The token, the key rotation and the token upload routes are rate limited per client, each with its own budget (`TOKEN_RATE_LIMIT` 60, `ROTATE_RATE_LIMIT` 10, `UPLOAD_RATE_LIMIT` 3,000 a minute); before, only the anonymous sandbox was, so a free token made the limits meaningless.
- A finished batch drops its ZIP, and the relay deletes finished batches (with their statements, entries and errors), import runs and load runs after `RETENTION_HOURS` (24; 0 keeps them), a few hundred rows per sweep; before, every upload stayed in the database for good.
- At most 8 kill tokens wait at a time: a further "Kill an importer" answers 429 instead of filling the table.
- The published ports (page, HTTPS, Grafana) are bound to `127.0.0.1`; `BIND_ADDRESS` opens them to other machines.
- The README says what is hardened and what is not (nats, prometheus and grafana drop their capabilities; postgres and pgbouncer do not), lists the known limits of the demo, and the Kubernetes README says that a restarted identity provider needs the `idp-ca` Secret copied again; the Kubernetes manifests point at the image tag 1.1.1.
- The sweeper's scan, the summary and the latest runs have indexes; the page's summary reads an index instead of the whole table.

### Changed
- The status, the latest import run and the latest load run are computed once a second for all visitors; when the shared status, stats, summary or run answer expires, one request computes the next while the others get the old one.
- The Mercure hub gets its events over one kept-alive connection per process, the rejections of a batch are written with one statement, and the memory gauge is sampled once a second; each web worker serves 100,000 requests before it is restarted (was 5,000).
- The page asks the browser to load its modules and the font early.
- Dependencies updated: slimfony/core 1.0.6; php-jwt 7.3, Symfony 8.2, PHPUnit 13.5, PHPStan 2.4 and the other development tools; Playwright 1.66 for the browser tests.

## [1.1.1] - 2026-11-23

### Fixed
- The image contains slimfony/core 1.0.5. The lock file of 1.1.0 still pinned 1.0.1, so the fixes of the core's 1.0.2 to 1.0.5 (a lock timeout is retried, the readiness probe closes a dead connection, no body for `204`, passwords in log texts are masked, a connect failure that cannot get better is not repeated) were not in the image.

## [1.1.0] - 2026-11-23

### Page
- A failed or stalled run is shown as failed: the run card names what happened (done, stalled, lost contact, every ZIP refused) with its own colour and icon, a rejected import or push start shows a message and gives the button back, and the push loop stops waiting after 60 s without progress.
- The chaos buttons look different from the plain ones and ask for a second click (they act for every visitor), are disabled with an explanation when the server has chaos turned off, and show how many kills are pending; rotating the signing key is disabled while it runs.
- Options that cannot work together are settled for you: strict mode uses the sorted lock order, and the anonymous sandbox keeps the good statements, each with a hint.
- The same thing is written the same way everywhere: one format for durations, rates, memory and latency, one wording for each outcome, mode and sender; a failed upload says why (network, rate limit, server error); empty tables say so.
- The page says when the API stops answering or the live connection drops, and dims the numbers that are stale; busy workers have their own colour in the chart, the series are named in the legend, the axes have units and the time axis follows the server's clock.
- Text and status colours meet a contrast of 4.5:1 in both themes; both progress bars and the tour dialog are announced properly to screen readers, and tile states are also written as text.

### Changed
- A batch that an importer abandoned (killed in the middle) is taken again after about 35 to 45 seconds instead of two minutes: an importer gives a batch 15 seconds more than the broker's wait for an acknowledgement (`IMPORT_ACK_WAIT_SECONDS` plus 15), and the sweeper announces it after 35 seconds in the compose file (`SWEEP_AFTER_SECONDS`; 80 seconds, the default and the Kubernetes value, with the broker's 60).
- The README states what runs and what the API offers: `/readyz` checks the database only, the web service runs 18 PHP threads with 16 workers, and every route is listed, including the runs, the chaos switches and `lock_order`.

### Fixed
- A statement without an account currency, with an amount of 0.00 or with an amount the importer cannot read is rejected on its own with the reason `schema_invalid`; before, it released the whole ZIP, which was delivered again and again and ended as failed.
- A statement whose entries would take an account balance beyond what the column holds is rejected on its own (`schema_invalid`), and an entry above 100 trillion is refused by the rules.
- A document type declaration is refused in documents of any encoding (UTF-16 as well), not only when it is visible as text.
- Rotating the signing key twice in a row (a double click) no longer drops the key that signed a token that is still valid: a key stays published until its tokens have expired, and rotations less than two seconds apart count as one.
- Two requests that ask for a run (import or "Send requests") at the same moment no longer start two runs: one gets 409.
- The statement ids of a long-running demo no longer repeat after ten days (`duplicate_statement` with the faults off).
- An importer that dies between writing the rejections of a batch and closing it no longer doubles them when the batch is run again, so the number of rolled back statements stays right.
- A batch that is announced again after it is finished no longer flips back to *importing* on its tile: the importer announces it only after it has taken it.

## [1.0.0] - 2026-11-18

### Changed
- Uses slimfony/core 1.0 (`^1.0`). The services that implement `ResetInterface` are reset without a tag, so the configuration no longer uses the `@internal` class `ResetPass`.
- PgBouncer waits at most 3 s for a server connection and retries a failed server login after 1 s (`query_wait_timeout`, `server_login_retry`), so a request fails fast while the database is away: in the failure injection under load the failed requests fell from 3.5% to 0.1% and the slowest request from 15 s to 4 s.
- The API counts `db_retries_exhausted_total` as well.

### Added
- `benchmarks/run-failure.sh`: failure injection under load (PgBouncer and PostgreSQL restarted, the identity provider stopped), with the result per 5-second slice.
## [0.7.0] - 2026-11-10

### Changed
- Uses slimfony/core 0.7.0 (no API change; the core's releases are now attested and ship an SBOM).

## [0.6.0] - 2026-11-10

### Changed
- Uses slimfony/core 0.6.0: the garbage-collection settings of the worker are one `GarbageCollection` object (`public/index.php`).
- The page's *Runtime* table shows the released version without anyone passing it: the build reads the latest release from the changelog (`0.5.1`), and adds `+dev` while the changelog lists changes that are not released yet. `APP_VERSION` still overrides it.

## [0.5.1] - 2026-11-10

### Changed
- Uses slimfony/core 0.5.0: a database failover is retried, a body without a declared length is limited, `Bearer` and JWT values are masked in log messages, and every request carries a span id and an outgoing `traceparent`.
- Kubernetes: the web pods wait 8 seconds (`preStop`) before they stop, so the load balancer stops sending first and a deploy drops no request; the grace period is 45 seconds.

## [0.5.0] - 2026-11-10

### Changed
- The relay, the importer and the generator share their set-up (database connection, log, metrics, metrics port) in one class, `Infrastructure\ProcessSetup`, instead of three copies.
- Kubernetes: the `generator` Deployment (and `API_URL` in the config), so the page's import and "Try it" work in a cluster too.
- The page's *Runtime* table shows the version of the demo (`APP_VERSION`, a build argument; `dev` without one), and the memory as two rows with exact names: the PHP heap of a worker and the server process (what the operating system counts, the same figure as the Live section).
- **Two more database round trips are saved per statement** (eight became six): the statement and its first entries are one `WITH` statement, the balance and the statistics another. Eight importers: 1000 ZIPs in 11.5 s instead of 13.0 s. The lock order, which prevents the deadlocks, is unchanged.
- The garbage collector chart says why it is empty: the collector has not run, this code leaves no cycles to collect (measured: `benchmarks/results/2026-11-10-gc-probe/`).

### Added
- **A run of the page's import lives on the server.** The `generator` service generates and uploads the ZIPs, and also sends the requests of "Try it" (`POST /api/load/runs`, `GET /api/load/runs/latest`; 5,000, 50,000 or 200,000 requests to `/healthz` or `/api/runtime`) (import: `POST /api/import/runs` asks for a run, `GET /api/import/runs/latest` follows it), so a reload of the page no longer stops or loses a run: the page joins the run again. One run at a time (409 while one is going). New tables `import_runs`, `import_run_items` and `load_runs` in `docker/postgres/20-schema.sql`.
- The charts of the page show whole-number ticks (an empty chart is 0 to 4 and grows with the data), and the two scales of the memory chart line up with the grid.
- The page's Live section has six charts: the garbage collector (cycles freed per second) and the memory of the web server with the busy PHP workers. New numbers: memory, busy workers, garbage collector runs.
- `DEFER_GC=true` (compose: `BENCH_DEFER_GC`) runs the PHP cycle collector between requests; the collector's runs are counted (`php_gc_runs_total`, `php_gc_collected_total`).
- The page shows the API's p99 instead of p95: the slowest one in a hundred is where a garbage collector pause shows.
- Prometheus reads the PHP thread numbers of FrankenPHP (`frankenphp_busy_workers`) from an internal port (9101).

### Upgrading
- **A database volume from an earlier version does not have the three new tables** (PostgreSQL runs its init scripts only on an empty volume). Start from a clean volume: `docker compose down -v`, then `docker compose up -d --build --wait`. The demo's data is disposable.

## [0.4.0] - 2026-11-09

### Added
- `import_stage_seconds{stage}`: where the time of an imported batch goes (claim, unzip, parse, write, finish, events).

### Changed
- **Importers pull 5 messages per request** (`IMPORT_PULL_BATCH`). One message per pull cost about 41 ms of waiting per ZIP; with one importer 400 ZIPs now take 15.8 s instead of 31.7 s. With eight importers the database write is the limit and the gain is small (13.9 s to 13.0 s for 1000 ZIPs).
- One database round trip less per statement: the lock query returns the account's currency.
- The page's legend separates the tile colours (what happened to the ZIP) from the shield (how it was uploaded). New picture and recording.
- The `TokenSource` interface is gone: `HttpTokenSource` is used directly.

## [0.3.1] - 2026-11-09

### Changed
- Uses slimfony/core 0.4.0: its `ProcessMetricsEndpoint` replaces the demo's own copy.

### Fixed
- `/api/runtime` reported `worker_mode: true` in classic mode too (the function `frankenphp_handle_request()` exists there). The worker script now says it runs the worker loop; the classic entry script of the benchmarks does not.

## [0.3.0] - 2026-11-09

### Changed
- **The importers lock the shared account rows in a fixed order** (sorted by IBAN) and update the statistics in one statement. No more deadlocks between importers, and 1,000 ZIPs take 14 s with eight importers instead of 67 s. The old behaviour is a choice (`lock_order=appearance`, a selector on the page).
- **16 PHP workers by default** (`PHP_WORKERS`, `PHP_THREADS`): workers that wait for the database are idle, so there should be more of them than cores. The authenticated read now saturates at about 12,400 requests per second instead of 6,500.

### Added
- **A browser test in CI** (Playwright, `e2e/`): the page in a real browser, an import from the first upload to the result card, tokens, the theme. A test tool only: the page keeps its no-build, no-dependency form.
- **The README picture and recording** come from a real run (`HERO=1 npx playwright test hero`).
- **Benchmarks** (`benchmarks/`): k6 scripts for the API and the import lane, runners, a report generator and the first results, with the machine described.
- **Kubernetes manifests** (`k8s/`): probes, security context, autoscaling, disruption budgets, network policies.
- `scripts/rename.php`: gives the code your own namespace and package name, to start a service from this repository.
- `DB_TRANSACTION_POOLING` (and the matching compose variables) to run without PgBouncer, for the benchmark.

## [0.2.0] - 2026-11-09

### Added
- **No batch is forgotten:** a sweeper in the relay announces again every batch that has waited (or been `running`) for too long; an importer gives up a batch after the last delivery the broker allows, and the batch ends as `failed` with the reason `gave_up` on record.
- **Chaos switches** (`CHAOS_ENABLED`, scope `chaos:write`): kill an importer in the middle of a batch, cut the database connections; "account contention: high" on the page. `scripts/chaos.sh` runs the scenario and checks that no ZIP is lost; it is part of `scripts/e2e.sh`.
- The page follows an import through the database (once a second); events only make the tiles move at once.
- Importer timeouts from the environment (`IMPORT_ACK_WAIT_SECONDS`), the relay's sweep delay (`SWEEP_AFTER_SECONDS`).

### Fixed
- A batch that failed after every retry stayed `running` for ever; it is given back, and an abandoned one is taken again.
- Strict mode locks the accounts of a whole ZIP in a fixed order first, so ZIPs wait for each other instead of deadlocking.
- Tiles stuck as "waiting" when the event stream lost events.

## [0.1.0] - 2026-11-08

First release: a complete service on slimfony/core 0.3.0, started with one `docker compose up`.

### Added
- **The stack:** FrankenPHP in worker mode (non-root, read-only file system, production PHP and Caddy settings), PostgreSQL behind PgBouncer, NATS JetStream, Prometheus and Grafana with a provisioned dashboard, random secrets generated on first start.
- **Identity provider** (second service from the same image): EdDSA tokens, key list (JWKS) over HTTPS from a private CA, five kinds of demo token (valid, expired, forged, wrong audience, missing permission) and key rotation.
- **Two upload routes:** `POST /api/imports` with a verified token (deny by default, scopes, sender and key id recorded) and `POST /public/drop`, an anonymous sandbox with tighter limits and a rate limit. ZIPs are inspected (size, file names, compression ratio) before anything is stored.
- **Outbox and relay:** an accepted upload and its outbox row are stored in one transaction; relays publish the rows to NATS at least once (`FOR UPDATE SKIP LOCKED`, message id for de-duplication).
- **Importers** (any number, side by side): a reduced CAMT.053 schema, bounded and DTD-free XML reading with schema validation, business rules (balance, account, currency, period, duplicates), one transaction per statement (`partial`) or one transaction per ZIP with a savepoint per statement (`strict`, with locks taken in a fixed order). Deadlocks are run again by the core's `Retry`; a batch that fails is given back, an abandoned one is taken again, and a repeated run books nothing twice.
- **Generator** of valid CAMT.053 statements and of statements that are wrong in one specific way; the same seed gives the same files.
- **The page:** import of up to 1,000 ZIPs with a tile per ZIP, live numbers, result card and log (through a Mercure hub in the web server); tokens and keys; a request test; live API and importer metrics; the latest batches; light and dark theme; a presenter mode and a short guided tour.
- **Metrics** of the API, the relay and every importer, scraped by Prometheus; Grafana panels for all of them.
- **Quality:** PHPStan at max level, PER-CS, behavioural tests (also against a real PostgreSQL), an end-to-end script that starts the stack and checks it, CI on GitHub Actions.

[Unreleased]: https://github.com/slimfony/demo/compare/v2.0.4...HEAD
[2.0.4]: https://github.com/slimfony/demo/compare/v2.0.3...v2.0.4
[2.0.3]: https://github.com/slimfony/demo/compare/v2.0.2...v2.0.3
[2.0.2]: https://github.com/slimfony/demo/compare/v2.0.1...v2.0.2
[2.0.1]: https://github.com/slimfony/demo/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/slimfony/demo/compare/v1.2.0...v2.0.0
[1.2.0]: https://github.com/slimfony/demo/compare/v1.1.1...v1.2.0
[1.1.1]: https://github.com/slimfony/demo/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/slimfony/demo/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/slimfony/demo/compare/v0.7.0...v1.0.0
[0.7.0]: https://github.com/slimfony/demo/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/slimfony/demo/compare/v0.5.1...v0.6.0
[0.5.1]: https://github.com/slimfony/demo/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/slimfony/demo/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/slimfony/demo/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/slimfony/demo/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/slimfony/demo/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/slimfony/demo/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/slimfony/demo/releases/tag/v0.1.0
