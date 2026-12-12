import 'server-only';
import type { CardProfile } from './card-profile';
import { serverApiOrigin } from './server-api-origin';

const maxLogoBytes = 2 * 1024 * 1024;

export async function fetchQrLogo(card: CardProfile): Promise<Buffer | undefined> {
  const logo = card.assets.find(asset => asset.type === 'logo');
  if (!card.qr_settings?.include_logo || !logo) return;

  try {
    // The public card parser already checks the origin and exact card asset path.
    const url = new URL(new URL(logo.url).pathname, serverApiOrigin());
    const response = await fetch(url, { cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(3000) });
    if (!response.ok || !/^image\/(jpeg|png|webp)$/i.test(response.headers.get('content-type') ?? '') || !response.body) return;

    const reader = response.body.getReader();
    const chunks: Uint8Array[] = [];
    let size = 0;
    for (;;) {
      const { done, value } = await reader.read();
      if (done) return Buffer.concat(chunks, size);
      size += value.byteLength;
      if (size > maxLogoBytes) {
        await reader.cancel();
        return;
      }
      chunks.push(value);
    }
  } catch {
    return undefined;
  }
}
