'use client';

import Image from 'next/image';
import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { ApiError, apiRequest } from '@/lib/browser-api';

type DownloadState = 'idle' | 'loading' | 'submitted' | 'error';

export function AppleWalletAction({ origin, cardId, cardName, badge, onExpired }: {
  origin: string;
  cardId: string;
  cardName: string;
  badge: boolean;
  onExpired: () => void;
}) {
  const [state, setState] = useState<DownloadState>('idle');
  const [error, setError] = useState('');
  const request = useRef<AbortController | null>(null);
  const tokenInput = useRef<HTMLInputElement>(null);
  const helpId = useId();
  useEffect(() => () => request.current?.abort(), []);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (request.current) return;

    const form = event.currentTarget;
    const controller = new AbortController();
    request.current = controller;
    setState('loading');
    try {
      const result = await apiRequest<{ token: string }>(origin, '/api/v1/wallet/apple/form-token', { signal: controller.signal });
      if (controller.signal.aborted || !tokenInput.current) return;
      if (typeof result?.token !== 'string' || !result.token) throw new Error('Missing Wallet form token.');
      tokenInput.current.value = result.token;
      try {
        form.submit();
      } finally {
        tokenInput.current.value = '';
      }
      setState('submitted');
    } catch (failure) {
      if (controller.signal.aborted) return;
      if (failure instanceof ApiError && failure.status === 401) {
        setError('Your session has ended. Sign in again to download your pass.');
        onExpired();
      } else {
        setError('We couldn’t start the Wallet download. Please try again.');
      }
      setState('error');
    } finally {
      request.current = null;
    }
  }

  return <form
    action={`${origin}/api/v1/cards/${encodeURIComponent(cardId)}/wallet/apple`}
    method="post"
    onSubmit={submit}
    className="wallet-action"
    aria-busy={state === 'loading'}
  >
    <input ref={tokenInput} type="hidden" name="_token" />
    <button
      type="submit"
      className={badge ? 'wallet-badge' : 'button button-secondary'}
      disabled={state === 'loading'}
      aria-label={`Add to Apple Wallet for ${cardName}`}
      aria-describedby={helpId}
    >
      {badge
        ? <Image src="/wallet/add-to-apple-wallet.svg" alt="" width={120} height={40} unoptimized />
        : 'Add to Apple Wallet'}
    </button>
    <p id={helpId} className="card-private-note">Saved passes don’t update automatically. Add a new pass after changing your card.</p>
    {state === 'loading' && <p role="status">Preparing your Wallet pass…</p>}
    {state === 'submitted' && <p role="status">Follow your browser’s prompt to open the pass, or try again.</p>}
    {state === 'error' && <p role="alert">{error}</p>}
  </form>;
}
