import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import type {UploadOptions, UploadState} from '@/upload-client';
import type {LitElement} from 'lit';
import type {FileUploadNotificationElement} from './file-upload-notification.ce';

vi.mock('@/modules/queue/queue', () => ({
  QueueService: {getInstance: () => ({runQueue: vi.fn(async () => {})})},
}));

const ui = vi.hoisted(() => ({on: vi.fn(), post: vi.fn(), visit: vi.fn()}));
vi.mock('@inertiajs/vue3', () => ({router: {on: ui.on, visit: ui.visit}}));
vi.mock('@craftcms/ui', () => ({
  t: (message: string, parameters?: Record<string, string | number>) =>
    message.includes('{filename}')
      ? message.replace(/\{(\w+)(?:, number)?\}/g, (_, key) =>
          String(parameters?.[key])
        )
      : parameters?.num
        ? `${parameters.num} files uploaded.`
        : message,
  actionClient: {post: ui.post},
}));

const compareModal = vi.hoisted(() => vi.fn());
vi.mock('./open-upload-duplicates-modal', () => ({
  openUploadDuplicatesModal: compareModal,
}));

const notices: HTMLElement[] = [];
/** What the notices announced, and whether each was announced on appearing. */
const announced: string[] = [];
const announcedOnShow: boolean[] = [];
/** Type changes and finished choices, in order. */
const events: string[] = [];
function displayNotice(
  message: string,
  {details, announce}: {details: HTMLElement; announce?: boolean}
) {
  announcedOnShow.push(announce !== false);
  const notice = document.createElement('div');
  const title = document.createElement('strong');
  title.textContent = message;
  notice.append(title, details);
  document.body.append(notice);
  notices.push(notice);
  return {
    updateMessage: (text: string, {announce = true} = {}) => {
      title.textContent = text;
      if (announce) announced.push(text);
    },
    setType: async (type: string) => void events.push(`type: ${type}`),
    doneWaiting: () => void events.push('done waiting'),
    announce: (text: string, {action = false} = {}) =>
      announced.push(action ? `${text} [needs a choice]` : text),
    close: () => notice.remove(),
    on: (_event: string, callback: () => void) => queueMicrotask(callback),
    $closeBtn: {hide: () => {}, on: () => {}},
  };
}
function showPersistentNotice(
  message: string,
  details: HTMLElement,
  {onClose, announce}: {onClose?: () => void; announce?: boolean} = {}
) {
  const notice = displayNotice(message, {details, announce});
  return {
    close: () => {
      onClose?.();
      notice.close();
    },
    retitle: (title: string) => notice.updateMessage(title, {announce: false}),
    announce: notice.announce,
    retype: notice.setType,
    doneWaiting: notice.doneWaiting,
  };
}
vi.mock('@/modules/messages/messages', () => ({
  showNotice: displayNotice,
  showPersistentNotice,
  showError: vi.fn(),
}));

async function clickNotice(index: number, label: string): Promise<void> {
  await Promise.all(
    [
      ...notices[index]!.querySelectorAll<LitElement>(
        'craft-file-upload-notification, craft-asset-conflict-resolution'
      ),
    ].map((element) => element.updateComplete)
  );
  const button = [
    ...notices[index]!.querySelectorAll<HTMLElement>('craft-button'),
  ].find((button) => visibleText(button) === label && !button.hidden);
  expect(button, `Visible ${label} button`).toBeDefined();
  button!.click();
}

/** A button's text without its visually hidden context. */
function visibleText(button: HTMLElement): string {
  const copy = button.cloneNode(true) as HTMLElement;
  copy.querySelectorAll('.sr-only').forEach((hidden) => hidden.remove());
  return copy.textContent?.trim() ?? '';
}

const transfers: TestUpload[] = [];
class TestUpload {
  state: UploadState = 'ready';
  result = deferred<CraftCms.Cms.Asset.Data.UploadResult>();
  upload = vi.fn(() => {
    this.state = 'uploading';
    this.options.onStateChange?.(this.state);
    return this.result.promise;
  });
  get canPause(): boolean {
    return this.state === 'uploading';
  }
  pause = vi.fn(() => {
    this.state = 'paused';
    this.options.onStateChange?.(this.state);
  });
  resume = vi.fn(() => {
    this.state = 'uploading';
    this.options.onStateChange?.(this.state);
  });
  cancel = vi.fn(async () => {
    this.state = 'canceled';
    this.result.reject(new Error('Canceled'));
  });
  constructor(
    public file: File,
    public options: UploadOptions
  ) {
    // A queued upload can be canceled before its promise has a consumer.
    void this.result.promise.catch(() => {});
    transfers.push(this);
  }
  complete(result: CraftCms.Cms.Asset.Data.UploadResult = {assetId: 12}): void {
    this.state = 'completed';
    this.options.onStateChange?.(this.state);
    this.result.resolve(result);
  }
  // Like the real upload: failed with no message, then the error
  fail(message: string): void {
    this.state = 'failed';
    this.options.onStateChange?.(this.state);
    this.result.reject(new Error(message));
  }
}
vi.mock('@/upload-client', () => ({
  FileUpload: class {
    constructor(file: File, options: UploadOptions) {
      return new TestUpload(file, options);
    }
  },
}));

import {AssetUploadQueue} from './asset-upload-queue';
import {createFileUploadNotification} from './upload-notification';

let queue: AssetUploadQueue;
const destination = {folderId: 7, url: '/admin/assets/images', label: 'Images'};
const file = () => new File(['contents'], 'photo.png');
const conflict = {
  assetId: 21,
  filename: 'photo.png',
  conflict: 'That filename exists.',
  conflictingAssetId: 20,
};
const chip = (id: number, title: string) => ({
  id,
  title,
  url: `/admin/assets/edit/${id}`,
  chipHtml: `<craft-chip data-id="${id}"><a class="label-link" href="/admin/assets/edit/${id}"><span>${title}</span></a></craft-chip>`,
  thumbUrl: null,
  alt: null,
  luminance: null,
  filename: 'photo.png',
  width: null,
  height: null,
  size: null,
  extension: 'png',
  location: 'Images',
  dateCreated: null,
  uploader: null,
});
const duplicated = {
  assetId: 12,
  duplicates: [chip(5, 'Harbor at dusk')],
};

beforeEach(() => {
  compareModal.mockReset();
  ui.on.mockReset().mockReturnValue(vi.fn());
  ui.visit.mockReset();
  transfers.length = 0;
  notices.length = 0;
  announced.length = 0;
  announcedOnShow.length = 0;
  events.length = 0;
  ui.post.mockReset().mockResolvedValue({data: {}});
  vi.stubGlobal('Craft', {
    csrfTokenValue: 'token',
  });
  queue = new AssetUploadQueue();
});

afterEach(async () => {
  await queue.cancelAll();
  document.body.replaceChildren();
  vi.unstubAllGlobals();
});

it.each(['paused', 'failed'] as const)(
  'restarts progress estimates after an upload is %s',
  async (state) => {
    const now = vi.spyOn(Date, 'now').mockReturnValue(1000);
    const notice = createFileUploadNotification(
      new File(['a'.repeat(1000)], 'file.txt'),
      {
        retry: vi.fn(),
        cancel: vi.fn(),
        pause: vi.fn(),
        resume: vi.fn(),
      }
    );
    const details = notices[0]!.querySelector<FileUploadNotificationElement>(
      'craft-file-upload-notification'
    )!;

    try {
      notice.updateState('uploading');
      notice.updateProgress(100);
      expect(details.speed).toBe(0);
      now.mockReturnValue(2000);
      notice.updateProgress(200);
      expect(details.speed).toBe(100);

      notice.updateState(state);
      expect(details.speed).toBe(0);
      now.mockReturnValue(102000);
      notice.updateState('uploading');
      notice.updateProgress(200);
      now.mockReturnValue(103000);
      notice.updateProgress(300);
      expect(details.speed).toBe(100);

      notice.updateProgress(100);
      expect(details.speed).toBe(0);
      now.mockReturnValue(104000);
      notice.updateProgress(200);
      expect(details.speed).toBe(100);
      notice.updateState('completing');
      await details.updateComplete;
      expect(details.speed).toBe(0);
      expect(details.textContent).toContain('Saving file…');
    } finally {
      now.mockRestore();
      notice.close();
    }
  }
);

it('starts selections in parallel and retains their original destinations', async () => {
  const folder = {...destination};
  queue.enqueue(file(), folder, []);
  queue.enqueue(file(), {...destination, folderId: 8}, []);
  folder.folderId = 99;

  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalledOnce());
  expect(transfers[1]!.upload).toHaveBeenCalledOnce();
  expect(transfers.map((transfer) => transfer.options.parameters)).toEqual([
    {folderId: 7},
    {folderId: 8},
  ]);

  transfers[0]!.complete();
  transfers[1]!.complete();
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(transfers[0]!.cancel).not.toHaveBeenCalled();
});

it('holds uploads that look like images already uploaded, linking to them', async () => {
  queue.enqueue(file(), destination, []);
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[1]!.upload).toHaveBeenCalledOnce());

  transfers[0]!.complete(duplicated);
  transfers[1]!.complete({assetId: 13, duplicates: []});
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain(
      'looks like an image you already have.'
    )
  );
  expect(queue.hasPending).toBe(true);
  const details = notices[0]!.querySelector<
    HTMLElement & {updateComplete: Promise<boolean>}
  >('craft-upload-duplicates-notification')!;
  await details.updateComplete;
  const link = details.querySelector('a')!;
  expect(link.textContent).toBe('Harbor at dusk');
  expect(link.getAttribute('href')).toBe('/admin/assets/edit/5');

  link.click();
  expect(ui.visit).toHaveBeenCalledWith('/admin/assets/edit/5');

  await clickNotice(0, 'Keep');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(ui.post).not.toHaveBeenCalled();
});

it.each([
  [1, '“photo.png” looks like an image you already have.'],
  [2, '“photo.png” looks like 2 images you already have.'],
])(
  'leaves discarding and replacing an upload that looks like a copy of %i to the comparison',
  async (count, message) => {
    await uploadDuplicate({
      ...duplicated,
      duplicates: [chip(5, 'Harbor at dusk'), chip(6, 'Harbor at night')].slice(
        0,
        count
      ),
    });
    expect(notices[0]!.textContent).toContain(message);
    expect(
      [...notices[0]!.querySelectorAll('craft-button')].map((button) =>
        button.textContent?.trim()
      )
    ).toEqual(['Keep photo.png', 'Compare photo.png']);
  }
);

it('replaces the image picked in the comparison, of several an upload looks like a copy of', async () => {
  const duplicates = [...duplicated.duplicates, chip(6, 'Harbor at night')];
  const luminance = [[[0.3, 0.9]]];
  await uploadDuplicate({...duplicated, duplicates, luminance});
  compareModal.mockResolvedValue({choice: 'replace', assetId: 6});

  await clickNotice(0, 'Compare');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(compareModal).toHaveBeenCalledWith({
    file: expect.objectContaining({name: 'photo.png'}),
    location: 'Images',
    duplicates,
    luminance,
  });
  expect(ui.post).toHaveBeenCalledExactlyOnceWith(
    '/admin/actions/assets/resolve-upload-conflict',
    {sourceAssetId: 12, assetId: 6}
  );
});

it('keeps an upload held when its comparison is closed without a choice', async () => {
  await uploadDuplicate();
  compareModal.mockResolvedValue(undefined);

  await clickNotice(0, 'Compare');
  await vi.waitFor(() => expect(compareModal).toHaveBeenCalledOnce());
  await Promise.resolve();
  expect(queue.hasPending).toBe(true);
  expect(ui.post).not.toHaveBeenCalled();

  await clickNotice(0, 'Keep');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
});

it('discards an upload that looks like a copy when its comparison discards it', async () => {
  await uploadDuplicate();
  compareModal.mockResolvedValue({choice: 'cancel', assetId: 5});
  await clickNotice(0, 'Compare');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(ui.post).toHaveBeenCalledWith('/admin/actions/assets/delete-asset', {
    assetId: 12,
  });
});

it('holds a copy after keeping both files for its filename conflict', async () => {
  await uploadConflict({...conflict, duplicates: duplicated.duplicates});
  await clickNotice(0, 'Keep both');
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain(
      'looks like an image you already have.'
    )
  );
  expect(queue.hasPending).toBe(true);

  compareModal.mockResolvedValue({choice: 'replace', assetId: 5});
  await clickNotice(0, 'Compare');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(ui.post).toHaveBeenCalledWith(
    '/admin/actions/assets/resolve-upload-conflict',
    {sourceAssetId: 21, assetId: 5}
  );
});

it('pauses and resumes from the notification while other files keep uploading', async () => {
  queue.enqueue(file(), destination, []);
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalledOnce());

  await clickNotice(0, 'Pause');
  expect(transfers[0]!.pause).toHaveBeenCalledOnce();
  expect(queue.hasPending).toBe(true);
  expect(transfers[1]!.upload).toHaveBeenCalledOnce();
  const leaving = new Event('beforeunload', {cancelable: true});
  window.dispatchEvent(leaving);
  expect(leaving.defaultPrevented).toBe(true);

  await clickNotice(0, 'Resume');
  expect(transfers[0]!.resume).toHaveBeenCalledOnce();
  expect(transfers[0]!.upload).toHaveBeenCalledOnce();
  transfers[0]!.complete();
  transfers[1]!.complete();
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
});

it('leaves failures actionable, continues the queue, and retries the same transfer', async () => {
  queue.enqueue(file(), destination, []);
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalled());
  transfers[0]!.fail('You no longer have permission to upload here.');
  await vi.waitFor(() => expect(transfers[1]!.upload).toHaveBeenCalled());
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain(
      'You no longer have permission to upload here.'
    )
  );
  transfers[0]!.result = deferred();
  await clickNotice(0, 'Retry');
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalledTimes(2));
  transfers[1]!.complete();
  transfers[0]!.complete();
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
});

it('resolves a conflict from its notification without blocking later uploads', async () => {
  queue.enqueue(file(), destination, []);
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalled());
  transfers[0]!.complete(conflict);
  await vi.waitFor(() => expect(transfers[1]!.upload).toHaveBeenCalled());
  expect(document.querySelector('craft-dialog')).toBeNull();
  expect(notices[0]!.isConnected).toBe(true);
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain(conflict.conflict)
  );

  await clickNotice(0, 'Keep both');
  transfers[1]!.complete();
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(ui.post).not.toHaveBeenCalled();
});

it.each([
  [conflict, {sourceAssetId: 21, assetId: 20}],
  [
    {...conflict, conflictingAssetId: null},
    {sourceAssetId: 21, targetFilename: 'photo.png'},
  ],
])(
  'resolves an indexed or unindexed filename conflict only on request',
  async (result, parameters) => {
    await uploadConflict(result);
    await clickNotice(0, 'Replace');
    await vi.waitFor(() => expect(queue.hasPending).toBe(false));
    expect(ui.post).toHaveBeenCalledWith(
      '/admin/actions/assets/resolve-upload-conflict',
      parameters
    );
  }
);

it('retains a conflict and its error when replacement fails', async () => {
  await uploadConflict();
  ui.post.mockRejectedValue(new Error('The destination was deleted.'));
  await clickNotice(0, 'Replace');
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain('The destination was deleted.')
  );
  expect(queue.hasPending).toBe(true);
  await clickNotice(0, 'Keep both');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
});

it('titles a held copy’s notification for why it’s waiting, and the file again while it saves', async () => {
  await uploadDuplicate();
  const title = () => notices[0]!.querySelector('strong')!.textContent;
  expect(title()).toBe('Possible duplicate upload');

  const saving = deferred<{data: object}>();
  ui.post.mockReturnValue(saving.promise);
  compareModal.mockResolvedValue({choice: 'replace', assetId: 5});
  await clickNotice(0, 'Compare');

  await vi.waitFor(() => expect(title()).toBe('photo.png'));
  expect(events).toContain('done waiting');
  saving.resolve({data: {}});
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
});

it('announces only the moments that matter: not each file or its progress', async () => {
  await uploadDuplicate();

  expect(announcedOnShow).toEqual([false]);
  expect(announced).toEqual([
    'Possible duplicate upload. “photo.png” looks like an image you already have. [needs a choice]',
  ]);
});

it('announces a filename conflict', async () => {
  await uploadConflict();

  expect(announced).toEqual(['That filename exists. [needs a choice]']);
});

it('announces an upload that fails, by name', async () => {
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalled());

  transfers[0]!.fail('This file extension is not allowed.');

  await vi.waitFor(() =>
    expect(announced).toEqual([
      'photo.png. This file extension is not allowed. [needs a choice]',
    ])
  );
  expect(events).toContain('type: error');
});

it('shows why a choice failed for an upload that looks like a copy', async () => {
  await uploadDuplicate();
  compareModal.mockResolvedValue({choice: 'replace', assetId: 5});
  ui.post.mockRejectedValue(new Error('The image was deleted.'));

  await clickNotice(0, 'Compare');

  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain('The image was deleted.')
  );
  expect(announced.at(-1)).toBe('The image was deleted. [needs a choice]');
  expect(queue.hasPending).toBe(true);
});

it('discards the uploaded copy when canceling a conflict', async () => {
  await uploadConflict();
  await clickNotice(0, 'Discard upload');
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(ui.post).toHaveBeenCalledWith('/admin/actions/assets/delete-asset', {
    assetId: 21,
  });
});

it('cancels one file without interrupting parallel transfers', async () => {
  queue.enqueue(file(), destination, []);
  queue.enqueue(file(), destination, []);
  await clickNotice(1, 'Cancel');
  transfers[0]!.complete();
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(transfers[1]!.upload).toHaveBeenCalledOnce();
  expect(transfers[1]!.cancel).toHaveBeenCalledOnce();
});

it('clears queued work without canceling a final save or displaying its result', async () => {
  queue.enqueue(file(), destination, []);
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalled());
  transfers[0]!.state = 'completing';
  const changed = vi.fn();
  queue.addEventListener('change', changed);

  await queue.cancelAll();
  expect(queue.hasPending).toBe(false);
  expect(transfers[0]!.cancel).not.toHaveBeenCalled();
  expect(transfers[1]!.cancel).toHaveBeenCalledOnce();
  transfers[0]!.complete();
  await Promise.resolve();
  expect(changed).not.toHaveBeenCalled();
  expect(document.body.textContent).not.toContain('Upload complete.');
  expect(transfers[1]!.upload).toHaveBeenCalledOnce();
});

it('groups completed files from one selection into one destination notice', async () => {
  const selection: File[] = [];
  queue.enqueue(file(), destination, selection);
  queue.enqueue(file(), destination, selection);
  transfers[0]!.complete();
  await vi.waitFor(() => expect(transfers[1]!.upload).toHaveBeenCalled());
  transfers[1]!.complete();
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));

  expect(document.body.textContent).toContain('2 files uploaded.');
  const links = document.querySelectorAll('a');
  expect(links).toHaveLength(1);
  expect(links[0]!.getAttribute('href')).toBe(destination.url);
  expect(links[0]!.textContent?.trim()).toBe(destination.label);
});

it('keeps uploads on ordinary visits and cancels them on authentication visits', async () => {
  queue.enqueue(file(), destination, []);
  const navigate = ui.on.mock.calls[0]![1];
  navigate({detail: {page: {component: 'entries/Edit'}}});
  expect(queue.hasPending).toBe(true);
  navigate({detail: {page: {component: 'auth/Login'}}});
  await vi.waitFor(() => expect(queue.hasPending).toBe(false));
  expect(transfers[0]!.cancel).toHaveBeenCalledOnce();
  const idle = new Event('beforeunload', {cancelable: true});
  window.dispatchEvent(idle);
  expect(idle.defaultPrevented).toBe(false);
});

async function uploadConflict(
  result: CraftCms.Cms.Asset.Data.UploadResult = conflict
): Promise<void> {
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalled());
  transfers[0]!.complete(result);
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain(result.conflict!)
  );
}

async function uploadDuplicate(
  result: CraftCms.Cms.Asset.Data.UploadResult = duplicated
): Promise<void> {
  queue.enqueue(file(), destination, []);
  await vi.waitFor(() => expect(transfers[0]!.upload).toHaveBeenCalled());
  transfers[0]!.complete(result);
  await vi.waitFor(() =>
    expect(notices[0]!.textContent).toContain('you already have.')
  );
}

function deferred<T>(): {
  promise: Promise<T>;
  resolve: (value: T) => void;
  reject: (reason: Error) => void;
} {
  let resolve!: (value: T) => void;
  let reject!: (reason: Error) => void;
  const promise = new Promise<T>((success, failure) => {
    resolve = success;
    reject = failure;
  });
  return {promise, resolve, reject};
}
