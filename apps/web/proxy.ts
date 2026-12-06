import { NextResponse, type NextRequest } from 'next/server';
import { requestPublicCard } from './lib/public-card-request';
import { parsePublicCard } from './lib/public-card';
import { resolveWalletQr, validPublicSlug, walletHeaders, walletSnapshotHeader } from './lib/wallet-qr';
import { siteOrigin } from './lib/site-config';

const publicPageHeaders = { 'Cache-Control': 'private, no-store' };

function walletNotFound(request: NextRequest) {
  return NextResponse.rewrite(new URL('/c/status/unavailable', request.url), { headers: walletHeaders });
}

async function walletRequest(request: NextRequest, segment: string, entry: boolean) {
  const tokens = request.nextUrl.searchParams.getAll('w');
  if (!entry && tokens.length !== 1) return walletNotFound(request);

  const token = entry ? segment : tokens[0];
  let slug: string | undefined;
  if (!entry) {
    try {
      slug = decodeURIComponent(segment);
    } catch {
      return walletNotFound(request);
    }
  }

  try {
    const result = await resolveWalletQr(token, slug);
    if (result === null) return walletNotFound(request);
    if (typeof result !== 'object' || !result) throw new Error('Invalid Wallet QR response.');

    if (slug === undefined) {
      if (!('slug' in result) || typeof result.slug !== 'string' || !validPublicSlug(result.slug)) {
        throw new Error('Invalid Wallet QR destination.');
      }
      const destination = new URL(`/c/${result.slug}`, siteOrigin());
      destination.search = new URLSearchParams({ w: token }).toString();
      return NextResponse.redirect(destination, { status: 302, headers: walletHeaders });
    }

    const card = parsePublicCard('data' in result ? result.data : null, slug);
    // The renderer consumes this exact bound read instead of re-querying after streaming starts.
    const headers = new Headers(request.headers);
    headers.set(walletSnapshotHeader, Buffer.from(JSON.stringify(card)).toString('base64url'));
    return NextResponse.next({ request: { headers }, headers: walletHeaders });
  } catch {
    return new NextResponse('Wallet QR is temporarily unavailable.', { status: 503, headers: walletHeaders });
  }
}

export async function proxy(request: NextRequest) {
  const [, section, segment] = request.nextUrl.pathname.split('/');
  if (section === 'w' || request.nextUrl.searchParams.has('w')) {
    if (request.method !== 'GET' && request.method !== 'HEAD') {
      return new NextResponse(null, { status: 405, headers: { ...walletHeaders, Allow: 'GET, HEAD' } });
    }
    return walletRequest(request, segment, section === 'w');
  }

  if (request.method !== 'GET' && request.method !== 'HEAD') return NextResponse.next();

  try {
    const slug = decodeURIComponent(segment);
    const response = await requestPublicCard(slug, 'HEAD');
    if (response && response.status !== 404) return NextResponse.next({ headers: publicPageHeaders });
  } catch {
    // Let Next.js handle malformed paths and the card page handle API outages.
    return NextResponse.next({ headers: publicPageHeaders });
  }

  // Cache Components can send a 200 shell before a dynamic page calls notFound().
  // Rewrite to a static route where the not-found result is known before streaming.
  return NextResponse.rewrite(new URL('/c/status/unavailable', request.url), {
    headers: publicPageHeaders,
  });
}

export const config = {
  matcher: ['/c/:slug', '/w/:token'],
};
