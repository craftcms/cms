import type {Meta, StoryObj} from '@storybook/web-components-vite';
import type CraftSlidePicker from './slide-picker.js';
import {html} from 'lit';
import {fn} from 'storybook/test';
import './slide-picker.js';

/**
 * `label` and `help-text` can also be given as slots, through the `label-slot`
 * and `help-text-slot` args.
 */
type SlidePickerArgs = Partial<CraftSlidePicker> &
  Record<`${string}-slot`, string> &
  Record<`${string}-event`, unknown>;

const meta: Meta<SlidePickerArgs> = {
  title: 'Form Controls/Slide Picker',
  component: 'craft-slide-picker',
  args: {
    // Log the value events in the Actions panel.
    'input-event': fn(),
    'change-event': fn(),
  },
};

export default meta;
type Story = StoryObj<SlidePickerArgs>;

export const Default: Story = {
  args: {
    'label-slot': 'Completion',
  },
};

/** A read-only picker can still be focused, so its value can be read. */
export const ReadOnly: Story = {
  render: () => html`
    <craft-slide-picker
      label="Completion"
      readonly
      value="60"
    ></craft-slide-picker>
  `,
};

export const FiveSteps: Story = {
  args: {
    min: 0,
    max: 100,
    step: 20,
    value: 60,
    'label-slot': 'Completion',
  },
};
