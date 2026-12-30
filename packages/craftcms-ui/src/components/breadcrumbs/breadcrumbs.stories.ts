import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './breadcrumbs.js';
import '../breadcrumb-item/breadcrumb-item.js';
import type CraftBreadcrumbs from './breadcrumbs.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `breadcrumbs.ts` surfaces it here without touching this file.
 */
type BreadcrumbsArgs = Partial<CraftBreadcrumbs> &
  Record<`${string}-slot`, string>;

const TRAIL = `
  <craft-breadcrumb-item href="#">Site Name</craft-breadcrumb-item>
  <craft-breadcrumb-item href="#">Entries</craft-breadcrumb-item>
  <craft-breadcrumb-item href="#">Entry Type</craft-breadcrumb-item>
  <craft-breadcrumb-item aria-current="page">Current Entry</craft-breadcrumb-item>
`;

const meta = {
  title: 'Components/Breadcrumbs',
  component: 'craft-breadcrumbs',
  // The default render binds every arg — attributes and slot — so every
  // control drives the story. Stories below vary the args, not the render.
  args: {'default-slot': TRAIL},
} satisfies Meta<BreadcrumbsArgs>;

export default meta;
type Story = StoryObj<BreadcrumbsArgs>;

/** The trail is `craft-breadcrumb-item` children; the list draws the rest. */
export const Default: Story = {};

/**
 * The trail collapses from the middle when it runs out of room. Drag the
 * handle to see it.
 */
export const Resizable: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div class="resizable-container">
      <craft-breadcrumbs>
        <craft-breadcrumb-item href="#">Site Name</craft-breadcrumb-item>
        <craft-breadcrumb-item href="#">Entries</craft-breadcrumb-item>
        <craft-breadcrumb-item href="#">Entry Type</craft-breadcrumb-item>
        <craft-breadcrumb-item aria-current="page"
          >Current Entry</craft-breadcrumb-item
        >
      </craft-breadcrumbs>
    </div>
  `,
};
