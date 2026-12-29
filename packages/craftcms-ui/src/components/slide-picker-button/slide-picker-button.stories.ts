import type {
  Args as StorybookArgs,
  Meta,
  StoryContext,
  StoryObj,
} from '@storybook/web-components-vite';
import {render as renderStory} from '@storybook/web-components/entry-preview';
import {html} from 'lit';
import {fn} from 'storybook/test';
import './slide-picker-button.js';
import type CraftSlidePickerButton from './slide-picker-button.js';
import {withAccessibilityTree} from '../../../test/slide-picker-button-accessibility-tree';

const columns = (value: number) =>
  `${value} ${value === 1 ? 'column' : 'columns'}`;

/** Args only the stories use, which aren't passed to the button. */
interface StoryArgs {
  /** More items, each with a button set like the first. */
  otherItems: string;
}

type Args = StorybookArgs &
  Partial<CraftSlidePickerButton> &
  Partial<Record<'slider-label' | 'item-label' | 'value-unit', string>> &
  Record<`${string}-event`, unknown> &
  StoryArgs;

const meta: Meta<Args> = {
  title: 'Form Controls/Slide Picker Button',
  component: 'craft-slide-picker-button',
  args: {
    otherItems: '',
    // Log the value events in the Actions panel.
    'input-event': fn(),
    'change-event': fn(),
  },
  argTypes: {
    // Storybook adds a property row for each attribute with a different name,
    // such as `valueUnit` for `value-unit`, which would show each one twice in
    // the controls. Hide them.
    sliderLabel: {table: {disable: true}},
    itemLabel: {table: {disable: true}},
    valueUnit: {table: {disable: true}},
    // A function can't be typed into a control, so pick one by name.
    valueLabel: {
      control: 'select',
      options: ['None', '1 column / 2 columns'],
      mapping: {None: undefined, '1 column / 2 columns': columns},
    },
    otherItems: {
      name: 'Other items',
      description:
        'Names of more items, separated by commas. Each gets a button set like the first, with its name as `item-label`.',
      control: 'text',
      table: {category: 'Story'},
    },
  },
  render: (storyArgs, context) => items(storyArgs, context),
};

export default meta;
type Story = StoryObj<Args>;

/**
 * Shows each item's name beside its button, as a field layout or Widget
 * Settings does, then each button's name, role, state and description. The output is
 * hidden from screen readers, which hear the buttons themselves.
 *
 * Each button is rendered with Storybook's default render, once per item.
 */
function items(storyArgs: Args, context: StoryContext) {
  const {otherItems, ...buttonArgs} = storyArgs;
  const names = [
    buttonArgs['item-label'],
    ...otherItems
      .split(',')
      .map((name) => name.trim())
      .filter(Boolean),
  ];

  return withAccessibilityTree(html`
    <ul
      style="display: grid; gap: var(--c-spacing-sm); margin: 0; padding: 0; list-style: none;"
    >
      ${names.map(
        (name) => html`
          <li
            style="display: flex; align-items: center; gap: var(--c-spacing-sm);"
          >
            <span style="flex: 1;">${name}</span>
            ${renderStory({...buttonArgs, 'item-label': name}, context)}
          </li>
        `
      )}
    </ul>
  `);
}

/**
 * A field's width in a field layout. The tooltip shows the value, "50% width",
 * which is also the button's name, and `item-label` describes it by the field
 * beside it, "Body". `slider-label`, "Width", shows only in the popover, below
 * the slider.
 */
export const Default: Story = {
  args: {
    'slider-label': 'Width',
    'item-label': 'Body',
    'value-unit': '% width',
    min: 25,
    max: 100,
    step: 25,
    value: 50,
  },
};

/**
 * Two fields at the same width show the same tooltip and name, "50% width".
 * `item-label` tells their buttons apart by describing each one: "Body" and
 * "Summary".
 */
export const ItemLabel: Story = {
  args: {
    ...Default.args,
    otherItems: 'Summary',
  },
};

/**
 * A widget's column count in Widget Settings. `valueLabel` formats the value
 * as "1 column" or "2 columns", which a `value-unit` can't.
 */
export const ValueLabel: Story = {
  args: {
    'slider-label': 'Columns',
    'item-label': 'Recent Entries',
    otherItems: 'Updates',
    valueLabel: '1 column / 2 columns' as unknown as Args['valueLabel'],
    min: 1,
    max: 4,
    step: 1,
    value: 1,
  },
};

/**
 * A field's width in the field layout designer. Quarters and thirds don't make
 * one even scale, so each width is a picture to choose.
 */
export const Choices: Story = {
  args: {
    ...Default.args,
    choices: [
      {value: 25, label: '1/4', segments: 4, filled: 1},
      {value: 33, label: '1/3', segments: 3, filled: 1},
      {value: 50, label: '1/2', segments: 4, filled: 2},
      {value: 66, label: '2/3', segments: 3, filled: 2},
      {value: 75, label: '3/4', segments: 4, filled: 3},
      {value: 100, label: 'Full', segments: 4, filled: 4},
    ],
    value: 33,
  },
};

/** A field's width in a read-only field layout. */
export const ReadOnly: Story = {
  args: {
    ...Default.args,
    value: 75,
    readonly: true,
  },
};
