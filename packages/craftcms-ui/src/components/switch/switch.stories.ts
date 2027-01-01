import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './switch.js';
import type CraftSwitch from './switch.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `switch.ts` surfaces it here without touching this file.
 *
 * `label` and `help-text` are slots as well as attributes, so the slots are
 * set through the `label-slot` and `help-text-slot` args.
 */
type SwitchArgs = Partial<CraftSwitch> &
  Partial<Record<'on-label' | 'off-label', string>> &
  Record<`${string}-slot`, string>;

const meta = {
  title: 'Form Controls/Choice Controls/Switch',
  component: 'craft-switch',
  args: {size: 'medium', 'label-slot': 'Enable feature'},
  // The default render binds every arg — attributes and slots — so every
  // control drives the story. Stories below vary the args, not the render.
} satisfies Meta<SwitchArgs>;

export default meta;
type Story = StoryObj<SwitchArgs>;

/** Off by default; clicking or pressing Space toggles it. */
export const Default: Story = {};

export const Checked: Story = {
  args: {checked: true},
};

export const WithHelpText: Story = {
  args: {'help-text-slot': 'This toggles the feature on or off.'},
};

/** The two sizes, side by side. */
export const Sizes: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div style="display: flex; align-items: center; gap: 24px">
      <craft-switch size="small"
        ><label slot="label">Small</label></craft-switch
      >
      <craft-switch size="medium"
        ><label slot="label">Medium</label></craft-switch
      >
    </div>
  `,
};

export const Disabled: Story = {
  args: {disabled: true},
};

export const DisabledChecked: Story = {
  args: {disabled: true, checked: true},
};

/** `on-label` and `off-label` put the current state in words after the control. */
export const MultipleLabels: Story = {
  args: {'on-label': 'On', 'off-label': 'Off'},
};

/** The third state, for a switch standing in for a mixed group. */
export const Indeterminate: Story = {
  args: {indeterminate: true, 'label-slot': 'Mixed state'},
};
