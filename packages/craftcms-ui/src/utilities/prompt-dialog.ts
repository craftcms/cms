import type CraftDialog from "../components/dialog/dialog.js";
import type CraftInput from "../components/input/input.js";
import { keepKeysInDialog } from "./confirm-dialog.js";
import { t } from "./translate.js";
import { uniqueId } from "./unique-id.js";

export interface PromptDialogConfig {
  /** The dialog's title and accessible name, such as “Rename tab”. */
  label: string;
  /** The text field's label, such as “Name”. */
  inputLabel: string;
  /** The field's starting value. */
  value?: string;
  /** The submit button's label, naming the action, such as “Save”. */
  submitLabel: string;
  /** Where focus goes once the dialog closes. See `CraftDialog.returnFocus`. */
  returnFocus?: CraftDialog["returnFocus"];
  /**
   * Whether the field takes focus on open. Otherwise the dialog's title does,
   * so screen reader users hear what's being asked first. Pass the user's
   * autofocus preference.
   */
  autofocus?: boolean;
}

/**
 * Asks for a line of text in a modal `craft-dialog`, in place of the
 * browser's `prompt()`. Resolves with the trimmed text, or `null` if the
 * dialog is canceled, dismissed, or submitted blank. The title takes focus
 * on open, or the field with `autofocus`, and Enter in the field submits it.
 * The dialog removes itself once it has closed.
 * `craft-dialog`, `craft-input` and `craft-button` must be registered, as they
 * are in the control panel.
 */
export function promptInDialog({
  label,
  inputLabel,
  value = "",
  submitLabel,
  returnFocus,
  autofocus = false,
}: PromptDialogConfig): Promise<string | null> {
  return new Promise((resolve) => {
    const dialog = document.createElement("craft-dialog") as CraftDialog;
    dialog.setAttribute("label", label);
    if (returnFocus) {
      dialog.returnFocus = returnFocus;
    }

    const form = document.createElement("form");
    form.id = uniqueId("prompt-dialog");

    const input = document.createElement("craft-input") as CraftInput;
    input.label = inputLabel;
    input.required = true;
    // Password managers stay out of it, since it isn't a login field.
    const native = document.createElement("input");
    native.slot = "input";
    native.type = "text";
    native.autocomplete = "off";
    native.setAttribute("data-1p-ignore", "");
    native.setAttribute("data-lpignore", "true");
    native.setAttribute("data-bwignore", "");
    native.setAttribute("data-form-type", "other");
    input.append(native);
    input.value = value;
    form.append(input);

    const cancel = document.createElement("craft-button");
    cancel.slot = "footer";
    cancel.setAttribute("type", "button");
    cancel.dataset.dialog = "close";
    cancel.textContent = t("Cancel");

    const submit = document.createElement("craft-button");
    submit.slot = "footer";
    submit.setAttribute("type", "submit");
    submit.setAttribute("form", form.id);
    submit.setAttribute("variant", "primary");
    submit.textContent = submitLabel;

    let result: string | null = null;

    form.addEventListener("submit", (event) => {
      event.preventDefault();
      result = String(input.value ?? "").trim() || null;
      dialog.open = false;
    });

    dialog.addEventListener("craft-after-show", (event) => {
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
    dialog.addEventListener("craft-after-hide", (event) => {
      if (event.target === dialog) {
        dialog.remove();
        resolve(result);
      }
    });

    keepKeysInDialog(dialog);
    dialog.append(form, cancel, submit);
    dialog.setAttribute("open", "");
    document.body.append(dialog);
  });
}
