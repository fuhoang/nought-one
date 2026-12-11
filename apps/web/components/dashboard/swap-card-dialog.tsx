'use client';

import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { ApiError } from '@/lib/browser-api';
import { getCards, type CardPage, type CardSummary } from '@/lib/cards';

export function SwapCardDialog({ origin, incoming, pending, onClose, onSwap, onExpired }: {
  origin: string;
  incoming: CardSummary;
  pending: boolean;
  onClose: () => void;
  onSwap: (outgoing: CardSummary) => void;
  onExpired: () => void;
}) {
  const dialog = useRef<HTMLDialogElement>(null);
  const title = useId();
  const help = useId();
  const [page, setPage] = useState(1);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<CardPage | null>(null);
  const [failed, setFailed] = useState(false);
  const [selected, setSelected] = useState<CardSummary | null>(null);

  useEffect(() => { dialog.current?.showModal(); }, []);
  useEffect(() => {
    const request = new AbortController();
    getCards(origin, page, request.signal, 'active').then(data => {
      if (request.signal.aborted) return;
      if (page > data.meta.last_page) { setPage(data.meta.last_page); return; }
      setResult(data);
    }).catch(error => {
      if (request.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) onExpired();
      else setFailed(true);
    });
    return () => request.abort();
  }, [origin, page, attempt, onExpired]);

  function navigate(nextPage: number) {
    setResult(null);
    setFailed(false);
    setPage(nextPage);
    setAttempt(value => value + 1);
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (selected && result && !pending) onSwap(selected);
  }

  const candidates = result?.data.filter(card => card.id !== incoming.id && !card.effective_archived) ?? [];
  return <dialog ref={dialog} className="editor-dialog swap-card-dialog" aria-labelledby={title} aria-describedby={help}
    onCancel={event => { event.preventDefault(); if (!pending) onClose(); }}>
    <h2 id={title}>Restore {incoming.display_name} by swapping</h2>
    <p id={help}>Choose an active card to archive. Both cards keep their content, settings, analytics and publication settings. The exchange itself doesn’t add an active card.</p>
    <form onSubmit={submit} aria-busy={pending || (!result && !failed)}>
      {failed ? <div role="alert"><p>We couldn’t load cards to swap.</p><button type="button" className="button button-secondary" onClick={() => navigate(page)}>Retry candidates</button></div>
        : !result ? <p role="status">Loading active cards…</p>
        : <><fieldset className="swap-candidates" disabled={pending}><legend>Card to archive</legend>
          {candidates.length === 0 && <p>{result.meta.total === 0 ? 'No active cards are available to swap.' : 'No candidates on this page. Check another page.'}</p>}
          {candidates.map(card => <label key={card.id} className="swap-candidate">
            <input type="radio" name="outgoing-card" checked={selected?.id === card.id} onChange={() => setSelected(card)} />
            <span><strong>{card.display_name}</strong><br />/c/{card.slug} · {card.is_published ? 'Published' : 'Unpublished'}
              {[card.job_title, card.company].filter(Boolean).length > 0 && <><br />{[card.job_title, card.company].filter(Boolean).join(' · ')}</>}
            </span>
          </label>)}
        </fieldset>
        {result.meta.last_page > 1 && <nav className="dashboard-pagination" aria-label="Swap candidate pages">
          <button type="button" className="button button-secondary" disabled={page <= 1 || pending} onClick={() => navigate(page - 1)}>Previous</button>
          <p role="status">Page {page} of {result.meta.last_page}</p>
          <button type="button" className="button button-secondary" disabled={page >= result.meta.last_page || pending} onClick={() => navigate(page + 1)}>Next</button>
        </nav>}</>}
      {selected && <p role="status"><strong>{selected.display_name}</strong> (/c/{selected.slug}) will be archived and won’t be publicly available.
        {' '}<strong>{incoming.display_name}</strong> will be restored and may become publicly available if it is published when the swap is processed.</p>}
      <div className="editor-actions">
        <button autoFocus type="button" className="button button-secondary" disabled={pending} onClick={onClose}>Cancel</button>
        <button className="button button-primary" disabled={!selected || !result || pending}>{pending ? 'Swapping…' : 'Swap cards'}</button>
      </div>
    </form>
  </dialog>;
}
