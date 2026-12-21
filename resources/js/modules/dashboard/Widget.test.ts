import {afterEach, expect, it, vi} from 'vite-plus/test';
import {
  createApp,
  defineAsyncComponent,
  defineComponent,
  h,
  type App,
} from 'vue';
import Widget from './Widget.vue';
import WidgetHeaderActions from './WidgetHeaderActions.vue';
import type {DashboardWidget} from './types';

const state = vi.hoisted(() => ({loadSettingsUi: vi.fn()}));
vi.mock('./settingsUi', () => ({loadSettingsUi: state.loadSettingsUi}));
vi.mock('./WidgetSettings.vue', () => ({default: () => null}));
vi.mock('@/modules/messages/useMessages', () => ({
  useMessages: () => ({error: vi.fn()}),
}));

let app: App;
let host: HTMLElement;

/** A widget's component, which draws the header the dashboard gives it. */
const TestWidget = defineComponent({
  setup:
    (_, {slots}) =>
    () =>
      h('div', slots.header?.()),
});

function mount(
  settings: (open: boolean) => void = () => {},
  props: Partial<DashboardWidget> = {}
) {
  host = document.createElement('div');
  document.body.append(host);
  app = createApp({
    setup: () => () =>
      h(Widget, {
        widget: {...widget, ...props},
        ready: true,
        onSettings: settings,
      }),
  });
  app.component('test-widget', TestWidget);
  app.component('test-widget-with-actions', TestWidgetWithActions);
  app.component(
    'test-widget-with-props',
    defineAsyncComponent(async () => TestWidgetWithProps)
  );
  app.mount(host);
}

/** A widget's component that takes the widget, but not its data. */
const TestWidgetWithProps = defineComponent({
  props: {widget: {type: Object, required: true}, id: Number},
  setup:
    (props, {slots}) =>
    () =>
      h('div', [slots.header?.(), `widget ${props.id}`]),
});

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

it('counts its settings as open while they load, so reloads wait for them', async () => {
  let respond!: (ui: unknown) => void;
  state.loadSettingsUi.mockReturnValue(
    new Promise((resolve) => (respond = resolve))
  );
  const settings = vi.fn();
  mount(settings);
  expect(settings.mock.lastCall).toEqual([false]);

  host
    .querySelector('.widget-settings-button')!
    .dispatchEvent(new MouseEvent('click', {bubbles: true}));
  await vi.waitFor(() => expect(settings.mock.lastCall).toEqual([true]));
  expect(host.querySelector('.settings-face')).toBeNull();

  respond({scope: ['widget3-settings'], nodes: [], values: {}});
  await vi.waitFor(() =>
    expect(host.querySelector('.settings-face')).not.toBeNull()
  );
  expect(settings.mock.lastCall).toEqual([true]);
});

it('counts its settings as closed again when they can’t load', async () => {
  state.loadSettingsUi.mockRejectedValue(new Error('offline'));
  const settings = vi.fn();
  mount(settings);

  host
    .querySelector('.widget-settings-button')!
    .dispatchEvent(new MouseEvent('click', {bubbles: true}));

  await vi.waitFor(() => expect(settings).toHaveBeenCalledWith(true));
  await vi.waitFor(() => expect(settings.mock.lastCall).toEqual([false]));
  expect(host.querySelector('.settings-face')).toBeNull();
});

it('shows buttons the widget adds to its header, with no title or settings', async () => {
  mount(undefined, {
    title: null,
    subtitle: null,
    hasSettings: false,
    component: 'test-widget-with-actions',
  });

  await vi.waitFor(() =>
    expect(
      host.querySelector('.widget-header-actions--bare .refresh')
    ).not.toBeNull()
  );
  expect(host.querySelector('[slot=actions]')).toBeNull();
});

it('puts its title, subtitle, and settings button in the card’s header', async () => {
  mount(undefined, {subtitle: 'Last 30 days'});

  await vi.waitFor(() =>
    expect(host.querySelector('[slot=label] h2')?.textContent?.trim()).toBe(
      'Example'
    )
  );
  expect(host.querySelector('[slot=subtitle]')?.textContent).toBe(
    'Last 30 days'
  );
  expect(
    host.querySelector('[slot=actions] .widget-settings-button')
  ).not.toBeNull();
});

it('only gives its component the props it declares', async () => {
  mount();
  await vi.waitFor(() => expect(host.querySelector('h2')).not.toBeNull());
  const root = host.querySelector('.front > div')!;
  expect(root.getAttributeNames()).not.toContain('widget');
  expect(root.getAttributeNames()).not.toContain('id');

  app.unmount();
  host.remove();
  mount(undefined, {component: 'test-widget-with-props'});
  await vi.waitFor(() =>
    expect(host.querySelector('.front > div')?.textContent).toContain(
      'widget 3'
    )
  );
  expect(host.querySelector('.front > div')!.hasAttribute('data')).toBe(false);
});
