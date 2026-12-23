# slimfony demo

A complete service built on [slimfony/core](https://github.com/slimfony/core) 2.0: PHP 8.6 on FrankenPHP 1.14 in worker mode, with live numbers read from the running system.

```bash
docker compose up -d --build --wait
```

![A run of 1,000 ZIPs of bank statements: one tile per ZIP, a shield on the ones uploaded with a token, 9,687 statements booked and 313 rejected, no deadlock, in 21 seconds](assets/hero.png)

The picture is a real run of 1,000 ZIPs (10,000 statements). [A recording of the whole run](assets/import.webm) (5 MB).

On Windows, set `BUILDX_BAKE_ENTITLEMENTS_FS=0` before the Docker command, in the same terminal (without it Docker Compose's builder can stop to ask for file system access):

```bat
:: Command Prompt
set BUILDX_BAKE_ENTITLEMENTS_FS=0
docker compose up -d --build --wait
```

```powershell
# PowerShell
$env:BUILDX_BAKE_ENTITLEMENTS_FS = "0"
docker compose up -d --build --wait
```

The image runs PHP 8.6.1 on FrankenPHP 1.14.2 (Caddy 2.11), with OPcache, the tracing JIT and APCu 5.2.0; slimfony/core 2.0 brings the Symfony 8.2 components and Doctrine DBAL 4.6. The page's *Runtime* table reads all of this from the running server (PHP and FrankenPHP version, worker mode, OPcache, JIT, core version), nothing is hard-coded, and shows which version of the demo runs. A plain build shows the latest release from the changelog (for example `1.0.0`), with `+dev` when the changelog lists changes that are not released yet; to show something else, pass it: `APP_VERSION=my-build docker compose up -d --build --wait`.

| What | Where |
| --- | --- |
| The page | <http://localhost:8080> (HTTPS with a local certificate: <https://localhost:8443>) |
| Grafana (anonymous, read only) | <http://localhost:3000> |

Docker needs about 3 GB of memory for this stack.

The ports are published on `127.0.0.1` only. The demo's public routes (free tokens, chaos, load runs) are meant for a private machine, not for the internet. To reach the demo from another machine on your network, set the bind address: `BIND_ADDRESS=0.0.0.0 docker compose up -d --wait` (or an address of one interface).

**Contents**

- [On the page](#on-the-page)
- [The demo case: importing bank statements](#the-demo-case-importing-bank-statements)
- [What runs](#what-runs)
- [API](#api)
- [Performance](#performance)
- [Start your own service from this repository](#start-your-own-service-from-this-repository)
- [Development](#development)
- [Status](#status)
- [Roadmap](#roadmap)
- [License](#license)

## On the page

- **Import.** Press *Start import*: the server generates up to 1,000 ZIPs of 10 statements each and uploads them to the API (19 in 20 with a token, the rest through the anonymous sandbox). The run lives on the server, so a reload of the page (or a second visitor) joins it instead of losing it. One tile per ZIP shows where it is: waiting, importing, booked, booked with rejected statements, rolled back, refused. A shield marks the uploads that came with a verified token. Numbers, the result and a live log of the services follow; the log stands still while you scroll back in it.
- **Chaos.** While an import runs, kill an importer in the middle of a batch or cut the database connections. Every ZIP still ends up booked, or failed with the reason on record; none stays waiting. "Account contention: high" spreads the statements over six accounts, so the importers meet on the same rows and the deadlocks multiply.
- **Tokens and keys.** Send a ZIP with a valid or a broken token and see why it is refused. Rotate the identity provider's signing key and see the API pick up the new one.
- **Send requests.** Pick `/healthz` or `/api/runtime` and a number up to 200,000: the server (the `generator` service) sends them to the API over six connections as fast as it can and shows the rate and the p50, p95 and p99 latency. The run lives on the server like an import.
- **Live** (requests per second and latency from Prometheus), **Batches** (the latest ZIPs), **Present** (a big-screen view) and a short guided tour.

## The demo case: importing bank statements

A bank sends its customers' account statements as ZIP files. Each ZIP holds XML files in the ISO 20022 **CAMT.053** format (a reduced version of the schema is in [schema/](schema/)), one statement per file. The service has to take thousands of these in at once and book every statement correctly.

What the demo shows, with a real service and not a toy endpoint:

- **Taking uploads in.** Two ways in: with a token (`/api/imports`, the sender is known and recorded) and as an anonymous sandbox (`/public/drop`, small files only, rate limited). Every broken token is refused for its own reason: expired, forged, wrong audience, missing permission.
- **Booking each statement all or nothing.** A statement, its entries and the balance of its account are written in one transaction. The files are checked against the XSD first, then against the business rules: the opening balance plus the entries must give the closing balance, the account must be one of ours and in the same currency, the entries must lie in the statement period, nothing may be imported twice.
- **Two ways to treat a bad statement.** `partial`: the bad statement is rolled back and recorded, the other nine stay. `strict`: the whole ZIP is one transaction with a savepoint per statement; every mistake is reported, then everything is rolled back, the nine good statements too, and each is accounted for.
- **Many importers at once.** Importers share the work through NATS JetStream. They update the same few accounts, so they run into deadlocks; the database ends one transaction and the core's `Retry` runs it again. The retries are counted and visible.
- **Seeing it work.** Every service exposes metrics, Prometheus scrapes them every two seconds, and the Grafana dashboard and the page show the same numbers.

The statements come from a generator that makes valid files and, on request, files that are wrong in one specific way (a wrong balance, an unknown account, a schema error, and so on), so every rule can be seen doing its job.

## What runs

| Service | Role |
| --- | --- |
| `web` | FrankenPHP with 18 PHP threads (`PHP_THREADS`), 16 of them running the worker script (`PHP_WORKERS`); serves the API and the static page over HTTP/1.1, HTTP/2 and, on the HTTPS port, HTTP/3 |
| `postgres` + `pgbouncer` | database, reached through a transaction pooler |
| `idp` | small identity provider: publishes its keys (JWKS) over HTTPS and hands out demo tokens |
| `relay` | command line process that publishes the outbox rows to NATS JetStream (several can run side by side), announces batches that were forgotten again (the sweeper) and deletes finished batches, runs and published outbox rows after `RETENTION_HOURS` (default 24, 0 keeps them; a batch drops its ZIP when it is finished) |
| `generator` | command line process that serves the runs the page asks for: it uploads the ZIPs of an import and sends the requests of "Try it" (the page follows the run, so a reload does not stop it) |
| `importer` (4 replicas) | take batches from NATS and book the statements; `docker compose up --scale importer=8` runs more |
| `nats` | JetStream message broker |
| `prometheus` + `grafana` | metrics, scraped every 2 seconds, with a provisioned dashboard |
| `init` | generates random secrets into a volume once; nothing secret is in the repository |

Hardening, exactly what is done and what is not:

- **Containers.** Every service has `no-new-privileges`. `web`, `idp`, `relay`, `generator` and `importer` run as a non-root user (uid 10001) with a read-only file system, all capabilities dropped and a process limit (`pids_limit`); the FrankenPHP binary has no file capabilities either (it listens on 8080 and 8443). `nats`, `prometheus` and `grafana` have their capabilities dropped but a writable file system (they write to their volumes). `postgres`, `pgbouncer` and `init` are not hardened beyond `no-new-privileges` (PostgreSQL's entry point needs some capabilities to prepare its data directory, and the others were not tried without). The secrets volume is readable by every service that mounts it, including Prometheus and Grafana. In Kubernetes the pods add `seccompProfile: RuntimeDefault`, `runAsNonRoot` and no service account token.
- **PHP** ([docker/php/prod.ini](docker/php/prod.ini)). No error output and no `X-Powered-By`; traces and error messages without argument values; `assert()` compiled away; 128 MB per PHP thread; strict session settings, although nothing starts a session; OPcache without timestamp checks and with the tracing JIT, for the command line services too.
- **Caddy** ([docker/Caddyfile](docker/Caddyfile)). No admin API, no `Server` header; time limits for reading the headers and the body, for writing and for idle connections; at most 16 KB of headers; 1 MB for an upload and 64 KB for any other API request, enforced before PHP sees the body; a request that waits more than 5 s for a free PHP thread is answered at once (`max_wait_time`). Every answer carries `nosniff`, `Referrer-Policy: no-referrer`, a `Permissions-Policy` that turns off every device API, `Cross-Origin-Opener-Policy` and `Cross-Origin-Resource-Policy: same-origin`; the page adds a Content-Security-Policy that allows nothing but its own files and `Cross-Origin-Embedder-Policy: require-corp`; the API answers get the core's own headers (`no-store`, a CSP that allows nothing). HTTPS adds HSTS.
- **Application.** Every request needs a verified token unless the route is marked public; uploads are inspected before they are stored (size, number of files, names, compression ratio) and unpacked again under the same limits, in memory; CAMT files are refused with a document type declaration, checked against the XSD and read without network access; every address of another service is parsed (RFC 3986) at start-up and refused if it is not a plain http or https URL; SQL takes bound parameters only.

## API

| Route | Purpose |
| --- | --- |
| `GET /healthz`, `/readyz` | liveness, and readiness (the database; `/api/status` reports NATS and Prometheus as well) |
| `GET /metrics` | Prometheus metrics, bearer token required |
| `GET /api/runtime` | PHP, JIT, server and core versions, uptime, memory |
| `GET /api/status` | state of every dependency |
| `GET /api/stats` | requests per second, p99 and total, read from Prometheus |
| `GET /api/sample.zip?seed=&files=&fault_rate=&fault=` | a ZIP of generated CAMT.053 statements (the same seed gives the same ZIP; some can be made wrong on purpose) |
| `GET /api/batches`, `GET /api/import/summary`, `GET /api/import/run?since=` | the latest batches, what the importers have done so far, and where every batch uploaded since a given moment stands (public) |
| `POST /api/import/runs`, `GET /api/import/runs/latest` | ask for a run of the page's import (JSON with `zips` 1-1000, `faults` 0-1, `mode`, `accounts` 1-500, `lock_order`; the `generator` uploads the ZIPs; 409 while a run is going), and follow the latest run (public) |
| `POST /api/load/runs`, `GET /api/load/runs/latest` | ask for a run of the page's "Send requests" (JSON with `requests` 1-200,000 and `endpoint` `/healthz` or `/api/runtime`; 409 while a run is going), and follow the latest run (public) |
| `POST /api/chaos/kill-importer`, `POST /api/chaos/cut-connections` | break things on purpose; need scope `chaos:write`, and answer 404 unless `CHAOS_ENABLED` is set (the compose file sets it, the Kubernetes manifests do not). At most 8 kills wait at a time: more get 429 |
| `POST /api/demo-rotate` | the identity provider starts signing with a new key (at most 10 a minute and client, `ROTATE_RATE_LIMIT`) |
| `POST /api/demo-token?kind=…` | a token from the demo identity provider: `valid`, `expired`, `bad_signature`, `wrong_audience` or `missing_scope` (at most 60 a minute and client, `TOKEN_RATE_LIMIT`) |
| `POST /api/imports?mode=partial\|strict&lock_order=sorted\|appearance` | upload a ZIP of statements; needs a valid token with scope `import:write`; at most 3,000 uploads a minute and client (`UPLOAD_RATE_LIMIT`). `lock_order` is how the importer locks the account rows: `sorted` (default) in a fixed order, `appearance` in the order the entries come, which makes the deadlocks visible |
| `POST /public/drop` | the same upload without a token: anonymous sandbox with tighter limits (at most 1,200 uploads per minute and client, `SANDBOX_RATE_LIMIT`). Every limit is a separate budget per kind of route, and 429 answers carry `Retry-After` |
| `GET /api/batches/{id}` | state of an upload; needs scope `import:read` |

Every route needs a verified token unless it is marked public (deny by default); a request for an unknown path gets 401 as well, so a stranger cannot map the API. An accepted upload is stored together with an outbox row in one transaction; the batch records whether it came with a token (`jwt`), who sent it and which key vouched for it, or came from the sandbox (`public`). The demo identity provider gives tokens to anybody: that is the demo, a real provider authenticates first.

### Known limits of the demo

- The importers, the API and the relay share one database role (`demo`). It reads and writes rows; it does not own the tables and is not a superuser.
- Statements are deleted with their batch after `RETENTION_HOURS`, while the balances stay: the same statement can be booked again after that. A real service keeps the statement ids.
- The rate limits count in the memory of one server process, so they are per pod (per container), not per cluster.
- The public run endpoints (`/api/import/runs`, `/api/load/runs`), the list of a run (`/api/import/run`) and the free tokens can be abused by anybody who can reach them: publish the demo only behind something that restricts access.
- An IPv6 client is counted by its /64 network; whoever has a larger one gets a budget for each /64 in it.

## Performance

Measured with k6 on one laptop-class machine (i5-14400, everything in Docker), so read the ratios rather than the absolute numbers. These runs were made with demo 1.x on PHP 8.4 and FrankenPHP 1.13; they have not been repeated on 2.0 yet. Method, raw results and the machine are in [benchmarks/](benchmarks/README.md).

| What | Result |
| --- | --- |
| `GET /healthz` | 15,000 requests per second without an error or a dropped request (p95 7 ms) |
| `GET /api/batches/{id}` (verified token, database read) | about 12,400 requests per second with 16 PHP workers (6,500 with 4: workers that wait for the database are the limit, not the CPU) |
| Import of 1,000 ZIPs (10,000 statements) | 11.5 s with eight importers, about 35 ms per ZIP with one; rows are locked in a fixed order, so there is no deadlock and every importer added helps (before: 67 s with eight, because of the deadlocks) |

**Is that good?** Yes, and for PHP very good. The same application on the same machine and server, started the classic way (a fresh boot for every request), saturates at about 1,300 requests per second and needs 3.6 ms per request; in worker mode it answers 15,000 and more at 0.5 ms. The import books about 700 statements per second with eight importers, each statement in its own transaction, checked against a schema and business rules. A bulk load would be faster, but it would give up the per-statement rollback that the import is about. It is one laptop-class machine, so read the ratios, not the absolute numbers.

The benchmarks folder keeps every run, before and after each change.
## Start your own service from this repository

The code is meant to be copied: the structure (a composition root per process, the compiled container, the Dockerfile, the compose file, the CI) is the part worth keeping, the demo's import is the example.

```bash
php scripts/rename.php "Acme\Orders" acme/orders   # your namespace and your package name
composer install && composer dump-autoload
composer ci
```

On GitHub, **Use this template** creates a repository with this content and none of its history. What is left to you: remove what you do not need (the import, the identity provider, the chaos switches, the page), and rename the services in `compose.yaml`, the `Dockerfile` and `k8s/`. Keep `tests/ArchitectureTest.php` and the CI: they hold the code to the rules of the core.

> **A smaller starting point:** [`slimfony/starter-template`](https://github.com/slimfony/starter-template) is a template repository without the demo's import, identity provider, chaos switches and page, with only the structure every service needs (the composition root, the compiled container, health checks and metrics, the Dockerfile, the compose file, the CI and the architecture test). Start there for a new service; start from this repository if you want the full reference.
## Development

Requirements: PHP 8.6 with the extensions `apcu`, `curl`, `dom`, `mbstring`, `pdo_pgsql`, `sodium` and `zip` (Composer checks them), and Docker for the stack. The tests that need PostgreSQL run when `TEST_DATABASE_URL` is set (`pdo-pgsql://user:password@host:5432/database`; the CI sets it), the APCu tests with `apc.enable_cli=1`.

```bash
composer install
composer ci          # composer validate, tests, PHPStan (max, bleeding edge, strict, deprecations), code style (PER-CS 3.0, PHP 8.5 migration, risky rules)
bash scripts/e2e.sh  # starts the stack and checks it (including the chaos scenario)
bash scripts/chaos.sh  # on a running stack: kill importers, cut connections, lose a message; nothing may be lost

cd e2e && npm ci && npx playwright install chromium
npx playwright test    # the page in a real browser, against the running stack
```

## Status

Version 2.0.3 (see [CHANGELOG.md](CHANGELOG.md)), on slimfony/core 2.0 and PHP 8.6. The stack, the API, authentication with key rotation, both upload paths, the outbox relay with its sweeper, the importers (`partial` and `strict` mode, ordered locking), the chaos switches, the page with the live import view, the benchmarks, the Kubernetes manifests and the template script work, and are exercised by the tests, by `scripts/e2e.sh` and by a browser test in CI.

The numbers on the page and in the benchmarks come from one laptop-class machine running everything in Docker. They show how the pieces behave and how a change moves them; they are not a capacity figure for a cluster.

## Roadmap

Next:

1. **More runs of the benchmark**: a second machine, more importers than eight, the importers on their own cores.
2. **The relay on its own**: how many outbox messages per second it publishes, and whether publishing several at once (not waiting for each acknowledgement) is worth it.

## License

MIT
