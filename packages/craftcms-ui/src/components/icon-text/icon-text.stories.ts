import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './icon-text.js';
import '../icon/icon.js';
import '../spinner/spinner.js';
import type CraftIconText from './icon-text.js';

type IconTextArgs = Partial<CraftIconText> & Record<`${string}-slot`, string>;

const LONG =
  'The icon stays centered on the first line, however many lines the text beside it wraps to.';

const meta = {
  title: 'Components/Icon Text',
  component: 'craft-icon-text',
  args: {
    'icon-slot': '<craft-icon name="circle-check"></craft-icon>',
    'default-slot': 'The queue is running',
  },
} satisfies Meta<IconTextArgs>;

export default meta;
type Story = StoryObj<IconTextArgs>;

export const Default: Story = {};

/** Wrapped text lines up with itself, not under the icon. */
export const Wrapping: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <craft-icon-text style="max-inline-size: 15rem">
      <craft-icon slot="icon" name="circle-check"></craft-icon>
      ${LONG}
    </craft-icon-text>
  `,
};

/** It can go around a heading, or inside one. */
export const Headings: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div style="display: grid; gap: 1.5rem; max-inline-size: 15rem">
      <craft-icon-text>
        <craft-icon slot="icon" name="circle-check"></craft-icon>
        <h2 style="margin: 0; font-size: 1.25rem; line-height: 1.2">
          Around a heading that wraps
        </h2>
      </craft-icon-text>
      <h2 style="margin: 0; font-size: 1.25rem; line-height: 1.2">
        <craft-icon-text>
          <craft-icon slot="icon" name="circle-check"></craft-icon>
          Inside a heading that wraps
        </craft-icon-text>
      </h2>
    </div>
  `,
};

/** The icon can be any size, and a spinner can stand in for it. */
export const IconSizes: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div style="display: grid; gap: 1.5rem; max-inline-size: 15rem">
      <craft-icon-text>
        <craft-icon
          slot="icon"
          name="circle-check"
          style="--c-icon-size: 2rem"
        ></craft-icon>
        ${LONG}
      </craft-icon-text>
      <craft-icon-text>
        <craft-spinner slot="icon"></craft-spinner>
        ${LONG}
      </craft-icon-text>
    </div>
  `,
};
