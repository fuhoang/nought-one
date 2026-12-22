# Phase 13.3 — Customer Portal

## API and configuration

POST /api/v1/billing/portal from the stateful first-party client with the current
web session, normal Sanctum CSRF header and Accept: application/json. Send no
query or body (empty JSON object or array also accepted). Limit: 10/minute.
200 returns only `{"url":"https://billing.stripe.com/p/session/test_…"}`.
Navigate directly; treat the short-lived URL as a bearer credential. Never
cache, log, persist or send it to analytics. Responses use no-store.

BILLING_STRIPE_TEST_PORTAL_ENABLED defaults to false. Registration and execution
require local or testing. Require BILLING_STRIPE_MODE=test, BILLING_STRIPE_TEST_ACCOUNT_ID
(acct_), BILLING_STRIPE_TEST_SECRET_KEY (sk_test_, distinct from the live slot)
and BILLING_STRIPE_TEST_PORTAL_CONFIGURATION_ID (bpc_). Pin only an explicitly
reviewed test configuration; never fall back to Stripe defaults. Review again
after changes because a configuration ID does not freeze its settings.
No Checkout switch, prices or webhook secret are needed for this operation.
Public billing_available remains false. Do not enable on Railway.

## Trust boundary and threat model

The controller rejects bearer-only access, stale sessions and client overrides.
The authenticated user's unique `test_checkouts` slot anchors ownership. Portal
also requires a webhook-owned `billing_customers` row for the same user, Stripe
account and Customer, an exact signed Checkout association (including attempt,
Session and Price), the linked subscription, and a verified paid period. Missing,
unresolved or conflicting evidence fails closed, as do suspension and revocation.
Legacy mappings are not accepted, merged or backfilled. A reservation alone is
not payment evidence; Checkout completion only associates identities and does
not grant Pro. Stripe-backed entitlement activation requires verified paid-period
evidence.

Through the shared pinned-version gateway, verify GET /account, then retrieve
the exact Customer using the same test credential. Require a non-deleted test
Customer with matching nought_account and UUID nought_reservation metadata.
Checkout rotates attempt IDs on expiry without replacing Customer metadata;
the original reservation is not the current ownership key. Recheck account
version, restrictions, mapping and configuration between calls and again after
the provider POST, before releasing the URL. If ownership changed while the POST
was in flight, return a conflict without the URL. No locks span HTTP; Stripe may
have created a session even when the application withholds its URL.

POST /billing_portal/sessions with that Customer, approved configuration and
fixed http://localhost:3000/ return URL. Verify billing_portal.session type,
bps_ ID, strict false livemode and all three echoed fields. Accept only HTTPS
billing.stripe.com with the exact /p/session/test_ token path; no userinfo,
port, query, escapes, fragments or custom domains. Provider redirects are off.

## Failure and retry

404 disabled, 401 unauthenticated/stale, 419 invalid CSRF, 422 unexpected input,
409 restricted or unresolved account, 429 throttled, 503 invalid configuration
or provider failure. Do not expose provider diagnostics. Connect timeout 3s,
request timeout 8s per call. No automatic retry, Checkout idempotency key,
local Session record or reuse. A timeout can leave an unused Session at Stripe;
a deliberate new request re-verifies ownership and creates a new link. It
does not invalidate earlier links. Do not mark billing failed.

**A Portal return is not evidence of payment, cancellation or renewal.**
The Portal route does not write payment, cancellation, renewal, or entitlement
state. Phase 13.4 projects changes from authenticated, mode-scoped provider
events with explicit ownership and replay-safe reconciliation. Phase 13.5 owns
the dashboard UI and does not present historical pending evidence as current.
Production billing and commercial enforcement remain disabled. Real Stripe
subscription and invoice lifecycle verification is a separate prelaunch gate.

## Verification

Run vendor/bin/phpunit tests/Feature/Billing from apps/api. HTTP fakes cover
ownership, stale sessions, disabled environments, invalid credentials, malformed
objects, redirect injection, timeouts, repeated requests and unchanged local
state. They cannot verify real Stripe formats or Dashboard feature settings.

Phase 13.6 checklist (not executed):

- Review the isolated test account, key, pinned API version and bpc_ settings;
  verify only approved capabilities and return destinations are available.
- Confirm actual Customer metadata, Session fields and URL grammar against the
  strict validators; investigate mismatches rather than broadening trust.
- Check expiry, explicit retry, throttling, browser return and log redaction.
- Confirm no redirect-driven access changes and independently verify reconciliation.
