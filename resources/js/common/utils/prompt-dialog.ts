import {
  promptInDialog as promptInCraftDialog,
  type PromptDialogConfig,
} from '@craftcms/ui/utilities/prompt-dialog';
import {shortFormFocusesField} from './dialog-focus';

/**
 * `promptInDialog()` from `@craftcms/ui`, with the field focused on open, as
 * a prompt is a short form. Phones and tablets start on the dialog's title,
 * so no on-screen keyboard pops up.
 */
export function promptInDialog(
  config: PromptDialogConfig
): Promise<string | null> {
  return promptInCraftDialog({autofocus: shortFormFocusesField(), ...config});
}
