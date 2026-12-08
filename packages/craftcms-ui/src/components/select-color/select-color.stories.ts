import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {expect} from 'storybook/test';

import './select-color.js';
import type CraftSelectColor from './select-color.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `select-color.ts` surfaces it here without touching this file.
 *
 * The default render binds `value` as a property, and `allow-transparent` and
 * `swatch-only` as attributes.
 */
type SelectColorArgs = Partial<CraftSelectColor> &
  Record<'allow-transparent' | 'swatch-only', boolean>;

const meta = {
  title: 'Form Controls/Select Controls/Select Color',
  component: 'craft-select-color',
  args: {label: 'Color', name: 'color', value: 'red'},
} satisfies Meta<SelectColorArgs>;

export default meta;
type Story = StoryObj<SelectColorArgs>;

/** A color is selected on load, so the invoker shows its swatch. */
export const Default: Story = {
  play: async ({canvasElement}) => {
    const host = canvasElement.querySelector('craft-select-color')!;

    await expect((host as {value?: unknown}).value).toBe('red');
  },
};

/** Nothing selected — the invoker shows the placeholder with no swatch. */
export const Empty: Story = {
  args: {value: ''},
  play: async ({canvasElement}) => {
    const host = canvasElement.querySelector('craft-select-color')!;

    await expect((host as {value?: unknown}).value).toBe('');
  },
};

/** Preselected blue, so the blue swatch appears in the invoker. */
export const Preselected: Story = {
  args: {value: 'blue'},
};

/**
 * `allow-transparent` adds a "transparent" option, whose swatch is the
 * checkerboard.
 */
export const AllowTransparent: Story = {
  args: {'allow-transparent': true, value: '__blank__'},
  play: async ({canvasElement}) => {
    const host = canvasElement.querySelector('craft-select-color')!;

    // The transparent option is opt-in, and carries its own sentinel value.
    await expect((host as {allowTransparent?: boolean}).allowTransparent).toBe(
      true
    );
    await expect((host as {value?: unknown}).value).toBe('__blank__');
  },
};

/** The same option offered but nothing selected yet. */
export const AllowTransparentEmpty: Story = {
  args: {'allow-transparent': true, value: ''},
};

/**
 * `swatch-only` shows the selected color's swatch alone, drawn like a plain
 * button. The options keep their names.
 */
export const SwatchOnly: Story = {
  args: {'swatch-only': true, value: 'teal'},
};
