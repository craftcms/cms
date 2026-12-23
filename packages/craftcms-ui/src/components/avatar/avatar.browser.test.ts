import {expect, it, vi} from 'vite-plus/test';
import {contrast} from '../../../test/contrast';
import {pixels} from '../../../test/pixels';
import {
  BANDED_IMAGE,
  BANDED_IMAGE_CENTER,
  srcset,
  srcsetCandidates,
} from '../../../test/avatar-fixtures';
import type CraftAvatar from './avatar.js';
import './avatar.js';

async function avatarImage(avatar: CraftAvatar): Promise<HTMLImageElement> {
  const thumbnail = avatar.shadowRoot!.querySelector('craft-thumbnail')!;
  await thumbnail.updateComplete;
  return thumbnail.shadowRoot!.querySelector('img')!;
}

async function renderAvatar(markup: string): Promise<CraftAvatar> {
  document.body.innerHTML = markup;
  const avatar = document.querySelector<CraftAvatar>('craft-avatar')!;
  await avatar.updateComplete;
  return avatar;
}

it.each(['light', 'dark'])(
  'draws its initials at 4.5:1 against both ends of the disc in the %s theme',
  async (theme) => {
    await import('../../styles/cp.css');
    const avatar = await renderAvatar(`
      <div data-theme="${theme}" style="background-color: var(--c-surface-raised)">
        <craft-avatar label="Ada Lovelace"></craft-avatar>
      </div>`);

    const root = avatar.shadowRoot!;
    const disc = getComputedStyle(
      root.querySelector('.avatar')!
    ).backgroundColor;
    const opacity = Number(
      root.querySelector('circle')!.getAttribute('opacity') ?? 1
    );
    const initials = getComputedStyle(
      root.querySelector('.avatar__text')!
    ).fill;

    for (const stop of root.querySelectorAll('stop')) {
      const tint = getComputedStyle(stop)
        .stopColor.replace(/^rgb\(/, 'rgba(')
        .replace(/\)$/, `, ${opacity})`);

      expect(contrast(initials, tint, disc)).toBeGreaterThanOrEqual(4.5);
    }
  }
);

it("crops its image to a circle of its size around the image's center", async () => {
  const avatar = await renderAvatar(`
    <div style="display: inline-block; background: #fff">
      <craft-avatar label="Banded" src="${BANDED_IMAGE}" loading="eager" size="96"></craft-avatar>
    </div>`);
  await (await avatarImage(avatar)).decode();
  const disc = avatar.shadowRoot!.querySelector('.avatar')!;

  expect(disc.getBoundingClientRect().width).toBe(96);
  expect(disc.getBoundingClientRect().height).toBe(96);

  const shot = await pixels(disc);
  const at = (x: number, y: number) => shot.at(x * shot.scale, y * shot.scale);

  expect(at(48, 48)).toBe(BANDED_IMAGE_CENTER);
  expect(at(3, 48)).toBe(BANDED_IMAGE_CENTER);
  expect(at(92, 48)).toBe(BANDED_IMAGE_CENTER);
  expect(at(2, 2)).toBe('rgb(255, 255, 255)');
  expect(at(93, 93)).toBe('rgb(255, 255, 255)');
});

it('loads the width-descriptor candidate that fits its size', async () => {
  const candidates = await srcsetCandidates([60, 120, 240, 480]);
  const avatar = await renderAvatar(`
    <craft-avatar
      label="Brad Bell"
      src="${candidates[0]!.url}"
      srcset="${srcset(candidates)}"
      loading="eager"
      size="120"
    ></craft-avatar>`);
  const image = await avatarImage(avatar);
  await image.decode();

  const expected = candidates.find(
    ({width}) => width >= 120 * window.devicePixelRatio
  )!;

  expect(image.currentSrc).toBe(expected.url);
});

it('shows only the first frame of an animated image, still cropped to the circle', async () => {
  const avatar = await renderAvatar(`
    <div style="display: inline-block; background: #fff">
      <craft-avatar label="Banded" src="${BANDED_IMAGE}" loading="eager" size="96" animated></craft-avatar>
    </div>`);
  const image = await avatarImage(avatar);
  await image.decode();

  await vi.waitFor(() =>
    expect(image.classList.contains('cp-visually-hidden')).toBe(true)
  );

  const shot = await pixels(avatar.shadowRoot!.querySelector('.avatar')!);
  const at = (x: number, y: number) => shot.at(x * shot.scale, y * shot.scale);

  expect(at(48, 48)).toBe(BANDED_IMAGE_CENTER);
  expect(at(3, 48)).toBe(BANDED_IMAGE_CENTER);
  expect(at(2, 2)).toBe('rgb(255, 255, 255)');
});

it('draws at most two initials, which stay inside the disc', async () => {
  const avatar = await renderAvatar(
    `<craft-avatar label="William Walter Wesley Wilson Wright" size="30"></craft-avatar>`
  );
  const root = avatar.shadowRoot!;
  const text = root.querySelector<SVGTextElement>('.avatar__text')!;
  const disc = root.querySelector('.avatar')!.getBoundingClientRect();
  const initials = text.getBoundingClientRect();

  expect(text.textContent!.trim()).toBe('WW');
  expect(initials.left).toBeGreaterThanOrEqual(disc.left);
  expect(initials.right).toBeLessThanOrEqual(disc.right);
});

it('repaints the first frame of an animated image when its size changes', async () => {
  const avatar = await renderAvatar(`
    <craft-avatar label="Banded" src="${BANDED_IMAGE}" loading="eager" size="48" animated></craft-avatar>`);
  const image = await avatarImage(avatar);
  await image.decode();
  await vi.waitFor(() =>
    expect(image.classList.contains('cp-visually-hidden')).toBe(true)
  );

  avatar.size = 96;
  await avatar.updateComplete;

  const thumbnail = avatar.shadowRoot!.querySelector('craft-thumbnail')!;
  await vi.waitFor(() => {
    const cover = thumbnail.shadowRoot!.querySelector('canvas')!;
    expect(cover.getBoundingClientRect().width).toBe(96);
    expect(image.classList.contains('cp-visually-hidden')).toBe(true);
  });

  const shot = await pixels(avatar.shadowRoot!.querySelector('.avatar')!);
  expect(shot.at(92 * shot.scale, 48 * shot.scale)).toBe(BANDED_IMAGE_CENTER);
});
