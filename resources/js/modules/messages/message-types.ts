import {t} from '@craftcms/ui/utilities/translate';

export type MessageType = 'notice' | 'success' | 'error';

/**
 * Each type's icon and label. The label names the icon, and screen readers
 * hear it before what the notification says.
 */
export const MESSAGE_ICONS: Record<MessageType, [icon: string, label: string]> =
  {
    notice: ['info', 'Notice'],
    success: ['circle-check', 'Success'],
    error: ['alert', 'Error'],
  };

/** A type's label, translated, such as "Error". Unknown types are notices. */
export function messageTypeLabel(type: string | undefined): string {
  const [, label] = MESSAGE_ICONS[type as MessageType] ?? MESSAGE_ICONS.notice;

  return t(label);
}
