import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, type App} from 'vue';
import {createCpComponentRegistry} from '@/bootstrap/components';
import {registerUiComponents} from './register';
import type {UiNodeListLayout, UiNodePayload} from './types';
import UiRenderer from './UiRenderer.vue';

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  vi.unstubAllGlobals();
});

const heading = (uid: string): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Heading',
  component: 'craft:heading',
  uid,
  props: {content: uid, description: null, level: 2, width: 100},
  gridItem: true,
});

const field = (name: string): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
  component: 'craft:field',
  props: {label: name},
  gridItem: true,
  control: {
    type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
    component: 'craft:text',
    props: {},
    path: [name],
    deltaGroup: [name],
    mode: 'editable',
  },
});

const separator = (uid: string): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Separator',
  component: 'craft:separator',
  uid,
  props: {},
});

const scope = (uid: string, children: UiNodePayload[]): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Scope',
  component: 'craft:scope',
  uid,
  props: {},
  children,
});

const group = (
  uid: string,
  children: UiNodePayload[],
  direction: 'vertical' | 'horizontal' = 'vertical'
): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
  component: 'craft:group',
  uid,
  props: {label: null, layout: {direction, gap: 'sm'}},
  gridItem: true,
  children,
});

async function mount(
  nodes: UiNodePayload[],
  layout?: UiNodeListLayout
): Promise<HTMLElement> {
  vi.stubGlobal(
    'fetch',
    vi.fn().mockResolvedValue(new Response('<svg></svg>'))
  );
  const container = document.createElement('div');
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
        layout,
      }),
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  await nextTick();

  return container;
}

/** Each of the stack's children, as its UI node, or a field group and what it holds. Fields show as `field`. */
function stackShape(container: Element): string[] {
  const stack = container.matches('.ui-node-list')
    ? container
    : container.querySelector('.ui-node-list')!;

  const uids = (element: Element) =>
    [
      ...element.querySelectorAll(
        ':scope > [data-ui-node], :scope > craft-field'
      ),
    ].map((node) => node.getAttribute('data-ui-node') ?? 'field');

  return [...stack.children].map((child) =>
    child.localName === 'craft-field-group'
      ? `group(${uids(child).join(', ')})`
      : child.getAttribute('data-ui-node')!
  );
}

it('puts each run of field-grid nodes with a field in a field group, with other nodes between them', async () => {
  const container = await mount([
    heading('intro'),
    field('title'),
    separator('rule'),
    heading('outro'),
    field('summary'),
  ]);

  expect(stackShape(container)).toEqual([
    'group(intro, field)',
    'rule',
    'group(outro, field)',
  ]);
});

it('adds no field group to a run of hidden fields', async () => {
  const container = await mount([
    {...field('key'), component: 'craft:hidden-field'},
    separator('rule'),
  ]);

  expect(container.querySelector('craft-field-group')).toBeNull();
});

it('adds no field group to a run without a field', async () => {
  const container = await mount([
    heading('intro'),
    heading('details'),
    separator('rule'),
  ]);

  expect(stackShape(container)).toEqual(['intro', 'details', 'rule']);
});

it('lays a scope’s nodes out with the nodes around it', async () => {
  const container = await mount([
    heading('before'),
    scope('settings', [field('inside'), separator('rule')]),
    heading('after'),
  ]);

  expect(stackShape(container)).toEqual([
    'group(before, field)',
    'rule',
    'after',
  ]);
});

it('lays a group out as one node, with its own nodes inside', async () => {
  const container = await mount([
    heading('intro'),
    group('section', [heading('title'), separator('rule')]),
    field('outro'),
  ]);

  expect(stackShape(container)).toEqual(['group(intro, section, field)']);
  expect(
    stackShape(container.querySelector('[data-ui-node="section"]')!)
  ).toEqual(['title', 'rule']);
});

it('makes each node in a row its own item, keeping its width', async () => {
  const container = await mount([
    group('row', [field('start'), field('end')], 'horizontal'),
  ]);
  const row = container.querySelector('[data-ui-node="row"] > .ui-layout')!;

  expect(row.classList).toContain('ui-layout--horizontal');
  expect(row.getAttribute('style')).toContain(
    '--ui-layout-gap: var(--c-spacing-sm)'
  );
  expect([...row.children].map((child) => child.localName)).toEqual([
    'craft-field',
    'craft-field',
  ]);
});

it('adds no wrappers for a host that lays the nodes out itself', async () => {
  const container = await mount([heading('intro'), separator('rule')], 'none');

  expect(container.querySelector('.ui-node-list')).toBeNull();
  expect(container.querySelector('craft-field-group')).toBeNull();
  expect(
    [...container.querySelectorAll('[data-ui-node]')].map((node) =>
      node.getAttribute('data-ui-node')
    )
  ).toEqual(['intro', 'rule']);
});
