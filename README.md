# Didban — دیدبان

Know before they notice.

Laravel 13 owns identities, schedules and incident decisions. Independent Go agents pull work through the [v1 contract](openapi.yaml). Vue 3 uses Inertia 3 session pages. See [design](docs/architecture.md), [security](SECURITY.md) and [راهنمای دفاع](docs/university/README.md).

## Local installation

Use PHP 8.5 with pdo_sqlite, Composer 2, Node 26.14.0 and npm. From a fresh checkout run the following. Preserve existing .env and APP_KEY when upgrading.

```sh
composer install
cp -n .env.example .env
php artisan key:generate --no-interaction # new installations only
touch database/database.sqlite
php artisan migrate --no-interaction
npm ci
npm run build
php artisan didban:user admin@example.org --admin
php artisan serve --host=127.0.0.1 --port=8000 --no-interaction
```

Open [the console](http://localhost:8000). The user command prompts for a password. Omit --admin for a viewer. In separate shells start both processes.

```sh
php artisan schedule:work --no-interaction
php artisan queue:work --tries=3 --no-interaction
```

SQLite is the default. For local MariaDB 11.4 install pdo_mysql, set DB_CONNECTION=mariadb and uncomment DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD with credentials for a dedicated empty database. Clear cached config and migrate. Changing drivers never copies data.

## Enroll from adjacent checkouts

```sh
(cd ../didban-agent && go build -o didban-agent .)
export DIDBAN_SERVER=http://127.0.0.1:8000
invite=$(php artisan didban:invite node-a simulated-east --no-interaction)
cd ../didban-agent
DIDBAN_AGENT_TOKEN=$(DIDBAN_AGENT_TOKEN="$invite" ./didban-agent enroll)
unset invite
export DIDBAN_AGENT_TOKEN
./didban-agent run
```

Invitations expire in 15 minutes. Use a distinct identity and private buffer per process. For remote operation use HTTPS. The console creates monitors for all enabled enrolled agents, a selected region or specific agents. HTTP uses a full URL, TCP and TLS use host:port, DNS and ICMP use a hostname. The interval must exceed the timeout. Each interval schedules at most one round. The public page at /status includes only explicitly published active services.

## Alerts and operations

Set MAIL_MAILER=smtp and the MAIL settings for administrator email. The default log transport does not send mail. Optional DIDBAN_WEBHOOK accepts an operator-controlled HTTPS endpoint. Set TELEGRAM_TOKEN and TELEGRAM_CHAT_ID together for Telegram. Run php artisan didban:test-alert only with authorized recipients. The worker sends on incident open, recovery and agent presence changes after 90 seconds of silence. Failed channels retry every two minutes up to five attempts. Inspect Alerts, queue:failed, /up and application logs. An empty dashboard usually means a missing scheduler, worker or agent. Restart long-running processes after configuration changes.

## Compose deployment

Create .env with APP_KEY, a strong DB_PASSWORD, APP_URL, REVERB_APP_KEY and REVERB_APP_SECRET. Generate separate random values with openssl rand -hex 32. The app key for Reverb is public. Keep its secret private. Set REVERB_ALLOWED_ORIGINS to a comma-separated list of browser hostnames, without protocols or ports. Proxy WebSocket upgrades for /app/ to 127.0.0.1:8081 and set REVERB_PUBLIC_PORT=443 for a TLS proxy. Set SESSION_SECURE_COOKIE=true behind TLS. Docker uses MariaDB, Redis and Apache. Publish only through a TLS reverse proxy to loopback port 8080. Forward Host, configure trusted proxies for your network and prevent direct Internet access.

```sh
make build
make migrate
make up
docker compose exec web php artisan didban:user admin@example.org --admin
make logs
```

Back up before upgrades. Quiesce writes, protect the dump and retain the original app key. Restore into an empty compatible instance before redirecting traffic.

```sh
umask 077
docker compose exec -T mariadb sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb-dump --single-transaction -u didban didban' > backup.sql
# Only on the separate recovery deployment
docker compose exec -T mariadb sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u didban didban' < backup.sql
```

Rebuild, migrate and restart all roles together. Reverting an image cannot undo schema or data changes. For SQLite stop all writers and use the SQLite backup command. The daily retention job removes finalized rounds, related samples, sent alerts and audit rows older than the configured period (default 90 days). Incidents are retained independently. The administration screen accepts 7–3650 days.

## Verification

Run make test and make lint. The UI stack uses Vue Test Utils, Vitest through Vite Plus, a shadcn-vue loading skeleton, ESLint and Prettier. With Go 1.26.8, Python 3 and the adjacent agent built, run make demo. This uses a temporary SQLite database, two simulated regions, a real queue worker, HTTP and TCP on loopback ports 18080, 18081, 19090 and 19091 and explicit scheduler ticks. It stops the target, checks two incidents, restarts it and asserts recovery. The relay drops the first receipt after committing a result. The demo then restarts both agents and the API process with pending results on disk. The demo checks the replay counter, asserts exactly four messages at its local SMTP sink, disconnects one region and restores it without a false outage. No outbound notification credentials are required.

Horizon processes Redis jobs. Only administrators can view /horizon. Snapshot collection runs every five minutes. Reverb signals committed evaluations on private-fleet. The browser coalesces refreshes and polls every 15 seconds as a fallback. With no Redis use the local database queue and leave broadcasting disabled. The 30-day report counts fully operational rounds divided by observed rounds, excluding skipped and unknown rounds. This is sample availability, not time-weighted SLA. No delivery guarantee applies beyond the lease. See the university limitations before deployment.

## Monitoring and reporting

Set the failure policy to any, all or strict majority. Thresholds count consecutive rounds. Select a region and an agent list to take their intersection. Empty selectors include every enabled, enrolled agent. Rotating a token immediately invalidates the old bearer and issues a new invitation. Changing a target clears old encrypted probe settings unless you submit replacements.

The monitor editor accepts JSON for advanced options. An HTTP example is `{"headers":{"Accept":"application/json"},"body":"{}"}`. Body applies to POST. For DNS, `{"resolver":"192.0.2.53","answer":"192.0.2.10"}` illustrates numeric resolver and exact answer syntax. Use an authorized resolver. Targets are visible to signed-in viewers. Never place secrets in URLs. Header and body values are encrypted at rest and disclosed only to assigned agents.

Reports support 24 hours, seven days, 30 days and UTC ranges. Percentiles use nearest ranks among returned samples. Coverage is received samples divided by scheduled probes. Downtime sums incident intersections with the requested interval. MTTR uses complete incident lifetimes resolved in the interval. MTTD is omitted without an independent outage reference. Maintenance suppresses new rounds. A maintenance window with no round contributes no samples. The skipped round count does not measure maintenance duration.

Administrators can create mail, Telegram and webhook channels. Allow approved webhook hostnames in DIDBAN_WEBHOOK_HOSTS before adding destinations. A channel with no monitor selection applies globally, including agent presence alerts. Cooldown matches identical messages per channel and monitor. Built-in administrator email and operator-configured environment destinations remain independent. Test sends are real. Registration is disabled until enabled under Administration. Public page selection explicitly publishes service names, announcements and incident times.

## Telemetry and verification

Set DIDBAN_METRICS_TOKEN to at least 32 random characters and GRAFANA_PASSWORD to a distinct secret. Export DIDBAN_METRICS_TOKEN in the shell for the Compose secret. Start the optional services using

```sh
docker compose -f compose.yaml -f compose.metrics.yaml up -d
```

Grafana binds to loopback port 3000. Prometheus has no published port. /api/ready checks SQL and the selected Redis queue. /api/metrics requires a bearer and exports gauges over retained data. The workers gauge reports configured capacity of online agents. It does not measure simultaneous requests.

Run make stack-test for isolated Compose migrations, parallel claims, result replay, Horizon, Grafana and Prometheus checks. This reserves loopback ports 18083–18085 and deletes only its temporary Compose volumes at exit. Run make benchmark for simulated scheduling and API ingestion. See [measurements](docs/university/performance-evaluation.md). Local builds require PHP 8.5, Composer, Node 26.14.0 and Docker Compose with environment-backed secrets. The contract CI job requires access to the agent repository.

## Releases

Use independently versioned vMAJOR.MINOR.PATCH tags. Run checks before manually dispatching the release workflow on the matching tag. It publishes the container to GHCR and creates release assets. No automatic production deployment is configured.

For a controlled 800 ms HTTP delay, use `DIDBAN_DELAY_MS=800 make demo`. This also exercises shutdown with a slow in-flight check. The demo timeout is three seconds. See [the final verification report](docs/delivery.md) for measured scope and limitations.
