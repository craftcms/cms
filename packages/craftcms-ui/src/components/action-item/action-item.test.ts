import {expect, test, vi} from 'vite-plus/test';
import {html, render} from 'lit';

import * as confirmDialog from '@src/utilities/confirm-dialog';
import './action-item.js';
import '../button/button.js';

async function mount(template: unknown) {
  const host = document.createElement('div');
  document.body.append(host);
  render(template as never, host);
  const element = host.firstElementChild as HTMLElement & {
    updateComplete: Promise<unknown>;
  };
  await element.updateComplete;
  return element;
}

function flagged(element: HTMLElement): boolean {
  return !!element.shadowRoot?.querySelector('.action-item__suffix.a11y-error');
}

test('a plain suffix is not flagged', async () => {
  const item = await mount(
    html`<craft-action-item>
      Duplicate <span slot="suffix">⌘D</span>
    </craft-action-item>`
  );

  expect(flagged(item)).toBe(false);
});

test('an empty suffix is not flagged', async () => {
  const item = await mount(
    html`<craft-action-item>Duplicate</craft-action-item>`
  );

  expect(flagged(item)).toBe(false);
});

test('a button in the suffix is flagged', async () => {
  const item = await mount(
    html`<craft-action-item>
      Duplicate
      <craft-button slot="suffix" aria-label="More">…</craft-button>
    </craft-action-item>`
  );

  expect(flagged(item)).toBe(true);
});

test('a native control in the suffix is flagged', async () => {
  const item = await mount(
    html`<craft-action-item>
      Duplicate <input slot="suffix" aria-label="Rename" />
    </craft-action-item>`
  );

  expect(flagged(item)).toBe(true);
});

test('a link in the suffix is flagged', async () => {
  const item = await mount(
    html`<craft-action-item>
      Duplicate <a slot="suffix" href="/help">Help</a>
    </craft-action-item>`
  );

  expect(flagged(item)).toBe(true);
});

test('marks its own button as current, not just the host', async () => {
  const item = document.createElement('craft-action-item');
  item.textContent = 'Blog';
  document.body.append(item);
  await item.updateComplete;

  const button = () => item.shadowRoot?.querySelector('button');
  expect(button()?.hasAttribute('aria-current')).toBe(false);

  item.current = true;
  await item.updateComplete;

  expect(button()?.getAttribute('aria-current')).toBe('true');
});

test('stops resetting its state once it is removed', async () => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  try {
    const item = (await mount(
      html`<craft-action-item
        .action=${{type: 'event', name: 'action-item-test'}}
        .feedbackDuration=${10}
      >
        Duplicate
      </craft-action-item>`
    )) as unknown as HTMLElement & {feedbackDuration: number};
    const states: string[] = [];
    item.addEventListener('craft-state-change', (event) => {
      states.push((event as CustomEvent<{state: string}>).detail.state);
    });

    const succeeded = new Promise<void>((resolve) => {
      item.addEventListener('craft-state-change', () => resolve(), {
        once: true,
      });
    });
    item.click();
    await succeeded;
    expect(states).toEqual(['success']);
    item.remove();
    await vi.advanceTimersByTimeAsync(item.feedbackDuration * 3);

    expect(states).toEqual(['success']);
  } finally {
    vi.useRealTimers();
  }
});

test('loads only once its request is sent, and passes on the response when it succeeds', async () => {
  let answer!: (confirmed: boolean) => void;
  vi.spyOn(confirmDialog, 'confirmInDialog').mockReturnValue(
    new Promise((resolve) => {
      answer = resolve;
    })
  );
  const body = {plugin: {handle: 'seo', isInstalled: true}, message: 'Done.'};
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify(body)))
  );
  const item = await mount(
    html`<craft-action-item
      .action=${{type: 'http', url: '/actions/x', confirm: 'Sure?'}}
    >
      Install
    </craft-action-item>`
  );
  const details: Array<{state: string; data?: unknown}> = [];
  const succeeded = new Promise<void>((resolve) => {
    item.addEventListener('craft-state-change', (event) => {
      const {detail} = event as CustomEvent<{state: string; data?: unknown}>;
      details.push(detail);
      if (detail.state === 'success') {
        resolve();
      }
    });
  });

  item.click();
  await vi.waitFor(() => expect(answer).toBeTypeOf('function'));
  expect(details).toEqual([]);

  answer(true);
  await succeeded;

  expect(details.map(({state}) => state)).toEqual(['loading', 'success']);
  expect(details[1]?.data).toEqual(body);
  item.remove();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

test('announces its shortcut on its control', async () => {
  vi.spyOn(navigator, 'platform', 'get').mockReturnValue('Win32');
  const item = await mount(
    html`<craft-action-item shortcut='{"key": "S", "shift": true}'>
      Save and add another
    </craft-action-item>`
  );

  expect(
    item.shadowRoot
      ?.querySelector('[part="control"]')
      ?.getAttribute('aria-keyshortcuts')
  ).toBe('Control+Shift+S');
  vi.restoreAllMocks();
});

test('a link to another host opens in a new tab and says so', async () => {
  const item = await mount(
    html`<craft-action-item href="https://craftcms.com/"
      >Craft CMS</craft-action-item
    >`
  );
  const link = item.shadowRoot!.querySelector('a')!;

  expect(link.getAttribute('target')).toBe('_blank');
  expect(link.getAttribute('rel')).toBe('noopener');
  expect(link.textContent).toContain('Opens in a new window');
});

test('a link to this host opens in the same tab', async () => {
  const item = await mount(
    html`<craft-action-item href="/admin/entries">Entries</craft-action-item>`
  );
  const link = item.shadowRoot!.querySelector('a')!;

  expect(link.hasAttribute('target')).toBe(false);
  expect(link.textContent).not.toContain('Opens in a new window');
});

test('exposes a disabled button or link item as disabled, and keeps it focusable', async () => {
  for (const template of [
    html`<craft-action-item disabled>Duplicate</craft-action-item>`,
    html`<craft-action-item disabled href="/duplicate"
      >Duplicate</craft-action-item
    >`,
  ]) {
    const item = await mount(template);
    const control =
      item.shadowRoot!.querySelector<HTMLElement>('[part="control"]')!;

    expect(control.getAttribute('aria-disabled')).toBe('true');
    expect(control.hasAttribute('disabled')).toBe(false);
    expect(control.tabIndex).toBe(0);
  }
});

test('keeps a disabled item’s clicks from anything listening to it, and from following its link', async () => {
  const heard = vi.fn();
  const item = await mount(
    html`<craft-action-item disabled href="/duplicate" @click=${heard}
      >Duplicate</craft-action-item
    >`
  );
  item.parentElement!.addEventListener('click', heard);
  const control =
    item.shadowRoot!.querySelector<HTMLElement>('[part="control"]')!;
  const click = () => {
    const event = new MouseEvent('click', {
      bubbles: true,
      cancelable: true,
      composed: true,
    });
    control.dispatchEvent(event);
    return event;
  };

  expect(click().defaultPrevented).toBe(true);
  expect(heard).not.toHaveBeenCalled();

  (item as unknown as {disabled: boolean}).disabled = false;
  await item.updateComplete;
  const enabledClick = click();
  enabledClick.preventDefault();

  expect(heard).toHaveBeenCalledTimes(2);
});
