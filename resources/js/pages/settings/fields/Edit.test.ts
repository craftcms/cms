import {createApp, defineComponent, h, nextTick} from 'vue';
import {setIconResolver} from '@craftcms/ui/utilities/icons';
import {nothing} from 'lit';
import {afterEach, beforeAll, beforeEach, expect, it, vi} from 'vite-plus/test';
import type {UiChange, UiPayload} from '@/modules/ui/types';
import {DetailsScreen} from '@/test/DetailsScreen';
import Edit from './Edit.vue';

beforeAll(() => setIconResolver(() => nothing));

const state = vi.hoisted<{
  uiProps: ReturnType<
    typeof vi.fn<(props: {formActions: Array<{onClick: () => void}>}) => void>
  >;
  save: ReturnType<typeof vi.fn>;
  setValue: ReturnType<typeof vi.fn>;
  change?: (change: UiChange, values: UiPayload['values']) => void;
}>(() => ({
  uiProps: vi.fn(),
  save: vi.fn(),
  setValue: vi.fn(),
  change: undefined,
}));

vi.mock('@/common/components/DynamicHtmlRenderer.vue', () => ({
  default: defineComponent({
    props: {html: String},
    setup: (props) => () => h('div', {class: 'details-html'}, props.html),
  }),
}));

vi.mock('@/pages/Ui.vue', () => ({
  default: defineComponent({
    emits: ['change'],
    props: ['formActions'],
    setup: (props, {emit, expose}) => {
      state.change = (change, values) => emit('change', change, values);
      state.uiProps({
        formActions: props.formActions,
      });
      expose({save: state.save, setValue: state.setValue});

      return () => h('div');
    },
  }),
}));

const ui: UiPayload = {
  scope: [],
  refreshable: true,
  nodes: [],
  values: {type: 'OldField', translationMethod: 'custom'},
  errors: [],
  globalErrors: [],
};

let app: ReturnType<typeof createApp>;
let container: HTMLElement;

beforeEach(() => {
  state.uiProps.mockClear();
  state.save.mockReset();
  state.setValue.mockReset();
  state.change = undefined;
  container = document.createElement('div');
  document.body.append(container);
});

afterEach(() => {
  app.unmount();
  container.remove();
});

function mount(details: string | null = null): void {
  app = createApp({
    render: () =>
      h(DetailsScreen, () =>
        h(Edit, {
          ui,
          submit: {method: 'post', url: '/actions/fields/store'},
          refreshUrl: '/actions/fields/render-ui',
          supportedTranslationMethods: {
            OldField: ['none', 'custom'],
            NewField: ['none'],
          },
          sensitiveFieldTypes: ['NewField'],
          supportedExportMasks: {
            OldField: ['remove', 'redact', 'hash'],
            NewField: ['remove'],
          },
          details,
        })
      ),
  });
  app.mount(container);
}

it('selects a supported translation method when the field type changes', async () => {
  mount();
  await nextTick();

  state.change!(
    {kind: 'discrete', path: ['type']},
    {type: 'NewField', translationMethod: 'custom'}
  );

  expect(state.setValue).toHaveBeenCalledWith(
    ['translationMethod'],
    'none',
    'discrete'
  );
});

it('resets “Export Method” when the new field type doesn’t offer it', async () => {
  mount();
  await nextTick();

  state.change!(
    {kind: 'discrete', path: ['type']},
    {
      fieldId: 1,
      type: 'NewField',
      translationMethod: 'none',
      exportMask: 'hash',
    }
  );

  expect(state.setValue).toHaveBeenCalledWith(
    ['exportMask'],
    'remove',
    'discrete'
  );
});

it('turns on the sensitive switch when a new field’s type is sensitive by default', async () => {
  mount();
  await nextTick();

  state.change!(
    {kind: 'discrete', path: ['type']},
    {type: 'NewField', translationMethod: 'none', exportMask: 'remove'}
  );
  state.change!(
    {kind: 'discrete', path: ['type']},
    {type: 'OldField', translationMethod: 'none', exportMask: 'remove'}
  );

  expect(state.setValue).toHaveBeenNthCalledWith(
    1,
    ['sensitive'],
    true,
    'discrete'
  );
  expect(state.setValue).toHaveBeenNthCalledWith(
    2,
    ['sensitive'],
    false,
    'discrete'
  );
});

it('keeps an existing field’s sensitive switch when its type changes', async () => {
  mount();
  await nextTick();

  state.change!(
    {kind: 'discrete', path: ['type']},
    {fieldId: 1, type: 'NewField', translationMethod: 'none'}
  );

  expect(state.setValue).not.toHaveBeenCalledWith(
    ['sensitive'],
    expect.anything(),
    expect.anything()
  );
});

it('saves and starts another field from the ui action', async () => {
  mount();
  await nextTick();

  state.uiProps.mock.calls[0]![0].formActions[0]!.onClick();

  expect(state.save).toHaveBeenCalledWith({
    data: {addAnother: 1},
    preserveState: false,
  });
});

it('shows the field’s details in an Info panel', async () => {
  mount('<dl>ID 1</dl>');
  await vi.waitFor(() =>
    expect(container.querySelector('craft-disclosure')).not.toBeNull()
  );

  expect(container.querySelector('craft-disclosure > button')?.id).toBe(
    'details-panel-info'
  );
  expect(container.querySelector('.details-html')?.textContent).toBe(
    '<dl>ID 1</dl>'
  );
});

it('omits the details column for a new field', async () => {
  mount();
  await nextTick();

  expect(container.querySelector('craft-disclosure')).toBeNull();
});
