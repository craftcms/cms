/**
 * An export run as `ExportRuns::toArray()` gives it, and what the pages that
 * list runs share: their status labels, and following unfinished runs until
 * they finish.
 */
import {t} from '@craftcms/ui';
import {router, usePoll} from '@inertiajs/vue3';
import {watch} from 'vue';
import {useAnnouncer} from '@/common/composables/useAnnouncer';

export type ExportRunStatus = 'pending' | 'running' | 'successful' | 'failed';

export interface ExportRun {
  id: string;
  name: string;
  status: ExportRunStatus;
  progress: number;
  exported: number;
  format: string;
  filename: string;
  size: number | null;
  sizeLabel: string | null;
  error: string | null;
  warnings: string[];
  user: string | null;
  dateCreated: string;
  started: {label: string; title: string};
  expires: {label: string; title: string} | null;
  downloadUrl: string | null;
  /** Why the file can't be downloaded, when it has sensitive data unmasked. */
  downloadNote: string | null;
}

export function unfinished(run: ExportRun): boolean {
  return run.status === 'pending' || run.status === 'running';
}

export function statusLabel(run: ExportRun): string {
  switch (run.status) {
    case 'pending':
      return t('Waiting to run');
    case 'running':
      return t('Running: {percent, number}% done', {percent: run.progress});
    case 'successful':
      return t('Successful');
    default:
      return t('Failed');
  }
}

/**
 * Reloads the page's `only` props every 2 seconds while any of its runs is
 * unfinished. A run that finishes meanwhile is announced, and the
 * notification it sent is brought in.
 */
export function useRunUpdates(runs: () => ExportRun[], only: string[]): void {
  const {announce} = useAnnouncer();
  const poll = usePoll(2000, {only}, {autoStart: false});

  watch(
    () => runs().some(unfinished),
    (running) => (running ? poll.start() : poll.stop()),
    {immediate: true}
  );

  watch(runs, (current, previous) => {
    const finished = current.find(
      (run) =>
        !unfinished(run) &&
        previous.some((before) => before.id === run.id && unfinished(before))
    );

    if (!finished) {
      return;
    }

    announce(
      finished.status === 'successful'
        ? t('The “{name}” export is ready to download.', {name: finished.name})
        : t('The “{name}” export failed.', {name: finished.name})
    );
    router.reload({only: ['craft']});
  });
}
