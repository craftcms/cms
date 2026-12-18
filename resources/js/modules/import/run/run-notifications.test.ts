import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import type {RunState} from './run-state';

const mocks = vi.hoisted(() => ({
  on: vi.fn(),
  visit: vi.fn(),
  get: vi.fn(),
  showPersistentNotice: vi.fn(),
  showSuccess: vi.fn(),
  showError: vi.fn(),
  registerMessageOutlet: vi.fn(),
  showMessagesFromResponse: vi.fn(),
  post: vi.fn(),
  close: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
  router: {on: mocks.on, visit: mocks.visit},
}));
vi.mock('@craftcms/ui', () => ({
  t: (message: string, params: Record<string, string> = {}) =>
    message.replace(/\{(\w+)\}/g, (_, key) => params[key] ?? `{${key}}`),
  actionClient: {get: mocks.get},
}));
vi.mock('@craftcms/ui/utilities/api/http', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  http: {post: mocks.post},
  isHttpError: () => false,
}));
vi.mock('@actions/Import/ImportPlansController', () => ({
  runState: {url: () => '/actions/import/run-state'},
  cancelRun: () => ({url: '/actions/import/cancel-run'}),
}));
vi.mock('@/modules/messages/messages', () => ({
  showPersistentNotice: mocks.showPersistentNotice,
  showSuccess: mocks.showSuccess,
  showError: mocks.showError,
  showMessagesFromResponse: mocks.showMessagesFromResponse,
  registerMessageOutlet: mocks.registerMessageOutlet,
}));

function run(overrides: Partial<RunState> = {}): RunState {
  return {
    id: 'run-1',
    url: 'http://localhost/admin/import/activity/run-1',
    status: 'running',
    progress: 40,
    trigger: 'cp',
    user: 'admin',
    dateCreated: '2026-11-23T10:00:00Z',
    started: {label: 'Today at 10:00 AM', title: ''},
    dateStarted: null,
    dateFinished: null,
    steps: {},
    ...overrides,
  };
}

/** Sets the notifier up afresh, as a page load does. */
async function setUp() {
  vi.resetModules();
  const {setUpImportRunNotifications} = await import('./run-notifications');
  setUpImportRunNotifications();

  return {
    /** An Inertia page arriving, with the imports it reports running. */
    visit: (running: unknown[]) => {
      const navigate = mocks.on.mock.calls.find(
        ([name]) => name === 'navigate'
      )![1];
      navigate({detail: {page: {props: {runningImports: running}}}});
    },
    outlet: mocks.registerMessageOutlet.mock.calls[0]![1] as (
      message: unknown
    ) => void,
  };
}

const closeNotice = vi.fn();
const guides = {handle: 'guides', name: 'Guides'};

beforeEach(() => {
  vi.useFakeTimers();
  vi.clearAllMocks();
  sessionStorage.clear();
  history.replaceState(null, '', '/admin/dashboard');
  mocks.showPersistentNotice.mockReturnValue({close: closeNotice});
});

afterEach(() => {
  vi.useRealTimers();
});

it('shows a running import’s progress, then how it went once it finishes', async () => {
  const {visit} = await setUp();
  mocks.get.mockResolvedValue({
    data: {runState: run({status: 'successful', progress: 100})},
  });

  visit([{...guides, run: run()}]);

  expect(mocks.showPersistentNotice).toHaveBeenCalledOnce();
  const [message, details] = mocks.showPersistentNotice.mock.calls[0]!;
  expect(message).toBe('Importing “Guides” data');
  expect(details.querySelector('craft-progress-bar').progress).toBe(40);
  expect(details.textContent).toContain('View run');

  await vi.advanceTimersByTimeAsync(2000);

  expect(closeNotice).toHaveBeenCalledOnce();
  expect(mocks.showSuccess).toHaveBeenCalledWith(
    '“Guides” finished importing.',
    expect.anything()
  );
});

it('leaves a run to its own page', async () => {
  const {visit} = await setUp();
  history.replaceState(null, '', '/admin/import/activity/run-1');

  visit([{...guides, run: run()}]);

  expect(mocks.showPersistentNotice).not.toHaveBeenCalled();
});

/** The "Import started." message the server sends with a run it just started. */
function started(background: boolean, url = run().url) {
  return {
    type: 'success' as const,
    message: 'Import started.',
    settings: {
      importPlan: guides,
      importRun: {id: 'run-1', url, delay: 5, background},
    },
  };
}

it('follows a run started in the background once the queue can pick it up', async () => {
  const {outlet} = await setUp();
  mocks.showSuccess.mockReturnValue({close: mocks.close});
  mocks.get.mockResolvedValue({
    data: {runState: run({status: 'pending', progress: 0})},
  });

  outlet(started(true));
  await vi.advanceTimersByTimeAsync(0);

  expect(mocks.showSuccess).toHaveBeenCalledWith('Import started.', {
    details: expect.any(HTMLElement),
  });
  expect(mocks.get).not.toHaveBeenCalled();

  await vi.advanceTimersByTimeAsync(5000);

  expect(mocks.close).toHaveBeenCalledOnce();
  expect(mocks.get).toHaveBeenCalledWith('/actions/import/run-state', {
    params: {handle: 'guides'},
  });
  expect(mocks.showPersistentNotice).toHaveBeenCalledOnce();
  expect(mocks.showPersistentNotice.mock.calls[0]![1].textContent).toContain(
    'Waiting to run'
  );
});

it('doesn’t show a run again once it’s been dismissed', async () => {
  const {visit} = await setUp();
  visit([{...guides, run: run()}]);

  const {onClose} = mocks.showPersistentNotice.mock.calls[0]![2] as {
    onClose: () => void;
  };
  onClose();
  visit([{...guides, run: run()}]);

  expect(mocks.showPersistentNotice).toHaveBeenCalledOnce();
});

it('cancels a run from its “Import started.” message, leaving the run’s page for the plan’s', async () => {
  const {outlet, visit} = await setUp();
  const runPage = new URL(location.href).href;
  mocks.showSuccess.mockReturnValue({close: mocks.close});
  mocks.post.mockResolvedValue({
    data: {message: 'Import canceled.', planUrl: '/admin/import/guides'},
  });

  outlet(started(false, runPage));
  const details = mocks.showSuccess.mock.calls[0]![1].details as HTMLElement;
  details.querySelector('craft-button')!.dispatchEvent(new Event('click'));
  await vi.advanceTimersByTimeAsync(0);

  expect(mocks.post).toHaveBeenCalledWith('/actions/import/cancel-run', {
    runId: 'run-1',
  });
  expect(mocks.close).toHaveBeenCalledOnce();
  expect(mocks.showMessagesFromResponse).toHaveBeenCalledWith({
    message: 'Import canceled.',
    planUrl: '/admin/import/guides',
  });
  expect(mocks.visit).toHaveBeenCalledWith('/admin/import/guides');

  // the plan's page still reports the run it loaded with, which isn't shown
  visit([{...guides, run: run({status: 'pending', progress: 0})}]);
  expect(mocks.showPersistentNotice).not.toHaveBeenCalled();

  // canceled, it isn't followed once the delay is up
  await vi.advanceTimersByTimeAsync(5000);
  expect(mocks.close).toHaveBeenCalledOnce();
});

it('drops the Cancel button once the queue can pick the run up', async () => {
  const {outlet} = await setUp();
  mocks.showSuccess.mockReturnValue({close: mocks.close});

  outlet(started(false));
  const details = mocks.showSuccess.mock.calls[0]![1].details as HTMLElement;

  expect(details.querySelector('craft-button')).not.toBeNull();

  await vi.advanceTimersByTimeAsync(5000);

  expect(details.querySelector('craft-button')).toBeNull();
  expect(mocks.close).not.toHaveBeenCalled();
});
