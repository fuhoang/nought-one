'use client';

import { useCallback, useEffect, useState } from 'react';
import { ApiError, apiRequest } from './browser-api';

export type AccountEntitlements = {
  plan: 'free' | 'pro';
  enforcement_enabled: boolean;
  cards: {
    total: number;
    non_archived: number;
    archived: number;
    creation_limit: number;
    non_archived_limit: number;
    can_create: boolean;
  };
  transition: {
    status: 'none' | 'scheduled' | 'active' | 'expired';
    expires_at: string | null;
    notice_starts_at?: string;
  };
  features: Record<string, boolean>;
};

type EntitlementState =
  | { status: 'loading' | 'error' }
  | { status: 'ready'; data: AccountEntitlements };

export const cardQuotaMessage = 'You’ve reached your total card allowance. Archived cards count toward this limit.';

export function isCardQuotaConflict(error: unknown): boolean {
  return error instanceof ApiError && error.status === 409 && error.code === 'card_quota_exceeded';
}

function object(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function count(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
}

export async function getEntitlements(origin: string, signal: AbortSignal): Promise<AccountEntitlements> {
  const response = await apiRequest<unknown>(origin, '/api/v1/me/entitlements', { signal });
  if (object(response) && object(response.data)) {
    const { plan, enforcement_enabled, cards, transition, features } = response.data;
    if ((plan === 'free' || plan === 'pro') && typeof enforcement_enabled === 'boolean'
        && object(cards) && count(cards.total) && count(cards.non_archived) && count(cards.archived)
        && cards.total === cards.non_archived + cards.archived && count(cards.creation_limit)
        && count(cards.non_archived_limit) && typeof cards.can_create === 'boolean'
        && object(transition) && typeof transition.status === 'string'
        && ['none', 'scheduled', 'active', 'expired'].includes(transition.status)
        && (transition.expires_at === null || (typeof transition.expires_at === 'string' && Number.isFinite(Date.parse(transition.expires_at))))
        && object(features) && Object.values(features).every(flag => typeof flag === 'boolean')) {
      const account = response.data as AccountEntitlements;
      // Optional notice metadata must not invalidate otherwise usable allowances.
      const { notice_starts_at: start, ...current } = account.transition;
      if (typeof start === 'string' && current.expires_at && Date.parse(start) < Date.parse(current.expires_at)) {
        return account;
      }
      return { ...account, transition: current };
    }
  }
  throw new Error('Invalid entitlement response.');
}

export function useEntitlements(origin: string, onExpired: () => void, enabled = true) {
  const [attempt, setAttempt] = useState(0);
  const [state, setState] = useState<EntitlementState>({ status: 'loading' });
  const refresh = useCallback(() => {
    setState({ status: 'loading' });
    setAttempt(value => value + 1);
  }, []);

  useEffect(() => {
    if (!enabled) return;
    const request = new AbortController();
    getEntitlements(origin, request.signal).then(data => {
      if (!request.signal.aborted) setState({ status: 'ready', data });
    }).catch(error => {
      if (request.signal.aborted) return;
      if (error instanceof ApiError && error.status === 401) onExpired();
      else setState({ status: 'error' });
    });
    return () => request.abort();
  }, [origin, onExpired, attempt, enabled]);

  return { state, refresh };
}
