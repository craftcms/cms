/** Waits for a mutation batch and the Lit update its observers request. */
export async function mutate(
  target: Node & {readonly updateComplete?: Promise<unknown>},
  change: () => void
): Promise<void> {
  let observer: MutationObserver | undefined;
  try {
    const delivered = new Promise<void>((resolve) => {
      observer = new MutationObserver(() => resolve());
      observer.observe(target, {
        childList: true,
        subtree: true,
        attributes: true,
        characterData: true,
      });
    });
    change();
    await delivered;
    await target.updateComplete;
  } finally {
    observer?.disconnect();
  }
}
