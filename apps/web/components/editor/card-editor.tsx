'use client';
/* eslint-disable @next/next/no-location-assign-relative-destination -- Document navigation ensures beforeunload covers editor exits, including browser Back. */
import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { apiRequest, ApiError } from '@/lib/browser-api';
import { cardPath, hasArchiveStatus, profileDraft, profileFields, type Card, type CardAsset, type CardLink, type ProfileDraft } from '@/lib/cards';
import { useConfirmation } from './confirm-dialog';
import { LinksEditor } from './links-editor';
import { useEditorOperation, type EditorOperation } from './editor-operation';
import { AssetsEditor } from './assets-editor';
import { editorAppearanceOf, effectivePreview, type EditorAppearance } from '@/lib/card-appearance';
import { AppearanceEditor } from './appearance-editor';
import { CardPreview } from './card-preview';
import { cardQuotaMessage, isCardQuotaConflict, useEntitlements } from '@/lib/entitlements';

export type PanelProps = { origin: string; cardId: string; onUnauthorized: () => void };
export function errorMessage(error: unknown, onUnauthorized: () => void) {
  if (error instanceof ApiError && error.status === 401) onUnauthorized();
  if (error instanceof ApiError && error.status === 404) return 'This card or item is unavailable. It may have been deleted or belong to another account.';
  if (error instanceof ApiError && Object.keys(error.fields).length) return Object.values(error.fields).flat().join(' ');
  return error instanceof Error ? error.message : 'The change could not be saved. Please try again.';
}
export function CardEditor({ origin, site, id, locked, authority, onUnauthorized }: { origin: string; site: string; id?: string; locked: boolean; authority: AbortSignal; onUnauthorized: () => void }) {
  const [card, setCard] = useState<Card | null>(null);
  const [quotaRejected, setQuotaRejected] = useState(false);
  const [statusCheck, setStatusCheck] = useState<'ready' | 'checking' | 'error'>('ready');
  const [statusError, setStatusError] = useState('');
  const statusRequest = useRef<AbortController | null>(null);
  const statusPending = useRef(false);
  const resumeStatus = useRef<(() => void) | null>(null);
  const wasLocked = useRef(locked);
  const { state: entitlement, refresh: refreshEntitlements } = useEntitlements(origin, onUnauthorized, !id && !locked);
  const creationBlocked = !id && (entitlement.status === 'ready' ? !entitlement.data.cards.can_create : quotaRejected);
  const publiclyPublished = statusCheck === 'ready' && card?.is_published && !card.effective_archived;
  const mayHavePublicUrl = !!card && (statusCheck !== 'ready' || (card.is_published && !card.effective_archived));
  const [draft, setDraft] = useState<ProfileDraft>(profileDraft());
  const [saved, setSaved] = useState<ProfileDraft>(profileDraft());
  const [appearance, setAppearance] = useState<EditorAppearance>(editorAppearanceOf());
  const [savedAppearance, setSavedAppearance] = useState<EditorAppearance>(editorAppearanceOf());
  const [assetVersion, setAssetVersion] = useState(0);
  const updateLinks = useCallback((links: CardLink[]) => setCard(previous => previous && { ...previous, links }), []);
  const updateAssets = useCallback((assets: CardAsset[]) => { setCard(previous => previous && { ...previous, assets }); setAssetVersion(value => value + 1); }, []);
  const [loading, setLoading] = useState(!!id);
  const [loadError, setLoadError] = useState('');
  const [attempt, setAttempt] = useState(0);
  const { busy, active, begin: beginOperation, finish: finishOperation } = useEditorOperation(authority, locked);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [fields, setFields] = useState<Record<string, string[]>>({});
  const [dirtyParts, setDirtyParts] = useState<Record<string, boolean>>({});
  const markDirty = useCallback((key: string, value: boolean) => setDirtyParts(previous => previous[key] === value ? previous : { ...previous, [key]: value }), []);
  const profileDirty = JSON.stringify(draft) !== JSON.stringify(saved);
  const appearanceDirty = JSON.stringify(appearance) !== JSON.stringify(savedAppearance);
  const dirty = profileDirty || appearanceDirty || Object.values(dirtyParts).some(Boolean);
  const allowLeave = useRef(false);
  const feedback = useRef<HTMLParagraphElement>(null);
  const { confirm, modal } = useConfirmation(locked, authority);
  useEffect(() => {
    function warn(event: BeforeUnloadEvent) { if ((dirty || active.current?.isCurrent()) && !allowLeave.current) { event.preventDefault(); event.returnValue = ''; } }
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty, active]);
  const cardId = card?.id;
  useEffect(() => {
    if (!id || id === cardId || locked || authority.aborted) return;
    const controller = new AbortController();
    const request = /^[a-f0-9-]{36}$/i.test(id)
      ? apiRequest<{ data: Card }>(origin, `/api/v1/cards/${id}`, { signal: controller.signal })
      : Promise.reject(new ApiError(404, 'This card is unavailable.'));
    request.then(({ data }) => {
      if (controller.signal.aborted || authority.aborted) return;
      setCard(data); setDraft(profileDraft(data)); setSaved(profileDraft(data)); setAppearance(editorAppearanceOf(data)); setSavedAppearance(editorAppearanceOf(data)); setLoadError(''); setLoading(false);
    }).catch(error => {
      if (controller.signal.aborted || authority.aborted) return;
      setLoadError(errorMessage(error, onUnauthorized)); setLoading(false);
    });
    return () => controller.abort();
  }, [origin, id, cardId, locked, authority, attempt, onUnauthorized]);
  const refreshStatus = useCallback(function drainStatus() {
    if (!id || id !== cardId || locked || authority.aborted || active.current?.isCurrent() || statusRequest.current) return;
    if (!statusPending.current) return;
    statusPending.current = false;
    const request = new AbortController();
    statusRequest.current = request;
    setStatusCheck('checking');
    setStatusError('');
    apiRequest<{ data: Card }>(origin, cardPath(id), { signal: request.signal }).then(response => {
      if (request.signal.aborted || authority.aborted) return;
      const status = response?.data;
      if (!hasArchiveStatus(status, id)) throw new Error('Invalid card status');
      setCard(previous => previous?.id === id ? {
        ...previous, archived_at: status.archived_at, effective_archived: status.effective_archived, is_published: status.is_published,
        can_remove_promotional_branding: status.can_remove_promotional_branding,
        can_use_premium_appearance: status.can_use_premium_appearance,
        appearance_enforcement_enabled: status.appearance_enforcement_enabled,
        effective_appearance: status.effective_appearance,
      } : previous);
      setStatusCheck('ready');
    }).catch(failure => {
      if (request.signal.aborted || authority.aborted) return;
      if (failure instanceof ApiError && failure.status === 401) { statusPending.current = false; onUnauthorized(); return; }
      setStatusCheck('error');
      setStatusError(failure instanceof ApiError && failure.status === 404
        ? 'This card is no longer available. Your unsaved work is still here.'
        : 'We couldn’t check this card’s public status. Your unsaved work is still here.');
    }).finally(() => {
      if (statusRequest.current !== request) return;
      statusRequest.current = null;
      drainStatus();
    });
  }, [cardId, id, locked, authority, active, onUnauthorized, origin]);
  useEffect(() => {
    if (locked) { wasLocked.current = true; return; }
    if (!id || id !== cardId) return;
    let frame: number | null = null;
    const schedule = () => {
      if (frame !== null) return;
      frame = requestAnimationFrame(() => {
        frame = null;
        refreshStatus();
      });
    };
    const resume = () => {
      if (document.visibilityState !== 'visible') return;
      statusPending.current = true;
      schedule();
    };
    resumeStatus.current = schedule;
    if (wasLocked.current) { wasLocked.current = false; resume(); }
    window.addEventListener('focus', resume);
    window.addEventListener('pageshow', resume);
    document.addEventListener('visibilitychange', resume);
    return () => {
      window.removeEventListener('focus', resume);
      window.removeEventListener('pageshow', resume);
      document.removeEventListener('visibilitychange', resume);
      if (frame !== null) cancelAnimationFrame(frame);
      resumeStatus.current = null;
      if (authority.aborted) wasLocked.current = true;
      statusPending.current = false;
      statusRequest.current?.abort();
      statusRequest.current = null;
    };
  }, [cardId, id, locked, authority, refreshStatus]);

  function begin() {
    const operation = beginOperation();
    if (!operation) return null;
    if (statusRequest.current) {
      statusPending.current = true;
      statusRequest.current.abort();
      statusRequest.current = null;
      setStatusCheck('error');
      setStatusError('Public status hasn’t been confirmed. Check it again before sharing.');
    }
    setError(''); setMessage(''); return operation;
  }
  function finish(operation: EditorOperation) {
    if (finishOperation(operation) && statusPending.current) resumeStatus.current?.();
  }
  function focusFeedback(operation: EditorOperation) {
    requestAnimationFrame(() => { if (operation.canReport()) feedback.current?.focus(); });
  }
  function fail(error: unknown, operation: EditorOperation) {
    if (!operation.isCurrent()) return;
    setError(errorMessage(error, onUnauthorized));
    if (error instanceof ApiError) setFields(error.fields);
    focusFeedback(operation);
  }
  async function save(event: FormEvent) {
    event.preventDefault();
    const operation = creationBlocked ? null : begin();
    if (!operation) return;
    setFields({});
    try {
      if (mayHavePublicUrl && draft.slug !== saved.slug && !await confirm('Change public URL?', 'The old link and previously shared QR codes will stop working. Save this new public URL?', 'Save new URL')) return;
      const payload = Object.fromEntries(profileFields.map(key => [key, ['slug', 'display_name'].includes(key) ? draft[key] : draft[key] || null]));
      const { data } = await apiRequest<{ data: Card }>(origin, card ? `/api/v1/cards/${card.id}` : '/api/v1/cards', { method: card ? 'PATCH' : 'POST', data: { ...payload, ...(card ? {} : { is_published: false, template_key: 'minimal' }) }, canDispatch: operation.isCurrent });
      if (!operation.isCurrent()) return;
      setStatusCheck('ready');
      setCard(previous => previous ? { ...data, links: previous.links, assets: previous.assets } : data); setDraft(profileDraft(data)); setSaved(profileDraft(data)); setMessage('Profile saved.');
      if (!card) { allowLeave.current = true; window.location.replace(`/dashboard/cards/${data.id}/edit`); }
    } catch (error) {
      if (!operation.isCurrent()) return;
      if (!id && isCardQuotaConflict(error)) {
        setQuotaRejected(true);
        refreshEntitlements();
        focusFeedback(operation);
      } else fail(error, operation);
    } finally { finish(operation); }
  }
  async function saveAppearance() {
    const operation = card && begin();
    if (!card || !operation) return;
    setFields({});
    try {
      const { remove_promotional_branding, template_key, theme_settings, qr_settings } = appearance;
      const brandingChanged = canRemoveBranding && remove_promotional_branding !== savedAppearance.remove_promotional_branding;
      const themeChanged = theme_settings.mode !== savedAppearance.theme_settings.mode || theme_settings.accent !== savedAppearance.theme_settings.accent;
      const { data } = await apiRequest<{ data: Card }>(origin, `/api/v1/cards/${card.id}`, {
        method: 'PATCH', data: {
          ...(template_key !== savedAppearance.template_key ? { template_key } : {}),
          ...(themeChanged ? { theme_settings } : {}),
          ...(JSON.stringify(qr_settings) !== JSON.stringify(savedAppearance.qr_settings) ? { qr_settings } : {}),
          ...(brandingChanged ? { remove_promotional_branding } : {}),
        },
        canDispatch: operation.isCurrent,
      });
      if (!operation.isCurrent()) return;
      setCard(previous => previous && { ...data, links: previous.links, assets: previous.assets });
      setStatusCheck('ready');
      const persisted = editorAppearanceOf(data);
      setAppearance(persisted); setSavedAppearance(persisted); setMessage('Appearance saved. Profile edits remain separate.');
    } catch (error) { fail(error, operation); } finally { finish(operation); }
  }
  async function publication() {
    const operation = card && begin();
    if (!card || !operation) return;
    try {
      const action = card.is_published ? 'Unpublish' : 'Publish';
      if (!await confirm(`${action} this card?`, card.is_published ? 'Your public card, contact download and public images will become unavailable.' : 'Your saved profile, visible links and images will become public. Unsaved profile and appearance edits will not be included.', action)) return;
      const { data } = await apiRequest<{ data: Card }>(origin, `/api/v1/cards/${card.id}`, { method: 'PATCH', data: { is_published: !card.is_published }, canDispatch: operation.isCurrent });
      if (!operation.isCurrent()) return;
      setCard(previous => previous && { ...previous, is_published: data.is_published, can_remove_promotional_branding: data.can_remove_promotional_branding, can_use_premium_appearance: data.can_use_premium_appearance, appearance_enforcement_enabled: data.appearance_enforcement_enabled, effective_appearance: data.effective_appearance, archived_at: data.archived_at, effective_archived: data.effective_archived });
      setStatusCheck('ready');
      setMessage(data.effective_archived ? 'Publication preference saved. This card is archived and not public.' : data.is_published ? 'Card published. Unsaved profile and appearance edits remain unsaved.' : 'Card unpublished.');
    } catch (error) { fail(error, operation); } finally { finish(operation); }
  }
  async function remove() {
    const operation = card && begin();
    if (!card || !operation) return;
    try {
      if (!await confirm('Delete this card?', 'This permanently deletes the card, its links and images. Unsaved edits will also be lost. This cannot be undone.', 'Delete card')) return;
      await apiRequest(origin, `/api/v1/cards/${card.id}`, { method: 'DELETE', canDispatch: operation.isCurrent });
      if (!operation.isCurrent()) return;
      statusPending.current = false;
      allowLeave.current = true; window.location.assign('/dashboard');
    } catch (error) { fail(error, operation); } finally { finish(operation); }
  }
  const canRemoveBranding = statusCheck === 'ready' && card?.can_remove_promotional_branding === true;
  const canUsePremium = statusCheck === 'ready' && card?.can_use_premium_appearance === true;
  const labels: Record<keyof ProfileDraft, string> = { display_name: 'Display name', slug: 'Public URL slug', job_title: 'Job title', company: 'Company', bio: 'Bio', phone: 'Phone', email: 'Contact email', website: 'Website', location: 'Location' };
  const limits: Partial<Record<keyof ProfileDraft, number>> = { display_name: 150, slug: 100, job_title: 150, company: 150, phone: 30, email: 255, website: 2048, location: 255 };
  return <div className="account-shell editor-shell">
    <header className="editor-header"><a className="account-brand" href="/dashboard">nought.one</a><a className="button button-secondary" href="/dashboard">Back to cards</a></header>
    <main className="editor-main">
      <p className="eyebrow">YOUR INTRODUCTION</p><h1>{id ? 'Edit your card.' : 'Make it yours.'}</h1>
      {loading ? <p role="status">Loading your card…</p> : loadError ? <section className="editor-section"><h2>Card unavailable</h2><p role="alert">{loadError}</p><button className="button button-secondary" onClick={() => { setLoading(true); setLoadError(''); setAttempt(value => value + 1); }}>Try again</button></section> : <>
        <p className="editor-intro">{card ? 'Edit your profile, links and images.' : 'Create an unpublished draft. Add links and images after saving.'}</p>
        <div className={card ? "customization-layout" : undefined}><div className="editor-workspace"><div className="editor-layout"><section className="editor-section" aria-labelledby="profile-heading">
          <h2 id="profile-heading">Profile</h2><p className="section-help">Profile edits are saved only when you select Save profile.</p>
          <form onSubmit={save} aria-busy={busy}><fieldset disabled={busy || locked}>
            <div className="profile-form-grid">{profileFields.map(key => <div className={`form-field ${key === 'bio' || key === 'slug' ? 'form-wide' : ''}`} key={key}>
              <label htmlFor={`profile-${key}`}>{labels[key]}{['display_name', 'slug'].includes(key) ? ' *' : ''}</label>
              {key === 'bio' ? <textarea id={`profile-${key}`} value={draft[key]} onChange={e => setDraft({ ...draft, [key]: e.target.value })} rows={4} aria-invalid={!!fields[key]} aria-describedby={fields[key] ? `${key}-error` : undefined} />
                : <input id={`profile-${key}`} value={draft[key]} onChange={e => setDraft({ ...draft, [key]: e.target.value })} required={['display_name', 'slug'].includes(key)} maxLength={limits[key]} type={key === 'email' ? 'email' : key === 'website' ? 'url' : key === 'phone' ? 'tel' : 'text'} pattern={key === 'slug' ? '[a-z0-9]+(-[a-z0-9]+)*' : key === 'website' ? 'https?://.+' : undefined} aria-invalid={!!fields[key]} aria-describedby={[key === 'slug' ? 'slug-help' : '', fields[key] ? `${key}-error` : ''].filter(Boolean).join(' ') || undefined} />}
              {key === 'slug' && <p id="slug-help" className="field-hint">Lowercase letters, numbers and single hyphens. Availability is checked when saving.<br /><span className="editor-url">{site}/c/{draft.slug || 'your-name'}</span></p>}
              {fields[key] && <p className="field-error" id={`${key}-error`}>{fields[key].join(' ')}</p>}
            </div>)}</div>
            {mayHavePublicUrl && draft.slug !== saved.slug && <p className="editor-notice">Changing this slug can replace your published URL. Existing links and QR codes may stop working.</p>}
            <div className="editor-actions"><button className="button button-primary" type="submit" disabled={creationBlocked} aria-describedby={creationBlocked ? 'editor-feedback' : undefined}>{busy ? 'Please wait…' : card ? 'Save profile' : 'Create draft'}</button><span className="field-hint">{profileDirty ? 'Unsaved profile changes' : card ? 'Profile up to date' : 'Not created yet'}</span></div>
          </fieldset></form>
        </section>
        <aside className="editor-section editor-publication" aria-label="Publication"><h2>{card && statusCheck !== 'ready' ? 'Public status not confirmed' : card?.effective_archived ? 'Archived' : publiclyPublished ? 'Published' : 'Unpublished'}</h2>
          {card && statusCheck === 'checking' && <p role="status">Checking public status…</p>}
          {card && statusCheck === 'error' && <><p role="alert">{statusError}</p><button type="button" className="button button-secondary" disabled={busy || locked} onClick={() => { statusPending.current = true; resumeStatus.current?.(); }}>Retry public status</button></>}
          {statusCheck === 'ready' && <p className="section-help">{card?.effective_archived ? 'This card is not public. You can still edit it and use the private preview.' : publiclyPublished ? 'Your saved card is publicly visible.' : 'Your card is private until you publish it.'}</p>}
          {card ? <>{statusCheck === 'ready' && !card.effective_archived && <><button className="button button-secondary" disabled={busy || locked} onClick={publication}>{card.is_published ? 'Unpublish card' : 'Publish card'}</button><p className="field-hint">Publication changes take effect immediately after confirmation.</p>
            {(profileDirty || appearanceDirty) && <p className="field-hint">Save your profile and appearance separately to include their latest changes.</p>}
            {publiclyPublished && <a className="button button-secondary" href={`/c/${encodeURIComponent(card.slug)}`} target="_blank" rel="noopener noreferrer">View public card (new tab)</a>}</>}
            <hr /><button className="button button-secondary" disabled={busy || locked} onClick={remove}>Delete card</button></> : <p className="field-hint">Save your draft to enable links, images and publication.</p>}
        </aside></div>
        <p ref={feedback} id="editor-feedback" tabIndex={-1} role="alert" className="editor-feedback">{error || (creationBlocked ? cardQuotaMessage : '')}</p><p role="status" className="editor-feedback">{message}</p>
        {!id && (creationBlocked || entitlement.status === 'error') && <>
          {entitlement.status === 'error' && <p role="status" className="field-hint">Card allowance is temporarily unavailable.</p>}
          <button className="button button-secondary" type="button" disabled={entitlement.status === 'loading'} onClick={refreshEntitlements}>{entitlement.status === 'loading' ? 'Checking allowance…' : 'Check card allowance again'}</button>
        </>}
        {card && <><AppearanceEditor showPremium={card.appearance_enforcement_enabled === true} supportsQrBranding={card.qr_settings !== undefined} canUsePremium={canUsePremium} canRemoveBranding={canRemoveBranding} draft={appearance} saved={savedAppearance} onChange={setAppearance} onSave={saveAppearance} disabled={busy || locked} fields={fields} /><LinksEditor onChange={updateLinks} origin={origin} cardId={card.id} initial={card.links} confirm={confirm} onUnauthorized={onUnauthorized} authority={authority} markDirty={markDirty} disabled={busy || locked} />
          <AssetsEditor onChange={updateAssets} origin={origin} cardId={card.id} initial={card.assets} markDirty={markDirty} confirm={confirm} onUnauthorized={onUnauthorized} authority={authority} disabled={busy || locked} /></>}
        </div>{card && <CardPreview hideBranding={canRemoveBranding && appearance.remove_promotional_branding} card={card} draft={draft} appearance={effectivePreview(appearance, canUsePremium)} dirty={profileDirty || appearanceDirty} origin={origin} assetVersion={assetVersion} onUnauthorized={onUnauthorized} />}</div>
      </>}
    </main><footer className="account-footer">A simple way to stay connected.</footer>{modal}
  </div>;
}
