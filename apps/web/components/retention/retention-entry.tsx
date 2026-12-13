'use client';

import { useEffect, useState } from 'react';
import { ApiError } from '@/lib/browser-api';
import { getRetention } from '@/lib/retention';
import type { AccountEntitlements } from '@/lib/entitlements';

export function RetentionEntry({ origin, account, onExpired, editOnly = false }: { origin: string; account: AccountEntitlements; onExpired: () => void; editOnly?: boolean }) {
  const [result, setResult] = useState<{ account: AccountEntitlements; attempt: number; state: 'editable' | 'saved' | 'hide' | 'error' }>();
  const [attempt, setAttempt] = useState(0);
  const state = result?.account === account && result.attempt === attempt ? result.state : 'reading';
  useEffect(() => {
    const request = new AbortController();
    getRetention(origin, request.signal).then(result => {
      if (!request.signal.aborted) setResult({ account, attempt, state: result.can_update ? 'editable' : result.selections.length ? 'saved' : 'hide' });
    }).catch(error => {
      if (request.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) onExpired();
      else setResult({ account, attempt, state: 'error' });
    });
    return () => request.abort();
  }, [origin, account, onExpired, attempt]);

  if (state === 'error') return <div className="form-feedback"><p role="status">Retention preferences could not be checked.</p>
    <button className="button button-secondary" onClick={() => setAttempt(value => value + 1)}>Retry retention check</button></div>;
  if (state === 'editable' || (state === 'saved' && !editOnly)) return <a className="button button-secondary" href="/dashboard/retention">Retention preferences</a>;
  return null;
}
