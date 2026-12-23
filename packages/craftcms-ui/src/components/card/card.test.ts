import {beforeEach, describe, expect, it} from 'vite-plus/test';
import type CraftCard from './card.js';
import './card.js';
import {mutate} from '../../../test/mutations';

async function createCard(
  attrs: Record<string, string> = {},
  innerHTML = 'Body'
): Promise<CraftCard> {
  const element = document.createElement('craft-card') as CraftCard;
  for (const [name, value] of Object.entries(attrs)) {
    element.setAttribute(name, value);
  }
  element.innerHTML = innerHTML;
  document.body.append(element);
  await element.updateComplete;
  return element;
}

function shadow(element: CraftCard, selector: string): HTMLElement | null {
  return element.shadowRoot?.querySelector(selector) ?? null;
}

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('craft-card header/footer presence', () => {
  it('renders no header or footer chrome for a bare body', async () => {
    const element = await createCard();

    expect(shadow(element, '.card__header')).toBeNull();
    expect(shadow(element, '.card__footer')).toBeNull();
  });

  it('renders the header for slotted label/actions content', async () => {
    const element = await createCard({}, '<span slot="label">Label</span>Body');

    expect(shadow(element, '.card__header')).not.toBeNull();
  });

  it('tracks header and footer content added after first render', async () => {
    const element = await createCard();
    expect(shadow(element, '.card__footer')).toBeNull();

    const footer = document.createElement('div');
    footer.slot = 'footer';
    footer.textContent = 'Meta';
    await mutate(element, () => element.append(footer));

    expect(shadow(element, '.card__footer')).not.toBeNull();

    await mutate(element, () => footer.remove());

    expect(shadow(element, '.card__footer')).toBeNull();
  });
});

describe('craft-card slot names shared with craft-pane', () => {
  it('fills the header bar from header-content, keeping the checkbox', async () => {
    const element = await createCard(
      {selectable: ''},
      '<div slot="header-content">Custom</div>Body'
    );
    const slot = shadow(
      element,
      '.card__header slot[name="header-content"]'
    ) as HTMLSlotElement;

    expect(slot.assignedElements().map((el) => el.textContent)).toEqual([
      'Custom',
    ]);
    expect(shadow(element, '.card__select-input')).not.toBeNull();
  });

  it('still fills the header from the deprecated header slot', async () => {
    const element = await createCard({}, '<div slot="header">Old</div>Body');

    const slot = shadow(
      element,
      '.card__header slot[name="header"]'
    ) as HTMLSlotElement;

    expect(slot.assignedElements().map((el) => el.textContent)).toEqual([
      'Old',
    ]);
  });

  it('renders the footer for footer-content', async () => {
    const element = await createCard(
      {},
      'Body<div slot="footer-content">Meta</div>'
    );

    expect(shadow(element, '.card__footer')).not.toBeNull();
  });

  it('renders the label as a heading only with heading-level', async () => {
    const plain = await createCard({label: 'Entry'});
    const heading = await createCard({label: 'Entry', 'heading-level': '3'});

    expect(shadow(plain, '.card__label-text')?.tagName).toBe('SPAN');
    expect(shadow(heading, '.card__label-text')?.tagName).toBe('H3');
    expect(shadow(heading, '.card__label-text')?.textContent).toBe('Entry');
  });
});

describe('craft-card thumbnail', () => {
  const thumb = '<img slot="thumbnail" src="data:," alt="">Body';

  it('applies the thumbnail grid when thumbnail content is slotted', async () => {
    const element = await createCard({'thumb-alignment': 'end'}, thumb);

    expect(shadow(element, '.card--has-thumbnail')).not.toBeNull();
    expect(shadow(element, '.card-body--thumb-end')).not.toBeNull();
  });

  /**
   * A Matrix block's card holds a whole nested form, and a relation field in it
   * renders cards and chips of its own — each carrying `[slot="thumbnail"]`.
   * Those belong to the nested element, not to the block.
   */
  it('ignores a thumbnail slotted into a nested card', async () => {
    const element = await createCard(
      {},
      `<div class="fields"><craft-card>${thumb}</craft-card></div>`
    );

    expect(shadow(element, '.card--has-thumbnail')).toBeNull();
    expect(shadow(element, '.card-body__thumb')!.hidden).toBe(true);
  });

  it('ignores a header slotted into a nested card', async () => {
    const element = await createCard(
      {},
      '<div><craft-card><span slot="label">Nested</span>Body</craft-card></div>'
    );

    expect(shadow(element, '.card__header')).toBeNull();
  });

  it('suppresses the thumbnail region when show-thumb is false', async () => {
    const element = await createCard({}, thumb);
    expect(shadow(element, '.card--has-thumbnail')).not.toBeNull();

    element.showThumb = false;
    await element.updateComplete;

    expect(shadow(element, '.card--has-thumbnail')).toBeNull();
    expect(shadow(element, '.card-body__thumb')!.hidden).toBe(true);
  });
});

describe('craft-card subtitle', () => {
  it('brings in the header on its own', async () => {
    const element = await createCard(
      {},
      '<span slot="subtitle">Dec 10, 2026</span>Body'
    );

    expect(shadow(element, '.frame__header')).not.toBeNull();
  });

  it("sits outside a collapsible card's toggle", async () => {
    const element = await createCard(
      {label: '5.12.6', collapsible: ''},
      '<span slot="subtitle">Dec 10, 2026</span>Body'
    );
    const slot = shadow(element, 'slot[name="subtitle"]') as HTMLSlotElement;

    expect(slot.assignedElements()[0]?.textContent).toBe('Dec 10, 2026');
    expect(slot.closest('.card__toggle')).toBeNull();
  });
});

describe('craft-card collapsible', () => {
  const toggle = (element: CraftCard) =>
    shadow(element, '.card__toggle') as HTMLButtonElement | null;

  it('wraps the label in a toggle only when collapsible', async () => {
    const plain = await createCard({label: 'Changes'});
    expect(toggle(plain)).toBeNull();

    const element = await createCard({label: 'Changes', collapsible: ''});
    expect(toggle(element)?.textContent).toContain('Changes');
    expect(toggle(element)?.getAttribute('aria-controls')).toBe('body');
    expect(shadow(element, '#body')).not.toBeNull();
  });

  it('collapses and expands from the toggle, firing craft-hide and craft-show', async () => {
    const element = await createCard({label: 'Changes', collapsible: ''});
    const events: string[] = [];
    element.addEventListener('craft-hide', () => events.push('hide'));
    element.addEventListener('craft-show', () => events.push('show'));

    toggle(element)!.click();
    await element.updateComplete;
    expect(element.collapsed).toBe(true);
    expect(element.hasAttribute('collapsed')).toBe(true);
    expect(toggle(element)!.getAttribute('aria-expanded')).toBe('false');

    toggle(element)!.click();
    await element.updateComplete;
    expect(element.collapsed).toBe(false);
    expect(toggle(element)!.getAttribute('aria-expanded')).toBe('true');
    expect(events).toEqual(['hide', 'show']);
  });

  it('starts collapsed when told to', async () => {
    const element = await createCard({
      label: 'Changes',
      collapsible: '',
      collapsed: '',
    });

    expect(toggle(element)!.getAttribute('aria-expanded')).toBe('false');
  });

  it('puts the toggle inside the heading with heading-level', async () => {
    const element = await createCard({
      label: 'Changes',
      collapsible: '',
      'heading-level': '3',
    });

    expect(toggle(element)?.parentElement?.tagName).toBe('H3');
  });

  it('toggles a slotted label too', async () => {
    const element = await createCard(
      {collapsible: ''},
      '<span slot="label">3 changes</span>Body'
    );
    const slot =
      toggle(element)?.querySelector<HTMLSlotElement>('slot[name="label"]');

    expect(slot?.assignedElements()[0]?.textContent).toBe('3 changes');
  });

  it('focuses its toggle', async () => {
    const element = await createCard({label: 'Changes', collapsible: ''});
    element.focus();

    expect(element.shadowRoot!.activeElement).toBe(toggle(element));
  });
});
