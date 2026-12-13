import type { AccountEntitlements } from '@/lib/entitlements';

const statusLabels = { none: 'No transition', scheduled: 'Transition scheduled', active: 'Transition active', expired: 'Transition expired' };

export function TransitionSummary({ account, showStatus = true }: { account: AccountEntitlements; showStatus?: boolean }) {
  if (!account.enforcement_enabled) return null;
  const { cards, transition } = account;
  return <div className="retention-summary" role="group" aria-label="Account allowance">
    <p>{account.plan === 'pro' ? 'Pro' : 'Free'} plan · {cards.total} of {cards.creation_limit} total cards · {cards.non_archived} non-archived · {cards.archived} archived</p>
    <p>Active allowance: {cards.non_archived_limit} · Creation: {cards.can_create ? 'available' : 'unavailable'}</p>
    {showStatus && <p>{statusLabels[transition.status]}{transition.status !== 'none' && transition.expires_at && <> · {transition.status === 'expired' ? 'Ended' : 'Ends'} <time dateTime={transition.expires_at}>
      {new Date(transition.expires_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' })} UTC</time></>}</p>}
  </div>;
}
