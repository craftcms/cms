import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, reactive} from 'vue';
import meta, {Types, type NotificationArgs} from './Notifications.stories';

vi.mock('@craftcms/ui/utilities/translate', () => ({
  t: (message: string) => message,
}));

afterEach(() => {
  document.body.innerHTML = '';
  delete (window as {Craft?: unknown}).Craft;
});

it('applies changed controls without remounting the story', async () => {
  // Storybook updates the args in place rather than remounting the story
  const args = reactive<NotificationArgs>({...meta.args});
  const canvas = document.createElement('div');
  document.body.append(canvas);
  const app = createApp({
    setup: () => () => h(Types.render!(args, {} as never) as never),
  });
  app.mount(canvas);
  await nextTick();

  args.position = 'start-end';
  args.duration = 2000;
  await nextTick();

  expect(canvas.querySelector('cp-messages')?.getAttribute('position')).toBe(
    'start-end'
  );
  expect(window.Craft).toMatchObject({
    notificationPosition: 'start-end',
    notificationDuration: 2000,
  });
  app.unmount();
});
