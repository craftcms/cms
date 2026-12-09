import {t} from '@craftcms/ui';
import {
  runAction,
  type BaseAction,
  type RunActionOptions,
} from '@craftcms/ui/actions.mjs';
import type {BulkActionItem, BulkActionParams} from '../types/actions';
import {showError, showNotice} from '@/modules/messages/messages';
import {ElementDeletionManager} from '@/modules/element-deletion-manager';

/**
 * Shows the deletion blockers of the elements an action such as Delete is
 * about to delete, as the edit page's Delete action does. Resolves to the
 * item to perform, without its confirmation when the user already confirmed
 * the deletion in the blockers modal, or `null` when they closed it. Items
 * that don't ask for the check resolve unchanged.
 */
export async function checkDeletionBlockers(
  item: BulkActionItem,
  elements: {
    elementType: string;
    elementIds: ReadonlyArray<string | number>;
    siteId?: unknown;
    ownerId?: unknown;
  }
): Promise<BulkActionItem | null> {
  const action = item.action;
  if (!item.deletionBlockers || action?.type !== 'http') {
    return item;
  }

  const body = action.body ?? {};
  const result = await ElementDeletionManager.confirmElements(
    elements.elementType,
    elements.elementIds,
    {
      siteId: elements.siteId ?? null,
      ownerId: elements.ownerId ?? null,
      withDescendants: Boolean(body.withDescendants),
      hardDelete: Boolean(body.hard),
    }
  );

  if (!result) {
    return null;
  }

  // As on the edit page, confirming in the modal stands in for the action's
  // own confirmation, except for a permanent deletion or a custom message
  if (result !== true && !body.hard && !body.confirmationMessage) {
    return {...item, action: {...action, confirm: undefined}};
  }

  return item;
}

export function elementActionRequest(
  item: BulkActionItem,
  params: BulkActionParams
): BaseAction {
  const action = item.action;

  if (!action || (action.type !== 'http' && action.type !== 'download')) {
    throw new Error('Element action does not contain an executable request.');
  }

  return {...action, body: {...action.body, ...params}};
}

export async function runElementAction(
  item: BulkActionItem,
  params: BulkActionParams,
  options: RunActionOptions = {}
): Promise<void> {
  try {
    await runAction(elementActionRequest(item, params), options);
    showNotice(t('Done'));
  } catch (cause) {
    showError(
      cause instanceof Error ? cause.message : t('A server error occurred.')
    );

    throw cause;
  }
}
