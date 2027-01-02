import {actionClient} from '@craftcms/ui';
import {useDocumentVisibility, useIntervalFn} from '@vueuse/core';
import {readonly, ref, watch} from 'vue';
import type {UserAvatarData} from '@/common/types';

/** One person currently working on the element. */
export interface ElementActivityEntry {
  userId: number;
  userName: string;
  /** Server-rendered thumbnail. */
  userThumb: string;
  /** The `<craft-avatar>` attributes that show the user. */
  userAvatar: UserAvatarData;
  type: string;
  message: string;
}

interface Options {
  /** `elements/recent-activity`, or null when the screen shouldn't poll. */
  url: string | null;
  elementType: string;
  /** The canonical element — activity is tracked against it, not the draft. */
  elementId: number | null;
  /**
   * The draft the screen is editing, read per poll rather than captured:
   * autosave creates a provisional draft partway through a session, and the
   * poll has to follow it. Otherwise the server resolves — and timestamps —
   * the canonical element, while {@link rebase} is storing the draft's stamp,
   * and every poll after the first autosave reports a change nobody made.
   */
  draftId: () => number | null;
  siteId: number | null;
  isProvisionalDraft: () => boolean;
  /** Last-modified stamps as rendered, used to detect upstream changes. */
  updatedTimestamps: {element: number | null; canonical: number | null};
  intervalMs?: number;
}

/**
 * Polls for other people editing this element, and notices when it changes
 * underneath the person editing it.
 *
 * Polling pauses while the tab is hidden — the legacy editor keeps going, but
 * a backgrounded tab has nobody to show the avatars to, and the timestamps are
 * re-read on the first poll after it returns.
 */
export function useElementActivity(options: Options) {
  const activity = ref<Array<ElementActivityEntry>>([]);
  const isStale = ref(false);
  const staleType = ref<'element' | 'canonical' | null>(null);

  // Advanced as the server reports them, so the notice fires once per change
  // rather than on every poll after one.
  let elementStamp = options.updatedTimestamps.element;
  let canonicalStamp = options.updatedTimestamps.canonical;

  // Bumped by every re-baseline. A poll that was in flight when the screen
  // saved describes the state before that save, so its stamps would read as
  // someone else's change — they're dropped instead.
  let baseline = 0;

  /** The adopting poll under way, which other polls wait on instead. */
  let adopting: Promise<void> | null = null;

  /**
   * With `adopt`, takes the element's stamp as the server reports it without
   * reporting it as a change, as after a failed save: it may have written the
   * draft, and the screen stays as it is rather than loading what the save
   * left behind. It never writes the canonical, so a change to that is still
   * reported.
   */
  async function poll({adopt = false}: {adopt?: boolean} = {}): Promise<void> {
    if (!options.url) {
      return;
    }

    // A poll that started before the save was settled would report its
    // write as someone else's change.
    if (adopting) {
      return adopting;
    }

    if (!adopt) {
      return request(options.url, false);
    }

    // It supersedes any poll in flight, which describe the state before it.
    baseline++;
    adopting = request(options.url, true).finally(() => (adopting = null));

    return adopting;
  }

  async function request(url: string, adopt: boolean): Promise<void> {
    const polled = baseline;

    try {
      const {data} = await actionClient.post(url, {
        elementType: options.elementType,
        elementId: options.elementId,
        draftId: options.draftId(),
        siteId: options.siteId,
        provisional: options.isProvisionalDraft() ? 1 : null,
      });

      activity.value = data.activity ?? [];

      if (polled !== baseline) {
        return;
      }

      // Saving a nested element bumps its owners' stamps too, so the server
      // flags stamps that came from this user's own nested saves.
      const elementChanged =
        elementStamp !== null &&
        data.updatedTimestamp !== elementStamp &&
        !data.updatedBySelf;
      // While adopting, a canonical that's the element itself, as an
      // unpublished draft is, changed only with the write being adopted.
      const canonicalChanged =
        !(adopt && data.canonicalIsElement) &&
        canonicalStamp !== null &&
        data.canonicalUpdatedTimestamp !== canonicalStamp &&
        !data.canonicalUpdatedBySelf;

      if ((elementChanged && !adopt) || canonicalChanged) {
        isStale.value = true;
        staleType.value = elementChanged && !adopt ? 'element' : 'canonical';
      }

      elementStamp = data.updatedTimestamp ?? elementStamp;
      canonicalStamp = data.canonicalUpdatedTimestamp ?? canonicalStamp;
    } catch {
      // A failed poll is not worth surfacing — the next one may well succeed,
      // and this is ambient information, not something the user asked for.
    }
  }

  /**
   * Re-baselines against the stamps the screen has just re-rendered with.
   *
   * Saving in place bumps the element's `dateUpdated` without navigating away,
   * which the next poll would otherwise report as someone else's change.
   */
  function rebase(timestamps: Options['updatedTimestamps']): void {
    baseline++;

    // Both stamps are comparable against what the poll reports: a save reports
    // the `dateUpdated` of the element it just wrote, and the server keeps that
    // the same instant as the one it reads back out of storage.
    elementStamp = timestamps.element;
    canonicalStamp = timestamps.canonical;

    isStale.value = false;
    staleType.value = null;
  }

  const visibility = useDocumentVisibility();

  const {pause, resume} = useIntervalFn(
    () => void poll(),
    options.intervalMs ?? 15000,
    {immediate: !!options.url, immediateCallback: !!options.url}
  );

  watch(visibility, (state, previous) => {
    // Skip the ref's initial resolution, which would otherwise duplicate the
    // poll `immediateCallback` already made.
    if (!options.url || previous === undefined) {
      return;
    }

    if (state === 'visible') {
      resume();
      void poll();
    } else {
      pause();
    }
  });

  return {
    activity: readonly(activity),
    isStale: readonly(isStale),
    staleType: readonly(staleType),
    poll,
    rebase,
  };
}
