/// <reference types="vite-plus/test/browser/providers/playwright" />
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {cdp} from 'vite-plus/test/browser';
import type CraftButton from './button.js';
import './button.js';
import {contrast, loadTokens} from '../../../test/contrast';

interface FrameTree {
  frame: {id: string};
  childFrames?: FrameTree[];
}

interface AXNode {
  ignored: boolean;
  role?: {value: string};
  name?: {value: unknown};
}

beforeEach(() => {
  document.body.innerHTML = '';
});

function isFlagged(button: CraftButton): boolean {
  return !!button.shadowRoot?.querySelector('.a11y-error');
}

/** The name the button last computed for itself, which it keeps internal. */
function computedName(button: CraftButton): string {
  return (button as unknown as {_accessibleName: string})._accessibleName;
}

describe('accessible name checks', () => {
  beforeEach(() => {
    vi.useFakeTimers({toFake: ['requestIdleCallback', 'cancelIdleCallback']});
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  /**
   * Mounts a button inside a container that starts hidden the way `craft-tabs`
   * hides a panel that isn't selected -- `display: none` and `visibility:
   * hidden` together. The inherited `visibility` is what empties the button's
   * name; `display: none` on an ancestor alone doesn't.
   */
  async function mountHidden(label: string | null): Promise<{
    button: CraftButton;
    container: HTMLElement;
  }> {
    const container = document.createElement('div');
    container.style.cssText = 'display: none; visibility: hidden;';

    const button = document.createElement('craft-button') as CraftButton;
    button.setAttribute('icon', 'image-landscape');

    if (label !== null) {
      button.textContent = label;
    }

    container.append(button);
    document.body.append(container);
    await button.updateComplete;

    await vi.runAllTimersAsync();
    await button.updateComplete;
    expect(computedName(button)).toBe('');

    return {button, container};
  }

  async function reveal(
    button: CraftButton,
    container: HTMLElement
  ): Promise<void> {
    await new Promise<void>((resolve) => {
      const observer = new ResizeObserver(() => {
        observer.disconnect();
        resolve();
      });
      observer.observe(button);
      container.style.cssText = '';
    });
    await button.updateComplete;
  }

  it('does not flag a labeled button that was hidden when it first rendered', async () => {
    const {button, container} = await mountHidden('Cropping Rectangle');

    expect(isFlagged(button)).toBe(false);

    await reveal(button, container);

    expect(computedName(button)).toBe('Cropping Rectangle');
    expect(isFlagged(button)).toBe(false);
  });

  it('still flags an unnamed button once it is shown', async () => {
    const {button, container} = await mountHidden(null);

    // Not judged while hidden: an empty name there says nothing either way.
    expect(isFlagged(button)).toBe(false);

    await reveal(button, container);

    expect(isFlagged(button)).toBe(true);
  });

  it('flags an unnamed button that is visible from the start', async () => {
    const button = document.createElement('craft-button') as CraftButton;
    button.setAttribute('icon', 'image-landscape');
    document.body.append(button);
    await button.updateComplete;
    await vi.runAllTimersAsync();
    await button.updateComplete;

    expect(isFlagged(button)).toBe(true);
  });

  it.each([
    [
      'aria-labelledby',
      (button: CraftButton) => {
        const label = document.createElement('span');
        label.id = 'late-label';
        label.textContent = 'Search';
        document.body.append(label);
        button.setAttribute('aria-labelledby', label.id);
      },
    ],
    [
      'aria-label',
      (button: CraftButton) => button.setAttribute('aria-label', 'Search'),
    ],
  ])(
    'clears the flag once %s names the button after it first renders',
    async (_attribute, name) => {
      const button = document.createElement('craft-button') as CraftButton;
      button.setAttribute('icon', 'image-landscape');
      document.body.append(button);
      await button.updateComplete;
      await vi.runAllTimersAsync();
      await button.updateComplete;
      expect(isFlagged(button)).toBe(true);

      name(button);
      await button.updateComplete;
      await vi.runAllTimersAsync();
      await button.updateComplete;

      expect(isFlagged(button)).toBe(false);
      expect(computedName(button)).toBe('Search');
    }
  );
});

describe('in a flex row', () => {
  it('keeps its padding beside text that could take its space', async () => {
    const row = document.createElement('div');
    row.style.cssText = [
      'display: flex',
      'width: 200px',
      'font: 16px/normal sans-serif',
      '--c-size-control-md: 34px',
      '--c-form-control-spacing-inline: 12px',
    ].join(';');
    const description = document.createElement('p');
    description.textContent =
      'Use an authenticator app to verify your identity, then come back here.';
    const button = document.createElement('craft-button') as CraftButton;
    button.style.boxSizing = 'border-box';
    button.textContent = 'Set up';
    row.append(description, button);
    document.body.append(row);
    await button.updateComplete;

    const range = document.createRange();
    range.selectNodeContents(button);
    const label = range.getBoundingClientRect();
    const box = button.getBoundingClientRect();

    // 12px of padding inside a 1px border
    expect(label.left - box.left).toBeCloseTo(13, 0);
    expect(box.right - label.right).toBeCloseTo(13, 0);
  });
});

describe('flush', () => {
  /**
   * A button at the top-left corner of a container, with the tokens and
   * border-box sizing the CP normally supplies.
   */
  async function mountFlush(
    attrs: Record<string, string>,
    label: string | null = 'Edit'
  ): Promise<{button: CraftButton; container: HTMLElement}> {
    const container = document.createElement('div');
    container.style.cssText = [
      'position: absolute',
      // Out of a line box, whose baseline would nudge the button down.
      'display: flex',
      'align-items: flex-start',
      'inset-block-start: 100px',
      'inset-inline-start: 100px',
      'font: 16px/normal sans-serif',
      '--c-size-control-md: 34px',
      '--c-size-control-sm: 24px',
      '--c-form-control-spacing-inline: 12px',
      '--c-spacing-sm: 6px',
    ].join(';');

    const button = document.createElement('craft-button') as CraftButton;
    button.style.boxSizing = 'border-box';
    button.setAttribute('variant', 'plain');
    button.setAttribute('aria-label', 'Edit');
    for (const [name, value] of Object.entries(attrs)) {
      button.setAttribute(name, value);
    }
    if (label !== null) {
      button.textContent = label;
    }

    container.append(button);
    document.body.append(container);
    await button.updateComplete;

    return {button, container};
  }

  function textRect(element: Element): DOMRect {
    const range = document.createRange();
    range.selectNodeContents(element);
    return range.getBoundingClientRect();
  }

  function iconRect(button: CraftButton): DOMRect {
    return button
      .shadowRoot!.querySelector('craft-icon')!
      .getBoundingClientRect();
  }

  it('pulls the label out to the container edges on the inline axis', async () => {
    const {button, container} = await mountFlush({flush: ''});
    const box = container.getBoundingClientRect();
    const label = textRect(button);

    expect(label.left).toBeCloseTo(box.left, 0);
    expect(label.right).toBeCloseTo(box.right, 0);
  });

  it('lines the label up with the text beside it on the block axis', async () => {
    const {button, container} = await mountFlush({flush: ''});
    // Measured against text, not the container: a range rect is the font's
    // text box, which only matches the container's `1lh` in a gapless font.
    const reference = document.createElement('span');
    reference.textContent = 'Edit';
    container.prepend(reference);

    const label = textRect(button);
    const text = textRect(reference);

    expect(label.top).toBeCloseTo(text.top, 0);
    expect(label.bottom).toBeCloseTo(text.bottom, 0);
  });

  it('only pulls in the sides it names', async () => {
    const {button} = await mountFlush({flush: 'inline-end block-start'});
    const style = getComputedStyle(button);

    expect(style.marginInlineStart).toBe('0px');
    expect(style.marginInlineEnd).toBe('-13px');
    expect(parseFloat(style.marginBlockStart)).toBeLessThan(0);
    expect(style.marginBlockEnd).toBe('0px');
  });

  it('takes both sides of an axis from its name', async () => {
    const {button} = await mountFlush({flush: 'inline'});
    const style = getComputedStyle(button);

    expect(style.marginInlineStart).toBe('-13px');
    expect(style.marginInlineEnd).toBe('-13px');
    expect(style.marginBlockStart).toBe('0px');
  });

  it('pulls a danger-plain button out too', async () => {
    const {button} = await mountFlush({
      flush: 'inline-end',
      variant: 'danger-plain',
    });

    expect(getComputedStyle(button).marginInlineEnd).toBe('-13px');
  });

  it('follows the padding of a smaller button', async () => {
    const {button} = await mountFlush({flush: 'inline-start', size: 'small'});

    expect(getComputedStyle(button).marginInlineStart).toBe('-7px');
  });

  it('lines an icon-only button’s icon up instead', async () => {
    const {button, container} = await mountFlush(
      {flush: '', icon: 'pen'},
      null
    );
    const box = container.getBoundingClientRect();
    const icon = iconRect(button);

    expect(icon.left).toBeCloseTo(box.left, 0);
    expect(icon.top).toBeCloseTo(box.top, 0);
  });

  it('leaves a button without it where it is', async () => {
    const {button} = await mountFlush({});
    const style = getComputedStyle(button);

    expect(style.marginInlineStart).toBe('0px');
    expect(style.marginBlockStart).toBe('0px');
  });
});

describe('icon spacing', () => {
  async function mountLabeled(
    attrs: Record<string, string>,
    dir: 'ltr' | 'rtl' = 'ltr'
  ): Promise<{icon: DOMRect; label: DOMRect}> {
    const container = document.createElement('div');
    container.dir = dir;
    container.style.cssText = '--c-spacing-sm: 6px; font: 16px sans-serif';

    const button = document.createElement('craft-button') as CraftButton;
    for (const [name, value] of Object.entries(attrs)) {
      button.setAttribute(name, value);
    }
    button.textContent = 'Edit';
    container.append(button);
    document.body.append(container);
    await button.updateComplete;

    const range = document.createRange();
    range.selectNodeContents(button);

    return {
      icon: button
        .shadowRoot!.querySelector('craft-icon')!
        .getBoundingClientRect(),
      label: range.getBoundingClientRect(),
    };
  }

  it('leaves a gap after a prefix icon', async () => {
    const {icon, label} = await mountLabeled({icon: 'pen'});

    expect(label.left - icon.right).toBeCloseTo(6, 0);
  });

  it('leaves a gap before a suffix icon', async () => {
    const {icon, label} = await mountLabeled({
      icon: 'pen',
      'icon-position': 'suffix',
    });

    expect(icon.left - label.right).toBeCloseTo(6, 0);
  });

  it('keeps the gap between them right to left', async () => {
    const {icon, label} = await mountLabeled({icon: 'pen'}, 'rtl');

    expect(icon.left - label.right).toBeCloseTo(6, 0);
  });
});

describe('[inherit]', () => {
  async function mountOnColoredSurface(
    attributes: string
  ): Promise<CraftButton> {
    const surface = document.createElement('div');
    // Text color and palette deliberately disagree, so the two paths differ.
    surface.style.color = 'rgb(255, 0, 0)';
    surface.style.setProperty('--c-color-neutral-on-quiet', 'rgb(0, 0, 255)');
    surface.innerHTML = `<craft-button variant="plain" icon="chevron-down" aria-label="Actions" ${attributes}></craft-button>`;

    document.body.append(surface);

    const button = surface.querySelector('craft-button') as CraftButton;
    await button.updateComplete;

    return button;
  }

  it('takes the surrounding text color', async () => {
    const button = await mountOnColoredSurface('inherit');

    expect(getComputedStyle(button).color).toBe('rgb(255, 0, 0)');
  });

  it('keeps it while hovered', async () => {
    const button = await mountOnColoredSurface('inherit');

    button.dispatchEvent(new MouseEvent('mouseover', {bubbles: true}));
    await button.updateComplete;

    expect(getComputedStyle(button).color).toBe('rgb(255, 0, 0)');
  });

  it('uses the variant’s own palette color without it', async () => {
    const button = await mountOnColoredSurface('');

    expect(getComputedStyle(button).color).toBe('rgb(0, 0, 255)');
  });
});

describe('plain', () => {
  async function mountPlain(attributes = ''): Promise<CraftButton> {
    document.body.innerHTML = `<craft-button variant="plain" icon="code" aria-label="Dev Mode" style="--c-color-neutral-on-quiet: rgb(200, 100, 0)" ${attributes}></craft-button>`;
    const button = document.querySelector('craft-button') as CraftButton;
    await button.updateComplete;
    return button;
  }

  function tint(alpha: number): string {
    return `color(srgb 0.784314 0.392157 0 / ${alpha})`;
  }

  it('has no fill at rest', async () => {
    const button = await mountPlain();

    expect(getComputedStyle(button).backgroundColor).toBe('rgba(0, 0, 0, 0)');
  });

  it('is tinted with its own color while pressed, keeping its color, with no border', async () => {
    const button = await mountPlain();
    button.active = true;
    await button.updateComplete;
    const style = getComputedStyle(button);

    expect(style.backgroundColor).toBe(tint(0.12));
    expect(style.color).toBe('rgb(200, 100, 0)');
    expect(style.borderTopColor).toBe('rgba(0, 0, 0, 0)');
  });

  it('stays tinted while pressed under the pointer', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const button = await mountPlain();
    await userEvent.hover(button);
    button.active = true;
    await button.updateComplete;

    expect(getComputedStyle(button).backgroundColor).toBe(tint(0.12));
    await userEvent.unhover(button);
  });

  it('is tinted as much while its popover is open', async () => {
    const button = await mountPlain('slot="invoker" aria-expanded="true"');

    expect(getComputedStyle(button).backgroundColor).toBe(tint(0.12));
  });

  it('isn’t tinted while expanded by something other than a popover', async () => {
    const button = await mountPlain('aria-expanded="true"');

    expect(getComputedStyle(button).backgroundColor).toBe('rgba(0, 0, 0, 0)');
  });

  it('keeps the surrounding text color while pressed, with inherit', async () => {
    document.body.innerHTML = `<div style="color: rgb(0, 128, 0)"><craft-button variant="plain" icon="code" aria-label="Actions" inherit></craft-button></div>`;
    const button = document.querySelector('craft-button') as CraftButton;
    button.active = true;
    await button.updateComplete;

    expect(getComputedStyle(button).color).toBe('rgb(0, 128, 0)');
  });

  it('keeps the loud fill while selected, as in a button group', async () => {
    document.body.innerHTML = `<craft-button variant="plain" icon="code" aria-label="Dev Mode" style="--c-color-neutral-fill-loud: rgb(10, 20, 30)" aria-pressed="true" active></craft-button>`;
    const button = document.querySelector('craft-button') as CraftButton;
    await button.updateComplete;

    expect(getComputedStyle(button).backgroundColor).toBe('rgb(10, 20, 30)');
  });
});

describe('link', () => {
  async function mountLink(decoration = ''): Promise<CraftButton> {
    document.body.innerHTML = `<div class="frame" style="display: flex; align-items: flex-start; font: 16px/normal sans-serif; --c-size-control-sm: 24px; --c-form-control-spacing-inline: 12px; --c-text-link: rgb(200, 100, 0); ${decoration}"><craft-button variant="link" size="small" style="box-sizing: border-box">Mark as read</craft-button></div>`;
    const button = document.querySelector('craft-button') as CraftButton;
    await button.updateComplete;
    return button;
  }

  function tint(alpha: number): string {
    return `color(srgb 0.784314 0.392157 0 / ${alpha})`;
  }

  it('takes the link color, with no fill or underline at rest', async () => {
    const style = getComputedStyle(await mountLink());

    expect(style.color).toBe('rgb(200, 100, 0)');
    expect(style.backgroundColor).toBe('rgba(0, 0, 0, 0)');
    expect(style.textDecorationLine).toBe('none');
  });

  it('is underlined when the link decoration asks for it', async () => {
    const button = await mountLink('--c-link-decoration: underline');

    expect(getComputedStyle(button).textDecorationLine).toBe('underline');
  });

  it('keeps the link color while pressed, behind a tint of it', async () => {
    const button = await mountLink();
    button.active = true;
    await button.updateComplete;
    const style = getComputedStyle(button);

    expect(style.backgroundColor).toBe(tint(0.12));
    expect(style.color).toBe('rgb(200, 100, 0)');
  });

  it('keeps the link color and its tint while pressed under the pointer', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const button = await mountLink();
    await userEvent.hover(button);
    button.active = true;
    await button.updateComplete;
    const style = getComputedStyle(button);

    expect(style.backgroundColor).toBe(tint(0.12));
    expect(style.color).toBe('rgb(200, 100, 0)');
    await userEvent.unhover(button);
  });

  it('keeps the link color while hovered, behind a lighter tint of it', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const button = await mountLink();
    await userEvent.hover(button);
    const style = getComputedStyle(button);

    expect(style.backgroundColor).toBe(tint(0.05));
    expect(style.color).toBe('rgb(200, 100, 0)');
    await userEvent.unhover(button);
  });

  it('is flush, so its text starts where its container’s does', async () => {
    const button = await mountLink();
    const frame = document.querySelector('.frame')!;
    const text = document.createRange();
    text.selectNodeContents(button);

    expect(text.getBoundingClientRect().left).toBeCloseTo(
      frame.getBoundingClientRect().left,
      1
    );
  });
});

describe('outline and dashed borders', () => {
  async function mount(variant: string): Promise<CraftButton> {
    document.body.innerHTML = `
      <div style="--c-form-control-border-color: rgb(0, 128, 0)">
        <craft-button variant="${variant}">Add</craft-button>
      </div>`;
    const button = document.querySelector('craft-button') as CraftButton;
    await button.updateComplete;

    return button;
  }

  it.each(['outline', 'dashed'])(
    'gives a %s button the form control border color',
    async (variant) => {
      const button = await mount(variant);

      expect(getComputedStyle(button).borderTopColor).toBe('rgb(0, 128, 0)');
    }
  );

  it.each(['outline primary', 'dashed danger'])(
    'leaves a %s button its own border color',
    async (variant) => {
      const button = await mount(variant);

      expect(getComputedStyle(button).borderTopColor).not.toBe(
        'rgb(0, 128, 0)'
      );
    }
  );
});

// A transparent button's text sits on the page, not on its color's fill, and
// white's and black's fills are never the page's color (they swap with it).
describe.each(['light', 'dark'])('white and black on a %s page', (theme) => {
  it.each(
    ['outline', 'dashed', 'plain'].flatMap((variant) =>
      ['white', 'black'].map((color) => [variant, color])
    )
  )(
    'keeps the text of a %s button in %s readable against the page',
    async (variant, color) => {
      await import('../../styles/cp.css');
      await loadTokens();
      document.body.innerHTML = `
        <div data-theme="${theme}" style="background-color: var(--c-surface-default)">
          <craft-button variant="${variant}" data-color="${color}">Add</craft-button>
        </div>`;
      const button = document.querySelector('craft-button') as CraftButton;
      await button.updateComplete;

      expect(
        contrast(
          getComputedStyle(button).color,
          getComputedStyle(button.parentElement!).backgroundColor
        )
      ).toBeGreaterThanOrEqual(4.5);
    }
  );
});

describe('themed subtrees', () => {
  async function loadTokens(): Promise<void> {
    await import('../../styles/shared/color-palette.css');
    await import('../../styles/shared/colorable.css');
    await import('../../styles/shared/variables.css');
  }

  function resolved(element: Element, token: string): string {
    return getComputedStyle(element).getPropertyValue(token).trim();
  }

  it('re-resolves the generic color tokens against the subtree’s palette', async () => {
    await loadTokens();

    const dark = document.createElement('div');
    dark.setAttribute('data-theme', 'dark');
    document.body.append(dark);

    const neutral = resolved(dark, '--c-color-neutral-fill-quiet');

    expect(neutral).not.toBe('');
    expect(resolved(dark, '--c-color-fill-quiet')).toBe(neutral);
    expect(resolved(dark, '--c-color-on-quiet')).toBe(
      resolved(dark, '--c-color-neutral-on-quiet')
    );
  });

  it('leaves the root palette alone', async () => {
    await loadTokens();

    const root = document.documentElement;

    expect(resolved(root, '--c-color-fill-quiet')).toBe(
      resolved(root, '--c-color-neutral-fill-quiet')
    );
  });
});

describe('[size=xsmall]', () => {
  async function mountExtraSmall(variant: string): Promise<CraftButton> {
    await import('../../styles/shared/color-palette.css');
    await import('../../styles/shared/colorable.css');
    await import('../../styles/shared/variables.css');
    await import('../../styles/shared/tokens.css');

    const holder = document.createElement('div');
    holder.style.padding = '40px';
    holder.innerHTML = `<craft-button variant="${variant}" size="xsmall" icon="chevron-down" aria-label="Actions"></craft-button>`;
    document.body.append(holder);

    const button = holder.querySelector('craft-button') as CraftButton;
    await button.updateComplete;

    return button;
  }

  it('draws smaller than the minimum target size', async () => {
    const button = await mountExtraSmall('plain');
    const {height} = button.getBoundingClientRect();

    expect(height).toBeGreaterThan(0);
    expect(height).toBeLessThan(24);
  });

  it('still answers a click across the full target area', async () => {
    // Plain switches the sizer off, so this is the variant that would lose its
    // hit area rather than the one that keeps it by default.
    const button = await mountExtraSmall('plain');
    const rect = button.getBoundingClientRect();
    const middle = rect.left + rect.width / 2;

    // Just outside the visible box, inside the 24px target.
    const above = document.elementFromPoint(middle, rect.top - 3);
    const below = document.elementFromPoint(middle, rect.bottom + 3);

    expect(above).toBe(button);
    expect(below).toBe(button);
  });

  it('keeps an icon a whole number of pixels inside its borders, so 1x screens draw it centered', async () => {
    // Set as a property, as frameworks such as Vue do, which leaves no `icon`
    // attribute. At the control panel's text size, 0.8em put it 2.52px in.
    const holder = document.createElement('div');
    holder.style.fontSize = '14px';
    const button = document.createElement('craft-button') as CraftButton;
    button.setAttribute('variant', 'outline');
    button.setAttribute('size', 'xsmall');
    button.setAttribute('aria-label', 'Copy');
    button.icon = 'arrow-down';
    holder.append(button);
    document.body.append(holder);
    await import('../../styles/shared/tokens.css');
    await button.updateComplete;

    const box = button.getBoundingClientRect();
    const border = parseFloat(getComputedStyle(button).borderTopWidth);
    const icon = button
      .shadowRoot!.querySelector('craft-icon')!
      .getBoundingClientRect();
    const above = icon.top - box.top - border;
    const below = box.bottom - border - icon.bottom;

    expect(above).toBe(below);
    expect(Number.isInteger(above)).toBe(true);
  });
});

describe('[disabled]', () => {
  async function mountPair(variant: string): Promise<{
    enabled: CraftButton;
    disabled: CraftButton;
  }> {
    await import('../../styles/shared/color-palette.css');
    await import('../../styles/shared/colorable.css');
    await import('../../styles/shared/variables.css');
    await import('../../styles/shared/tokens.css');

    const holder = document.createElement('div');
    holder.innerHTML = `
      <craft-button variant="${variant}">On</craft-button>
      <craft-button variant="${variant}" disabled>Off</craft-button>`;
    document.body.append(holder);

    const [enabled, disabled] = [
      ...holder.querySelectorAll<CraftButton>('craft-button'),
    ];
    await enabled!.updateComplete;
    await disabled!.updateComplete;

    return {enabled: enabled!, disabled: disabled!};
  }

  it('keeps a focusable disabled button hoverable without letting clicks through', async () => {
    const button = document.createElement('craft-button') as CraftButton;
    button.setAttribute('disabled', '');
    button.setAttribute('focusable-when-disabled', '');
    button.textContent = 'Publish';
    const clicked = vi.fn();
    button.addEventListener('click', clicked);
    document.body.append(button);
    await button.updateComplete;

    button.click();

    expect(getComputedStyle(button).pointerEvents).toBe('auto');
    expect(clicked).not.toHaveBeenCalled();
  });

  it('mutes a disabled button', async () => {
    const {enabled, disabled} = await mountPair('fill');

    expect(getComputedStyle(enabled).opacity).toBe('1');
    expect(getComputedStyle(disabled).opacity).toBe('0.5');
  });

  it('keeps the variant’s own fill rather than repainting it', async () => {
    // Muting carries the state, not a flat gray fill.
    const {enabled, disabled} = await mountPair('fill');

    expect(getComputedStyle(disabled).backgroundColor).toBe(
      getComputedStyle(enabled).backgroundColor
    );
  });
});

describe('[loading]', () => {
  /**
   * The text Chromium exposes in the accessibility tree, across every frame.
   * Screen readers such as JAWS read a button's content from here, so text
   * that's missing from it is unreadable even if the button keeps its name.
   */
  async function accessibleTexts(): Promise<string[]> {
    const session = cdp();
    const {frameTree} = (await session.send('Page.getFrameTree')) as {
      frameTree: FrameTree;
    };
    const frameIds: string[] = [];
    const collect = (tree: FrameTree) => {
      frameIds.push(tree.frame.id);
      tree.childFrames?.forEach(collect);
    };
    collect(frameTree);

    const texts: string[] = [];
    for (const frameId of frameIds) {
      const {nodes} = (await session.send('Accessibility.getFullAXTree', {
        frameId,
      })) as {nodes: AXNode[]};
      for (const node of nodes) {
        if (!node.ignored && node.role?.value === 'StaticText') {
          texts.push(String(node.name?.value ?? ''));
        }
      }
    }

    return texts;
  }

  it('keeps the label in the accessibility tree while loading', async () => {
    const button = document.createElement('craft-button') as CraftButton;
    button.textContent = 'Reset password';
    document.body.append(button);
    await button.updateComplete;

    button.loading = true;
    await button.updateComplete;

    // Reading the whole tree is slow when the suite runs in parallel.
    await vi.waitFor(
      async () =>
        expect(await accessibleTexts()).toEqual(
          expect.arrayContaining(['Reset password', 'Loading'])
        ),
      {timeout: 5000}
    );
  });

  // A tall line height, as in running text, is where a spinner laid out on a
  // line of text would sink below the center.
  it.each([
    ['small', '<craft-button size="small">Save</craft-button>'],
    ['medium', '<craft-button>Save</craft-button>'],
  ])('centers the spinner in a %s button', async (_, markup) => {
    document.body.innerHTML = `<div style="line-height: 2">${markup}</div>`;
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;
    const idleWidth = button.getBoundingClientRect().width;

    button.loading = true;
    await button.updateComplete;
    const spinner = button.shadowRoot!.querySelector('craft-spinner')!;
    await spinner.updateComplete;

    const box = button.getBoundingClientRect();
    const circle = spinner
      .shadowRoot!.querySelector('.spinner')!
      .getBoundingClientRect();

    expect(circle.top + circle.height / 2).toBeCloseTo(
      box.top + box.height / 2,
      0
    );
    expect(circle.left + circle.width / 2).toBeCloseTo(
      box.left + box.width / 2,
      0
    );
    expect(box.width).toBe(idleWidth);
  });

  // The spinner sits over the button's center, where a click lands. A key
  // press afterwards, such as Escape closing a popover, makes whatever has
  // focus match :focus-visible.
  it('keeps focus and its focus ring on the button when it is clicked', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const button = document.createElement('craft-button') as CraftButton;
    button.textContent = 'Save';
    button.loading = true;
    document.body.append(button);
    await button.updateComplete;
    await button.shadowRoot!.querySelector('craft-spinner')!.updateComplete;

    await userEvent.click(button);
    await userEvent.keyboard('{Escape}');

    expect(document.activeElement).toBe(button);
    expect(button.shadowRoot!.activeElement).toBeNull();
    expect(button.matches(':focus-visible')).toBe(true);
    const {outlineStyle, outlineColor} = getComputedStyle(button);
    expect(outlineStyle).toBe('solid');
    expect(outlineColor).not.toBe('rgba(0, 0, 0, 0)');
  });
});

describe('craft-button link click area', () => {
  async function linkArea(markup: string): Promise<string> {
    document.body.innerHTML = markup;
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;

    return getComputedStyle(
      button.shadowRoot!.querySelector('.link')!,
      '::before'
    ).minWidth;
  }

  it('defaults to a 44px click area', async () => {
    expect(
      await linkArea('<craft-button href="/" size="small">Go</craft-button>')
    ).toBe('44px');
  });

  it('takes its click area from an ancestor', async () => {
    expect(
      await linkArea(
        '<div style="--_link-min-width: 28px"><craft-button href="/" size="small">Go</craft-button></div>'
      )
    ).toBe('28px');
  });

  it('keeps the smaller touch target for extra-small links', async () => {
    expect(
      await linkArea(
        '<div style="--_link-min-width: 28px; --c-size-touch-target-sm: 24px"><craft-button href="/" size="xsmall">Go</craft-button></div>'
      )
    ).toBe('24px');
  });
});

describe('craft-button link padding', () => {
  async function linkPadding(markup: string): Promise<string> {
    document.body.innerHTML = `<div style="--c-button-spacing-inline: 12px">${markup}</div>`;
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;

    return getComputedStyle(button.shadowRoot!.querySelector('.link')!)
      .paddingInlineStart;
  }

  it('pads a link with an icon and a label like one without an icon', async () => {
    const plain = await linkPadding('<craft-button href="/">Go</craft-button>');

    expect(plain).toBe('12px');
    expect(
      await linkPadding(
        '<craft-button href="/" icon="arrow-right" icon-position="suffix">Go</craft-button>'
      )
    ).toBe(plain);
  });

  it('leaves an icon-only link unpadded', async () => {
    expect(
      await linkPadding(
        '<craft-button href="/" icon="arrow-right" aria-label="Go"></craft-button>'
      )
    ).toBe('0px');
  });
});

describe('craft-button padding by size', () => {
  const SIZES = {xsmall: 0.25, small: 0.5, medium: 1, large: 2};

  it.each(
    Object.entries(SIZES).flatMap(([size, multiple]) =>
      ['', 'href="/"'].flatMap((href) =>
        [
          {vars: '--c-form-control-spacing-inline: 8px', base: 8},
          {vars: '--c-button-spacing-inline: 20px', base: 20},
        ].map(({vars, base}) => ({
          size,
          href,
          vars,
          expected: `${base * multiple}px`,
        }))
      )
    )
  )(
    'pads a $size button $href $expected with $vars',
    async ({size, href, vars, expected}) => {
      document.body.innerHTML = `<div style="${vars}"><craft-button size="${size}" ${href}>Go</craft-button></div>`;
      const button = document.querySelector('craft-button')!;
      await button.updateComplete;
      const padded = href ? button.shadowRoot!.querySelector('.link')! : button;
      const {paddingInlineStart, paddingInlineEnd} = getComputedStyle(padded);

      expect([paddingInlineStart, paddingInlineEnd]).toEqual([
        expected,
        expected,
      ]);
    }
  );
});

describe('craft-button height by size', () => {
  const TOKENS =
    '--c-size-control-xs: 16px; --c-size-control-sm: 24px; --c-size-control-md: 32px; --c-size-control-lg: 44px; font: 12px/1 sans-serif';

  async function box(size: string, vars: string, attributes = '') {
    document.body.innerHTML = `<div style="${TOKENS}; ${vars}"><craft-button size="${size}" ${attributes}>${attributes ? '' : 'Go'}</craft-button></div>`;
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;
    const {width, height} = button.getBoundingClientRect();

    return {width, height};
  }

  it.each([
    ['xsmall', 16, 32],
    ['small', 24, 48],
    ['medium', 32, 64],
    ['large', 44, 88],
  ])(
    'scales a %s button from %ipx to %ipx at twice the height',
    async (size, before, after) => {
      expect((await box(size, '')).height).toBe(before);
      expect((await box(size, '--c-button-height: 64px')).height).toBe(after);
      expect(
        await box(size, '--c-button-height: 64px', 'icon="x" aria-label="Go"')
      ).toEqual({width: after, height: after});
    }
  );

  it.each([
    ['xsmall', 16],
    ['small', 24],
    ['medium', 32],
    ['large', 44],
  ])(
    'keeps a %s icon-only button square at %ipx in a taller row',
    async (size, expected) => {
      expect(
        await box(
          size,
          '--c-form-control-height: 48px; --c-button-height: 32px',
          'icon="x" aria-label="Go"'
        )
      ).toEqual({width: expected, height: expected});
    }
  );

  it('keeps a size’s own token when the button height isn’t set', async () => {
    expect((await box('small', '--c-size-control-sm: 30px')).height).toBe(30);
  });
});

describe('in a form', () => {
  beforeEach(() => {
    vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  async function setFieldsetDisabled(
    fieldset: HTMLFieldSetElement,
    disabled: boolean,
    button: CraftButton
  ): Promise<void> {
    const changed = new Promise<void>((resolve) => {
      const observer = new MutationObserver(() => {
        observer.disconnect();
        resolve();
      });
      observer.observe(fieldset, {attributeFilter: ['disabled']});
    });
    fieldset.disabled = disabled;
    await changed;
    await button.updateComplete;
  }

  async function mountForm(markup: string): Promise<{
    form: HTMLFormElement;
    submits: SubmitEvent[];
  }> {
    document.body.innerHTML = `<form>${markup}</form>`;
    const form = document.querySelector('form')!;
    await Promise.all(
      [...form.querySelectorAll('craft-button')].map((b) => b.updateComplete)
    );
    const submits: SubmitEvent[] = [];
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      submits.push(event);
    });
    return {form, submits};
  }

  it('submits its form when a submit button is clicked', async () => {
    const {submits} = await mountForm(
      '<craft-button type="submit">Save</craft-button>'
    );

    document.querySelector('craft-button')!.click();

    expect(submits).toHaveLength(1);
  });

  it('submits when the click lands on an element in its label', async () => {
    const {submits} = await mountForm(
      '<craft-button type="submit"><span>Save</span></craft-button>'
    );

    document
      .querySelector('craft-button span')!
      .dispatchEvent(new MouseEvent('click', {bubbles: true, composed: true}));
    await vi.runAllTimersAsync();

    expect(submits).toHaveLength(1);
  });

  it.each([
    ['click()', (button: HTMLElement) => button.click()],
    [
      'a dispatched click',
      (button: HTMLElement) =>
        button.dispatchEvent(
          new MouseEvent('click', {bubbles: true, cancelable: true})
        ),
    ],
  ])('does not submit when a listener cancels %s', async (_, click) => {
    const {form, submits} = await mountForm(
      '<craft-button type="submit">Save</craft-button>'
    );
    form.addEventListener('click', (event) => event.preventDefault());

    click(document.querySelector('craft-button')!);
    await vi.runAllTimersAsync();

    expect(submits).toHaveLength(0);
  });

  it('lets a later listener cancel a click() that a listener repeats', async () => {
    const {form, submits} = await mountForm(
      '<craft-button type="submit">Save</craft-button>'
    );
    const button = document.querySelector('craft-button')!;
    button.addEventListener('click', () => button.click());
    form.addEventListener('click', (event) => event.preventDefault());

    button.click();
    await vi.runAllTimersAsync();

    expect(submits).toHaveLength(0);
  });

  it('checks the form is valid before submitting it', async () => {
    const {submits} = await mountForm(
      '<input required><craft-button type="submit">Save</craft-button>'
    );

    document.querySelector('craft-button')!.click();

    expect(submits).toHaveLength(0);
  });

  it('resets its form when a reset button is clicked', async () => {
    const {form} = await mountForm(
      '<input value="a"><craft-button type="reset">Reset</craft-button>'
    );
    const input = form.querySelector('input')!;
    input.value = 'b';

    document.querySelector('craft-button')!.click();

    expect(input.value).toBe('a');
  });

  it('leaves its form alone as a plain button', async () => {
    const {submits} = await mountForm('<craft-button>Add</craft-button>');

    document.querySelector('craft-button')!.click();

    expect(submits).toHaveLength(0);
  });

  it('does not submit while disabled, even when the pointer reaches it', async () => {
    const {submits} = await mountForm(
      '<craft-button type="submit" disabled focusable-when-disabled>Save</craft-button>'
    );

    document
      .querySelector('craft-button')!
      .dispatchEvent(new MouseEvent('click', {bubbles: true, composed: true}));
    await vi.runAllTimersAsync();

    expect(submits).toHaveLength(0);
  });

  it.each([
    ['click()', (button: HTMLElement) => button.click()],
    [
      'a dispatched click',
      (button: HTMLElement) =>
        button.dispatchEvent(new MouseEvent('click', {bubbles: true})),
    ],
  ])(
    'does not submit when a listener disables it during %s',
    async (_, click) => {
      const {form, submits} = await mountForm(
        '<craft-button type="submit">Save</craft-button>'
      );
      const button = form.querySelector('craft-button')!;
      button.addEventListener('click', () => {
        button.disabled = true;
      });

      click(button);
      await vi.runAllTimersAsync();

      expect(submits).toHaveLength(0);
    }
  );

  it('lets a click listener on its submit button cancel Enter in a field', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const {form, submits} = await mountForm(
      '<input name="a"><input name="b"><craft-button type="submit">Save</craft-button>'
    );
    const onClick = vi.fn((event: Event) => event.preventDefault());
    form.querySelector('craft-button')!.addEventListener('click', onClick);

    form.querySelector('input')!.focus();
    await userEvent.keyboard('{Enter}');
    await vi.runAllTimersAsync();

    expect(onClick).toHaveBeenCalledOnce();
    expect(submits).toHaveLength(0);
  });

  it('lets Enter in a field submit the form', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const {form, submits} = await mountForm(
      '<input name="a"><input name="b"><craft-button type="submit">Save</craft-button>'
    );

    form.querySelector('input')!.focus();
    await userEvent.keyboard('{Enter}');

    expect(submits).toHaveLength(1);
  });

  it('does not let Enter in a field submit while its submit button is disabled', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    const {form, submits} = await mountForm(
      '<input name="a"><input name="b"><craft-button type="submit" disabled>Save</craft-button>'
    );

    form.querySelector('input')!.focus();
    await userEvent.keyboard('{Enter}');
    expect(submits).toHaveLength(0);

    const button = form.querySelector('craft-button')!;
    button.disabled = false;
    await button.updateComplete;
    await userEvent.keyboard('{Enter}');
    expect(submits).toHaveLength(1);
  });

  it('submits the form its form attribute names', async () => {
    document.body.innerHTML =
      '<form id="other"><input name="a"></form><craft-button type="submit" form="other">Save</craft-button>';
    const form = document.querySelector('form')!;
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;
    const submits: SubmitEvent[] = [];
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      submits.push(event);
    });

    expect(button.form).toBe(form);
    button.click();
    expect(submits).toHaveLength(1);

    const {userEvent} = await import('vite-plus/test/browser');
    form.querySelector('input')!.focus();
    await userEvent.keyboard('{Enter}');
    expect(submits).toHaveLength(2);
  });

  it('is disabled by a disabled fieldset around it, until it is enabled', async () => {
    const {form, submits} = await mountForm(
      '<fieldset disabled><input name="a"><craft-button type="submit">Save</craft-button></fieldset>'
    );
    const fieldset = form.querySelector('fieldset')!;
    const button = form.querySelector('craft-button')!;
    await button.updateComplete;

    expect(button.tabIndex).toBe(-1);
    expect(button.getAttribute('aria-disabled')).toBe('true');
    button.click();
    expect(submits).toHaveLength(0);

    await setFieldsetDisabled(fieldset, false, button);

    expect(button.tabIndex).toBe(0);
    expect(button.hasAttribute('aria-disabled')).toBe(false);
    button.click();
    expect(submits).toHaveLength(1);
  });

  it('follows a fieldset around it in a shadow root', async () => {
    const host = document.createElement('div');
    document.body.append(host);
    host.attachShadow({mode: 'open'}).innerHTML =
      '<fieldset disabled><craft-button>Add</craft-button></fieldset>';
    const fieldset = host.shadowRoot!.querySelector('fieldset')!;
    const button = host.shadowRoot!.querySelector('craft-button')!;
    await button.updateComplete;

    expect(button.tabIndex).toBe(-1);

    await setFieldsetDisabled(fieldset, false, button);
    expect(button.tabIndex).toBe(0);

    await setFieldsetDisabled(fieldset, true, button);
    expect(button.tabIndex).toBe(-1);
    expect(button.getAttribute('aria-disabled')).toBe('true');
  });

  it('follows its fieldset being disabled or enabled just before a click', async () => {
    const {form, submits} = await mountForm(
      '<fieldset><craft-button type="submit">Save</craft-button></fieldset>'
    );
    const fieldset = form.querySelector('fieldset')!;
    const button = form.querySelector('craft-button')!;
    const onClick = vi.fn();
    button.addEventListener('click', onClick);

    fieldset.disabled = true;
    button.click();
    await vi.runAllTimersAsync();
    expect(onClick).not.toHaveBeenCalled();
    expect(submits).toHaveLength(0);

    fieldset.disabled = false;
    button.click();
    expect(onClick).toHaveBeenCalledOnce();
    expect(submits).toHaveLength(1);
  });

  it('keeps an aria-disabled its author set through being disabled and enabled', async () => {
    const {form} = await mountForm(
      '<fieldset><craft-button aria-disabled="true">Add</craft-button></fieldset>'
    );
    const fieldset = form.querySelector('fieldset')!;
    const button = form.querySelector('craft-button')!;

    button.disabled = true;
    await button.updateComplete;
    button.disabled = false;
    await button.updateComplete;
    expect(button.getAttribute('aria-disabled')).toBe('true');

    await setFieldsetDisabled(fieldset, true, button);
    await setFieldsetDisabled(fieldset, false, button);
    expect(button.getAttribute('aria-disabled')).toBe('true');
  });

  it.each([
    [
      'its submit button before a native one',
      '<form id="f"><input name="a"><input name="b"><craft-button type="submit">Save</craft-button><button type="submit">Draft</button></form>',
      'craft-button',
    ],
    [
      'a native submit button before its own',
      '<form id="f"><input name="a"><input name="b"><button type="submit">Draft</button><craft-button type="submit">Save</craft-button></form>',
      'button',
    ],
    [
      'its submit button before the form, from the form attribute',
      '<craft-button type="submit" form="f">Save</craft-button><form id="f"><input name="a"><input name="b"><button type="submit">Draft</button></form>',
      'craft-button',
    ],
    [
      'a native submit button in the form, before its own after the form',
      '<form id="f"><input name="a"><input name="b"><button type="submit">Draft</button></form><craft-button type="submit" form="f">Save</craft-button>',
      'button',
    ],
    [
      'a native submit button from the form attribute, before its own',
      '<button type="submit" form="f">Draft</button><form id="f"><input name="a"><input name="b"><craft-button type="submit">Save</craft-button></form>',
      'button',
    ],
    [
      'its submit button before a native one in a disabled fieldset',
      '<form id="f"><input name="a"><input name="b"><craft-button type="submit">Save</craft-button><fieldset disabled><button type="submit">Draft</button></fieldset></form>',
      'craft-button',
    ],
    [
      'a native submit button after the form, before its own',
      '<form id="f"><input name="a"><input name="b"></form><button type="submit" form="f">Draft</button><craft-button type="submit" form="f">Save</craft-button>',
      'button',
    ],
  ])(
    'lets Enter in a field click %s, as the first submit button',
    async (_, markup, expected) => {
      const {userEvent} = await import('vite-plus/test/browser');
      document.body.innerHTML = markup;
      const form = document.querySelector('form')!;
      const craftButton = document.querySelector('craft-button')!;
      const nativeButton = document.querySelector('button:not([aria-hidden])')!;
      await craftButton.updateComplete;
      const clicked: string[] = [];
      craftButton.addEventListener('click', () => clicked.push('craft-button'));
      nativeButton.addEventListener('click', () => clicked.push('button'));
      const submits: SubmitEvent[] = [];
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        submits.push(event);
      });

      form.querySelector('input')!.focus();
      await userEvent.keyboard('{Enter}');
      await vi.runAllTimersAsync();

      expect(clicked).toEqual([expected]);
      expect(submits).toHaveLength(1);
    }
  );

  it("stays enabled in a disabled fieldset's legend", async () => {
    const {submits} = await mountForm(
      '<fieldset disabled><legend><craft-button type="submit">Save</craft-button></legend></fieldset>'
    );

    document.querySelector('craft-button')!.click();

    expect(submits).toHaveLength(1);
  });

  it('takes its hidden submitter away with the last submit button', async () => {
    const {form} = await mountForm(
      '<craft-button type="submit">Save</craft-button><craft-button type="submit">Publish</craft-button>'
    );
    const [save, publish] = form.querySelectorAll('craft-button');
    const submitters = () => form.querySelectorAll('button').length;

    expect(submitters()).toBe(1);
    save!.remove();
    await Promise.resolve();
    expect(submitters()).toBe(1);
    publish!.type = 'button';
    await publish!.updateComplete;
    await Promise.resolve();
    expect(submitters()).toBe(0);
  });
});

describe('keyboard', () => {
  it.each(['{Enter}', ' '])('clicks on %s', async (key) => {
    const {userEvent} = await import('vite-plus/test/browser');
    document.body.innerHTML = '<craft-button>Add</craft-button>';
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;
    const onClick = vi.fn();
    button.addEventListener('click', onClick);

    await userEvent.tab();
    await userEvent.keyboard(key);

    expect(onClick).toHaveBeenCalledOnce();
  });

  it('clicks once on Enter as a link', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    document.body.innerHTML = '<craft-button href="#here">Go</craft-button>';
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;
    const onClick = vi.fn((event: Event) => event.preventDefault());
    button.addEventListener('click', onClick);

    await userEvent.tab();
    await userEvent.keyboard('{Enter}');

    expect(onClick).toHaveBeenCalledOnce();
  });

  it('is pressed while Space is held, without scrolling the page', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    document.body.innerHTML = '<craft-button>Add</craft-button>';
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;
    let scrolled = true;
    button.addEventListener('keydown', (event) => {
      scrolled = !event.defaultPrevented;
    });

    await userEvent.tab();
    await userEvent.keyboard('[Space>]');
    expect(button.active).toBe(true);
    expect(scrolled).toBe(false);

    await userEvent.keyboard('[/Space]');
    expect(button.active).toBe(false);
  });
});

describe('toggle', () => {
  it.each([
    [false, true],
    [true, false],
  ])(
    'asks for the opposite state when clicked while active is %s',
    async (active, asked) => {
      const {userEvent} = await import('vite-plus/test/browser');
      document.body.innerHTML = '<craft-button toggle>Bold</craft-button>';
      const button = document.querySelector('craft-button')!;
      button.active = active;
      await button.updateComplete;
      const requests: boolean[] = [];
      button.addEventListener('craft-toggle', (event) => {
        requests.push((event as CustomEvent<{active: boolean}>).detail.active);
      });

      await userEvent.click(button);

      expect(requests).toEqual([asked]);
      expect(button.active).toBe(active);
    }
  );
});

describe('craft-button link keyboard focus', () => {
  it('is a single tab stop on its anchor', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    document.body.innerHTML =
      '<button>Before</button><craft-button href="/">Go</craft-button><button>After</button>';
    const [before, after] = document.querySelectorAll('button');
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;

    before!.focus();
    await userEvent.tab();
    expect(button.shadowRoot!.activeElement).toBe(
      button.shadowRoot!.querySelector('a.link')
    );

    await userEvent.tab();
    expect(document.activeElement).toBe(after);
  });

  it('draws the same ring as a button around the same box', async () => {
    const {userEvent} = await import('vite-plus/test/browser');
    await import('../../styles/cp.css');
    document.body.innerHTML =
      '<craft-button variant="link">Button</craft-button> <craft-button variant="link" href="/">Link</craft-button>';
    const [button, link] = document.querySelectorAll('craft-button');
    await Promise.all([button!.updateComplete, link!.updateComplete]);
    const anchor = link!.shadowRoot!.querySelector<HTMLElement>('a.link')!;

    await userEvent.tab();
    const {outlineColor, outlineWidth} = getComputedStyle(button!);
    await userEvent.tab();
    const anchorRing = getComputedStyle(anchor);

    expect(anchorRing.outlineStyle).toBe('solid');
    expect(anchorRing.outlineColor).toBe(outlineColor);
    expect(anchorRing.outlineWidth).toBe(outlineWidth);
    expect(anchor.getBoundingClientRect().height).toBeCloseTo(
      link!.getBoundingClientRect().height -
        2 * parseFloat(getComputedStyle(link!).borderBlockStartWidth),
      0
    );
  });
});

describe('text box', () => {
  async function mount(content: string): Promise<CraftButton> {
    document.body.innerHTML = `<craft-button>${content}</craft-button>`;
    const button = document.querySelector('craft-button')!;
    await button.updateComplete;

    return button;
  }

  it('centers a text label on its capitals without changing the button’s height', async () => {
    const button = await mount('Save');
    const label = button.shadowRoot!.querySelector<HTMLElement>('.label')!;
    const style = getComputedStyle(label);
    const box = button.getBoundingClientRect();
    const rect = label.getBoundingClientRect();
    const capTop = rect.top + parseFloat(style.paddingTop);
    const capBottom = rect.bottom - parseFloat(style.paddingBottom);
    const context = document.createElement('canvas').getContext('2d')!;
    context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
    const capHeight = context.measureText('H').actualBoundingBoxAscent;

    expect(Math.abs(capBottom - capTop - capHeight)).toBeLessThan(1.5);
    expect(capTop - box.top).toBeCloseTo(box.bottom - capBottom, 0);
    expect(box.height).toBeCloseTo(
      parseFloat(getComputedStyle(button).minHeight),
      0
    );
  });

  it('still trims a text label that carries screen-reader-only text', async () => {
    const button = await mount(
      'View <span class="sr-only">Opens in a new window</span>'
    );
    const label = button.shadowRoot!.querySelector<HTMLElement>('.label')!;

    expect(getComputedStyle(label).textBoxTrim).toBe('trim-both');
  });

  it('leaves a label holding elements laid out as before', async () => {
    const button = await mount('<span>Save</span> <span>all</span>');
    const label = button.shadowRoot!.querySelector<HTMLElement>('.label')!;

    expect(getComputedStyle(label).display).toBe('contents');
  });
});

describe('small icon buttons', () => {
  it('sizes an icon the same whether it is an attribute or slotted', async () => {
    document.body.innerHTML = `
      <craft-button size="small" icon="plus"></craft-button>
      <craft-button size="small">
        <craft-icon slot="prefix" name="plus"></craft-icon>
      </craft-button>
      <craft-button size="small" icon="plus">Add</craft-button>
      <craft-button size="small">Add</craft-button>`;
    const [attribute, slotted, labeledIcon, labeled] = Array.from(
      document.querySelectorAll<CraftButton>('craft-button')
    );
    await Promise.all(
      [attribute, slotted, labeledIcon, labeled].map(
        (button) => button!.updateComplete
      )
    );

    expect(getComputedStyle(attribute!).fontSize).toBe(
      getComputedStyle(slotted!).fontSize
    );
    expect(getComputedStyle(labeledIcon!).fontSize).toBe(
      getComputedStyle(labeled!).fontSize
    );
  });
});

describe('craft-button selected state', () => {
  it.each(['outline', 'fill', 'plain'])(
    'keeps a selected %s button’s look while hovered',
    async (variant) => {
      const {userEvent} = await import('vite-plus/test/browser');
      await import('../../styles/cp.css');
      document.body.innerHTML = `<craft-button variant="${variant}" active>Selected</craft-button>`;
      const button = document.querySelector('craft-button')!;
      await button.updateComplete;
      const before = getComputedStyle(button).backgroundColor;

      await userEvent.hover(button);

      expect(button.matches(':hover')).toBe(true);
      expect(getComputedStyle(button).backgroundColor).toBe(before);
    }
  );
});

it('shows an inset shadow while pressed', async () => {
  await loadTokens();
  document.body.innerHTML = `<craft-button class="is-active">Add</craft-button>`;
  const button = document.querySelector('craft-button') as CraftButton;
  await button.updateComplete;

  expect(getComputedStyle(button).boxShadow).toContain('inset');
});

it('draws plain buttons’ focus rings just inside their edges, and others’ outside them', async () => {
  await loadTokens();
  const variants = ['plain', 'danger-plain', 'outline', 'primary'];
  document.body.innerHTML = variants
    .map((variant) => `<craft-button variant="${variant}">Label</craft-button>`)
    .join('');
  const buttons = [...document.querySelectorAll<CraftButton>('craft-button')];
  await Promise.all(buttons.map((button) => button.updateComplete));

  const offsets = buttons.map((button) => {
    button.focus({focusVisible: true});

    return getComputedStyle(button).outlineOffset;
  });

  expect(offsets).toEqual(['-2px', '-2px', '2px', '2px']);
});
