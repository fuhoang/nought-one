export function isHexColor(value: unknown): value is `#${string}` {
  return typeof value === 'string' && value.length === 7 && /^#[0-9a-f]{6}$/i.test(value);
}

export type QrSettings = { foreground: string; background: string; include_logo: boolean };

export const defaultQrSettings: QrSettings = { foreground: '#000000', background: '#FFFFFF', include_logo: false };

export function qrSettingsOf(value: unknown): QrSettings {
  if (!value || typeof value !== 'object') return defaultQrSettings;
  const { foreground, background, include_logo } = value as Partial<QrSettings>;
  if (!isHexColor(foreground) || !isHexColor(background) || typeof include_logo !== 'boolean') return defaultQrSettings;
  return { foreground: foreground.toUpperCase(), background: background.toUpperCase(), include_logo };
}
