import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './badge-indicator.js';
import type CraftBadgeIndicator from './badge-indicator.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `badge-indicator.ts` surfaces it here without touching this file.
 *
 * The args are keyed by attribute name, as the controls are.
 */
type BadgeIndicatorArgs = Partial<CraftBadgeIndicator> & {
  'alt-text'?: string | null;
  'badge-count'?: number;
  'badge-count-suffix'?: string;
};

const meta = {
  title: 'Components/Badge Indicator',
  component: 'craft-badge-indicator',
  // The default render binds every arg, so every control drives the story.
  // Stories below vary the args, not the render.
  args: {variant: 'primary', 'alt-text': 'Has notifications'},
} satisfies Meta<BadgeIndicatorArgs>;

export default meta;
type Story = StoryObj<BadgeIndicatorArgs>;

/** With no count, the indicator is a bare dot. */
export const Dot: Story = {};

/** A `badge-count` turns it into a number. */
export const Numbered: Story = {
  args: {
    'alt-text': null,
    'badge-count': 5,
    'badge-count-suffix': 'updates',
  },
};

/**
 * With `max` set to `Infinity`, a count is shown in full and the badge grows to
 * fit it, for a tally such as how many elements a source has.
 */
export const Uncapped: Story = {
  parameters: {controls: {disable: true}},
  render: () =>
    html`<craft-badge-indicator
      variant="inverse"
      badge-count="50000"
      .max=${Infinity}
    ></craft-badge-indicator>`,
};

/** The default variant, for the standard surface. */
export const Primary: Story = {
  args: {variant: 'primary', 'badge-count': 3},
};

/** A quieter variant, for a surface that already carries emphasis. */
export const Secondary: Story = {
  args: {variant: 'secondary', 'badge-count': 3},
};

/** An inverse indicator, for a dark surface. */
export const Inverse: Story = {
  args: {variant: 'inverse', 'badge-count': 12},
};
