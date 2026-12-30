const svg = (width: number, height: number, shapes: string) =>
  `data:image/svg+xml,${encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">${shapes}</svg>`
  )}`;

/** The color of the middle of `BANDED_IMAGE`, the only part a centered crop shows. */
export const BANDED_IMAGE_CENTER = 'rgb(0, 136, 102)';

/**
 * A 2:1 image whose outer quarters are red and whose middle half is green, so
 * a centered square crop shows only green.
 */
export const BANDED_IMAGE = svg(
  300,
  150,
  `<rect width="300" height="150" fill="#e00"/><rect x="75" width="150" height="150" fill="#086"/>`
);

/** A person, shaped like a profile photo, centered in a frame of the given size. */
export function photo(width: number, height: number): string {
  const unit = Math.min(width, height) / 100;
  const cx = width / 2;
  const cy = height / 2;

  return svg(
    width,
    height,
    `<defs><linearGradient id="sky" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffd27a"/><stop offset="1" stop-color="#ff7a59"/></linearGradient></defs>
    <rect width="${width}" height="${height}" fill="url(#sky)"/>
    <circle cx="${cx}" cy="${cy - 12 * unit}" r="${20 * unit}" fill="#3b2a5c"/>
    <ellipse cx="${cx}" cy="${cy + 42 * unit}" rx="${38 * unit}" ry="${34 * unit}" fill="#3b2a5c"/>`
  );
}

export interface SrcsetCandidate {
  width: number;
  url: string;
}

/**
 * Square PNGs of `photo()` at each width, captioned with that width so they
 * show which one the browser picked. They're blob URLs because Chromium loads
 * the widest of a set of data URL candidates whatever the `sizes`.
 */
export async function srcsetCandidates(
  widths: number[]
): Promise<SrcsetCandidate[]> {
  return Promise.all(
    widths.map(async (width) => {
      const image = new Image();
      image.src = photo(width, width);
      await image.decode();

      const canvas = new OffscreenCanvas(width, width);
      const context = canvas.getContext('2d')!;
      context.drawImage(image, 0, 0);
      context.fillStyle = '#fff';
      context.font = `700 ${width * 0.18}px sans-serif`;
      context.textAlign = 'center';
      context.fillText(`${width}w`, width / 2, width * 0.82);

      return {
        width,
        url: URL.createObjectURL(await canvas.convertToBlob()),
      };
    })
  );
}

export function srcset(candidates: SrcsetCandidate[]): string {
  return candidates.map(({url, width}) => `${url} ${width}w`).join(', ');
}
