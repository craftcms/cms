import type {Meta, StoryObj} from '@storybook/web-components-vite';

import './select.js';
import type CraftSelect from './select.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `select.ts` surfaces it here without touching this file.
 *
 * The real `<select>` goes in the `input` slot. The default render sets `slot`
 * on the element itself, so nothing wraps it to be taken for the control.
 */
type SelectArgs = Partial<CraftSelect> & Record<`${string}-slot`, string>;

const meta = {
  title: 'Form Controls/Select Controls/Select',
  component: 'craft-select',
  args: {
    name: 'language',
    'label-slot': '<label>Language</label>',
    'input-slot': `<select>
  <option value="">Select a language</option>
  <option value="fr-FR">French</option>
  <option value="en-US" selected>English</option>
  <option value="de-DE">German</option>
</select>`,
  },
} satisfies Meta<SelectArgs>;

export default meta;
type Story = StoryObj<SelectArgs>;

/** The native `<select>` goes in the `input` slot; the component draws the rest. */
export const Default: Story = {};

/** `small` steps the control down for a dense row. */
export const Small: Story = {
  args: {small: true},
};

export const WithHelpText: Story = {
  args: {'help-text-slot': 'Used for date and number formatting.'},
};

export const Disabled: Story = {
  args: {disabled: true},
};
