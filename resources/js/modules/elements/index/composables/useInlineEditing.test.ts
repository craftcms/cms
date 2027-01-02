import {ref, type VNode} from 'vue';
import {useCraftTable} from '@/common/table/craftTable';
import {createCraftColumnHelper} from '@/common/table/createCraftColumnHelper';
import {afterEach, describe, expect, it, vi, beforeEach} from 'vite-plus/test';
import type {InlineAttributeUiHost} from '@/modules/ui/inline-attribute-ui-host';
import {
  useInlineEditing,
  type InlineEditableRow,
  type InlineEditingSaveResult,
} from './useInlineEditing';

const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', () => ({confirmInDialog}));

const messages = vi.hoisted(() => ({
  showError: vi.fn(),
  showNotice: vi.fn(),
  showSuccess: vi.fn(),
}));
vi.mock('@/modules/messages/messages', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ...messages,
}));
beforeEach(() => {
  Object.values(messages).forEach((fn) => fn.mockReset());
});

describe('useInlineEditing', () => {
  let container: HTMLElement | undefined;

  afterEach(() => {
    container?.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  function setup(
    save?: (body: URLSearchParams) => Promise<InlineEditingSaveResult | false>,
    inputId = 11
  ) {
    const saveInline = save ?? vi.fn(async () => ({message: 'Changes saved.'}));
    container = document.createElement('div');
    container.innerHTML = `
      <div data-inline-id="11">
        <craft-inline-attribute-ui>
          <input name="inline[element-${inputId}][title]" value="Original">
        </craft-inline-attribute-ui>
      </div>
    `;
    document.body.append(container);
    const host = container.querySelector<InlineAttributeUiHost>(
      'craft-inline-attribute-ui'
    )!;
    Object.assign(host, {
      ready: Promise.resolve(),
      focusFirst: vi.fn(() => false),
      canSubmit: vi.fn(() => true),
      errors: {},
    });
    const load = vi.fn(async () => {});
    vi.stubGlobal('Craft', {cp: {}});
    const state = useInlineEditing<InlineEditableRow>({
      container: ref(container),
      editableRows: [
        {
          id: 11,
          title: 'Original',
          ...(inputId !== 11 ? {inlineInputId: inputId} : {}),
          inlineInputHtml: {
            title: `<input name="inline[element-${inputId}][title]" value="Original">`,
          },
        },
      ],
      busy: false,
      loading: false,
      load,
      save: saveInline,
    });

    return {
      state,
      load,
      save: saveInline,
      host,
      input: container.querySelector<HTMLInputElement>('input')!,
    };
  }

  // A draft's ID column shows its canonical ID, which the row sends in `cells`
  // since its own `id` is the draft's.
  it('renders cells without inline inputs through their column', async () => {
    const {state} = setup();
    await state.start();
    const columnHelper = createCraftColumnHelper<InlineEditableRow>();
    const table = useCraftTable<InlineEditableRow>({
      data: [{id: 11, title: 'Original', cells: {id: '7'}}],
      columns: [
        columnHelper.html(
          (row) => (row.cells as Record<string, string>).id ?? row.id,
          {id: 'id', header: 'ID'}
        ),
      ],
    });
    const vnode = state.renderCell(
      table.getRowModel().rows[0]!.getVisibleCells()[0]!.getContext(),
      false
    );
    const [renderer] = vnode.children as VNode[];

    expect(renderer!.props!.html).toBe('7');
  });

  it('closes without a request when no inputs changed', async () => {
    const {state, save} = setup();
    await state.start();

    await state.save();

    expect(save).not.toHaveBeenCalled();
    expect(state.editingIds.value).toEqual([]);
    expect(messages.showNotice).toHaveBeenCalledWith('No changes to save.');
  });

  it('keeps values and maps validation errors back to their form host', async () => {
    const save = vi.fn(async () => ({
      errors: {11: {title: ['Title is not allowed.']}},
    }));
    const {state, input, host} = setup(save);
    await state.start();
    input.value = 'Edited';

    await state.save();

    expect(state.editingIds.value).toEqual([11]);
    expect(state.errors.value).toEqual({
      11: {title: ['Title is not allowed.']},
    });
    expect(host.errors).toEqual({title: ['Title is not allowed.']});
    expect(input.value).toBe('Edited');
  });

  // A provisional draft's row has its canonical element's ID, but its inputs are named after the draft
  it('saves a row whose inputs are named after a provisional draft', async () => {
    const save = vi.fn(async (_body: URLSearchParams) => ({
      message: 'Changes saved.',
    }));
    const {state, input} = setup(save, 20);
    await state.start();
    input.value = 'Edited';

    await state.save();

    expect(save).toHaveBeenCalledOnce();
    const body = save.mock.calls[0]![0];
    expect(body.get('inline[element-20][title]')).toBe('Edited');
    expect(body.getAll('modifiedDeltaNames[]')).toEqual(['inline[element-20]']);
  });

  it('requires confirmation before discarding changed inputs', async () => {
    const {state, input} = setup();
    await state.start();
    input.value = 'Edited';
    confirmInDialog.mockResolvedValueOnce(false).mockResolvedValueOnce(true);

    await state.cancel();
    expect(state.editingIds.value).toEqual([11]);

    await state.cancel();
    expect(state.editingIds.value).toEqual([]);
    expect(confirmInDialog).toHaveBeenCalledTimes(2);
  });

  it('saves with Enter and Ctrl+S but leaves plain textarea Enter alone', async () => {
    const {state, input, save} = setup();
    await state.start();
    input.value = 'Edited';

    const textarea = document.createElement('textarea');
    container!.append(textarea);
    const textareaEnter = new KeyboardEvent('keydown', {
      key: 'Enter',
      bubbles: true,
      cancelable: true,
    });
    Object.defineProperty(textareaEnter, 'target', {value: textarea});
    state.onKeydown(textareaEnter);
    expect(textareaEnter.defaultPrevented).toBe(false);

    const saveShortcut = new KeyboardEvent('keydown', {
      key: 's',
      ctrlKey: true,
      bubbles: true,
      cancelable: true,
    });
    Object.defineProperty(saveShortcut, 'target', {value: input});
    state.onKeydown(saveShortcut);
    await vi.waitFor(() => expect(save).toHaveBeenCalledOnce());

    expect(saveShortcut.defaultPrevented).toBe(true);
  });

  it('stops starting when the index is removed while its inputs load', async () => {
    const containerRef = ref<HTMLElement | null>(document.createElement('div'));
    const state = useInlineEditing<InlineEditableRow>({
      container: containerRef,
      editableRows: [{id: 11, title: 'Original', inlineInputHtml: {title: ''}}],
      busy: false,
      loading: false,
      load: async () => {
        containerRef.value = null;
      },
      save: vi.fn(),
    });

    await expect(state.start()).resolves.toBeUndefined();
    expect(state.editingIds.value).toEqual([]);
  });
});
