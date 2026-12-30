import type {Meta, StoryObj} from '@storybook/web-components-vite';

import {expect} from 'storybook/test';
import {html} from 'lit';

import './disclosure.js';
import type CraftDisclosure from './disclosure.js';

/**
 * Storybook derives the controls and the API tables from the custom elements
 * manifest, so they follow the component's JSDoc. Adding a property to
 * `disclosure.ts` surfaces it here without touching this file.
 */
type CraftDisclosureArgs = Partial<CraftDisclosure>;

const meta = {
  title: 'Components/Disclosure',
  component: 'craft-disclosure',
  render: (args) => html`
    <craft-disclosure state="${args.state || 'collapsed'}">
      <button type="button" aria-controls="disclosure-target">
        Toggle Content
      </button>
    </craft-disclosure>

    <div
      id="disclosure-target"
      data-testid="target"
      data-state="collapsed"
      style="overflow: hidden;"
    >
      <p>This content is revealed inline when the disclosure is expanded.</p>
      <p>It pushes subsequent content down in the normal document flow.</p>
    </div>

    <style>
      [data-state='collapsed'] {
        display: none;
      }
      [data-state='expanded'] {
        display: block;
      }
    </style>
  `,
} satisfies Meta<CraftDisclosureArgs>;

export default meta;
type Story = StoryObj<CraftDisclosureArgs>;

export const Collapsed: Story = {
  args: {
    state: 'collapsed',
  },
  play: async ({canvas, userEvent}) => {
    const trigger = canvas.getByRole('button');
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');

    await userEvent.click(trigger);
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');
  },
};

export const Expanded: Story = {
  args: {
    state: 'expanded',
  },
  play: async ({canvas}) => {
    const trigger = canvas.getByRole('button');
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');
  },
};

export const Accordion: Story = {
  render: () => html`
    <style>
      [data-state='collapsed'] {
        display: none;
      }
      [data-state='expanded'] {
        display: block;
      }
    </style>

    <div>
      <craft-disclosure state="expanded">
        <button type="button" aria-controls="section-1">Section 1</button>
      </craft-disclosure>
      <div id="section-1" data-state="expanded">
        <p>Content for section 1.</p>
      </div>

      <craft-disclosure state="collapsed">
        <button type="button" aria-controls="section-2">Section 2</button>
      </craft-disclosure>
      <div id="section-2" data-state="collapsed">
        <p>Content for section 2.</p>
      </div>

      <craft-disclosure state="collapsed">
        <button type="button" aria-controls="section-3">Section 3</button>
      </craft-disclosure>
      <div id="section-3" data-state="collapsed">
        <p>Content for section 3.</p>
      </div>
    </div>
  `,
};

// Sections of a page or form, each under a heading.
export const Headings: Story = {
  render: () => html`
    <div style="display: grid; gap: var(--c-spacing-lg)">
      <craft-disclosure
        label="Pricing"
        heading-level="2"
        appearance="plain"
        searchable
        open
      >
        <span slot="summary">Price, Compare-at price</span>
        <div slot="content">Price and compare-at price fields</div>
      </craft-disclosure>
      <craft-disclosure
        label="Shipping"
        heading-level="2"
        appearance="plain"
        searchable
      >
        <span slot="summary">Weight, Box size</span>
        <div slot="content">Weight and box size fields</div>
      </craft-disclosure>
    </div>
  `,
  play: async ({canvas, userEvent}) => {
    const heading = canvas.getByRole('heading', {name: 'Shipping'});
    const button = heading.querySelector('craft-button') as HTMLElement;
    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await expect(button).toHaveAccessibleDescription('Weight, Box size');
    await userEvent.click(button);
    await expect(button).toHaveAttribute('aria-expanded', 'true');
  },
};

// Without a slotted invoker, a default `craft-button` is rendered from the
// `label` attribute.
export const DefaultInvoker: Story = {
  render: () => html`
    <craft-disclosure label="Advanced settings">
      <div slot="content" data-testid="target">This will toggle</div>
    </craft-disclosure>
  `,
  play: async ({canvas, userEvent}) => {
    const button = canvas
      .getByText('Advanced settings')
      .closest('craft-button') as HTMLElement;
    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await userEvent.click(button);
    await expect(button).toHaveAttribute('aria-expanded', 'true');
  },
};
