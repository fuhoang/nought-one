'use client';

import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { useSession } from '@/lib/auth';
import { ApiError } from '@/lib/browser-api';
import { getBillingOverview, openTestCheckout, openTestPortal, type BillingOverview, type CheckoutReturn, type Interval, type PlanOption } from '@/lib/billing';
import { DashboardNavigation } from './dashboard-navigation';

const statusLabels = {
  active: 'Active',
  past_due: 'Past due',
  canceled: 'Cancelled',
  unpaid: 'Unpaid',
  incomplete: 'Incomplete',
  incomplete_expired: 'Incomplete (expired)',
  trialing: 'Trialing',
  paused: 'Paused',
};

const planNames = { free: 'Free', pro: 'Pro' };
const planDescriptions = {
  free: 'Digital cards with standard templates and analytics.',
  pro: 'More cards, premium templates and a longer analytics history.',
};

const dateFormat = new Intl.DateTimeFormat('en-GB', {
  day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'UTC', timeZoneName: 'short',
});

function BillingDate({ value }: { value: string }) {
  return <time dateTime={value}>{dateFormat.format(new Date(value))}</time>;
}

function Allowances({ features }: { features: PlanOption['features'] }) {
  return <ul className="mt-3 list-disc space-y-1 pl-5 text-sm text-[#555]">
    <li>{features.cards_total} total cards, including archived</li>
    <li>{features.cards_non_archived} active cards</li>
    <li>{features.templates.length} card templates</li>
    <li>Analytics: {features.analytics_days.join(', ')} days</li>
  </ul>;
}

function SubscriptionDetails({ subscription, reconciliation }: Pick<BillingOverview, 'subscription' | 'reconciliation'>) {
  return <section className="dashboard-card space-y-3">
    <h2>Subscription</h2>
    {reconciliation === 'unavailable' ? <p>We couldn’t confirm a single subscription for your account.</p>
      : !subscription ? <p>No verified Stripe subscription.</p>
      : <>
        <p>{subscription.status ? <>Status: <strong>{statusLabels[subscription.status]}</strong></> : 'Subscription status not yet verified.'}</p>
        {subscription.cancel_at_period_end && <p>Cancellation scheduled for the end of the subscription period.</p>}
        {subscription.renewal_payment_failed && <p>The latest renewal payment failed.</p>}
        {subscription.paid_period_starts_at && subscription.paid_through_at ? <>
          <dl className="space-y-2 text-sm">
            <div><dt className="font-semibold">Paid period start</dt><dd><BillingDate value={subscription.paid_period_starts_at} /></dd></div>
            <div><dt className="font-semibold">Paid through</dt><dd><BillingDate value={subscription.paid_through_at} /></dd></div>
            {subscription.interval && <div><dt className="font-semibold">Billing interval</dt><dd>{subscription.interval === 'month' ? 'Monthly' : 'Yearly'}</dd></div>}
            {subscription.grace_until_at && <div><dt className="font-semibold">Access grace period ends</dt><dd><BillingDate value={subscription.grace_until_at} /></dd></div>}
          </dl>
          <p className="text-sm text-[#555]">Paid through marks the end of the verified paid period, not a scheduled payment.</p>
          {(subscription.cancel_at_period_end || subscription.status === 'canceled') &&
            <p>Cancellation does not erase the verified paid period shown here. Your current plan is shown separately.</p>}
        </> : <p>No verified Stripe payment.</p>}
      </>}
    {reconciliation === 'pending' && <p>Payment confirmation is pending.</p>}
    {(subscription || reconciliation === 'pending') && <p className="text-sm text-[#555]">This information is from Stripe test billing. It does not show a live charge.</p>}
  </section>;
}

function PlanComparison({ catalogue, canCheckout, origin, onExpired }: Pick<BillingOverview, 'catalogue'> & {
  canCheckout: boolean; origin: string; onExpired: () => void;
}) {
  const [opening, setOpening] = useState<Interval | null>(null);
  const [error, setError] = useState<string | null>(null);
  const request = useRef<AbortController | null>(null);
  useEffect(() => () => request.current?.abort(), []);

  async function checkout(interval: Interval) {
    if (request.current || !canCheckout) return;
    const controller = new AbortController();
    request.current = controller;
    setOpening(interval);
    setError(null);
    try {
      const url = await openTestCheckout(origin, interval, controller.signal);
      if (!controller.signal.aborted) window.location.assign(url);
    } catch (failure) {
      if (controller.signal.aborted) return;
      request.current = null;
      setOpening(null);
      if (failure instanceof ApiError && failure.status === 401) onExpired();
      else if (failure instanceof ApiError && failure.status === 409) {
        setError('Checkout couldn’t open for this selection. If you already started Checkout, choose the same monthly or yearly plan to try to resume it. You can’t switch while that session is still open. If the original selection is also blocked, check your billing details before trying again.');
      } else if (failure instanceof ApiError && failure.status === 429) {
        setError(failure.message);
      } else {
        setError('We couldn’t open test Checkout. Please try the same option again.');
      }
    }
  }

  return <section className="space-y-3">
    <h2 className="text-2xl font-medium tracking-tight">Compare plans</h2>
    {!catalogue.billing_available && <p>Pro subscriptions aren’t available to purchase yet.</p>}
    {catalogue.billing_available && <p>Test Checkout only. No live charge will be made.</p>}
    <ul className="dashboard-grid">
      {catalogue.plans.map(option => {
        const interval = option.interval === 'month' ? 'monthly' : 'yearly';
        return <li key={option.interval ?? option.plan_id} className="dashboard-card">
          <h3 className="text-xl font-medium">{option.interval ? `Pro ${interval}` : 'Free'}</h3>
          <p className="mt-2 text-sm text-[#555]">{option.price && catalogue.billing_available
            ? `${new Intl.NumberFormat('en', { style: 'currency', currency: option.price.currency }).format(option.price.amount_minor / 100)} / ${option.interval}`
            : option.interval ? 'Pricing unavailable' : 'No subscription required'}</p>
          <Allowances features={option.features} />
          {catalogue.billing_available && option.interval && option.price && <button
            type="button" className="button button-secondary mt-4" disabled={!canCheckout || opening !== null}
            onClick={() => { if (option.interval) void checkout(option.interval); }}>
            {opening === option.interval ? 'Opening test Checkout…' : `Choose Pro ${interval}`}
          </button>}
        </li>;
      })}
    </ul>
    <p role="status" className="empty:sr-only">{opening ? 'Opening Stripe test Checkout…' : ''}</p>
    {error && <p role="alert">{error}</p>}
  </section>;
}

function ManageSubscription({ origin, available, onExpired }: { origin: string; available: boolean; onExpired: () => void }) {
  const [opening, setOpening] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const request = useRef<AbortController | null>(null);
  useEffect(() => () => request.current?.abort(), []);

  async function manage() {
    if (request.current || !available) return;
    const controller = new AbortController();
    request.current = controller;
    setOpening(true);
    setMessage(null);
    try {
      const url = await openTestPortal(origin, controller.signal);
      if (!controller.signal.aborted) window.location.assign(url);
    } catch (error) {
      if (controller.signal.aborted) return;
      request.current = null;
      setOpening(false);
      if (error instanceof ApiError && error.status === 401) onExpired();
      else if (error instanceof ApiError && (error.status === 404 || error.status === 409)) {
        setMessage('The test portal is no longer available for this request. Refresh billing to check whether you can open it.');
      } else if (error instanceof ApiError && error.status === 429) {
        setMessage(error.message);
      } else {
        setMessage('We couldn’t open the test portal. Please try again.');
      }
    }
  }

  return <section className="dashboard-card space-y-3">
    <h2>Manage subscription</h2>
    {available ? <>
      <p>Open the Stripe test portal for this account.</p>
      <button type="button" className="button button-secondary" disabled={opening} onClick={manage}>
        {opening ? 'Opening test portal…' : 'Manage subscription'}
      </button>
      <p role="status" className="empty:sr-only">{opening ? 'Opening the Stripe test portal…' : ''}</p>
      {message && <p role="alert">{message}</p>}
    </> : <>
      <p>Online subscription management isn’t available for this account.</p>
      <p>The test portal must be enabled, and we must be able to verify that the account owns a test subscription with a paid period.</p>
    </>}
  </section>;
}

type BillingState =
  | { status: 'loading' | 'error' | 'expired' }
  | { status: 'ready'; data: BillingOverview };

function checkoutPaymentStatus(data: BillingOverview): string {
  if (data.reconciliation === 'unavailable') return 'We can’t verify payment because we couldn’t confirm a single subscription for this account.';
  if (data.reconciliation === 'pending') return 'Payment verification is pending. Check again for an update.';
  if (data.subscription?.paid_through_at) return 'Your account has a verified test payment for the period shown below.';
  return 'No payment has been verified for this account. If you completed Checkout, check again before trying to pay again.';
}

function AccountBilling({ origin, checkoutReturn }: { origin: string; checkoutReturn?: CheckoutReturn }) {
  const [state, setState] = useState<BillingState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    const request = new AbortController();
    getBillingOverview(origin, request.signal).then(data => {
      if (!request.signal.aborted) setState({ status: 'ready', data });
    }).catch(error => {
      if (request.signal.aborted) return;
      setState({ status: error instanceof ApiError && error.status === 401 ? 'expired' : 'error' });
    });
    return () => request.abort();
  }, [origin, attempt]);

  useEffect(() => {
    if (state.status === 'expired') window.location.replace('/login');
  }, [state.status]);

  useEffect(() => {
    function restore(event: PageTransitionEvent) {
      if (!event.persisted) return;
      setState({ status: 'loading' });
      setAttempt(value => value + 1);
    }
    window.addEventListener('pageshow', restore);
    return () => window.removeEventListener('pageshow', restore);
  }, []);

  const data = state.status === 'ready' ? state.data : null;
  const option = data?.catalogue.plans.find(option => option.plan_id === data.effective_plan);
  const returned = checkoutReturn === 'returned';

  function refresh() {
    if (state.status === 'loading' || state.status === 'expired') return;
    setState({ status: 'loading' });
    setAttempt(value => value + 1);
  }

  return <div className="account-shell dashboard-shell">
    <a className="skip-link" href="#billing-main">Skip to billing</a>
    <header className="dashboard-header"><Link className="account-brand" href="/">nought.one</Link></header>
    <main id="billing-main" tabIndex={-1} className="dashboard-main">
      <DashboardNavigation current="billing" />
      <div className="dashboard-heading"><h1>Billing</h1></div>
      {!returned && state.status === 'loading' && <p role="status">Loading billing…</p>}
      {state.status === 'expired' && <p role="status">Your session has ended. <Link className="underline" href="/login">Sign in</Link></p>}
      {!returned && state.status === 'error' && <div className="space-y-3">
        <p role="alert">We couldn’t load your billing information.</p>
        <button type="button" className="button button-secondary" onClick={refresh}>Try again</button>
      </div>}
      {returned && state.status !== 'expired' && <section className="dashboard-card mb-6 space-y-3">
        <h2>Checkout return</h2>
        <p>Returning from Checkout does not confirm payment.</p>
        <p role="status">{state.status === 'loading' ? 'Checking payment status…' : data ? checkoutPaymentStatus(data) : ''}</p>
        {state.status === 'error' && <p role="alert">We couldn’t check your payment status. Try checking again.</p>}
        <button type="button" className="button button-secondary aria-disabled:cursor-wait aria-disabled:opacity-60"
          aria-disabled={state.status === 'loading'} onClick={refresh}>
          Check payment status
        </button>
      </section>}
      {data && option && <div className="space-y-6">
        {checkoutReturn === 'cancelled' && <p role="status">You left Checkout. The original Stripe Checkout session may still be open. Choose the same monthly or yearly plan to try to resume it.</p>}
        <div className="grid gap-5 md:grid-cols-2">
          <section className="dashboard-card space-y-3">
            <h2>Current plan: {planNames[data.effective_plan]}</h2>
            <p>{planDescriptions[data.effective_plan]}</p>
            <Allowances features={option.features} />
            {!data.enforcement_enabled && <p className="text-sm text-[#555]">These are catalogue allowances. Plan limits aren’t currently enforced.</p>}
          </section>
          <SubscriptionDetails subscription={data.subscription} reconciliation={data.reconciliation} />
        </div>
        <PlanComparison catalogue={data.catalogue} origin={origin}
          canCheckout={data.catalogue.billing_available && data.effective_plan === 'free'
            && data.reconciliation === 'none' && !returned}
          onExpired={() => setState({ status: 'expired' })} />
        <ManageSubscription origin={origin} available={data.management.portal_available} onExpired={() => setState({ status: 'expired' })} />
      </div>}
    </main>
  </div>;
}

export function BillingDashboard({ origin, checkoutReturn }: { origin: string; checkoutReturn?: CheckoutReturn }) {
  const session = useSession(origin);
  useEffect(() => { if (session.status === 'guest') window.location.replace('/login'); }, [session.status]);

  if (session.status === 'authenticated') return <AccountBilling key={session.user.id} origin={origin} checkoutReturn={checkoutReturn} />;
  return <main className="card-state">
    <span className="state-brand">nought.one</span>
    {session.status === 'error' ? <>
      <p role="alert">{session.message}</p>
      <button type="button" className="button button-secondary" onClick={session.retry}>Try again</button>
    </> : <p role="status">Checking your session…</p>}
  </main>;
}
