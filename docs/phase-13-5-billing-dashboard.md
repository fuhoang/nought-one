# Phase 13.5 — Billing Dashboard

## Architecture

The dashboard's **Billing** tab opens `/dashboard/billing`. It uses the same browser session check and API client as the cards dashboard. It never renders private records into the static page shell. The browser validates the overview response before showing it, cancels in-flight reads when its session context is discarded, and returns expired sessions to sign-in. A failed request or malformed response shows a retryable error instead of a Free or unpaid fallback.

`GET /api/v1/me/billing` assembles three independent sources:

- **Access:** the current user's entitlement, resolved at one UTC instant using `Entitlements::effectivePlan`. The commercial-enforcement flag is reported, not changed. A Pro entitlement can exist without a Stripe payment; an expired, suspended, or revoked entitlement can be Free even when a historical paid period is available.
- **Billing evidence:** Phase 13.4 webhook-owned billing Customers, their reconciled subscription and paid invoice periods, and narrowly matched normalized receipts. Test-only Phase 11 synthetic fixtures are not presented as Stripe payments. The overview does not read the entitlement's `paid_through_at` as payment evidence.
- **Offers and management:** the existing public subscription catalogue and a separate local readiness check for the existing test Portal.

## API contract

The route uses `auth:sanctum` and `EnsureCurrentSession`. No user, account, Customer, subscription, or invoice selector is accepted; adding query parameters does not change the scope. Unauthenticated or stale sessions receive `401`. Responses use `Cache-Control: private, no-store` (header directive order is immaterial).

| Field inside `data` | Meaning |
| --- | --- |
| `effective_plan` | `free` or `pro` from the access resolver. |
| `enforcement_enabled` | Whether plan limits are being enforced; the dashboard never enables them. |
| `subscription` | `null` when a unique webhook-owned subscription cannot be established; otherwise contains the fields below. This schema only represents Stripe **test** billing. |
| `subscription.status` | `active`, `past_due`, `canceled`, `unpaid`, `incomplete`, `incomplete_expired`, `trialing`, `paused`, or `null` if no usable reconciled lifecycle snapshot is stored. An invoice does not supply a lifecycle status. |
| `subscription.cancel_at_period_end` | Boolean derived from a known nonterminal lifecycle snapshot. It carries no exact cancellation date. |
| `subscription.paid_period_starts_at`, `subscription.paid_through_at` | UTC ISO 8601 start and exclusive end of the latest verified invoice period, ordered by end date. Both are null if no such period exists. These fields describe that period, not every historical or future period, and do not imply uninterrupted access. |
| `subscription.interval` | `month` or `year` when matching applied invoice evidence verifies one interval for that exact paid invoice, otherwise `null`. No inference from elapsed days or today's Price configuration. |
| `subscription.renewal_payment_failed` | A failed, not-yet-settled renewal invoice begins at the displayed paid period's end. This does not change the reconciled lifecycle status or erase the previous period. |
| `subscription.grace_until_at` | UTC ISO 8601 or `null`. Exposed only during the resolver's active seven-day grace period when the entitlement and verified billing boundary match and a failed renewal supports it. Grace is access, not paid time. |
| `reconciliation` | `none`, `pending` for narrowly scoped unsettled evidence, or `unavailable` when there is more than one candidate subscription. |
| `management.portal_available` | Local prerequisites pass for the current **browser** session and the existing test-only Portal route; no guarantee that Stripe will return a session. |
| `catalogue` | The same shape as `GET /api/v1/billing/plans`: `billing_available` and three options (Free, Pro monthly, Pro yearly), with nullable prices and catalogue allowances. |

Dates are displayed in UTC. **Paid through** is never presented as a renewal date: there is no independently established next charge schedule. An end-of-period cancellation flag does not make the paid-through timestamp a verified cancellation date either.

## State-to-UI mapping

| Evidence/state | Billing Dashboard |
| --- | --- |
| Free, no verified records | **Current plan: Free**; **No verified Stripe subscription**. |
| Pro from entitlements, no verified records | **Current plan: Pro**; **No verified Stripe subscription**; no paid period or payment claim. |
| Only a Checkout reservation or a completed Checkout identity | No lifecycle or payment claim. |
| Pending paid invoice tied to an exact signed association | **Payment confirmation is pending**. A prior verified paid period, if any, remains visible. A receipt alone never supplies a paid period. |
| One verified paid period, no lifecycle snapshot | Show **Paid period start** and **Paid through**; **Subscription status not yet verified**. |
| Verified active, past due, unpaid, incomplete, trialing, or paused lifecycle | Show that lifecycle status; show payment evidence independently, or **No verified Stripe payment** when absent. |
| Failed renewal | Show the failure separately, keep any verified paid period, and show **Access grace period ends** only while verified access grace applies. |
| Cancellation scheduled | Keep the verified lifecycle and paid period; show **Cancellation scheduled for the end of the subscription period**. |
| Cancelled / incomplete expired | Show the terminal state; do not invent a future cancellation or remove any verified period. |
| Multiple candidate subscriptions | **We couldn’t confirm a single subscription for your account**. No arbitrary subscription, interval, or dates; the independent effective plan still appears. |
| Billing disabled | Still show Free/Pro allowances and all three options. No invented prices or Checkout control; Pro pricing and purchase are unavailable. |
| Portal unavailable | Explain that online management is unavailable; omit the action. |
| Loading, invalid JSON, API outage, or expired session | Announce loading, show an error with retry, or return to sign-in. Never replace missing data with a payment or plan claim. |

## Ownership, security, and operational limits

- The overview resolves the Customer from the authenticated user ID and traverses existing Customer/subscription/invoice keys. No provider or local identifiers, arbitrary receipt facts, account credentials, or secrets are serialized.
- Pending status requires the authenticated user's exact server-side reservation and the signed Checkout association (owner, account, Customer, Price, attempt, and Session). The normalized pending invoice must match that association, and conflicting ownership or an already-recorded invoice suppresses the signal. Earlier, unassociated, rejected or unrelated evidence is not surfaced as payment confirmation.
- The overview is select-only for business data. It makes no provider calls, does not replay receipts, and never changes entitlements, cards, invoices, subscriptions, or notifications. Session validation/storage retains its existing middleware behavior. There are no migrations or new feature flags. The receipt lookups use the existing provider-account index prefix and narrowly filter normalized facts in PostgreSQL; there is no dedicated JSON lookup index. Reassess receipt-query cost before enabling high-volume intake.
- The dashboard never starts Checkout. Test Portal readiness also requires the existing route, local/testing environment, test configuration, current browser session, and the same owner, account, suspension/revocation and conflict guards as Phase 13.3. A Checkout Customer mapping by itself is not enough, and an existing billing Customer (including a webhook-owned one) is still a conflict under Phase 13.3. An explicit click alone uses the existing CSRF-protected Portal POST and accepts only a validated test Portal URL. The POST still verifies provider account and Customer ownership independently. Flags remain off by default; no live or staging Portal is added.
- No invoice history, renewal schedule, refunds, disputes, plan changes, notification delivery, or live Stripe billing are introduced.

## Verification

From `apps/api`, run Pint, PHP lint, `php artisan route:list --path=api/v1/me/billing -v`, `php vendor/bin/phpunit tests/Feature/Billing/BillingOverviewTest.php`, `php vendor/bin/phpunit tests/Feature/Billing`, and `php vendor/bin/phpunit` against isolated PostgreSQL `nought_one_test`. Coverage includes scope, session expiry, no-store, read-only and notification/provider isolation, missing and ambiguous records, the Portal gates, signed first payment and renewal, failures, grace and cancellation.

From `apps/web`, run `npm run typecheck`, `npm run lint`, `npm run build`, and `npm run test:e2e -- tests/billing-dashboard.spec.ts` via the existing isolated PostgreSQL browser harness. Billing coverage includes real Free/Pro API reads, the response boundary, mock lifecycle/failure states, UTC labels, session expiry, keyboard navigation, accessibility scans and both Chromium viewport projects. Browser fixtures intercept test action responses without contacting Stripe.

## Phase 13.6 dependencies (deferred)

Phase 13.6 needs separately authorized sandbox verification of the existing webhook signature/version and account configuration, Checkout association, actual invoice and lifecycle snapshots, retry/replay and duplicate delivery behavior, and provider-side Portal restrictions. See the [Phase 13.4 checklist](./phase-13-4-stripe-webhooks.md#local-verification-and-next-phases). Real payment schedules, live pricing and live activation require separate evidence and authorization; this dashboard assumes none of them.
