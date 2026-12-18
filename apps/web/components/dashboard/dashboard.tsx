'use client';
/* Editor entry uses document navigation so browser Back participates in unsaved-change protection. */
import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { notifySessionChange, useSession, type User } from '@/lib/auth';
import { apiRequest, ApiError } from '@/lib/browser-api';
import { VerificationNotice } from '@/components/auth/verification-notice';
import { cardPath, getCards, hasArchiveStatus, setCardArchived, swapCards, type ArchiveConflict, type CardArchiveFilter, type CardPage, type CardResponse, type CardSummary } from '@/lib/cards';
import { cardQuotaMessage, useEntitlements } from '@/lib/entitlements';
import { AppleWalletAction } from './apple-wallet-action';
import { SwapCardDialog } from './swap-card-dialog';
import { useConfirmation } from '@/components/editor/confirm-dialog';
import { RetentionEntry } from '@/components/retention/retention-entry';
import { TransitionSummary } from '@/components/retention/transition-summary';
import { atTransitionExpiry } from '@/lib/transition-expiry';
import { TransitionNotice } from './transition-notice';
import { DashboardNavigation } from './dashboard-navigation';

const boundaryRetryDelay = 30_000;

const filters: { value: CardArchiveFilter; label: string }[] = [
  { value: 'all', label: 'All' }, { value: 'active', label: 'Active' }, { value: 'archived', label: 'Archived' },
];
const conflictMessages: Record<ArchiveConflict, string> = {
  restore_capacity_exceeded: 'Your active-card allowance is full. Swap with an active card, or archive one first.',
  swap_state_conflict: 'One of these cards changed. Refresh your selection and confirm again.',
  swap_capacity_exceeded: 'A swap would leave you above your active-card allowance. Archive cards to reach the allowance first.',
};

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
  const [filter, setFilter] = useState<CardArchiveFilter>('all');
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<CardPage | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [pending, setPending] = useState(false);
  const [message, setMessage] = useState('');
  const [actionError, setActionError] = useState('');
  const [incoming, setIncoming] = useState<CardSummary | null>(null);
  const [recoveryCard, setRecoveryCard] = useState<string | null>(null);
  const listRequest = useRef<AbortController | null>(null);
  const running = useRef(false);
  const mounted = useRef(false);
  const listHeading = useRef<HTMLHeadingElement>(null);
  const swapTrigger = useRef<HTMLElement | null>(null);
  const { confirm, modal } = useConfirmation();
  const [signingOut, setSigningOut] = useState(false);
  const [logoutError, setLogoutError] = useState('');
  const [appleWallet, setAppleWallet] = useState(false);
  const { state: entitlement, refresh: refreshEntitlements } = useEntitlements(origin, recheck);
  const account = entitlement.status === 'ready' ? entitlement.data : null;
  const noticesEnabled = account?.features.dashboard_transition_notices === true;
  const noticeAccount = noticesEnabled && account?.transition.notice_starts_at
    && account.transition.status !== 'none'
    && (account.enforcement_enabled || account.transition.status === 'scheduled') ? account : null;
  const activeNotice = noticeAccount?.transition.status === 'active';
  const checkedBoundary = useRef<string | null>(null);
  const transitionExpiry = account?.enforcement_enabled && account.transition.status === 'active' ? account.transition.expires_at : null;
  const scheduledStart = noticeAccount?.transition.status === 'scheduled' ? noticeAccount.transition.notice_starts_at : null;
  const boundary = scheduledStart || transitionExpiry;
  const retryBoundary = noticeAccount !== null;
  useEffect(() => {
    if (!boundary) return;
    const key = scheduledStart ? `start:${boundary}` : `end:${boundary}`;
    const revalidate = () => {
      checkedBoundary.current = key;
      refreshEntitlements();
    };
    if (checkedBoundary.current !== key) return atTransitionExpiry(Date.parse(boundary), revalidate);
    if (!retryBoundary) return;

    // If the server still reports this boundary, the browser may have checked too early.
    return atTransitionExpiry(Math.max(Date.parse(boundary), Date.now() + boundaryRetryDelay), revalidate);
  }, [boundary, scheduledStart, retryBoundary, refreshEntitlements]);
  useEffect(() => {
    if (!noticesEnabled) return;
    function onVisible() {
      if (document.visibilityState === 'visible') refreshEntitlements();
    }
    function onPageShow(event: PageTransitionEvent) {
      if (event.persisted) refreshEntitlements();
    }
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('pageshow', onPageShow);
    return () => {
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('pageshow', onPageShow);
    };
  }, [noticesEnabled, refreshEntitlements]);
  const creationBlocked = account?.cards.can_create === false;
  const aboveAllowance = !!account?.enforcement_enabled && account.cards.non_archived > account.cards.non_archived_limit;
  const restoreFull = !!account?.enforcement_enabled && account.cards.non_archived >= account.cards.non_archived_limit;
  const canSwap = !!account && !aboveAllowance && account.cards.non_archived > 0;
  const listFresh = !loading && !error;
  useEffect(() => {
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);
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
    listRequest.current = controller;
    getCards(origin, page, controller.signal, filter).then(data => {
      if (controller.signal.aborted) return;
      if (page > data.meta.last_page) { setPage(data.meta.last_page); return; }
      setResult(data);
      setLoading(false);
    }).catch(error => {
      if (controller.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) { recheck(); return; }
      setError('We couldn’t load your cards. Please try again.');
      setLoading(false);
    });
    return () => controller.abort();
  }, [origin, page, filter, attempt, recheck]);
  function load(nextPage = page, keepResult = false) {
    listRequest.current?.abort();
    if (!keepResult) setResult(null);
    setError('');
    setLoading(true);
    setPage(nextPage);
    setAttempt(value => value + 1);
    refreshEntitlements();
  }

  function focusList() { requestAnimationFrame(() => listHeading.current?.focus()); }
  function closeSwap() {
    setIncoming(null);
    requestAnimationFrame(() => {
      const trigger = swapTrigger.current;
      if (trigger?.isConnected && !trigger.matches(':disabled')) trigger.focus();
      else listHeading.current?.focus();
    });
  }

  function openSwap(card: CardSummary, trigger: HTMLElement) {
    if (running.current || !canSwap || !listFresh) return;
    swapTrigger.current = trigger;
    setActionError('');
    setIncoming(card);
  }

  async function currentCard(card: CardSummary) {
    const response = await apiRequest<CardResponse>(origin, cardPath(card.id));
    if (!hasArchiveStatus(response?.data, card.id)) throw new Error('Invalid card response');
    return response.data;
  }

  async function manage(
    action: (writing: () => void) => Promise<{ cards: CardSummary[]; message: string } | null>,
    restoring?: string,
    trigger?: HTMLElement,
  ) {
    if (running.current || !listFresh) return;
    running.current = true;
    setPending(true);
    setMessage('');
    setActionError('');
    setLogoutError('');
    setRecoveryCard(null);
    let attemptedWrite = false;
    try {
      const update = await action(() => { attemptedWrite = true; });
      if (!mounted.current) return;
      if (!update) {
        requestAnimationFrame(() => {
          if (trigger?.isConnected && !trigger.matches(':disabled')) trigger.focus();
          else listHeading.current?.focus();
        });
        return;
      }
      listRequest.current?.abort();
      setResult(previous => previous && ({
        ...previous,
        data: previous.data.map(card => update.cards.find(saved => saved.id === card.id) ?? card)
          .filter(card => filter === 'all' || card.effective_archived === (filter === 'archived')),
      }));
      setMessage(update.message);
      setIncoming(null);
      load(page, true);
      focusList();
    } catch (failure) {
      if (!mounted.current) return;
      if (failure instanceof ApiError && failure.status === 401) { recheck(); return; }
      const status = failure instanceof ApiError ? failure.status : undefined;
      const code = failure instanceof ApiError ? failure.code : undefined;
      const knownConflict = code === 'restore_capacity_exceeded' || code === 'swap_state_conflict' || code === 'swap_capacity_exceeded';
      if (code === 'restore_capacity_exceeded' && restoring) setRecoveryCard(restoring);
      setActionError(knownConflict ? conflictMessages[code]
        : status === 404 ? 'This card is no longer available.'
        : status === 403 ? 'You can’t make this change.'
        : status === 422 ? 'Check your card selection.'
        : status === 419 || status === 429 ? failure instanceof ApiError ? failure.message : 'Try again later.'
        : attemptedWrite ? 'We couldn’t confirm the change. Refresh to check what happened before trying again.'
        : 'We couldn’t check the current card state. Try refreshing your cards.');
      setIncoming(null);
      load(page, true);
      focusList();
    } finally {
      running.current = false;
      if (mounted.current) setPending(false);
    }
  }

  function changeArchive(card: CardSummary, archive: boolean, trigger: HTMLElement) {
    void manage(async writing => {
      const current = await currentCard(card);
      if (!mounted.current) return null;
      if (current.effective_archived === archive) {
        return { cards: [current], message: archive ? 'Card is already archived.' : 'Card is already active.' };
      }
      if (archive) {
        const visibility = current.is_published ? 'Its public card will become unavailable.' : 'It will move to Archived and stay private.';
        if (!await confirm(`Archive ${current.display_name}?`, `${visibility} You can still edit it and view its settings and analytics. You can restore it later if your allowance permits.`, 'Archive card')) return null;
      } else {
        const allowance = account?.enforcement_enabled ? ' Restoration is subject to your active-card allowance.' : '';
        if (!await confirm(`Restore ${current.display_name}?`, 'Restoring preserves the card’s content, settings, analytics and publication setting. If it is published when restoration is processed, it may become publicly available again. If it is unpublished, it will remain a draft.' + allowance, 'Restore card')) return null;
      }
      if (!mounted.current) return null;
      writing();
      const response = await setCardArchived(origin, current.id, archive);
      if (!hasArchiveStatus(response?.data, current.id) || response.data.effective_archived !== archive) throw new Error('Invalid archive result');
      return { cards: [response.data], message: archive ? 'Card archived.' : 'Card restored.' };
    }, archive ? undefined : card.id, trigger);
  }

  function exchange(outgoing: CardSummary, archived: CardSummary) {
    void manage(async writing => {
      const [active, inactive] = await Promise.all([currentCard(outgoing), currentCard(archived)]);
      if (!mounted.current) return null;
      if (active.effective_archived || !inactive.effective_archived
        || active.is_published !== outgoing.is_published || inactive.is_published !== archived.is_published
        || active.display_name !== outgoing.display_name || inactive.display_name !== archived.display_name) {
        throw new ApiError(409, 'Card state changed.', {}, 60, 'swap_state_conflict');
      }
      writing();
      const { data } = (await swapCards(origin, { archive_card_id: outgoing.id, restore_card_id: archived.id })) ?? {};
      if (!hasArchiveStatus(data?.archived_card, outgoing.id) || !hasArchiveStatus(data?.restored_card, archived.id)
        || !data.archived_card.effective_archived || data.restored_card.effective_archived) throw new Error('Invalid swap result');
      return { cards: [data.archived_card, data.restored_card], message: 'Cards swapped.' };
    });
  }

  async function logout() {
    if (signingOut || running.current) return;
    setSigningOut(true); setLogoutError(''); setActionError(''); setResult(null);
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
    <header className="dashboard-header"><Link className="account-brand" href="/">nought.one</Link><div className="account-menu"><span>{user.name}</span><button className="button button-secondary" disabled={signingOut || pending} onClick={logout}>{signingOut ? 'Signing out…' : 'Sign out'}</button></div></header>
    <main id="dashboard-main" className="dashboard-main">
      <DashboardNavigation current="cards" />
      <div className="dashboard-heading">
        <div><p className="eyebrow">YOUR NOUGHT.ONE</p><h1 ref={listHeading} tabIndex={-1}>Your cards.</h1><p>Your introductions, all in one place.</p>
          {account?.enforcement_enabled && <TransitionSummary account={account} showStatus={!noticeAccount} />}
          {account?.enforcement_enabled && <p id="active-card-allowance" className="field-hint">
            {aboveAllowance ? 'You’re above your active-card allowance. Archive cards to reach it before swapping, or go below it to restore.'
              : restoreFull ? 'Your active-card allowance is full. Swap with an active card, or archive one first.'
              : `${account.cards.non_archived} of ${account.cards.non_archived_limit} active cards. There’s room to restore a card.`}
          </p>}
        </div>
        <div className="dashboard-tools">
          {creationBlocked ? <button className="button button-primary" disabled aria-describedby="card-quota-message">Create card</button> : <a className="button button-primary" href="/dashboard/cards/new">Create card</a>}
          {account && !account.enforcement_enabled && <span className="dashboard-count">{account.cards.total} {account.cards.total === 1 ? 'card' : 'cards'}</span>}
        </div>
      </div>
      {noticeAccount && <TransitionNotice account={noticeAccount}>
        {activeNotice && <RetentionEntry origin={origin} account={noticeAccount} onExpired={recheck} editOnly />}
      </TransitionNotice>}
      {account?.enforcement_enabled && !activeNotice && <RetentionEntry origin={origin} account={account} onExpired={recheck} />}
      {creationBlocked && <p id="card-quota-message" className="field-hint" role="status">{cardQuotaMessage}</p>}
      {entitlement.status === 'error' && <div className="form-feedback"><p role="status">Card allowance is temporarily unavailable. You can still archive and manage your cards.</p><button className="button button-secondary" onClick={refreshEntitlements}>Retry allowance check</button></div>}
      <VerificationNotice origin={origin} user={user} onExpired={recheck} />
      <p role="alert" className="form-feedback">{logoutError || actionError}</p>
      {!signingOut && <div id="dashboard-card-filters" tabIndex={-1} className="dashboard-filters" role="group" aria-label="Filter cards">
        {filters.map(({ value, label }) => {
          const count = value === 'all' ? account?.cards.total : value === 'active' ? account?.cards.non_archived : account?.cards.archived;
          return <button key={value} type="button" className={`button button-${filter === value ? 'primary' : 'secondary'}`}
            aria-pressed={filter === value} disabled={pending} onClick={() => {
              if (filter === value) return;
              setFilter(value); setActionError(''); setRecoveryCard(null); load(1);
            }}>{label}{count !== undefined && <span aria-hidden="true">({count})</span>}</button>;
        })}
      </div>}
      <p className="form-feedback" role="status">{message}</p>
      {!signingOut && loading && <p role="status">{result ? 'Refreshing your cards…' : 'Loading your cards…'}</p>}
      {!signingOut && error && <div className={!result ? 'dashboard-empty' : 'form-feedback'} role="alert">
        {!result && <h2>Let’s try that again.</h2>}<p>{result ? 'We couldn’t refresh your cards. Some information may be out of date.' : error}</p>
        <button className="button button-secondary" onClick={() => load(page, !!result)}>{result ? 'Retry refresh' : 'Try again'}</button>
      </div>}
      {signingOut ? <p role="status">Signing out securely…</p>
        : !result ? null
        : result.data.length === 0 ? !listFresh ? null : <section className="dashboard-empty">
          <h2>{filter === 'all' ? 'A fresh start.' : filter === 'active' ? 'No active cards.' : 'No archived cards.'}</h2>
          {filter === 'all' && <><p>You don’t have any cards yet.</p>{!creationBlocked && <a className="button button-primary" href="/dashboard/cards/new">Create your first card</a>}</>}
        </section>
        : <><ul className="dashboard-grid" aria-label="Your cards">{result.data.map(card => <li key={card.id} className="dashboard-card">
          <div className="dashboard-card-top"><span className="card-initials" aria-hidden="true">{card.display_name.trim().slice(0, 1).toUpperCase()}</span><span className="publication-status">{card.effective_archived ? 'Archived' : card.is_published ? 'Published' : 'Unpublished'}</span></div>
          <h2>{card.display_name}</h2><p className="dashboard-role">{[card.job_title, card.company].filter(Boolean).join(' · ') || 'Digital business card'}</p>
          <p className="dashboard-slug">/c/{card.slug}</p>
          <a className="button button-secondary edit-card-link" href={`/dashboard/cards/${card.id}/edit`}>Edit card<span className="sr-only"> for {card.display_name}</span></a>
          <Link className="card-public-link" href={`/dashboard/cards/${card.id}/analytics`} prefetch={false}>View analytics<span className="sr-only"> for {card.display_name}</span></Link>
          {listFresh && card.is_published && !card.effective_archived ? <Link className="card-public-link" href={`/c/${encodeURIComponent(card.slug)}`} prefetch={false}>View public card <span aria-hidden="true">↗</span><span className="sr-only"> for {card.display_name}</span></Link> : <p className="card-private-note">{listFresh ? 'Only visible to you' : 'Public status not yet refreshed'}</p>}
          {listFresh && appleWallet && card.is_published && !card.effective_archived && <AppleWalletAction origin={origin} cardId={card.id} cardName={card.display_name} badge={walletBadge} onExpired={recheck} />}
          <div className="dashboard-card-actions">
            {card.effective_archived ? <>
              <button type="button" className="button button-secondary" disabled={pending || !listFresh || restoreFull}
                aria-describedby={restoreFull ? 'active-card-allowance' : undefined}
                onClick={event => changeArchive(card, false, event.currentTarget)}>Restore<span className="sr-only"> {card.display_name}</span></button>
              {canSwap && <button type="button" className="button button-secondary" disabled={pending || !listFresh}
                onClick={event => openSwap(card, event.currentTarget)}>{recoveryCard === card.id ? 'Choose an active card to swap' : 'Swap'}<span className="sr-only"> to restore {card.display_name}</span></button>}
              {account?.cards.non_archived === 0 && <p className="field-hint">No active cards are available to swap.</p>}
              {card.is_published && <p className="field-hint">Returns to public availability when restored, if eligible.</p>}
            </> : <button type="button" className="button button-secondary" disabled={pending || !listFresh}
              onClick={event => changeArchive(card, true, event.currentTarget)}>Archive<span className="sr-only"> {card.display_name}</span></button>}
          </div>
        </li>)}</ul>
        <nav className="dashboard-pagination" aria-label="Card pages"><button className="button button-secondary" disabled={pending || loading || page <= 1} onClick={() => load(page - 1)}>Previous</button><p role="status">Page {result.meta.current_page} of {result.meta.last_page}</p><button className="button button-secondary" disabled={pending || loading || page >= result.meta.last_page} onClick={() => load(page + 1)}>Next</button></nav></>}
    </main>
    <footer className="account-footer">A simple way to stay connected.</footer>
    {modal}
    {incoming && <SwapCardDialog origin={origin} incoming={incoming} pending={pending} onClose={closeSwap} onExpired={recheck}
      onSwap={outgoing => exchange(outgoing, incoming)} />}
  </div>;
}
