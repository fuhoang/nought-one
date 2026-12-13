import type { CSSProperties } from 'react';
import { isHexColor as isCustomAccent, qrSettingsOf, type QrSettings } from './qr-settings';

export { isCustomAccent };

export const templates = [
  { key: 'minimal', label: 'Minimal', description: 'The original. Quiet details and generous space.' },
  { key: 'centered', label: 'Centered', description: 'A balanced introduction with a centered portrait.' },
  { key: 'compact', label: 'Compact', description: 'A concise header with your details close at hand.' },
  { key: 'editorial', label: 'Editorial', description: 'A spacious, type-led layout with a portrait column.' },
  { key: 'signature', label: 'Signature', description: 'A framed identity panel and a prominent portrait.' },
] as const;
export const accents = ['neutral', 'slate', 'forest', 'navy'] as const;
export type TemplateKey = typeof templates[number]['key'];
export type ThemeSettings = { mode: 'light' | 'dark'; accent: typeof accents[number] | `#${string}` };
export type Appearance = { template_key: TemplateKey; theme_settings: ThemeSettings };

export function isPremiumTemplate(key: TemplateKey) {
  return key === 'editorial' || key === 'signature';
}

// Treat missing, older and unsupported API values as the original appearance.
export function appearanceOf(card?: { template_key?: unknown; theme_settings?: unknown } | null): Appearance {
  const theme = card?.theme_settings && typeof card.theme_settings === 'object' && !Array.isArray(card.theme_settings)
    ? card.theme_settings as Record<string, unknown> : {};
  return {
    template_key: templates.some(item => item.key === card?.template_key) ? card!.template_key as TemplateKey : 'minimal',
    theme_settings: {
      mode: theme.mode === 'dark' ? 'dark' : 'light',
      accent: isCustomAccent(theme.accent) ? theme.accent.toUpperCase() as `#${string}`
        : accents.includes(theme.accent as typeof accents[number]) ? theme.accent as typeof accents[number] : 'neutral',
    },
  };
}

export function effectivePreview(appearance: Appearance, canUsePremium: boolean): Appearance {
  if (canUsePremium) return appearance;
  return {
    template_key: isPremiumTemplate(appearance.template_key) ? 'minimal' : appearance.template_key,
    theme_settings: {
      ...appearance.theme_settings,
      accent: isCustomAccent(appearance.theme_settings.accent) ? 'neutral' : appearance.theme_settings.accent,
    },
  };
}

export function appearanceAttributes({ template_key, theme_settings }: Appearance) {
  const { mode, accent } = theme_settings;
  const custom = isCustomAccent(accent);
  let style: CSSProperties | undefined;
  if (custom) {
    const channels = [1, 3, 5].map(offset => {
      const srgb = parseInt(accent.slice(offset, offset + 2), 16) / 255;
      return srgb <= 0.04045 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
    });
    const luminance = 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
    // Choose the higher contrast against the exact button fill (at least 4.5:1).
    const foreground = (luminance + 0.05) / 0.05 >= 1.05 / (luminance + 0.05) ? '#000' : '#fff';
    style = { '--card-accent': accent, '--card-accent-text': foreground } as CSSProperties;
  }
  return { 'data-template': template_key, 'data-mode': mode, 'data-accent': custom ? 'custom' : accent, style };
}

export type EditorAppearance = Appearance & { remove_promotional_branding: boolean; qr_settings: QrSettings };

export function editorAppearanceOf(card?: Parameters<typeof appearanceOf>[0] & { remove_promotional_branding?: boolean; qr_settings?: unknown }): EditorAppearance {
  return { ...appearanceOf(card), remove_promotional_branding: card?.remove_promotional_branding === true, qr_settings: qrSettingsOf(card?.qr_settings) };
}

export function safeWebsite(value: string | null | undefined): string | null {
  if (!value || /[\u0000-\u0020\u007f]/.test(value)) return null;
  try {
    const url = new URL(value);
    return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url.href : null;
  } catch { return null; }
}
