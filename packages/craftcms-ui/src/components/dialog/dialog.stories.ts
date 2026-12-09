import type {
  Args,
  Meta,
  StoryContext,
  StoryObj,
} from '@storybook/web-components-vite';
import type CraftDialog from './dialog.js';
import {expect, fn} from 'storybook/test';
import {html, type TemplateResult} from 'lit';
import {renderWithContent} from '../../../.storybook/render.js';
import './dialog.js';
import '../button/button.js';

type DialogArgs = Partial<CraftDialog> & Record<`${string}-event`, unknown>;

const body = html`This is some text within a dialog.`;

const footerClose = html`
  <craft-button slot="footer" data-dialog="close">Close</craft-button>
`;

/** Renders the dialog after a button that opens it. */
function withOpener(
  args: Args,
  context: StoryContext,
  content: TemplateResult
) {
  return html`
    <craft-button
      @click=${(event: Event) => {
        const dialog = (
          event.currentTarget as HTMLElement
        ).parentElement!.querySelector('craft-dialog') as CraftDialog;
        dialog.open = true;
      }}
    >
      Open dialog
    </craft-button>
    ${renderWithContent(args, context, content)}
  `;
}

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `dialog.ts` surfaces it here without touching this file.
 */
const meta: Meta<DialogArgs> = {
  title: 'Components/Dialog',
  component: 'craft-dialog',
  args: {
    label: 'Dialog',
    // Log the lifecycle events in the Actions panel.
    'craft-show-event': fn(),
    'craft-before-hide-event': fn(),
    'craft-hide-event': fn(),
    'craft-after-show-event': fn(),
    'craft-after-hide-event': fn(),
  },
  argTypes: {
    // `#dispatch(name)` builds its events from a variable, so the analyzer
    // records the parameter itself as an event.
    'name-event': {table: {disable: true}},
  },
  render: (args, context) =>
    withOpener(args, context, html`${body}${footerClose}`),
  parameters: {
    layout: 'centered',
  },
};

export default meta;
type Story = StoryObj<DialogArgs>;

export const Default: Story = {};

/**
 * The content draws its own title, so `no-header` drops the header row, close
 * button included. The `label` still names the dialog, and dismissal comes
 * from the footer.
 */
export const NoHeader: Story = {
  args: {label: 'Dialog with its own title', noHeader: true},
  render: (args, context) =>
    withOpener(
      args,
      context,
      html`
        <h2>Dialog with its own title</h2>
        ${body}${footerClose}
      `
    ),
  async play({canvasElement}) {
    const dialog = canvasElement.querySelector('craft-dialog') as CraftDialog;
    await dialog.updateComplete;

    // Also proves the manifest-derived args actually reach the component.
    await expect(dialog.noHeader).toBe(true);

    const root = dialog.shadowRoot!;
    await expect(root.querySelector('.header')).toBeNull();
    const labelledBy = root
      .querySelector('dialog')!
      .getAttribute('aria-labelledby');
    await expect(
      root.getElementById(labelledBy ?? '')?.textContent?.trim()
    ).toBe('Dialog with its own title');
  },
};

/** No footer slotted — the footer row collapses rather than leaving a gap. */
export const NoFooter: Story = {
  render: (args, context) => withOpener(args, context, body),
};

/**
 * Opened with `show()` rather than `showModal()`, so the dialog stays out of the
 * top layer and content that appends itself to `<body>` — most legacy CP menus —
 * still paints above it. The backdrop, Escape and focus containment are the
 * component's own here.
 */
export const NonModal: Story = {
  args: {nonModal: true},
  async play({canvasElement}) {
    const dialog = canvasElement.querySelector('craft-dialog') as CraftDialog;
    await dialog.updateComplete;

    await expect(
      dialog.shadowRoot!.querySelector('dialog')!.matches(':modal')
    ).toBe(false);
  },
};

/**
 * Fills the viewport, so the body row can hand a definite height down to
 * whatever it slots — a canvas, say, that measures its container to decide how
 * big to draw.
 */
export const Fullscreen: Story = {
  args: {fullscreen: true, open: true},
  async play({canvasElement}) {
    const dialog = canvasElement.querySelector('craft-dialog') as CraftDialog;
    await dialog.updateComplete;

    const surface = dialog.shadowRoot!.querySelector('.surface')!;
    const {width, height} = surface.getBoundingClientRect();

    // The height matters: `max-block-size` alone would leave it as short as
    // its content.
    await expect(Math.round(width)).toBe(window.innerWidth);
    await expect(Math.round(height)).toBe(window.innerHeight);
  },
};

/** Long content scrolls inside the body rather than growing the surface. */
export const Scrolling: Story = {
  render: (args, context) =>
    withOpener(
      args,
      context,
      html`
        ${Array.from(
          {length: 40},
          (_, i) => `Line ${i + 1} of a dialog body that has to scroll. `
        ).join('')}
        ${footerClose}
      `
    ),
};

export const ClosesOnOutsideClick: Story = {
  args: {closeOnOutsideClick: true},
};

/**
 * A dialog can carry its own theme. `[data-theme]` re-resolves the semantic
 * tokens against the palette it names, so everything slotted in follows —
 * including each component's shadow root, since custom properties inherit past
 * the boundary.
 */
export const Themed: Story = {
  args: {label: 'Dark dialog', open: true},
  render: (args, context) =>
    renderWithContent(
      {...args, 'data-theme-attr': 'dark'},
      context,
      html`${body}${footerClose}`
    ),
  async play({canvasElement}) {
    const dialog = canvasElement.querySelector('craft-dialog') as CraftDialog;
    await dialog.updateComplete;

    const inside = getComputedStyle(dialog);
    const outside = getComputedStyle(canvasElement);

    // The semantic tokens re-resolve too: `var()` is substituted where it's
    // declared.
    await expect(inside.getPropertyValue('--color-base-50').trim()).not.toBe(
      outside.getPropertyValue('--color-base-50').trim()
    );
    await expect(inside.getPropertyValue('--c-surface-raised').trim()).not.toBe(
      outside.getPropertyValue('--c-surface-raised').trim()
    );
    await expect(
      inside.getPropertyValue('--c-color-neutral-fill-quiet').trim()
    ).not.toBe(outside.getPropertyValue('--c-color-neutral-fill-quiet').trim());
  },
};
