import jsQR from 'jsqr';
import QRCode from 'qrcode';
import sharp from 'sharp';
import { cardUrl } from './site-config';
import { defaultQrSettings, type QrSettings } from './qr-settings';

const width = 768;
const margin = 4;

async function standardQr(url: string): Promise<Buffer> {
  return QRCode.toBuffer(url, { type: 'png', width, margin, errorCorrectionLevel: 'M', color: { dark: '#000000', light: '#ffffff' } });
}

export async function decodeQr(png: Buffer): Promise<string | undefined> {
  const { data, info } = await sharp(png).ensureAlpha().raw().toBuffer({ resolveWithObject: true });
  return jsQR(new Uint8ClampedArray(data.buffer, data.byteOffset, data.byteLength), info.width, info.height, {
    inversionAttempts: 'dontInvert',
  })?.data;
}

function centerOverlay(modules: ReturnType<typeof QRCode.create>['modules']) {
  // At most 15% of the symbol width, aligned to whole data modules.
  const side = Math.floor((modules.size * 0.15 - 1) / 2) * 2 + 1;
  const start = (modules.size - side) / 2;
  for (let row = start; row < start + side; row++) {
    for (let col = start; col < start + side; col++) {
      if (modules.isReserved(row, col)) return null;
    }
  }
  return { side, start };
}

async function withLogo(url: string, colors: QRCode.QRCodeRenderersOptions['color'], background: string, logo: Buffer) {
  const errorCorrectionLevel = 'H';
  const minimum = Math.max(5, QRCode.create(url, { errorCorrectionLevel }).version);
  // Versions 14 and 28 start even-sized alignment grids with no centre pattern.
  // Trying them lets longer URLs keep a centred logo without covering a pattern.
  const versions = [minimum, 14, 28].filter((version, index) => index === 0 || version > minimum);
  for (const version of versions) {
    const { modules } = QRCode.create(url, { version, errorCorrectionLevel });
    const overlay = centerOverlay(modules);
    if (!overlay) continue;
    const scale = Math.floor(width / (modules.size + 2 * margin));
    const offset = Math.floor((width - scale * (modules.size + 2 * margin)) / 2);
    const position = (overlay.start + margin) * scale;
    const side = overlay.side * scale;
    const image = await sharp(logo, { limitInputPixels: 2048 ** 2 })
      .rotate().resize(side - 2 * scale, side - 2 * scale, { fit: 'contain', background })
      .flatten({ background }).png().toBuffer();
    const tile = await sharp(image).extend({ top: scale, bottom: scale, left: scale, right: scale, background }).png().toBuffer();
    const base = await QRCode.toBuffer(url, { type: 'png', margin, scale, version, errorCorrectionLevel, color: colors });
    const trailing = width - scale * (modules.size + 2 * margin) - offset;
    const composed = await sharp(base).composite([{ input: tile, top: position, left: position }]).png().toBuffer();
    const png = await sharp(composed).extend({ top: offset, bottom: trailing, left: offset, right: trailing, background }).png().toBuffer();
    if (await decodeQr(png) === url) return png;
  }
}

export async function createCardQr(slug: string, settings = defaultQrSettings, logo?: Buffer): Promise<Buffer> {
  const url = cardUrl(slug);
  const { foreground, background, include_logo }: QrSettings = settings;
  const color = { dark: foreground, light: background };

  if (include_logo && logo) {
    try {
      const png = await withLogo(url, color, background, logo);
      if (png) return png;
    } catch {
      // A removed, damaged or unsupported logo must not break QR downloads.
    }
  }

  if (foreground !== defaultQrSettings.foreground || background !== defaultQrSettings.background) {
    try {
      const png = await QRCode.toBuffer(url, { type: 'png', width, margin, errorCorrectionLevel: 'M', color });
      if (await decodeQr(png) === url) return png;
    } catch {
      // Use the original QR if the branded image cannot be verified.
    }
  }

  return standardQr(url);
}
