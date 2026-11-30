import {isCancel, isHttpError} from '@craftcms/ui';
import {uuid} from '@/common/craft/strings';
import {createGlobalState} from '@vueuse/core';
import {usePage} from '@inertiajs/vue3';
import {computed, shallowReactive, shallowRef} from 'vue';
import type {ScreenPanels} from '@/common/composables/screenPanels';
import type {CraftData} from '@/common/composables/useCraftData';
import {
  useLocalStorage,
  useSessionStorage,
} from '@/common/composables/useStorage';

/** The id of the button that opens Ask AI: the global footer’s, or the header’s below `lg`. */
export const ASSISTANT_TOGGLE_ID = 'cp-assistant-toggle';

/** What {@link useAssistantPopover}’s `openId` is while Ask AI is open. */
export const ASK_AI = 'ask-ai';

/** The id of Ask AI’s panel among an element editor’s details panels. */
export const ASSISTANT_PANEL_ID = 'ai-assistant';

/** An error response from the assistant’s endpoint, with the message the server gave. */
export class AssistantRequestError extends Error {}

/** A screen an element editor is shown in. */
interface AssistantScreen {
  panels: () => ScreenPanels | null;
  /** Whether the assistant can work with its editor’s element. */
  hasElement: boolean;
  /** Whether Ask AI is a panel of its details column. */
  holdsAssistant: () => boolean;
}

/** The screens element editors are shown in, in the order they were opened. */
const screens = shallowReactive<AssistantScreen[]>([]);

/**
 * Registers the screen an element editor is shown in, such as a page, a
 * slideout or Live Preview’s pane. `hasElement` is false for an editor the
 * assistant can’t work with, such as a revision’s, so the assistant has no
 * open element while it’s in front, rather than one behind it.
 * `holdsAssistant` says whether Ask AI is a panel of the screen's details
 * column, as it is in a slideout or Live Preview, rather than the global
 * footer's popover, as it is on a page. Returns a function that unregisters
 * it.
 */
export function registerAssistantScreen(
  panels: () => ScreenPanels | null,
  hasElement: boolean,
  holdsAssistant: () => boolean = () => true
): () => void {
  const screen: AssistantScreen = {panels, hasElement, holdsAssistant};
  screens.push(screen);

  return () => {
    const index = screens.indexOf(screen);

    if (index !== -1) {
      screens.splice(index, 1);
    }
  };
}

/** The latest open editor’s screen. */
const currentScreen = computed(
  () => screens.filter((screen) => screen.panels() !== null).at(-1) ?? null
);

/**
 * The panels of the latest open editor’s screen, such as a slideout’s or Live
 * Preview’s, where Ask AI is a panel rather than a popover. `null` while no
 * editor is open, or while the latest is on a page.
 */
export const assistantEditorPanels = computed<ScreenPanels | null>(() =>
  currentScreen.value?.holdsAssistant()
    ? (currentScreen.value.panels() ?? null)
    : null
);

/**
 * Whether the latest open editor is one the assistant can’t work with, such
 * as a revision’s, so no element is open for it.
 */
export const assistantScreenLacksElement = computed(
  () => currentScreen.value?.hasElement === false
);

/**
 * The assistant’s popovers, which open from the global footer: Ask AI’s, and
 * each minimized conversation’s. One is open at a time. In an element editor,
 * Ask AI is a panel of its details column instead, and {@link ASK_AI} is the
 * `openId` while that’s open. One state for the whole control panel, since
 * the buttons and the popovers are rendered apart.
 */
export const useAssistantPopover = createGlobalState(() => {
  /** The open popover: {@link ASK_AI}, a minimized conversation’s id, or none. */
  const openId = shallowRef<string | null>(null);
  /** The button Ask AI’s popover opens from, whichever is showing. */
  const anchor = shallowRef<HTMLElement | null>(null);
  const isOpen = computed(() => openId.value === ASK_AI);
  /**
   * Whether Ask AI is open but its popover is waiting for the chat to load,
   * for its button to show.
   */
  const loading = shallowRef(false);

  /** Opens Ask AI, or its panel in an editor, and moves focus to its message box. */
  function show(): void {
    openId.value = ASK_AI;
  }

  return {
    openId,
    anchor,
    /** Whether Ask AI’s popover is open. */
    isOpen,
    loading,
    show,
    /** Opens Ask AI, or closes it. */
    toggle(): void {
      if (isOpen.value) {
        openId.value = null;
      } else {
        show();
      }
    },
  };
});

/** The current conversation’s id, kept for the browser tab, for each user. */
export const useAssistantThread = createGlobalState(() => {
  const userId =
    usePage<{craft?: CraftData}>().props.craft?.currentUser?.id ?? 0;

  return useSessionStorage(`aiAssistant.thread.${userId}`, uuid());
});

/**
 * The conversations minimized to the global footer, for each user, oldest
 * first. Each stays there, across reloads and tabs, until it's closed or
 * opened in Ask AI again.
 */
export const useMinimizedChats = createGlobalState(() => {
  const userId =
    usePage<{craft?: CraftData}>().props.craft?.currentUser?.id ?? 0;
  const ids = useLocalStorage<string[]>(`aiAssistant.minimized.${userId}`, []);

  /** Takes a conversation out of the footer. */
  function remove(id: string): void {
    if (ids.value.includes(id)) {
      ids.value = ids.value.filter((item) => item !== id);
    }
  }

  return {
    ids,
    /** Puts a conversation in the footer, the latest beside Ask AI. */
    minimize(id: string): void {
      ids.value = [...ids.value.filter((item) => item !== id), id];
    },
    remove,
    /** Keeps only the conversations that still exist. */
    keepOnly(existing: string[]): void {
      const kept = ids.value.filter((id) => existing.includes(id));

      if (kept.length !== ids.value.length) {
        ids.value = kept;
      }
    },
  };
});

/**
 * An error from a request to one of the assistant’s actions, with the
 * server’s message, if it gave one.
 */
export function requestError(error: unknown): unknown {
  if (!isHttpError<{message?: string} | string>(error) || isCancel(error)) {
    return error;
  }

  const data = error.response?.data;

  return new AssistantRequestError(
    (typeof data === 'object' && data?.message) || error.message,
    {cause: error}
  );
}

/**
 * Whether a modal dialog is open, such as the element picker a chat opens to
 * add context, whose focus would otherwise close the chat’s popover.
 */
function modalDialogOpen(): boolean {
  return (
    document.querySelector('dialog:modal') !== null ||
    Array.from(document.querySelectorAll('[open]')).some(
      (element) => element.shadowRoot?.querySelector('dialog:modal') != null
    )
  );
}

/**
 * Keeps a chat’s popover open while a modal dialog is, for its
 * `craft-before-hide` event: focus moving into the dialog, or a click in it,
 * would close it otherwise.
 */
export function holdOpenForDialog(event: Event): void {
  if (modalDialogOpen()) {
    event.preventDefault();
  }
}

/**
 * Keeps an Escape keydown in an open chat popover from reaching the page,
 * for the popover’s `keydown` event. The popover closes on the key’s release,
 * and marks the keydown handled, but a slideout behind it, which listens with
 * legacy Garnish, can miss that mark and close on the same press.
 */
export function keepEscapeInside(event: KeyboardEvent): void {
  const popover = event.currentTarget as HTMLElement & {open?: boolean};

  if (event.key === 'Escape' && popover.open) {
    event.stopPropagation();
  }
}
