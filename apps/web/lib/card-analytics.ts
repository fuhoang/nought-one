import { apiRequest } from './browser-api';

export type AnalyticsDays = 7 | 30 | 90;
export type CardAnalytics = {
  card_id: string;
  period: { days: AnalyticsDays; timezone: 'UTC'; from: string; to: string };
  totals: { views: number; link_clicks: number };
  daily: { date: string; views: number; link_clicks: number }[];
  available_periods?: AnalyticsDays[];
  available_from?: string;
  premium_until?: string;
  link_performance?: {
    links: { id: string; label: string; is_visible: boolean; clicks: number }[];
    unattributed_clicks: number;
    removed_link_clicks: number;
  };
};
export async function getCardAnalytics(origin: string, id: string, days: AnalyticsDays, signal: AbortSignal): Promise<CardAnalytics> {
  const response = await apiRequest<{ data: CardAnalytics }>(origin, `/api/v1/cards/${encodeURIComponent(id)}/analytics?days=${days}`, { signal });
  const data = response.data;
  if (!data || data.card_id !== id || data.period?.days !== days || data.period.timezone !== 'UTC'
      || !Array.isArray(data.daily) || data.daily.length !== Math.min(days, 30)
      || ![data.totals?.views, data.totals?.link_clicks, ...data.daily.flatMap(day => [day.views, day.link_clicks])].every(value => Number.isSafeInteger(value) && value >= 0)
      || ![data.period.from, data.period.to, ...data.daily.map(day => day.date)].every(date => typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date) && Number.isFinite(Date.parse(`${date}T00:00:00Z`)))) {
    throw new Error('Invalid analytics response.');
  }
  return data;
}
export function analyticsDate(date: string): string {
  return new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${date}T00:00:00Z`));
}
