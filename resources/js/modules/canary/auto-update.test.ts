import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import type {CanaryUpdatePageData} from './auto-update';

const post = vi.hoisted(() => vi.fn());
const broadcast = vi.hoisted(() => vi.fn());
const broadcastHandlers = vi.hoisted(
  () => [] as Array<(message: {event: string; state: unknown}) => void>
);

vi.mock('@craftcms/ui/utilities/api/http', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  http: {post},
}));
vi.mock('@/common/craft/url', () => ({
  getActionUrl: (action: string) => `/actions/${action}`,
}));
vi.mock('@/common/craft/broadcast', () => ({
  broadcast,
  onBroadcast: (_event: string, handler: (message: any) => void) => {
    broadcastHandlers.push(handler);
    return () => {};
  },
}));
vi.mock('@inertiajs/vue3', () => ({router: {on: vi.fn()}}));

const loaded = '6.0.0-beta.4-20261219.3';
const next = '6.0.0-beta.4-20261219.4';

function pageData(
  data: Partial<CanaryUpdatePageData> = {}
): CanaryUpdatePageData {
  return {
    poll: false,
    updating: null,
    lastUpdate: null,
    failed: null,
    checkedAt: null,
    checkFailed: false,
    ...data,
  };
}

/** Answers each action with its own response. */
function respond(responses: Record<string, () => Promise<unknown>>) {
  post.mockImplementation((url: string) => {
    const action = url.replace('/actions/canary/', '');
    return responses[action]?.() ?? Promise.reject(new Error(url));
  });
}

beforeEach(() => {
  vi.resetModules();
  // No Web Locks in this environment, so a polling tab checks straight away
  vi.stubGlobal('navigator', {...navigator, locks: undefined});
});

afterEach(() => {
  post.mockReset();
  broadcast.mockReset();
  broadcastHandlers.length = 0;
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

it('doesn’t check for updates while the scheduler is running', async () => {
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');

  startCanaryAutoUpdates(pageData({poll: false}), loaded);

  expect(post).not.toHaveBeenCalled();
  expect(canaryUpdate.current.status).toBe('idle');
});

it('installs a newer release, telling this browser’s other tabs', async () => {
  respond({
    'check-for-update': () =>
      Promise.resolve({data: {version: next, canAutoUpdate: true}}),
    update: () => Promise.resolve({data: {version: next}}),
  });
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');

  startCanaryAutoUpdates(pageData({poll: true}), loaded);

  await vi.waitFor(() =>
    expect(canaryUpdate.current).toEqual({status: 'updated', version: next})
  );
  expect(broadcast.mock.calls.map(([message]) => message.state)).toEqual([
    {status: 'updating', version: next},
    {status: 'updated', version: next},
  ]);
  // So the server holds it to one an hour
  expect(post).toHaveBeenCalledWith(
    '/actions/canary/update',
    {automatic: true},
    {timeout: 0}
  );
});

it('only finds a newer build until an hour has passed since the last install', async () => {
  respond({
    'check-for-update': () =>
      Promise.resolve({data: {version: next, canAutoUpdate: false}}),
  });
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');

  startCanaryAutoUpdates(pageData({poll: true}), loaded);

  await vi.waitFor(() => expect(canaryUpdate.available).toBe(next));
  expect(
    post.mock.calls.filter(([url]) => url.endsWith('canary/update'))
  ).toHaveLength(0);
  expect(canaryUpdate.current.status).toBe('idle');
});

it('shares the build a check finds until it installs', async () => {
  respond({
    'check-for-update': () =>
      Promise.resolve({
        data: {version: next, checkedAt: 1, checkFailed: false},
      }),
    update: () => Promise.resolve({data: {version: next}}),
  });
  const {findUpdate, installUpdate, canaryUpdate} =
    await import('./auto-update');

  await findUpdate({refresh: true});
  expect(canaryUpdate.available).toBe(next);

  await installUpdate(next);
  expect(canaryUpdate.available).toBeNull();
});

it('shows the server’s error when the update fails', async () => {
  respond({
    'check-for-update': () =>
      Promise.resolve({data: {version: next, canAutoUpdate: true}}),
    update: () =>
      Promise.reject(
        Object.assign(new Error('Request failed with status code 500'), {
          response: {data: {error: 'Your requirements could not be resolved.'}},
        })
      ),
  });
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');

  startCanaryAutoUpdates(pageData({poll: true}), loaded);

  await vi.waitFor(() =>
    expect(canaryUpdate.current).toEqual({
      status: 'failed',
      version: next,
      error: 'Your requirements could not be resolved.',
    })
  );
});

it('follows an update another tab in this browser runs', async () => {
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');
  startCanaryAutoUpdates(pageData(), loaded);

  broadcastHandlers.forEach((handler) =>
    handler({
      event: 'canary-update',
      state: {status: 'updating', version: next},
    })
  );
  expect(canaryUpdate.current).toEqual({status: 'updating', version: next});

  broadcastHandlers.forEach((handler) =>
    handler({event: 'canary-update', state: {status: 'updated', version: next}})
  );
  expect(canaryUpdate.current).toEqual({status: 'updated', version: next});
});

it('asks the server until an update it can’t hear about finishes', async () => {
  vi.useFakeTimers();
  let finished = false;
  respond({
    status: () =>
      Promise.resolve({
        data: finished
          ? pageData({
              lastUpdate: {from: loaded, to: next, time: 1},
            })
          : pageData({updating: next}),
      }),
  });
  const {startCanaryAutoUpdates, canaryUpdate, STATUS_INTERVAL} =
    await import('./auto-update');

  // The scheduler started it
  startCanaryAutoUpdates(pageData({updating: next}), loaded);
  expect(canaryUpdate.current).toEqual({status: 'updating', version: next});

  await vi.advanceTimersByTimeAsync(STATUS_INTERVAL);
  expect(canaryUpdate.current.status).toBe('updating');

  finished = true;
  await vi.advanceTimersByTimeAsync(STATUS_INTERVAL);
  expect(canaryUpdate.current).toEqual({status: 'updated', version: next});
});

it('only shows an update to tabs that loaded before it', async () => {
  const lastUpdate = {from: loaded, to: next, time: 1};

  let {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');
  startCanaryAutoUpdates(pageData({lastUpdate}), loaded);
  expect(canaryUpdate.current).toEqual({status: 'updated', version: next});

  vi.resetModules();
  ({startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update'));
  startCanaryAutoUpdates(pageData({lastUpdate}), next);
  expect(canaryUpdate.current.status).toBe('idle');
});

it('asks the server how an update another tab started ends, if that tab closes', async () => {
  vi.useFakeTimers();
  respond({
    status: () =>
      Promise.resolve({
        data: pageData({lastUpdate: {from: loaded, to: next, time: 1}}),
      }),
  });
  const {startCanaryAutoUpdates, canaryUpdate, STATUS_INTERVAL} =
    await import('./auto-update');
  startCanaryAutoUpdates(pageData(), loaded);

  // No 'updated' broadcast follows, as the tab that sent this closed
  broadcastHandlers.forEach((handler) =>
    handler({
      event: 'canary-update',
      state: {status: 'updating', version: next},
    })
  );
  await vi.advanceTimersByTimeAsync(STATUS_INTERVAL);

  expect(canaryUpdate.current).toEqual({status: 'updated', version: next});
});

it('starts checking once the scheduler stops, and sees the scheduler’s updates meanwhile', async () => {
  vi.useFakeTimers();
  let status = pageData({poll: false, updating: next});
  respond({
    status: () => Promise.resolve({data: status}),
    'check-for-update': () =>
      Promise.resolve({
        data: {version: null, checkedAt: 2, checkFailed: false},
      }),
  });
  const {startCanaryAutoUpdates, canaryUpdate, CHECK_INTERVAL} =
    await import('./auto-update');
  const checks = () =>
    post.mock.calls.filter(([url]) => url.endsWith('check-for-update')).length;

  // Idle while the scheduler runs, until it starts an update
  startCanaryAutoUpdates(pageData({poll: false}), loaded);
  await vi.advanceTimersByTimeAsync(CHECK_INTERVAL);
  expect(canaryUpdate.current).toEqual({status: 'updating', version: next});
  expect(checks()).toBe(0);

  // Then the scheduler stops
  status = pageData({poll: true});
  await vi.advanceTimersByTimeAsync(CHECK_INTERVAL);
  await vi.advanceTimersByTimeAsync(CHECK_INTERVAL);
  expect(checks()).toBeGreaterThan(0);
});

it('sees other browsers’ updates, and the scheduler starting, while it checks', async () => {
  vi.useFakeTimers();
  let status = pageData({poll: true});
  respond({
    status: () => Promise.resolve({data: status}),
    'check-for-update': () =>
      Promise.resolve({
        data: {version: null, checkedAt: 2, checkFailed: false},
      }),
  });
  const {startCanaryAutoUpdates, canaryUpdate, CHECK_INTERVAL} =
    await import('./auto-update');
  const checks = () =>
    post.mock.calls.filter(([url]) => url.endsWith('check-for-update')).length;

  startCanaryAutoUpdates(pageData({poll: true}), loaded);
  await vi.advanceTimersByTimeAsync(0);
  expect(checks()).toBe(1);

  // Another browser installs a build, and the scheduler starts
  status = pageData({
    poll: false,
    lastUpdate: {from: loaded, to: next, reference: 'b', time: 3},
  });
  await vi.advanceTimersByTimeAsync(CHECK_INTERVAL);
  await vi.advanceTimersByTimeAsync(CHECK_INTERVAL);

  expect(canaryUpdate.current).toMatchObject({
    status: 'updated',
    version: next,
  });
  expect(checks()).toBe(1);
});

it('scopes its Web Lock to the install', async () => {
  const request = vi.fn(() => new Promise(() => {}));
  vi.stubGlobal('navigator', {...navigator, locks: {request}});
  const {startCanaryAutoUpdates} = await import('./auto-update');

  startCanaryAutoUpdates(pageData({poll: true}), loaded);

  expect(request).toHaveBeenCalledWith(
    'craft-canary-auto-update:/actions/canary',
    expect.any(Function)
  );
});

it('knows an update happened by its commit, as its label can be a short hash', async () => {
  const lastUpdate = {
    from: loaded,
    to: '2222222',
    reference: 'b'.repeat(40),
    time: 1,
  };
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');

  // A page loaded since, with that commit installed
  startCanaryAutoUpdates(
    pageData({lastUpdate, reference: 'b'.repeat(40)}),
    '6.0.0-beta.4-20261219.4'
  );

  expect(canaryUpdate.current.status).toBe('idle');
});

it('shows a newer build’s failure over an older update, and the build a check found', async () => {
  const {startCanaryAutoUpdates, canaryUpdate} = await import('./auto-update');

  startCanaryAutoUpdates(
    pageData({
      lastUpdate: {from: loaded, to: next, time: 1},
      failed: {version: 'later', reference: 'c', error: 'Broken.', time: 2},
      available: 'latest',
    }),
    loaded
  );

  expect(canaryUpdate.current).toEqual({
    status: 'failed',
    version: 'later',
    error: 'Broken.',
  });
  expect(canaryUpdate.available).toBe('latest');
});

it('links what changed between builds by their source commits', async () => {
  respond({});
  const {startCanaryAutoUpdates, changesUrl} = await import('./auto-update');

  startCanaryAutoUpdates(pageData(), '6.0.0-beta.4+20261219.a1b2c3d');

  expect(changesUrl('6.0.0-beta.4+20261220.0f9e8d7')).toBe(
    'https://github.com/craftcms/cms/compare/a1b2c3d...0f9e8d7'
  );
  // Labels without a source commit, such as a build's short hash
  expect(changesUrl('3333333')).toBeNull();
  expect(changesUrl('6.0.0-beta.4+20261219.a1b2c3d')).toBeNull();
});
