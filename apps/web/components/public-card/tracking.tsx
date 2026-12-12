'use client';

import { useEffect, useRef } from 'react';
import { recordCardEvent } from '@/lib/card-tracking';

export function PublicCardTracking({ origin, slug }: { origin: string; slug: string }) {
  const viewedSlug = useRef<string | null>(null);
  useEffect(() => {
    function view() {
      if (document.visibilityState !== 'visible' || viewedSlug.current === slug) return;
      viewedSlug.current = slug;
      void recordCardEvent(origin, slug, 'view');
    }
    function activate(event: MouseEvent) {
      if (event.defaultPrevented || (event.type === 'click' ? event.button !== 0 : event.button !== 1)) return;
      const link = event.target instanceof Element ? event.target.closest('a[data-card-event="link_click"]') : null;
      if (!link || link.closest('[data-public-card-slug]')?.getAttribute('data-public-card-slug') !== slug) return;
      void recordCardEvent(origin, slug, 'link_click', link.getAttribute('data-card-link-id') ?? undefined);
    }
    view();
    document.addEventListener('visibilitychange', view);
    document.addEventListener('click', activate);
    document.addEventListener('auxclick', activate);
    return () => {
      document.removeEventListener('visibilitychange', view);
      document.removeEventListener('click', activate);
      document.removeEventListener('auxclick', activate);
    };
  }, [origin, slug]);
  return null;
}
