import {router} from '@inertiajs/vue3';
import {
  actionClient,
  showCopyTextPrompt,
  t,
  type BaseAction,
} from '@craftcms/ui';
import {runAction} from '@craftcms/ui/actions.mjs';
import {
  confirmationTitleFrom,
  confirmInDialog,
} from '@craftcms/ui/utilities/confirm-dialog';
import {computed, type ComputedRef} from 'vue';
import {openSlideout, type SlideoutController} from '@/common/slideouts';
import type {ActionItem} from '@/common/types';
import {ElementDeletionManager} from '@/modules/element-deletion-manager';
import type {UiProperties, UiValues} from '@/modules/ui/types';
import {openUiModal} from '@/modules/ui/open-ui-modal';
import {submitNativeForm} from '@/common/utils/forms';
import {replaceAssetFile} from '@/modules/assets/replaceAssetFile';
import {
  openImageEditorDialog,
  type ImageEditorSettings,
} from '@/modules/image-editor/open-image-editor-dialog';
import {copyElements} from '@/modules/elements/clipboard';
import {elevatedSessionManager} from '@/modules/auth/elevated-session/manager';
import {getCpUrl} from '@/common/craft/url';
import {showError, showNotice} from '@/modules/messages/messages';

/** Identifies an element for the CP clipboard. */
interface ElementCopyRef {
  type: string;
  id: string | number;
  siteId?: number | null;
  draftId?: number | null;
  revisionId?: number | null;
}

/**
 * What an action menu item does, as described by the server. The element
 * supplies behavior rather than markup plus an inline script, so the client
 * dispatches these itself.
 */
export type ElementActionBehavior =
  | {type: 'link'; href: string; newTab?: boolean}
  | {
      type: 'submit';
      actionUrl: string;
      params?: UiValues;
      /** Pre-encrypted by the server. */
      redirect?: string;
      confirm?: string;
      /** Re-authenticate before submitting, e.g. signing in as another user. */
      requireElevatedSession?: boolean;
    }
  | {type: 'copy'; elements: Array<ElementCopyRef>}
  | {
      type: 'delete';
      elementType: string;
      elementId: number;
      siteId: number | null;
      ownerId?: number | null;
      confirm: string;
      redirect: string;
    }
  | {
      type: 'slideout';
      url: string;
      entryTypeFromField?: boolean;
    }
  /** Loads and submits a server-built form, then reloads the page. */
  | {
      type: 'formModal';
      modalUrl: string;
      actionUrl: string;
      params?: UiValues;
    }
  // The asset behaviors below all hand off to a modal or uploader, and reload
  // the page afterwards rather than patching the file's details into it.
  | {
      type: 'previewFile';
      assetId: number;
      settings?: UiProperties;
    }
  | {type: 'download'; actionUrl: string; params?: UiValues}
  | {type: 'replaceFile'; assetId: number}
  | {type: 'editImage'; assetId: number; settings: ImageEditorSettings}
  /**
   * Dispatches a window event, as any other `event` action does, for a
   * plugin's own script to handle.
   */
  | Extract<BaseAction, {type: 'event'}>
  /**
   * Fetches a single-use URL and offers it for copying. Always behind an
   * elevated session — these URLs grant access to the account.
   */
  | {
      type: 'copyUrl';
      actionUrl: string;
      params?: UiValues;
      prompt: string;
    };

export interface ElementActionMenuButton {
  type?: 'button';
  label: string;
  icon?: string;
  color?: string;
  destructive?: boolean;
  behavior: ElementActionBehavior;
}

/** A rule between groups of items, as the server describes it. */
export interface ElementActionMenuSeparator {
  type: 'hr';
}

export type ElementActionMenuItem =
  | ElementActionMenuButton
  | ElementActionMenuSeparator;

interface Options {
  /**
   * Resolves a live value the behavior depends on — currently the entry type,
   * which the sidebar can change without saving.
   */
  currentEntryTypeId?: () => string | number | null;
  /**
   * The slideout the element is being edited in, if any. Actions that would
   * otherwise navigate or reload the page act on the panel instead: the page
   * behind it may have unsaved changes of its own.
   */
  slideout?: SlideoutController | null;
}

/**
 * Builds the function that carries out an element action's behavior directly,
 * rather than through registered jQuery handlers.
 */
export function createElementActionDispatcher({
  currentEntryTypeId,
  slideout = null,
}: Options = {}) {
  /**
   * Returns a promise for a behavior that opens a dialog, which settles once
   * the dialog has closed, and rejects if it can't be opened.
   */
  function dispatch(
    behavior: ElementActionBehavior,
    destructive = false,
    event?: Event,
    label?: string
  ): void | Promise<void> {
    const trigger =
      event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;

    switch (behavior.type) {
      case 'link':
        window.open(
          behavior.href,
          behavior.newTab ? '_blank' : '_self',
          behavior.newTab ? 'noopener' : undefined
        );

        return;

      case 'submit':
        return submit(behavior, destructive, label, trigger);

      case 'copy':
        copyElements(behavior.elements);

        return;

      case 'delete':
        // Routed through the deletion manager so blocking relations and
        // references can be reassigned before the element goes.
        new ElementDeletionManager(behavior.elementType, [behavior.elementId], {
          siteId: behavior.siteId,
          ownerId: behavior.ownerId,
          confirmationMessage: behavior.confirm,
          onSuccess: () => {
            if (slideout) {
              slideout.saved();
              slideout.close({force: true});
            } else {
              router.visit(behavior.redirect);
            }
          },
        });

        return;

      case 'slideout': {
        const entryTypeId = currentEntryTypeId?.();
        const url =
          behavior.entryTypeFromField && entryTypeId
            ? getCpUrl(`settings/entry-types/${entryTypeId}`)
            : behavior.url;
        // The store sends focus to the menu's button once the item is hidden.
        void openSlideout(url, trigger ? {opener: trigger} : {});

        return;
      }

      case 'formModal':
        void openUiModal({
          modalUrl: behavior.modalUrl,
          actionUrl: behavior.actionUrl,
          params: behavior.params,
          onSubmitted: () => router.reload(),
        });

        return;

      case 'previewFile':
        return new Craft.PreviewFileModal(
          behavior.assetId,
          behavior.settings ?? {}
        ).closed;

      case 'download':
        // A real form post, not an Inertia visit: the response is the file.
        submitNativeForm(behavior.actionUrl, behavior.params ?? {});

        return;

      case 'replaceFile':
        replaceAssetFile(behavior.assetId, reload);

        return;

      case 'copyUrl':
        void elevatedSessionManager.require().then(async (confirmed) => {
          if (!confirmed) {
            return;
          }

          try {
            const {data} = await actionClient.post(
              behavior.actionUrl,
              behavior.params ?? {}
            );

            showCopyTextPrompt({
              label: behavior.prompt,
              value: data.url,
            });
          } catch (error: any) {
            showError(
              error?.response?.data?.message ?? t('A server error occurred.')
            );
          }
        });

        return;

      case 'editImage':
        return openImageEditorDialog(behavior.settings, (result) => {
          if (!result.newAssetId) {
            reload();
            return;
          }

          // Saved as a new asset, which takes the edited one's place wherever
          // the panel was opened from; the panel is still editing the old one.
          if (slideout) {
            slideout.saved({
              data: {
                replacedAssetId: behavior.assetId,
                newAssetId: result.newAssetId,
              },
            });
            slideout.close({force: true});
          }
        }).then(({closed}) => closed);

      case 'event':
        void runAction(behavior, {
          trigger: trigger ?? undefined,
          sourceEvent: event,
        });

        return;

      default:
        console.warn(
          `Unknown element action behavior type: ${(behavior as {type: string}).type}`
        );
    }
  }

  /** Posts a `submit` behavior, once its `confirm` question is confirmed. */
  async function submit(
    behavior: Extract<ElementActionBehavior, {type: 'submit'}>,
    destructive: boolean,
    label?: string,
    trigger?: Element | null
  ): Promise<void> {
    if (
      behavior.confirm &&
      !(await confirmInDialog({
        label: label || confirmationTitleFrom(trigger) || t('Confirm action'),
        message: behavior.confirm,
        confirmLabel: label || t('Continue'),
        variant: destructive ? 'danger' : 'primary',
      }))
    ) {
      return;
    }

    const params = {...behavior.params};
    if (behavior.redirect && !slideout) params.redirect = behavior.redirect;

    const post = slideout
      ? () =>
          void submitInSlideout(
            slideout,
            behavior.actionUrl,
            params,
            destructive
          )
      : () => router.post(behavior.actionUrl, params);

    if (behavior.requireElevatedSession) {
      void elevatedSessionManager.require().then((confirmed) => {
        if (confirmed) {
          post();
        }
      });

      return;
    }

    post();
  }

  /** Refreshes what's showing the element: its slideout, or the page. */
  function reload(): void {
    if (slideout) {
      void slideout.reload();
    } else {
      router.reload();
    }
  }

  /**
   * Submits an action from inside a slideout, where an Inertia visit would
   * replace the page behind the panel.
   *
   * A destructive action leaves nothing to show, so the panel closes, and the
   * opener hears of it as a real change. Anything else — validating, say —
   * may not have changed the element at all, so the opener only refreshes, as
   * it would for a draft, rather than marking itself as modified; the panel
   * reloads.
   */
  async function submitInSlideout(
    panel: SlideoutController,
    actionUrl: string,
    params: UiValues,
    destructive: boolean
  ): Promise<void> {
    try {
      const {data} = await actionClient.post(actionUrl, params);

      if (data?.message) {
        showNotice(data.message);
      }

      panel.saved(destructive ? {data} : {draft: true, data});

      if (destructive) {
        panel.close({force: true});
      } else {
        await panel.reload();
      }
    } catch (error: any) {
      showError(
        error?.response?.data?.message ?? t('A server error occurred.')
      );
    }
  }

  return dispatch;
}

/**
 * Builds the descriptor-to-{@link ActionItem} mapper, dispatcher and all.
 *
 * Separate from {@link useElementActionMenu} so a caller with many menus — a
 * relation field drawing one per chip — can map them all through a single
 * dispatcher instead of standing up a computed per element.
 */
export function createElementActionMenu(options: Options = {}) {
  const dispatch = createElementActionDispatcher(options);

  return (items: Array<ElementActionMenuItem>): Array<ActionItem> =>
    items.map((item): ActionItem =>
      item.type === 'hr'
        ? {type: 'hr'}
        : {
            label: item.label,
            icon: item.icon,
            iconColor: item.color,
            variant: item.destructive ? 'danger' : undefined,
            onClick: (event: Event) =>
              dispatch(item.behavior, item.destructive, event, item.label),
          }
    );
}

/** One element's action menu, kept in step with the descriptors it's given. */
export function useElementActionMenu(
  items: () => Array<ElementActionMenuItem>,
  options: Options = {}
): ComputedRef<Array<ActionItem>> {
  const toActionItems = createElementActionMenu(options);

  return computed(() => toActionItems(items()));
}
