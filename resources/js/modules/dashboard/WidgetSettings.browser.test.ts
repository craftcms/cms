import '@craftcms/ui/components/button/button';
import {createApp, defineComponent, h, onMounted, ref, type App} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import WidgetSettings from './WidgetSettings.vue';
import type {DashboardWidget} from './types';

// Settings whose first field's control loads after the form renders, like
// Recent Entries' condition builder, and whose second field's doesn't.
vi.mock('@/modules/ui/UiRenderer.vue', () => ({
  default: defineComponent({
    setup() {
      const loaded = ref(false);
      onMounted(() => setTimeout(() => (loaded.value = true), 100));

      return () => [
        h('craft-field', [
          loaded.value
            ? h('select', {slot: 'input', 'aria-label': 'Where'})
            : null,
        ]),
        h('craft-field', [h('input', {slot: 'input', 'aria-label': 'Limit'})]),
      ];
    },
  }),
}));

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  document.body.innerHTML = '';
});

it('focuses the first field once its control loads', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    setup: () => () =>
      h(WidgetSettings, {
        widget: {
          id: 1,
          type: 'Example',
          settings: {},
          settingsUi: {scope: ['settings'], nodes: [], values: {}},
        } as unknown as DashboardWidget,
        autofocus: true,
      }),
  });
  app.mount(container);

  await expect
    .element(page.getByRole('combobox', {name: 'Where'}))
    .toHaveFocus();
});
