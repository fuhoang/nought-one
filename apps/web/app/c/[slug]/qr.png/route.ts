import { fetchPublicCard } from '@/lib/public-card';
import { createCardQr } from '@/lib/qr';
import { fetchQrLogo } from '@/lib/qr-logo';
import { noStoreHeaders } from '@/lib/site-config';

export async function GET(_request: Request, { params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  try {
    const card = await fetchPublicCard(slug);
    if (!card) return new Response('This card is unavailable.', { status: 404, headers: noStoreHeaders });
    const logo = await fetchQrLogo(card);
    return new Response(new Uint8Array(await createCardQr(card.slug, card.qr_settings, logo)), { headers: {
      ...noStoreHeaders, 'Content-Type': 'image/png', 'Content-Disposition': `inline; filename="${slug}-qr.png"`,
    } });
  } catch {
    return new Response('Unable to generate this QR code. Please try again.', { status: 503, headers: noStoreHeaders });
  }
}
