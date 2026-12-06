import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, defineComponent, h, type App} from 'vue';
import Widget from './Widget.vue';
import WidgetHeaderActions from './WidgetHeaderActions.vue';
import type {DashboardWidget} from './types';

let app: App;
let host: HTMLElement;

/** A widget's component, which draws the header the dashboard gives it. */
const TestWidget = defineComponent({
  setup:
    (_, {slots}) =>
    () =>
      h('div', slots.header?.()),
});

function mount(props: Partial<DashboardWidget> = {}) {
  host = document.createElement('div');
  document.body.append(host);
  app = createApp({
    setup: () => () =>
      h(Widget, {
        widget: {...widget, ...props},
        ready: true,
      }),
  });
  app.component('test-widget', TestWidget);
  app.component('test-widget-with-actions', TestWidgetWithActions);
  app.mount(host);
}

/** A widget's component that adds a button to the header. */
const TestWidgetWithActions = defineComponent({
  setup:
    (_, {slots}) =>
    () =>
      h('div', [
        slots.header?.(),
        h(WidgetHeaderActions, () => h('button', {class: 'refresh'})),
      ]),
});

afterEach(() => {
  app?.unmount();
  host?.remove();
  vi.resetAllMocks();
});

const widget: DashboardWidget = {
  id: 3,
  type: 'Example',
  name: 'Example',
  title: 'Example',
  subtitle: null,
  colspan: 1,
  maxColspan: 4,
  color: 'gray',
  settings: {},
  hasSettings: true,
  component: 'test-widget',
  data: null,
  fragment: {html: '', headHtml: '', bodyHtml: ''},
};

it('shows buttons the widget adds to its header, with no title or settings', async () => {
  mount({
    title: null,
    subtitle: null,
    hasSettings: false,
    component: 'test-widget-with-actions',
  });

  await vi.waitFor(() =>
    expect(host.querySelector('.widget-header .refresh')).not.toBeNull()
  );
  expect(host.querySelector('.widget-header--bare')).not.toBeNull();
});
