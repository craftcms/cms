type Card = HTMLElement & {
  updateComplete: Promise<boolean>;
  selectLabel: string | null;
  selectDisabled: boolean;
};

/** The `craft-card` that is, or is within, `target`. */
export function cardOf(target: Element): Card {
  return (
    target.localName === 'craft-card'
      ? target
      : target.querySelector('craft-card')!
  ) as Card;
}

/** The checkbox a `selectable` card draws in its shadow root. */
export async function cardCheckbox(target: Element): Promise<HTMLInputElement> {
  const card = cardOf(target);
  await card.updateComplete;

  return card.shadowRoot!.querySelector<HTMLInputElement>(
    'input[part~="select"]'
  )!;
}

/**
 * Ticks or clears a card's checkbox the way a browser does: the click that
 * carries the modifier keys, then the input's `change`.
 */
export async function toggleCard(
  target: Element,
  checked = true,
  {shiftKey = false} = {}
): Promise<void> {
  const input = await cardCheckbox(target);
  // The test sets `checked` itself, so the click mustn't toggle it as well.
  input.addEventListener('click', (event) => event.preventDefault(), {
    once: true,
  });
  input.dispatchEvent(
    new MouseEvent('click', {
      bubbles: true,
      cancelable: true,
      composed: true,
      shiftKey,
    })
  );
  input.checked = checked;
  input.dispatchEvent(new Event('change', {bubbles: true}));
}
