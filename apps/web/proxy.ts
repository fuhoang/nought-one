import { NextResponse, type NextRequest } from 'next/server';
import { requestPublicCard } from './lib/public-card-request';

export async function proxy(request: NextRequest) {
  if (request.method !== 'GET' && request.method !== 'HEAD') return NextResponse.next();

  try {
    const slug = decodeURIComponent(request.nextUrl.pathname.split('/')[2]);
    const response = await requestPublicCard(slug, 'HEAD');
    if (response && response.status !== 404) return NextResponse.next();
  } catch {
    // Let Next.js handle malformed paths and the card page handle API outages.
    return NextResponse.next();
  }

  // Cache Components can send a 200 shell before a dynamic page calls notFound().
  // Rewrite to a static route where the not-found result is known before streaming.
  return NextResponse.rewrite(new URL('/c/status/unavailable', request.url), {
    headers: { 'Cache-Control': 'private, no-store' },
  });
}

export const config = {
  matcher: '/c/:slug',
};
