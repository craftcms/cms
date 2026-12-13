import {t} from '@craftcms/ui';
import type CraftDialog from '@craftcms/ui/components/dialog/dialog';
import '@craftcms/ui/components/dialog/dialog';

/**
 * Asks in a dialog before something that can't be taken back, resolving with
 * `true` only if the confirming button is pressed. Cancel takes focus first,
 * so pressing Enter straight away changes nothing.
 */
export function confirmInDialog({
  label,
  message,
  confirmLabel,
}: {
  label: string;
  message: string;
  confirmLabel: string;
}): Promise<boolean> {
  return new Promise((resolve) => {
    const dialog = document.createElement('craft-dialog') as CraftDialog;
    dialog.setAttribute('label', label);

    const text = document.createElement('p');
    text.textContent = message;

    const cancel = document.createElement('craft-button');
    cancel.slot = 'footer';
    cancel.setAttribute('type', 'button');
    cancel.dataset.dialog = 'close';
    cancel.textContent = t('Cancel');

    const confirm = document.createElement('craft-button');
    confirm.slot = 'footer';
    confirm.setAttribute('type', 'button');
    confirm.setAttribute('variant', 'danger');
    confirm.textContent = confirmLabel;

    let confirmed = false;

    confirm.addEventListener('click', () => {
      confirmed = true;
      dialog.open = false;
    });

    dialog.addEventListener('craft-after-show', (event) => {
      if (event.target === dialog) {
        cancel.focus();
      }
    });

    // Nothing reopens it, so it goes once it has closed. The target check
    // skips the same event bubbling up from an overlay inside it.
    dialog.addEventListener('craft-after-hide', (event) => {
      if (event.target === dialog) {
        dialog.remove();
        resolve(confirmed);
      }
    });

    dialog.append(text, cancel, confirm);
    dialog.setAttribute('open', '');
    document.body.append(dialog);
  });
}

/** Asks whether to remove a dashboard tab along with its `num` widgets. */
export function confirmTabRemoval(name: string, num: number): Promise<boolean> {
  return confirmInDialog({
    label: t('Remove tab'),
    message: t(
      'Remove “{name}”? Its {num, number} {num, plural, =1{widget} other{widgets}} will be removed with it.',
      {name, num}
    ),
    confirmLabel: t('Remove'),
  });
}
