import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';
import {fn} from 'storybook/test';

import './copy-button.js';
import type CraftCopyButton from './copy-button.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `copy-button.ts` surfaces it here without touching this file.
 */
type CopyButtonArgs = Partial<CraftCopyButton> &
  Record<`${string}-slot`, string> &
  Record<`${string}-event`, unknown> & {
    'tooltip-label'?: string;
    'feedback-duration'?: number;
  };

/** A field to paste into, so the copy can actually be checked. */
const withPasteTarget = (button: unknown) => html`
  <div style="display: grid; gap: 1em">
    <div>${button}</div>
    <input
      type="text"
      placeholder="Test your paste here"
      aria-label="Paste here"
    />
  </div>
`;

const meta = {
  title: 'Components/Copy Button',
  component: 'craft-copy-button',
  // The default render binds every arg — attributes and slot — so every
  // control drives the story. Stories below vary the args, not the render.
  args: {
    value: 'You copied me!',
    'default-slot': 'Copy to clipboard',
    // Log the outcome of each copy in the Actions panel.
    'craft-copy-event': fn(),
    'craft-error-event': fn(),
  },
  parameters: {layout: 'centered'},
  decorators: [(story) => withPasteTarget(story())],
} satisfies Meta<CopyButtonArgs>;

export default meta;
type Story = StoryObj<CopyButtonArgs>;

/** Clicking copies `value` and shows the outcome for a moment. */
export const Default: Story = {};

/** `tooltip-label` names the button when its content is an icon. */
export const WithTooltipLabel: Story = {
  args: {'tooltip-label': 'Copy the handle', 'default-slot': 'Copy'},
};

/** `feedback-duration` sets how long the outcome stays up, in milliseconds. */
export const SlowFeedback: Story = {
  args: {'feedback-duration': 4000},
};

export const Disabled: Story = {
  args: {disabled: true},
};
