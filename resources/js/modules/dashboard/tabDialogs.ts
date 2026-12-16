import { t } from "@craftcms/ui";
import { confirmInDialog } from "@craftcms/ui/utilities/confirm-dialog";
import { promptInDialog } from "@/common/utils/prompt-dialog";

/**
 * Asks for a dashboard tab's name, resolving with the trimmed name, or `null`
 * if it's canceled or left blank. Pass a tab's current name to rename it.
 */
export function askTabName(name = ""): Promise<string | null> {
  return promptInDialog({
    label: name ? t("Rename tab") : t("New tab"),
    inputLabel: t("Name"),
    value: name,
    submitLabel: name ? t("Save") : t("Add"),
  });
}

/** Asks whether to remove a dashboard tab along with its `num` widgets. */
export function confirmTabRemoval(name: string, num: number): Promise<boolean> {
  return confirmInDialog({
    label: t("Remove tab"),
    message: t(
      "Remove “{name}”? Its {num, number} {num, plural, =1{widget} other{widgets}} will be removed with it.",
      { name, num },
    ),
    confirmLabel: t("Remove"),
  });
}
