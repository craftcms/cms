import {beforeEach, describe, expect, it} from 'vite-plus/test';

import './avatar.js';
import type CraftAvatar from './avatar.js';

async function createAvatar(
  attrs: Record<string, string> = {},
  innerHTML = 'BH'
): Promise<CraftAvatar> {
  const element = document.createElement('craft-avatar') as CraftAvatar;
  for (const [name, value] of Object.entries(attrs)) {
    element.setAttribute(name, value);
  }
  element.innerHTML = innerHTML;
  document.body.append(element);
  await element.updateComplete;
  return element;
}

async function image(element: CraftAvatar): Promise<HTMLImageElement | null> {
  const thumbnail = element.shadowRoot!.querySelector('craft-thumbnail');
  if (!thumbnail) {
    return null;
  }
  await thumbnail.updateComplete;
  return thumbnail.shadowRoot!.querySelector('img');
}

function svg(element: CraftAvatar): SVGElement {
  return element.shadowRoot!.querySelector('svg')!;
}

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('craft-avatar', () => {
  /**
   * An avatar that names nothing is decoration beside the name it sits next to,
   * so it is hidden rather than announced as an unnamed image.
   */
  it('is hidden from assistive technology without a label', async () => {
    const element = await createAvatar();

    expect(svg(element).getAttribute('aria-hidden')).toBe('true');
    expect(svg(element).getAttribute('role')).toBeNull();
    expect(element.shadowRoot!.querySelector('title')).toBeNull();
  });

  it('becomes a named image once it has a label', async () => {
    const element = await createAvatar({label: 'Brian Hanson'});

    expect(svg(element).getAttribute('role')).toBe('img');
    expect(svg(element).getAttribute('aria-hidden')).toBeNull();
    expect(element.shadowRoot!.querySelector('title')?.textContent).toBe(
      'Brian Hanson'
    );
  });

  it('shows its image named by its label instead of the initials', async () => {
    const element = await createAvatar({
      label: 'Brian Hanson',
      src: '/photo.jpg',
    });
    const img = (await image(element))!;

    expect(img.getAttribute('src')).toBe('/photo.jpg');
    expect(img.getAttribute('alt')).toBe('Brian Hanson');
    expect(element.shadowRoot!.querySelector('svg')).toBeNull();
  });

  it('gives an unlabeled image empty alt text', async () => {
    const element = await createAvatar({src: '/photo.jpg'});

    expect((await image(element))!.getAttribute('alt')).toBe('');
  });

  it('falls back to the initials when its image fails to load', async () => {
    const element = await createAvatar({
      label: 'Brian Hanson',
      src: '/missing.jpg',
    });

    (await image(element))!.dispatchEvent(new Event('error'));
    await element.updateComplete;

    expect(await image(element)).toBeNull();
    expect(element.shadowRoot!.querySelector('title')?.textContent).toBe(
      'Brian Hanson'
    );

    element.src = '/photo.jpg';
    await element.updateComplete;

    expect(await image(element)).not.toBeNull();
  });

  it('hides a decorative avatar from assistive technology but keeps its initials', async () => {
    const element = await createAvatar({label: 'Brian Hanson', decorative: ''});

    expect(svg(element).getAttribute('aria-hidden')).toBe('true');
    expect(svg(element).getAttribute('role')).toBeNull();
    expect(element.shadowRoot!.querySelector('title')).toBeNull();
    expect(element.shadowRoot!.querySelector('text')!.textContent!.trim()).toBe(
      'BH'
    );

    element.src = '/photo.jpg';
    await element.updateComplete;

    expect((await image(element))!.getAttribute('alt')).toBe('');
  });

  it('takes each initial as a whole character, including ones outside the BMP', async () => {
    const element = await createAvatar({label: '\u{20BB7}田 太郎'});

    expect(element.shadowRoot!.querySelector('text')!.textContent!.trim()).toBe(
      '\u{20BB7}太'
    );
  });

  it('gives each instance its own gradient id, so they do not collide', async () => {
    const first = await createAvatar();
    const second = await createAvatar();

    const id = (element: CraftAvatar) =>
      element.shadowRoot!.querySelector('linearGradient')!.id;

    expect(id(first)).not.toBe('');
    expect(id(first)).not.toBe(id(second));
  });
});
