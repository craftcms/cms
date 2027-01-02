import {type InertiaForm, router, usePage} from '@inertiajs/vue3';
import {computed, type Ref} from 'vue';
import {t} from '@craftcms/ui/utilities/translate';
import {http, isHttpError} from '@craftcms/ui/utilities/api/http';
import type {FormSaveOptions} from '@/common/types';
import {elevatedSessionManager} from '@/modules/auth/elevated-session';
import {useSlideout} from '@/common/slideouts/useSlideout';
import {firstMessages} from '@/common/slideouts/errors';
import type {
  SlideoutInstance,
  SlideoutReloadOptions,
  SlideoutSaveResult,
} from '@/common/slideouts';
import {topStackedPanel} from '@/common/slideouts/panel-stack';
import {showMessagesFromResponse} from '@/modules/messages';
import {showError} from '@/modules/messages/messages';
import {broadcast, type BroadcastMessage} from '@/common/craft/broadcast';
import {useShortcut} from '@/common/shortcuts';
import {useUnsavedChangesGuard} from '@/common/composables/useUnsavedChangesGuard';

interface PasswordConfirmationOptions<T> {
  required: (data: T) => boolean;
  minimumRemainingSeconds?: number;
}

export interface UseSettingsSaveOptions<T extends object> {
  transform?: (data: T) => object;
  /** Whether the screen's cmd/ctrl + S shortcut may submit. */
  keyboardShortcutEnabled?: () => boolean;
  /** Uses the existing topmost-panel save listener for alternate submissions. */
  onSaveShortcut?: (event: KeyboardEvent) => void;
  /** Whether {@link onSaveShortcut} has a submission for cmd/ctrl + shift + S. */
  hasShiftSaveShortcut?: () => boolean;
  /**
   * Whether leaving the page would lose changes, which asks first. Defaults to
   * the form being dirty and not saving. Slideouts guard their own changes.
   */
  hasUnsavedChanges?: () => boolean;
  /** Receives the response data when saving from a slideout. */
  onSuccess?: (data?: any) => void;
  /**
   * Called when a save fails: from a slideout with the response data, before
   * the errors are applied, and from a page with the response data less its
   * messages, which the page shows itself, after the errors are applied.
   */
  onError?: (data: any) => void;
  /** Runs before any submission, including the cmd/ctrl + s shortcut below. */
  onBeforeSave?: () => void;
  /**
   * Awaited before submitting; resolving `false` calls the save off. For work
   * the submission depends on, like creating the draft it will save.
   */
  prepare?: () => Promise<boolean>;
  /**
   * Whether a successful slideout save closes the panel even when it was asked
   * to stay open — when what was being edited no longer exists as it was.
   */
  forceClose?: () => boolean;
  /**
   * Whether a successful slideout save that keeps the panel open reloads it,
   * as a page reloads after its save, when the save changed what the panel
   * shows. The screen stays mounted, and the new props land before
   * {@link onSuccess}, while the form is still processing. Receives the
   * response data, so it can point the panel at what the save wrote first.
   */
  reloadKeptOpen?: (data?: any) => boolean;
  passwordConfirmation?: PasswordConfirmationOptions<T>;
  /**
   * Sugar over {@link passwordConfirmation}: require an elevated session when the
   * named fields differ from their initial values, or `'*'` for any dirty change
   * (via Inertia's `form.isDirty`). Ignored when `passwordConfirmation` is set
   * explicitly — reach for that when you need a custom predicate or
   * `minimumRemainingSeconds`.
   */
  elevatedFields?: Array<keyof T> | '*';
}

interface SettingsSaveSlideout {
  instance: Pick<SlideoutInstance, 'containerId'>;
  close(options?: {force?: boolean}): void;
  reload(options?: SlideoutReloadOptions): Promise<void>;
  saved(result?: SlideoutSaveResult): boolean;
}

export interface SettingsSaveDependencies {
  request: typeof http.request;
  reload: typeof router.reload;
  elevatedSession: Pick<typeof elevatedSessionManager, 'require'>;
  slideout: SettingsSaveSlideout | null;
  redirectUrl: Readonly<Ref<string | undefined>>;
}

function defaultDependencies(): SettingsSaveDependencies {
  const page = usePage<{redirectUrl?: string}>();

  return {
    request: (...args) => http.request(...args),
    reload: (...args) => router.reload(...args),
    elevatedSession: elevatedSessionManager,
    slideout: useSlideout(),
    redirectUrl: computed(() => page.props.redirectUrl),
  };
}

export function useSettingsSave<T extends object>(
  form: InertiaForm<T>,
  action: any,
  options: UseSettingsSaveOptions<T> = {},
  dependencies: SettingsSaveDependencies = defaultDependencies()
) {
  // Non-null when this screen is rendering inside a slideout, in which case
  // saving must not navigate — see `submitInSlideout()`.
  const {elevatedSession, redirectUrl, reload, request, slideout} =
    dependencies;

  // `elevatedFields` is sugar that generates a `passwordConfirmation` config, so
  // the proactive check and the 423 retry below both flow through one path. An
  // explicit `passwordConfirmation` always wins.
  const passwordConfirmation =
    options.passwordConfirmation ??
    elevatedFieldsConfirmation(form, options.elevatedFields);

  /** Whether this is the topmost panel, or the page when none is open. Only it saves. */
  function isTopmost(): boolean {
    const top = topStackedPanel();

    return top
      ? !!slideout &&
          top.element.dataset.slideoutId === slideout.instance.containerId
      : !slideout;
  }

  /** Whether this screen's shortcuts save: it's topmost, and they're enabled. */
  function canSave(): boolean {
    return isTopmost() && options.keyboardShortcutEnabled?.() !== false;
  }

  function onSaveShortcut(event: KeyboardEvent): void {
    if (options.onSaveShortcut) {
      options.onSaveShortcut(event);
    } else {
      save({redirect: false});
    }
  }

  if (!slideout) {
    useUnsavedChangesGuard(
      options.hasUnsavedChanges ?? (() => form.isDirty && !form.processing)
    );
  }

  useShortcut('Mod+S', onSaveShortcut, {
    description: () => t('Save'),
    group: () => t('Forms'),
    isAvailable: canSave,
    preventDefault: 'always',
  });
  useShortcut('Mod+Shift+S', onSaveShortcut, {
    description: () => t('Save and add another'),
    group: () => t('Forms'),
    // Slideouts have no Save menu, so they have no alternate save to run.
    isAvailable: () =>
      canSave() && !slideout && !!options.hasShiftSaveShortcut?.(),
    preventDefault: 'always',
  });

  /**
   * Whether a save is waiting on a step before it submits, such as
   * {@link UseSettingsSaveOptions.prepare} or a password confirmation.
   */
  let pending = false;

  /** Blocks other saves until `promise` settles. */
  function hold<R>(promise: Promise<R>): Promise<R> {
    pending = true;

    return promise.finally(() => {
      pending = false;
    });
  }

  function save({
    redirect = true,
    action: actionOverride,
    preserveScroll = true,
    keepOpen = !redirect,
    data: extraData = {},
    // Reset page state when this screen sends the user elsewhere, while saves
    // that remain on the current screen keep their local state by default.
    // Validation failures preserve input and errors instead of remounting.
    preserveState = redirect && (extraData.redirect || redirectUrl.value)
      ? 'errors'
      : true,
  }: FormSaveOptions = {}) {
    // Ignore saves while one is under way, so repeated save shortcuts and
    // clicks don't send duplicate requests.
    if (form.processing || pending) {
      return;
    }

    options.onBeforeSave?.();

    const submitOptions = redirect
      ? {
          preserveScroll,
          preserveState,
        }
      : {
          replace: true,
          preserveScroll,
        };

    /**
     * Save from inside a slideout, without navigating.
     *
     * `form.submit()` is an Inertia visit, which would replace the page *behind*
     * the panel. The controllers already answer JSON whenever the request
     * accepts it (`RespondsWithFlash`), so this posts directly and drives the
     * form state by hand. Note the failure status is **400**, not Laravel's
     * usual 422 — `asJsonFailure()` picks it.
     */
    async function submitInSlideout(retried = false): Promise<void> {
      const route = actionOverride ?? action();
      const routeIsString = Object(route).constructor === String;

      form.clearErrors();
      form.processing = true;

      try {
        const payload: Record<string, any> = {
          ...(options.transform?.(form.data()) ?? form.data()),
          ...extraData,
        };
        // Slideout submissions never navigate, including alternate redirects.
        delete payload.redirect;

        const response = await request({
          url: routeIsString ? String(route) : route.url,
          method: routeIsString ? 'post' : (route.method ?? 'post'),
          data: payload,
          headers: {
            'X-Craft-Container-Id': slideout!.instance.containerId,
          },
        });

        showMessagesFromResponse(response.data);

        const closing = !keepOpen || options.forceClose?.();

        let reloadFailed = false;

        if (!closing && options.reloadKeptOpen?.(response.data)) {
          await slideout!
            .reload({preserveState: true})
            .catch(() => (reloadFailed = true));
        }

        // As with an Inertia visit, the form is still processing while
        // `onSuccess` runs, so it can tell the save's own props apart.
        options.onSuccess?.(response.data);
        form.processing = false;

        // An opener that registered `onSaved` refreshes itself, and knows
        // better than we do what actually needs refreshing. Before the close:
        // closing drops the panel from the store, taking its handler with it.
        const handled = slideout!.saved({data: response.data});

        // Continue-editing submissions keep the panel open. `force` because
        // the form can still read dirty right after a save; Inertia clears it when its
        // defaults are updated, which the page behind does on reload.
        if (closing) {
          slideout!.close({force: true});
        } else if (reloadFailed) {
          // The save went through, but the screen still shows what it
          // replaced, and saving it again would go wrong. Load the panel
          // afresh instead, which shows its error if it fails again.
          void slideout!.reload();
        }

        if (handled) {
          return;
        }

        // Otherwise refresh the page behind to pick up whatever was just
        // saved. `reload()` preserves scroll and state inherently.
        reload();
      } catch (error) {
        form.processing = false;

        if (
          !isHttpError<{
            errors?: Record<string, string | string[]>;
          }>(error)
        ) {
          throw error;
        }

        const status = error.response?.status;

        if (passwordConfirmation && status === 423 && !retried) {
          void hold(
            elevatedSession.require({
              force: true,
              minimumRemainingSeconds:
                passwordConfirmation.minimumRemainingSeconds,
            })
          ).then((confirmed) => {
            if (confirmed) {
              void submitInSlideout(true);
            }
          });

          return;
        }

        if (error.response?.data) {
          options.onError?.(error.response.data);
        }

        const errors = error.response?.data?.errors;

        if (errors) {
          const messages = firstMessages(errors);
          Object.assign(form.errors, messages);
          form.setError(form.errors);

          return;
        }

        throw error;
      }
    }

    /**
     * Applies a failed page save that the server answered in the response
     * body: a 400 from `asJsonFailure()`, or a 422 from a failed validation.
     * The page stays as it is, keeping the input, and shows the failure's
     * message as a flashed one would be.
     */
    function applyPageFailure(response: {
      status: number;
      data: unknown;
      headers?: Record<string, string>;
    }): boolean {
      const {status, data, headers} = response;

      if (
        (status !== 400 && status !== 422) ||
        !data ||
        typeof data !== 'object'
      ) {
        return false;
      }

      // The page shows the messages, as it would have shown them flashed, so
      // `onError` gets what a failure that arrived with the next page would.
      const {
        message,
        messages,
        notificationSettings: _notificationSettings,
        ...failure
      } = data as Record<string, any>;
      const hasMessages = Array.isArray(messages) && messages.length > 0;
      const hasErrors =
        !!failure.errors && Object.keys(failure.errors).length > 0;

      // Nothing to show here, so Inertia shows the response as it would.
      if (!hasMessages && !message && !hasErrors) {
        return false;
      }

      if (hasMessages) {
        showMessagesFromResponse({messages});
      } else if (typeof message === 'string' && message) {
        // A bare `message` would show as a success.
        showError(message);
      }

      // What a failed save still wrote, such as a draft, would have reached
      // the other tabs with the page; Inertia doesn't relay this header.
      const broadcasts = headers?.['x-craft-broadcast'];
      if (broadcasts) {
        try {
          (JSON.parse(broadcasts) as BroadcastMessage[]).forEach((message) =>
            broadcast(message)
          );
        } catch {
          // Nothing to relay.
        }
      }

      if (hasErrors) {
        // One message per field, as Inertia gives them.
        failure.errors = firstMessages(failure.errors);
        Object.assign(form.errors, failure.errors);
        form.setError(form.errors);
      }

      options.onError?.(failure);

      return true;
    }

    function submit(retried = false) {
      if (slideout) {
        void submitInSlideout(retried);

        return;
      }

      form
        .clearErrors()
        .transform((data: T) => {
          const transformedData = options.transform?.(data) ?? data;

          const payload: Record<string, any> = {
            ...transformedData,
            ...extraData,
          };

          // An explicit redirect from extra data or the transform takes
          // precedence over the screen's default target.
          if (redirect && redirectUrl.value && !('redirect' in payload)) {
            payload.redirect = redirectUrl.value;
          }

          return payload;
        })
        .submit(actionOverride ?? action(), {
          ...submitOptions,
          // A failure flashed to the session would go to whichever request
          // comes next, which can be another tab's, so it comes back in the
          // response instead, as `applyPageFailure()` handles.
          headers: {'X-Craft-Json-Failure': '1'},
          onHttpException: (response) => {
            if (applyPageFailure(response)) {
              return false;
            }

            if (!passwordConfirmation || response.status !== 423 || retried) {
              return;
            }

            void hold(
              elevatedSession.require({
                force: true,
                minimumRemainingSeconds:
                  passwordConfirmation.minimumRemainingSeconds,
              })
            ).then((confirmed) => {
              if (confirmed) {
                submit(true);
              }
            });

            return false;
          },
          onError: (errors) => options.onError?.({errors}),
          onSuccess: options.onSuccess,
        });
    }

    if (options.prepare) {
      const prepare = options.prepare;
      void hold(prepare()).then((ready) => {
        if (ready) {
          confirmAndSubmit();
        }
      });

      return;
    }

    confirmAndSubmit();

    function confirmAndSubmit(): void {
      if (passwordConfirmation?.required(form.data())) {
        void hold(
          elevatedSession.require({
            minimumRemainingSeconds:
              passwordConfirmation.minimumRemainingSeconds,
          })
        ).then((confirmed) => {
          if (confirmed) {
            submit();
          }
        });

        return;
      }

      submit();
    }
  }

  return {save};
}

/**
 * Build a {@link PasswordConfirmationOptions} from the `elevatedFields` sugar.
 * An array snapshots each field's initial value and requires elevation when any
 * changes; `'*'` defers to Inertia's own dirty tracking.
 */
function elevatedFieldsConfirmation<T extends object>(
  form: InertiaForm<T>,
  fields: Array<keyof T> | '*' | undefined
): PasswordConfirmationOptions<T> | undefined {
  if (!fields) {
    return undefined;
  }

  if (fields === '*') {
    return {required: () => form.isDirty};
  }

  const baseline = new Map<keyof T, string>(
    fields.map((field) => [field, normalize(form[field])])
  );

  return {
    required: (data) =>
      fields.some((field) => normalize(data[field]) !== baseline.get(field)),
  };
}

/**
 * Stringify a field value for change comparison. Arrays are sorted first so a set
 * of permissions/groups compares equal regardless of order.
 */
function normalize<T>(value: T): string {
  return Array.isArray(value)
    ? JSON.stringify(
        [...value].sort((a, b) =>
          JSON.stringify(a).localeCompare(JSON.stringify(b))
        )
      )
    : JSON.stringify(value);
}
