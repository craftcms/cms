import '../../../css/cp.css';
import '@craftcms/ui/components/tabs/tabs';
import '@craftcms/ui/components/tab/tab';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, type App} from 'vue';
import {createCpComponentRegistry} from '@/bootstrap/components';
import {registerUiComponents} from './register';
import type {UiNodePayload} from './types';
import UiRenderer from './UiRenderer.vue';

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  history.replaceState(null, '', location.pathname);
});

const tab = (uid: string, label: string, sidebar = false): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
  component: 'craft:tab',
  uid,
  props: sidebar ? {label, sidebar: true} : {label},
  children: [],
});

it('pushes the sidebar tabs it shows as ordinary tabs to the end of the strip', async () => {
  const container = document.createElement('div');
  container.style.width = '800px';
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [
            tab('content', 'Content'),
            tab('related', 'Related'),
            tab('visit', 'Visit', true),
            tab('seo', 'SEO', true),
          ],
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

  const strip = await vi.waitFor(() => {
    const element = container.querySelector('craft-tabs');
    expect(
      element?.shadowRoot?.querySelector('[part="tab-group"]')
    ).toBeTruthy();

    return element!;
  });
  const tabGroup = strip.shadowRoot!.querySelector('[part="tab-group"]')!;
  const box = (label: string) =>
    [...strip.querySelectorAll('craft-tab')]
      .find((element) => element.textContent?.trim() === label)!
      .getBoundingClientRect();

  await vi.waitFor(() => {
    const group = tabGroup.getBoundingClientRect();

    expect(Math.round(box('Content').left)).toBe(Math.round(group.left));
    expect(Math.round(box('SEO').right)).toBe(Math.round(group.right));
    expect(box('Visit').left - box('Related').right).toBeGreaterThan(100);
  });
});

const textField = (handle: string, width?: number): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
  component: 'craft:field',
  props: {
    label: handle,
    instructions: null,
    required: false,
    ...(width ? {width} : {}),
  },
  control: {
    type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
    component: 'craft:text',
    props: {},
    path: [handle],
    mode: 'editable',
    deltaGroup: [handle],
    readable: true,
    writable: true,
  },
  gridItem: true,
});

it('leaves no space between a gapless layout’s fields', async () => {
  const container = document.createElement('div');
  container.style.width = '800px';
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
              component: 'craft:group',
              uid: 'stack',
              props: {
                label: null,
                layout: {direction: 'vertical', gap: 'none'},
              },
              gridItem: true,
              children: [textField('a'), textField('b')],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
              component: 'craft:group',
              uid: 'row',
              props: {
                label: null,
                layout: {direction: 'horizontal', gap: 'none'},
              },
              gridItem: true,
              children: [textField('c', 50), textField('d', 50)],
            },
          ],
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

  const fields = () => [...container.querySelectorAll('craft-field')];
  const box = (element: Element) => element.getBoundingClientRect();

  await vi.waitFor(() => {
    expect(fields()).toHaveLength(4);
    expect(getComputedStyle(fields()[0]!.parentElement!).display).toBe('grid');
    const [a, b, c, d] = fields().map(box);
    const row = box(container.querySelector('.ui-layout--horizontal')!);

    expect(b!.top - a!.bottom).toBe(0);
    expect(c!.width).toBe(row.width / 2);
    expect(d!.left).toBe(c!.right);
  });
});

it('spaces a separator from the fields around it like a row of fields', async () => {
  const container = document.createElement('div');
  container.style.width = '800px';
  container.style.setProperty('--c-field-group-gap', '30px');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [
            {
              ...tab('content', 'Content'),
              children: [
                textField('a'),
                textField('b'),
                {
                  type: 'CraftCms\\Cms\\Ui\\Nodes\\Separator',
                  component: 'craft:separator',
                  uid: 'rule',
                  props: {},
                },
                textField('c'),
              ],
            },
          ],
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

  const box = (element: Element) => element.getBoundingClientRect();

  await vi.waitFor(() => {
    const fields = [...container.querySelectorAll('craft-field')];
    expect(fields).toHaveLength(3);
    const [a, b, c] = fields.map(box);
    const rule = box(container.querySelector('hr')!);

    expect(b!.top - a!.bottom).toBe(30);
    expect(rule.top - b!.bottom).toBe(30);
    expect(c!.top - rule.bottom).toBe(30);
  });
});
