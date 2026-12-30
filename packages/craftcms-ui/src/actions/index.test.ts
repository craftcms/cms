import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {actionClient} from '@src/utilities/api/actionClient';
import * as confirmDialog from '@src/utilities/confirm-dialog';
import * as focusReturn from '@src/utilities/focus-return';
import {runAction} from './index';

afterEach(() => {
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function listen(name: string): Promise<CustomEvent> {
  return new Promise((resolve) =>
    window.addEventListener(name, (event) => resolve(event as CustomEvent), {
      once: true,
    })
  );
}

describe('event actions', () => {
  it('pass the trigger and a returnFocus resolver for it', async () => {
    document.body.innerHTML = `
      <craft-action-menu>
        <button slot="invoker">Actions</button>
        <div slot="content" hidden><button>Copy</button></div>
      </craft-action-menu>
    `;
    const invoker = document.querySelector('[slot="invoker"]');
    const trigger = document.querySelector('[slot="content"] button')!;
    const received = listen('test:action');

    await runAction(
      {type: 'event', name: 'test:action', detail: {value: 1}},
      {trigger}
    );
    const {detail} = await received;

    expect(detail.value).toBe(1);
    expect(detail.trigger).toBe(trigger);
    expect(detail.returnFocus()).toBe(invoker);
  });

  it('only work out returnFocus when a listener reads it', async () => {
    const focusReturnFor = vi.spyOn(focusReturn, 'focusReturnFor');
    const trigger = document.createElement('button');
    document.body.append(trigger);
    const received = listen('test:action');

    await runAction({type: 'event', name: 'test:action'}, {trigger});
    const {detail} = await received;

    expect(focusReturnFor).not.toHaveBeenCalled();
    void detail.returnFocus;
    void detail.returnFocus;
    expect(focusReturnFor).toHaveBeenCalledTimes(1);
  });
});

describe('http actions that require an elevated session', () => {
  const action = {
    type: 'http',
    url: '/actions/auth/remove-method',
    requireElevatedSession: true,
  } as const;

  function hostAnswers(confirmed: boolean): void {
    window.addEventListener(
      'craft:require-elevated-session',
      (event) => {
        (event as CustomEvent).detail.confirmed = Promise.resolve(confirmed);
      },
      {once: true}
    );
  }

  it('send the request once the session is elevated', async () => {
    const fetch = vi.fn().mockResolvedValue(new Response('{}'));
    vi.stubGlobal('fetch', fetch);
    hostAnswers(true);

    await runAction(action);

    expect(fetch).toHaveBeenCalledOnce();
  });

  it('report sending the request and resolve with its response', async () => {
    const body = {widget: {handle: 'x'}, message: 'Saved.'};
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(new Response(JSON.stringify(body)))
    );
    hostAnswers(true);
    const onRequest = vi.fn();

    await expect(runAction(action, {onRequest})).resolves.toEqual(body);
    expect(onRequest).toHaveBeenCalledOnce();
  });

  it('send nothing when the user cancels', async () => {
    const onRequest = vi.fn();
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    hostAnswers(false);

    await expect(runAction(action, {onRequest})).resolves.toBeUndefined();

    expect(fetch).not.toHaveBeenCalled();
    expect(onRequest).not.toHaveBeenCalled();
  });
});

describe('actions with a confirm question', () => {
  function answer(confirmed: boolean) {
    return vi
      .spyOn(confirmDialog, 'confirmInDialog')
      .mockResolvedValue(confirmed);
  }

  it('ask in a dialog named by the label, and send the request once confirmed', async () => {
    const ask = answer(true);
    const fetch = vi.fn().mockResolvedValue(new Response('{}'));
    vi.stubGlobal('fetch', fetch);

    await runAction({
      type: 'http',
      url: '/actions/releases/delete',
      confirm: {message: 'Delete this release?', label: 'Delete release'},
    });

    expect(ask).toHaveBeenCalledWith({
      label: 'Delete release',
      message: 'Delete this release?',
      confirmLabel: 'Delete release',
      variant: 'primary',
    });
    expect(fetch).toHaveBeenCalledOnce();
  });

  it.each([
    ['danger', 'danger'],
    ['danger-plain', 'danger'],
    ['small danger-plain', 'danger'],
    ['plain', 'primary'],
  ])('take a %s control’s variant as %s', async (triggerVariant, variant) => {
    const ask = answer(true);
    const trigger = document.createElement('craft-action-item');
    trigger.setAttribute('variant', triggerVariant);
    const received = listen('test:action');

    await runAction(
      {type: 'event', name: 'test:action', confirm: 'Remove it?'},
      {trigger}
    );
    await received;

    expect(ask).toHaveBeenCalledWith({
      label: 'Confirm action',
      message: 'Remove it?',
      confirmLabel: 'Continue',
      variant,
    });
  });

  it('take their title from the control that ran them when none is given', async () => {
    const ask = answer(true);
    const trigger = document.createElement('craft-action-item');
    trigger.textContent = '  Delete   entry ';
    const received = listen('test:action');

    await runAction(
      {type: 'event', name: 'test:action', confirm: 'Remove it?'},
      {trigger}
    );
    await received;

    expect(ask).toHaveBeenCalledWith(
      expect.objectContaining({label: 'Delete entry'})
    );
  });

  it('do nothing when the question is declined', async () => {
    answer(false);
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    const dispatched = vi.fn();
    window.addEventListener('test:action', dispatched);
    const download = vi.spyOn(HTMLAnchorElement.prototype, 'click');

    await runAction({type: 'http', url: '/actions/x', confirm: 'Sure?'});
    await runAction({type: 'event', name: 'test:action', confirm: 'Sure?'});
    await runAction({type: 'download', url: '/file.zip', confirm: 'Sure?'});

    window.removeEventListener('test:action', dispatched);
    expect(fetch).not.toHaveBeenCalled();
    expect(dispatched).not.toHaveBeenCalled();
    expect(download).not.toHaveBeenCalled();
  });
});

describe('non-GET download actions', () => {
  it('fall back to the raw filename when Content-Disposition has malformed percent-encoding', async () => {
    vi.spyOn(actionClient, 'request').mockResolvedValue({
      data: new Blob(['csv']),
      headers: {
        'content-disposition': 'attachment; filename="100%report.csv"',
      },
    } as never);
    const createObjectURL = vi
      .spyOn(URL, 'createObjectURL')
      .mockReturnValue('blob:test');
    const revokeObjectURL = vi
      .spyOn(URL, 'revokeObjectURL')
      .mockImplementation(() => {});
    let downloadedName = '';
    const click = vi
      .spyOn(HTMLAnchorElement.prototype, 'click')
      .mockImplementation(function (this: HTMLAnchorElement) {
        downloadedName = this.download;
      });

    await runAction({
      type: 'download',
      method: 'POST',
      url: '/actions/reports/export',
    });

    expect(click).toHaveBeenCalledOnce();
    expect(downloadedName).toBe('100%report.csv');
    expect(createObjectURL).toHaveBeenCalledOnce();
    expect(revokeObjectURL).toHaveBeenCalledWith('blob:test');
  });

  it('decode valid percent-encoded filenames from Content-Disposition', async () => {
    vi.spyOn(actionClient, 'request').mockResolvedValue({
      data: new Blob(['pdf']),
      headers: {
        'content-disposition': "attachment; filename*=UTF-8''hello%20world.pdf",
      },
    } as never);
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:test');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    let downloadedName = '';
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement
    ) {
      downloadedName = this.download;
    });

    await runAction({
      type: 'download',
      method: 'POST',
      url: '/actions/reports/export',
    });

    expect(downloadedName).toBe('hello world.pdf');
  });
});
