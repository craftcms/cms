/**
 * Whether `element` is a modal `craft-dialog`, open or not, or a component
 * built on one under its own name, such as the element selector modal or a
 * plugin's dialog.
 */
export function isModalDialog(element: Element): boolean {
  const CraftDialog = customElements.get('craft-dialog');

  return (
    CraftDialog !== undefined &&
    element instanceof CraftDialog &&
    !element.hasAttribute('non-modal')
  );
}
