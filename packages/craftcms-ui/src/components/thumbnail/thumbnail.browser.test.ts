import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {computeAccessibleName} from 'dom-accessibility-api';
import './thumbnail.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

afterEach(() => {
  vi.restoreAllMocks();
});

function imageFixture(width: number, height: number) {
  return (
    'data:image/svg+xml;utf8,' +
    encodeURIComponent(
      `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">
      <rect width="${width}" height="${height}" fill="#305ce7" />
      <rect x="${width / 3}" width="${width / 3}" height="${height}" fill="#ffffff" />
    </svg>`
    )
  );
}

const opaqueImage = imageFixture(300, 300);

function imageObserved(): Promise<void> {
  const observe = ResizeObserver.prototype.observe;
  return new Promise((resolve) => {
    const observer = vi
      .spyOn(ResizeObserver.prototype, 'observe')
      .mockImplementation(function (
        this: ResizeObserver,
        target: Element,
        options?: ResizeObserverOptions
      ) {
        observe.call(this, target, options);
        if (target instanceof HTMLImageElement) {
          observer.mockRestore();
          resolve();
        }
      });
  });
}

it('freezes an animated source instead of autoplaying, via the attribute or a .gif/.webp extension', async () => {
  document.body.innerHTML = `
    <style>
      /* Mirrors Edit.vue's real-world override for a non-square preview. */
      craft-thumbnail.auto-sized::part(thumbnail) {
        width: auto;
        height: auto;
        max-width: 100%;
        max-height: 120px;
      }
    </style>
    <craft-thumbnail
      src="${opaqueImage}"
      alt="Animated via attribute"
      animated
      style="--c-thumbnail-size: 120px;"
    ></craft-thumbnail>
    <craft-thumbnail
      src="${opaqueImage}#animated.gif"
      alt="Animated via extension"
      style="--c-thumbnail-size: 120px;"
    ></craft-thumbnail>
    <craft-thumbnail
      class="auto-sized"
      src="${opaqueImage}"
      alt="Animated with an auto-sized wrapper"
      animated
    ></craft-thumbnail>
  `;

  for (const thumbnail of document.querySelectorAll('craft-thumbnail')) {
    await thumbnail.updateComplete;
    const image = thumbnail.shadowRoot!.querySelector('img')!;
    await image.decode();

    const cover = thumbnail.shadowRoot!.querySelector('canvas[part="cover"]');
    expect(cover).not.toBeNull();
    expect(cover!.getAttribute('aria-hidden')).toBe('true');

    // Once the frame is actually captured, the real <img> is visually
    // hidden — otherwise a source with transparent pixels would leave it
    // still playing underneath, visible through the cover's transparent
    // areas. It stays in the accessibility tree throughout (alt intact).
    await vi.waitFor(() =>
      expect(image.classList.contains('cp-visually-hidden')).toBe(true)
    );
    expect(computeAccessibleName(image)).toBe(thumbnail.alt);

    // The wrapper must not collapse to 0x0 once the image is hidden and
    // the cover takes over.
    const wrapperRect = thumbnail
      .shadowRoot!.querySelector('[part="thumbnail"]')!
      .getBoundingClientRect();
    expect(wrapperRect.width).toBeGreaterThan(0);
    expect(wrapperRect.height).toBeGreaterThan(0);
  }
});

it('keeps the frozen frame at the thumbnail’s size once the image is hidden', async () => {
  document.body.innerHTML = `<craft-thumbnail src="${opaqueImage}" alt="Frozen" animated style="--c-thumbnail-size: 120px;"></craft-thumbnail>`;
  const thumbnail = document.querySelector('craft-thumbnail')!;
  await thumbnail.updateComplete;
  const image = thumbnail.shadowRoot!.querySelector('img')!;
  await image.decode();
  await vi.waitFor(() =>
    expect(image.classList.contains('cp-visually-hidden')).toBe(true)
  );

  const cover = thumbnail
    .shadowRoot!.querySelector('canvas[part="cover"]')!
    .getBoundingClientRect();
  expect(cover.width).toBe(120);
  expect(cover.height).toBe(120);
});

it('freezes once a thumbnail becomes visible, even if it was hidden when its image loaded', async () => {
  const observed = imageObserved();
  document.body.innerHTML = `
    <div id="hidden-host" hidden>
      <craft-thumbnail
        src="${opaqueImage}"
        alt="Animated while hidden"
        animated
        style="--c-thumbnail-size: 120px;"
      ></craft-thumbnail>
    </div>
  `;

  const host = document.querySelector<HTMLDivElement>('#hidden-host')!;
  const thumbnail = host.querySelector('craft-thumbnail')!;
  await thumbnail.updateComplete;
  const image = thumbnail.shadowRoot!.querySelector('img')!;
  await image.decode();

  // The image loads and decodes normally while hidden (display:none
  // doesn't block that), but has no layout box yet.
  await observed;
  expect(image.getBoundingClientRect().width).toBe(0);
  expect(image.classList.contains('cp-visually-hidden')).toBe(false);

  host.hidden = false;

  await vi.waitFor(() => {
    const canvas = thumbnail.shadowRoot!.querySelector<HTMLCanvasElement>(
      'canvas[part="cover"]'
    )!;
    expect(canvas.width).toBeGreaterThan(0);
    expect(canvas.height).toBeGreaterThan(0);
  });
});

it('freezes once moved somewhere visible, even if it was hidden when its image loaded', async () => {
  const observed = imageObserved();
  document.body.innerHTML = `
    <div id="hidden-host" hidden>
      <craft-thumbnail
        src="${opaqueImage}"
        alt="Animated while hidden"
        animated
        loading="eager"
        style="--c-thumbnail-size: 120px;"
      ></craft-thumbnail>
    </div>
  `;

  const thumbnail = document.querySelector('craft-thumbnail')!;
  await thumbnail.updateComplete;
  const image = thumbnail.shadowRoot!.querySelector('img')!;
  await image.decode();
  await observed;
  expect(image.getBoundingClientRect().width).toBe(0);
  expect(image.classList.contains('cp-visually-hidden')).toBe(false);

  document.body.append(thumbnail);

  await vi.waitFor(() =>
    expect(image.classList.contains('cp-visually-hidden')).toBe(true)
  );
});

it('shows the image again when animated is turned off after freezing', async () => {
  document.body.innerHTML = `<craft-thumbnail src="${opaqueImage}" alt="Toggle" animated></craft-thumbnail>`;
  const thumbnail = document.querySelector('craft-thumbnail')!;
  await thumbnail.updateComplete;
  const image = thumbnail.shadowRoot!.querySelector('img')!;
  await image.decode();

  await vi.waitFor(() =>
    expect(image.classList.contains('cp-visually-hidden')).toBe(true)
  );

  thumbnail.animated = false;
  await thumbnail.updateComplete;

  expect(
    thumbnail.shadowRoot!.querySelector('canvas[part="cover"]')
  ).toBeNull();
  expect(image.classList.contains('cp-visually-hidden')).toBe(false);
});

it('takes its size and image radius from an ancestor', async () => {
  document.body.innerHTML = `
    <div style="--c-thumbnail-size: 50px; --c-thumbnail-image-radius: 4px">
      <craft-thumbnail src="${opaqueImage}" alt="Square"></craft-thumbnail>
      <craft-thumbnail src="${opaqueImage}" alt="Round" rounded></craft-thumbnail>
    </div>`;
  const [square, round] = [...document.querySelectorAll('craft-thumbnail')];
  await square!.updateComplete;
  await round!.updateComplete;

  const part = (element: Element, selector: string) =>
    element.shadowRoot!.querySelector(selector)!;

  expect(part(square!, '.thumbnail').getBoundingClientRect().width).toBe(50);
  expect(
    getComputedStyle(part(square!, '.thumbnail__image')).borderRadius
  ).toBe('4px');
  expect(
    getComputedStyle(part(round!, '.thumbnail__image')).borderRadius
  ).not.toBe('4px');
});

it('fits a portrait image whose width and height were set as strings', async () => {
  document.body.innerHTML = `<craft-thumbnail src="${imageFixture(800, 1200)}" alt="" loading="eager" style="--c-thumbnail-size: 120px;"></craft-thumbnail>`;
  const thumbnail = document.querySelector('craft-thumbnail')!;
  Object.assign(thumbnail, {width: '800', height: '1200'});
  await thumbnail.updateComplete;
  const image = thumbnail.shadowRoot!.querySelector('img')!;
  await image.decode();

  const box = image.getBoundingClientRect();
  expect([box.width, box.height]).toEqual([80, 120]);
});
