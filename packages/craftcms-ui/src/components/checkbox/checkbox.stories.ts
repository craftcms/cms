import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {fn} from 'storybook/test';

import './checkbox.js';
import type CraftCheckbox from './checkbox.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `checkbox.ts` surfaces it here without touching this file.
 *
 * `label` and `help-text` are slots as well as attributes, so the slots are
 * set through the `label-slot` and `help-text-slot` args.
 */
type CheckboxArgs = Partial<CraftCheckbox> &
  Record<`${string}-slot`, string> &
  Record<`${string}-event`, unknown> & {'label-sr-only'?: boolean};

const meta = {
  title: 'Form Controls/Choice Controls/Checkbox',
  component: 'craft-checkbox',
  // The default render binds every arg — attributes and slots — so every
  // control drives the story. Stories below vary the args, not the render.
  args: {
    'label-slot': 'Enable indexing',
    'help-text-slot': 'Search engines will be allowed to index this page.',
    // Log the user's changes in the Actions panel.
    'input-event': fn(),
    'change-event': fn(),
  },
} satisfies Meta<CheckboxArgs>;

export default meta;
type Story = StoryObj<CheckboxArgs>;

/** A label, help text, and the box itself. */
export const Default: Story = {};

export const Checked: Story = {
  args: {checked: true},
};

/** `indeterminate` is the third state, for a box standing in for a group. */
export const Indeterminate: Story = {
  args: {indeterminate: true},
};

export const Disabled: Story = {
  args: {disabled: true},
};

/** `label-sr-only` keeps the name for assistive technology and hides it. */
export const NoVisibleLabel: Story = {
  args: {'label-sr-only': true, 'help-text-slot': ''},
  parameters: {
    a11y: {
      config: {
        // The label is still there and still wired up with `aria-labelledby`;
        // hiding it visually is the point of the story, and that is exactly
        // what this rule reports.
        rules: [{id: 'label-title-only', enabled: false}],
      },
    },
  },
};
