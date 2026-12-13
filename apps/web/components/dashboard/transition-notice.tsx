import type { ReactNode } from 'react';
import type { AccountEntitlements } from '@/lib/entitlements';

function Deadline({ value }: { value: string }) {
  return <time dateTime={value}>{new Date(value).toLocaleString(undefined, {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC',
  })} UTC</time>;
}

export function TransitionNotice({ account, children }: { account: AccountEntitlements; children?: ReactNode }) {
  const { transition, cards, enforcement_enabled } = account;
  const { status, notice_starts_at: start, expires_at: end } = transition;
  if (!start || !end || status === 'none') return null;

  const plan = account.plan === 'pro' ? 'Pro' : 'Free';
  const heading = {
    scheduled: 'A card-limit transition is scheduled',
    active: 'Review your cards before the transition ends',
    expired: 'The card-limit transition window has ended',
  }[status];

  return <section className="dashboard-transition-notice" aria-labelledby="dashboard-transition-heading">
    <h2 id="dashboard-transition-heading">{heading}</h2>
    {status === 'scheduled' && <>
      <p>You can review your cards before the transition starts.
        {!enforcement_enabled && ' Commercial card limits aren’t being applied right now.'}</p>
      <p>Starts: <Deadline value={start} /></p>
    </>}
    {status === 'active' && <>
      <p>Your current plan is {plan}. It allows {cards.creation_limit} cards in total, including archived cards,
        and {cards.non_archived_limit} non-archived cards. The non-archived limit isn’t applied during this window.
        After it ends, cards above the applicable non-archived limit may no longer be publicly available.</p>
      <p>Archiving a card makes it unavailable publicly and doesn’t free a total-card slot.
        Retention preferences don’t guarantee that a card stays active or public.</p>
    </>}
    {status === 'expired' && <p>The deadline passing doesn’t tell you whether any cards changed.
      Your current plan is {plan}. Check your card list for current availability.</p>}
    <p>{status === 'expired' ? 'Window ended:' : 'Window ends:'} <Deadline value={end} /></p>
    <div className="dashboard-card-actions">
      <a className="button button-secondary" href="#dashboard-card-filters">Review cards</a>
      {children}
    </div>
  </section>;
}
