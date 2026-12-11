'use client';

import { useEffect, useId, useRef, useState } from 'react';
import { ApiError } from '@/lib/browser-api';
import type { CardPage, CardSummary } from '@/lib/cards';
import { getRetentionCandidates, type Pair, type Slot } from '@/lib/retention';

export function RetentionCandidates({ origin, slot, draft, version, disabled, authority, onExpired, onChoose, onClose }: {
  origin: string; slot: Slot; draft: Pair[]; version: number; disabled: boolean; authority: AbortSignal;
  onExpired: () => void; onChoose: (card: CardSummary) => void; onClose: () => void;
}) {
  const [page, setPage] = useState(1);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<{ page: number; attempt: number; version: number; data: CardPage | null } | null>(null);
  const heading = useRef<HTMLHeadingElement>(null);
  const title = useId();
  useEffect(() => { heading.current?.focus(); }, [slot]);
  useEffect(() => {
    const controller = new AbortController();
    const signal = AbortSignal.any([controller.signal, authority]);
    getRetentionCandidates(origin, page, signal).then(data => {
      if (signal.aborted) return;
      if (page > data.meta.last_page) return setPage(Math.max(1, data.meta.last_page));
      setResult({ page, version, attempt, data });
    }).catch(error => {
      if (signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) onExpired();
      else setResult({ page, version, attempt, data: null });
    });
    return () => controller.abort();
  }, [origin, page, attempt, version, authority, onExpired]);
  const current = result?.page === page && result.version === version && result.attempt === attempt ? result : null;
  const data = current?.data;
  return <section className="editor-section retention-candidates" aria-labelledby={title}>
    <h2 id={title} ref={heading} tabIndex={-1}>Choose for priority {slot}</h2>
    {!current ? <p role="status">Loading active cards…</p>
      : !data ? <div role="alert"><p>Couldn’t load active cards.</p><button className="button button-secondary" onClick={() => setAttempt(value => value + 1)}>Retry cards</button></div>
      : data.data.length === 0 ? <p>No active cards are available to select.</p>
      : <ul className="retention-card-list">{data.data.map(card => {
        const assigned = draft.find(pair => pair.card_id === card.id);
        return <li key={card.id}>
          <div><strong>{card.display_name}</strong><p className="field-hint">/{card.slug} · {card.is_published ? 'Published' : 'Draft or unpublished'}</p></div>
          <button className="button button-secondary" disabled={disabled || card.effective_archived || !!assigned}
            aria-label={`Select ${card.display_name} (/${card.slug}) for priority ${slot}`}
            onClick={() => { if (!authority.aborted) onChoose(card); }}>
            {assigned ? `In priority ${assigned.slot}` : card.effective_archived ? 'Ineligible' : 'Select'}
          </button>
        </li>;
      })}</ul>}
    {data && data.meta.last_page > 1 && <nav className="retention-actions" aria-label="Candidate pages">
      <button className="button button-secondary" disabled={page === 1} onClick={() => setPage(page - 1)}>Previous page</button>
      <p role="status">Page {page} of {data.meta.last_page}</p>
      <button className="button button-secondary" disabled={page >= data.meta.last_page} onClick={() => setPage(page + 1)}>Next page</button>
    </nav>}
    <button className="button button-secondary" onClick={onClose}>Close card selection</button>
  </section>;
}
