import type CraftDialog from '../components/dialog/dialog.js';
import {t} from './translate.js';

export interface ConfirmDialogConfig {
  /**
   * The dialog's title and accessible name. Name the action and what it
   * applies to, such as “Delete entry” or “Revoke Zapier”, never a bare verb
   * such as “Delete”: screen readers announce it before the question.
   */
  label: string;
  /** The question to ask. */
  message: string;
  /** The confirm button's label, naming the action, such as “Delete”. */
  confirmLabel: string;
  /**
   * `danger` for deleting or discarding something, `primary` for an action
   * that can be taken back.
   */
  variant?: 'danger' | 'primary';
  /** Where focus goes once the dialog closes. See `CraftDialog.returnFocus`. */
  returnFocus?: CraftDialog['returnFocus'];
}

/**
 * The name of the control that asked for a confirmation, such as a menu
 * item's “Delete entry”, to title it with when no title was given. Empty when
 * the control has no name.
 */
export function confirmationTitleFrom(trigger?: Element | null): string {
  return (trigger?.getAttribute('aria-label') || trigger?.textContent || '')
    .trim()
    .replace(/\s+/g, ' ');
}

/**
 * Keeps keys pressed in a dialog from reaching the page's own shortcuts, as
 * the browser's dialogs do, so Mod+S can't save the form behind a question
 * about it. The dialog's own listeners still hear them, and Mod+S's browser
 * default, saving the page, is prevented.
 */
export function keepKeysInDialog(dialog: CraftDialog): void {
  dialog.addEventListener('keydown', (event) => {
    event.stopPropagation();
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
    }
  });
}

/**
 * Asks a yes-or-no question in a modal `craft-dialog`, in place of the
 * browser's `confirm()`. Resolves with `true` only if the confirm button is
 * pressed, and `false` if the dialog is canceled or dismissed. Cancel takes
 * focus first, so pressing Enter straight away changes nothing. The dialog
 * removes itself once it has closed. `craft-dialog` and `craft-button` must
 * be registered, as they are in the control panel.
 */
export function confirmInDialog({
  label,
  message,
  confirmLabel,
  variant = 'danger',
  returnFocus,
}: ConfirmDialogConfig): Promise<boolean> {
  return new Promise((resolve) => {
    const dialog = document.createElement('craft-dialog') as CraftDialog;
    dialog.setAttribute('label', label);
    if (returnFocus) {
      dialog.returnFocus = returnFocus;
    }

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
    confirm.setAttribute('variant', variant);
    confirm.textContent = confirmLabel;

    let confirmed = false;

    confirm.addEventListener('click', () => {
      confirmed = true;
      dialog.open = false;
    });

    // `autofocus` can't do this: craft-button doesn't pass focus to its inner
    // button.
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

    keepKeysInDialog(dialog);
    dialog.append(text, cancel, confirm);
    dialog.setAttribute('open', '');
    document.body.append(dialog);
  });
}
