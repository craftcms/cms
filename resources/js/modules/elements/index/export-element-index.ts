import {router} from '@inertiajs/vue3';
import {actionClient} from '@craftcms/ui';
import exportIndex from '@/actions/CraftCms/Cms/Http/Controllers/Elements/ElementIndex/ExportElementIndexController';
import {fromIndex} from '@actions/Export/ExportPlansController';
import {showMessagesFromResponse} from '@/modules/messages/messages';
import type {ElementIndexExportFormat} from './types/exporters';

/**
 * Downloads an export of the elements an index lists. `params` rebuild the
 * index's query on the server; the selected IDs and the limit narrow its
 * `criteria`. `columns` lists the index's visible columns, in order, for the
 * Visible columns export. Sensitive data is removed unless
 * `includeSensitiveData` asks for it, and the user can export it.
 *
 * An export of too many elements to download straight away runs in the
 * background instead, and its message says so.
 */
export async function exportElementIndex(
  params: Record<string, unknown>,
  format: ElementIndexExportFormat,
  type: string,
  selectedIds: ReadonlyArray<string | number> = [],
  limit?: number,
  columns?: ReadonlyArray<string>,
  includeSensitiveData = false
): Promise<void> {
  const criteria =
    params.criteria instanceof Object
      ? (params.criteria as Record<string, unknown>)
      : {};

  const response = await actionClient.request({
    url: exportIndex.url(),
    method: 'POST',
    data: {
      ...params,
      criteria: {
        ...criteria,
        ...(selectedIds.length ? {id: [...selectedIds]} : {}),
        ...(limit ? {limit} : {}),
      },
      type,
      format,
      ...(columns ? {columns: [...columns]} : {}),
      ...(includeSensitiveData ? {includeSensitiveData: true} : {}),
    },
    responseType: 'blob',
  });
  const blob = response.data as Blob;
  const disposition = String(response.headers['content-disposition'] ?? '');

  // A JSON export file is also `application/json`, so only a response that
  // isn't an attachment is a message.
  if (
    !/^\s*attachment\b/i.test(disposition) &&
    String(response.headers['content-type'] ?? '').includes('application/json')
  ) {
    showMessagesFromResponse(JSON.parse(await blob.text()));

    return;
  }

  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);
  const objectUrl = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = objectUrl;
  link.download = match?.[1] ? decodeURIComponent(match[1]) : 'download';
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(objectUrl);
}

/**
 * Saves the index's source, filters, sort and visible columns as an export
 * plan, then opens the plan.
 */
export function saveElementIndexExportPlan(
  params: Record<string, unknown>,
  columns: ReadonlyArray<string>
): void {
  router.post(fromIndex().url, {...params, columns: [...columns]} as never);
}
