import {t} from '@craftcms/ui';
import type CraftDialog from '@craftcms/ui/components/dialog/dialog';
import type CraftInput from '@craftcms/ui/components/input/input';
import '@craftcms/ui/components/dialog/dialog';
import '@craftcms/ui/components/input/input';

/**
 * Asks for a dashboard tab's name in a dialog, resolving with the trimmed
 * name, or `null` if it's cancelled or left blank. Pass a tab's current name
 * to rename it.
 */
export function askTabName(name = ''): Promise<string | null> {
  return new Promise((resolve) => {
    const dialog = document.createElement('craft-dialog') as CraftDialog;
    dialog.setAttribute('label', name ? t('Rename tab') : t('New tab'));

    const form = document.createElement('form');
    form.id = `tab-name-${Math.random().toString(36).slice(2, 10)}`;

    const input = document.createElement('craft-input') as CraftInput;
    input.label = t('Name');
    input.required = true;
    // A tab's name isn't a login field, so password managers stay out of it.
    const native = document.createElement('input');
    native.slot = 'input';
    native.type = 'text';
    native.autocomplete = 'off';
    native.setAttribute('data-1p-ignore', '');
    native.setAttribute('data-lpignore', 'true');
    native.setAttribute('data-bwignore', '');
    native.setAttribute('data-form-type', 'other');
    input.append(native);
    input.value = name;
    form.append(input);

    const save = document.createElement('craft-button');
    save.slot = 'footer';
    save.setAttribute('type', 'submit');
    save.setAttribute('form', form.id);
    save.setAttribute('variant', 'primary');
    save.textContent = name ? t('Save') : t('Add');

    const cancel = document.createElement('craft-button');
    cancel.slot = 'footer';
    cancel.setAttribute('type', 'button');
    cancel.dataset.dialog = 'close';
    cancel.textContent = t('Cancel');

    let result: string | null = null;

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      result = String(input.value ?? '').trim() || null;
      dialog.open = false;
    });

    dialog.addEventListener('craft-after-show', (event) => {
      if (event.target === dialog) {
        input.focus();
      }
    });

    // Nothing reopens it, so it goes once it has closed. The target check
    // skips the same event bubbling up from an overlay inside it.
    dialog.addEventListener('craft-after-hide', (event) => {
      if (event.target === dialog) {
        dialog.remove();
        resolve(result);
      }
    });

    dialog.append(form, cancel, save);
    dialog.setAttribute('open', '');
    document.body.append(dialog);
  });
}
