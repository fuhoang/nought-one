# Phase 13.2 — Stripe sandbox Checkout

The local/test-only `POST /api/v1/billing/checkout` route requires a current
Sanctum browser session and accepts only a JSON object with `plan_id: "pro"`
and `interval: "month"` or `"year"`. It is throttled to ten requests per
minute and returns the hosted Checkout URL, test Session ID and expiry with
`Cache-Control: no-store`. Clients cannot supply account, Customer, Price,
quantity, currency or redirect information. Both return URLs are fixed to
`http://localhost:3000/`; neither is a payment callback.

## Local setup

Add these settings to the API's **local** environment only. Use a dedicated
Stripe sandbox and two active, licensed, per-unit recurring Prices with a
one-month and one-year interval respectively. Amounts must match Stripe in
minor units. Never use live credentials. The test webhook secret must differ
from any live secret; no webhook receiver is enabled by this configuration.

| Setting | Local value |
| --- | --- |
| APP_ENV | local |
| BILLING_STRIPE_TEST_CHECKOUT_ENABLED | true |
| BILLING_STRIPE_MODE | test |
| BILLING_STRIPE_TEST_ACCOUNT_ID | Sandbox account ID |
| BILLING_STRIPE_TEST_SECRET_KEY | Sandbox secret beginning with sk_test_ |
| BILLING_STRIPE_TEST_WEBHOOK_SECRET | Separate test signing secret for catalogue validation |
| BILLING_STRIPE_TEST_CURRENCY | GBP, EUR or USD |
| BILLING_STRIPE_TEST_MONTH_PRICE / BILLING_STRIPE_TEST_YEAR_PRICE | Approved sandbox Price IDs |
| BILLING_STRIPE_TEST_MONTH_AMOUNT / BILLING_STRIPE_TEST_YEAR_AMOUNT | Approved positive minor-unit integers |

Run local migrations and clear the local config and route caches after changing
the feature flag. Use the normal local SPA session and CSRF flow. Disable the
flag and clear caches again when finished. No deployed environment changes
are required. Public plans always report `billing_available: false`.

## Persistence and state

The reversible `create_test_checkouts_table` migration adds one sandbox slot
per user. It stores the Stripe account, a unique Customer mapping, a unique
attempt UUID, approved Price, absolute expiry and unique Session ID. It does
not change Phase 11 tables. Any existing Phase 11 Customer record still
blocks Checkout, because its mode is ambiguous. The sandbox slot is not an
entitlement input. A different configured Stripe account cannot reuse a slot.

- **Pending:** the UUID and expiry are reserved before either Stripe POST.
  An absent identifier means the outcome is unknown, not that creation failed.
- **Open:** the Session ID is stored and Stripe confirms that the Session is
  open and unexpired. A repeat for the same Price returns that Session.
- **Complete:** Stripe reports completion and the slot blocks new Checkout.
  Completion is not settlement and never enables Pro.
- **Expired:** only a retrieved Stripe Session explicitly marked expired can
  be replaced. The new UUID and Price replace the slot atomically, preserving
  the Customer. A local timestamp alone is not proof of expiry.
- **Failure/uncertain:** transport errors, rejected or malformed responses and
  persistence errors never create a new attempt. An unresolved attempt stops
  automatic POSTs after one hour. It remains blocked for reconciliation.

## Idempotency and recovery

A short PostgreSQL transaction locks the user row only to reserve the slot.
No Stripe calls occur in that transaction. Concurrent requests share the UUID,
Customer key and Session key for the same selection; a competing selection
cannot create a second active Session. Customer and Session identifiers can
only fill an empty column on the same attempt and are globally unique in the
sandbox table. Expired-session replacement also compares the attempt UUID.

The Stripe REST client uses the pinned 2025-02-24.acacia API, an HTTPS Stripe
origin, no redirects, and bounded timeouts. The test key is checked before any
network call, the Stripe account is verified, and Price metadata is checked
before creation. Customer metadata and Session references bind responses to
the reservation. Provider error bodies are neither returned nor logged by the
gateway. CI fakes HTTP and needs no sandbox credentials.

The absolute Session expiry is two hours after reservation. Both POST payloads
and keys are stable across retries. The one-hour replay window stays inside
Stripe's documented minimum 24-hour idempotency-key retention and leaves
more than the minimum 30 minutes for a new Session's explicit expiry.
A provider success followed by a failed database write can therefore be
replayed without creating a second object. Stripe may reject an in-flight
duplicate; retry the same selection within the replay window.

After the replay window, inspect the sandbox Dashboard for the reservation
UUID (Customer metadata and Session client reference), verify account, mode,
Customer and Price, and reconcile the identifiers through a reviewed database
repair. Never delete or recycle unresolved slots just to retry: an unrecorded
Session may already have completed. There is no automatic operator repair
or administrative endpoint in this phase. Avoid rolling back this migration
against a sandbox with outstanding objects before recording and reconciling
those objects; rollback cannot undo remote creation.

## Deferred work

Phase 13.3 can integrate the browser UX and pending/cancelled states without
treating a redirect as confirmation. Phase 13.4 must verify Stripe webhook
signatures and trusted payment/subscription evidence, reconcile identifiers
and handle delayed settlement and lifecycle events before any entitlement
projection. This implementation never writes paid coverage, changes cards or
retention, dispatches confirmation email, or activates commercial enforcement.

Stripe reference: [idempotent requests](https://docs.stripe.com/api/idempotent_requests),
[Checkout Session creation](https://docs.stripe.com/api/checkout/sessions/create),
[Checkout Session retrieval](https://docs.stripe.com/api/checkout/sessions/retrieve).
