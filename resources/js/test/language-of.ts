/**
 * The language of the element showing exactly this text, from its own `lang`
 * or an ancestor’s.
 */
export function languageOf(root: HTMLElement, text: string): string | null {
  const element = [...root.querySelectorAll('*')].find(
    (candidate) =>
      candidate.children.length === 0 && candidate.textContent?.trim() === text
  );

  if (!element) {
    throw new Error(`Nothing shows “${text}”`);
  }

  return element.closest('[lang]')?.getAttribute('lang') ?? null;
}
