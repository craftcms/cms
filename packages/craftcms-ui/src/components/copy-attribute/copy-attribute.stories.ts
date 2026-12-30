import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {fn} from 'storybook/test';

import './copy-attribute.js';
import type CraftCopyAttribute from './copy-attribute.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `copy-attribute.ts` surfaces it here without touching this file.
 */
type CopyAttributeArgs = Partial<CraftCopyAttribute> &
  Record<`${string}-slot`, string> &
  Record<`${string}-event`, unknown>;

const meta = {
  title: 'Components/Copy Attribute',
  component: 'craft-copy-attribute',
  // The default render binds every arg — attributes and slot — so every
  // control drives the story. Stories below vary the args, not the render.
  args: {
    value: 'fieldHandle',
    'default-slot': 'fieldHandle',
    // Log the outcome of each copy in the Actions panel.
    'craft-copy-event': fn(),
    'craft-error-event': fn(),
  },
  parameters: {layout: 'centered'},
} satisfies Meta<CopyAttributeArgs>;

export default meta;
type Story = StoryObj<CopyAttributeArgs>;

/** The value reads as text and copies on click. */
export const Default: Story = {};

/** The visible text and the copied value do not have to match. */
export const DifferentCopiedValue: Story = {
  args: {value: 'craft\\elements\\Entry', 'default-slot': 'Entry'},
};

export const Disabled: Story = {
  args: {disabled: true},
};
