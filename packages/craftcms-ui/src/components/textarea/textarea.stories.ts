import type {Meta, StoryObj} from '@storybook/web-components-vite';

import './textarea.js';
import type CraftTextarea from './textarea.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `textarea.ts` surfaces it here without touching this file.
 *
 * `label` and `help-text` are slots here, so they are set through
 * the `label-slot` and `help-text-slot` args rather than as attributes.
 */
type TextareaArgs = Partial<CraftTextarea> &
  Partial<Record<'readonly', boolean>> &
  Record<`${string}-slot`, string>;

const meta = {
  title: 'Form Controls/Text Controls/Textarea',
  component: 'craft-textarea',
  args: {
    'label-slot': 'Description',
    'help-text-slot': 'Shown beneath the entry title in listings.',
  },
  // The default render binds every arg — attributes and slots — so every
  // control drives the story. Stories below vary the args, not the render.
} satisfies Meta<TextareaArgs>;

export default meta;
type Story = StoryObj<TextareaArgs>;

/** A multi-line field with the same label and help text as the other controls. */
export const Default: Story = {};

/** `monospace` suits anything read character by character. */
export const Monospace: Story = {
  args: {monospace: true, 'label-slot': 'Redirect rules'},
};

export const Disabled: Story = {
  args: {disabled: true},
};

export const Readonly: Story = {
  args: {readonly: true},
};
