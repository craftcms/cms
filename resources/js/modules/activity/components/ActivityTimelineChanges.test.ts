import {createApp, h, nextTick} from 'vue';
import {afterEach, expect, it} from 'vite-plus/test';
import ActivityTimelineChanges from './ActivityTimelineChanges.vue';

const container = document.createElement('div');
let app: ReturnType<typeof createApp>;

afterEach(() => {
  app.unmount();
  container.remove();
});

it('starts a short change list collapsed', async () => {
  document.body.append(container);
  app = createApp({
    render: () =>
      h(ActivityTimelineChanges, {
        changes: [{label: 'Title', old: 'Before', new: 'After'}],
      }),
  });
  app.mount(container);
  await nextTick();

  const card = container.querySelector('craft-card')!;

  expect(card.hasAttribute('collapsible')).toBe(true);
  expect(card.hasAttribute('collapsed')).toBe(true);
});
