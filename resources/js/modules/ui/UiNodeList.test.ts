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

const block = (uid: string, children: UiNodePayload[]): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Block',
  component: 'craft:block',
  uid,
  props: {},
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

/** Each of the stack's children, as its tag and the UI nodes it holds. */
function stackShape(container: Element): string[] {
  const stack = container.matches('.ui-node-list')
    ? container
    : container.querySelector('.ui-node-list')!;

  const uids = (element: Element) =>
    [...element.querySelectorAll(':scope > [data-ui-node]')].map((node) =>
      node.getAttribute('data-ui-node')!
    );

  return [...stack.children].map((child) =>
    child.localName === 'craft-field-group'
      ? `group(${uids(child).join(', ')})`
      : child.getAttribute('data-ui-node')!
  );
}

it('puts each run of field-grid nodes in a field group, with other nodes between them', async () => {
  const container = await mount([
    heading('intro'),
    heading('details'),
    separator('rule'),
    heading('outro'),
  ]);

  expect(stackShape(container)).toEqual([
    'group(intro, details)',
    'rule',
    'group(outro)',
  ]);
});

it('lays a scope’s nodes out with the nodes around it', async () => {
  const container = await mount([
    heading('before'),
    scope('settings', [heading('inside'), separator('rule')]),
    heading('after'),
  ]);

  expect(stackShape(container)).toEqual([
    'group(before, inside)',
    'rule',
    'group(after)',
  ]);
});

it('lays a block out between field groups, with its own nodes inside', async () => {
  const container = await mount([
    heading('intro'),
    block('section', [heading('title'), separator('rule')]),
    heading('outro'),
  ]);

  expect(stackShape(container)).toEqual([
    'group(intro)',
    'section',
    'group(outro)',
  ]);
  expect(
    stackShape(container.querySelector('[data-ui-node="section"]')!)
  ).toEqual(['group(title)', 'rule']);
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
