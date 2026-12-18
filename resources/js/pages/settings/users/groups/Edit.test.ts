import {createApp, defineComponent, h} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import type {ActionItemButton} from '@/common/types';
import type {UiPayload} from '@/modules/ui/types';
import Edit from './Edit.vue';

const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', () => ({confirmInDialog}));

const state = vi.hoisted(() => ({
  layoutProps: {} as Record<string, unknown>,
  delete: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal()),
  usePage: () => ({props: {}}),
  useForm: () => {
    const form = {
      errors: {},
      hasErrors: false,
      data: () => ({}),
      defaults: vi.fn(),
      clearErrors: vi.fn(() => form),
      transform: vi.fn(() => form),
    };

    return form;
  },
  // Inertia merges each call into the layout's props, so a later call
  // replaces the keys it sets.
  setLayoutProps: (props: Record<string, unknown>) =>
    Object.assign(state.layoutProps, props),
  router: {delete: state.delete, on: () => () => {}},
}));

vi.mock('@/modules/ui/UiRenderer.vue', () => ({
  default: defineComponent({setup: () => () => h('div')}),
}));

const ui: UiPayload = {
  scope: [],
  refreshable: false,
  nodes: [],
  values: {},
  errors: [],
  globalErrors: [],
};

let app: ReturnType<typeof createApp>;

afterEach(() => {
  app.unmount();
  vi.unstubAllGlobals();
});

it('offers the delete action in the Save menu', async () => {
  confirmInDialog.mockResolvedValue(true);
  app = createApp(() =>
    h(Edit, {
      ui,
      submit: {method: 'post', url: '/actions/user-groups/save'},
      deleteAction: {
        label: 'Delete group',
        confirm: 'Are you sure?',
        url: '/actions/user-groups/1',
      },
    })
  );
  app.mount(document.createElement('div'));

  const formActions = state.layoutProps.formActions as ActionItemButton[];
  const deleteItem = formActions.find((item) => item.label === 'Delete group');

  expect(deleteItem?.variant).toBe('danger');
  deleteItem?.onClick?.(new MouseEvent('click'));
  expect(confirmInDialog).toHaveBeenCalledWith({
    label: 'Delete group',
    message: 'Are you sure?',
    confirmLabel: 'Delete',
  });
  await vi.waitFor(() =>
    expect(state.delete).toHaveBeenCalledWith('/actions/user-groups/1')
  );
});
