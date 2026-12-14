import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {
  announce,
  announceEach,
  announcement,
  installAnnouncer,
} from './announcer';
import type CraftDialog from '@craftcms/ui/components/dialog/dialog';
import '@/test/plugin-dialog';

function modalLayer(html: string): HTMLElement {
  const container = document.createElement('div');
  container.innerHTML = html;
  document.body.append(container);
  return container;
}

/** A legacy `Garnish` whose top modal layer holds `container`, as a jQuery-like collection. */
function openLegacyLayer(container: HTMLElement) {
  vi.stubGlobal('Garnish', {
    uiLayerManager: {highestModalLayer: {$container: {0: container}}},
  });
}

beforeEach(() => {
  vi.useFakeTimers();
});

afterEach(() => {
  vi.runAllTimers();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  document.body.replaceChildren();
});

describe('announce()', () => {
  it('uses the page’s global live region, then clears it', () => {
    const region = modalLayer('').appendChild(document.createElement('div'));
    region.id = 'global-live-region';

    announce('Loading');
    expect(region.textContent).toBe('Loading');

    vi.advanceTimersByTime(5000);
    expect(region.textContent).toBe('');
  });

  it('falls back to <LiveRegion> when the page has no global region', () => {
    announce('Saved', {timeout: 1000});
    expect(announcement.value).toBe('Saved');

    vi.advanceTimersByTime(1000);
    expect(announcement.value).toBeNull();
  });

  it('speaks in the top modal layer, which hides the page behind it', () => {
    const page = modalLayer('<div id="global-live-region"></div>');
    const modal = modalLayer('<span role="status"></span>');
    openLegacyLayer(modal);

    announce('Loading');

    expect(modal.querySelector('[role="status"]')!.textContent).toBe('Loading');
    expect(page.textContent).toBe('');
  });

  it('finds a legacy slideout’s region inside its .slideout', () => {
    const slideout = modalLayer(
      '<div class="slideout"><span role="status"></span></div>'
    );
    openLegacyLayer(slideout);

    announce('Loading');

    expect(slideout.querySelector('[role="status"]')!.textContent).toBe(
      'Loading'
    );
  });

  it('clears the previous region when the next message goes elsewhere', () => {
    const page = modalLayer('<div id="global-live-region"></div>');
    announce('First');
    const modal = modalLayer('<span role="status"></span>');
    openLegacyLayer(modal);

    announce('Second');

    expect(page.textContent).toBe('');
    expect(modal.textContent).toBe('Second');
  });
});

describe('announce() in a dialog', () => {
  it.each(['craft-dialog', 'plugin-dialog'])(
    'speaks inside an open modal %s, adding a region it can be heard from',
    (tag) => {
      const page = modalLayer('<div id="global-live-region"></div>');
      const dialog = document.createElement(tag);
      dialog.setAttribute('open', '');
      document.body.append(dialog);

      announce('3 results');
      vi.advanceTimersByTime(200);

      const region = dialog.querySelector('[role="status"]');
      expect(region?.textContent).toBe('3 results');
      expect(page.textContent).toBe('');
    }
  );

  it('drops a message replaced before the new region spoke it', () => {
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);

    announce('Searching');
    announce('3 results');
    vi.advanceTimersByTime(200);

    expect(dialog.querySelector('[role="status"]')?.textContent).toBe(
      '3 results'
    );
  });

  it('speaks messages in the order they arrived while a new region waits', () => {
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);
    const fallback = document.createElement('div');
    document.body.append(fallback);

    announceEach('Upload complete.', {fallback});
    vi.advanceTimersByTime(100);
    announceEach('Saved.', {fallback});
    announce('3 results');

    const region = dialog.querySelector('[role="status"]')!;
    expect(region.textContent).toBe('');
    vi.advanceTimersByTime(50);
    expect([...region.children].map((line) => line.textContent)).toEqual([
      'Upload complete.',
      'Saved.',
      '3 results',
    ]);
  });

  it('speaks in the dialog opened last, not the one last in the page', async () => {
    const later = document.createElement('craft-dialog') as CraftDialog;
    const earlier = document.createElement('craft-dialog') as CraftDialog;
    document.body.append(earlier, later);
    later.open = true;
    await later.updateComplete;
    earlier.open = true;
    await earlier.updateComplete;

    announceEach('Saved.', {fallback: document.body});
    vi.advanceTimersByTime(200);

    expect(earlier.querySelector('[role="status"]')?.textContent).toBe(
      'Saved.'
    );
    expect(later.querySelector('[role="status"]')).toBeNull();
  });

  it('leaves a non-modal dialog to the page', () => {
    const page = modalLayer('<div id="global-live-region"></div>');
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    dialog.setAttribute('non-modal', '');
    document.body.append(dialog);

    announce('3 results');

    expect(page.textContent).toBe('3 results');
  });
});

it('leaves lines announced one by one when another message is announced', () => {
  const slideout = modalLayer('<span role="status"></span>');
  openLegacyLayer(slideout);
  const region = slideout.querySelector('[role="status"]')!;
  const page = modalLayer('<div role="status"></div>').firstElementChild!;

  announceEach('Upload complete.', {fallback: page});
  announce('3 results');

  expect(region.textContent).toContain('Upload complete.');
  expect(region.textContent).toContain('3 results');
  expect(page.textContent).toBe('');
  vi.advanceTimersByTime(5000);
  expect(region.textContent).toBe('');
});

describe('announceEach()', () => {
  function fallback(): HTMLElement {
    const region = document.createElement('div');
    region.setAttribute('role', 'status');
    document.body.append(region);
    return region;
  }

  const lines = (region: Element) =>
    [...region.children].map((line) => line.textContent);

  it('adds each message as its own line, removing each after 5 seconds', () => {
    const region = fallback();

    announceEach('Saved.', {fallback: region});
    vi.advanceTimersByTime(2000);
    announceEach('Upload complete.', {fallback: region});

    expect(lines(region)).toEqual(['Saved.', 'Upload complete.']);
    vi.advanceTimersByTime(3000);
    expect(lines(region)).toEqual(['Upload complete.']);
    vi.advanceTimersByTime(2000);
    expect(lines(region)).toEqual([]);
  });

  it('adds a dialog a region that reads each line as it’s added', () => {
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);

    announceEach('Upload complete.', {fallback: fallback()});

    const region = dialog.querySelector('[role="status"]');
    expect(region?.getAttribute('aria-atomic')).toBe('false');
  });

  it('speaks in the top layer while one is open', () => {
    const region = fallback();
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);

    announceEach('Upload complete.', {fallback: region});
    vi.advanceTimersByTime(200);

    expect(lines(region)).toEqual([]);
    expect(dialog.querySelector('[role="status"]')?.textContent).toBe(
      'Upload complete.'
    );
  });

  it('speaks in a slideout’s region, which hides the page behind it', () => {
    const region = fallback();
    const slideout = modalLayer('<span role="status"></span>');
    openLegacyLayer(slideout);

    announceEach('Saved.', {fallback: region});

    expect(slideout.querySelector('[role="status"]')!.textContent).toBe(
      'Saved.'
    );
    expect(lines(region)).toEqual([]);
  });
});

it('routes Craft.cp.announce() here', () => {
  class CP {
    announce(_message: string) {}
  }
  vi.stubGlobal('Craft', {CP});
  installAnnouncer();

  new CP().announce('From a plugin');

  expect(announcement.value).toBe('From a plugin');
});
