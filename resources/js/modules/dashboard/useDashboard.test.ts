import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {
  createApp,
  defineComponent,
  h,
  nextTick,
  onBeforeUnmount,
  reactive,
  type App,
} from 'vue';
import {useAnnouncer} from '@/common/composables/useAnnouncer';
import {broadcast} from '@/common/craft/broadcast';
import {useDashboard} from './useDashboard';
import type {DashboardWidget, WidgetType} from './types';

const state = vi.hoisted(() => ({
  post: vi.fn(),
  reload: vi.fn(),
}));
vi.mock('@craftcms/ui', () => ({
  actionClient: {post: state.post},
  t: (message: string, params: Record<string, unknown> = {}) =>
    message.replace(/\{(\w+)\}/g, (_, key: string) => String(params[key])),
}));
const messages = vi.hoisted(() => ({
  showMessage: vi.fn(),
  notice: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}));
vi.mock('@/modules/messages/useMessages', () => ({
  useMessages: () => messages,
}));
vi.mock('@inertiajs/vue3', () => ({router: {reload: state.reload}}));

/** Stands in for a reload that loads the new props. */
function loadReload({
  onSuccess,
  onFinish,
}: {
  onSuccess?: () => void;
  onFinish?: () => void;
}) {
  onSuccess?.();
  onFinish?.();
}
vi.mock('@/common/utils/jquery', () => ({
  jq: () => () => ({children: () => ({each: vi.fn()}), data: vi.fn()}),
}));
vi.mock('@/modules/grid/grid', () => ({
  Grid: class {
    $container = {height: vi.fn()};
    $items = {each: vi.fn()};
    items = [];
    totalCols = 4;
    setItems() {}
    refreshCols() {}
    destroy() {}
  },
}));

let app: App;
let host: HTMLElement;
let dashboard: ReturnType<typeof useDashboard>;

function widget(id: number): DashboardWidget {
  return {
    id,
    type: 'Example',
    colspan: 1,
    maxColspan: 4,
    color: 'gray',
    title: `Widget ${id}`,
    subtitle: null,
    name: 'Example',
    settings: {limit: id},
    hasSettings: false,
    component: null,
    data: null,
    fragment: {html: '', headHtml: '', bodyHtml: ''},
  };
}

/** Like a dashboard widget, it reports its settings closed as it goes. */
const WidgetFrame = defineComponent({
  props: {id: {type: Number, required: true}},
  setup(props, {slots}) {
    onBeforeUnmount(() => dashboard.settingsToggled(props.id, false));
    return () =>
      h('div', {class: 'dashboard-widget', 'data-id': props.id}, slots);
  },
});

function mount(
  widgets: DashboardWidget[],
  widgetTypes: Record<string, WidgetType> = {},
  selectedTab = 'main'
) {
  const props = reactive({widgets, widgetTypes, selectedTab});
  host = document.createElement('div');
  document.body.append(host);
  app = createApp(
    defineComponent({
      setup() {
        dashboard = useDashboard(props);
        // A widget's content remounts when its data changes, as the
        // dashboard's does. One with `later` data gets it later, as HTML
        // widgets do.
        return () =>
          h(
            'div',
            {ref: dashboard.container},
            dashboard.widgets.value.map((item) =>
              h(
                WidgetFrame,
                {key: item.id, id: item.id},
                {
                  default: () => [
                    (item.data as {later?: boolean} | null)?.later
                      ? h('div', {key: 'later'})
                      : h(
                          'a',
                          {key: JSON.stringify(item.data), href: '#'},
                          item.title ?? ''
                        ),
                  ],
                }
              )
            )
          );
      },
    })
  );
  app.mount(host);
  return props;
}

beforeEach(() => {
  vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
  state.post.mockReset();
  state.reload.mockClear();
  Object.values(messages).forEach((fn) => fn.mockReset());
});

afterEach(() => {
  app?.unmount();
  host?.remove();
  vi.useRealTimers();
});

it('keeps the saved layout when resizing or reordering fails', async () => {
  mount([widget(1), widget(2)]);
  state.post.mockRejectedValue(new Error('offline'));

  await dashboard.resize(dashboard.widgets.value[0]!, 3);
  expect(messages.error).toHaveBeenLastCalledWith('Couldn’t save widget.');

  await dashboard.reorder(0, 1);

  expect(
    dashboard.widgets.value.map((item) => [item.id, item.colspan])
  ).toEqual([
    [1, 1],
    [2, 1],
  ]);
  expect(messages.error).toHaveBeenLastCalledWith('Couldn’t reorder widgets.');
});

it('shows a widget’s new color while it saves, and its saved color again if saving fails', async () => {
  mount([widget(1)]);
  let fail!: (error: Error) => void;
  state.post.mockReturnValue(
    new Promise((_, reject) => {
      fail = reject;
    })
  );

  const saving = dashboard.recolor(dashboard.widgets.value[0]!, 'red');
  expect(dashboard.widgets.value[0]!.color).toBe('red');

  fail(new Error('offline'));
  await saving;

  expect(dashboard.widgets.value[0]!.color).toBe('gray');
  expect(messages.error).toHaveBeenLastCalledWith('Couldn’t save widget.');
});

it('shows widgets in their new order while it saves, and the saved order again if saving fails', async () => {
  mount([widget(1), widget(2), widget(3)]);
  let fail!: (error: Error) => void;
  state.post.mockReturnValue(
    new Promise((_, reject) => {
      fail = reject;
    })
  );

  const saving = dashboard.reorder(2, 0);
  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([3, 1, 2]);

  fail(new Error('offline'));
  await saving;

  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([1, 2, 3]);
  expect(messages.error).toHaveBeenLastCalledWith('Couldn’t reorder widgets.');
});

it('announces where a widget moved once the new order is saved', async () => {
  mount([widget(1), widget(2), widget(3)]);
  state.post.mockResolvedValue({data: {}});

  await dashboard.reorder(2, 0);

  expect(useAnnouncer().announcement.value).toBe(
    'Moved Widget 3 to position 1'
  );
});

const exampleType: WidgetType = {
  iconSvg: null,
  name: 'Example',
  maxColspan: 2,
  selectable: true,
  hasSettings: true,
};

it('loads a new widget’s settings UI before showing it with its settings open', async () => {
  mount([widget(1)], {Example: exampleType});
  const ui = {scope: ['newwidget1-settings'], nodes: [], values: {}};
  state.post.mockResolvedValueOnce({data: {ui}});

  await dashboard.actions.value[0]!.onClick();

  expect(state.post).toHaveBeenCalledWith(expect.any(String), {
    type: 'Example',
    namespace: 'newwidget1-settings',
  });
  expect(dashboard.widgets.value.at(-1)).toMatchObject({
    id: -1,
    type: 'Example',
    hasSettings: true,
    settingsUi: ui,
  });
});

it('adds no widget when its settings UI can’t be loaded', async () => {
  mount([widget(1)], {Example: exampleType});
  state.post.mockRejectedValueOnce(new Error('offline'));

  await dashboard.actions.value[0]!.onClick();

  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([1]);
  expect(messages.error).toHaveBeenCalledWith('Couldn’t load widget settings.');
  expect(dashboard.busy.value).toBe(false);
});

it('undo restores a deleted widget at the end', async () => {
  mount([widget(1), widget(2)]);
  state.post.mockResolvedValueOnce({data: {}});
  await dashboard.remove(dashboard.widgets.value[0]!);

  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([2]);

  state.post.mockResolvedValueOnce({data: {info: widget(3)}});
  await dashboard.undo();

  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([2, 3]);
  expect(dashboard.deleted.value).toBeUndefined();
});

it('undo reloads the dashboard when it brings back an inherited widget', async () => {
  mount([widget(1), widget(2)]);
  state.post.mockResolvedValueOnce({data: {}});
  await dashboard.remove(dashboard.widgets.value[0]!);

  state.post.mockResolvedValueOnce({data: {info: widget(1), restored: true}});
  await dashboard.undo();

  expect(state.post).toHaveBeenLastCalledWith(
    expect.anything(),
    expect.objectContaining({id: 1})
  );
  expect(state.reload).toHaveBeenCalledWith({
    only: ['widgets', 'dashboardTabs'],
  });
  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([2]);
  expect(dashboard.deleted.value).toBeUndefined();
});

it('resolves a deletion on another tab with false when the tabs don’t reload, keeping it deleted', async () => {
  mount([widget(1)]);
  state.post.mockResolvedValueOnce({data: {}});
  // A failed or canceled reload finishes without succeeding.
  state.reload.mockImplementationOnce(({onFinish}) => onFinish?.());

  expect(await dashboard.remove(widget(5), 'u-other')).toBe(false);

  expect(dashboard.deleted.value?.id).toBe(5);
  expect(messages.error).not.toHaveBeenCalled();
});

it('resolves a deletion on another tab only once the tabs have reloaded', async () => {
  mount([widget(1)]);
  state.post.mockResolvedValueOnce({data: {}});
  let finishReload: (() => void) | undefined;
  state.reload.mockImplementationOnce(
    ({onSuccess, onFinish}) =>
      (finishReload = () => {
        onSuccess?.();
        onFinish?.();
      })
  );

  let result: boolean | undefined;
  const removal = dashboard
    .remove(widget(5), 'u-other')
    .then((removed) => (result = removed));
  await vi.waitFor(() => expect(finishReload).toBeTypeOf('function'));

  expect(state.reload).toHaveBeenCalledWith(
    expect.objectContaining({only: ['dashboardTabs']})
  );
  expect(result).toBeUndefined();
  expect(dashboard.busy.value).toBe(true);

  finishReload!();
  await removal;

  expect(result).toBe(true);
  expect(dashboard.busy.value).toBe(false);
});

it('resolves a reset only once the reset dashboard has loaded, so its message can take focus', async () => {
  mount([widget(1)]);
  state.post.mockResolvedValueOnce({data: {}});
  let finishReload: (() => void) | undefined;
  state.reload.mockImplementationOnce(
    ({onSuccess, onFinish}) =>
      (finishReload = () => {
        onSuccess?.();
        onFinish?.();
      })
  );

  let result: boolean | undefined;
  const resetting = dashboard.reset().then((done) => (result = done));
  await vi.waitFor(() => expect(finishReload).toBeTypeOf('function'));

  expect(dashboard.wasReset.value).toBe(true);
  expect(result).toBeUndefined();
  expect(dashboard.busy.value).toBe(true);

  finishReload!();
  await resetting;

  expect(result).toBe(true);
  expect(dashboard.busy.value).toBe(false);
});

it('resolves undoing a reset only once the dashboard has loaded again', async () => {
  mount([widget(1)]);
  state.post.mockResolvedValue({data: {}});
  state.reload.mockImplementation(loadReload);
  await dashboard.reset();
  state.reload.mockReset();
  let finishReload: (() => void) | undefined;
  state.reload.mockImplementationOnce(
    ({onSuccess, onFinish}) =>
      (finishReload = () => {
        onSuccess?.();
        onFinish?.();
      })
  );

  let result: boolean | undefined;
  const undoing = dashboard.undoReset().then((done) => (result = done));
  await vi.waitFor(() => expect(finishReload).toBeTypeOf('function'));

  expect(dashboard.wasReset.value).toBe(false);
  expect(result).toBeUndefined();

  finishReload!();
  await undoing;

  expect(result).toBe(true);
});

it('resolves a failed reset, or a failed undo of one, with false', async () => {
  mount([widget(1)]);
  state.post.mockRejectedValueOnce(new Error('offline'));

  expect(await dashboard.reset()).toBe(false);
  expect(dashboard.wasReset.value).toBe(false);

  state.post.mockResolvedValueOnce({data: {}});
  state.reload.mockImplementationOnce(loadReload);
  await dashboard.reset();
  state.post.mockRejectedValueOnce(new Error('offline'));

  expect(await dashboard.undoReset()).toBe(false);
  expect(dashboard.wasReset.value).toBe(true);
});

it('resolves a failed deletion with false', async () => {
  mount([widget(1)]);
  state.post.mockRejectedValueOnce(new Error('offline'));

  expect(await dashboard.remove(dashboard.widgets.value[0]!)).toBe(false);
});

it('keeps a widget and its undo state unchanged when deletion fails', async () => {
  mount([widget(1)]);
  state.post.mockRejectedValue(new Error('cancelled'));

  await dashboard.remove(dashboard.widgets.value[0]!);

  expect(dashboard.widgets.value.map((item) => item.id)).toEqual([1]);
  expect(dashboard.deleted.value).toBeUndefined();
});

it('reloads its widgets once elements are saved, after any open settings close', async () => {
  mount([widget(1), widget(2)]);
  dashboard.settingsToggled(2, true);

  broadcast({event: 'saveElement', id: 7});
  broadcast({event: 'saveElement', id: 8});
  await vi.runOnlyPendingTimersAsync();

  expect(state.reload).not.toHaveBeenCalled();

  dashboard.settingsToggled(2, false);

  expect(state.reload).toHaveBeenCalledOnce();
  expect(state.reload).toHaveBeenCalledWith({only: ['widgets']});

  broadcast({event: 'saveElement', id: 7});
  broadcast({event: 'saveElement', id: 8});
  await vi.runOnlyPendingTimersAsync();

  expect(state.reload).toHaveBeenCalledTimes(2);
});

it('sets aside widgets reloaded while settings are open, and reloads them once they close', async () => {
  const props = mount([widget(1), widget(2)]);
  dashboard.settingsToggled(2, true);

  props.widgets = [{...widget(1), data: {entries: []}}, widget(2)];
  await nextTick();

  expect(dashboard.widgets.value[0]!.data).toBeNull();
  expect(state.reload).not.toHaveBeenCalled();

  dashboard.settingsToggled(2, false);

  expect(state.reload).toHaveBeenCalledWith({only: ['widgets']});
});

it('shows another tab’s widgets while settings are open, keeping new widgets being filled in', async () => {
  const props = mount([widget(1), widget(2), widget(-1)]);
  dashboard.settingsToggled(2, true);

  props.selectedTab = 'news';
  props.widgets = [widget(5)];
  await nextTick();

  expect(dashboard.widgets.value.map(({id}) => id)).toEqual([5, -1]);
});

it('doesn’t reload a page it’s left with settings open after elements were saved', async () => {
  mount([widget(1), widget(2)]);
  dashboard.settingsToggled(2, true);
  broadcast({event: 'saveElement', id: 7});
  await vi.runOnlyPendingTimersAsync();

  app.unmount();
  await Promise.resolve();

  expect(state.reload).not.toHaveBeenCalled();
});

it('keeps focus in a widget that remounts when it’s reloaded', async () => {
  const props = mount([widget(1), widget(2)]);
  await nextTick();
  host.querySelectorAll<HTMLElement>('a')[1]!.focus();

  props.widgets = [widget(1), {...widget(2), data: {entries: []}}];
  await nextTick();

  expect(document.activeElement?.textContent).toBe('Widget 2');
});

it('leaves focus alone when reloaded widgets come in another order', async () => {
  const props = mount([widget(1), widget(2), widget(3)]);
  await nextTick();
  host.querySelectorAll<HTMLElement>('a')[1]!.focus();

  props.widgets = [{...widget(2), data: {entries: []}}, widget(1), widget(3)];
  await nextTick();

  expect(document.activeElement).toBe(document.body);
});

it('keeps focus in a widget whose content comes in after it remounts', async () => {
  const props = mount([widget(1), widget(2), widget(3)]);
  await nextTick();
  host.querySelectorAll<HTMLElement>('a')[1]!.focus();

  props.widgets = [widget(1), {...widget(2), data: {later: true}}, widget(3)];
  await nextTick();

  expect(document.activeElement).toBe(document.body);

  const link = document.createElement('a');
  link.href = '#';
  link.textContent = 'Widget 2';
  host.querySelector('[data-id="2"] > div')!.append(link);
  await Promise.resolve();

  expect(document.activeElement).toBe(link);
});
