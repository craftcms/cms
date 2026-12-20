import {reactive, readonly, ref} from 'vue';
import {t} from '@craftcms/ui';
import {router} from '@inertiajs/vue3';
import {http} from '@craftcms/ui/utilities/api/http';
import {getActionUrl} from '@/common/craft/url';
import {broadcast, onBroadcast} from '@/common/craft/broadcast';

/**
 * How often a tab checks for a newer Craft CMS Canary build, the same as the
 * scheduler. Tabs only check while the scheduler isn't running, and only
 * install a build once the server says an hour has passed since the last.
 */
export const CHECK_INTERVAL = 5 * 60 * 1000;

/**
 * How often a tab asks whether an update it can't hear about, such as one the
 * scheduler started, has finished.
 */
export const STATUS_INTERVAL = 10 * 1000;

const LOCK_NAME = 'craft-canary-auto-update';
const BROADCAST_EVENT = 'canary-update';

/** The server's account of updates, from the page data or `canary/status`. */
export interface CanaryUpdateStatus {
  updating: string | null;
  lastUpdate: {
    from: string;
    to: string;
    /** The commit it installed. */
    reference?: string;
    time: number;
  } | null;
  failed: {
    version: string;
    reference?: string;
    error: string;
    time: number;
  } | null;
  /** When Packagist last answered a check, as a Unix timestamp. */
  checkedAt: number | null;
  /** Whether Packagist didn't answer the last check. */
  checkFailed: boolean;
  /** The newer build the last check found, if any. */
  available?: string | null;
  /** The installed commit. */
  reference?: string | null;
  /** Whether a page should check for updates, as the scheduler isn't. */
  poll: boolean;
}

export type CanaryUpdatePageData = CanaryUpdateStatus;

export type CanaryUpdateState =
  | {status: 'idle'}
  | {status: 'updating'; version: string}
  /** Installed, but this tab still runs the code it loaded with. */
  | {status: 'updated'; version: string}
  | {status: 'failed'; version: string; error: string};

const state = reactive<{
  current: CanaryUpdateState;
  checkedAt: number | null;
  checkFailed: boolean;
  /** The newer build the last check found, until one installs. */
  available: string | null;
}>({
  current: {status: 'idle'},
  checkedAt: null,
  checkFailed: false,
  available: null,
});

/**
 * Craft CMS Canary's update status, and when Packagist last answered a check,
 * for the global footer and “About Craft CMS”.
 *
 * @internal
 */
export const canaryUpdate = readonly(state);

/**
 * What an update state says, such as “Updating Craft CMS Canary to …”, for
 * screen readers and the footer's version button.
 *
 * @internal
 */
export function describeCanaryUpdate(current: CanaryUpdateState): string {
  switch (current.status) {
    case 'updating':
      return t('Updating Craft CMS Canary to {version}', {
        version: current.version,
      });
    case 'updated':
      return t('Craft CMS Canary was updated to {version}', {
        version: current.version,
      });
    case 'failed':
      return t('Craft CMS Canary couldn’t update to {version}', {
        version: current.version,
      });
    default:
      return '';
  }
}

/** Reactive, so views already on the page switch to Canary's updates. */
const started = ref(false);

/**
 * Whether this tab tracks Craft CMS Canary updates: auto-updates are on and
 * the user is an admin.
 *
 * @internal
 */
/**
 * The source commit a build's version names, such as `a1b2c3d` in
 * `6.0.0-beta.4+20261219.a1b2c3d`.
 */
function sourceCommit(version: string): string | null {
  return /\+\d{8}\.([0-9a-f]{7,40})$/.exec(version)?.[1] ?? null;
}

/**
 * The GitHub page that lists what changed between the build this page loaded
 * and `version`, when both name their source commit.
 *
 * @internal
 */
export function changesUrl(version: string): string | null {
  const from = sourceCommit(loadedVersion);
  const to = sourceCommit(version);

  return from && to && from !== to
    ? `https://github.com/craftcms/cms/compare/${from}...${to}`
    : null;
}

export function canaryAutoUpdatesStarted(): boolean {
  return started.value;
}
/** The version the page loaded with, which the tab runs until it reloads. */
let loadedVersion = '';
/** The commit the page loaded with, when the server says. */
let loadedReference: string | null = null;
let runningHere = false;
let watching = false;
/** Whether the server last said this browser should check, as the scheduler isn't. */
let shouldPoll = false;
let lockRequested = false;

/**
 * Tracks Craft CMS Canary updates for an admin's tab, and checks for them
 * while the scheduler isn't running.
 *
 * One tab per browser checks: it holds a Web Lock until it closes, and the
 * next tab waiting on the lock takes over. The server's own lock keeps
 * separate browsers, people and the scheduler from updating at once.
 *
 * @internal
 */
export function startCanaryAutoUpdates(
  data: CanaryUpdatePageData,
  version: string
): void {
  if (started.value) {
    return;
  }

  started.value = true;
  loadedVersion = version;
  loadedReference = data.reference ?? null;
  applyStatus(data);

  // Tabs in this browser hear each other's updates as they happen. If the tab
  // running one closes, the server finishes it anyway, so this tab asks.
  onBroadcast(BROADCAST_EVENT, (message) => {
    setState(message.state as CanaryUpdateState);
    if (state.current.status === 'updating' && !runningHere) {
      void watch();
    }
  });

  // Other browsers' updates, and the scheduler's, show up in later visits,
  // and every few minutes in between.
  router.on('navigate', (event) => {
    const craft = event.detail.page.props.craft as
      | {app?: {canaryUpdate?: CanaryUpdatePageData | null}}
      | undefined;
    if (craft?.app?.canaryUpdate) {
      applyStatus(craft.app.canaryUpdate);
    }
  });
  setInterval(() => {
    // The tab that checks hears about updates as it checks
    if (!holdsLock && state.current.status !== 'updating') {
      void refreshStatus();
    }
  }, CHECK_INTERVAL);
}

/** Whether this tab is the one in the browser that checks. */
let holdsLock = false;

/**
 * Starts checking from this browser once the server says the scheduler isn't
 * running. Only one tab per install checks, holding a Web Lock until it
 * closes.
 */
function startPolling(): void {
  if (lockRequested) {
    return;
  }

  lockRequested = true;

  if (!navigator.locks) {
    void poll();
    return;
  }

  // Per install, as installs at different paths on one host share an origin
  void navigator.locks.request(`${LOCK_NAME}:${getActionUrl('canary')}`, () =>
    poll()
  );
}

/** Never settles, so the tab keeps the lock until it closes. */
function poll(): Promise<never> {
  holdsLock = true;
  const tick = async () => {
    // Other browsers' updates, and the scheduler starting after the page
    // loaded, only show up in the server's status
    await refreshStatus();
    if (shouldPoll) {
      await checkForUpdate();
    }
  };
  void tick();
  setInterval(tick, CHECK_INTERVAL);

  return new Promise(() => {});
}

/**
 * Asks for a newer build and installs it, as tabs do in the background, once
 * the server says it's been an hour since the last install.
 */
async function checkForUpdate(): Promise<void> {
  const {version, canAutoUpdate} = await findUpdate();

  if (version && canAutoUpdate) {
    await installUpdate(version, {automatic: true});
  }
}

/**
 * Asks for a newer release without installing it. `refresh` asks Packagist
 * again, rather than use the server's cached answer, as when someone checks
 * for updates in About Craft CMS.
 *
 * @returns The newer release, if any, and whether the check got an answer
 *   from Packagist, or its cached one.
 * @internal
 */
export async function findUpdate({refresh = false} = {}): Promise<{
  version: string | null;
  answered: boolean;
  /** Whether a tab may install it on its own yet. */
  canAutoUpdate: boolean;
}> {
  if (state.current.status === 'updating') {
    return {version: null, answered: false, canAutoUpdate: false};
  }

  try {
    const response = await http.post<{
      version: string | null;
      checkedAt: number | null;
      checkFailed: boolean;
      canAutoUpdate?: boolean;
    }>(
      getActionUrl('canary/check-for-update'),
      refresh ? {refresh: true} : undefined
    );
    state.checkedAt = response.data.checkedAt;
    state.checkFailed = response.data.checkFailed;
    state.available = response.data.version;

    return {
      version: response.data.version,
      answered: !state.checkFailed,
      canAutoUpdate: response.data.canAutoUpdate ?? false,
    };
  } catch {
    return {version: null, answered: false, canAutoUpdate: false};
  }
}

/**
 * Installs the newest build, which `findUpdate()` found to be `version`,
 * and shares how it went with this browser's other tabs. `automatic` is for
 * background updates, which the server holds to one an hour.
 *
 * @internal
 */
export async function installUpdate(
  version: string,
  {automatic = false} = {}
): Promise<void> {
  if (state.current.status === 'updating') {
    return;
  }

  runningHere = true;
  share({status: 'updating', version});

  try {
    const response = await http.post<{version: string | null}>(
      getActionUrl('canary/update'),
      automatic ? {automatic: true} : undefined,
      {timeout: 0}
    );

    if (response.data.version) {
      share({status: 'updated', version: response.data.version});
    } else {
      // Another browser or the scheduler got there first
      setState({status: 'idle'});
      await refreshStatus();
    }
  } catch (error) {
    const data = (error as {response?: {data?: {error?: string}}}).response
      ?.data;
    share({
      status: 'failed',
      version,
      error: data?.error ?? String(error),
    });
  } finally {
    runningHere = false;
  }
}

/** Sets the state here and in this browser's other tabs. */
function share(next: CanaryUpdateState): void {
  broadcast({event: BROADCAST_EVENT, state: next});
  setState(next);
}

function setState(next: CanaryUpdateState): void {
  state.current = next;

  // Once one's installing or installed, the build a check found is stale
  if (next.status === 'updating' || next.status === 'updated') {
    state.available = null;
  }
}

/** Whether an update finished since this page loaded, by commit if known. */
function updatedSinceLoad(
  lastUpdate: NonNullable<CanaryUpdateStatus['lastUpdate']>
): boolean {
  return loadedReference && lastUpdate.reference
    ? lastUpdate.reference !== loadedReference
    : lastUpdate.to !== loadedVersion;
}

function applyStatus(status: CanaryUpdateStatus): void {
  state.checkedAt = status.checkedAt ?? state.checkedAt;
  state.checkFailed = status.checkFailed ?? state.checkFailed;

  if (status.poll !== undefined) {
    shouldPoll = status.poll;
    if (shouldPoll) {
      startPolling();
    }
  }

  if (status.updating) {
    setState({status: 'updating', version: status.updating});
    if (!runningHere) {
      void watch();
    }
  } else if (status.failed) {
    // The server clears it once a newer build installs, so it's the latest news
    setState({
      status: 'failed',
      version: status.failed.version,
      error: status.failed.error,
    });
  } else if (status.lastUpdate && updatedSinceLoad(status.lastUpdate)) {
    setState({status: 'updated', version: status.lastUpdate.to});
  } else if (state.current.status !== 'updating') {
    setState({status: 'idle'});
  }

  if (
    status.available !== undefined &&
    state.current.status !== 'updating' &&
    state.current.status !== 'updated'
  ) {
    state.available = status.available;
  }
}

/** Asks the server about an update this tab can't hear, until it finishes. */
async function watch(): Promise<void> {
  if (watching) {
    return;
  }

  watching = true;

  while (state.current.status === 'updating' && !runningHere) {
    await new Promise((resolve) => setTimeout(resolve, STATUS_INTERVAL));
    // A broadcast may have finished it while this tab waited
    if (state.current.status !== 'updating' || runningHere) {
      break;
    }
    await refreshStatus();
  }

  watching = false;
}

async function refreshStatus(): Promise<void> {
  try {
    const response = await http.post<CanaryUpdateStatus>(
      getActionUrl('canary/status')
    );
    if (!response.data.updating) {
      // Finished, so don't fall back to 'updating' below
      setState({status: 'idle'});
    }
    applyStatus(response.data);
  } catch {
    // Try again on the next round
  }
}
