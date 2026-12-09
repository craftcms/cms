import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html} from 'lit';

import './status.js';
import type CraftStatus from './status.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc.
 */
type StatusArgs = Partial<CraftStatus>;

const STATUSES = ['live', 'pending', 'expired', 'disabled', 'enabled'] as const;

const meta = {
  title: 'Components/Status',
  component: 'craft-status',
  args: {status: 'live'},
  parameters: {layout: 'centered'},
} satisfies Meta<StatusArgs>;

export default meta;
type Story = StoryObj<StatusArgs>;

/** A dot standing for one state. */
export const Default: Story = {};

/** Each state renders in its own color. */
export const AllStatuses: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div style="display: flex; flex-direction: column; gap: 0.5rem">
      ${STATUSES.map(
        (status) => html`
          <span style="display: flex; align-items: center; gap: 0.5rem">
            <craft-status status="${status}"></craft-status> ${status}
          </span>
        `
      )}
    </div>
  `,
};

/** With no status, the dot is neutral. */
export const NoStatus: Story = {
  args: {status: null},
};

/**
 * `label` replaces the announced name. Without one, the status supplies a
 * translated "Status: live".
 */
export const CustomLabel: Story = {
  args: {status: 'pending', label: 'Awaiting review'},
};

/** Where it usually sits — beside the thing it describes. */
export const InContext: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <span style="display: inline-flex; align-items: center; gap: 0.5rem">
      <craft-status status="live"></craft-status> Homepage
    </span>
  `,
};

/**
 * Each state brings its own shape, drawn while the user's "Use shapes to
 * represent statuses" preference is on (`use-shapes` on `<body>` or another
 * ancestor): `pending` is a triangle and `expired` a square.
 */
export const Shapes: Story = {
  parameters: {controls: {disable: true}},
  render: () => html`
    <div
      class="use-shapes"
      style="display: flex; flex-direction: column; gap: 0.5rem"
    >
      ${STATUSES.map(
        (status) => html`
          <span style="display: flex; align-items: center; gap: 0.5rem">
            <craft-status status="${status}"></craft-status> ${status}
          </span>
        `
      )}
    </div>
  `,
};
