# Phase 12.3 — Account-transition email readiness

This phase renders and plans only. Nothing calls a mail transport, writes a notification ledger, dispatches a job, or changes entitlements, cards, retention selections, or commercial enforcement.

## Audit and reuse

- Laravel auth uses the built-in reset and verification notifications. Their frontend URLs come from trusted application configuration; the new renderer uses the same configured frontend origin and existing dashboard path, plus Laravel's HTML and plain-text Markdown mail rendering. Mail configuration and auth flows are unchanged.
- The API defaults to database queues; PHPUnit uses sync queues and the array mailer. Existing cleanup scheduling and job processing are unchanged. No new command is scheduled.
- The entitlement model already casts transition dates to immutable timestamps. Phase 12.1 inventory is read-only and distinguishes scheduled, active, and expired windows. Phase 12.2 dashboard notice eligibility is separately flagged and is not evidence of approval or application. Existing entitlement and billing tables have no authoritative approval or completion record for this operation.
- API tests use PHPUnit, an isolated PostgreSQL test database, and Laravel mail and queue fakes.

## Local previews

From the API directory in a local environment:

```sh
php artisan accounts:transition-email-preview transition_7_days
php artisan accounts:transition-email-preview transition_applied --html > transition-preview.html
```

Substitute any of the four milestone identifiers. The command prints only the requested body to stdout. It uses fictional fixed dates and IDs, no recipient and no transport. Non-local invocations fail. There is no HTTP endpoint.

## Draft planning contract

The planning flag defaults to false. Enabling it in a local test allows calculation only; it does not approve the proposed policy. The reminder leads are UTC days before the recorded expiry (draft: 30, 7, 1). Each candidate is eligible on the half-open interval from its trigger until the configured candidate window ends (draft: 60 minutes). A reminder cannot trigger before the window opens or before it was approved. There is no catch-up. An applied milestone instead starts at the matching authoritative operation's recorded completion time. Expiry alone never qualifies.

The supplied approval is only a candidate. The planner independently asks the read-only approval authority for the account's current active record at the supplied time. It requires an exact fingerprint match, including account, UTC dates, approval time and version. Missing, withdrawn or unknown states return no active record; unavailable authority data also fails closed. Reinstating identical dates requires a fresh, never-reused version, so replaying the old version does not match. No production authority is bound in this phase: a real source and its lifecycle rules remain a deferred integration dependency. The preview fixture is never an authority.

Applied evidence must come from the authoritative successful operation log, be bound to the confirmed fingerprint, and not be future-dated.

## Future durable ledger

No migration is warranted until there is a trusted approval and operation source and a consumer that can reserve work. The proposed ledger has a deterministic notification ID (primary key), account UUID, notification type, milestone, approved window fingerprint, intended trigger timestamp (with time zone), state, timestamps, and nullable provider reference. Store neither mail bodies nor recipient addresses. Add a unique constraint on account, notification type, window fingerprint and milestone. Use the same key for atomic insert-on-conflict reservation and provider idempotency if supported; a read-only plan by itself does not prevent concurrent duplicate delivery.

Pass only the given account's ledger IDs to the planner. A current known ID is already recorded, a mismatched or withdrawn one is obsolete, and an unrecorded milestone in its candidate window is planned. Already recorded is an identity classification, not a retry permission. Before any future dispatch or retry, revalidate the current approval, entitlement status, exact trigger range and completion evidence as applicable. A date edit or reapproval gets a different fingerprint and must invalidate pending reservations for older windows. Changes to approved lead times require reapproval under a new version. A future writer should separate pending, claimed, delivered, failed and obsolete states, and reconcile ambiguous provider results before retrying.

Deferred: approval authority and persistence, authoritative application events, approved timing and copy, ledger migration and retention, atomic worker claims, provider choice and retry policy, and any customer-facing rollout. No delivery or enforcement is activated by this change.
