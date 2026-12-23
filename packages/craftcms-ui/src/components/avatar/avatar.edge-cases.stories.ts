import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import type CraftAvatar from './avatar.js';
import './avatar.js';
import {BANDED_IMAGE} from '../../../test/avatar-fixtures';

/**
 * Cases that nobody sets up on purpose, but that reviewers need to see: the
 * images the avatar's browser tests measure. The API's own examples are in
 * `avatar.stories.ts`.
 */
const meta: Meta<CraftAvatar> = {
  title: 'Components/Avatar/Edge Cases',
  component: 'craft-avatar',
  tags: ['!autodocs'],
  parameters: {controls: {disable: true}, layout: 'centered'},
};

export default meta;
type Story = StoryObj<CraftAvatar>;

/** Only the green middle of a wide image shows, with no red at the edges. */
export const CenteredCropOfBandedImage: Story = {
  render: () => html`
    <craft-avatar
      label="Banded image"
      src="${BANDED_IMAGE}"
      size="96"
    ></craft-avatar>
  `,
};

/** An image that fails to load falls back to the initials. */
export const BrokenImage: Story = {
  render: () => html`
    <craft-avatar
      label="Brad Bell"
      src="/does-not-exist.png"
      size="48"
    ></craft-avatar>
  `,
};
