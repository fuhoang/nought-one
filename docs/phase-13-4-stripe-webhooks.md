# Phase 13.4 — Stripe test webhooks and reconciliation

## Trust boundary

`POST /api/v1/billing/stripe/webhook` is a server-to-server endpoint, not a Checkout callback. It is registered and executable only in Laravel's `local` or `testing` environment with `BILLING_STRIPE_TEST_WEBHOOKS_ENABLED=true` and `BILLING_STRIPE_MODE=test`. It is off by default. It does not authenticate a browser session, trust metadata or a local user ID supplied by Stripe, or use a Stripe API key. It makes no network requests. The route excludes Sanctum’s stateful browser middleware and has its own IP throttle (120 requests/minute); there is no global CSRF bypass.

Use a dedicated `BILLING_STRIPE_TEST_WEBHOOK_SECRET` and `BILLING_STRIPE_TEST_ACCOUNT_ID`, separate from live and fixture configuration. The `whsec_` format does not encode Stripe mode: the operator must provision a test endpoint signing secret. The verifier rejects equality with the configured live or fixture secret/account and requires signed test-mode flags on both event and object. Never give the local process a real live secret. Direct-account events may omit `account`; the configured account bound to the verification key supplies the context. An explicit account must match. Organization context and forwarding on behalf of other accounts are unsupported.

The HTTP capture path keeps this exact route’s body opaque. The controller reads at most 256 KiB plus one byte; the signature header is capped at 4 KiB. HMAC-SHA256 covers the exact timestamp text, a dot, and the unmodified body. Exactly one timestamp within ±300 seconds is required. Any well-formed matching `v1` signature is accepted using constant-time comparisons (including Stripe’s multiple signatures during key rotation); other schemes cannot authenticate a request. JSON is decoded only after the signature matches. Responses have no body and are not cacheable. Do not add request-body or signature capture in external proxies, tracing or debugging tools.

## Acacia adapter and evidence

The endpoint accepts `2025-02-24.acacia`, the version pinned by the test gateway. Schema references: Stripe’s version-pinned [SDK version declaration](https://github.com/stripe/stripe-node/blob/v17.7.0/src/apiVersion.ts), [Invoice](https://github.com/stripe/stripe-node/blob/v17.7.0/types/Invoices.d.ts), [InvoiceLineItem](https://github.com/stripe/stripe-node/blob/v17.7.0/types/InvoiceLineItems.d.ts), and [Subscription](https://github.com/stripe/stripe-node/blob/v17.7.0/types/Subscriptions.d.ts). Live delivery behavior has not been verified. Signed Phase 11 synthetic fixtures use a different envelope/version and retain their separate testing-only route, verifier and ledger. A synthetic billing Customer never becomes a webhook-owned Customer.

| Stripe event | Permitted billing changes |
| --- | --- |
| `customer.subscription.created` | Record lifecycle for a known subscription; no paid coverage. Unknown subscriptions remain pending. |
| `customer.subscription.updated` | Record a newer status or cancellation schedule for the same approved Price; no paid coverage. |
| `customer.subscription.deleted` | Record terminal cancellation; keep existing verified paid periods. |
| `invoice.paid`, `invoice.payment_succeeded` | Record a fully paid invoice and its approved line period; project eligible coverage. May provision billing ownership on first sufficiently evidenced payment. |
| `invoice.payment_failed` | Record an unpaid invoice for a known subscription. A failed cycle contiguous with verified paid coverage feeds the existing seven-day grace calculation. A first failure or unrelated failure does not create grace or coverage. |
| `checkout.session.completed` and all other types | Reject without processing. Session completion, redirects, and subscription status are not settlement evidence. |

Supported payments are automatically collected subscription creation or cycle invoices with a single complete, non-prorated subscription line and quantity one. The invoice and line must name the same subscription. The recurring licensed Price ID, currency, amount and monthly/yearly cadence must match the test catalogue (`BILLING_STRIPE_TEST_CURRENCY`, `BILLING_STRIPE_TEST_{MONTH,YEAR}_{PRICE,AMOUNT}`). The adapter requires full positive settlement, a paid status, zero outstanding balance, charge and PaymentIntent references, and no out-of-band payment. Coverage comes from the line’s validated period, not the event timestamp, Checkout session, or invoice-level reporting window. The intentionally narrow cadence window allows calendar variation; it is not a calendar billing engine.

Mixed, paginated, prorated, metered, free, discounted or taxed invoices that do not match this exact total, payment by credits without charge evidence, manual settlement, Price changes, refunds, disputes, and newer API invoice structures are unsupported. No access is clawed back by cancellation or failure. Commercial enforcement, cards, and notification delivery are untouched.

## Ownership, processing and replay

A server-written Phase 13.2 Checkout mapping identifies the owner only; it proves neither a subscription nor payment. Before provisioning, there must be both a persisted Checkout session reservation for that Price and independent signed paid invoice evidence. The persisted session is a local provisioning prerequisite, not proof that it settled or that Stripe tied the invoice to that session. The trusted account and Customer, unique subscription ID and approved Price must all agree. Existing webhook-owned subscriptions must retain their Customer and Price; conflicting legacy records or subscriptions owned by someone else are rejected. Checkout and Portal keep their existing conflict checks against billing records, so they fail closed once a billing mapping exists.

The additive PostgreSQL migration marks webhook-owned Customers and introduces a separate inbox keyed by trusted account and event ID. The inbox stores a SHA-256 fingerprint of the original bytes and only normalized billing facts, never raw JSON, credentials, signatures or metadata. It commits a pending receipt before attempting billing writes. An identical redelivery is idempotent; different bytes under the same accepted event ID conflict. This deliberately treats serialization changes as conflicts. If provider verification shows that Stripe can reserialize retries, this policy needs an explicit review.

Processing locks the user first, then rechecks the Checkout mapping and locks the receipt before updating billing state. Customer/subscription/invoice uniqueness constraints protect races between owners; Phase 11 period recording and entitlement projection remain transactional with the receipt outcome. Same-invoice duplicates do not extend coverage twice. Older subscription lifecycle events become stale; equal-timestamp contradictory snapshots and transitions out of terminal states are rejected. Paid evidence can arrive out of order independently of lifecycle snapshots. Unknown mappings and incomplete local provisioning remain pending rather than reporting success.

Run `php artisan billing:replay-test-webhook evt_EXAMPLE --no-interaction` on a trusted local/test console to retry a previously verified receipt by ID. Replay cannot import new evidence; it rechecks test endpoint configuration, current catalogue terms, and ownership. There is no scheduled retry worker. A database failure rolls back processing and leaves an already written receipt pending; if receipt insertion itself fails, Stripe must retry. For inspection, query inbox outcomes in the isolated database; do not modify receipts or ownership by hand. Rollback of an unused migration is supported. After receipts or test-owned billing records exist, disable the feature and keep the additive schema; the rollback guard preserves receipts and prevents silently reclassifying webhook-owned records as fixtures.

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
- Capture and compare actual sandbox creation, monthly/yearly paid invoices, failures, and scheduled/immediate cancellation. Check Price, line pagination, period boundaries, charge/PaymentIntent, and settlement fields.
- Exercise provider retries, duplicate invoice aliases, reverse delivery order, missing provisioning, and replay after an interruption, without granting duplicate access.
- Verify staging/production remain unavailable, secret redaction in infrastructure, no outbound requests from webhook handling, and no card mutation, notification or enforcement side effects.
