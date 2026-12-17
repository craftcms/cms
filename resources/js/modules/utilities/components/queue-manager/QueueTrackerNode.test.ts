import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, reactive, type App} from 'vue';
import {SlideoutControllerKey} from '@/common/slideouts/types';
import {Queue} from '@/common/types/keys';
import QueueTrackerNode from './QueueTrackerNode.vue';

const {reload} = vi.hoisted(() => ({reload: vi.fn()}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  router: {reload},
}));

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  reload.mockReset();
  flags.hasReservedJobs = false;
  flags.hasWaitingJobs = false;
});

const flags = reactive({hasReservedJobs: false, hasWaitingJobs: false});

async function mount(slideout?: object) {
  const queue = Object.assign(new EventTarget(), {
    startTracking: vi.fn(),
    runQueue: vi.fn(),
  });
  app = createApp({
    render: () =>
      h(QueueTrackerNode, {
        node: {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\QueueTracker',
          component: 'craft:queue-tracker',
          uid: 'tracker',
          props: {...flags},
        },
      }),
  });
  app.provide(Queue, queue as any);
  if (slideout) {
    app.provide(SlideoutControllerKey, slideout as any);
  }
  app.mount(document.createElement('div'));
  await nextTick();

  return queue;
}

it('reloads the page’s screen when a job updates', async () => {
  const queue = await mount();

  queue.dispatchEvent(new Event('job-update'));

  expect(reload).toHaveBeenCalledWith({
    only: ['ui', 'title', 'crumbs', 'toolbarHtml'],
  });
});

it('reloads the slideout’s screen in place when a job updates in one', async () => {
  const panel = {
    instance: {containerId: 'slideout-1'},
    reload: vi.fn().mockResolvedValue(undefined),
  };
  const queue = await mount(panel);

  queue.dispatchEvent(new Event('job-update'));

  expect(panel.reload).toHaveBeenCalledWith({preserveState: true});
  expect(reload).not.toHaveBeenCalled();
});

it('starts tracking when a reload brings jobs that are running', async () => {
  const queue = await mount();
  expect(queue.startTracking).not.toHaveBeenCalled();

  flags.hasReservedJobs = true;
  await nextTick();

  expect(queue.startTracking).toHaveBeenCalledTimes(1);
  expect(queue.runQueue).not.toHaveBeenCalled();
});

it('runs the queue when a reload brings waiting jobs', async () => {
  const queue = await mount();

  flags.hasWaitingJobs = true;
  await nextTick();

  expect(queue.runQueue).toHaveBeenCalledTimes(1);
});

it('shares one slideout reload, plus one after it, between rapid job updates', async () => {
  let finish!: () => void;
  const panel = {
    instance: {containerId: 'slideout-1'},
    reload: vi
      .fn()
      .mockReturnValueOnce(new Promise<void>((resolve) => (finish = resolve)))
      .mockResolvedValue(undefined),
  };
  const queue = await mount(panel);

  for (let i = 0; i < 5; i++) {
    queue.dispatchEvent(new Event('job-update'));
  }
  expect(panel.reload).toHaveBeenCalledOnce();

  finish();
  await vi.waitFor(() => expect(panel.reload).toHaveBeenCalledTimes(2));
  await new Promise((resolve) => setTimeout(resolve));
  expect(panel.reload).toHaveBeenCalledTimes(2);
});
