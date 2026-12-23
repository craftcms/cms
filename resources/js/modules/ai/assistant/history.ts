import {actionClient, interfaceLanguage} from '@craftcms/ui';
import {createGlobalState} from '@vueuse/core';
import {shallowRef} from 'vue';
import AssistantController from '@/actions/CraftCms/Cms/Ai/Http/Controllers/AssistantController';

/** A conversation in the chat history. */
export interface AssistantConversation {
  id: string;
  title: string;
  /** When its latest message was sent, as an ISO 8601 date. */
  updatedAt: string;
}

/**
 * Conversations from the same day in the user’s time zone, under a heading
 * for that day: “Today”, “Yesterday”, or the date.
 */
export interface AssistantConversationGroup {
  heading: string;
  /**
   * The language a date heading is written in, when it isn't the control
   * panel's, such as `ro-MD` for “4 noiembrie 2026”.
   */
  lang: string | null;
  conversations: AssistantConversation[];
}

/** Fetches the user’s conversations, latest first, grouped by day. */
export async function fetchConversations(): Promise<
  AssistantConversationGroup[]
> {
  const {data} = await actionClient.get<{
    groups: AssistantConversationGroup[];
  }>(AssistantController.conversations.url());

  return data.groups;
}

/**
 * The user’s conversations, latest first, which give the global footer’s
 * minimized conversations their titles. Fetched again once one changes, such
 * as when a reply finishes or one is renamed.
 */
export const useConversations = createGlobalState(() => {
  const conversations = shallowRef<AssistantConversation[]>([]);
  /** Whether the conversations have been fetched at least once. */
  const loaded = shallowRef(false);

  /** Fetches the conversations again. A failure keeps the ones from before. */
  async function refresh(): Promise<void> {
    try {
      conversations.value = (await fetchConversations()).flatMap(
        (group) => group.conversations
      );
      loaded.value = true;
    } catch {
      // The footer’s chats are a convenience; Ask AI works without them.
    }
  }

  /**
   * Whether a conversation may have stored messages to load: it's one of the
   * user's, or they haven't been fetched yet to tell.
   */
  function mayBeStored(id: string): boolean {
    return !loaded.value || conversations.value.some((item) => item.id === id);
  }

  return {conversations, loaded, refresh, mayBeStored};
});

/**
 * How long ago a date was, in its largest whole unit: short, such as “11 min”,
 * for display, and long, such as “11 minutes ago”, for assistive tech. Both are
 * in the control panel's language, as the words around them are.
 */
export function formatAge(
  date: Date,
  now: Date = new Date()
): {short: string; long: string} {
  const seconds = Math.max(0, (now.getTime() - date.getTime()) / 1000);
  const [value, unit] = ageUnit(seconds);
  const language = interfaceLanguage();

  return {
    short: new Intl.NumberFormat(language, {
      style: 'unit',
      unit,
      unitDisplay: 'short',
    }).format(value),
    long: new Intl.RelativeTimeFormat(language, {numeric: 'auto'}).format(
      -value,
      unit
    ),
  };
}

function ageUnit(
  seconds: number
): [number, 'minute' | 'hour' | 'day' | 'week'] {
  const minutes = Math.floor(seconds / 60);
  const hours = Math.floor(minutes / 60);
  const days = Math.floor(hours / 24);

  if (days >= 7) {
    return [Math.floor(days / 7), 'week'];
  }

  if (days >= 1) {
    return [days, 'day'];
  }

  if (hours >= 1) {
    return [hours, 'hour'];
  }

  return [minutes, 'minute'];
}
