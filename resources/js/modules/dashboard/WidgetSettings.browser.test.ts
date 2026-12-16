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

const browser = vi.hoisted(() => ({mobile: false}));
vi.mock('@craftcms/garnish', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/garnish')>()),
  isMobileBrowser: () => browser.mobile,
}));

let app: App | undefined;
const craft = window.Craft;

afterEach(() => {
  app?.unmount();
  document.body.innerHTML = '';
  window.Craft = craft;
  browser.mobile = false;
});

function preferAutofocus(preferred: boolean) {
  window.Craft = {...craft, autofocusPreferred: preferred} as typeof craft;
}

it('focuses the first field once its control loads', async () => {
  preferAutofocus(true);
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

it('focuses the first field even when autofocus is turned off', async () => {
  preferAutofocus(false);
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

it('leaves focus where it was on phones and tablets', async () => {
  browser.mobile = true;
  const before = document.createElement('button');
  before.textContent = 'Before';
  document.body.append(before);
  before.focus();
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

  // Long enough for the first field's control to load (100ms) and be focused.
  await expect
    .element(page.getByRole('combobox', {name: 'Where'}))
    .toBeVisible();
  await new Promise((resolve) => setTimeout(resolve, 200));

  expect(document.activeElement).toBe(before);
});
