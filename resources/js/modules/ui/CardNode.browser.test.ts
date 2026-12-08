import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/card/card';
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
});

const button = (uid: string): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Button',
  component: 'craft:button',
  uid,
  props: {label: uid, icon: null, iconOnly: false, url: null, slideout: false},
});

it('lays a card’s actions out in a row', async () => {
  const container = document.createElement('div');
  container.style.width = '600px';
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Card',
              component: 'craft:card',
              uid: 'card',
              props: {label: 'Subject', actions: ['Edit', 'Delete']},
              children: [button('Edit'), button('Delete')],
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

  const box = (uid: string) =>
    container
      .querySelector(`craft-button[data-ui-node="${uid}"]`)!
      .getBoundingClientRect();

  await vi.waitFor(() => {
    expect(box('Edit').width).toBeGreaterThan(0);
    expect(box('Delete').top).toBe(box('Edit').top);
    expect(box('Delete').left).toBeGreaterThan(box('Edit').right);
  });
});
