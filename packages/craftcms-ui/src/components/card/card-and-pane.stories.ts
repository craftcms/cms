import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {html, type TemplateResult} from 'lit';
import '../button/button.js';
import '../icon/icon.js';
import '../pane/pane.js';
import './card.js';

/**
 * The same content in a card and a pane, case by case. Their frames, slot
 * names and rules for when a header or footer renders are shared, so the rows
 * should only differ where the two are meant to: a card's tighter header
 * inset, and where each puts its actions.
 */
const meta: Meta = {
  title: 'Components/Cards and Panes/Card or Pane?',
  parameters: {layout: 'padded'},
};

export default meta;
type Story = StoryObj;

const editButton = (slot: string) => html`
  <craft-button
    slot=${slot}
    size="small"
    variant="plain"
    icon="pencil"
    aria-label="Edit"
  ></craft-button>
`;

interface Case {
  name: string;
  label?: string;
  content: (actionsSlot: string) => TemplateResult;
}

const cases: Case[] = [
  {name: 'Body only', content: () => html`Body content.`},
  {name: 'Label', label: 'Settings', content: () => html`Body content.`},
  {
    name: 'Label and actions',
    label: 'Settings',
    content: (slot) => html`${editButton(slot)}Body content.`,
  },
  {
    name: 'header-content',
    content: () => html`
      <div slot="header-content">
        <strong>Custom header</strong>
      </div>
      Body content.
    `,
  },
  {
    name: 'footer-content',
    label: 'Settings',
    content: () => html`
      Body content.
      <div slot="footer-content">Updated 2 hours ago</div>
    `,
  },
  {
    name: 'Empty actions wrapper',
    content: (slot) =>
      html`<div slot=${slot}></div>
        Body content.`,
  },
];

export const SideBySide: Story = {
  // Shown on the docs page only, not as its own sidebar entry.
  tags: ['!dev'],
  render: () => html`
    <div
      style="display: grid; grid-template-columns: max-content repeat(2, minmax(0, 320px)); gap: 1rem 1.5rem; align-items: start;"
    >
      <span></span>
      <strong>craft-card</strong>
      <strong>craft-pane</strong>
      ${cases.map(
        ({name, label, content}) => html`
          <code>${name}</code>
          <craft-card label=${label ?? ''}>${content('actions')}</craft-card>
          <craft-pane label=${label ?? ''} heading-level="3"
            >${content('header-actions')}</craft-pane
          >
        `
      )}
    </div>
  `,
};
