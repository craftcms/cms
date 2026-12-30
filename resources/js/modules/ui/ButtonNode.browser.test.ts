import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/icon/icon';
import '@craftcms/ui/components/tooltip/tooltip';
import {afterEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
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

const iconButton = (
  uid: string,
  label: string,
  url: string | null
): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Button',
  component: 'craft:button',
  uid,
  props: {label, icon: 'pencil', iconOnly: true, url, slideout: false},
});

it('shows an icon-only button’s label as a tooltip on keyboard focus, and is named by it', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes: [
            iconButton('action', 'Refresh', null),
            iconButton('link', 'Edit', '/admin/edit'),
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

  await expect
    .element(page.getByRole('button', {name: 'Refresh', exact: true}))
    .toBeInTheDocument();
  await expect
    .element(page.getByRole('link', {name: 'Edit', exact: true}))
    .toBeInTheDocument();

  await userEvent.tab();
  await expect
    .element(page.getByRole('tooltip', {name: 'Refresh'}))
    .toBeVisible();

  await userEvent.tab();
  await expect.element(page.getByRole('tooltip', {name: 'Edit'})).toBeVisible();
});
