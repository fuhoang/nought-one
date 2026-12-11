# Docker deployment

nought.one uses two application images: Next.js and Laravel. The Laravel image
runs as the API, queue worker, scheduler, or a one-off Artisan command. Railway
runs independent services; Docker Compose is only for local development and tests.
Production PostgreSQL is provisioned through Railway. Redis is not required:
sessions, queues, scheduler locks and cache currently use PostgreSQL.

## Current deployment status — 18 November 2026

| Environment | GitHub branch | Services | Website / API |
| --- | --- | --- | --- |
| Staging | `develop` | web, API, PostgreSQL | `staging.nought.one` / `api.staging.nought.one` |
| Production | `main` | web, API, worker, scheduler, PostgreSQL | `nought.one` / `api.nought.one` |

Railway service metadata was read back on this date: all latest deployments were
successful, with roots `/apps/web` and `/apps/api` and the branches above. These
are GitHub-source Docker builds. The manual GHCR publishing/deployment workflows
below are available separately; they are not the active automatic deployment path.
Staging currently has no dedicated worker or scheduler, so it does not provide
continuous background-job or scheduled-cleanup coverage equivalent to production.

Cloudflare handles DNS; the domain remains registered at GoDaddy. The `www`
hostname redirects permanently to `https://nought.one`, preserving path and query.
Resend recovery/verification emails and private R2 storage were verified in both
environments. Production persistence, background jobs, worker recycling and
scheduler session continuity are recorded in [production verification](production-verification.md).
Managed backups/PITR, production restore rehearsal and external monitoring remain
deferred. See the staging logical-restore rehearsal below.

## Images and runtime boundaries

Build contexts are `apps/web` and `apps/api`. Both production images run as UID
10001. Application code is root-owned; only Laravel `storage`/`bootstrap/cache`,
Next.js `.next/cache`, and temporary directories are writable. Build stages keep
Composer, npm development dependencies and PHP compiler tools out of the final
images. PHP includes PostgreSQL, GD (JPEG/PNG/WebP), PCNTL and OPcache support.

The backend entrypoint accepts `api`, `worker`, `scheduler`, or an explicit command.
Production startup requires an existing `APP_KEY` and caches configuration after
runtime secrets are injected. It never generates keys or runs migrations itself.
The API runs nginx and PHP-FPM under a supervisor that forwards graceful stop
signals and exits if a required process fails. Worker and scheduler commands use
`exec` so PHP receives the container's signals directly.

The worker's 60-second timeout is below the configured production retry interval
of 120 seconds. Railway draining is 90 seconds for backend roles and 30 seconds
for Next.js. Worker and scheduler restart policies are ALWAYS: a worker recycles normally after one hour.
Live web/API services use ON_FAILURE; optional manual image-release templates
use ALWAYS. Template values do not describe every live setting.
Jobs must remain idempotent; a forced termination can still cause a retry.

`/health` checks Next.js. Laravel `/up` checks boot and `/ready` checks the database
and configured cache. Readiness failures return a generic 503 without diagnostics.
Worker and scheduler Docker checks use recent loop/tick heartbeats. Scheduler
health may take a minute to become ready. These are liveness signals, not proof
that every job succeeded: monitor failed jobs and cleanup backlog as well.

## Local development

Keep the existing `infrastructure/compose.yaml` project identity and
`postgres_data` volume. Do not run `down -v` on the development stack. If another
PostgreSQL server uses port 5432, stop that service or choose a local port mapping
before starting Compose. Do not run host and Docker web/API servers on the same
ports simultaneously.

Use the existing ignored `apps/api/.env`. For a new checkout, copy `.env.example`
to `.env` and generate a local APP_KEY once. Do not overwrite an existing file.
From the repository root:

```sh
export LOCAL_UID=$(id -u)
export LOCAL_GID=$(id -g)
docker compose -f infrastructure/compose.yaml -f infrastructure/compose.dev.yaml build
docker compose -f infrastructure/compose.yaml -f infrastructure/compose.dev.yaml up -d postgres
docker compose -f infrastructure/compose.yaml -f infrastructure/compose.dev.yaml run --rm api php artisan migrate --no-interaction
docker compose -f infrastructure/compose.yaml -f infrastructure/compose.dev.yaml up -d
```

The development build matches your host UID/GID so non-root PHP and Node can
write bind-mounted cache/log files without changing host ownership. Repeat these
exports in each shell used for development Compose commands. Production images
retain the fixed UID/GID 10001.

The website is on localhost:3000 and API on localhost:8000. Source files are bind
mounted; Linux vendor/node_modules and Next.js output use separate named volumes.
After dependency changes run Composer/npm installation inside the development
containers to refresh these volumes. Local mail is logged, never sent.

## Isolated production-image tests

`compose.test.yaml` is a standalone project called `nought-integration`. Do not
combine it with the development Compose file. It owns separate PostgreSQL and
asset volumes, uses ports 3011/8011, and has two databases: `nought_one_e2e` and
`nought_one_test`. Its hard-coded credentials and key are test fixtures only.

```sh
docker compose -f infrastructure/compose.test.yaml --profile tools build
docker compose -f infrastructure/compose.test.yaml up -d --wait postgres
docker compose -f infrastructure/compose.test.yaml run --rm api php artisan migrate --force --no-interaction
docker compose -f infrastructure/compose.test.yaml run --rm phpunit
docker compose -f infrastructure/compose.test.yaml up -d --wait --wait-timeout 150
node infrastructure/tests/container-smoke.mjs
sh infrastructure/tests/shutdown.sh
```

The smoke test exercises APP_ENV=production and runtime configuration caching,
using the unmodified production API entrypoint with database
sessions/cache, CSRF, card CRUD, publication and server-side frontend fetching.
The shutdown test enqueues a five-second job, sends SIGTERM while it runs, and
requires completion and a clean worker exit. It also checks that web/API/scheduler
stop without SIGKILL. The queue probe refuses non-test databases.

The existing browser suite needs test-only notification capture and outage
simulation. Its override mounts a guarded test front controller; it is **never**
part of a production deployment. Its array cache prevents unrelated tests from
sharing rate-limit counters. Production throttling is not changed.

```sh
mkdir -p apps/web/tests/.runtime/assets apps/web/tests/.runtime/private apps/web/tests/.runtime/sessions
# Linux only, if required: give container UID 10001 write access to this disposable
# test directory. CI uses chmod -R 777 on this ignored, fake-account-only directory.
docker compose -f infrastructure/compose.test.yaml -f infrastructure/compose.e2e.yaml up -d --wait api
cd apps/web
npm ci
npx playwright install chromium
E2E_EXTERNAL_SERVERS=1 E2E_PHP_CONTAINER=nought-integration-api-1 npm run test:e2e
```

The host PHP/Next.js test workflow remains supported; omit both E2E environment
variables to use it. From the repository root, remove only the disposable stack:

```sh
docker compose -f infrastructure/compose.test.yaml down -v
```

## Railway provisioning

For a new environment with full background-processing parity, provision Railway
PostgreSQL plus four image-based services: `web`, `api`, `worker`, `scheduler`.
Keep them in the same region; start with one replica each. Only web/API receive
public domains. Do not expose PostgreSQL, workers or scheduler publicly. Do not
attach application volumes: durable uploads belong in object storage.

The files under `infrastructure/railway/` contain service-instance settings used
by `deploy.mjs`, not legacy `railway.json` auto-discovery files. The script uses
Railway's GraphQL API and waits for each service deployment to succeed. API goes
first so its pre-deploy migration completes before worker/scheduler promotion.
The three backend services receive the same immutable digest. Frontend releases
are independent and do not trigger backend releases.

Copy the example environment settings into Railway's variable store and supply
real secrets there. Replace database service references if your database is named
something other than `Postgres`. Preserve one stable APP_KEY across API, worker
and scheduler within an environment; staging and production need different keys.
Set `CONTAINER_ROLE=worker`/`scheduler` for operational clarity (the entrypoint also
records the role for its local health check). Never copy test credentials.

Configure registry read credentials for private GHCR packages. Configure these
GitHub environment values for `staging` and `production`:

- Secret `RAILWAY_API_TOKEN`: a Railway account/workspace API token accepted by
  bearer authentication, restricted to the deployment workspace where possible.
- Variables `RAILWAY_ENVIRONMENT_ID`, `RAILWAY_WEB_SERVICE_ID`,
  `RAILWAY_API_SERVICE_ID`, `RAILWAY_WORKER_SERVICE_ID`,
  `RAILWAY_SCHEDULER_SERVICE_ID`.

Protect the production GitHub environment with required reviewers and allowed
release branches. Keep image auto-updates and source-repository auto-deploys off
for these image-based services. Do not trigger competing dashboard deployments
while a release workflow is running.

## Optional manual image release

The Container checks and images workflow builds Linux AMD64 images on GitHub's
Ubuntu runner, runs PHPUnit, runtime smoke/shutdown checks and desktop/mobile
browser tests, then publishes **those exact images** only when manually dispatched
with `publish=true`. Ordinary pushes and PRs only verify. It emits immutable GHCR
references in the workflow summary. No production secrets are available to builds.

Dispatch Deploy tested image with the component, environment and tested image
reference including `@sha256:...`. First deploy to staging, complete the checklist
below, then promote that same digest to production. For an initial launch, deploy
the backend before the web service. Backend migrations run once through the API's
pre-deploy command, not every container start. Use additive/backward-compatible
migrations so old and new services can overlap. Never automate destructive schema
rollback. Concurrent releases within an environment are serialized by GitHub.

Base images track Node 24/PHP 8.5 Debian bookworm and Composer 2. Rebuild regularly
for base security updates. Release reproducibility is by the published digest;
rebuilding the same source later can pick up newer base OS layers. The workflow
must pass again for the rebuilt image.

## Domains, Sanctum and internal requests

Production domains are `nought.one` and `api.nought.one`; staging uses
`staging.nought.one` and `api.staging.nought.one`. Production cookies scoped to
`.nought.one` also reach staging subdomains, so use distinct session and CSRF cookie
names across environments. The verified names are `nought_one_production_session`
and `XSRF-TOKEN-PRODUCTION` for production, and `noughtone-session` and
`XSRF-TOKEN-STAGING` for staging (scoped to `.staging.nought.one`). Preserve these
values when configuring services. Unrelated platform-generated domains
are unsuitable for this shared-cookie Sanctum setup.

Set `API_BASE_URL` to the browser-reachable HTTPS API origin and `PUBLIC_SITE_URL`
to the website origin. Optional `API_INTERNAL_URL` is server-only, for example
`http://api.railway.internal:8080`; Laravel listens on IPv4 and IPv6. The frontend
continues to validate returned image URLs against the **public** API origin.
`FORCE_PUBLIC_URL=true` makes Laravel generate public HTTPS URLs even when Next.js
calls it over private HTTP. Runtime URLs are not baked into the frontend image.

Configure exact credentialed CORS origins, Sanctum hosts without schemes, secure
HttpOnly session cookies and SameSite=Lax. The shared XSRF cookie is intentionally
JavaScript-readable; the browser sends its decoded value in X-XSRF-TOKEN after
requesting `/sanctum/csrf-cookie`. The response's `X-CSRF-Cookie-Name` header tells
the frontend which environment-specific cookie to read. Authentication and ownership remain backend
checks. Do not use wildcard CORS or disable CSRF to resolve deployment issues.

`TRUSTED_PROXIES=*` is suitable only behind controlled platform ingress: prevent
direct untrusted access to the origin. The application trusts forwarded client
IP/protocol/port, not forwarded host. On ECS configure the appropriate load
balancer/network trust boundary instead of copying this setting blindly.

## Private storage and external services

Create a private R2 bucket and bucket-scoped read/write credentials. Configure
`CARD_ASSETS_DISK=card_assets_s3`, the R2 endpoint, region `auto`, bucket and keys.
Keep public bucket access disabled. The S3 adapter throws on storage failures;
existing replacement/cleanup transactions remain intact. Images are streamed
through Laravel, which checks ownership or current publication on every request
and returns private/no-store cache controls. The scheduler retries failed cleanup.
Do not replace these URLs with public bucket URLs or long-lived signed URLs.

Existing local assets are **not automatically migrated**. Before importing a
local database into production, copy and verify every referenced object and then
update its disk reference in a controlled migration; retain originals until
verification succeeds. A clean production database does not need that migration.
R2-to-S3 migration can retain the `card_assets_s3` logical disk and object keys.

Mail uses the integrated Resend HTTPS transport: `MAIL_MAILER=resend`,
`RESEND_API_KEY`, `MAIL_FROM_ADDRESS` on the verified `nought.one` domain and
`MAIL_FROM_NAME`. Keep keys in Railway variables and use separate keys for staging
and production. Configure the environment's frontend URL so recovery links return
to the correct website. Both recovery workflows have been verified; local tests
continue to use array/log mail rather than sending real messages.

Enable PostgreSQL backups/PITR and rehearse restoration before launch. Railway
provisions the database, but backup configuration, restore checks and application
schema remain operational responsibilities. The example requires TLS; configure
certificate verification (`verify-full` with the appropriate CA/hostname) when
available for the chosen database endpoint. Never expose credentials in logs.

## Production verification and rollback

Before promoting a release:

1. Confirm image digests, non-root UIDs, health endpoints and APP_DEBUG=false.
2. Verify registration/login/logout and CSRF in an actual HTTPS browser, including
   blocked unrelated CORS origins and private routes when signed out.
3. Verify real recovery/verification delivery, correct frontend links and session
   revocation after reset. Check logs do not contain tokens or email contents.
4. Upload/replace avatar and logo; confirm private bucket objects, public access
   only while published, immediate revocation on unpublish, and owner-only private
   content. Simulate a storage failure and confirm the old image survives.
5. Verify link visibility/order, slug changes, QR website URLs and vCard downloads.
6. Redeploy API, worker and web independently. Sessions and objects must survive.
7. Process a real queued test job, check failed jobs, scheduler heartbeat and asset
   cleanup backlog. Railway HTTP deploy checks do not continuously monitor workers.
8. Configure ongoing external uptime monitoring, check resource usage and run a
   database restore drill. Bucket availability needs a separate controlled check;
   it is deliberately not queried on every HTTP readiness probe.

Keep the previous web/backend digests as recovery evidence, not as approval
to redeploy them. For Phase 06, follow the [authoritative application
rollback and recovery procedure](#rollback-and-recovery-decision-tree)
and recheck public and authenticated flows after any authorized rollback.
Do not automatically reverse migrations when reverting a container.

## AWS ECS/Fargate migration

Use the same immutable images in ECS tasks (copy to ECR if desired): separate web,
API, worker and singleton scheduler services. Map HTTP traffic through an ALB,
configure task health checks/draining, keep PostgreSQL in RDS and uploads in S3.
Use Secrets Manager for APP_KEY/database secrets and an ECS task role for S3
credentials instead of static keys. Laravel's S3 client supports the default AWS
credential provider chain when static keys are absent. Keep private networking,
public canonical URLs, cookie scope and controlled one-off migrations unchanged.
No Kubernetes or production Compose orchestration is required.

References: [Railway image/start commands](https://docs.railway.com/builds/build-and-start-commands),
[health checks](https://docs.railway.com/deployments/healthchecks),
[deployment draining](https://docs.railway.com/deployments/deployment-teardown),
[service API](https://docs.railway.com/integrations/api/manage-services),
[database responsibilities](https://docs.railway.com/databases),
[Laravel S3 configuration](https://laravel.com/framework/docs/13.x/filesystem).

## Local verification record — 4 November 2026

- Production images built for ARM64 and AMD64; required PHP/Node runtimes started.
- PHPUnit passed on host and in Docker: 203 tests, 966 assertions.
- Desktop/mobile Playwright passed against Docker: 60 tests.
- Release orchestration tests: 4 passed (including failed API rollout and immutable image checks).
- Frontend lint, TypeScript checks and production builds passed.
- Compose validation, production-mode HTTP/session/CSRF smoke tests, non-root and
  image-content checks, worker in-flight shutdown and API/scheduler/web shutdown passed.
- Simulated PHP-FPM failure stopped the API container as intended.
- Composer audit reported no advisories after the approved symfony/mime patch.

This section records the original Docker implementation only. Later live
deployment, domain/TLS, Resend, R2 and regression checks are recorded in
[production verification](production-verification.md). Backups/restoration and
monitoring remain deferred; optional manual image publication is not implied by
successful GitHub-source deployments.


## Basic analytics

Collection, owner reporting, retention cleanup, public browser tracking and the
owner dashboard are deployed and verified on staging and production as of
2 December 2026. Production release `6d8ed6b` was promoted through PR #34. See the
[verification results and limitations](production-verification.md#basic-analytics-release-verification--2-december-2026).

`POST /api/v1/public/cards/{slug}/events` accepts JSON containing only
`event_type: "view"` or `event_type: "link_click"`. It returns 204 for a recorded
event. Source (`web`), card identity and timestamps are server controlled. The
card must still be published; clicks additionally require at least one visible
Elsewhere link. Aggregate collection cannot prove which link was activated.
Card row locking serializes collection against publication updates and deletion.
Existing public GET responses remain unchanged and do not record events.

The endpoint alone excludes Sanctum's stateful middleware. It neither reads a
visitor session nor creates session/CSRF cookies. All other authenticated routes
retain their existing middleware. Clients must send `credentials: "omit"`, JSON,
and the browser's Origin header. The origin must exactly match an entry in
`CORS_ALLOWED_ORIGINS`; missing or unlisted origins receive 403, non-JSON requests
415, oversized bodies (over 1024 bytes) 413, and invalid payloads 422. Invalid
publication/missing cards return 404. These checks are browser abuse barriers,
not authentication: scripts can forge Origin and events.

Rate limits are configured in `apps/api/config/analytics.php`:

| Variable | Default | Scope |
| --- | --- | --- |
| `ANALYTICS_EVENTS_PER_IP_PER_MINUTE` | 60 | All collector requests per client IP |
| `ANALYTICS_EVENTS_PER_CARD_IP_PER_MINUTE` | 20 | Collector requests per client IP and card slug |

Limits have 60-second windows and return 429 with Retry-After. The same limits
cover views and clicks. Shared networks share a budget; distributed abuse can
still inflate counts. These are approximate activity counts, not unique visitors.
No queue, Redis, analytics provider or additional service is required.

Rate-limit keys use an APP_KEY-keyed HMAC of the resolved client IP; raw addresses
are not written to event rows or limiter keys. This is pseudonymous abuse data,
not a visitor identity. Card slugs are also hashed in limiter keys. Counters and
timers use the dedicated `analytics` cache store backed by the existing PostgreSQL
cache table and `DB_CACHE_CONNECTION`/`DB_CACHE_TABLE`, with the reserved prefix
`analytics-events:`. Existing authentication/cache settings are unchanged.
Expiry is logical after 60 seconds; `analytics:cleanup` physically removes only
expired rows with that prefix. With a healthy five-minute scheduler and no batch
backlog, rows normally disappear within about six minutes of creation. Scheduler
outages/backlogs extend physical retention; this is not a hard six-minute guarantee.
Infrastructure request logs have a separate policy and may contain addresses.

The existing `TRUSTED_PROXIES` configuration controls client IP resolution.
Forwarded addresses are honored only from configured trusted proxies. On Railway,
staging and production currently use `TRUSTED_PROXIES=*`. Staging was changed with
explicit owner approval after live testing found inconsistent proxy-address rate
limit buckets; production already used this setting. Both environments passed
rate-limit checks with forged forwarding headers through their public HTTPS
origins. This is evidence for the tested Railway ingress path, not proof that
arbitrary direct/internal callers are safe: wildcard trust also trusts those
callers. The production API had no TCP proxy configured at verification. Reassess
proxy trust before exposing another ingress path or migrating platforms.
Under-trusting can combine visitors under proxy addresses or split counters across
proxies; over-trusting can permit address spoofing and rate-limit bypass.


### Owner reports and UTC retention

`GET /api/v1/cards/{card}/analytics?days=7|30` requires the existing authenticated,
current owner session. Omitted `days` defaults to 7; other periods are rejected.
Reports remain available when a card is unpublished. Unknown/other-owner/deleted
cards return 404, guests/revoked sessions 401, and invalid periods 422. Successful
reports and error responses use `Cache-Control: private, no-store`.

The `data` response contains `card_id`, `period` (`days`, `timezone: UTC`, inclusive
`from` and `to` dates), `totals` (`views`, `link_clicks`) and ascending `daily`
entries (`date`, `views`, `link_clicks`). Totals are for the selected period, not
lifetime totals. PostgreSQL performs daily aggregation; PHP zero-fills at most
30 dates and sums those aggregated counts. Only supported event types count.
The timestamp columns store UTC values without a timezone; retain the application's
existing UTC timestamp convention. Public API response contracts are unchanged.

Retention keeps today in UTC plus the previous 29 complete UTC calendar days.
For example, on 26 November 2026, retain events from 28 October 00:00:00 UTC
inclusive; delete only earlier timestamps. Reports filter this boundary even if
a cleanup run is delayed. Historical analytics are limited to this retained period.

The existing production scheduler runs `analytics:cleanup` every five minutes,
with overlap and single-server guards. No staging scheduler is added. The command
captures fixed cutoffs, deletes in batches, rechecks cache expiry before deletion,
and is safe to rerun after an interrupted/partially completed execution. Defaults
are 1000 rows per batch, up to 100 batches each for events and cache rows. Reaching
the budget with rows remaining exits nonzero and requests another run. Failures
propagate as command failures rather than being silently marked successful.

For manual staging verification, first inspect the dry-run result:

```sh
php artisan analytics:cleanup --dry-run
```

Inspect the cutoff/counts before authorizing actual cleanup. Test synthetic
retention fixtures only in the isolated local database; do not modify real cards
or inject old events into live data. The manual staging cleanup command is:

```sh
php artisan analytics:cleanup --batch-size=1000 --max-batches=100
```

The new additive `(created_at, id)` index supports bounded event pruning. The
existing `(card_id, event_type, created_at)` index supports report filtering.
Index creation can briefly lock writes; assess table size before the approved
migration deployment. The index migration is applied in both environments.
Staging API pre-deploy runs `/usr/local/bin/entrypoint.sh php artisan migrate
--force --no-interaction`; production uses the same migration command. Manual
staging cleanup and automatic production cleanup have been verified; neither
live environment contained expired events for an old-event deletion test.


### Public browser tracking

Only the published public-card component mounts the tracker. A view is attempted
once after hydration when the document becomes visible; repeated visibility
changes or rerenders do not send another view. Reloads create a new attempt.
Metadata reads, server rendering, prefetching, QR/vCard/image requests, unavailable
screens and editor previews do not mount tracking. Owner visits count without
sending authentication cookies.

Only marked Elsewhere anchors generate aggregate link activations. Ordinary
mouse clicks, Enter activation, modified clicks and middle-clicks preserve native
anchor navigation; email, phone, profile Website and share/download controls are
not tracked. Context-menu "open link" actions are not observable as activations.

The small JSON request uses the server-configured public `API_BASE_URL`,
`credentials: omit`, no referrer, no caching, keepalive and a five-second timeout.
Requests are never awaited by navigation, retried or surfaced as visitor errors.
Do not use sendBeacon or the authenticated browser API helper, since the collector
must not send credentials or create a CSRF session. JavaScript blocking, transport
failures and browser delivery limits can lose events; these are approximate counts.
Stale open pages can attempt requests after unpublishing, but the backend rejects
them. The unavailable-page HTTP 200 backlog does not affect collection eligibility.

Isolated Playwright servers raise analytics rate limits because all fixtures share
localhost. PHPUnit verifies the configured production rate-limit behavior. The
higher browser-test limits are applied only after the E2E environment/database
guard and are never part of production configuration.


### Owner analytics dashboard

Each dashboard card has a View analytics link, including unpublished cards.
`/dashboard/cards/{id}/analytics` offers keyboard-operable 7/30-day radio controls,
selected-period totals and an accessible daily table. All dates are explicitly
UTC and include today. Empty states explain publishing/sharing; unpublished cards
retain their history. Counts are snapshots fetched when entering or changing the
period; there is no polling or unique-visitor claim.

The page reuses the existing session hook and authenticated API helper. Laravel
remains the ownership authority for both card metadata and reports. Session/account
changes unmount private report state; period changes clear the previous report
and abort stale requests. Failed loads retain the chosen period and offer retry.
A revoked session clears results and offers sign-in; missing/other-owner cards show
an unavailable state without card data. Dashboard routes inherit noindex metadata.
No public API contract, dependency or infrastructure component was added.

### Wallet QR keys

Wallet QR links are bound to the card UUID, its original slug and the configured
`FRONTEND_URL` origin. Set the API service's runtime variables
`WALLET_QR_ACTIVE_KEY_ID` (an integer from 0 to 255) and `WALLET_QR_KEYS`
(a JSON object mapping those IDs to base64-encoded 32-byte random keys). Use
separate keys for staging and production, independent of Laravel and Apple
credentials. No keys are needed while there are no issued links. Keep raw keys
out of Laravel's cached configuration, frontend variables and logs. Limit
access to the backend runtime secret store and redact token-bearing paths and
query strings in any configurable access logs or diagnostics.

To rotate, distribute the new key to every API replica before changing the
active ID. Verify old and new disposable links during rollout. Keep previous
keys for as long as their passes should resolve; there is no automatic token
expiry. Do not recycle an ID within the token version. Preserve the keyring in
the approved secret backup separately from application files. On loss, restore
the same keys or reissue the affected passes. On compromise, remove the key
from every replica rather than rolling back to it, and reissue the affected
passes. Changing the configured public origin also invalidates existing links.

### Apple Wallet signing

Keep `WALLET_APPLE_ENABLED=false` until staging has passed a real device
install. Set `WALLET_APPLE_PASS_TYPE_ID`, `WALLET_APPLE_TEAM_ID`, and
`WALLET_APPLE_ORGANIZATION_NAME` separately for each environment. Use
different Pass Type IDs and credentials for staging and production.

An authorized Apple Developer account holder provisions a Pass Type ID
certificate and the matching private key. Obtain the matching
[Apple WWDR intermediate](https://developer.apple.com/help/account/certificates/wwdr-intermediate-certificates/)
from Apple. Use the issuer of the leaf certificate, not just the newest
intermediate. Convert each item to PEM before encoding it and use Railway's
runtime secret variables on the API service only:

- `WALLET_APPLE_CERTIFICATE_BASE64`: complete PEM leaf certificate, base64-encoded.
- `WALLET_APPLE_PRIVATE_KEY_BASE64`: complete PEM private key, base64-encoded.
- `WALLET_APPLE_PRIVATE_KEY_PASSWORD`: passphrase for an encrypted PEM key; omit for an unencrypted key.
- `WALLET_APPLE_INTERMEDIATE_BASE64`: complete PEM intermediate certificate, base64-encoded.

Base64 is transport encoding, not encryption. Do not commit keys, paste
them into chat, or put these variables on Next.js or in Laravel's config cache.
The signer checks the dates, identities, key match and issuer signature; this
local check is not proof of Apple trust, revocation status or device acceptance.
It writes only the manifest, public intermediate and resulting signature to
private temporary files, which are removed after signing.

Before expiry, renew the certificate under the same Pass Type ID. Provision
and test the new credential set in staging, including an actual signed pass
on an iPhone. Replace the leaf, key, optional passphrase and matching
intermediate together in the API service, then restart or redeploy all API
replicas. Keep the previous complete set in the approved secret store for
rollback only while still valid and uncompromised. If signing fails, disable
issuance until a valid set is configured; if credentials were compromised,
revoke and replace them instead of rolling back. Keep Wallet QR encryption
keys independent of these rotations.

Before showing the official dashboard badge, an authorized account holder
must obtain the English web SVG from the
[Apple Wallet badge guidelines](https://developer.apple.com/wallet/add-to-apple-wallet-guidelines/).
Use the original artwork unchanged at `apps/web/public/wallet/add-to-apple-wallet.svg`
in the web build. Until supplied, the dashboard uses a plain text button for
eligible cards rather than recreating the badge.

## Subscription entitlement foundation

The Free and Pro catalogue lives in `apps/api/config/entitlements.php`.
Free allows two total cards for creation and two non-archived cards; Pro
allows ten of each. All owned cards, including drafts and archives, count
toward creation. The planned UK prices (£4.99 per month and £39.99 per year)
are future billing configuration, not different access plans. The API
reports configured limits separately from effective restrictions and uses
the same rule as the write path for `can_create`. A missing capability flag
means unavailable.
Existing Free capabilities remain available; the planned Pro capabilities
are not implemented or advertised by the foundation.

Leave `ENTITLEMENT_ENFORCEMENT_ENABLED` unset or `false` when integrating
the foundation. There are no Checkout routes, entitlement grant endpoints
or Stripe dependencies. The additive migrations do not backfill paid
coverage, start notice periods or archive cards.

An optional, UUID-keyed `account_entitlements` row holds trusted local
coverage, renewal grace, holds and a separate transition window. No row
means Free. Paid coverage starts inclusively and expires exclusively in
UTC. A failed first payment cannot grant grace; an eligible failed renewal
ends at the original paid boundary plus seven days (168 hours), never
seven days from a retry. Suspension and revocation override paid access.
Cancellation should stop future renewal without shortening the paid
window; this release does not write Stripe cancellation state. Failed renewal
must be recorded at the paid-through instant and the grace deadline must
match that instant plus seven days. The independent transition protects
existing active cards during its inclusive-start, exclusive-end window, but
does not grant Pro or extra creation, restore, or swap capacity. Effective Pro
can continue after that transition ends. These are entitlement decisions,
not live billing, payment recovery, customer notice, or transition activation.

Future trusted billing writers must acquire the user row lock first,
verify paid coverage and the renewal that failed, and preserve the original
start when confirmed coverage is contiguous. A late confirmation of
uninterrupted paid coverage is not a lapse; a new paid interval after an
actual gap has a new start. Future reconciliation must settle that distinction
before applying a downgrade and before overwriting the prior coverage record.

### Card archive foundation

A card's nullable `archived_at` is separate from publication intent. No
migration changes existing cards' publication or archives them. Downgrade
does not delete cards, and reconciliation does not restore or publish them. Archive and
restore operations keep slugs, links, assets and analytics. Archived cards
still count towards the total creation limit. Explicit restoration uses
the non-archived allowance; a swap moves one card in each direction
without changing the total or publishing either card.

Retention selections have two ordered slots. PostgreSQL checks that each
selected card belongs to the owner; deleting the card removes its slot.
Already archived or missing choices are skipped. Reconciliation and read-only availability use eligible saved slots in
ascending order, then published before unpublished cards, oldest creation
time first, and ascending UUID as the final tie-break. Persisted archives
are excluded from candidates. A preferred draft can outrank an unselected
published card without becoming published. A transition
preserves non-archived cards until its expiry without increasing the
creation limit. No transition is activated by this change.

Card creation, card updates/deletion, selection changes, restoration,
swaps and reconciliation acquire the owner row lock before resolving
entitlement and mutating state. Reconciliation preserves publication
intent and existing archive timestamps. The command
`php artisan cards:reconcile-archives` is not scheduled and is a no-op
when enforcement is off. It has not been run against deployed data.

Public routes reject persisted archives even when enforcement is off and
apply the effective retention set at expiry without writing archive or
selection state. A future billing writer needs authoritative period bounds,
payment or renewal-failure evidence, and coverage history sufficient to
tell a late contiguous renewal from a genuine lapse. Resolve that
distinction under the owner lock before replacing prior coverage or
materializing a billing downgrade; the current local resolver cannot
infer unconfirmed paid periods.

Apply the additive schema before starting the new API image. The old image
does not depend on the new tables or nullable column. PostgreSQL can
lock writes while adding the card constraints and indexes; check table
size and rehearse migration timing before scheduling a live deployment.
For application recovery, use the [authoritative application rollback
and recovery procedure](#rollback-and-recovery-decision-tree). Do not
select an unspecified previous image. Any revision that does not honor
persisted archives is unsafe regardless of commercial enforcement mode.
Retain additive schema only when compatibility and integrity are verified.
Dropping the new schema
loses paid coverage, grace and notice history, retention choices and
archive decisions. It is not the default production recovery strategy.
For disposable schema rollback, remove retention selections before the
referenced archive schema; existing card content and related rows are separate.

### Authentication technical debt

A Slice 2 test attempted to issue a Sanctum personal access token for a
UUID user. PostgreSQL rejected the insert because
`personal_access_tokens.tokenable_id` is a bigint. The concurrency
harness instead attaches the fixture user to the web guard in each
isolated request process. This verifies overlapping card transactions,
not bearer-token authentication. Investigate token issuance and a
UUID-compatible migration separately; the current session authentication
and token schema are unchanged.

### Public card availability and caching

Laravel checks publication, persistent archive state and, when enabled,
the effective retained set on each public authorization. Paid coverage,
grace and notice use their existing exclusive UTC end boundaries. No
scheduler run is required. The read uses one PostgreSQL statement for
identity, publication, archive state, coverage and the ordered retention
candidates; ordinary profile authorization does not lock the owner.
Events take shared owner and card locks in that order and check availability
and current visible-link eligibility before inserting. The event payload
still identifies only the event type, not an individual link.

| Entry point | Availability and cache contract |
| --- | --- |
| Laravel `GET/HEAD /api/v1/public/cards/{slug}` | Authorize current identity and availability before serializing; 200 or generic 404, both `private, no-store`. HEAD has no body. |
| Laravel `GET/HEAD /api/v1/public/cards/{slug}/assets/{asset}` | Check availability and the card-scoped asset ID before opening storage; private, no-store streaming or 404. |
| Laravel `POST /api/v1/public/cards/{slug}/events` | Existing origin, payload and throttle checks; availability before insert. An accepted event returns 204 `no-store`; valid submissions to unavailable cards return 404 `private, no-store` with no event. |
| Laravel `GET /api/v1/public/wallet/qr/{slug?}`, Next `/w/{token}` and `/c/{slug}?w=…` | Resolve an authenticated, identity-bound token and revalidate the UUID and slug at the destination. No-store redirect or card response; unavailable returns 404. |
| Laravel `POST /api/v1/cards/{card}/wallet/apple` | Existing owner, session, CSRF and provider checks plus availability before building a pass. No-store; unavailable returns 404. |
| Next `GET/HEAD /c/{slug}` and metadata | The proxy checks upstream before streaming and rewrites known 404s to the branded unavailable route. The dynamic render and metadata use a no-store fetch, deduplicated only within that render. Missing cards expose no profile metadata. Upstream failures show recovery UI rather than a false 404. |
| Next GET `/c/{slug}/qr.png`, `/contact.vcf`, `/opengraph-image` under the card path | Each handler fetches current public state before generating output; 200 for available data, 404 for unavailability, 503 for upstream failure, with `private, no-store, max-age=0`. Do not infer the GET response body or route contract from a HEAD probe. |

The ordinary Laravel read is authorized at its SQL snapshot, using a UTC
evaluation time captured for that check. A request authorized just before
a concurrent archive commits can already be loading related data or
streaming. Next's HEAD check and render fetch are separate: if the card
changes during that request, the render still rechecks before exposing
profile data, but a streamed status already sent cannot be changed.
Subsequent requests observe the committed state. No database locks are held
across object storage, rendering or downloads.

R2 objects are private. Public and owner asset responses stream through
Laravel; the application does not issue signed asset URLs or redirect to
R2, so there is no signed-URL validity window to configure. Content already
delivered, an open page, downloaded QR/vCard/assets and installed passes
cannot be recalled. A QR or installed pass can still exist; its live
destination is reauthorized on the next visit.

Keep both positive and negative responses out of shared caches. Verify
on staging that Cloudflare and Railway do not override no-store for public
profiles, RSC navigation, assets, images, downloads or Wallet redirects,
and that a fresh request flips from 200 to 404 and back after restoration.
Local verification does not establish live CDN behavior. Owner CRUD,
analytics and authenticated editor previews retain their existing authorization.

### Authenticated entitlement API and dashboard

`GET /api/v1/me/entitlements` uses the current Sanctum session. It does
not accept an account selector. Responses use `Cache-Control: private,
no-store`; the endpoint performs no entitlement or archive writes.

| Field in `data` | Type and meaning |
| --- | --- |
| `plan` | `free` or `pro`: the effective plan at one UTC evaluation time. |
| `enforcement_enabled` | Boolean: whether commercial restrictions are enabled. |
| `cards.total` | Nonnegative integer: all owned cards, including archived cards and drafts. |
| `cards.non_archived`, `cards.archived` | Nonnegative integers: effective counts that sum to `total`. Non-archived does not imply published. |
| `cards.creation_limit`, `cards.non_archived_limit` | Integers: configured plan allowances, not a cap on the reported counts. |
| `cards.can_create` | Boolean: the current result of the same total-count rule used for creates. Always true when enforcement is off. |
| `transition.status` | `none`, `scheduled`, `active`, or `expired`. A notice period does not grant Pro or increase the creation allowance. |
| `transition.expires_at` | UTC ISO 8601 timestamp, or `null` when no transition is recorded. |
| `features` | Object keyed by implemented capability, with boolean flags. Planned premiums are omitted, even for Pro. |

Coverage, counts and retained candidates are fetched in one PostgreSQL
statement, without row locks. The private card resource includes
`archived_at` (persisted UTC timestamp or null) and `effective_archived`
(boolean). An excess card can be effectively archived before that
timestamp exists. The private list uses one shared owner projection per
page, not one query per card. Public card JSON exposes neither field.

The dashboard uses the API's capacity result and does not infer status
from plan limits. With enforcement off, it keeps the existing card count
and create action, hides plan and quota messaging, and still labels
persisted archives. Archived cards keep authenticated editing and preview,
but do not show live link or Wallet actions. Navigation back from an edit
or deletion, pagination and the existing dashboard session refresh on
focus obtain fresh state; an idle tab is not continuously polled.
Separate reads may observe different committed states if a mutation lands
between them. Creation always rechecks capacity on the server.

A create rejected with HTTP 409 and `code: "card_quota_exceeded"` keeps the
draft input, announces the quota error, and refreshes eligibility without
resubmitting the write. If the refresh fails, a known rejected draft stays
blocked until a successful check; existing card management is not blocked
by an unavailable entitlement request. No Checkout or upgrade action is
introduced.

### Integration verification and commercial handoff

#### Staging database recovery gate

Before any authorized staging integration that can deploy or admit writes,
verify the current
Railway source branches, Wait for CI, pre-deploy command and environment
identity. The successful staging API and Web deployments inspected on
6 December 2026 were from `develop`; production API, Web, worker and scheduler
were from `main`. The staging Web service is named **Web Production**.
Railway runs the API migration in pre-deploy, before starting the new API;
Web deploys separately. The manual GitHub image deployment is not invoked
by the merge. Verify that each API targets its own PostgreSQL service and
bucket, with no cross-environment overrides. Compare secret-bearing
configuration privately and record only the result.

Use a PostgreSQL client matching the staging server major version. After
positively identifying staging, run `pg_dump --format=custom --no-owner
--no-acl` with read-only session defaults and credentials supplied privately.
Stream the archive to a mode-0600 file in a private directory outside Git;
record the tool exit code, UTC time, format, byte count and SHA-256. Never
print, commit or upload the dump. Before an authorised merge that can trigger
deployment, take a fresh staging-only backup. The backup must be at most
**two hours old at integration start**, with a successful isolated restore
rehearsal. Stop and renew the recovery point if it ages out or relevant source
identity or schema conditions change. The previous Phase 05 backup was
deleted and is unavailable.

Use encrypted-at-rest storage outside Git, with directory mode 0700 and
backup mode 0600. Positively identify the staging environment and private
database using independent identifiers and exclude production. Record
server/client versions, extensions, UTC snapshot/start/end times, exit
status, size and SHA-256. Check the archive inventory with `pg_restore --list`
and retain only sanitized evidence.

The zero-loss recovery point objective is conditional on a verified freeze
of all relevant writers, including background and operational writers. Track
authorized staging fixture writes separately. If a full freeze is impossible,
quantify and account for post-snapshot writes and obtain owner acceptance of
the potential loss before restoration. The recovery time objective is two
hours from the authorized recovery decision, subject to rehearsal, not an
SLA. Keep the protected backup for at least seven days after independent
staging acceptance; extend retention if acceptance is delayed or an incident
remains open. Explicit owner authorization is required for deletion.

Restore with `pg_restore --exit-on-error --single-transaction --no-owner
--no-acl` into a disposable, matching-major PostgreSQL container with no
published port and an internal Docker network. Verify the recorded SHA-256
before restoring. Compare migration history,
schema, key constraints, required indexes, approved integrity invariants
and aggregate counts. Rehearse both the candidate and qualified rollback
pair; record restore duration and disposable cleanup. Source queries outside the
dump snapshot can differ if writes occur. Database backups include asset
references, not the R2 objects or later writes. Volume snapshots and PITR
have different recovery boundaries; do not assume either is enabled or a
substitute for an application-consistent restore. Use only local application credentials,
an array mailer and no route to external services.

On 6 December 2026 a staging PostgreSQL 18.6 archive restored successfully
into local PostgreSQL 18.6. The three entitlement migrations preserved the
existing user, card, link, asset and event rows and created no entitlements,
retention selections or archives. Both API revisions started. The candidate
allowed a disposable Free account to create beyond its configured limit
with enforcement off. The previous API passed authenticated session, card
listing, creation and editing, publication and unpublication, and link and
asset-reference listing checks against the upgraded schema. The rehearsal
backup and disposable database were deleted. Staging PITR remains disabled;
external asset restoration and PITR were not tested. No hosted database
migration was executed as part of the entitlement rehearsal.

Use the [authoritative application rollback and recovery
procedure](#rollback-and-recovery-decision-tree) to qualify a compatible
API/Web pair and retained schema. Do not drop entitlement
tables or archive columns as a routine rollback. For production, separately
verify a backup and isolated restoration, agree on recovery objectives and
asset recovery, and rehearse with representative data volume. The staging
logical-restore rehearsal does not establish production readiness.

Use the local and container workflows in [CI](ci.md) and the
[isolated production-image procedure](#isolated-production-image-tests).
Run fresh migrations and the complete PHPUnit suite on disposable
PostgreSQL. The entitlement migration upgrade test rebuilds the pre-feature
schema inside a test transaction, adds an over-limit fixture with a
published card, links, asset references, appearance and analytics, then
verifies that the additive migrations preserve those rows and leave creation
available with enforcement off. Run
`vendor/bin/phpunit tests/Feature/Cards/CardQuotaConcurrencyTest.php` to
verify the owner-lock and public-read cases with independent connections.

Build the production frontend and run the full desktop/mobile suite with
`ENTITLEMENT_ENFORCEMENT_ENABLED=false npm run test:e2e` in the isolated
host harness. Separately run
`ENTITLEMENT_ENFORCEMENT_ENABLED=true npm run test:e2e -- tests/entitlements.spec.ts`
against the isolated host API. The external container harness runs the
default-off suite; its Wallet-QR token cases run in the host harness with
ephemeral keys. Neither browser run should point to deployed services.

Slice 6 candidate verification: 16 fresh migrations; 397 PHPUnit tests
and 2,492 assertions on both host and container, including 16 concurrency
cases. One complete default-off host browser run passed 132 of 138 cases
(six enforcement-only skips). The isolated enforcement-on run passed 10
of 12 (two default-off skips). The complete container browser run passed
128 of 138 (the same six plus four host-key Wallet cases). No failures,
retries or flaky cases were recorded. Image builds, non-root runtime
checks, HTTP smoke, graceful shutdown and all four release-script tests
also passed. These are local results, not deployed verification.

| Follow-on work | Extension point and constraint |
| --- | --- |
| Archive management | The owner-scoped archive, restore, swap and retention APIs are described below. Customer-facing UI is a separate slice. |
| Premium appearance | Start with `CardAppearance`, the authenticated editor and the public resource/renderers. Check the catalogue server-side, separate saved settings from public fallbacks, and only expose a flag once its feature is implemented. Cover branding removal, new templates and custom colours separately. |
| Premium QR | Extend the current PNG generator and authorized asset path for validated colours and logo composition; retain the existing Free PNG and recheck scan readability. |
| Premium analytics | Extend event collection and aggregation with an approved 90-day retention policy and stable link attribution. Pruned events and unlabelled historical clicks cannot be recovered. |
| Stripe and Portal | Use hosted Checkout and Customer Portal and keep environment-specific price mappings out of the catalogue. Verified, idempotent webhooks and reconciliation must write authoritative paid coverage and handle late, repeated and out-of-order deliveries. Production can reuse its scheduler; staging needs a manual path unless separately approved. |

Future billing mutations lock the owner row **before** reading coverage,
selection or cards and keep local changes in the same transaction. Do not
hold that lock across Stripe or storage requests. A trusted writer must
compare prior and verified incoming period history under the lock before
materializing a downgrade: a late contiguous renewal must not freeze an
incorrect archive decision. Once a lapse is established, apply the
retention decision before another mutation can change its ordering. Paid
reactivation does not automatically restore archived cards.

Integrating the disabled foundation is separate from activating it.
Staging deployment and live CDN/cache verification still require separate
approval and evidence. Before commercial activation, obtain an approved
aggregate inventory (affected account count is currently unknown), deliver
customer notices and a retention-selection workflow, and explicitly
start each affected account's 30-day transition. Confirm the reconciliation
and support procedures before its deadline. Complete Stripe merchant
verification, UK VAT/tax review and the terms, cancellation and refund
disclosures before live payments. Decide on database backups/PITR, an
isolated restore rehearsal and external uptime monitoring; these remain
deferred, not provisioned by the foundation. The existing Sanctum token
schema issue is separate from the verified browser-session flow.

### Customer archive and restoration API

Use `PUT /api/v1/cards/{card}/archive` to archive an owned card and
`DELETE /api/v1/cards/{card}/archive` to remove archive state, not the card.
Both use the current Sanctum session, stateful CSRF for browser writes,
and accept no state or capacity fields.
Both return HTTP 200 with the private card resource on success, including
`archived_at`, `effective_archived`, and unchanged `is_published`.
Repeated archives preserve the timestamp; restoring a card that is already
effectively non-archived succeeds. Responses are private and no-store.
Unauthenticated or superseded sessions return 401; missing and foreign cards
return indistinguishable 404 responses.

An archive can include an unpublished card or the owner's last non-archived
card. It remains privately manageable, still counts toward creation capacity,
and is unavailable publicly. Restoration preserves publication intent and
only makes a card eligible for public availability if it was published.

With commercial enforcement disabled, there is no commercial restore cap.
Otherwise the resolved non-archived allowance applies, independent of total
ownership. A transition protects existing cards but grants no extra restore
capacity. A full account returns HTTP 409 with `restore_capacity_exceeded`.
Both operations use the owner lock and reconcile pending downgrade state before
deciding whether to write. A rejected restore rolls back any reconciliation
writes made in that transaction. Archive operations do not rewrite retention
selections; archived selections remain ineligible while the card is archived.

### Customer atomic swap and retention selections API

These endpoints use the current Sanctum session, stateful CSRF for writes,
and private, no-store success and error responses. The owner comes from the
session, never from the payload.

- `POST /api/v1/cards/swap` accepts distinct UUIDs in `archive_card_id` and
  `restore_card_id`. An HTTP 200 response contains complete private card
  resources at `data.archived_card` and `data.restored_card`. The outgoing
  card must be non-archived and the incoming card archived after reconciliation.
  Missing or foreign cards both return 404; invalid input returns 422.
  Unexpected states, including an immediate repeat, return HTTP 409 with
  `swap_state_conflict`. After an ambiguous response, refetch before retrying;
  a conflict is not a receipt for the original request.
- `GET /api/v1/me/retention-selections` reads preferences without persisting
  any archive changes. The `data` object contains `can_update`,
  `max_selections` (2), and ordered `selections` with `slot`, `card_id`,
  and `eligible`. Only occupied slots are returned, including saved but
  ineligible archived cards. It is available even with enforcement off.
- `PUT /api/v1/me/retention-selections` accepts two required JSON lists,
  `expected_selections` and `selections`, of zero to two objects containing
  integer `slot` (1 or 2) and UUID `card_id`. Duplicate slots and normalized
card IDs are rejected within each list. The desired list replaces the
  entire saved set; an empty desired list clears it. UUID case and array order
  do not affect comparison. Success returns the same HTTP 200 shape as GET.
  Missing, foreign, or newly ineligible choices return the same 422 validation
  error. New or moved choices must be non-archived; an existing archived
  choice can stay in its original slot or be omitted. Slots are not compacted.

Both UUIDs are normalized to lowercase before distinctness validation.
Do not send sequential archive and restore requests: one half could commit
without the other and admission rules would differ. Drafts are eligible.
Swaps are uncapped with enforcement off. With enforcement on, a count-neutral
exchange must leave the non-archived count at or below the plan allowance.
An active transition protects existing cards but does not expand the allowance;
an over-limit exchange returns HTTP 409 with `swap_capacity_exceeded`. A swap
preserves both cards' publication intent, content, and saved preference rows.
New public requests use the existing availability boundary; restoring a draft
does not publish it, and previously delivered copies cannot be recalled.

Retention writes require enforcement and either effective Pro (including
eligible renewal grace) or an independently active transition. The transition
can permit edits despite suspension or revocation of paid coverage. Otherwise
PUT returns HTTP 403 with `retention_selection_unavailable`. Coverage, grace
and transition end boundaries are exclusive and evaluated in UTC after the
owner lock is acquired. Replacement compares the persisted pair set, not
eligibility flags. A mismatch returns HTTP 409 with
`retention_selection_conflict`; clients must refetch before resubmitting.
An intervening change that returns to exactly the same slot/card set cannot
be detected by this comparison.

Both writes reconcile pending archives under the same owner lock before
validating and applying the requested changes. Due reconciliation uses the
previously persisted preferences: a replacement cannot retroactively rescue
a card excluded by the old ranking. Reconciliation and all requested writes roll back
together on rejection or failure. Archiving keeps saved preferences;
restoration can make them eligible again, and deletion cascades. Neither a
swap nor a preference write rewrites the deterministic fallback order.

Verify with the focused `CardManagementApiTest`, `PublicAvailabilityTest`,
and `CardQuotaConcurrencyTest` suites, then the full Laravel suite on
disposable PostgreSQL as described in [CI](ci.md). Exercise both enforcement
modes and use the existing local browser harness for public availability
regression. These checks do not constitute live CDN or Wallet verification.

### Dashboard archive management

The authenticated `GET /api/v1/cards` list accepts an optional
`archive_state=all|active|archived` query parameter. Omitted and explicit
`all` return the same inventory; unsupported, empty, and array values return
HTTP 422. All responses use private, no-store caching. Results remain
ordered newest first, with descending UUID for ties, 15 per page. Pagination
totals and links belong to the selected filter; explicit filters are retained
in the links.

Active means effectively non-archived, including drafts. Archived includes
both persisted archives and cards excluded by effective retention, even if
`archived_at` is null. Publication intent (`is_published`) alone does not
establish public availability. Filtering, the filtered count, and the card
annotations come from one read-only PostgreSQL statement. It uses the
existing ranked candidates and reads only a bounded page per possible
configured allowance. The existing entitlement resolver selects the result
at one UTC instant using coverage from that statement. No row lock or
archive reconciliation is performed by the list. Separate page requests
can observe concurrent changes.

The dashboard starts at All, with Active and Archived filters and authoritative
account counts. Archive requires confirmation and preserves content, private
editing, analytics, publication intent and retention preferences. Every restore
requires confirmation, including drafts. A restored card may become publicly
available if published when the operation is processed; otherwise it remains
a draft. The separate permanent Delete action stays in the editor.

Swap selects one outgoing card from the server-paginated Active list and
requires confirmation of both cards, including the same conditional public
availability of the incoming card. Restore and swap preserve the publication
setting at execution time; neither request asserts a publication precondition.
The dashboard sends a single atomic
swap request, never an archive-then-restore sequence. At the enforced
active allowance, a swap is available instead of restore; above the
allowance during transition, neither adds an exception for capacity. With
enforcement off, commercial limits are hidden and voluntary archive
management remains available. Archived cards still count toward total
creation capacity; an active slot is not a creation slot.

The dashboard applies confirmed mutation resources together and refreshes
the list and entitlement data. A failed refresh does not reverse a
confirmed result. When a response is lost or the cards have changed,
refresh before asking the customer to confirm another action. Automatic
replay is not used for an uncertain write. Status revalidation on editor
resume refreshes only the archive and publication flags; it leaves the
profile, appearance, links, assets and dirty state untouched. Resume events
are coalesced and deferred during an in-flight editor save or status read.
Pending work is cleared when the editor leaves its card or loses its session.
This does not poll or require additional infrastructure. A failed
editor status check hides public controls until verified without discarding
unsaved work. A card can still change between a UI check and a confirmed
mutation; the API remains authoritative.

Verify the focused `CardArchiveListTest`, the PostgreSQL concurrency suite,
and the complete Laravel and container/browser regressions. Run
`tests/archive-management.spec.ts` in both the default-off browser harness
and an isolated enforcement-on host run. Do not use these checks as
evidence of live CDN or physical Wallet behaviour.

Editor session authority is owner-scoped. An observed same-owner recovery
preserves drafts; a different owner gets fresh private state. Obsolete results
cannot unlock or update the replacement context. Operation ownership guards
publication, profile, appearance, link and asset writes and deferred work,
including initial CSRF and HTTP 419 retry dispatch. An unobserved same-owner
session replacement is not always detectable; aborting client work cannot
cancel or roll back an already-dispatched server mutation.

### Retention management dashboard

`/dashboard/retention` is linked from the dashboard when enforcement is on
and current permission or saved selections warrant the entry. Off mode hides
the entry and direct visits show a neutral unavailable state. When permission
is absent but saved selections exist, they can be reviewed read-only.

Two labeled slots preserve gaps. Users can select, remove, replace, clear,
discard or explicitly Save; duplicate cards are not selectable. Candidates
are server-paginated. Saved-card lookups supply display identity and
eligibility; an archived or unavailable saved choice is not silently
discarded or restored when supplementary lookup fails.

The form keeps the acknowledged baseline, unsaved draft and latest server
snapshot separate. Conflicts require explicit review; an ambiguous write
is reconciled by a fresh read, not replayed. A confirmed success stays
confirmed if supplementary refresh then fails. Observed same-owner auth
recovery preserves the draft; different-owner replacement revokes old
authority. Permission is revalidated on focus, visible resume, pageshow
and due expiry. Superseded reads cannot grant permission. Failed refresh
suspends saving until revalidation; retry is available. Capped timer
wake-ups schedule the remaining interval rather than consuming a distant
expiry. Client timing is advisory and cannot grant permission.

Labeled priority controls, keyboard-operable candidates and live feedback
support desktop and mobile use. Explicit exit/discard confirmation and
document unload warning protect dirty state where supported; this is not
a blanket guarantee for every browser/router navigation. There is no
autosave, automatic replay, restoration or publication, or prediction of
the future retained set.

### Phase 06 staging integration — future, separately authorized

The published application baseline includes Slices 2–6; the staging
integration described here has not been performed. Keep commercial
enforcement off, Checkout unavailable and the Wallet provider disabled.
No production promotion is included. The four operational prerequisites
remain **open**:

| ID | Evidence required before integration |
| --- | --- |
| OP-7A-01 | An authorized repository administrator verifies effective develop/main protection, rulesets, required check identities, bypass and merge permissions. |
| OP-7A-02 | The staging operator and database owner verify server identity/version, schema and migration ledger, and approve pending work. There are no new migrations in the Phase 06 branch delta, but the existing API pre-deploy command `/usr/local/bin/entrypoint.sh php artisan migrate --force --no-interaction` can apply pending existing migrations. |
| OP-7A-03 | Release and backend owners identify the actual prior API/Web revisions and compatible artifacts, verify retained-schema compatibility, and rehearse archive-safe rollback. Pinned Phase 05 source is archive-aware at the public boundary; live rollback qualification is still outstanding. |
| OP-7A-04 | Railway and Cloudflare operators attest to environment/service identity, deployed revisions, source branches, automatic deploy/Wait for CI, root/start/pre-deploy/health, database and volume isolation, private R2 bucket and credential scopes, cookie/CORS separation, effective runtime enforcement and Wallet state, DNS/proxy/cache/Worker behavior, and production isolation. Record sanitized evidence only. Historical mapping is not a live readback. |

#### Rollback and recovery decision tree

This is the authoritative Phase 06 application rollback procedure.
Persisted archive protection is required whether commercial enforcement
is on or off. A pre-Phase 05 or other revision that does not honor persisted
archives is not safe merely because enforcement is off or the image was
previously tested. Do not assume all historical revisions behave the same.

Pinned Phase 05 develop
[`54baedb6088cb3c8470ed266f8f000b990126569`](https://github.com/fuhoang/nought-one/blob/54baedb6088cb3c8470ed266f8f000b990126569/apps/api/app/Services/CardAvailability.php#L28-L38)
requires publication and `archived_at IS NULL` in its shared public lookup
before the enforcement-off branch. That proves archive awareness at that
source boundary only, not live pairing, cache behavior or rollback approval.

Before qualifying an actual rollback candidate, identify the deployed API
and Web revisions and compatible artifacts, verify application and
configuration compatibility against the retained schema and migration
ledger, and rehearse recovery. Verify persisted archive protection,
affected public resources and applicable Cloudflare behavior. OP-7A-03
remains open. Neither `main` nor an unspecified previous image is approved.
Prefer the verified compatible pair with additive schema retained only
where compatibility and integrity are established.

Application rollback does not reverse committed database writes. Keep
configuration rollback, forward repair, database restoration and cache
correction separate. Database restoration requires explicit owner
authorization and a quantified recovery-point decision.

| Trigger | Contain and classify | Recovery choice / release condition |
|---|---|---|
| Migration error or unexpected ledger | Stop new API rollout and writes as appropriate; capture sanitized errors, transaction/partial-commit state and ledger. | Keep prior healthy compatible pair if safe. Prefer approved forward repair for partial commits. No manual rerun, destructive down migration, or DB restore by default; restore only with separate owner authorization and data-loss decision. |
| API or Web deployment failure | Record actual revisions and health; stop acceptance, isolate failing component. | Roll back the failing app only if the resulting pair is proved compatible; otherwise restore a known compatible pair. Recheck migration/schema, sessions and public boundaries. |
| Mixed deployed revisions | Compare source/artifact identities; prevent customer-facing writes along incompatible paths. | Approved forward deployment of the matching component or compatible pair rollback. Do not infer success from two green health endpoints. |
| Health or authentication failure | Check readiness versus boot, host mapping, cookies/CORS and session authority; no secret dumps. | Separately authorized configuration rollback if proven misconfiguration, or application rollback/forward repair if proven code issue. Restore only after cross-owner/session and CSRF checks pass. |
| Card-management regression | Halt affected mutations, preserve state and collect fixture/API evidence. | Prefer bounded forward repair if rollback would remove essential controls or lose compatibility. Rollback does not undo accepted writes. |
| Unexpected public availability | Treat as exposure: halt affected writes/traffic as separately authorized, distinguish origin from edge, preserve sanitized evidence. | Only archive-aware compatible application recovery; cache correction is its own authorization. Reverify all affected positive and negative routes before reopening. |
| Unexpected enforcement | Stop activation-related tests and relevant writes; identify actual runtime flag and possibly affected rows. | Authorized configuration rollback to off; committed archives are not automatically restored. Require separate review for any repair or restore. |
| Data-integrity discrepancy | Freeze writes, compare ledger/schema/invariants and account for post-snapshot writes. | Decide between forward repair and explicit owner-authorized database restoration after quantified impact. No restore or row edits by default. |
| Cloudflare inconsistency | Compare equivalent fresh origin/edge requests and status/cache headers; stop public acceptance. | Separately authorize rules correction or purge only after root cause and scope are known. Do not use DB restore to fix cache. |
| Incomplete fixture cleanup | Suspend acceptance; identify exact synthetic resources and unresolved references, no broad deletion. | Separately authorized scoped cleanup or forward repair, then verify no synthetic assets/accounts/events remain as agreed. Preserve evidence, never delete real data. |

#### Controlled staging runbook

Do not execute without the applicable approvals and prerequisites above.
Stop on identity drift, unexpected migration, conflicting environment
settings, missing recovery evidence, or a failed acceptance check.

1. Verify the approved candidate, clean repository, and exact scoped documentation.
2. Verify required hosted checks and effective branch protection.
3. Verify live staging and production isolation, mapping and actual service settings.
4. Confirm effective enforcement off, Checkout unavailable, and Wallet disabled.
5. Establish a fresh protected staging backup and successful isolated restore.
6. Verify migration ledger, pending work and archive-safe rollback readiness.
7. Obtain separate owner authorization for PR readiness and merge.
8. Integrate PR #41 into `develop` only.
9. Verify actual integration commit, parents and tree against the approved result.
10. Verify actual `develop` CI and Railway Wait for CI; do not substitute PR results.
11. Verify the deployed API and Web revision pair independently.
12. Verify migrations, ledger, API readiness and Web health.
13. Run separately authorized staging regression cases with synthetic fixtures.
14. Verify origin and applicable Cloudflare edge behavior without unapproved purges.
15. Clean up only authorized, run-scoped synthetic fixtures and resources.
16. Recheck data integrity, flags, revisions, isolation and production refs.
17. Preserve sanitized evidence and stop for independent acceptance.

#### Staging acceptance matrix

All cases run with **shared staging enforcement off**. R = read-only
inspection or a sessionless public probe; it does not mean no operational
logging. S = business-data read with possible session persistence. A
stateful Sanctum request can save session state even on GET; the repository
defaults to a database session driver, but live staging storage is not
verified. W = explicit synthetic business-data write, analytics event,
authentication/session mutation, rejected-write probe or fixture cleanup.
S and W require applicable staging authorization. F = authorized run-scoped fixture cleanup
under ST-10a; include sessions, events, asset objects, mail side effects
and test accounts in the fixture plan. Use approved disposable accounts
only; never delete customer data or perform broad cleanup. Do not enable
commercial enforcement to exercise negative capacity cases.

The matrix contains **26 individual cases**. None has been executed.

| ID | Preconditions and fixture | Exact operation → expected result | Required evidence | Mutation / cleanup | Failure class / mode |
|---|---|---|---|---|---|
| ST-01a | Approved revision, known staging services; no fixture | Compare deployed API/Web origin revisions and source roots with approved pairing; GET Web /health, API /up and /ready → expected revision and healthy | Sanitized service metadata and status/time | R / none | Deployment blocker / OFF |
| ST-01b | Approved migration plan; authorized read-only metadata | Compare before/after migration ledgers and pre-deploy status → only approved existing schema work | Ledger names, version and sanitized exit status | R / none | Schema blocker / OFF |
| ST-02a | Two synthetic owners, separate browser profiles | Sign in as each; attempt A-only list/detail and B substitution → private success only for owner; foreign/missing indistinguishable | Redacted status and test fixture labels | W sessions / sign out, F accounts | Security blocker / OFF |
| ST-02b | Authenticated synthetic owner, test card | Submit stateful archive with missing CSRF, then current token; invalidate session and retry → rejection without token, authorized success, old session rejected | Status, unchanged pre-rejection state, post-action card annotation | W / restore then F | Security blocker / OFF |
| ST-02c | Signed-in synthetic owner | Log out and call private card API with the former browser session → 401; no card or preference data | Redacted status and response shape | W session / F account | Security blocker / OFF |
| ST-03a | Synthetic Free owner over ordinary capacity via authorized fixture | Inspect entitlements, create beyond Free commercial threshold and restore with enforcement disabled → no commercial cap, counts remain distinct | Effective flag assertion, statuses and total/active counts | W / F cards and account | Commercial/correctness blocker / OFF |
| ST-03b | Synthetic owner; safe current session | Navigate dashboard and direct retention route; GET retention selections → entry hidden, GET succeeds, no editable controls | UI state, HTTP status and server permission | S business-data reads; possible session persistence / F | Commercial/correctness blocker / OFF |
| ST-03c | Synthetic owner with an eligible owned card; authoritative saved-state baseline (empty if none) | With enforcement off, submit a valid replacement whose desired pairs differ from the baseline → 403 retention_selection_unavailable; GET shows exact same persisted pairs | Before/after canonical pairs and error code | W attempt/session / F | Permission or integrity blocker / OFF |
| ST-04a | Published card and draft owned by A | Archive both including last active test card; repeat archive; restore draft → timestamp stable, draft remains unpublished, private inventory retained | Resource fields, filter counts and evidence of no deletion | W / F | Card correctness blocker / OFF |
| ST-04b | A has one active and one archived fixture | Choose outgoing explicitly and dispatch one atomic swap; repeat unchanged payload → exchange succeeds once, retry returns state conflict | Request count, both resources, stable total/active and publication state | W / F | Transaction blocker / OFF |
| ST-04c | Authorized set >15 synthetic cards, some archived | Inspect All/Active/Archived and follow filtered second page; send invalid archive_state → stable ordering per page, filtered totals and links, invalid 422 | Sanitized counts, query, status and page IDs limited to fixture labels | S business-data reads; possible session persistence / F | Dashboard correctness blocker / OFF |
| ST-04d | Previously published archived fixture and separate archived draft | Restore each directly using DELETE on its archive subresource → 200, published intent unchanged and public 200 for published fixture; draft remains unpublished and public 404 | Both card resources, GET statuses, counts and cache headers | W / F | Restore or exposure blocker / OFF |
| ST-05a | Archived A card with owned synthetic linked asset and test analytics | Open editor/private preview and owner analytics; edit benign field; try the same from B → A retains access, B denied, data preserved | Statuses, private no-store and before/after fixture state | W edit/session / F | Security/data blocker / OFF |
| ST-06a | Published A fixture and asset; authorized archive/restore writes | Probe profile and asset with GET/HEAD, and QR image/destination, vCard and OG with GET before archive, after archive and after restore → 200/404/200 | Statuses, headers and sanitized absence of private content | W / F | Public exposure blocker / OFF |
| ST-06b | Authorized synthetic analytics ingestion | Send valid public view to published fixture then archive and repeat → 204 initially, 404 after archive, no new event after archive | HTTP and scoped count delta | W / F synthetic event/card | Public exposure or integrity blocker / OFF |
| ST-06c | Existing enabled QR destination only; synthetic token or previously authorized fixture; signing disabled | Resolve before and after archive or authorized slug reassignment → current identity only; absent/invalid target unavailable; do not issue passes | Redacted statuses and identity assertion, never record token | W only if archive/reassign fixture / F | Public identity blocker; N/A if no approved existing path / OFF |
| ST-06d | Separate disposable published cards reserved for unpublish and permanent delete | Unpublish first via authorized card update; permanently delete second via card DELETE, not archive DELETE → public GET/HEAD 404 for each, card deletion only for second; related public resources unavailable | Mutation results, public status and absence of profile metadata | W / F surviving synthetic resources | Exposure/integrity blocker / OFF |
| ST-06e | Reuse ST-06a test fixture and ST-06b event evidence | Use GET/HEAD only on routes with both contracts (public profile and public assets, including Next profile); GET generated QR, vCard and OG; verify normal QR destination independently → status/header expectations in public cache table, do not require HEAD parity on GET handlers | Per-route method, status, cache headers, body/metadata absence for unavailable GETs; reuse ST-06b event evidence | R for sessionless probes; S if stateful API reads / none beyond F | Public availability or cache blocker / OFF |
| ST-07a | Desktop/mobile, synthetic owner with dirty profile and appearance | Archive from another tab, resume editor, check hidden public actions and intact drafts; exercise same-owner recovery and different-owner switch | Screens/action trace without PII; draft preserved only for same owner | W archive and sessions / F | Session/correctness blocker / OFF |
| ST-07b | Two fixtures and controlled browser interruption authorized | Cancel archive/restore/swap; make one confirmed operation with interrupted readback → no replay; authoritative refetch before next action | Request count and resulting server state | W / F | Write-safety blocker / OFF |
| ST-08a | Approved origin observation path and edge test fixture | Compare normal GET/HEAD and RSC navigation at edge/origin across ST-06a, including negative-cache recovery without cache-buster-only evidence → no shared stale HIT or cross-user representation | Status, Cache-Control, Age, CF-Cache-Status when present, timestamps and route class | R for sessionless probes; S if stateful API reads / none beyond F | Edge exposure blocker / OFF |
| ST-08b | Same fixture and approved edge access | Repeat edge/origin checks for asset, QR, vCard and OG → unavailable state not cached, restored content live | Paired sanitized headers/results; absence of header alone not proof | R for sessionless probes; S if stateful API reads / none beyond F | Edge exposure blocker / OFF |
| ST-09a | Authorized operator readback; no fixture | Verify enforcement off, Checkout unavailable, Wallet provider disabled, no mail/queue side effects beyond approved expectation; production revisions unchanged | Sanitized attestations and isolated operational evidence | R / none | Commercial or isolation blocker / OFF |
| ST-10a | Run-scoped fixture inventory and explicit cleanup authorization | Delete only named synthetic cards/assets/accounts/events by approved mechanism; recheck references and intended counts → no orphan or unwanted delta | Counts, sanitized identifiers, cleanup exit results | W / this is cleanup | Integrity blocker / OFF |
| ST-10b | Cleanup complete; no fixture | Recheck revisions, health, flags, ledger and unrelated data-integrity aggregates as permitted → unchanged baseline except approved deployment/activity | Final signed-off evidence bundle | R / none | Release blocker / OFF |
| ST-10c | Approved staging-only aggregate snapshot, isolated verification role | Compare approved pre/post entitlement, retention and archive invariants excluding named synthetic writes → no unexpected changes affecting existing accounts | Sanitized counts/invariant results and accounted fixture deltas, no customer records | R / none beyond F | Data-integrity blocker / OFF |

### Phase 07 card branding preference

The Phase 07 migration adds a non-null boolean to cards, defaulting to false
for both existing and new cards. Apply it before serving Phase 07 writes.
Rolling the migration back drops the saved preferences, so prefer rolling back
the application while leaving the additive column in place. The Phase 06 staging
backup and retention obligations still apply.

The owner card API exposes the saved `remove_promotional_branding` boolean and
the current `can_remove_promotional_branding` boolean. Owner PATCH accepts only
a JSON boolean for the preference; omitting it preserves the stored value.
Only the effective `show_promotional_branding` boolean is exposed publicly.
Enforcement disabled always means branded public cards. No environment flag
change is required for this migration.
