/**
 * Shows how each running import is going in a notification, on whichever page
 * the user is on: from the page loads that report a run going, and from the
 * "Import started." message of a run, which offers canceling it until the
 * queue picks it up.
 */
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/progress-bar/progress-bar';
import {t} from '@craftcms/ui';
import {http, isHttpError} from '@craftcms/ui/utilities/api/http';
import {router} from '@inertiajs/vue3';
import {html, render} from 'lit';
import {effectScope, watch, type EffectScope, type ShallowRef} from 'vue';
import {cancelRun} from '@actions/Import/ImportPlansController';
import {
  registerMessageOutlet,
  showError,
  showMessagesFromResponse,
  showPersistentNotice,
  showSuccess,
  type CpMessage,
} from '@/modules/messages/messages';
import {useRunState, type RunState} from './run-state';

/** A plan with a run going, as every page is told about it. */
export interface RunningImport {
  handle: string;
  name: string;
  run: RunState | null;
}

/** A run that was just started, as its "Import started." message describes it. */
interface StartedRun {
  id: string;
  url: string | null;
  /** How many seconds it waits for the queue, during which it can be canceled. */
  delay: number;
  background: boolean;
}

/** Where the server sends the message for a run that was just started. */
const OUTLET = 'import-runs';
const DISMISSED_KEY = 'Craft-import-runs.dismissed';

interface Followed {
  name: string;
  scope: EffectScope;
  state: ShallowRef<RunState | null>;
  details: HTMLElement;
  close: (() => void) | null;
  /** Set while the notification is closed by code, rather than by the user. */
  closing: boolean;
}

const followed = new Map<string, Followed>();
/** Runs already seen to the end, so a page's stale props don't start them over. */
const finished = new Set<string>();

function dismissed(): string[] {
  try {
    return JSON.parse(sessionStorage.getItem(DISMISSED_KEY) ?? '[]');
  } catch {
    return [];
  }
}

function dismiss(runId: string): void {
  try {
    sessionStorage.setItem(
      DISMISSED_KEY,
      JSON.stringify([...dismissed(), runId].slice(-50))
    );
  } catch {
    // it shows again on the next page, which is no worse than before
  }
}

function isOnPage(url: string): boolean {
  return new URL(url, location.href).pathname === location.pathname;
}

function runLink(run: RunState) {
  return html`<a
    href=${run.url}
    @click=${(event: MouseEvent) => {
      if (
        event.button ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        event.altKey
      ) {
        return;
      }
      event.preventDefault();
      router.visit(run.url);
    }}
    >${t('View run')}</a
  >`;
}

function renderProgress(entry: Followed, run: RunState): void {
  const pending = run.status === 'pending';
  const percent = new Intl.NumberFormat(
    document.documentElement.lang || undefined,
    {style: 'percent'}
  ).format(run.progress / 100);

  render(
    html`<div class="flex flex-col items-start gap-md">
      <craft-progress-bar
        class="w-full"
        .progress=${run.progress}
        ?pending=${pending}
        smooth
        label=${t('Progress')}
      ></craft-progress-bar>
      <div class="flex flex-wrap items-center gap-md">
        <span>${pending ? t('Waiting to run') : percent}</span>
        ${runLink(run)}
      </div>
    </div>`,
    entry.details
  );
}

function closeNotice(entry: Followed): void {
  if (!entry.close) {
    return;
  }

  entry.closing = true;
  entry.close();
  entry.close = null;
  entry.closing = false;
}

function stop(handle: string): void {
  const entry = followed.get(handle);

  if (entry) {
    closeNotice(entry);
    entry.scope.stop();
    followed.delete(handle);
  }
}

/** Brings a plan's notification in line with its run and the page the user is on. */
function update(handle: string): void {
  const entry = followed.get(handle);
  const run = entry?.state.value;

  if (!entry || !run) {
    return;
  }

  if (finished.has(run.id) || dismissed().includes(run.id)) {
    stop(handle);
    return;
  }

  if (
    run.status === 'successful' ||
    run.status === 'finishedWithErrors' ||
    run.status === 'failed'
  ) {
    finished.add(run.id);
    stop(handle);

    if (!isOnPage(run.url)) {
      const details = document.createElement('div');
      render(runLink(run), details);
      const show = run.status === 'successful' ? showSuccess : showError;
      show(
        run.status === 'successful'
          ? t('“{name}” finished importing.', {name: entry.name})
          : t('“{name}” finished importing, with problems.', {
              name: entry.name,
            }),
        {details}
      );
    }
    return;
  }

  // its own page already shows how it's going
  if (isOnPage(run.url)) {
    closeNotice(entry);
    return;
  }

  renderProgress(entry, run);

  if (!entry.close) {
    entry.close = showPersistentNotice(
      t('Importing “{name}” data', {name: entry.name}),
      entry.details,
      {
        onClose: () => {
          if (!entry.closing) {
            dismiss(run.id);
            entry.close = null;
            stop(handle);
          }
        },
      }
    ).close;
  }
}

function follow(
  {handle, name}: {handle: string; name: string},
  run: RunState | null
): void {
  if (followed.has(handle) || (run && finished.has(run.id))) {
    return;
  }

  const scope = effectScope(true);
  const state = scope.run(() =>
    useRunState(() => handle, run, {immediate: !run})
  )!;
  const details = document.createElement('div');
  details.tabIndex = -1;
  followed.set(handle, {
    name,
    scope,
    state,
    details,
    close: null,
    closing: false,
  });
  scope.run(() => watch(state, () => update(handle), {immediate: true}));
}

/** Starts following the runs a page reports, and shows or hides each run's notification for the page. */
function handlePage(page: {props: Record<string, unknown>}): void {
  const running = page.props.runningImports as RunningImport[] | undefined;
  running?.forEach((plan) => follow(plan, plan.run));
  [...followed.keys()].forEach(update);
}

/**
 * Says a run started, with a Cancel button while it waits for the queue. One started in the
 * background is followed from here once it's underway; one started in the foreground has its own page.
 */
function showStarted(
  message: string,
  plan: {handle: string; name: string} | undefined,
  run: StartedRun
): void {
  const details = document.createElement('div');
  let canceling = false;

  const button = () =>
    html`<craft-button
      size="small"
      type="button"
      .loading=${canceling}
      @click=${cancel}
      >${t('Cancel')}</craft-button
    >`;

  render(button(), details);
  const notification = showSuccess(message, {details});

  const underway = window.setTimeout(() => {
    render(html``, details);

    if (run.background && plan) {
      notification?.close();
      follow(plan, null);
    }
  }, run.delay * 1000);

  async function cancel(): Promise<void> {
    if (canceling) {
      return;
    }

    canceling = true;
    render(button(), details);

    try {
      const {data} = await http.post<{planUrl?: string}>(cancelRun().url, {
        runId: run.id,
      });
      window.clearTimeout(underway);
      notification?.close();
      // a page may already be following it, from before it was canceled
      finished.add(run.id);
      if (plan) {
        stop(plan.handle);
      }
      showMessagesFromResponse(data);

      // the run's page has nothing left to show
      if (run.url && isOnPage(run.url) && data.planUrl) {
        router.visit(data.planUrl);
      }
    } catch (error) {
      notification?.close();

      if (
        !isHttpError(error) ||
        !showMessagesFromResponse(error.response?.data)
      ) {
        showError();
      }
    }
  }
}

export function setUpImportRunNotifications(): void {
  registerMessageOutlet(OUTLET, (message: CpMessage) => {
    const plan = message.settings?.importPlan as
      | {handle: string; name: string}
      | undefined;
    const run = message.settings?.importRun as StartedRun | undefined;

    if (run?.id) {
      showStarted(message.message, plan, run);
    } else if (plan) {
      follow(plan, null);
    } else {
      showSuccess(message.message);
    }
  });

  router.on('success', (event) => handlePage(event.detail.page));
  router.on('navigate', (event) => handlePage(event.detail.page));
}
