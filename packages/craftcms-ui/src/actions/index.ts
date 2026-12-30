import type {VariantKey} from '@src/constants/variants';
import {actionClient} from '@src/utilities/api/actionClient';
import {
  confirmationTitleFrom,
  confirmInDialog,
} from '@src/utilities/confirm-dialog';
import {t} from '@src/utilities/translate';
import {
  focusReturnFor,
  type FocusReturnResolver,
} from '@src/utilities/focus-return';

/**
 * A question to ask before an action runs. A string is the message alone; the
 * dialog then takes its title and confirm button label from `label`, or
 * generic wording when that isn't set either.
 */
export type ActionConfirm =
  | string
  | {
      message: string;
      /**
       * The dialog's title, naming the action, such as “Delete entry”.
       * Defaults to the name of the control that ran the action.
       */
      label?: string;
      /** The confirm button's label. Defaults to `label`. */
      confirmLabel?: string;
      /**
       * `danger` or `primary`. Defaults to `danger` when the control that ran
       * the action is, and `primary` otherwise.
       */
      variant?: 'danger' | 'primary';
    };

export type BaseAction =
  | {type: 'clipboard'; value: string}
  | {
      type: 'http';
      method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
      url: string;
      body?: Record<string, unknown>;
      confirm?: ActionConfirm;
      /** Asks the user to re-enter their password first, if their session needs it. */
      requireElevatedSession?: boolean;
      /**
       * The subject whose deletion blockers the host should show first, such
       * as `{type: 'field', id: 12}`. If the user confirms the deletion in the
       * blockers modal, the action skips `confirm`.
       */
      deletionBlockers?: {type: string; id: number | string};
    }
  | {
      type: 'event';
      name: string;
      detail?: Record<string, unknown>;
      confirm?: ActionConfirm;
    }
  | {
      type: 'download';
      url: string;
      filename?: string;
      /**
       * When set to a non-GET verb, the file is fetched as a blob through
       * `actionClient` (resolving the action URL + CP headers) rather than a
       * plain anchor navigation — needed for POST actions like recovery-code
       * downloads that sit behind an elevated session.
       */
      method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
      body?: Record<string, unknown>;
      confirm?: ActionConfirm;
      requireElevatedSession?: boolean;
    };

export type FeedbackData = {
  message?: string;
  // @TODO
  // display?: 'inline' | 'toast';
};

/** What a control passes along with a state when its action moves on. */
export type ActionStateData = FeedbackData & {
  /**
   * The response body of an `http` action that succeeded, such as the updated
   * record an endpoint returns with its message. It's in the `detail` of the
   * `craft-state-change` event for the success state.
   */
  data?: Record<string, unknown>;
};

export type ActionFeedback = {
  loading?: FeedbackData;
  success?: FeedbackData;
  error?: FeedbackData;
};

export interface BaseActionItem {
  type?: 'button' | 'link' | 'hr';
  icon?: string;
  label: string;
}

export interface ActionItemLink {
  type: 'link';
  href: string;
  disabled?: boolean;
}

export interface ActionItemHr {
  type: 'hr';
}

export interface ActionItemButton extends BaseActionItem {
  type?: 'button';
  action: BaseAction;
  feedback?: ActionFeedback; // same feedback shape as before
  disabled?: boolean;
  variant?: VariantKey | string;
}

export type ActionItem = ActionItemButton | ActionItemHr | ActionItemLink;

export interface RunActionOptions {
  /**
   * The element that invoked the action (e.g. the clicked button). For
   * `event` actions it's merged into the dispatched event's `detail` as
   * `trigger`, so listeners can manage focus or read contextual `data-*`
   * attributes from the invoker's ancestors. The detail also gets
   * `returnFocus`, a `focusReturnFor()` resolver for it: pass it to a dialog
   * or slideout the listener opens, so focus can come back even after the
   * menu holding the trigger has closed or re-rendered.
   */
  trigger?: Element;
  /**
   * The DOM event that invoked the action. For `event` actions it's merged
   * into the dispatched event's `detail` as `sourceEvent`, so listeners can
   * inspect modifier keys (e.g. ctrl-click opening a new window).
   */
  sourceEvent?: Event;
  /**
   * Called when an `http` action sends its request, after any confirmation,
   * deletion blockers and session elevation, so the control that ran it can
   * show it's busy for as long as the request takes.
   */
  onRequest?: () => void;
}

/**
 * Normalizes an action property value to a `BaseAction`. Vue's in-DOM
 * template compiler (e.g. server HTML rendered through `DynamicHtmlRenderer`)
 * assigns attribute values directly to an upgraded element's property as a
 * raw JSON string, bypassing Lit's attribute converter — so components accept
 * both and normalize before running.
 */
export function normalizeAction(
  action: BaseAction | string | null
): BaseAction | null {
  if (typeof action !== 'string') {
    return action;
  }

  try {
    return JSON.parse(action);
  } catch {
    return null;
  }
}

/**
 * The detail for an `event` action. `returnFocus` is worked out on first read,
 * while the listener is still handling the event, so dispatching doesn't walk
 * the trigger's menus for listeners that never use it.
 */
function eventDetail(
  detail: Record<string, unknown> | undefined,
  {trigger, sourceEvent}: RunActionOptions
): Record<string, unknown> {
  const result: Record<string, unknown> = {
    ...(detail ?? {}),
    ...(sourceEvent ? {sourceEvent} : {}),
  };

  if (trigger) {
    result.trigger = trigger;
    let returnFocus: FocusReturnResolver | undefined;
    Object.defineProperty(result, 'returnFocus', {
      enumerable: true,
      get: () => (returnFocus ??= focusReturnFor(trigger)),
    });
  }

  return result;
}

/**
 * Runs an action. An `http` action resolves with its response body, so the
 * page can update what it acted on; other actions, and an `http` action that
 * was canceled before it sent anything, resolve with `undefined`.
 */
export async function runAction(
  action: BaseAction,
  options: RunActionOptions = {}
): Promise<Record<string, unknown> | undefined> {
  switch (action.type) {
    case 'clipboard':
      await navigator.clipboard.writeText(action.value);
      break;

    case 'http': {
      let confirmed = false;
      if (action.deletionBlockers) {
        const result = await checkDeletionBlockers(action.deletionBlockers);
        if (!result) {
          return;
        }
        confirmed = result !== true;
      }

      if (
        action.confirm &&
        !confirmed &&
        !(await confirmAction(action.confirm, options.trigger))
      ) {
        return;
      }

      if (action.requireElevatedSession && !(await elevateSession())) {
        return;
      }

      options.onRequest?.();

      const response = await fetch(action.url, {
        method: action.method || 'POST',
        headers: {
          'Content-Type': 'application/json',
          // Ask for a JSON response so the server returns a redirect URL in the
          // body rather than a 302 (which `fetch` would silently follow without
          // navigating the browser).
          Accept: 'application/json',
        },
        body: action.body ? JSON.stringify(action.body) : undefined,
      });

      const data = await response.json().catch(() => ({}));

      if (!response.ok) {
        throw new Error(data.message ?? 'Request failed');
      }

      // The host shows them (see the control panel's `craft-message`
      // listener); they outlive the redirect below.
      for (const message of Array.isArray(data.messages) ? data.messages : []) {
        window.dispatchEvent(
          new CustomEvent('craft-message', {detail: message})
        );
      }

      if (typeof data.redirect === 'string' && data.redirect) {
        navigateTo(data.redirect);
      }

      return data;
    }

    case 'event':
      if (
        action.confirm &&
        !(await confirmAction(action.confirm, options.trigger))
      ) {
        return;
      }

      window.dispatchEvent(
        new CustomEvent(action.name, {
          detail: eventDetail(action.detail, options),
        })
      );
      break;

    case 'download': {
      if (
        action.confirm &&
        !(await confirmAction(action.confirm, options.trigger))
      ) {
        return;
      }

      if (action.requireElevatedSession && !(await elevateSession())) {
        return;
      }

      // A non-GET download can't be a simple anchor navigation: fetch the file
      // as a blob (through actionClient, so the action URL + CP headers resolve)
      // and hand the browser an object URL to save.
      if (action.method && action.method !== 'GET') {
        const response = await actionClient.request({
          url: action.url,
          method: action.method,
          data: action.body,
          responseType: 'blob',
        });

        const disposition = String(
          response.headers['content-disposition'] ?? ''
        );
        const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);
        const filename =
          action.filename ??
          (match?.[1] ? decodeFilename(match[1]) : 'download');

        const objectUrl = URL.createObjectURL(response.data as Blob);
        const link = document.createElement('a');
        link.href = objectUrl;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(objectUrl);
        break;
      }

      const a = document.createElement('a');
      a.href = action.url;
      a.download = action.filename ?? '';
      a.click();
      break;
    }

    default: {
      const unhandled: never = action;
      throw new Error(`Unknown action type: ${(unhandled as BaseAction).type}`);
    }
  }
}

/**
 * Decodes a percent-encoded Content-Disposition filename, falling back to the
 * raw value if the header contains a literal `%` or malformed escape sequence.
 */
function decodeFilename(value: string): string {
  try {
    return decodeURIComponent(value);
  } catch {
    return value;
  }
}

/**
 * Asks an action's `confirm` question in a dialog, resolving with whether it
 * was confirmed.
 */
export function confirmAction(
  confirm: ActionConfirm,
  trigger?: Element
): Promise<boolean> {
  const {
    message,
    label,
    confirmLabel,
    variant,
  }: Exclude<ActionConfirm, string> =
    typeof confirm === 'string' ? {message: confirm} : confirm;

  return confirmInDialog({
    label: label || confirmationTitleFrom(trigger) || t('Confirm action'),
    message,
    confirmLabel: confirmLabel || label || t('Continue'),
    // Variants are space-separated tokens, and `danger-plain` is a danger
    // control too.
    variant:
      variant ??
      (/(^|\s)danger(-plain)?(\s|$)/.test(
        trigger?.getAttribute('variant') ?? ''
      )
        ? 'danger'
        : 'primary'),
  });
}

/**
 * Asks the host for an elevated session through a
 * `craft:require-elevated-session` event, whose listener sets
 * `detail.confirmed` to a promise of whether the user confirmed. With no host
 * listening, the request goes ahead and the server decides.
 */
async function elevateSession(): Promise<boolean> {
  const detail: {confirmed?: Promise<boolean>} = {};
  window.dispatchEvent(
    new CustomEvent('craft:require-elevated-session', {detail})
  );

  return detail.confirmed ?? true;
}

/**
 * Asks the host to show a subject's deletion blockers through a
 * `craft:check-deletion-blockers` event, whose listener sets `detail.result`
 * to a promise of `false` if the user closed the modal, `true` if there were
 * no blockers, or `{confirmed: true}` if the user confirmed the deletion. If
 * no host is listening, the action runs.
 */
async function checkDeletionBlockers(subject: {
  type: string;
  id: number | string;
}): Promise<boolean | {confirmed: true}> {
  const detail: {
    type: string;
    id: number | string;
    result?: Promise<boolean | {confirmed: true}>;
  } = {...subject};
  window.dispatchEvent(
    new CustomEvent('craft:check-deletion-blockers', {detail})
  );

  return detail.result ?? true;
}

/**
 * Navigate to `url` after an action. Framework-agnostic: dispatches a cancelable
 * `action:redirect` event so a host (e.g. an Inertia/SPA layer) can
 * `preventDefault()` and route its own way. If nothing handles it, falls back to
 * a full-page `window.location` navigation — so this works with no host wiring.
 */
function navigateTo(url: string): void {
  const proceed = window.dispatchEvent(
    new CustomEvent('action:redirect', {cancelable: true, detail: {url}})
  );

  if (proceed) {
    window.location.assign(url);
  }
}
