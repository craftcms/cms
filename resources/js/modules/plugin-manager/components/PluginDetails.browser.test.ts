import {afterEach, expect, it, vi} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import {createApp, type App} from 'vue';
import {createPlugin} from '../fixtures/plugins';
import PluginDetails from './PluginDetails.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({props: {readOnly: false}}),
}));

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  document.body.innerHTML = '';
});

it('leaves the plugin’s own icon out of its Plugin Store link’s name', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp(PluginDetails, {
    plugin: createPlugin({
      name: 'Acme',
      pluginStoreUrl: 'plugin-store/acme',
      iconUrl: undefined,
      iconSvg:
        '<svg viewBox="0 0 10 10"><title>Acme logo</title><circle cx="5" cy="5" r="5"/></svg>',
    }),
  });
  app.mount(container);

  await expect
    .element(page.getByRole('link', {name: /Plugin Store/}))
    .toHaveAccessibleName('Acme, Plugin Store, Opens in a new window');
});
