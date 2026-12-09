'use client';

import { useEffect, useRef, useState, type MouseEvent } from 'react';
import type { CardSummary } from '@/lib/cards';
import { samePairs, slots, type Pair, type Slot } from '@/lib/retention';
import { useConfirmation } from '../editor/confirm-dialog';
import { RetentionCandidates } from './retention-candidates';
import { TransitionSummary } from './transition-summary';
import { invalidChoices, useRetention } from './use-retention';

export function RetentionEditor({ origin, authority, locked, onUnauthorized }: {
  origin: string; authority: AbortSignal; locked: boolean; onUnauthorized: () => void;
}) {
  const state = useRetention(origin, authority, locked, onUnauthorized);
  const { model, dirty, allowed, busy, checking, warning, message, feedback, uncertain, retryBlocked, refresh, edit, acknowledge, save, version, feedbackTarget } = state;
  const { account, latest, draft, baseline, conflict, details } = model;
  const [choosing, setChoosing] = useState<Slot | null>(null);
  const trigger = useRef<HTMLButtonElement | null>(null);
  const conflictHeading = useRef<HTMLHeadingElement>(null);
  const allowLeave = useRef(false);
  const { confirm, modal } = useConfirmation(locked, authority);
  const invalid = invalidChoices(model);
  const controls = allowed && !busy && !conflict && !uncertain;

  useEffect(() => {
    function warn(event: BeforeUnloadEvent) {
      if (!allowLeave.current && (dirty || busy || uncertain)) {
        event.preventDefault();
        event.returnValue = '';
      }
    }
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty, busy, uncertain]);

  useEffect(() => {
    if (conflict && !locked && !authority.aborted) conflictHeading.current?.focus();
  }, [authority, conflict, locked]);

  async function leave(event: MouseEvent<HTMLAnchorElement>) {
    if (!dirty && !busy && !uncertain) return;
    event.preventDefault();
    const destination = event.currentTarget.href;
    if (await confirm('Leave retention preferences?', 'Unsaved choices will be discarded. A save already sent to the server might still complete.', 'Leave page') && !authority.aborted) {
      allowLeave.current = true;
      window.location.assign(destination);
    }
  }
  async function discard() {
    if (await confirm('Discard your draft?', 'Your saved preferences will not change.', 'Discard draft') && !authority.aborted) {
      acknowledge(false);
      setChoosing(null);
    }
  }
  function closeCandidates() {
    setChoosing(null);
    const button = trigger.current;
    requestAnimationFrame(() => { if (!authority.aborted) button?.focus(); });
  }
  function choose(card: CardSummary) {
    if (!choosing || !controls || card.effective_archived || draft.some(pair => pair.card_id === card.id)) return;
    edit([...draft.filter(pair => pair.slot !== choosing), { slot: choosing, card_id: card.id }], card);
    closeCandidates();
  }

  function cardName(pair: Pair) {
    const detail = details[pair.card_id];
    if (detail === 'missing') return `Card unavailable · ${pair.card_id.slice(0, 8)}`;
    if (!detail || detail === 'failed') return `Card details unavailable · ${pair.card_id.slice(0, 8)}`;
    return `${detail.display_name} (/${detail.slug})`;
  }

  return <div className="account-shell dashboard-shell">
    <header className="dashboard-header">
      <a className="account-brand" href="/dashboard" onClick={leave}>nought.one</a>
      <a className="button button-secondary" href="/dashboard" onClick={leave}>Back to cards</a>
    </header>
    <main className="dashboard-main retention-main">
      <div className="dashboard-heading"><h1>Retention preferences</h1></div>
      {warning && <div role="status" className="form-feedback"><p>{warning}</p><button className="button button-secondary" onClick={() => void refresh()}>Refresh information</button></div>}
      {account?.enforcement_enabled === false ? <section className="editor-section">
        <h2>Retention preferences unavailable</h2>
        <p>You can still manage and archive cards from your dashboard.</p>
      </section> : latest && account?.enforcement_enabled ? <>
        <TransitionSummary account={account} />
        <p>Choose up to two cards to prioritize if your active-card allowance is reduced. Priority 1 comes before Priority 2, and either slot can be empty.</p>
        <details className="retention-explanation"><summary>How cards are retained</summary>
          <p>Eligible saved choices come first, in slot order. A preferred draft can rank ahead of an unselected published card, but it remains private. For any remaining places, published cards come first, then older cards within each group. Card ID breaks an exact tie.</p>
          <p>Archived cards are excluded. Saving preferences does not directly publish, restore, or archive cards, but archive restrictions already due may be applied. Changing preferences cannot undo those restrictions. A preference does not guarantee public availability or increase creation capacity.</p>
        </details>
        {checking && <p role="status">Checking saved preferences and permission…</p>}
        {!latest.can_update && <p className="field-hint">You can view your saved choices, but retention updates aren’t available right now.</p>}
        <div ref={feedbackTarget} tabIndex={-1}>{feedback && <p role="alert">{feedback}</p>}</div>
        {message && <p role="status">{message}</p>}
        {dirty && !conflict && <details className="retention-explanation"><summary>Currently saved preferences</summary>
          <ol>{slots.map(slot => {
            const pair = latest.selections.find(item => item.slot === slot);
            return <li key={slot}>Priority {slot}: {pair ? cardName(pair) : 'Empty'}</li>;
          })}</ol>
        </details>}
        {conflict && <section className="editor-section" aria-labelledby="retention-conflict">
          <h2 ref={conflictHeading} id="retention-conflict" tabIndex={-1}>Review changed preferences</h2>
          <p role="status">Saved preferences changed elsewhere. Your draft has not been discarded.</p>
          <ol>{slots.map(slot => {
            const pair = latest.selections.find(item => item.slot === slot);
            return <li key={slot}>Priority {slot}: {pair ? cardName(pair) : 'Empty'}</li>;
          })}</ol>
          <div className="retention-actions">
            <button className="button button-secondary" disabled={busy || checking || !!warning} onClick={() => acknowledge(false)}>Use currently saved preferences</button>
            <button className="button button-secondary" disabled={busy || checking || !!warning} onClick={() => acknowledge(true)}>Review and keep my draft</button>
          </div>
        </section>}
        <div className="retention-slots">
          {slots.map(slot => {
            const pair = draft.find(item => item.slot === slot);
            const saved = pair && latest.selections.find(item => item.slot === slot && item.card_id === pair.card_id);
            const detail = pair && details[pair.card_id];
            const unavailable = pair && invalid.some(item => item.slot === slot);
            return <section className="editor-section retention-slot" key={slot} aria-labelledby={`retention-priority-${slot}`}>
              <h2 id={`retention-priority-${slot}`}>Priority {slot}</h2>
              <p>{pair ? cardName(pair) : 'No preference selected'}</p>
              {pair && <p className="field-hint">{saved ? 'Saved choice' : 'Unsaved choice'}
                {detail && typeof detail !== 'string' && (detail.is_published ? ' · Published intent' : ' · Draft or unpublished')}
                {saved?.eligible && ' · Eligible'}
                {saved?.eligible === false && ' · Ineligible while archived; you can keep it in this slot or remove it.'}
                {unavailable && ' · Eligibility could not be confirmed. Remove or replace this choice before saving.'}
              </p>}
              {pair && (detail === 'failed' || detail === 'missing' || !detail) && <button className="button button-secondary" disabled={checking} onClick={() => void refresh()}>Retry priority {slot} card details</button>}
              {latest.can_update && <div className="retention-actions">
                <button className="button button-secondary" disabled={!controls} onClick={event => { trigger.current = event.currentTarget; setChoosing(slot); }}>{pair ? 'Replace' : 'Choose'} priority {slot}</button>
                {pair && <button className="button button-secondary" disabled={!controls} onClick={() => edit(draft.filter(item => item.slot !== slot))}>Remove priority {slot}</button>}
              </div>}
            </section>;
          })}
        </div>
        {choosing && <RetentionCandidates key={choosing} origin={origin} slot={choosing} draft={draft} version={version} disabled={!controls} authority={authority} onExpired={onUnauthorized} onChoose={choose} onClose={closeCandidates} />}
        {(latest.can_update || dirty) && <div className="retention-actions">
          {latest.can_update && <>
            <button className="button button-secondary" disabled={!controls || !draft.length} onClick={() => edit([])}>Clear both preferences</button>
            <button className="button button-primary" disabled={!controls || retryBlocked || !dirty || invalid.length > 0 || !samePairs(baseline, latest.selections)} onClick={() => void save()}>{busy ? 'Saving…' : 'Save preferences'}</button>
          </>}
          {dirty && <button className="button button-secondary" disabled={busy || checking || !!warning || uncertain} onClick={() => void discard()}>Discard changes</button>}
          {dirty && <span role="status">Unsaved preferences</span>}
        </div>}
      </> : !warning && <p role="status">Loading retention preferences…</p>}
    </main>
    {modal}
  </div>;
}
