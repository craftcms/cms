import type {Meta, StoryObj} from '@storybook/web-components-vite';

import './reorder-button.js';
import type CraftReorderButton from './reorder-button.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `reorder-button.ts` surfaces it here without touching this file.
 */
type ReorderButtonArgs = Partial<CraftReorderButton>;

const meta = {
  title: 'Components/Reorder Button',
  component: 'craft-reorder-button',
  args: {
    label: 'Reorder',
    position: 'middle',
    variant: 'neutral',
    orientation: 'vertical',
    nested: false,
    canIndent: false,
    canOutdent: false,
  },
  parameters: {layout: 'centered'},
  // The default render binds every arg, so every control drives the story.
  // Stories below vary the args, not the render.
} satisfies Meta<ReorderButtonArgs>;

export default meta;
type Story = StoryObj<ReorderButtonArgs>;

/** Both directions available, for an item in the middle of a list. */
export const Default: Story = {};

export const First: Story = {
  name: 'First (move-up disabled)',
  args: {position: 'first'},
};

export const Last: Story = {
  name: 'Last (move-down disabled)',
  args: {position: 'last'},
};

export const Horizontal: Story = {
  name: 'Horizontal (move forward/backward)',
  args: {orientation: 'horizontal'},
};

export const Disabled: Story = {
  args: {disabled: true},
};

export const Nested: Story = {
  name: 'Nested (indent/outdent)',
  args: {nested: true, canIndent: true, canOutdent: true},
};
