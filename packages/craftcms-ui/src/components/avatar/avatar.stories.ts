import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './avatar.js';
import type CraftAvatar from './avatar.js';
import {
  photo,
  srcset,
  srcsetCandidates,
  type SrcsetCandidate,
} from '../../../test/avatar-fixtures';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc.
 */
type AvatarArgs = Partial<CraftAvatar>;

const meta = {
  title: 'Components/Avatar',
  component: 'craft-avatar',
  args: {label: 'Brad Bell'},
  parameters: {layout: 'centered'},
} satisfies Meta<AvatarArgs>;

export default meta;
type Story = StoryObj<AvatarArgs>;

/** Initials are derived from the label: its first and last words. */
export const Default: Story = {};

/** A single-word label gives a single initial. */
export const SingleName: Story = {
  args: {label: 'Craft'},
};

/** Without a label the avatar falls back to a question mark. */
export const NoLabel: Story = {
  args: {label: null},
};

/**
 * With a `src`, the picture fills the disc instead of the initials. Pictures
 * of any shape are cropped to a circle around their center, so this wide
 * photo keeps the person in the middle.
 */
export const Image: Story = {
  args: {src: photo(240, 120), size: 48},
};

/**
 * With `size` and a `srcset` of widths, the browser loads the smallest
 * candidate that covers the avatar at the screen's pixel density. Each
 * candidate here is captioned with its width, to show which one loaded. Once
 * a larger candidate has loaded, the browser may reuse it for smaller avatars
 * rather than load another.
 */
export const Responsive: Story = {
  parameters: {controls: {disable: true}},
  loaders: [
    async () => ({candidates: await srcsetCandidates([30, 60, 120, 240])}),
  ],
  render: (_args, {loaded}) => {
    const candidates = loaded.candidates as SrcsetCandidate[];

    return html`
      <div style="display: flex; gap: 0.75rem; align-items: center">
        ${[30, 60, 120].map(
          (size) => html`
            <craft-avatar
              label="Brad Bell"
              src="${candidates[0]!.url}"
              srcset="${srcset(candidates)}"
              size="${size}"
            ></craft-avatar>
          `
        )}
      </div>
    `;
  },
};

/** Size and colors are custom properties, so a set can be themed at once. */
export const Themed: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div style="display: flex; gap: 0.75rem; align-items: center">
      <craft-avatar label="Brad Bell"></craft-avatar>
      <craft-avatar label="Ryan Irelan" style="--size: 3rem"></craft-avatar>
      <craft-avatar
        label="Sara Fisher"
        style="--size: 3rem; --c-avatar-color-start: #7ab55c; --c-avatar-color-end: #2e7d5b"
      ></craft-avatar>
    </div>
  `,
};
