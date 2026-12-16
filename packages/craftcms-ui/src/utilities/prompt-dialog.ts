import type CraftDialog from '../components/dialog/dialog.js';
import type CraftInput from '../components/input/input.js';
import {keepKeysInDialog} from './confirm-dialog.js';
import {t} from './translate.js';
import {uniqueId} from './unique-id.js';

export interface PromptDialogConfig {
  /**
   * The dialog's title and accessible name. Name the action and what it
   * applies to, such as “Rename tab”, never a bare verb such as “Rename”.
   */
  label: string;
  /** The text field's label, such as “Name”. */
  inputLabel: string;
  /** The field's starting value. */
  value?: string;
  /** The submit button's label, naming the action, such as “Save”. */
  submitLabel: string;
  /** Where focus goes once the dialog closes. See `CraftDialog.returnFocus`. */
  returnFocus?: CraftDialog['returnFocus'];
  /**
   * Whether the field takes focus on open. Otherwise the dialog's title does.
   * A prompt is a short form, so pass `true`, other than on phones and
   * tablets, where focusing the field pops up the on-screen keyboard.
   */
  autofocus?: boolean;
}

/** How long the blank error's announcement stays, as the control panel's own announcements do. */
const STATUS_CLEAR_DELAY = 5000;

/**
 * Asks for a line of text in a modal `craft-dialog`, in place of the
 * browser's `prompt()`. Resolves with the trimmed text, or `null` if the
 * dialog is canceled or dismissed. Submitting it blank keeps it open, with
 * an error on the field. The title takes focus on open, or the field with
 * `autofocus`, and Enter in the field submits it. The dialog removes itself
 * once it has closed. `craft-dialog`, `craft-input` and `craft-button` must
 * be registered, as they are in the control panel.
 */
export function promptInDialog({
  label,
  inputLabel,
  value = '',
  submitLabel,
  returnFocus,
  autofocus = false,
}: PromptDialogConfig): Promise<string | null> {
  return new Promise((resolve) => {
    const dialog = document.createElement('craft-dialog') as CraftDialog;
    dialog.setAttribute('label', label);
    if (returnFocus) {
      dialog.returnFocus = returnFocus;
    }

    const form = document.createElement('form');
    form.id = uniqueId('prompt-dialog');

    const input = document.createElement('craft-input') as CraftInput;
    input.label = inputLabel;
    input.required = true;
    // Password managers stay out of it, since it isn't a login field.
    const native = document.createElement('input');
    native.slot = 'input';
    native.type = 'text';
    native.autocomplete = 'off';
    native.setAttribute('data-1p-ignore', '');
    native.setAttribute('data-lpignore', 'true');
    native.setAttribute('data-bwignore', '');
    native.setAttribute('data-form-type', 'other');
    input.append(native);
    input.value = value;
    form.append(input);

    const cancel = document.createElement('craft-button');
    cancel.slot = 'footer';
    cancel.setAttribute('type', 'button');
    cancel.dataset.dialog = 'close';
    cancel.textContent = t('Cancel');

    const submit = document.createElement('craft-button');
    submit.slot = 'footer';
    submit.setAttribute('type', 'submit');
    submit.setAttribute('form', form.id);
    submit.setAttribute('variant', 'primary');
    submit.textContent = submitLabel;

    let result: string | null = null;

    // The error goes in the field's feedback, which describes the input, so
    // it's read along with the field once focus returns there.
    const error = document.createElement('ul');
    error.slot = 'feedback';
    error.className = 'error-list';
    // Focus moving to the field reads its error; when focus is already there
    // (Enter pressed in it), this announces it instead.
    const status = document.createElement('span');
    // Hidden inline, since this sits outside any component's styles, and
    // plugins' pages may not load the control panel's.
    status.style.cssText =
      'position:absolute;width:1px;height:1px;margin:-1px;padding:0;' +
      'overflow:hidden;clip-path:inset(50%);white-space:nowrap;border:0';
    status.setAttribute('role', 'status');
    form.append(status);
    // The announcement only says what the field's error already does, so it
    // goes once it's been read, rather than staying as a second copy.
    let statusFrame: number | undefined;
    let statusTimer: ReturnType<typeof setTimeout> | undefined;
    const clearStatus = () => {
      if (statusFrame !== undefined) cancelAnimationFrame(statusFrame);
      clearTimeout(statusTimer);
      statusFrame = statusTimer = undefined;
      status.textContent = '';
    };
    const announceError = (text: string) => {
      clearStatus();
      // A frame later, so a repeat of the same message is announced again.
      statusFrame = requestAnimationFrame(() => {
        statusFrame = undefined;
        status.textContent = text;
        statusTimer = setTimeout(clearStatus, STATUS_CLEAR_DELAY);
      });
    };
    const clearError = () => {
      input.invalid = false;
      error.remove();
      clearStatus();
    };

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const text = String(input.value ?? '').trim();
      if (text === '') {
        const message = document.createElement('li');
        message.textContent = t('{attribute} cannot be blank.', {
          attribute: inputLabel,
        });
        error.replaceChildren(message);
        input.append(error);
        input.invalid = true;
        clearStatus();
        if (input.matches(':focus-within')) {
          announceError(message.textContent ?? '');
        } else {
          input.focus();
        }
        return;
      }
      result = text;
      dialog.open = false;
    });

    input.addEventListener('input', () => {
      if (input.invalid && String(input.value ?? '').trim() !== '') {
        clearError();
      }
    });

    dialog.addEventListener('craft-after-show', (event) => {
      if (event.target === dialog) {
        if (autofocus) {
          input.focus();
        } else {
          dialog.focusTitle();
        }
      }
    });

    // Nothing reopens it, so it goes once it has closed. The target check
    // skips the same event bubbling up from an overlay inside it.
    dialog.addEventListener('craft-after-hide', (event) => {
      if (event.target === dialog) {
        clearStatus();
        dialog.remove();
        resolve(result);
      }
    });

    keepKeysInDialog(dialog);
    dialog.append(form, cancel, submit);
    dialog.setAttribute('open', '');
    document.body.append(dialog);
  });
}
