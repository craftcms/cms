import {createApp} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import DeleteButton from './DeleteButton.vue';

const visit = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', () => ({router: {visit}}));
const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', () => ({confirmInDialog}));

/** Clicks the button and lets the confirm dialog's answer arrive. */
async function press(button: HTMLElement): Promise<void> {
  button.click();
  await new Promise((resolve) => setTimeout(resolve));
}

const container = document.createElement('div');
let app: ReturnType<typeof createApp>;

afterEach(() => {
  app.unmount();
  container.replaceChildren();
  visit.mockClear();
  confirmInDialog.mockReset();
});

it('emits clicks only after confirmation', async () => {
  confirmInDialog.mockResolvedValue(false);
  const onClick = vi.fn();
  app = createApp(DeleteButton, {
    confirm: 'Delete this item?',
    label: 'Delete Socks',
    onClick,
  });
  app.mount(container);

  const button = container.querySelector('craft-button');
  if (!button) throw new Error('Expected a delete button.');

  await press(button);
  expect(confirmInDialog).toHaveBeenCalledWith({
    label: 'Delete Socks',
    message: 'Delete this item?',
    confirmLabel: 'Delete',
  });
  expect(onClick).not.toHaveBeenCalled();

  confirmInDialog.mockResolvedValue(true);
  await press(button);
  expect(onClick).toHaveBeenCalledOnce();
});

it('visits its action once confirmed, as a DELETE or with the route’s method', async () => {
  confirmInDialog.mockResolvedValue(false);
  const optimistic = () => ({});
  app = createApp(DeleteButton, {
    confirm: 'Delete this item?',
    action: '/admin/widgets/1',
    options: {optimistic},
  });
  app.mount(container);
  const button = container.querySelector('craft-button') as HTMLElement;

  await press(button);
  expect(visit).not.toHaveBeenCalled();

  confirmInDialog.mockResolvedValue(true);
  await press(button);
  expect(visit).toHaveBeenCalledWith(
    '/admin/widgets/1',
    expect.objectContaining({method: 'delete', optimistic})
  );

  app.unmount();
  const route = {url: '/admin/widgets/1/archive', method: 'post' as const};
  app = createApp(DeleteButton, {action: route});
  app.mount(container);
  await press(container.querySelector('craft-button') as HTMLElement);
  expect(visit).toHaveBeenLastCalledWith(
    route,
    expect.objectContaining({method: 'post'})
  );
});
