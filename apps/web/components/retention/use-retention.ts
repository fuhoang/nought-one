import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError } from '@/lib/browser-api';
import type { CardSummary } from '@/lib/cards';
import { getEntitlements, type AccountEntitlements } from '@/lib/entitlements';
import { getRetention, getRetentionCard, pairs, putRetention, samePairs, type Pair, type Retention } from '@/lib/retention';
import { useEditorOperation } from '../editor/editor-operation';
import { atTransitionExpiry } from '@/lib/transition-expiry';

type Detail = CardSummary | 'missing' | 'failed';
type Model = {
  baseline: Pair[];
  draft: Pair[];
  latest: Retention | null;
  account: AccountEntitlements | null;
  conflict: boolean;
  details: Record<string, Detail>;
};
type Submission = { baseline: Pair[]; desired: Pair[]; outcome: 'pending' | 'uncertain' };

export function invalidChoices(model: Model) {
  return model.draft.filter(pair => {
    if (model.baseline.some(saved => saved.slot === pair.slot && saved.card_id === pair.card_id)) return false;
    const detail = model.details[pair.card_id];
    return !detail || typeof detail === 'string' || detail.effective_archived;
  });
}

export function useRetention(origin: string, authority: AbortSignal, locked: boolean, onUnauthorized: () => void) {
  const [model, setModel] = useState<Model>({ baseline: [], draft: [], latest: null, account: null, conflict: false, details: {} });
  const current = useRef(model);
  const [checking, setChecking] = useState(true);
  const [warning, setWarning] = useState('');
  const [feedback, setFeedback] = useState('');
  const [message, setMessage] = useState('');
  const [version, setVersion] = useState(0);
  const [retryUntil, setRetryUntil] = useState(0);
  const [retryBlocked, setRetryBlocked] = useState(false);
  const [uncertain, setUncertain] = useState(false);
  const read = useRef<{ controller: AbortController; promise: Promise<boolean> } | null>(null);
  const permit = useRef<object | null>(null);
  const deadline = useRef<number | null>(null);
  const transitionRetry = useRef<string | null>(null);
  const submission = useRef<Submission | null>(null);
  const requireReview = useRef(false);
  const feedbackTarget = useRef<HTMLDivElement>(null);
  const dirty = !samePairs(model.baseline, model.draft);
  const allowed = !locked && !checking && !warning && !!model.account?.enforcement_enabled && !!model.latest?.can_update;
  const { busy, begin, finish } = useEditorOperation(authority, !allowed || retryBlocked);

  const update = useCallback((apply: (value: Model) => Model) => {
    current.current = apply(current.current);
    setModel(current.current);
  }, []);

  const invalidate = useCallback(() => {
    permit.current = null;
    read.current?.controller.abort();
    read.current = null;
  }, []);

  const refresh = useCallback((replace = false): Promise<boolean> => {
    if (locked || authority.aborted) return Promise.resolve(false);
    if (read.current && !replace) return read.current.promise;
    invalidate();
    const controller = new AbortController();
    const signal = AbortSignal.any([controller.signal, authority]);
    setChecking(true);
    setUncertain(submission.current?.outcome === 'uncertain');
    setWarning('');

    async function load() {
      try {
        const [initial, account] = await Promise.all([getRetention(origin, signal), getEntitlements(origin, signal)]);
        let latest = initial;
        if (signal.aborted) return false;
        const details: Record<string, Detail> = {};
        if (account.enforcement_enabled) {
          const savedIds = latest.selections.map(pair => pair.card_id);
          const ids = new Set([...savedIds, ...current.current.draft.map(pair => pair.card_id)]);
          await Promise.all([...ids].map(async id => {
            try {
              details[id] = await getRetentionCard(origin, id, signal);
            } catch (error) {
              if (signal.aborted) return;
              if (error instanceof ApiError && error.status === 401) { onUnauthorized(); return; }
              details[id] = error instanceof ApiError && error.status === 404 ? 'missing' : 'failed';
            }
          }));
          if (signal.aborted) return false;
          // At most one additional snapshot per refresh. A lookup is not authority to remove a pair.
          if (savedIds.some(id => details[id] === 'missing')) latest = await getRetention(origin, signal);
        }
        if (signal.aborted) return false;
        const saved = pairs(latest.selections);
        const previous = submission.current;
        const recover = previous && previous.outcome === 'uncertain';
        if (recover) {
          submission.current = null;
          setUncertain(false);
        }
        const matched = recover && samePairs(saved, previous.desired);
        const conflict = requireReview.current || (recover && !matched && !samePairs(saved, previous.baseline));
        requireReview.current = false;
        update(value => {
          const edited = !samePairs(value.baseline, value.draft);
          const adopt = !conflict && (matched || (!edited && !value.conflict));
          return {
            latest, account, details, baseline: adopt ? saved : value.baseline, draft: adopt ? saved : value.draft,
            conflict: !adopt && (conflict || value.conflict || !samePairs(saved, value.baseline)),
          };
        });
        if (matched) {
          setFeedback('');
          setMessage('Your current saved preferences match the choices you submitted.');
        } else if (recover && !conflict) {
          setFeedback('Your saved preferences are unchanged. Review your choices before trying again.');
        }
        const expires = account.transition.expires_at;
        deadline.current = account.enforcement_enabled && (account.transition.status === 'active' || account.transition.status === 'scheduled') && expires
          ? Date.parse(expires) : null;
        // If the server still reports active after the local deadline, it is authoritative.
        // One bounded follow-up is scheduled below, rather than looping on a skewed clock.
        if (deadline.current !== null && deadline.current <= Date.now()) deadline.current = null;
        if (account.enforcement_enabled && latest.can_update) permit.current = {};
        setVersion(value => value + 1);
        return true;
      } catch (error) {
        if (signal.aborted) return false;
        if (error instanceof ApiError && error.status === 401) onUnauthorized();
        else setWarning(submission.current?.outcome === 'uncertain'
          ? 'The save outcome is still unconfirmed. Refresh before trying again.'
          : 'Couldn’t refresh retention information. Saving is paused until you refresh.');
        return false;
      } finally {
        if (!signal.aborted && read.current?.controller === controller) {
          setChecking(false);
          read.current = null;
        }
      }
    }

    const promise = load();
    read.current = { controller, promise };
    return promise;
  }, [authority, invalidate, locked, onUnauthorized, origin, update]);

  useEffect(() => {
    if (locked || authority.aborted) return;
    // An abandoned dispatched write may have reached the server.
    if (submission.current) submission.current.outcome = 'uncertain';
    let frame = 0;
    function resume() {
      if (document.visibilityState !== 'visible') return;
      invalidate();
      setChecking(true);
      if (!frame) frame = requestAnimationFrame(() => { frame = 0; void refresh(); });
    }
    const initial = window.setTimeout(() => { void refresh(); }, 0);
    window.addEventListener('focus', resume);
    window.addEventListener('pageshow', resume);
    document.addEventListener('visibilitychange', resume);
    return () => {
      cancelAnimationFrame(frame);
      window.clearTimeout(initial);
      invalidate();
      window.removeEventListener('focus', resume);
      window.removeEventListener('pageshow', resume);
      document.removeEventListener('visibilitychange', resume);
    };
  }, [authority, invalidate, locked, refresh]);

  useEffect(() => {
    const transition = model.account?.transition;
    if (locked || !model.account?.enforcement_enabled || !transition?.expires_at
      || (transition.status !== 'active' && transition.status !== 'scheduled')) return;
    const expiry = transition.expires_at;
    const deadline = Date.parse(expiry);
    if (deadline > Date.now()) return atTransitionExpiry(deadline, () => { void refresh(true); });
    if (transitionRetry.current === expiry) return;
    const timer = window.setTimeout(() => {
      transitionRetry.current = expiry;
      void refresh(true);
    }, 30_000);
    return () => window.clearTimeout(timer);
  }, [locked, model.account, refresh]);

  useEffect(() => {
    if (!retryBlocked) return;
    const remaining = retryUntil - Date.now();
    const timer = window.setTimeout(() => setRetryBlocked(false), Math.max(0, remaining));
    return () => window.clearTimeout(timer);
  }, [retryBlocked, retryUntil]);

  function edit(draft: Pair[], detail?: CardSummary) {
    if (authority.aborted || busy || !allowed || !permit.current) return;
    update(value => ({ ...value, draft: pairs(draft), details: detail ? { ...value.details, [detail.id]: detail } : value.details }));
    setMessage('');
    setFeedback('');
  }

  function acknowledge(keepDraft: boolean) {
    if (authority.aborted || busy || checking) return;
    update(value => {
      if (!value.latest) return value;
      const baseline = pairs(value.latest.selections);
      return { ...value, baseline, draft: keepDraft ? value.draft : baseline, conflict: false };
    });
    setFeedback('');
    setMessage(keepDraft ? 'Latest saved preferences reviewed. Save to apply your choices.' : 'Showing current saved preferences.');
  }

  async function save() {
    if (!dirty || model.conflict || invalidChoices(model).length || submission.current) return;
    const operation = begin();
    if (!operation) return;
    setFeedback('');
    setMessage('');
    let focus = false;
    try {
      const valid = await refresh();
      if (!operation.isCurrent()) return;
      const value = current.current;
      if (!valid || value.conflict || !permit.current || invalidChoices(value).length) {
        if (valid && !value.conflict && permit.current) setFeedback('Some choices are no longer eligible. Review them before saving.');
        focus = true;
        return;
      }
      const token = permit.current;
      const attempted: Submission = { baseline: value.baseline, desired: value.draft, outcome: 'pending' };
      submission.current = attempted;
      const saved = await putRetention(origin, attempted.baseline, attempted.desired, () =>
        operation.isCurrent() && permit.current === token && (deadline.current === null || Date.now() < deadline.current));
      if (!operation.isCurrent()) return;
      submission.current = null;
      update(model => ({ ...model, latest: saved, baseline: pairs(saved.selections), draft: pairs(saved.selections), conflict: false }));
      setMessage('Retention preferences saved.');
      await refresh(true);
    } catch (error) {
      if (!operation.isCurrent()) return;
      focus = true;
      const status = error instanceof ApiError ? error.status : 0;
      if ((status === 0 && !(error instanceof DOMException && error.name === 'AbortError')) || status >= 500) {
        if (submission.current) submission.current.outcome = 'uncertain';
        setFeedback('We couldn’t confirm the save. Checking your saved preferences…');
        await refresh(true);
      } else {
        submission.current = null;
        if (status === 401) onUnauthorized();
        else if (status === 409) {
          requireReview.current = true;
          update(value => ({ ...value, conflict: true }));
          await refresh(true);
        } else if (status === 403 || status === 422) {
          setFeedback(status === 403 ? 'Retention preferences can’t be updated right now.' : 'Some choices are no longer eligible. Review your selections before trying again.');
          await refresh(true);
        } else if (status === 429 && error instanceof ApiError) {
          setRetryUntil(Date.now() + error.retryAfter * 1000);
          setRetryBlocked(true);
          setFeedback('Too many requests. Wait before trying again.');
        } else if (status === 419) {
          permit.current = null;
          setFeedback('Your secure session changed. Refresh before trying again.');
          await refresh(true);
        } else {
          setFeedback('Permission changed before the request could be sent. Review your choices before saving again.');
          await refresh();
        }
      }
    } finally {
      if (finish(operation) && focus) requestAnimationFrame(() => {
        if (operation.canReport()) feedbackTarget.current?.focus();
      });
    }
  }

  return { model, dirty, checking, warning, feedback, message, version, allowed, busy, retryBlocked, feedbackTarget, refresh, edit, acknowledge, save, uncertain };
}
