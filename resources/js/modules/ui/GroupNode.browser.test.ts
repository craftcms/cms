import '../../../css/cp.css';
import {afterEach, beforeEach, expect, it} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser';
import {createApp, h, nextTick, shallowRef, type App} from 'vue';
import {createCpComponentRegistry} from '@/bootstrap/components';
import {registerUiComponents} from './register';
import type {UiNodePayload, UiPayload} from './types';
import UiRenderer from './UiRenderer.vue';

let app: App | undefined;

beforeEach(() => localStorage.clear());

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
});

const field = (handle: string, label: string): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
  component: 'craft:field',
  uid: handle,
  gridItem: true,
  props: {label, width: 50},
  control: {
    type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
    component: 'craft:text',
    props: {},
    path: [handle],
    mode: 'editable',
    deltaGroup: [handle],
  },
});

const section = (props = {}): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
  component: 'craft:group',
  uid: 'shipping',
  gridItem: true,
  props: {label: 'Shipping', collapsible: true, heading: true, ...props},
  children: [
    field('weight', 'Weight'),
    {
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
      component: 'craft:group',
      uid: 'plain-group',
      gridItem: true,
      props: {},
      children: [field('size', 'Box size')],
    },
  ],
});

type Errors = UiPayload['errors'];

async function mount(
  node = section(),
  initialErrors: Errors = [],
  before: UiNodePayload[] = []
) {
  const errors = shallowRef(initialErrors);
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [field('title', 'Title'), ...before, node],
          values: {title: '', weight: '', size: ''},
          errors: errors.value,
          globalErrors: [],
        },
      }),
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  const disclosure = container.querySelector('craft-disclosure')!;
  await disclosure.updateComplete;

  return {
    disclosure,
    button: disclosure.querySelector('craft-button')!,
    summary: () =>
      disclosure
        .querySelector<HTMLElement>('[slot="summary"]')
        ?.innerText.trim()
        .split(/\s*\n\s*/),
    setErrors: async (value: Errors) => {
      errors.value = value;
      await nextTick();
      await disclosure.updateComplete;
    },
  };
}

it('shows only its heading while closed', async () => {
  const {disclosure, button, summary} = await mount();

  expect(button.parentElement?.localName).toBe('h2');
  expect(disclosure.open).toBe(false);
  expect(summary()).toBeUndefined();
});

it('leaves collapsible groups that aren’t headings a single line', async () => {
  const {disclosure, summary} = await mount(section({heading: undefined}));

  expect(disclosure.querySelector('h2')).toBeNull();
  expect(summary()).toBeUndefined();
});

it('opens for a new error, and notes it once closed again', async () => {
  const {disclosure, summary, setErrors} = await mount();
  const weight = {path: ['weight'], messages: ['Too heavy.']};
  // Within the control rather than on it, as a save can report it.
  const size = {path: ['size', 'width'], messages: ['Too wide.']};

  await setErrors([{path: ['title'], messages: ['Required.']}]);
  expect(disclosure.open).toBe(false);

  await setErrors([weight]);
  expect(disclosure.open).toBe(true);

  disclosure.hide();
  await disclosure.updateComplete;
  expect(summary()).toEqual(['1 field has an error']);

  await setErrors([{...weight}]);
  expect(disclosure.open).toBe(false);

  await setErrors([weight, size]);
  expect(disclosure.open).toBe(true);
  disclosure.hide();
  await disclosure.updateComplete;
  expect(summary()).toEqual(['2 fields have errors']);

  await setErrors([]);
  expect(summary()).toBeUndefined();
});

it('starts open when it has an error', async () => {
  const {disclosure} = await mount(section(), [
    {path: ['weight'], messages: ['Too heavy.']},
  ]);

  expect(disclosure.open).toBe(true);
});

it('stays open when a popover in it closes', async () => {
  const {disclosure} = await mount(section({expanded: true}));
  const field = disclosure.querySelector('craft-field')!;

  field.dispatchEvent(
    new CustomEvent('craft-hide', {bubbles: true, composed: true})
  );
  await nextTick();
  await disclosure.updateComplete;

  expect(disclosure.open).toBe(true);
});

it('remembers what the user opened, but not what an error did', async () => {
  const first = await mount();
  await first.setErrors([{path: ['weight'], messages: ['Too heavy.']}]);
  expect(first.disclosure.open).toBe(true);
  app!.unmount();

  const second = await mount();
  expect(second.disclosure.open).toBe(false);
  await userEvent.click(second.button);
  await expect.poll(() => second.disclosure.open).toBe(true);
  app!.unmount();

  const third = await mount();
  expect(third.disclosure.open).toBe(true);
  await userEvent.click(third.button);
  await expect.poll(() => third.disclosure.open).toBe(false);
  app!.unmount();

  expect((await mount(section({expanded: true}))).disclosure.open).toBe(false);
  app!.unmount();

  // From the keyboard too.
  const fourth = await mount();
  fourth.button.focus();
  await userEvent.keyboard('{Enter}');
  await expect.poll(() => fourth.disclosure.open).toBe(true);
  app!.unmount();

  expect((await mount()).disclosure.open).toBe(true);
});

it('spaces an open section as a plain heading and its fields', async () => {
  const {disclosure} = await mount(
    section({expanded: true}),
    [],
    [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Heading',
        component: 'craft:heading',
        uid: 'plain',
        gridItem: true,
        props: {content: 'Plain', level: 2, width: 100},
      },
      field('sku', 'SKU'),
    ]
  );
  // Wider than a disclosure's own spacing, as in an entry form.
  disclosure
    .closest<HTMLElement>('.ui-node-list')!
    .style.setProperty('--c-field-group-gap', '30px');
  const below = (heading: Element, next: Element) =>
    next.getBoundingClientRect().top - heading.getBoundingClientRect().bottom;
  const plain = document.querySelector('[data-heading-node] h2')!;
  const fields = [...document.querySelectorAll('craft-field')];
  const [sku, weight] = ['SKU', 'Weight'].map((label) =>
    fields.find((element) => element.textContent?.includes(label))
  );

  expect(below(plain, sku!)).toBeGreaterThan(0);
  await expect
    .poll(() => below(disclosure.querySelector('h2')!, weight!))
    .toBeCloseTo(below(plain, sku!), 0);

  // Closed, it takes up no more than its heading.
  disclosure.hide();
  await disclosure.updateComplete;
  expect(disclosure.getBoundingClientRect().bottom).toBeCloseTo(
    disclosure.querySelector('h2')!.getBoundingClientRect().bottom,
    0
  );
});

/** A group from a field layout's Layout Group element. */
const layoutGroup = (uid: string, props = {}): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
  component: 'craft:group',
  uid,
  gridItem: true,
  props: {viewMode: 'inline', width: 100, ...props},
  children: [field(`${uid}-field`, uid)],
});

/** The UIDs of the groups with a line above them. */
const lines = () =>
  [...document.querySelectorAll<HTMLElement>('.group-container')]
    .filter((group) => {
      const {borderTopStyle, borderBottomStyle} = getComputedStyle(group);

      return borderTopStyle === 'solid' && borderBottomStyle === 'none';
    })
    .map((group) => group.dataset.uiNode);

async function mountNodes(nodes: UiNodePayload[]) {
  const container = document.createElement('div');
  // Not the default gap, so the space around a line has to come from it.
  container.style.setProperty('--c-field-group-gap', '30px');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes,
          values: {},
          errors: [],
          globalErrors: [],
        },
      }),
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  await customElements.whenDefined('craft-field-group');
  await nextTick();
}

it('puts a line between stacked inline groups, labelled or not', async () => {
  await mountNodes([
    layoutGroup('one'),
    layoutGroup('two'),
    layoutGroup('three', {label: 'Three'}),
  ]);

  expect(lines()).toEqual(['two', 'three']);

  const [one, two] = ['one', 'two'].map((uid) =>
    document.querySelector(`[data-ui-node="${uid}"]`)!
  );
  const line = two!.getBoundingClientRect().top;
  const above = line - one!.getBoundingClientRect().bottom;
  const below =
    two!.querySelector('craft-field')!.getBoundingClientRect().top - line - 1;
  expect(above).toBe(30);
  expect(below).toBeCloseTo(above, 0);
});

it.each([
  ['inline groups side by side', [{width: 50}, {width: 50}]],
  ['a full-width group after a narrower one', [{width: 50}, {width: 100}]],
  ['grouped ones', [{viewMode: 'grouped'}, {viewMode: 'grouped'}]],
  ['panes', [{viewMode: 'pane'}, {viewMode: 'pane'}]],
  ['an inline group after a grouped one', [{viewMode: 'grouped'}, {}]],
  ['a grouped one after an inline group', [{}, {viewMode: 'grouped'}]],
  [
    'collapsible groups',
    [
      {collapsible: true, label: 'One'},
      {collapsible: true, label: 'Two'},
    ],
  ],
  ['groups from elsewhere', [{viewMode: undefined}, {viewMode: undefined}]],
])('puts no line between %s', async (_, groups) => {
  await mountNodes(
    groups.map((props, index) => layoutGroup(`group-${index}`, props))
  );

  expect(document.querySelectorAll('.group-container')).toHaveLength(2);
  expect(lines()).toEqual([]);
});

it('names a group with a hidden label', async () => {
  const props = {label: 'One', labelHidden: true};
  await mountNodes([
    layoutGroup('one', props),
    layoutGroup('two', {...props, collapsible: true}),
  ]);

  const group = document.querySelector('[data-ui-node="one"]')!;
  expect(group.querySelector('.group-label')).toBeNull();
  expect(group.getAttribute('role')).toBe('group');
  expect(group.getAttribute('aria-label')).toBe('One');

  // A collapsible one still needs its button.
  const disclosure = document.querySelector('craft-disclosure')!;
  expect(disclosure.label).toBe('One');
  expect(disclosure.hasAttribute('aria-label')).toBe(false);
});

it.each(['grouped', 'pane'])(
  'puts the label above fields shown as %s',
  async (viewMode) => {
    await mountNodes([layoutGroup('one', {viewMode, label: 'One'})]);

    const group = document.querySelector('[data-ui-node="one"]')!;
    const label = group.querySelector('.group-label')!.getBoundingClientRect();
    const box = group.querySelector('.ui-node-list')!;
    const {borderTopStyle, paddingInlineStart} = getComputedStyle(box);

    expect(borderTopStyle).toBe('solid');
    expect(getComputedStyle(group).borderTopStyle).toBe('none');
    expect(label.bottom).toBeLessThan(box.getBoundingClientRect().top);
    // It lines up with what's above and below the group.
    expect(box.getBoundingClientRect().left).toBe(label.left);

    // A changed field's bar sits on the edge.
    const probe = document.createElement('div');
    probe.style.marginInlineStart = 'var(--c-field-indicator-inset)';
    group.querySelector('craft-field-group')!.append(probe);
    expect(getComputedStyle(probe).marginInlineStart).toBe(paddingInlineStart);
  }
);

it.each([
  ['inline', '0px', '1px'],
  ['grouped', '1px', '1px'],
  ['pane', '1px', '1px'],
])(
  'collapses a group shown as %s like any other',
  async (viewMode, end, start) => {
    await mountNodes([
      layoutGroup('one', {viewMode, label: 'One', collapsible: true}),
    ]);

    const disclosure = document.querySelector('craft-disclosure')!;
    await disclosure.updateComplete;
    const box = disclosure.querySelector('.ui-node-list')!;
    const button = disclosure.querySelector('craft-button')!;

    // Closed, there's only its label, in the usual style.
    expect(getComputedStyle(box).display).toBe('none');
    expect(getComputedStyle(button).fontWeight).toBe('400');
    expect(disclosure.getBoundingClientRect().height).toBeLessThanOrEqual(
      button.getBoundingClientRect().height
    );

    disclosure.show();
    await disclosure.updateComplete;
    const style = getComputedStyle(box);
    expect(style.borderInlineStartWidth).toBe(start);
    expect(style.borderInlineEndWidth).toBe(end);
  }
);

it('puts no line between inline groups with a field between them', async () => {
  await mountNodes([
    layoutGroup('one'),
    field('between', 'Between'),
    layoutGroup('two'),
  ]);

  expect(lines()).toEqual([]);
});

it('puts the line between inline groups in a collapsible section too', async () => {
  await mountNodes([
    {
      ...section({expanded: true}),
      children: [layoutGroup('one'), layoutGroup('two')],
    },
  ]);

  expect(lines()).toEqual(['two']);
});

it('leaves a fieldset’s name to its legend', async () => {
  await mountNodes([
    layoutGroup('box', {label: 'Box', fieldset: true, viewMode: 'grouped'}),
  ]);
  const group = document.querySelector('[data-ui-node="box"]')!;

  expect(group.localName).toBe('fieldset');
  expect(group.querySelector(':scope > legend')?.textContent).toBe('Box');
  expect(group.hasAttribute('aria-labelledby')).toBe(false);
});

it('follows changes to its label and view mode when the form refreshes', async () => {
  const node = shallowRef(
    layoutGroup('box', {label: 'Box', labelHidden: true, viewMode: 'inline'})
  );
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [node.value],
          values: {},
          errors: [],
          globalErrors: [],
        },
      }),
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  await nextTick();
  const group = () =>
    container.querySelector<HTMLElement>('[data-ui-node="box"]')!;
  const box = () => group().querySelector<HTMLElement>(':scope > .ui-layout')!;
  expect(group().getAttribute('aria-label')).toBe('Box');
  expect(group().querySelector('.group-label')).toBeNull();

  node.value = layoutGroup('box', {label: 'Box', viewMode: 'pane'});
  await nextTick();

  const label = group().querySelector('.group-label')!;
  expect(label.textContent?.trim()).toBe('Box');
  expect(group().getAttribute('aria-label')).toBeNull();
  expect(group().getAttribute('aria-labelledby')).toBe(label.id);
  expect(getComputedStyle(box()).borderTopStyle).toBe('solid');
});
