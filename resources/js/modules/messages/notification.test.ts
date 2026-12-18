import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import './components/cp-messages';
import {Notification} from './notification';
import {listedShortcuts} from '@/common/shortcuts';
import '@/test/plugin-dialog';
import {iconSvg} from '@/common/craft/icon-svg';

vi.mock('@/common/craft/icon-svg', () => ({
  iconSvg: vi.fn(async () => null),
}));
vi.mock('@/modules/element-thumb-loader/globals', () => ({
  loadElementThumbs: () => {},
}));

async function shown(
  type: string,
  message: string,
  settings = {}
): Promise<Notification> {
  const notification = new Notification(type, message, {
    animate: false,
    ...settings,
  });
  await notification.show();

  return notification;
}

/** The lines the notifications area has announced and not yet removed. */
const announced = () =>
  [
    ...document.querySelectorAll(
      'cp-messages [data-messages-announcements] > *'
    ),
  ].map((line) => line.textContent);

beforeEach(() => {
  vi.stubGlobal('Craft', {notificationDuration: 1000});
  document.body.innerHTML = '<cp-messages></cp-messages>';
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  document.body.innerHTML = '';
});

describe('Notification', () => {
  it('announces each notification once, politely, errors included', async () => {
    await shown('error', 'Couldn’t save.');
    await shown('success', 'Saved.', {details: '3 entries updated.'});

    expect(announced()).toEqual([
      'Couldn’t save.',
      'Saved. 3 entries updated.',
    ]);
    const region = document.querySelector(
      'cp-messages [data-messages-announcements]'
    )!;
    expect(region.getAttribute('role')).toBe('status');
    expect(region.getAttribute('aria-atomic')).toBe('false');
    expect(document.querySelector('cp-messages [role="alert"]')).toBeNull();
  });

  it('keeps toasts out of live regions, so changes inside them aren’t read', async () => {
    const details = document.createElement('div');
    details.innerHTML =
      '<span>0 bytes of 9.5 kB</span> <button>Cancel</button>';
    const notification = await shown('notice', 'portrait-copy.jpg', {details});

    expect(
      notification.element!.closest(
        '[role="status"], [role="alert"], [aria-live]'
      )
    ).toBeNull();
    expect(announced()).toEqual(['portrait-copy.jpg']);

    details.querySelector('span')!.textContent = '9.5 kB of 9.5 kB';
    expect(announced()).toEqual(['portrait-copy.jpg']);
  });

  it('announces what its caller says matters, and new titles', async () => {
    const notification = await shown('notice', 'portrait-copy.jpg', {
      announce: false,
      persist: true,
    });
    expect(announced()).toEqual([]);

    notification.announce('Possible duplicate upload.');
    notification.updateMessage('2 elements copied');
    notification.updateMessage('portrait-copy.jpg', {announce: false});

    expect(announced()).toEqual([
      'Possible duplicate upload.',
      '2 elements copied',
    ]);
  });

  it('starts each line with its type, as its icon shows it', async () => {
    await shown('error', 'Couldn’t save.', {iconLabel: 'Error'});
    const notice = await shown('notice', 'photo.png', {
      iconLabel: 'Notice',
      announce: false,
      persist: true,
    });
    notice.announce('Upload complete.');

    expect(announced()).toEqual([
      'Error: Couldn’t save.',
      'Notice: Upload complete.',
    ]);
  });

  it('says where to act on a notification that needs a choice', async () => {
    const notice = await shown('notice', 'photo.png', {
      iconLabel: 'Notice',
      announce: false,
      persist: true,
    });

    notice.announce('Possible duplicate upload.', {action: true});

    expect(announced()).toEqual([
      expect.stringMatching(
        /^Notice: Possible duplicate upload\. This needs your choice\. Go to messages \((Option|Alt) Shift M\)\.$/
      ),
    ]);
  });

  it('says it’ll remind of the choice once an open dialog closes, as the messages are behind it', async () => {
    const notice = await shown('notice', 'photo.png', {
      iconLabel: 'Notice',
      announce: false,
      persist: true,
    });
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);

    notice.announce('Possible duplicate upload.', {action: true});
    await new Promise((resolve) => setTimeout(resolve, 200));

    expect(dialog.querySelector('[role="status"]')!.textContent).toBe(
      'Notice: Possible duplicate upload. This needs your choice. You’ll be reminded when the dialog closes.'
    );
  });

  it('reminds that a choice is waiting once the dialog it arrived during closes', async () => {
    const notice = await shown('notice', 'photo.png', {
      iconLabel: 'Notice',
      announce: false,
      persist: true,
    });
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    dialog.innerHTML = '<button>Close</button>';
    document.body.append(dialog);
    notice.announce('Possible duplicate upload.', {action: true});

    const page = document.createElement('button');
    document.body.prepend(page);
    dialog.remove();
    page.focus();

    expect(announced()).toEqual([
      expect.stringMatching(
        /^1 message needs your choice\. Go to messages \((Option|Alt) Shift M\)\.$/
      ),
    ]);
  });

  it('counts only choices still waiting in the reminder', async () => {
    const settings = {iconLabel: 'Notice', announce: false, persist: true};
    const first = await shown('notice', 'a.png', settings);
    const second = await shown('notice', 'b.png', settings);
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);
    first.announce('Possible duplicate upload.', {action: true});
    second.announce('Possible duplicate upload.', {action: true});

    first.doneWaiting();
    const page = document.createElement('button');
    document.body.prepend(page);
    dialog.remove();
    page.focus();

    expect(announced()).toEqual([
      expect.stringMatching(/^1 message needs your choice\./),
    ]);
  });

  it('announces notifications that legacy code adds itself, with their type', async () => {
    const legacy = document.createElement('div');
    legacy.className = 'notification';
    legacy.dataset.type = 'error';
    legacy.textContent = 'Plugin settings couldn’t be saved.';
    document.querySelector('cp-messages .message-region')!.append(legacy);

    await vi.waitFor(() =>
      expect(announced()).toEqual(['Error: Plugin settings couldn’t be saved.'])
    );
  });

  it('can become another type, changing its icon, its label and what’s read', async () => {
    const notification = await shown('notice', 'photo.png', {
      icon: 'info',
      iconLabel: 'Notice',
      announce: false,
      persist: true,
    });

    await notification.setType('error');
    notification.announce('This file extension is not allowed.');

    expect(notification.element!.dataset.type).toBe('error');
    expect(
      notification
        .element!.querySelector('.notification-icon')!
        .getAttribute('label')
    ).toBe('Error');
    expect(announced()).toEqual(['Error: This file extension is not allowed.']);
  });

  it('keeps the icon of the type it became last, whichever icon loads first', async () => {
    const notification = await shown('notice', 'photo.png', {
      icon: 'info',
      iconLabel: 'Notice',
      announce: false,
      persist: true,
    });
    const svg = (name: string) => {
      const element = document.createElementNS(
        'http://www.w3.org/2000/svg',
        'svg'
      );
      element.dataset.icon = name;
      return element;
    };
    let loadAlert!: (svg: SVGSVGElement) => void;
    vi.mocked(iconSvg)
      .mockImplementationOnce(
        () => new Promise((resolve) => (loadAlert = resolve))
      )
      .mockImplementationOnce(async () => svg('info'));

    // Failed, then retried before the error icon arrived
    const failed = notification.setType('error');
    await notification.setType('notice');
    loadAlert(svg('alert'));
    await failed;

    const icon = notification.element!.querySelector('.notification-icon')!;
    expect(icon.getAttribute('label')).toBe('Notice');
    expect(icon.querySelector('svg')?.dataset.icon).toBe('info');
  });

  it('closes itself after the notification duration, but not errors or ones with a control', async () => {
    vi.useFakeTimers();
    const success = await shown('success', 'Saved.');
    // A save's chip links to what was saved, and asks for nothing
    const withChip = await shown('success', 'Entry saved.', {
      details:
        '<craft-chip><a class="label-link" href="/admin/entries/1">Blank slate</a></craft-chip>',
    });
    const withUndo = await shown('notice', 'Moved.', {
      details: '<craft-button>Undo</craft-button>',
    });
    const error = await shown('error', 'Couldn’t save.');

    await vi.advanceTimersByTimeAsync(1000);

    expect(success.element!.isConnected).toBe(false);
    expect(withChip.element!.isConnected).toBe(false);
    expect(withUndo.element!.isConnected).toBe(true);
    expect(error.element!.isConnected).toBe(true);
  });

  it('closes from its close button, and says so', async () => {
    const notification = await shown('notice', 'Moved.', {persist: true});
    const closed = vi.fn();
    notification.on('close', closed);

    notification.closeButton!.click();
    await vi.waitFor(() => expect(closed).toHaveBeenCalled());

    expect(notification.element!.isConnected).toBe(false);
  });

  it('stays off screen when it’s closed while still opening', async () => {
    const notification = new Notification('notice', 'Moved.', {animate: false});
    const closed = vi.fn();
    notification.on('close', closed);

    // `close()` lands while `show()` is still awaiting its icon.
    const showing = notification.show();
    const closing = notification.close();
    await Promise.all([showing, closing]);

    expect(document.querySelector('cp-messages .notification')).toBeNull();
    expect(closed).toHaveBeenCalled();
  });

  it.each([
    ['an element', (button: HTMLElement) => button],
    ['a jQuery-style collection', (button: HTMLElement) => [button]],
  ])('takes details as %s', async (_label, wrap) => {
    const button = document.createElement('craft-button');
    button.textContent = 'Undo';

    const notification = await shown('notice', 'Moved.', {
      details: wrap(button),
    });

    const details = notification.element!.querySelector(
      '.notification-details'
    );

    expect(details!.textContent).toBe('Undo');
    expect(details!.firstElementChild).toBe(button);
  });
});

describe('the <cp-messages> stack', () => {
  it('shows the five newest, keeping older ones out of reach', async () => {
    vi.useFakeTimers({toFake: ['Date']});
    const notifications: Notification[] = [];
    for (let i = 0; i < 6; i++) {
      vi.setSystemTime(new Date(2026, 0, 1, 0, 0, i));
      notifications.push(await shown('error', `Error ${i}`));
    }

    expect(notifications[0]!.element!.inert).toBe(true);
    expect(notifications[5]!.element!.inert).toBe(false);
    expect(notifications[5]!.element!.hasAttribute('data-stack-behind')).toBe(
      false
    );
  });
});

describe('focus when a notification closes with focus inside it', () => {
  /** A persistent notification with a link to focus, which doesn't take focus itself. */
  async function withLink(message: string): Promise<Notification> {
    const details = document.createElement('div');
    details.innerHTML = `<a href="#">${message} link</a>`;
    const notification = await shown('notice', message, {
      persist: true,
      details,
    });
    // Each needs its own shown-at time to sort by
    await new Promise((resolve) => setTimeout(resolve, 2));

    return notification;
  }

  /** Focuses a notification's link, coming from `from`. */
  function focusLink(notification: Notification, from: HTMLElement): void {
    from.focus();
    notification.element!.querySelector('a')!.focus();
  }

  beforeEach(() => {
    document.body.insertAdjacentHTML(
      'afterbegin',
      '<main id="content-main" tabindex="-1"><h1>Local Filesystem</h1><button>Upload files</button></main>'
    );
  });

  it('returns focus to where it came from', async () => {
    const notification = await withLink('Saved');
    const opener = document.querySelector('main button') as HTMLElement;
    focusLink(notification, opener);

    await notification.close();

    expect(document.activeElement).toBe(opener);
  });

  it.each(['craft-dialog', 'plugin-dialog'])(
    'returns focus to where it came from before a %s opened from the notification',
    async (tag) => {
      const notification = await withLink('Held');
      const opener = document.querySelector('main button') as HTMLElement;
      focusLink(notification, opener);
      const dialog = document.createElement(tag);
      dialog.innerHTML = '<button>Discard upload</button>';
      document.body.append(dialog);
      focusLink(notification, dialog.querySelector('button')!);
      dialog.remove();

      await notification.close();

      expect(document.activeElement).toBe(opener);
    }
  );

  it('stays in the messages, on the next notification, while any remain', async () => {
    const older = await withLink('Older');
    const newer = await withLink('Newer');
    const opener = document.querySelector('main button') as HTMLElement;
    focusLink(newer, opener);

    await newer.close();

    expect(document.activeElement).toBe(older.element);
  });

  it('moves on to the next notification even when it took focus as it appeared', async () => {
    const older = await withLink('Older');
    const opener = document.querySelector('main button') as HTMLElement;
    opener.focus();
    const details = document.createElement('div');
    details.innerHTML = '<button>Keep both</button>';
    const newer = await shown('notice', 'Newer', {persist: true, details});
    expect(newer.element!.contains(document.activeElement)).toBe(true);

    await newer.close();

    expect(document.activeElement).toBe(older.element);
  });

  it('returns focus to a popover it came from, which isn’t a modal dialog', async () => {
    const notification = await withLink('Saved');
    const popover = document.createElement('div');
    popover.setAttribute('role', 'dialog');
    popover.innerHTML = '<button>Filters</button>';
    document.querySelector('main')!.append(popover);
    const button = popover.querySelector('button')!;
    focusLink(notification, button);

    await notification.close();

    expect(document.activeElement).toBe(button);
  });

  it('moves focus to the next notification when where it came from has gone', async () => {
    const older = await withLink('Older');
    const newer = await withLink('Newer');
    const dialogButton = document.createElement('button');
    document.body.append(dialogButton);
    focusLink(newer, dialogButton);
    dialogButton.remove();

    await newer.close();

    expect(document.activeElement).toBe(older.element);
  });

  it('moves focus to the page heading when the last one closes and where focus came from has gone', async () => {
    const notification = await withLink('Saved');
    const dialogButton = document.createElement('button');
    document.body.append(dialogButton);
    focusLink(notification, dialogButton);
    dialogButton.remove();

    await notification.close();

    expect(document.activeElement).toBe(document.querySelector('main h1'));
  });
});

describe('Clear all', () => {
  const clearAll = () =>
    [...document.querySelectorAll<HTMLElement>('cp-messages .messages-clear')]
      .filter((button) => !button.hidden)
      .find((button) => button.textContent?.trim() === 'Clear all');

  beforeEach(() => {
    document.body.insertAdjacentHTML(
      'afterbegin',
      '<main id="content-main" tabindex="-1"><h1>Local Filesystem</h1><button>Upload files</button></main>'
    );
  });

  it('is offered once two notifications can be closed, closes them all and returns focus', async () => {
    const first = await shown('notice', 'Saved', {persist: true});
    expect(clearAll()).toBeUndefined();
    const second = await shown('error', 'Couldn’t save', {persist: true});
    const opener = document.querySelector('main button') as HTMLElement;
    opener.focus();

    clearAll()!.focus();
    clearAll()!.click();

    await vi.waitFor(() => {
      expect(first.element!.isConnected).toBe(false);
      expect(second.element!.isConnected).toBe(false);
    });
    expect(document.activeElement).toBe(opener);
    expect(clearAll()).toBeUndefined();
  });

  it('leaves notifications that can’t be closed, such as held uploads', async () => {
    await shown('notice', 'Saved', {persist: true});
    const held = await shown('notice', 'Waiting for your choice', {
      persist: true,
    });
    held.closeButton!.hidden = true;
    await shown('notice', 'Moved', {persist: true});

    clearAll()!.click();

    await vi.waitFor(() =>
      expect(
        document.querySelectorAll('cp-messages .notification')
      ).toHaveLength(1)
    );
    expect(held.element!.isConnected).toBe(true);
  });
});

describe('Alt+Shift+M', () => {
  /** Presses it as macOS reports it, where Option+Shift+M types “Â”. Pressing it is tested in a browser, as happy-dom reports Alt as AltGraph. */
  function press(): KeyboardEvent {
    const event = new KeyboardEvent('keydown', {
      key: 'Â',
      code: 'KeyM',
      altKey: true,
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    });
    (document.activeElement ?? document.body).dispatchEvent(event);

    return event;
  }

  beforeEach(() => {
    document.body.insertAdjacentHTML(
      'afterbegin',
      '<main id="content-main" tabindex="-1"><h1>Local Filesystem</h1><button>Upload files</button></main>'
    );
  });

  it('does nothing while there are no messages', () => {
    const opener = document.querySelector('main button') as HTMLElement;
    opener.focus();

    const event = press();

    expect(document.activeElement).toBe(opener);
    expect(event.defaultPrevented).toBe(false);
  });

  it('isn’t offered while a modal dialog hides the messages', async () => {
    await shown('notice', 'Saved', {persist: true});
    const dialog = document.createElement('craft-dialog');
    dialog.setAttribute('open', '');
    document.body.append(dialog);

    expect(listedShortcuts().map(({description}) => description)).not.toContain(
      'Go to messages'
    );
  });

  it('is listed with the keyboard shortcuts while there are messages', async () => {
    expect(listedShortcuts().map(({description}) => description)).not.toContain(
      'Go to messages'
    );

    await shown('notice', 'Saved', {persist: true});

    expect(listedShortcuts().map(({description}) => description)).toContain(
      'Go to messages'
    );
  });
});
