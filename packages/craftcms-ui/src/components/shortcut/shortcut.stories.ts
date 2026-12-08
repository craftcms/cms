import type {Meta, StoryObj} from '@storybook/web-components-vite';

import './shortcut.js';
import type CraftShortcut from './shortcut';

type ShortcutArgs = Partial<CraftShortcut> & Record<`${string}-slot`, string>;

const meta = {
  title: 'Components/Shortcut',
  component: 'craft-shortcut',
  args: {'default-slot': 'S'},
} satisfies Meta<ShortcutArgs>;

export default meta;
type Story = StoryObj<ShortcutArgs>;

// More on writing stories with args: https://storybook.js.org/docs/writing-stories/args
export const Default: Story = {
  args: {},
};
