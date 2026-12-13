import type { Appearance, ThemeSettings } from './card-appearance';
import type { QrSettings } from './qr-settings';
import { apiRequest } from './browser-api';
export type CardSummary = { id: string; slug: string; display_name: string; job_title: string | null; company: string | null; is_published: boolean; archived_at: string | null; effective_archived: boolean };
export type CardPage = { data: CardSummary[]; meta: { current_page: number; last_page: number; total: number } };
export type CardArchiveFilter = 'all' | 'active' | 'archived';
export function getCards(origin: string, page: number, signal: AbortSignal, filter: CardArchiveFilter = 'all') {
  return apiRequest<CardPage>(origin, `/api/v1/cards?page=${page}&archive_state=${filter}`, { signal });
}

export type CardLink = { id: string; type: string; label: string; url: string; position: number; is_visible: boolean };
export type CardAsset = { id: string; type: 'avatar' | 'logo'; mime_type: string; file_size: number; url: string };
export type Card = CardSummary & {
  remove_promotional_branding?: boolean;
  can_remove_promotional_branding?: boolean;
  can_use_premium_appearance?: boolean;
  appearance_enforcement_enabled?: boolean;
  effective_appearance?: Appearance;
  qr_settings?: QrSettings;
  bio: string | null;
  phone: string | null;
  email: string | null;
  website: string | null;
  location: string | null;
  template_key: string;
  theme_settings: ThemeSettings | null;
  links: CardLink[];
  assets: CardAsset[];
};
export type CardResponse = { data: Card };
export type SwapRequest = { archive_card_id: string; restore_card_id: string };
export type SwapResponse = { data: { archived_card: Card; restored_card: Card } };
export type ArchiveConflict = 'restore_capacity_exceeded' | 'swap_state_conflict' | 'swap_capacity_exceeded';

export function cardPath(id: string) {
  return `/api/v1/cards/${encodeURIComponent(id)}`;
}

export function setCardArchived(origin: string, id: string, archived: boolean) {
  return apiRequest<CardResponse>(origin, `${cardPath(id)}/archive`, { method: archived ? 'PUT' : 'DELETE' });
}

export function swapCards(origin: string, data: SwapRequest) {
  return apiRequest<SwapResponse>(origin, '/api/v1/cards/swap', { method: 'POST', data });
}

export function hasArchiveStatus(value: unknown, id: string): value is CardSummary {
  if (!value || typeof value !== 'object') return false;
  const card = value as Partial<CardSummary>;
  return card.id === id && typeof card.effective_archived === 'boolean' && typeof card.is_published === 'boolean'
    && (card.archived_at === null || typeof card.archived_at === 'string');
}
export const profileFields = ['display_name', 'slug', 'job_title', 'company', 'bio', 'phone', 'email', 'website', 'location'] as const;
export type ProfileDraft = Record<typeof profileFields[number], string>;
export function profileDraft(card?: Card): ProfileDraft {
  return Object.fromEntries(profileFields.map(field => [field, card?.[field] ?? ''])) as ProfileDraft;
}
