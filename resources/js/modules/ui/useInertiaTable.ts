import {mergeDataIntoQueryString} from '@inertiajs/core';
import {router, usePage} from '@inertiajs/vue3';
import {computed, nextTick} from 'vue';
import {t} from '@craftcms/ui';
import type {
  AdminTablePage,
  AdminTableRequest,
} from '@/modules/admin-table/types';
import {pageParam} from '@/common/craft/url';
import {useSlideout} from '@/common/slideouts/useSlideout';
import type {TableNodePayload, TableRow} from './table-types';

/**
 * Pages a table through its screen's URL. In a slideout, that's the panel's
 * screen, which reloads in place, rather than the page behind it.
 */
export function useInertiaTable(getNode: () => TableNodePayload) {
  const page = usePage();
  const slideout = useSlideout();
  const screenUrl = () => slideout?.instance.href ?? page.url;
  const requestState = computed<AdminTableRequest | undefined>(() => {
    const pagination = getNode().props.pagination;
    if (!pagination) return;

    const params = new URL(screenUrl(), location.origin).searchParams;
    const field = params.get('sort[0][field]');
    return {
      page: pagination.current_page,
      perPage: pagination.per_page,
      search: params.get('search') ?? undefined,
      status: params.get('status') ?? undefined,
      sort: field
        ? [
            {
              field,
              direction:
                params.get('sort[0][direction]') === 'desc' ? 'desc' : 'asc',
            },
          ]
        : undefined,
    };
  });

  function loadRows(
    request: AdminTableRequest,
    signal: AbortSignal
  ): Promise<AdminTablePage<TableRow>> {
    signal.throwIfAborted();
    const pageKey = pageParam();
    const url = new URL(screenUrl(), location.origin);
    const query = Object.fromEntries(url.searchParams);
    for (const key of Object.keys(query)) {
      if (
        key === pageKey ||
        key === 'per_page' ||
        key === 'search' ||
        key === 'status' ||
        /^sort(?:\[|$)/.test(key)
      )
        delete query[key];
    }

    const data = {
      ...query,
      [pageKey]: request.page,
      per_page: request.perPage,
      ...(request.search ? {search: request.search} : {}),
      ...(request.status ? {status: request.status} : {}),
      ...(request.sort
        ? {
            sort: Object.fromEntries(
              request.sort.map((sort, index) => [index, sort])
            ),
          }
        : {}),
    };

    async function currentPage(): Promise<AdminTablePage<TableRow>> {
      await nextTick();
      const {rows, pagination} = getNode().props;
      if (!pagination) {
        throw new Error(t('Couldn’t load table data.'));
      }

      return {rows, pagination};
    }

    if (slideout) {
      const [href] = mergeDataIntoQueryString('get', url.pathname, data);

      return slideout
        .reload({href: String(href), preserveState: true})
        .then(() => {
          signal.throwIfAborted();

          return currentPage();
        });
    }

    return new Promise((resolve, reject) => {
      let cancel: (() => void) | undefined;
      let successful = false;
      const abort = () => {
        cancel?.();
        reject(new DOMException('Table request canceled.', 'AbortError'));
      };
      signal.addEventListener('abort', abort, {once: true});

      router.get(url.pathname, data, {
        only: ['ui'],
        preserveState: true,
        preserveScroll: true,
        onCancelToken: (token) => {
          cancel = () => token.cancel();
          if (signal.aborted) abort();
        },
        onCancel: () =>
          reject(new DOMException('Table request canceled.', 'AbortError')),
        onError: reject,
        onSuccess: async () => {
          successful = true;
          await currentPage().then(resolve, reject);
        },
        onFinish: () => {
          signal.removeEventListener('abort', abort);
          if (!successful) reject(new Error(t('Couldn’t load table data.')));
        },
      });
    });
  }

  return {loadRows, requestState};
}
