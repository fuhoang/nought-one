'use client';
import { accents, templates, appearanceOf, isCustomAccent, isPremiumTemplate, type EditorAppearance } from '@/lib/card-appearance';
import { defaultQrSettings } from '@/lib/qr-settings';

export function AppearanceEditor({ showPremium, supportsQrBranding, canUsePremium, canRemoveBranding, draft, saved, onChange, onSave, disabled, fields }: { showPremium: boolean; supportsQrBranding: boolean; canUsePremium: boolean; canRemoveBranding: boolean; draft: EditorAppearance; saved: EditorAppearance; onChange: (value: EditorAppearance) => void; onSave: () => void; disabled: boolean; fields: Record<string, string[]> }) {
  const dirty = JSON.stringify(draft) !== JSON.stringify(saved);
  const custom = isCustomAccent(draft.theme_settings.accent);
  const hasSavedPremium = isPremiumTemplate(saved.template_key) || isCustomAccent(saved.theme_settings.accent);
  const errors = ['template_key', 'theme_settings', 'theme_settings.mode', 'theme_settings.accent', 'remove_promotional_branding', 'qr_settings', 'qr_settings.foreground', 'qr_settings.background', 'qr_settings.include_logo'].flatMap(key => fields[key] ?? []);
  return <section className="editor-section appearance-editor" aria-labelledby="appearance-heading">
    <h2 id="appearance-heading" tabIndex={-1}>Appearance</h2>
    <p className="section-help">Try a new look in the preview. Select Save appearance to apply it. Profile edits are saved separately. On a published card, saved appearance changes are public immediately.</p>
    <button type="button" className="button button-secondary preview-jump" onClick={() => document.getElementById('preview-heading')?.focus()}>Show live preview</button>
    <form onSubmit={event => { event.preventDefault(); onSave(); }}>
      <fieldset disabled={disabled} aria-describedby={errors.length ? 'appearance-errors' : undefined}>
        {hasSavedPremium && !canUsePremium && <p className="field-hint">Your saved Pro appearance is inactive. The preview uses the Free fallback until Pro appearance is available again or you save a replacement.</p>}
        {showPremium && !canUsePremium && <p className="field-hint">Pro templates and custom accent colours are unavailable for this card right now.</p>}
        <fieldset className="appearance-group"><legend>Template</legend><div className="template-choices">{templates.filter(template => showPremium || !isPremiumTemplate(template.key)).map(template => <label className="template-choice" key={template.key}>
          <input type="radio" name="template" value={template.key} checked={draft.template_key === template.key} disabled={isPremiumTemplate(template.key) && !canUsePremium} onChange={() => onChange({ ...draft, template_key: template.key })} />
          <span><strong>{template.label}{isPremiumTemplate(template.key) ? ' (Pro)' : ''}</strong><span className="template-description">{template.description}</span></span>
        </label>)}</div></fieldset>
        <fieldset className="appearance-group"><legend>Appearance mode</legend><div className="appearance-options">{(['light', 'dark'] as const).map(mode => <label key={mode}><input type="radio" name="appearance-mode" checked={draft.theme_settings.mode === mode} onChange={() => onChange({ ...draft, theme_settings: { ...draft.theme_settings, mode } })} /><span>{mode === 'light' ? 'Light' : 'Dark'}</span></label>)}</div></fieldset>
        <fieldset className="appearance-group">
          <legend>Accent colour</legend>
          <div className="appearance-options">
            {accents.map(accent => <label key={accent}>
              <input type="radio" name="accent" checked={draft.theme_settings.accent === accent} onChange={() => onChange({ ...draft, theme_settings: { ...draft.theme_settings, accent } })} />
              <span className={`accent-swatch swatch-${accent}`} aria-hidden="true" />
              <span>{accent[0].toUpperCase() + accent.slice(1)}</span>
            </label>)}
            {showPremium && <label>
              <input type="radio" name="accent" checked={custom} disabled={!canUsePremium}
                onChange={() => onChange({ ...draft, theme_settings: { ...draft.theme_settings, accent: '#435366' } })} />
              Custom accent (Pro)
            </label>}
          </div>
          {showPremium && <label className="custom-accent-control">
              <input type="color" aria-label="Custom hex colour" value={custom ? draft.theme_settings.accent : '#435366'} disabled={!canUsePremium}
                onChange={event => {
                  const accent = event.target.value.toUpperCase();
                  if (isCustomAccent(accent)) onChange({ ...draft, theme_settings: { ...draft.theme_settings, accent } });
                }} />
              {custom ? draft.theme_settings.accent : 'Choose a colour'}
          </label>}
        </fieldset>
        {showPremium && supportsQrBranding && <fieldset className="appearance-group" disabled={!canUsePremium} aria-describedby="qr-branding-help">
          <legend>QR branding (Pro)</legend>
          <p id="qr-branding-help" className="field-hint">{canUsePremium
            ? 'Use a dark foreground on a light background. A company logo is included only when the resulting QR can be decoded.'
            : 'The public QR uses black on white. Any saved branding remains available when you qualify again.'}</p>
          <div className="appearance-options">
            {(['foreground', 'background'] as const).map(channel => <label key={channel}>
              QR {channel}
              <input type="color" value={draft.qr_settings[channel]} onChange={event => onChange({
                ...draft, qr_settings: { ...draft.qr_settings, [channel]: event.target.value.toUpperCase() },
              })} />
            </label>)}
            <label><input type="checkbox" checked={draft.qr_settings.include_logo} onChange={event => onChange({
              ...draft, qr_settings: { ...draft.qr_settings, include_logo: event.target.checked },
            })} /> Include company logo in QR</label>
          </div>
          <button type="button" className="button button-secondary" onClick={() => onChange({ ...draft, qr_settings: defaultQrSettings })}>Reset QR branding</button>
        </fieldset>}
        <div className="appearance-group">
          <label>
            <input type="checkbox" checked={draft.remove_promotional_branding} disabled={!canRemoveBranding}
              aria-describedby="branding-help" onChange={event => onChange({ ...draft, remove_promotional_branding: event.target.checked })} />
            {' '}Remove nought.one branding
          </label>
          <p id="branding-help" className="field-hint">{canRemoveBranding ? 'Pro feature' : 'Pro feature — unavailable for this card right now. Branding is shown.'}</p>
        </div>
        {errors.length > 0 && <p id="appearance-errors" className="field-error">{errors.join(' ')}</p>}
        <div className="editor-actions"><button type="submit" className="button button-primary">Save appearance</button><button type="button" className="button button-secondary" onClick={() => onChange({ ...draft, ...appearanceOf() })}>Reset appearance</button><button type="button" className="button button-secondary" disabled={!dirty} onClick={() => onChange(saved)}>Discard appearance changes</button></div>
        <p className="field-hint">{dirty ? 'Unsaved appearance changes' : 'Appearance up to date'}</p>
      </fieldset>
    </form>
  </section>;
}
