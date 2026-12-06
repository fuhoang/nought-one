'use client';
/* Editor entry uses document navigation so browser Back participates in unsaved-change protection. */
import Link from 'next/link';
import { useEffect, useState } from 'react';
import { notifySessionChange, useSession, type User } from '@/lib/auth';
import { apiRequest, ApiError } from '@/lib/browser-api';
import { VerificationNotice } from '@/components/auth/verification-notice';
import { getCards, type CardPage } from '@/lib/cards';
import { cardQuotaMessage, useEntitlements } from '@/lib/entitlements';
import { AppleWalletAction } from './apple-wallet-action';

export function Dashboard({ origin, walletBadge }: { origin: string; walletBadge: boolean }) {
  const session = useSession(origin);
  // Discard preserved auth-page state when the API reports an expired session.
  useEffect(() => { if (session.status === 'guest') window.location.replace('/login'); }, [session.status]);
  if (session.status !== 'authenticated') return <main className="card-state"><span className="state-brand">nought.one</span>
    {session.status === 'error' ? <><p role="alert">{session.message}</p><button className="button button-secondary" onClick={session.retry}>Try again</button></> : <p role="status">Checking your session…</p>}
  </main>;
  // Unmounting on session changes discards all private card state and cancels requests.
  return <CardDashboard key={session.user.id} origin={origin} user={session.user} recheck={session.retry} walletBadge={walletBadge} />;
}

function CardDashboard({ origin, user, recheck, walletBadge }: { origin: string; user: User; recheck: () => void; walletBadge: boolean }) {
  const [page, setPage] = useState(1);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<CardPage | null>(null);
  const [error, setError] = useState('');
  const [signingOut, setSigningOut] = useState(false);
  const [logoutError, setLogoutError] = useState('');
  const [appleWallet, setAppleWallet] = useState(false);
  const { state: entitlement, refresh: refreshEntitlements } = useEntitlements(origin, recheck);
  const account = entitlement.status === 'ready' ? entitlement.data : null;
  const creationBlocked = account?.cards.can_create === false;
  useEffect(() => {
    const controller = new AbortController();
    apiRequest<{ apple: boolean }>(origin, '/api/v1/wallet/providers', { signal: controller.signal })
      .then(data => { if (!controller.signal.aborted) setAppleWallet(data?.apple === true); })
      .catch(error => {
        if (!controller.signal.aborted && error instanceof ApiError && error.status === 401) recheck();
      });
    return () => controller.abort();
  }, [origin, recheck]);
  useEffect(() => {
    const controller = new AbortController();
    getCards(origin, page, controller.signal).then(data => {
      if (!controller.signal.aborted) setResult(data);
    }).catch(error => {
      if (controller.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) { recheck(); return; }
      setError('We couldn’t load your cards. Please try again.');
    });
    return () => controller.abort();
  }, [origin, page, attempt, recheck]);
  function load(nextPage = page) { setResult(null); setError(''); setPage(nextPage); setAttempt(value => value + 1); refreshEntitlements(); }
  async function logout() {
    if (signingOut) return;
    setSigningOut(true); setLogoutError(''); setResult(null);
    try { await apiRequest(origin, '/logout', { method: 'POST' }); }
    catch (error) {
      if (!(error instanceof ApiError && error.status === 401)) {
        setLogoutError(error instanceof Error ? error.message : 'Sign out failed. Please try again.');
        setSigningOut(false); load(); return;
      }
    }
    notifySessionChange();
    window.location.replace('/login');
  }
  return <div className="account-shell dashboard-shell">
    <a className="skip-link" href="#dashboard-main">Skip to your cards</a>
    <header className="dashboard-header"><Link className="account-brand" href="/">nought.one</Link><div className="account-menu"><span>{user.name}</span><button className="button button-secondary" disabled={signingOut} onClick={logout}>{signingOut ? 'Signing out…' : 'Sign out'}</button></div></header>
    <main id="dashboard-main" className="dashboard-main">
      <div className="dashboard-heading">
        <div><p className="eyebrow">YOUR NOUGHT.ONE</p><h1>Your cards.</h1><p>Your introductions, all in one place.</p>
          {account?.enforcement_enabled && <p>{account.plan === 'pro' ? 'Pro' : 'Free'} plan · {account.cards.total} of {account.cards.creation_limit} total cards · {account.cards.non_archived} non-archived · {account.cards.archived} archived</p>}
          {account?.enforcement_enabled && account.transition.status === 'active' && account.transition.expires_at && <p>Transition ends {new Date(account.transition.expires_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' })} UTC.</p>}
        </div>
        <div className="dashboard-tools">
          {creationBlocked ? <button className="button button-primary" disabled aria-describedby="card-quota-message">Create card</button> : <a className="button button-primary" href="/dashboard/cards/new">Create card</a>}
          {!account?.enforcement_enabled && <span className="dashboard-count">{result ? `${result.meta.total} ${result.meta.total === 1 ? 'card' : 'cards'}` : ''}</span>}
        </div>
      </div>
      {creationBlocked && <p id="card-quota-message" className="field-hint" role="status">{cardQuotaMessage}</p>}
      {entitlement.status === 'error' && <div className="form-feedback"><p role="status">Card allowance is temporarily unavailable.</p><button className="button button-secondary" onClick={refreshEntitlements}>Retry allowance check</button></div>}
      <VerificationNotice origin={origin} user={user} onExpired={recheck} />
      <p role="alert" className="form-feedback">{logoutError}</p>
      {signingOut ? <p role="status">Signing out securely…</p>
        : error ? <div className="dashboard-empty" role="alert"><h2>Let’s try that again.</h2><p>{error}</p><button className="button button-secondary" onClick={() => load()}>Try again</button></div>
        : !result ? <p role="status">Loading your cards…</p>
        : result.data.length === 0 ? <section className="dashboard-empty"><span className="empty-mark" aria-hidden="true">01</span><h2>A fresh start.</h2><p>You don’t have any cards yet.</p>{!creationBlocked && <a className="button button-primary" href="/dashboard/cards/new">Create your first card</a>}</section>
        : <><ul className="dashboard-grid" aria-label="Your cards">{result.data.map(card => <li key={card.id} className="dashboard-card">
          <div className="dashboard-card-top"><span className="card-initials" aria-hidden="true">{card.display_name.trim().slice(0, 1).toUpperCase()}</span><span className="publication-status">{card.effective_archived ? 'Archived' : card.is_published ? 'Published' : 'Unpublished'}</span></div>
          <h2>{card.display_name}</h2><p className="dashboard-role">{[card.job_title, card.company].filter(Boolean).join(' · ') || 'Digital business card'}</p>
          <p className="dashboard-slug">/c/{card.slug}</p>
          <a className="button button-secondary edit-card-link" href={`/dashboard/cards/${card.id}/edit`}>Edit card<span className="sr-only"> for {card.display_name}</span></a>
          <Link className="card-public-link" href={`/dashboard/cards/${card.id}/analytics`} prefetch={false}>View analytics<span className="sr-only"> for {card.display_name}</span></Link>
          {card.is_published && !card.effective_archived ? <Link className="card-public-link" href={`/c/${encodeURIComponent(card.slug)}`} prefetch={false}>View public card <span aria-hidden="true">↗</span><span className="sr-only"> for {card.display_name}</span></Link> : <p className="card-private-note">Only visible to you</p>}
          {appleWallet && card.is_published && !card.effective_archived && <AppleWalletAction origin={origin} cardId={card.id} cardName={card.display_name} badge={walletBadge} onExpired={recheck} />}
        </li>)}</ul>
        <nav className="dashboard-pagination" aria-label="Card pages"><button className="button button-secondary" disabled={page <= 1} onClick={() => load(page - 1)}>Previous</button><p role="status">Page {result.meta.current_page} of {result.meta.last_page}</p><button className="button button-secondary" disabled={page >= result.meta.last_page} onClick={() => load(page + 1)}>Next</button></nav></>}
    </main>
    <footer className="account-footer">A simple way to stay connected.</footer>
  </div>;
}
