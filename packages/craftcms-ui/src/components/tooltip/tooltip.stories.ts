import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {render as renderStory} from '@storybook/web-components/entry-preview';
import {html} from 'lit';

import './tooltip.js';
import type CraftTooltip from './tooltip.js';
import '../button/button.js';

// More on how to set up stories at: https://storybook.js.org/docs/writing-stories
/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `tooltip.ts` surfaces it here without touching this file.
 */
type CraftTooltipArgs = Partial<CraftTooltip> &
  Record<`${string}-slot`, string>;

const meta = {
  title: 'Components/Tooltip',
  component: 'craft-tooltip',
  args: {
    placement: 'top',
    'default-slot': 'This is some content within a tooltip',
  },
  parameters: {
    layout: 'centered',
  },
  render: (args, context) => html`
    ${renderStory({...args, for: 'my-button'}, context)}
    <craft-button id="my-button">Hover me</craft-button>
  `,
} satisfies Meta<CraftTooltipArgs>;

export default meta;
type Story = StoryObj<CraftTooltipArgs>;

// More on writing stories with args: https://storybook.js.org/docs/writing-stories/args
export const Playground: Story = {
  args: {
    placement: 'top',
  },
  argTypes: {
    style: {
      control: {
        type: 'text',
      },
    },
    'default-slot': {
      control: {
        type: 'text',
      },
    },
    placement: {
      control: {
        type: 'select',
      },
      options: [
        'top-start',
        'top',
        'top-end',
        'right-start',
        'right',
        'right-end',
        'bottom-end',
        'bottom',
        'bottom-start',
        'left-end',
        'left',
        'left-start',
      ],
    },
  },
};

/** Long content wraps at `--c-tooltip-max-width`, so its lines stay readable. */
export const LongContent: Story = {
  args: {
    'default-slot':
      'Generates alt text for images when they’re uploaded, describing what they show for people who can’t see them. Existing images keep their alt text unless it’s blank.',
  },
};
