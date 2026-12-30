import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {render as renderStory} from '@storybook/web-components/entry-preview';
import {html} from 'lit';

import './truncate.js';
import type CraftTruncate from './truncate.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `truncate.ts` surfaces it here without touching this file.
 */
type TruncateArgs = Partial<CraftTruncate> & Record<`${string}-slot`, string>;

const LONG_TEXT =
  'This is a fairly long piece of text that will be truncated when it does not fit';

/**
 * The component truncates against its container, so every story needs one with
 * a width. The box is story scaffolding, not part of the component.
 */
const inABox = (content: unknown, width = '200px') => html`
  <div
    style="width: ${width}; border: 1px dashed var(--c-color-border-quiet, #ccc)"
  >
    ${content}
  </div>
`;

const meta = {
  title: 'Components/Truncate',
  component: 'craft-truncate',
  args: {'default-slot': LONG_TEXT},
  parameters: {layout: 'centered'},
  // Storybook's default render binds every arg — attributes and slot — so every
  // control drives the story, inside the constrained box the component needs to
  // truncate at all.
  render: (args, context) => inABox(renderStory(args, context)),
} satisfies Meta<TruncateArgs>;

export default meta;
type Story = StoryObj<TruncateArgs>;

/** Text too long for its container truncates, and gains a tooltip. */
export const Default: Story = {};

/** Text that fits is left alone, and gets no tooltip. */
export const FitsWithoutTooltip: Story = {
  args: {'default-slot': 'Short label'},
  render: (args, context) => inABox(renderStory(args, context), '400px'),
};

/** `placement` moves the tooltip, the same values the overlay takes. */
export const Placement: Story = {
  args: {placement: 'bottom'},
};

/** `disabled` keeps the visual truncation but drops the tooltip. */
export const Disabled: Story = {
  args: {disabled: true},
};
