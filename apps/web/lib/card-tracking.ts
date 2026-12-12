export async function recordCardEvent(origin: string, slug: string, eventType: 'view' | 'link_click', linkId?: string): Promise<void> {
  try {
    await fetch(new URL(`/api/v1/public/cards/${encodeURIComponent(slug)}/events`, origin), {
      method: 'POST',
      credentials: 'omit',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ event_type: eventType, link_id: linkId }),
      cache: 'no-store',
      referrerPolicy: 'no-referrer',
      redirect: 'error',
      keepalive: true,
      signal: AbortSignal.timeout(5000),
    });
  } catch {
    // Best effort only: no retries, visitor feedback, or interference with navigation.
  }
}
