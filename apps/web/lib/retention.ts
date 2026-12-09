import { apiRequest } from './browser-api';
import { cardPath, getCards, hasArchiveStatus, type CardSummary } from './cards';

export type Slot = 1 | 2;
export const slots = [1, 2] as const;
export type Pair = { slot: Slot; card_id: string };
type Selection = Pair & { eligible: boolean };
export type Retention = { can_update: boolean; max_selections: 2; selections: Selection[] };
type Choices = Pair[];

const endpoint = '/api/v1/me/retention-selections';
const uuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
function object(value: unknown): value is Record<string, unknown> {
  return !!value && typeof value === 'object' && !Array.isArray(value);
}
export function pairs(choices: Choices): Choices {
  return choices.map(({ slot, card_id }) => ({ slot, card_id: card_id.toLowerCase() })).sort((a, b) => a.slot - b.slot);
}
export function samePairs(left: Choices, right: Choices) {
  return JSON.stringify(pairs(left)) === JSON.stringify(pairs(right));
}

function parse(response: unknown): Retention {
  const data = object(response) ? response.data : null;
  if (!object(data) || typeof data.can_update !== 'boolean' || data.max_selections !== 2
    || !Array.isArray(data.selections) || data.selections.length > 2) throw new Error('Invalid retention response.');
  const selections: Selection[] = [];
  for (const row of data.selections) {
    if (!object(row) || (row.slot !== 1 && row.slot !== 2) || typeof row.card_id !== 'string'
      || !uuid.test(row.card_id) || typeof row.eligible !== 'boolean') throw new Error('Invalid retention selection.');
    const card_id = row.card_id.toLowerCase();
    if (selections.some(item => item.slot === row.slot || item.card_id === card_id)) throw new Error('Duplicate retention selection.');
    selections.push({ slot: row.slot, card_id, eligible: row.eligible });
  }
  return { can_update: data.can_update, max_selections: 2, selections: selections.sort((a, b) => a.slot - b.slot) };
}

export async function getRetention(origin: string, signal: AbortSignal): Promise<Retention> {
  return parse(await apiRequest<unknown>(origin, endpoint, { signal }));
}
export async function putRetention(origin: string, expected: Choices, desired: Choices, canDispatch: () => boolean): Promise<Retention> {
  return parse(await apiRequest<unknown>(origin, endpoint, {
    method: 'PUT', canDispatch, data: { expected_selections: pairs(expected), selections: pairs(desired) },
  }));
}
export async function getRetentionCard(origin: string, id: string, signal: AbortSignal): Promise<CardSummary> {
  const response = await apiRequest<{ data: unknown }>(origin, cardPath(id), { signal });
  const card = response?.data;
  if (!hasArchiveStatus(card, id) || typeof card.display_name !== 'string' || typeof card.slug !== 'string') {
    throw new Error('Invalid card details.');
  }
  return card;
}

export async function getRetentionCandidates(origin: string, page: number, signal: AbortSignal) {
  const result = await getCards(origin, page, signal, 'active');
  if (!result || !Array.isArray(result.data) || !result.meta
    || !Number.isSafeInteger(result.meta.last_page) || result.meta.last_page < 1
    || result.meta.current_page !== page
    || result.data.some(card => !card || typeof card.id !== 'string' || !uuid.test(card.id)
      || !hasArchiveStatus(card, card.id) || typeof card.display_name !== 'string' || typeof card.slug !== 'string')) {
    throw new Error('Invalid candidate response.');
  }
  return result;
}
