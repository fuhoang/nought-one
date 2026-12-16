# Phase 13.4 — Stripe test webhooks and reconciliation

## Trust boundary

`POST /api/v1/billing/stripe/webhook` is a server-to-server endpoint, not a Checkout callback. It is registered and executable only in Laravel's `local` or `testing` environment with `BILLING_STRIPE_TEST_WEBHOOKS_ENABLED=true` and `BILLING_STRIPE_MODE=test`. It is off by default. It does not authenticate a browser session, trust metadata or a local user ID supplied by Stripe, or use a Stripe API key. It makes no network requests. The route excludes Sanctum’s stateful browser middleware and has its own IP throttle (120 requests/minute); there is no global CSRF bypass.

Use a dedicated `BILLING_STRIPE_TEST_WEBHOOK_SECRET` and `BILLING_STRIPE_TEST_ACCOUNT_ID`, separate from live and fixture configuration. The `whsec_` format does not encode Stripe mode: the operator must provision a test endpoint signing secret. The verifier rejects equality with the configured live or fixture secret/account and requires signed test-mode flags on both event and object. Never give the local process a real live secret. Direct-account events may omit `account`; the configured account bound to the verification key supplies the context. An explicit account must match. Organization context and forwarding on behalf of other accounts are unsupported.

The HTTP capture path keeps this exact route’s body opaque. The controller reads at most 256 KiB plus one byte; the signature header is capped at 4 KiB. HMAC-SHA256 covers the exact timestamp text, a dot, and the unmodified body. Exactly one timestamp within ±300 seconds is required. Any well-formed matching `v1` signature is accepted using constant-time comparisons (including Stripe’s multiple signatures during key rotation); other schemes cannot authenticate a request. JSON is decoded only after the signature matches. Responses have no body and are not cacheable. Do not add request-body or signature capture in external proxies, tracing or debugging tools.

## Acacia adapter and evidence

The endpoint accepts `2025-02-24.acacia`, the version pinned by the test gateway. Schema references: Stripe’s version-pinned [SDK version declaration](https://github.com/stripe/stripe-node/blob/v17.7.0/src/apiVersion.ts), [Checkout Session](https://github.com/stripe/stripe-node/blob/v17.7.0/types/Checkout/Sessions.d.ts), [Invoice](https://github.com/stripe/stripe-node/blob/v17.7.0/types/Invoices.d.ts), [InvoiceLineItem](https://github.com/stripe/stripe-node/blob/v17.7.0/types/InvoiceLineItems.d.ts), and [Subscription](https://github.com/stripe/stripe-node/blob/v17.7.0/types/Subscriptions.d.ts). Live delivery behavior has not been verified. Signed Phase 11 synthetic fixtures use a different envelope/version and retain their separate testing-only route, verifier and ledger. A synthetic billing Customer never becomes a webhook-owned Customer.

| Stripe event | Permitted billing changes |
| --- | --- |
| `customer.subscription.created` | Record lifecycle for a known subscription; no paid coverage. Unknown subscriptions remain pending. |
| `customer.subscription.updated` | Record a newer status or cancellation schedule for the same approved Price; no paid coverage. |
| `customer.subscription.deleted` | Record terminal cancellation; keep existing verified paid periods. |
| `invoice.paid`, `invoice.payment_succeeded` | Record a fully paid invoice and its approved line period; project eligible coverage. May provision billing ownership on first sufficiently evidenced payment. |
| `invoice.payment_failed` | Record an unpaid invoice for a known subscription. A failed cycle contiguous with verified paid coverage feeds the existing seven-day grace calculation. A first failure or unrelated failure does not create grace or coverage. |
| `checkout.session.completed` | Record Checkout Session-to-subscription identity for an exact local reservation match. Never create a billing subscription, record a paid period or project entitlements. |
| All other types | Reject without processing. Redirects, Session completion, and subscription status are not settlement evidence. |

Supported payments are automatically collected subscription creation or cycle invoices with a single complete, non-prorated subscription line and quantity one. The invoice and line must name the same subscription. The recurring licensed Price ID, currency, amount and monthly/yearly cadence must match the test catalogue (`BILLING_STRIPE_TEST_CURRENCY`, `BILLING_STRIPE_TEST_{MONTH,YEAR}_{PRICE,AMOUNT}`). The adapter requires full positive settlement, a paid status, zero outstanding balance, charge and PaymentIntent references, and no out-of-band payment. Coverage comes from the line’s validated period, not the event timestamp, Checkout session, or invoice-level reporting window. The intentionally narrow cadence window allows calendar variation; it is not a calendar billing engine.

Mixed, paginated, prorated, metered, free, discounted or taxed invoices that do not match this exact total, payment by credits without charge evidence, manual settlement, Price changes, refunds, disputes, and newer API invoice structures are unsupported. No access is clawed back by cancellation or failure. Commercial enforcement, cards, and notification delivery are untouched.

## Ownership, processing and replay

A server-written Phase 13.2 Checkout reservation identifies an owner and a requested Price. A Customer can have more than one subscription for the same Price; the presence of a reserved Session ID does not show which subscription it created. Never bind an invoice's subscription using Customer and Price alone.

Identity comes from a signed test-mode `checkout.session.completed` snapshot, with object `checkout.session`, `status=complete`, `mode=subscription`, a `cs_test_…` Session ID, an unexpanded `cus_…` Customer and `sub_…` subscription, and `client_reference_id` matching the server-written Checkout attempt UUID. The trusted endpoint account, Customer and Session ID must match the same local reservation. The server approved and supplied the reservation's Price when it created that Session. If the signed snapshot includes line items, it must contain one complete quantity-one line matching that Price and the current test catalogue. An incomplete, ambiguous, differently priced or unsupported expanded identity fails closed. Session `payment_status`, redirect parameters, client state and metadata do not authorize billing.

The F1 migration adds `stripe_test_checkout_associations`, with a foreign key to the local user, independently unique Session, subscription and attempt IDs, and the matched Stripe account, Customer and Price. Global identifier uniqueness mirrors the existing Checkout and billing constraints; account and Customer context must still match each use of the association. The relation is written with the completion receipt's applied outcome in a single transaction. Contradictory attempts, ownership, Session or subscription IDs return `409` without changing the existing association. There is no backfill from historical invoices or reservations. Existing paid periods are preserved, but new webhook processing for a previously provisioned subscription needs verified association evidence. Legacy fixture mappings are not adopted. Checkout and Portal retain their existing conflict checks against billing records.

The original Phase 13.4 migration marks webhook-owned Customers and introduces a separate inbox keyed by trusted account and event ID. The inbox stores a SHA-256 fingerprint of the original bytes and only normalized facts, never raw JSON, credentials, signatures or metadata. It commits a pending receipt before attempting association or billing writes. An identical redelivery is idempotent; different bytes under the same accepted event ID conflict. This deliberately treats serialization changes as conflicts.

Processing locks the user first, rechecks and locks the Checkout mapping, then locks the receipt. The same lock order serializes concurrent completions, invoices and replays; no external I/O occurs inside these transactions. If completion arrives first, it establishes identity only. If an independently verified paid invoice arrives first, it receives `503` and stays pending. Once completion has established the association, a signed redelivery or an operator replay can apply the invoice exactly once. An invoice for a different or never-associated subscription stays pending; no fallback uses Customer and Price alone. An independently verified invoice must match the association's Stripe account, owner, Customer, subscription and approved Price before it can write a period. The invoice may be first settlement or a later supported cycle; no invoice is inferred from the Checkout snapshot. Same-invoice duplicates do not extend coverage twice. Older subscription lifecycle events become stale; equal-timestamp contradictory snapshots and transitions out of terminal states are rejected.

Run `php artisan billing:replay-test-webhook evt_EXAMPLE --no-interaction` on a trusted local/test console to retry a previously verified receipt by ID. If the completion itself is pending, replay it after the exact reservation has stored its Session ID, then replay the invoice. Do not import new evidence or edit ownership or receipt rows manually. Replay rechecks test endpoint configuration, applicable catalogue terms and ownership. There is no automatic inbox scan or retry worker. A database failure rolls back processing and leaves an already written receipt pending; if receipt insertion itself fails, Stripe must retry. An unused association migration can roll back; once an association exists, rollback is refused to preserve evidence. Disable the webhook gate before rolling application code back to a version that did not enforce this association.

| HTTP status | Meaning |
| --- | --- |
| `204` | Applied, already applied, or stale lifecycle snapshot recorded. |
| `400`, `413`, `415` | Invalid signature, limits exceeded, or non-JSON content type. |
| `404` | Endpoint unavailable. |
| `409` | Conflicting event, ownership, invoice or lifecycle chronology. Investigate; retrying unchanged evidence won't resolve the conflict. |
| `422` | Unsupported or invalid signed evidence; no billing writes. |
| `429` | Throttled; back off. |
| `503` | Missing/invalid endpoint configuration, pending reconciliation, or database failure; retry after correcting the cause. |

## Local verification and next phases

Run against isolated PostgreSQL `nought_one_test`: `php vendor/bin/phpunit tests/Feature/Billing/StripeTestWebhookTest.php`, then `php vendor/bin/phpunit tests/Feature/Billing` and `php vendor/bin/phpunit`. Tests configure fictional secrets and sign mock Acacia payloads locally. No Stripe setup is needed.

Phase 13.5 should consume only these verified periods and existing entitlement rules. Pending and conflicted receipts are not entitlement evidence. This phase does not define customer-facing activation, dunning, notifications, plan changes, or a production cutover.

Phase 13.6 real-provider verification checklist (deferred; separate authorization required):

- Verify real sandbox direct-account context, Acacia endpoint version, signing timestamp, secret rotation, and provider retry body stability.
- Capture actual `checkout.session.completed` snapshots and confirm Session, attempt reference, Customer and subscription IDs; verify expansion behavior and that the exact persisted Session is available before or recoverable by replay. Confirm the reservation Price matches any supplied line items.
- Capture and compare actual sandbox creation, monthly/yearly paid invoices, failures, and scheduled/immediate cancellation. Check Price, line pagination, period boundaries, charge/PaymentIntent, and settlement fields.
- Exercise provider retries, duplicate invoice aliases, reverse delivery order, missing provisioning, and replay after an interruption, without granting duplicate access.
- Verify staging/production remain unavailable, secret redaction in infrastructure, no outbound requests from webhook handling, and no card mutation, notification or enforcement side effects.
