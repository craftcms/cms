import {
  promptInDialog as promptInCraftDialog,
  type PromptDialogConfig,
} from '@craftcms/ui/utilities/prompt-dialog';
import {prefersFieldFocus} from './dialog-focus';

/**
 * `promptInDialog()` from `@craftcms/ui`, with the field focused on open only
 * for users who want autofocus. Everyone else starts on the dialog's title.
 */
export function promptInDialog(
  config: PromptDialogConfig
): Promise<string | null> {
  return promptInCraftDialog({autofocus: prefersFieldFocus(), ...config});
}
