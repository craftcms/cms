import {beforeEach, describe, expect, it} from 'vite-plus/test';
import type {LitElement} from 'lit';
import './card/card.js';
import './pane/pane.js';
import {mutate} from '../../test/mutations';

/**
 * Cards and panes decide the same way whether their header and footer bars
 * render. Each runs every case below; only the name of the header's actions
 * slot differs.
 */
const components = [
  {tag: 'craft-card', actions: 'actions'},
  {tag: 'craft-pane', actions: 'header-actions'},
] as const;

async function mount(
  tag: string,
  innerHTML: string,
  attrs: Record<string, string> = {}
): Promise<LitElement> {
  const element = document.createElement(tag) as LitElement;
  for (const [name, value] of Object.entries(attrs)) {
    element.setAttribute(name, value);
  }
  element.innerHTML = innerHTML;
  document.body.append(element);
  await element.updateComplete;
  return element;
}

const header = (element: LitElement) =>
  element.shadowRoot?.querySelector('.frame__header') ?? null;

const footer = (element: LitElement) =>
  element.shadowRoot?.querySelector('.frame__footer') ?? null;

beforeEach(() => {
  document.body.innerHTML = '';
});

describe.each(components)('$tag regions', ({tag, actions}) => {
  it('renders no bars around body content alone', async () => {
    const element = await mount(tag, 'Body');

    expect(header(element)).toBeNull();
    expect(footer(element)).toBeNull();
  });

  it('renders the header for the label attribute', async () => {
    const element = await mount(tag, 'Body', {label: 'Settings'});

    expect(header(element)).not.toBeNull();
  });

  it.each(['label', 'header-content'])(
    'renders the header for the %s slot',
    async (slot) => {
      const element = await mount(tag, `<span slot="${slot}">Heading</span>`);

      expect(header(element)).not.toBeNull();
    }
  );

  it('renders the header for a button in the actions slot', async () => {
    const element = await mount(
      tag,
      `<div slot="${actions}"><craft-button>Edit</craft-button></div>`
    );

    expect(header(element)).not.toBeNull();
  });

  it.each([
    ['an empty wrapper', '<div slot="SLOT"></div>'],
    ['whitespace', '<div slot="SLOT">  </div>'],
    ['a comment', '<div slot="SLOT"><!-- v-if --></div>'],
    ['nested empty wrappers', '<div slot="SLOT"><span></span></div>'],
  ])('renders no header for %s in the actions slot', async (_, markup) => {
    const element = await mount(tag, markup.replace('SLOT', actions));

    expect(header(element)).toBeNull();
  });

  it('renders the footer for footer-content', async () => {
    const element = await mount(tag, '<div slot="footer-content">Meta</div>');

    expect(footer(element)).not.toBeNull();
  });

  it('renders no footer for an empty wrapper', async () => {
    const element = await mount(tag, '<div slot="footer-content"></div>');

    expect(footer(element)).toBeNull();
  });

  it('follows a wrapper as its contents come and go', async () => {
    const element = await mount(tag, `<div slot="${actions}"></div>Body`);
    const wrapper = element.querySelector(`[slot="${actions}"]`)!;
    expect(header(element)).toBeNull();

    await mutate(element, () => {
      wrapper.innerHTML = '<craft-button>Edit</craft-button>';
    });
    expect(header(element)).not.toBeNull();

    await mutate(element, () => {
      wrapper.innerHTML = '';
    });
    expect(header(element)).toBeNull();
  });
});
