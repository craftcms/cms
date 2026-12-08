import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './input-date.js';
import type CraftInputDate from './input-date.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `input-date.ts` surfaces it here without touching this file.
 */
type InputDateArgs = Partial<CraftInputDate> &
  Record<`${string}-${string}`, unknown>;

const meta = {
  title: 'Form Controls/Text Controls/Input Date',
  component: 'craft-input-date',
  // The default render binds every arg — attributes and slots — so every
  // control drives the story. Stories below vary the args, not the render.
  args: {'label-slot': 'Post Date'},
} satisfies Meta<InputDateArgs>;

export default meta;
type Story = StoryObj<InputDateArgs>;

/** The browser's own date picker, with Craft's label and help text around it. */
export const Default: Story = {};

export const WithHelpText: Story = {
  args: {'help-text-slot': 'When the entry should go live.'},
};

/**
 * `min` and `max` bound the selectable range. Both are `YYYY-MM-DD`, and both
 * are properties rather than attributes — bind them with `.min` / `.max`.
 */
export const Bounded: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <craft-input-date
      label="Post Date"
      help-text="August 2026 only."
      .min="${'2026-08-01'}"
      .max="${'2026-08-31'}"
    ></craft-input-date>
  `,
};

export const Disabled: Story = {
  args: {disabled: true},
};

export const Readonly: Story = {
  args: {readOnly: true},
};

/**
 * To edit a date and a time as one value, use
 * [Input Date Time](?path=/docs/form-controls-text-controls-input-date-time--docs), which pairs
 * this with an [Input Time](?path=/docs/form-controls-text-controls-input-time--docs) and submits
 * them together.
 */
export const Sizes: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div style="display: flex; flex-direction: column; gap: 0.75rem">
      ${(['small', 'medium', 'large'] as const).map(
        (size) =>
          html`<craft-input-date
            label='size="${size}"'
            size="${size}"
          ></craft-input-date>`
      )}
    </div>
  `,
};
