'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { useSession } from '@/lib/auth';
import { apiRequest, ApiError } from '@/lib/browser-api';
import type { CardSummary } from '@/lib/cards';
import { analyticsDate, getCardAnalytics, type AnalyticsDays, type CardAnalytics } from '@/lib/card-analytics';

export function AnalyticsDashboard({ origin, id }: { origin: string; id: string }) {
  const session = useSession(origin);
  useEffect(() => { if (session.status === 'guest') window.location.replace('/login'); }, [session.status]);
  if (session.status !== 'authenticated') return <main className="card-state"><span className="state-brand">nought.one</span>
    {session.status === 'error' ? <><p role="alert">{session.message}</p><button className="button button-secondary" onClick={session.retry}>Try again</button></> : <p role="status">Checking your session…</p>}
  </main>;
  return <OwnerAnalytics key={`${session.user.id}:${id}`} origin={origin} id={id} />;
}

function OwnerAnalytics({ origin, id }: { origin: string; id: string }) {
  const [days, setDays] = useState<AnalyticsDays>(7);
  const [attempt, setAttempt] = useState(0);
  const [options, setOptions] = useState<AnalyticsDays[]>([7, 30]);
  const [result, setResult] = useState<{ card: CardSummary; report: CardAnalytics } | null>(null);
  const [error, setError] = useState<'retry' | 'missing' | 'expired' | null>(null);
  useEffect(() => {
    const controller = new AbortController();
    Promise.all([
      apiRequest<{ data: CardSummary }>(origin, `/api/v1/cards/${encodeURIComponent(id)}`, { signal: controller.signal }),
      getCardAnalytics(origin, id, days, controller.signal),
    ]).then(([card, report]) => {
      if (!controller.signal.aborted) {
        setOptions(report.available_periods ?? [7, 30]);
        setResult({ card: card.data, report });
      }
    }).catch(error => {
      if (controller.signal.aborted) return;
      setOptions([7, 30]);
      if (days === 90 && error instanceof ApiError && error.status === 422) {
        setDays(30);
        return;
      }
      setError(error instanceof ApiError && error.status === 401 ? 'expired' : error instanceof ApiError && error.status === 404 ? 'missing' : 'retry');
    });
    return () => controller.abort();
  }, [origin, id, days, attempt]);
  const premiumUntil = result?.report.premium_until;
  useEffect(() => {
    if (!premiumUntil) return;
    function recheck() {
      setOptions([7, 30]);
      setResult(null);
      setAttempt(value => value + 1);
    }
    const delay = Math.max(0, Date.parse(premiumUntil) - Date.now());
    const timer = window.setTimeout(recheck, Math.min(delay || 1000, 60_000));
    return () => window.clearTimeout(timer);
  }, [premiumUntil]);
  function load(nextDays = days) { setResult(null); setError(null); setDays(nextDays); setAttempt(value => value + 1); }
  return <div className="account-shell dashboard-shell">
    <a className="skip-link" href="#analytics-main">Skip to analytics</a>
    <header className="dashboard-header"><Link className="account-brand" href="/dashboard">nought.one</Link><Link className="button button-secondary" href="/dashboard">Back to cards</Link></header>
    <main id="analytics-main" className="dashboard-main analytics-main">
      <div className="dashboard-heading analytics-heading"><div><p className="eyebrow">YOUR CARD’S ACTIVITY</p><h1>Card analytics.</h1><p>See how your introduction is being used.</p></div>
        <fieldset className="analytics-period" disabled={error === 'expired' || error === 'missing'}><legend>Reporting period</legend><div>{options.map(period => <label key={period}><input type="radio" name="analytics-days" value={period} checked={days === period} onChange={() => load(period)} />Last {period} days</label>)}</div></fieldset>
      </div>
      {error === 'expired' ? <section className="dashboard-empty"><h2>Sign in again.</h2><p role="alert">Your session has ended. Sign in to view your analytics.</p><Link className="button button-primary" href="/login">Sign in</Link></section>
        : error === 'missing' ? <section className="dashboard-empty"><h2>Card unavailable.</h2><p role="alert">This card may have been deleted, or it belongs to another account.</p></section>
        : error ? <section className="dashboard-empty"><h2>Let’s try that again.</h2><p role="alert">We couldn’t load your analytics. Please try again.</p><button className="button button-secondary" onClick={() => load()}>Try again</button></section>
        : !result ? <p role="status">Loading analytics…</p>
        : <AnalyticsReport card={result.card} report={result.report} />}
    </main>
    <footer className="account-footer">A simple way to stay connected.</footer>
  </div>;
}

function AnalyticsReport({ card, report }: { card: CardSummary; report: CardAnalytics }) {
  const empty = report.totals.views === 0 && report.totals.link_clicks === 0;
  const performance = report.link_performance;
  return <>
    <div className="analytics-card-detail"><h2>{card.display_name}</h2><span className="publication-status">{card.effective_archived ? 'Archived' : card.is_published ? 'Published' : 'Unpublished'}</span><Link href={`/dashboard/cards/${card.id}/edit`}>Edit card</Link></div>
    {(card.effective_archived || !card.is_published) && <p className="analytics-note">Your card is {card.effective_archived ? 'archived' : 'unpublished'}. Historical activity is still available; new activity is not collected.</p>}
    <p role="status" className="analytics-note">{analyticsDate(report.period.from)} – {analyticsDate(report.period.to)} · UTC · Includes today</p>
    {report.available_from && report.available_from !== report.period.from && <p className="analytics-note">History before {analyticsDate(report.available_from)} is unavailable under the 30-day retention policy. Totals and daily activity cover only the retained period.</p>}
    <dl className="analytics-totals"><div><dt>Card views</dt><dd>{report.totals.views.toLocaleString('en-GB')}</dd></div><div><dt>Link clicks</dt><dd>{report.totals.link_clicks.toLocaleString('en-GB')}</dd></div></dl>
    {empty && <section className="dashboard-empty analytics-empty"><h2>No activity yet.</h2><p>No views or link clicks were recorded in the available history.{!card.effective_archived && (card.is_published ? ' Share your public card to get started.' : ' Publish your card when you’re ready to share it.')}</p></section>}
    {performance && <section className="analytics-daily" aria-labelledby="link-performance-heading">
      <h2 id="link-performance-heading">Individual link performance</h2>
      {performance.links.length === 0 ? <p>No current Elsewhere links.</p> :
        <table><caption className="sr-only">Clicks by link in the available reporting period</caption><thead><tr><th scope="col">Link</th><th scope="col">Clicks</th></tr></thead><tbody>{performance.links.map(link =>
          <tr key={link.id}><th scope="row">{link.label}{!link.is_visible && ' (hidden)'}</th><td>{link.clicks.toLocaleString('en-GB')}</td></tr>
        )}</tbody></table>}
      <p className="analytics-note">Link attribution applies only to newly tracked clicks. Older clicks and clicks recorded without a link ID are included in totals, not assigned to a link.</p>
      {performance.unattributed_clicks > 0 && <p>Unattributed clicks: {performance.unattributed_clicks.toLocaleString('en-GB')}</p>}
      {performance.removed_link_clicks > 0 && <p>Clicks on removed links: {performance.removed_link_clicks.toLocaleString('en-GB')}</p>}
    </section>}
    <section className="analytics-daily" aria-labelledby="daily-heading"><h2 id="daily-heading">Daily activity</h2><table><caption className="sr-only">Daily card views and Elsewhere link clicks in UTC</caption><thead><tr><th scope="col">Date (UTC)</th><th scope="col">Views</th><th scope="col">Link clicks</th></tr></thead><tbody>{report.daily.map(day => <tr key={day.date}><th scope="row"><time dateTime={day.date}>{analyticsDate(day.date)}</time></th><td>{day.views.toLocaleString('en-GB')}</td><td>{day.link_clicks.toLocaleString('en-GB')}</td></tr>)}</tbody></table></section>
    <p className="analytics-note">Counts are approximate and cover the selected period. Reloads and your own public visits count. Link clicks include Elsewhere links only. Activity is retained for 30 UTC calendar days; these are not unique visitor counts.</p>
  </>;
}
