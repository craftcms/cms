import {createApp, h, nextTick, ref} from 'vue';
import {setImmediate as flushPromises} from 'node:timers/promises';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {ConfigService} from '@craftcms/ui/services/Config';
import '@craftcms/ui/components/checkbox/checkbox';
import type {UiControlPayload} from './types';
import {broadcast} from '@/common/craft/broadcast';
import {provideUiPreview} from './uiPreview';

const stub = vi.hoisted(() => {
  const show = vi.fn(async () => {});
  const destroy = vi.fn();
  const createElementSelectorModal = vi.fn(
    async (_elementType: string, settings: Record<string, any>) => ({
      settings,
      show,
      destroy,
      on: vi.fn(),
    })
  );

  const openSlideout = vi.fn(async () => null);
  const post = vi.fn(
    async (
      _action: string,
      _body: Record<string, unknown>
    ): Promise<{
      data: {
        elements: Array<{
          id: number;
          label: string;
          edited?: boolean;
          siteId?: number;
        }>;
      };
    }> => ({
      data: {elements: []},
    })
  );

  return {
    show,
    destroy,
    createElementSelectorModal,
    openSlideout,
    post,
    copy: null as ((elementInfo: unknown[]) => void) | null,
    copyElements: vi.fn(),
    clearCopiedElements: vi.fn(),
  };
});

vi.mock('@/modules/elements/clipboard', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  copyElements: stub.copyElements,
  clearCopiedElements: stub.clearCopiedElements,
  getCopiedElements: () => [],
  onCopiedElementsChange: (callback: (elementInfo: unknown[]) => void) => {
    stub.copy = callback;
    return () => {};
  },
}));

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/ui')>()),
  actionClient: {post: stub.post},
}));

vi.mock('@/common/slideouts', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/common/slideouts')>()),
  openSlideout: stub.openSlideout,
}));

// The control opens the selector itself now. The real factory mounts a second
// Vue app and pulls in the whole element index, so the seam it is driven
// through is what gets stubbed.
vi.mock(
  '@/modules/element-selector-modal/create-element-selector-modal',
  () => ({
    createElementSelectorModal: stub.createElementSelectorModal,
  })
);

/** Sets a `craft-checkbox` the way a user would, ending with its `change`. */
function toggleCheckbox(box: Element, checked: boolean): void {
  const input = box.querySelector('input')!;
  input.checked = checked;
  input.dispatchEvent(new Event('change', {bubbles: true}));
}

// `<craft-element-select-input>` is now an inert wrapper — the control renders
// its own chips and drives its own modal — so an empty custom element is a
// faithful stand-in for it.
if (!customElements.get('craft-element-select-input')) {
  customElements.define(
    'craft-element-select-input',
    class extends HTMLElement {}
  );
}

// Imported after the mock so the component picks it up.
const {default: ElementSelectControl} =
  await import('./ElementSelectControl.vue');

function control(props: Record<string, unknown> = {}): UiControlPayload<any> {
  return {
    type: 'CraftCms\\Cms\\Ui\\Controls\\ElementSelect',
    component: 'craft:element-select',
    props: {
      elementType: 'CraftCms\\Cms\\Elements\\Entry',
      customElement: 'craft-element-select-input',
      elements: [{id: 5, label: 'Some entry'}],
      sources: null,
      criteria: {},
      selectionLabel: 'Add an entry',
      limit: null,
      showSiteMenu: false,
      viewMode: 'list',
      ...props,
    },
    path: ['related'],
    mode: 'editable',
    deltaGroup: ['related'],
  } as UiControlPayload<any>;
}

/** Menu labels, with separators spelled out so the grouping is visible. */
/**
 * The menus are rendered by Vue into the element's `content` slot rather than
 * built by `craft-action-menu` from a descriptor array, so these read the items
 * a user would actually see.
 */
function actionLabels(menu: Element | null | undefined): string[] {
  return [...(menu?.querySelectorAll('craft-action-item, hr') ?? [])].map(
    (item) => (item.tagName === 'HR' ? '---' : (item.textContent?.trim() ?? ''))
  );
}

function menuItem(menu: Element, label: string): HTMLElement {
  const item = [
    ...menu.querySelectorAll<HTMLElement>('craft-action-item'),
  ].find((candidate) => candidate.textContent?.trim() === label);

  if (!item) {
    throw new Error(
      `Expected a ${label} item, found: ${actionLabels(menu).join(', ')}`
    );
  }

  return item;
}

describe('ElementSelectControl', () => {
  let app: ReturnType<typeof createApp> | undefined;
  let container: HTMLElement | undefined;

  beforeEach(() => {
    // The menu items' `<craft-icon>`s fetch their SVGs; left in flight they're
    // aborted at teardown and reported as unhandled errors.
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<svg></svg>'))
    );
    ConfigService.getInstance().initialize({
      elementTypeNames: {
        'CraftCms\\Cms\\Elements\\Entry': [
          'Entry',
          'Entries',
          'entry',
          'entries',
        ],
      },
    });
    vi.stubGlobal('Craft', {siteId: 1});
  });

  afterEach(() => {
    app?.unmount();
    container?.remove();
    vi.unstubAllGlobals();
    stub.createElementSelectorModal.mockClear();
    stub.show.mockClear();
    stub.destroy.mockClear();
    stub.openSlideout.mockClear();
    stub.copy?.([]);
    stub.clearCopiedElements.mockClear();
    stub.copyElements.mockClear();
    ConfigService.resetInstance();
    stub.post.mockReset();
    stub.post.mockResolvedValue({data: {elements: []}});
  });

  let updates: Array<number[] | number | null>;

  async function mount(
    options: {
      props?: Record<string, unknown>;
      editable?: boolean;
      value?: number[] | number | null;
      preview?: boolean;
    } = {}
  ): Promise<HTMLElement> {
    updates = [];
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      setup: () => {
        if (options.preview) {
          provideUiPreview();
        }
      },
      render: () =>
        h(ElementSelectControl, {
          control: control(options.props),
          value: options.value === undefined ? [5] : options.value,
          editable: options.editable ?? true,
          'onUpdate:value': (value: number[] | number | null) =>
            updates.push(value),
        }),
    });
    app.mount(container);
    // The upload button loads on demand.
    await vi.dynamicImportSettled();
    await nextTick();

    return container;
  }

  /**
   * `openSelector` reaches the factory through a dynamic `import()`, so the
   * call lands a few microtasks after the click rather than on `nextTick`.
   */
  async function flushSelector(): Promise<void> {
    await vi.dynamicImportSettled();
    await nextTick();
    expect(stub.createElementSelectorModal).toHaveBeenCalled();
  }

  async function saveElement(id: number): Promise<void> {
    vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
    try {
      broadcast({event: 'saveElement', id});
      await vi.runOnlyPendingTimersAsync();
      await nextTick();
    } finally {
      vi.useRealTimers();
    }
  }

  function menus(root: HTMLElement): any[] {
    return [
      ...root.querySelectorAll('craft-chip [slot="suffix"] craft-action-menu'),
    ];
  }

  describe('pasting', () => {
    const entryType = 'CraftCms\\Cms\\Elements\\Entry';

    function pasteButton(root: HTMLElement): HTMLElement | null {
      return root.querySelector('[data-element-select-paste]');
    }

    async function copy(
      root: HTMLElement,
      elementInfo: unknown[]
    ): Promise<void> {
      stub.copy?.(elementInfo);
      await flushPromises();
      expect(stub.post.mock.calls.length > 0 || elementInfo.length === 0).toBe(
        true
      );
      await nextTick();
    }

    it('offers to paste the copied elements the server says the field can relate, and appends them', async () => {
      stub.post.mockResolvedValue({
        data: {elements: [{id: 7, label: 'Copied entry'}]},
      });
      const root = await mount({
        props: {sources: ['section:abc'], viewMode: 'list'},
      });

      await copy(root, [{type: entryType, id: 7, siteId: 1}]);

      expect(stub.post).toHaveBeenCalledWith(
        'element-selects/pasteable',
        expect.objectContaining({
          elementType: entryType,
          sources: ['section:abc'],
          siteId: 1,
          elementIds: [7],
        }),
        expect.anything()
      );
      expect(pasteButton(root)?.textContent?.trim()).toBe('Paste entry');

      pasteButton(root)!.click();
      await nextTick();

      expect(updates.at(-1)).toEqual([5, 7]);
      expect(stub.clearCopiedElements).toHaveBeenCalledOnce();
    });

    it('moves focus to the pasted element, without scrolling to it', async () => {
      stub.post.mockResolvedValue({
        data: {elements: [{id: 7, label: 'Copied entry'}]},
      });
      const value = ref<number[] | number | null>([5]);
      container = document.createElement('div');
      document.body.append(container);
      app = createApp({
        render: () =>
          h(ElementSelectControl, {
            control: control({viewMode: 'thumbs'}),
            value: value.value,
            editable: true,
            'onUpdate:value': (next: number[] | number | null) => {
              value.value = next;
            },
          }),
      });
      app.mount(container);
      await nextTick();
      const focus = vi.spyOn(HTMLElement.prototype, 'focus');

      await copy(container, [{type: entryType, id: 7}]);
      pasteButton(container)!.click();

      await vi.waitFor(() =>
        expect(document.activeElement?.getAttribute('data-id')).toBe('7')
      );
      expect(focus).toHaveBeenCalledWith({preventScroll: true});
      focus.mockRestore();
    });

    it('only asks about copied elements of its type that aren’t drafts or revisions', async () => {
      const root = await mount();

      await copy(root, [
        {type: 'CraftCms\\Cms\\Elements\\Asset', id: 8},
        {type: entryType, id: 9, draftId: 3},
        {type: entryType, id: 10, revisionId: 4},
        {type: entryType, id: 11},
      ]);

      expect(stub.post.mock.calls.at(-1)?.[1]).toMatchObject({
        elementIds: [11],
      });
    });

    it('offers nothing to paste that’s already related', async () => {
      stub.post.mockResolvedValue({
        data: {elements: [{id: 5, label: 'Some entry'}]},
      });
      const root = await mount();

      await copy(root, [{type: entryType, id: 5}]);

      expect(pasteButton(root)).toBeNull();
    });

    it('pastes no more than the field’s limit allows', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {id: 7, label: 'Seven'},
            {id: 8, label: 'Eight'},
          ],
        },
      });
      const root = await mount({props: {limit: 2}});

      await copy(root, [
        {type: entryType, id: 7},
        {type: entryType, id: 8},
      ]);
      expect(pasteButton(root)?.textContent?.trim()).toBe('Paste entries');

      pasteButton(root)!.click();
      await nextTick();

      expect(updates.at(-1)).toEqual([5, 7]);
    });

    it('offers no paste on a read-only field', async () => {
      const root = await mount({editable: false});

      stub.copy?.([{type: entryType, id: 7}]);
      await flushPromises();
      await nextTick();

      expect(stub.post).not.toHaveBeenCalled();
      expect(pasteButton(root)).toBeNull();
    });
  });

  it('renders empty when it is handed its empty value', async () => {
    // A relation nested in a Matrix block resolves its path to undefined for a
    // beat after the server mints that block. `controlValueAt()` stands the
    // Control's own empty value in at the render boundary, so what arrives here
    // is an empty list rather than nothing — see `Control::emptyValue()`.
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(ElementSelectControl, {
          control: control(),
          value: [],
          editable: true,
        } as never),
    });

    expect(() => app!.mount(container!)).not.toThrow();
    await nextTick();

    expect(container.querySelectorAll('craft-chip')).toHaveLength(0);
  });

  it('renders scalar values with a scalar input name', async () => {
    const root = await mount({props: {single: true, limit: 1}, value: 5});

    expect(root.querySelectorAll('craft-chip')).toHaveLength(1);
    expect(root.querySelector<HTMLInputElement>('craft-chip input')?.name).toBe(
      'related'
    );
    expect(
      root.querySelector<HTMLInputElement>('craft-chip input')?.value
    ).toBe('5');
    expect(addButton(root)).toBeNull();
  });

  it('emits a scalar ID when selecting one element', async () => {
    const root = await mount({props: {single: true, limit: 1}, value: null});
    addButton(root)!.click();
    await flushSelector();

    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    expect(settings.multiSelect).toBe(false);
    settings.onSelect([{id: 9, label: 'Replacement', siteId: 1}]);

    expect(updates).toEqual([9]);
  });

  it('evaluates the selection condition against the reference element', async () => {
    const root = await mount({
      props: {
        selectionCondition: {class: 'EntryCondition'},
        referenceElement: {
          referenceElementId: 12,
          referenceElementOwnerId: 3,
          referenceElementSiteId: 2,
        },
      },
    });
    addButton(root)!.click();
    await flushSelector();

    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    expect(settings).toMatchObject({
      condition: {class: 'EntryCondition'},
      referenceElementId: 12,
      referenceElementOwnerId: 3,
      referenceElementSiteId: 2,
    });
  });

  it('clears a scalar selection to null', async () => {
    const root = await mount({props: {single: true, limit: 1}, value: 5});
    menuItem(menus(root)[0], 'Remove').click();

    expect(updates).toEqual([null]);
  });

  it('renders exactly one action menu per chip, with Replace and Remove', async () => {
    const root = await mount();

    expect(root.querySelectorAll('craft-chip')).toHaveLength(1);
    expect(menus(root)).toHaveLength(1);
    expect(actionLabels(menus(root)[0])).toEqual(['Replace', '---', 'Remove']);
  });

  it('removes the chip from the value', async () => {
    const root = await mount({value: [5, 6]});
    // Remove is the last item; it's `danger`, which sinks to the bottom.
    menuItem(menus(root)[0], 'Remove').click();

    expect(updates).toEqual([[6]]);
  });

  it('opens the selector to replace the chip, excluding the others', async () => {
    const root = await mount({value: [5, 6]});
    menuItem(menus(root)[0], 'Replace').click();
    await flushSelector();

    expect(stub.createElementSelectorModal).toHaveBeenCalled();
    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    // The element being replaced stays selectable; its siblings do not.
    expect(settings.disabledElementIds).toEqual([6]);
    expect(settings.multiSelect).toBe(false);
  });

  it('gives a full field’s Replace a chip to return focus to', async () => {
    const root = await mount({props: {limit: 2}, value: [5, 6]});
    menuItem(menus(root)[0], 'Replace').click();
    await flushSelector();

    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    // The drop zone can't take focus, so a slideout opened from the modal
    // would have nothing to return focus to once it closed.
    const target: HTMLElement = settings.triggerElement();
    expect(target.closest('[data-id]')?.getAttribute('data-id')).toBe('5');
  });

  it('appends what the selector returns', async () => {
    await mount({value: [5]});
    const button = container!.querySelector('[data-element-select-add]')!;

    (button as HTMLElement).click();
    await flushSelector();

    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    settings.onSelect([{id: 9, label: 'Another entry', siteId: 1}]);

    expect(updates).toEqual([[5, 9]]);
  });

  describe('search', () => {
    const search = {criteria: {sectionId: 3}, siteId: 2};
    const selectionCondition = {class: 'EntryCondition'};

    async function type(root: HTMLElement, query: string) {
      const input = root.querySelector<HTMLInputElement>('[role="combobox"]')!;

      input.focus();
      vi.useFakeTimers();
      input.value = query;
      input.dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
      await vi.advanceTimersByTimeAsync(300);
      vi.useRealTimers();
      await nextTick();

      return input;
    }

    function press(input: HTMLInputElement, key: string): void {
      input.dispatchEvent(new KeyboardEvent('keydown', {key, bubbles: true}));
    }

    it('lists already related elements as unavailable, skipping them to relate another', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {id: 5, title: 'Some entry', html: 'Some entry', exclude: true},
            {
              id: 9,
              title: 'Another entry',
              html: 'Another entry',
              exclude: false,
            },
          ],
          exactMatch: false,
        },
      } as never);
      const root = await mount({props: {search, selectionCondition}});

      const input = await type(root, 'entry');

      expect(stub.post.mock.calls[0]![0]).toContain('element-search/search');
      expect(stub.post.mock.calls[0]![1]).toMatchObject({
        search: 'entry',
        siteId: 2,
        criteria: {sectionId: 3},
        condition: selectionCondition,
        excludeIds: [5],
      });
      const options = [
        ...root.querySelectorAll('[role="listbox"] craft-option'),
      ];
      expect(
        options.map((option) => [
          option.textContent?.trim(),
          option.getAttribute('aria-disabled'),
        ])
      ).toEqual([
        ['Some entry', 'true'],
        ['Another entry', 'false'],
      ]);
      expect(input.getAttribute('aria-activedescendant')).toBe(options[1]!.id);

      press(input, 'ArrowDown');
      await nextTick();
      expect(input.getAttribute('aria-activedescendant')).toBe(options[1]!.id);

      (options[0] as HTMLElement).click();
      expect(updates).toEqual([]);

      press(input, 'Enter');

      expect(updates).toEqual([[5, 9]]);
    });

    it('offers no entry to create when an already related one matches exactly', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {id: 5, title: 'Some entry', html: 'Some entry', exclude: true},
          ],
          exactMatch: true,
        },
      } as never);
      const root = await mount({props: {search, createSection: 'posts'}});

      const input = await type(root, 'Some entry');

      expect(
        [...root.querySelectorAll('[role="listbox"] craft-option')].map(
          (option) => option.textContent?.trim()
        )
      ).toEqual(['Some entry']);
      expect(input.hasAttribute('aria-activedescendant')).toBe(false);

      press(input, 'Enter');
      await flushPromises();

      expect(updates).toEqual([]);
      expect(stub.post).toHaveBeenCalledOnce();
    });

    it('creates an entry from the query, and relates it once it’s saved', async () => {
      stub.post.mockImplementation(async (action: string) =>
        action.includes('entries/create')
          ? ({data: {entry: {id: 31, draftId: 7, title: 'Fresh'}}} as never)
          : ({data: {elements: [], exactMatch: false}} as never)
      );
      const root = await mount({props: {search, createSection: 'posts'}});

      const input = await type(root, 'Fresh');
      expect(
        root.querySelector('[role="listbox"] craft-option')?.textContent
      ).toMatch(/^\s*Create .+: Fresh$/);

      press(input, 'Enter');
      await flushPromises();

      expect(stub.post.mock.calls[1]![1]).toEqual({
        siteId: 2,
        section: 'posts',
        title: 'Fresh',
      });
      const [href, options] = stub.openSlideout.mock.calls[0] as unknown as [
        string,
        {onSaved: (result: object) => void},
      ];
      expect(href).toContain('draftId=7');

      options.onSaved({draft: true});
      // Deleting it from the slideout, through the deletion manager or its action.
      options.onSaved({});
      options.onSaved({
        data: {element: {title: 'Fresh', dateDeleted: '2026-11-13'}},
      });
      expect(updates).toEqual([]);

      options.onSaved({draft: false, data: {element: {title: 'Fresh'}}});
      expect(updates).toEqual([[5, 31]]);
    });

    it('offers no entry to create without a section to create it in', async () => {
      const root = await mount({props: {search}});

      await type(root, 'Fresh');

      expect(root.querySelector('[role="listbox"] craft-option')).toBeNull();
    });

    it('excludes the element being edited from the search and the selector', async () => {
      const root = await mount({props: {search, disabledElementIds: [77]}});

      await type(root, 'entry');
      root.querySelector<HTMLElement>('[data-element-select-add]')!.click();
      await flushSelector();

      expect(stub.post.mock.calls[0]![1]).toMatchObject({excludeIds: [5, 77]});
      expect(
        stub.createElementSelectorModal.mock.calls[0]![1].disabledElementIds
      ).toEqual([5, 77]);
    });

    it('doesn’t choose an earlier query’s result while the next search is pending', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {id: 9, title: 'Another', html: 'Another', exclude: false},
          ],
          exactMatch: false,
        },
      } as never);
      const root = await mount({props: {search}});
      const input = await type(root, 'Another');

      input.value = 'Something else';
      input.dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
      press(input, 'Enter');
      (
        root.querySelector('[role="listbox"] craft-option') as HTMLElement
      ).click();

      expect(updates).toEqual([]);
    });

    it('keeps Return from submitting the form when nothing can be chosen', async () => {
      const root = await mount({props: {search}});
      const input = await type(root, 'Nothing');
      const enter = new KeyboardEvent('keydown', {
        key: 'Enter',
        bubbles: true,
        cancelable: true,
      });

      input.dispatchEvent(enter);

      expect(enter.defaultPrevented).toBe(true);
    });

    it('leaves the arrow keys to an IME while it’s composing', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {id: 8, title: 'One', label: 'One', html: 'One', exclude: false},
            {id: 9, title: 'Two', label: 'Two', html: 'Two', exclude: false},
          ],
          exactMatch: false,
        },
      } as never);
      const root = await mount({props: {search}});
      const input = await type(root, 'o');
      const active = input.getAttribute('aria-activedescendant');
      const arrow = new KeyboardEvent('keydown', {
        key: 'ArrowDown',
        isComposing: true,
        bubbles: true,
        cancelable: true,
      });

      input.dispatchEvent(arrow);
      await nextTick();

      expect(arrow.defaultPrevented).toBe(false);
      expect(input.getAttribute('aria-activedescendant')).toBe(active);
    });

    it('relates an untitled result, such as a user, by its label', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {
              id: 9,
              title: null,
              label: 'Jane Doe',
              html: 'Jane Doe',
              exclude: false,
            },
          ],
          exactMatch: false,
        },
      } as never);
      const value = ref<number[] | number | null>([5]);
      container = document.createElement('div');
      document.body.append(container);
      app = createApp({
        render: () =>
          h(ElementSelectControl, {
            control: control({search}),
            value: value.value,
            editable: true,
            'onUpdate:value': (next: number[] | number | null) => {
              value.value = next;
            },
          }),
      });
      app.mount(container);
      await vi.dynamicImportSettled();
      await nextTick();
      const input = await type(container, 'Jane');

      press(input, 'Enter');
      await nextTick();

      expect(value.value).toEqual([5, 9]);
      expect(container.textContent).toContain('Jane Doe');
    });

    it('fetches a related result in full, as results only have labels', async () => {
      stub.post.mockImplementation(async (action: string) =>
        action.includes('structured-elements')
          ? {data: {elements: [{id: 9, label: 'Edited title', edited: true}]}}
          : ({
              data: {
                elements: [
                  {
                    id: 9,
                    title: 'Live title',
                    label: 'Live title',
                    html: 'Live title',
                    exclude: false,
                  },
                ],
                exactMatch: false,
              },
            } as never)
      );
      const value = ref<number[] | number | null>([5]);
      container = document.createElement('div');
      document.body.append(container);
      app = createApp({
        render: () =>
          h(ElementSelectControl, {
            control: control({search}),
            value: value.value,
            editable: true,
            'onUpdate:value': (next: number[] | number | null) => {
              value.value = next;
            },
          }),
      });
      app.mount(container);
      await vi.dynamicImportSettled();
      await nextTick();
      const input = await type(container, 'Live');

      press(input, 'Enter');

      await vi.waitFor(() =>
        expect(
          container!.querySelector('craft-chip[data-id="9"]')?.textContent
        ).toContain('Edited title')
      );
      expect(
        container.querySelector('craft-chip[data-id="9"] craft-badge')
          ?.textContent
      ).toContain('Edited');
    });

    it('makes a result available once its relation is removed, without searching again', async () => {
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {
              id: 5,
              title: 'Some entry',
              label: 'Some entry',
              html: 'Some entry',
              exclude: true,
            },
          ],
          exactMatch: false,
        },
      } as never);
      const value = ref<number[] | number | null>([5]);
      container = document.createElement('div');
      document.body.append(container);
      app = createApp({
        render: () =>
          h(ElementSelectControl, {
            control: control({search}),
            value: value.value,
            editable: true,
            'onUpdate:value': (next: number[] | number | null) => {
              value.value = next;
            },
          }),
      });
      app.mount(container);
      await vi.dynamicImportSettled();
      await nextTick();
      const input = await type(container, 'Some');
      const option = () =>
        container!.querySelector('[role="listbox"] craft-option')!;
      expect(option().getAttribute('aria-disabled')).toBe('true');

      value.value = [];
      await nextTick();
      expect(option().getAttribute('aria-disabled')).toBe('false');

      press(input, 'ArrowDown');
      await nextTick();
      press(input, 'Enter');

      expect(value.value).toEqual([5]);
      expect(stub.post).toHaveBeenCalledOnce();
    });

    it('replaces the related branch when the field allows only one', async () => {
      stub.post.mockImplementation(async (action: string, body) =>
        action.includes('structured-elements')
          ? ({
              data: {
                elements: (body.elementIds as number[]).map((id) => ({
                  id,
                  label: String(id),
                })),
              },
            } as never)
          : ({
              data: {
                elements: [
                  {id: 9, title: 'Another', html: 'Another', exclude: false},
                ],
                exactMatch: false,
              },
            } as never)
      );
      const root = await mount({
        props: {search, maintainHierarchy: true, branchLimit: 1},
      });
      const input = await type(root, 'Another');

      press(input, 'Enter');

      expect(updates[0]).toEqual([9]);
    });
  });

  it.each([
    {limit: null, focused: 'the add button'},
    {limit: 2, focused: 'the chosen element'},
  ])(
    'returns focus to $focused after choosing with a limit of $limit',
    async ({limit}) => {
      const value = ref<number[] | number | null>([5]);
      container = document.createElement('div');
      document.body.append(container);
      app = createApp({
        render: () =>
          h(ElementSelectControl, {
            control: control({limit}),
            value: value.value,
            editable: true,
            'onUpdate:value': (next: number[] | number | null) => {
              value.value = next;
            },
          }),
      });
      app.mount(container);
      await nextTick();

      addButton(container)!.click();
      await flushSelector();
      const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
      settings.onSelect([{id: 9, label: 'Another entry', siteId: 1}]);
      await nextTick();

      const target: HTMLElement = settings.triggerElement();
      if (limit === null) {
        expect(target).toBe(addButton(container));
      } else {
        expect(addButton(container)).toBeNull();
        expect(target.closest('[data-id]')?.getAttribute('data-id')).toBe('9');
      }
    }
  );

  it('keeps the newest refetch of a saved element when answers arrive out of order', async () => {
    const answers: Array<(label: string) => void> = [];
    const root = await mount();
    stub.post.mockImplementation(
      () =>
        new Promise((resolve) => {
          answers.push((label) =>
            resolve({data: {elements: [{id: 5, label}]}})
          );
        })
    );

    await saveElement(5);
    expect(answers).toHaveLength(1);
    await saveElement(5);
    expect(answers).toHaveLength(2);
    answers[1]!('Newer title');
    await flushPromises();
    answers[0]!('Older title');
    await flushPromises();
    await nextTick();

    expect(root.textContent).toContain('Newer title');
    expect(root.textContent).not.toContain('Older title');
  });

  it('forgets a refetched element once it leaves the selection', async () => {
    const value = ref<number[] | number | null>([5]);
    // Picked client-side, so the server's render doesn't name it.
    const payload = control({elements: []});
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(ElementSelectControl, {
          control: payload,
          value: value.value,
          editable: true,
          'onUpdate:value': (next: number[] | number | null) => {
            value.value = next;
          },
        }),
    });
    app.mount(container);
    await nextTick();
    stub.post.mockResolvedValue({data: {elements: [{id: 5, label: 'Saved'}]}});
    await saveElement(5);
    expect(container!.textContent).toContain('Saved');

    value.value = [];
    await nextTick();
    (
      container.querySelector('[data-element-select-add]') as HTMLElement
    ).click();
    await flushSelector();
    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    settings.onSelect([{id: 5, label: 'Renamed', siteId: 1}]);
    await nextTick();

    expect(container.textContent).toContain('Renamed');
    expect(container.textContent).not.toContain('Saved');
  });

  it('fetches elements it’s given without their presentations, such as pasted ones', async () => {
    const value = ref<number[] | number | null>([5]);
    // One render from the server throughout, as a paste brings none
    const rendered = control();
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(ElementSelectControl, {
          control: rendered,
          value: value.value,
          editable: true,
        }),
    });
    app.mount(container);
    await nextTick();
    expect(stub.post).not.toHaveBeenCalled();

    stub.post.mockResolvedValue({
      data: {elements: [{id: 8, label: 'Pasted entry'}]},
    });
    value.value = [5, 8];
    await vi.waitFor(() =>
      expect(container!.textContent).toContain('Pasted entry')
    );

    expect(stub.post).toHaveBeenCalledOnce();
    expect(stub.post.mock.calls[0]![1]).toMatchObject({elementIds: [8]});
    expect(container.textContent).toContain('Some entry');

    // Removed and pasted back, it's fetched again.
    value.value = [5];
    await nextTick();
    value.value = [5, 8];
    await vi.waitFor(() => expect(stub.post).toHaveBeenCalledTimes(2));
    await vi.waitFor(() =>
      expect(container!.textContent).toContain('Pasted entry')
    );
  });

  it('fetches elements chosen in the selector, which only reports their labels', async () => {
    const value = ref<number[] | number | null>([5]);
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(ElementSelectControl, {
          control: control(),
          value: value.value,
          editable: true,
          'onUpdate:value': (next: number[] | number | null) => {
            value.value = next;
          },
        }),
    });
    app.mount(container);
    await nextTick();
    stub.post.mockResolvedValue({
      data: {elements: [{id: 9, label: 'Edited title', edited: true}]},
    });

    (
      container.querySelector('[data-element-select-add]') as HTMLElement
    ).click();
    await flushSelector();
    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    settings.onSelect([{id: 9, label: 'Edited title', siteId: 1}]);

    await vi.waitFor(() =>
      expect(
        container!.querySelector('craft-chip[data-id="9"] craft-badge')
          ?.textContent
      ).toContain('Edited')
    );
    expect(stub.post.mock.calls[0]![1]).toMatchObject({elementIds: [9]});
  });

  it('fetches an element the server rendered again when it’s chosen again', async () => {
    const value = ref<number[] | number | null>([5]);
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(ElementSelectControl, {
          control: control(),
          value: value.value,
          editable: true,
          'onUpdate:value': (next: number[] | number | null) => {
            value.value = next;
          },
        }),
    });
    app.mount(container);
    await nextTick();
    value.value = [];
    await nextTick();
    // Edited while it wasn't related
    stub.post.mockResolvedValue({
      data: {elements: [{id: 5, label: 'Edited title', edited: true}]},
    });

    (
      container.querySelector('[data-element-select-add]') as HTMLElement
    ).click();
    await flushSelector();
    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    settings.onSelect([{id: 5, label: 'Edited title', siteId: 1}]);

    await vi.waitFor(() =>
      expect(
        container!.querySelector('craft-chip[data-id="5"] craft-badge')
          ?.textContent
      ).toContain('Edited')
    );
    expect(container.textContent).not.toContain('Some entry');
  });

  it('keeps focus on a card’s link when its refetched card remounts', async () => {
    const card = (label: string) => ({
      id: 5,
      label,
      cardHeaderHtml: `<a href="/entries/5" class="card-link">${label}</a>`,
    });
    const root = await mount({
      props: {viewMode: 'cards', elements: [card('Old')]},
      value: [5],
    });
    root.querySelector<HTMLElement>('a.card-link')!.focus();
    stub.post.mockResolvedValue({data: {elements: [card('New')]}});

    await saveElement(5);

    expect(document.activeElement?.textContent).toBe('New');
  });

  describe('maintaining hierarchy', () => {
    const news = {id: 1, label: 'News', level: 1};
    const clubNews = {id: 2, label: 'Club news', level: 2};
    const events = {id: 3, label: 'Events', level: 1};

    async function mountHierarchy(
      ids: number[],
      props: Record<string, unknown> = {}
    ): Promise<HTMLElement> {
      const value = ref<number[]>(ids);
      updates = [];
      container = document.createElement('div');
      document.body.append(container);
      app = createApp({
        render: () =>
          h(ElementSelectControl, {
            control: control({
              maintainHierarchy: true,
              branchLimit: null,
              elements: [news, clubNews, events],
              ...props,
            }),
            value: value.value,
            editable: true,
            'onUpdate:value': (next: number[] | number | null) => {
              updates.push(next);
              value.value = next as number[];
            },
          }),
      });
      app.mount(container);
      await nextTick();

      return container;
    }

    function chip(root: HTMLElement, id: number): HTMLElement {
      return root.querySelector(`craft-chip[data-id="${id}"]`)!;
    }

    it('nests chips under their parent and offers no reordering', async () => {
      const root = await mountHierarchy([1, 2, 3]);

      expect(chip(root, 2).closest('ul')?.closest('li')).toBe(
        chip(root, 1).closest('li')
      );
      expect(chip(root, 3).closest('li')?.parentElement).toBe(
        chip(root, 1).closest('li')?.parentElement
      );
      expect(root.querySelector('craft-reorder-button')).toBeNull();
    });

    it('removes descendants along with their ancestor', async () => {
      const root = await mountHierarchy([1, 2, 3]);
      menuItem(menus(root)[0], 'Remove').click();

      expect(updates).toEqual([[3]]);
    });

    it('puts chosen elements in structure order, as the server returns them', async () => {
      const sports = {id: 4, label: 'Sports news', level: 2};
      stub.post.mockResolvedValue({
        data: {elements: [news, clubNews, sports, events]},
      });
      const root = await mountHierarchy([1, 2, 3]);

      (root.querySelector('[data-element-select-add]') as HTMLElement).click();
      await flushSelector();
      const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
      settings.onSelect([{id: 4, label: 'Sports news', siteId: 1}]);
      await vi.waitFor(() => expect(updates).toHaveLength(2));
      await nextTick();

      expect(stub.post).toHaveBeenCalledWith(
        'relational-fields/structured-elements',
        expect.objectContaining({elementIds: [1, 2, 3, 4], siteId: 1})
      );
      expect(updates.at(-1)).toEqual([1, 2, 4, 3]);
      expect(chip(root, 4).closest('ul')?.closest('li')).toBe(
        chip(root, 1).closest('li')
      );
    });

    it('draws an element the server rendered as the server returns it when it’s chosen again', async () => {
      const root = await mountHierarchy([1, 2, 3]);
      menuItem(menus(root)[2], 'Remove').click();
      await nextTick();
      // Edited while it wasn't related
      stub.post.mockResolvedValue({
        data: {
          elements: [
            {...news, siteId: 1},
            {...clubNews, siteId: 1},
            {...events, siteId: 1, label: 'Edited events', edited: true},
          ],
        },
      });

      (root.querySelector('[data-element-select-add]') as HTMLElement).click();
      await flushSelector();
      const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
      settings.onSelect([{id: 3, label: 'Edited events', siteId: 1}]);

      await vi.waitFor(() =>
        expect(
          chip(root, 3)?.querySelector('craft-badge')?.textContent
        ).toContain('Edited')
      );
      expect(root.textContent).not.toMatch(/\bEvents\b/);
    });

    it('draws chosen elements in the field’s view mode', async () => {
      const root = await mountHierarchy([1, 2], {viewMode: 'cards'});
      stub.post.mockImplementation((_action, body) =>
        Promise.resolve({
          data: {
            elements: [news, clubNews, events].map((element) => ({
              ...element,
              siteId: 1,
              ...(body.viewMode === 'cards'
                ? {
                    cardHeaderHtml: `<a class="card-link">${element.label}</a>`,
                  }
                : {}),
            })),
          },
        })
      );

      (root.querySelector('[data-element-select-add]') as HTMLElement).click();
      await flushSelector();
      const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
      settings.onSelect([{id: 3, label: 'Events', siteId: 1}]);

      await vi.waitFor(() =>
        expect(
          [...root.querySelectorAll('craft-card a.card-link')].map(
            (link) => link.textContent
          )
        ).toEqual(['News', 'Club news', 'Events'])
      );
    });

    it('keeps a newer refetch over an older answer about the hierarchy', async () => {
      const root = await mountHierarchy([1, 2, 3]);
      menuItem(menus(root)[2], 'Remove').click();
      await nextTick();
      let answerHierarchy: (label: string) => void = () => {};
      stub.post.mockImplementation((_action, body) =>
        'branchLimit' in body
          ? new Promise((resolve) => {
              answerHierarchy = (label) =>
                resolve({
                  data: {
                    elements: [
                      {...news, siteId: 1},
                      {...clubNews, siteId: 1},
                      {...events, siteId: 1, label},
                    ],
                  },
                });
            })
          : Promise.resolve({
              data: {
                elements: [
                  {...events, siteId: 1, label: 'Newer events', edited: true},
                ],
              },
            })
      );

      (root.querySelector('[data-element-select-add]') as HTMLElement).click();
      await flushSelector();
      const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
      settings.onSelect([{id: 3, label: 'Events', siteId: 1}]);
      // Saved elsewhere while the hierarchy is fetched
      await saveElement(3);
      expect(chip(root, 3)?.textContent).toContain('Newer events');
      answerHierarchy('Older events');
      await flushPromises();
      await nextTick();

      expect(chip(root, 3)?.textContent).toContain('Newer events');
      expect(chip(root, 3)?.querySelector('craft-badge')).not.toBeNull();
    });
  });

  it('opens a photo selector with its folder restrictions', async () => {
    await mount({
      value: [],
      props: {
        sources: ['volume:photos/folder:avatars'],
        criteria: {volumeId: 2, folderId: 7, kind: 'image'},
        showFolders: false,
      },
    });

    (container!.querySelector('craft-button') as HTMLElement).click();
    await flushSelector();

    const [, settings] = stub.createElementSelectorModal.mock.calls[0]!;
    expect(settings).toMatchObject({
      sources: ['volume:photos/folder:avatars'],
      criteria: {volumeId: 2, folderId: 7, kind: 'image'},
      indexSettings: {showFolders: false},
    });
  });

  it('drops Replace when there is no element type to pick from', async () => {
    const root = await mount({props: {elementType: null}});

    expect(actionLabels(menus(root)[0])).toEqual(['Remove']);
  });

  it('renders no chip actions when the control is read-only', async () => {
    const root = await mount({editable: false});

    expect(root.querySelectorAll('craft-chip')).toHaveLength(1);
    expect(menus(root)).toHaveLength(0);
  });

  it('offers the element’s own actions when the server allows them', async () => {
    const root = await mount({
      props: {
        elementDisplayName: 'entry',
        elements: [
          {
            id: 5,
            label: 'Some entry',
            url: 'https://example.test/some-entry',
            canEdit: true,
            canCopy: true,
          },
        ],
      },
    });

    expect(actionLabels(menus(root)[0])).toEqual([
      // The element's own actions, then the field's, then detaching it.
      'View in a new tab',
      'Copy entry',
      '---',
      'Edit entry',
      'Replace',
      '---',
      'Remove',
    ]);
  });

  it('drops the element’s actions the server withheld', async () => {
    const root = await mount({
      props: {
        elements: [{id: 5, label: 'Some entry', url: null, canEdit: false}],
      },
    });

    expect(actionLabels(menus(root)[0])).toEqual(['Replace', '---', 'Remove']);
  });

  it('keeps the element’s actions on a read-only field', async () => {
    const root = await mount({
      editable: false,
      props: {
        elementDisplayName: 'entry',
        elements: [{id: 5, label: 'Some entry', canEdit: true}],
      },
    });

    expect(actionLabels(menus(root)[0])).toEqual(['Edit entry']);
  });

  it('opens an element’s editor prevalidated when the field validates related elements', async () => {
    const root = await mount({
      props: {
        prevalidate: true,
        viewMode: 'cards',
        elementDisplayName: 'entry',
        elements: [
          {
            id: 5,
            label: 'Some entry',
            canEdit: true,
            cpEditUrl: 'https://example.test/admin/entries/posts/5?site=de',
          },
        ],
      },
    });
    root
      .querySelector<HTMLElement>('craft-button[aria-label="Edit entry"]')!
      .click();

    // As Craft 5's selector did, so the editor shows what's invalid right away.
    expect(stub.openSlideout).toHaveBeenCalledWith(
      'https://example.test/admin/entries/posts/5?site=de&prevalidate=1',
      expect.anything()
    );
  });

  it('offers no editor in a preview, which slideouts can’t open over', async () => {
    const root = await mount({
      editable: false,
      preview: true,
      props: {
        elementDisplayName: 'entry',
        elements: [{id: 5, label: 'Some entry', canEdit: true}],
      },
    });
    const event = new MouseEvent('dblclick', {bubbles: false});
    Object.defineProperty(event, 'composedPath', {
      value: () => [root.querySelector('craft-chip')],
    });
    root.querySelector('craft-chip')!.dispatchEvent(event);

    expect(menus(root)).toHaveLength(0);
    expect(stub.openSlideout).not.toHaveBeenCalled();
  });

  it('keeps server card actions alongside the field actions', async () => {
    const root = await mount({
      props: {
        viewMode: 'cards',
        elements: [
          {
            id: 5,
            label: 'Some entry',
            canEdit: true,
            cardHeaderHtml: 'Some entry',
            cardActionsHtml:
              '<button type="button" data-server-action>Server action</button>',
          },
        ],
      },
    });

    expect(root.querySelector('[data-server-action]')?.textContent).toBe(
      'Server action'
    );
    expect(root.querySelector('craft-card craft-button')).not.toBeNull();
  });

  /** The toolbar's bulk menu — each chip carries a menu of its own too. */
  function toolbarMenu(root: HTMLElement): HTMLElement | null {
    return root.querySelector('.element-selections-header craft-action-menu');
  }

  function addButton(root: HTMLElement): HTMLElement | null {
    return root.querySelector('[data-element-select-add]');
  }

  function uploadButton(root: HTMLElement): HTMLElement | null {
    return root.querySelector('input[name="assets-upload"]');
  }

  it('keeps the add control while the selection is under the limit', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6]});

    expect(addButton(root)).not.toBeNull();
  });

  it('hides the add control once the limit is reached', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6, 7]});

    expect(addButton(root)).toBeNull();
  });

  it('hides the add control when the selection is over the limit', async () => {
    const root = await mount({props: {limit: 2}, value: [5, 6, 7]});

    expect(addButton(root)).toBeNull();
  });

  it('shows how much of the limit is used', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6]});

    expect(
      root
        .querySelector('.element-selections-header craft-badge')
        ?.textContent?.trim()
    ).toBe('2/3');
  });

  it('shows no count badge when the field has no limit', async () => {
    const root = await mount({props: {limit: null}, value: [5, 6]});

    expect(root.querySelector('.element-selections-header')).not.toBeNull();
    expect(
      root.querySelector('.element-selections-header craft-badge')
    ).toBeNull();
  });

  it('keeps the add control when the field has no limit', async () => {
    const root = await mount({props: {limit: null}, value: [5, 6, 7]});

    expect(addButton(root)).not.toBeNull();
  });

  // A full single-relation field is at its limit like any other; Replace on the
  // chip is how its selection changes from there.
  it('hides the add control on a full single-relation field', async () => {
    const root = await mount({props: {limit: 1}, value: [5]});

    expect(addButton(root)).toBeNull();
  });

  it('keeps the add control on an empty single-relation field', async () => {
    const root = await mount({props: {limit: 1}, value: []});

    expect(addButton(root)).not.toBeNull();
  });

  it('offers the upload control while the field has room', async () => {
    const root = await mount({
      props: {limit: 3, canUpload: true},
      value: [5, 6],
    });

    expect(uploadButton(root)).not.toBeNull();
  });

  it('hides the upload control alongside the add control at the limit', async () => {
    const root = await mount({
      props: {limit: 3, canUpload: true},
      value: [5, 6, 7],
    });

    expect(uploadButton(root)).toBeNull();
  });
  function chips(root: HTMLElement): HTMLElement[] {
    return [...root.querySelectorAll<HTMLElement>('craft-chip')];
  }

  /**
   * Stands in for `craft-chip`'s own checkbox reporting a new state. The chip
   * owns the control and the shift capture, so the field only ever sees the
   * `craft-selection-change` it emits.
   */
  function selectChip(
    chip: HTMLElement,
    selected: boolean,
    shiftKey = false
  ): void {
    chip.dispatchEvent(
      new CustomEvent('craft-selection-change', {detail: {selected, shiftKey}})
    );
  }

  function isSelectable(chip: HTMLElement): boolean {
    return (chip as HTMLElement & {selectable?: boolean}).selectable === true;
  }

  function selectedChips(root: HTMLElement): string[] {
    return chips(root)
      .filter((chip) => chip.hasAttribute('selected'))
      .map((chip) => chip.dataset.id!);
  }

  it('makes the chips selectable when more than one element can be related', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6]});

    expect(chips(root).every(isSelectable)).toBe(true);
  });

  it('leaves the chips unselectable on a single-relation field', async () => {
    const root = await mount({props: {limit: 1}, value: [5]});

    expect(chips(root).some(isSelectable)).toBe(false);
  });

  it('makes the chips selectable when the field has no limit', async () => {
    const root = await mount({props: {limit: null}, value: [5, 6]});

    expect(chips(root).every(isSelectable)).toBe(true);
  });

  it('lets the chips of a read-only field be selected, to copy them', async () => {
    const root = await mount({props: {limit: 3}, value: [5], editable: false});

    expect(chips(root).every(isSelectable)).toBe(true);
  });

  it('ignores a body click on a single-relation field', async () => {
    const root = await mount({props: {limit: 1}, value: [5]});

    chips(root)[0]!.dispatchEvent(new MouseEvent('click', {bubbles: true}));
    await nextTick();

    expect(selectedChips(root)).toEqual([]);
  });

  it('adds a clicked chip to the selection, as its checkbox does', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6]});

    for (const chip of chips(root)) {
      chip.dispatchEvent(new MouseEvent('click', {bubbles: true}));
      await nextTick();
    }

    expect(selectedChips(root)).toHaveLength(2);
  });

  it('selects through the chip’s own checkbox', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6]});

    selectChip(chips(root)[0]!, true);
    await nextTick();
    expect(selectedChips(root)).toEqual(['5']);

    selectChip(chips(root)[0]!, false);
    await nextTick();
    expect(selectedChips(root)).toEqual([]);
  });

  it('names the selected elements by their type', async () => {
    const root = await mount({
      props: {
        limit: 3,
        elementDisplayName: 'entry',
        elementPluralDisplayName: 'entries',
      },
      value: [5, 6],
    });

    selectChip(chips(root)[0]!, true);
    await nextTick();
    expect(root.textContent).toContain('1 entry selected');

    selectChip(chips(root)[1]!, true);
    await nextTick();
    expect(root.textContent).toContain('2 entries selected');
  });

  it('selects a range when the chip reports a shift-click', async () => {
    const root = await mount({props: {limit: 3}, value: [5, 6, 7]});

    selectChip(chips(root)[0]!, true);
    await nextTick();
    selectChip(chips(root)[2]!, true, true);
    await nextTick();

    expect(selectedChips(root)).toEqual(['5', '6', '7']);
  });

  it('names the element in the chip’s select label', async () => {
    const root = await mount({props: {limit: 3}, value: [5]});

    expect(chips(root)[0]!.getAttribute('select-label')).toBe(
      'Select Some entry'
    );
  });
  describe('view modes', () => {
    function chipList(root: HTMLElement): HTMLElement | null {
      return root.querySelector('ul.element-chips');
    }

    it('draws chips in list mode', async () => {
      const root = await mount({props: {viewMode: 'list'}, value: [5]});

      expect(root.querySelectorAll('craft-chip')).toHaveLength(1);
      expect(chipList(root)?.className).not.toContain('element-chips--inline');
    });

    it('lays the chips out inline in list-inline mode', async () => {
      const root = await mount({props: {viewMode: 'list-inline'}, value: [5]});

      expect(root.querySelectorAll('craft-chip')).toHaveLength(1);
      expect(chipList(root)?.className).toContain('element-chips--inline');
    });

    it('draws cards in cards mode', async () => {
      const root = await mount({props: {viewMode: 'cards'}, value: [5]});

      expect(root.querySelectorAll('craft-card')).toHaveLength(1);
      expect(root.querySelectorAll('craft-chip')).toHaveLength(0);
    });

    it('draws cards in cards-grid mode too', async () => {
      const root = await mount({props: {viewMode: 'cards-grid'}, value: [5]});

      expect(root.querySelectorAll('craft-card')).toHaveLength(1);
    });

    it('draws thumbnails in thumbs mode', async () => {
      const root = await mount({props: {viewMode: 'thumbs'}, value: [5]});

      expect(
        root.querySelectorAll(
          '.thumbsview craft-chip[prefix-placement="block-start"]'
        )
      ).toHaveLength(1);
    });

    // Clicking a related element selects or edits it, so its tile mustn't
    // navigate away, even though its URL still backs "View in a new tab".
    it('doesn’t link thumbnails to the element’s URL', async () => {
      const root = await mount({
        props: {
          viewMode: 'thumbs',
          elements: [
            {
              id: 5,
              label: 'Some entry',
              url: 'https://example.test/some-entry',
            },
          ],
        },
        value: [5],
      });

      expect(root.querySelector('.thumbsview craft-chip')).not.toBeNull();
      expect(root.querySelector('.thumb-label a, a craft-chip')).toBeNull();
    });

    /** The list item a card / thumb body draws per element. */
    function tiles(root: HTMLElement, selector: string): HTMLElement[] {
      return [...root.querySelectorAll<HTMLElement>(selector)];
    }

    it('selects a card by clicking it', async () => {
      const root = await mount({
        props: {viewMode: 'cards', limit: 3},
        value: [5, 6],
      });
      const items = tiles(root, '.card-grid > li');

      expect(items).toHaveLength(2);

      items[0]!.dispatchEvent(new MouseEvent('click', {bubbles: true}));
      await nextTick();

      expect(
        tiles(root, '.card-grid > li').map((li) => li.classList.contains('sel'))
      ).toEqual([true, false]);
    });

    /** The tile's chip owns the checkbox and reports its changes. */
    it('selects a thumbnail through its checkbox', async () => {
      const root = await mount({
        props: {viewMode: 'thumbs', limit: 3},
        value: [5, 6],
      });
      const chip = root.querySelector<HTMLElement>('.thumbsview craft-chip')!;

      chip.dispatchEvent(
        new CustomEvent('craft-selection-change', {
          bubbles: true,
          detail: {selected: true, shiftKey: false},
        })
      );
      await nextTick();

      expect(
        tiles(root, '.thumbsview > li').map((li) =>
          li.classList.contains('element--selected')
        )
      ).toEqual([true, false]);
    });

    /**
     * A thumbnail's menu sits in its corner, padded like a chip's, so a flush
     * button would bleed its hover to the tile's edge.
     */
    it('lines a thumbnail’s action menu up with its edge', async () => {
      const root = await mount({
        props: {viewMode: 'thumbs', limit: 3},
        value: [5, 6],
      });
      const invokers = [
        ...root.querySelectorAll('.thumb-actions craft-button[slot="invoker"]'),
      ];

      expect(invokers).toHaveLength(2);
      expect(invokers.map((invoker) => invoker.getAttribute('flush'))).toEqual([
        'inline-end',
        'inline-end',
      ]);
    });

    it('selects a card through its checkbox too', async () => {
      const root = await mount({
        props: {viewMode: 'cards', limit: 3},
        value: [5, 6],
      });
      const box = root.querySelector<HTMLElement>('.card-grid craft-checkbox')!;

      toggleCheckbox(box, true);
      await nextTick();

      expect(
        tiles(root, '.card-grid > li').map((li) => li.classList.contains('sel'))
      ).toEqual([true, false]);
    });

    // A pointer drag carries the selection, but a keyboard Move previews only
    // the one card, so it must commit only that card.
    it('moves only the selected card a keyboard Move moves', async () => {
      const root = await mount({
        props: {viewMode: 'cards', limit: null},
        value: [5, 6, 7],
      });
      const boxes = root.querySelectorAll<HTMLElement>(
        '.card-grid craft-checkbox'
      );

      toggleCheckbox(boxes[0]!, true);
      toggleCheckbox(boxes[2]!, true);
      await nextTick();

      const button = root.querySelector<HTMLElement>(
        '.card-grid > li:first-child craft-reorder-button'
      )!;
      const press = (key: string) => {
        button.dispatchEvent(new KeyboardEvent('keydown', {key}));
        button.dispatchEvent(new KeyboardEvent('keyup', {key}));
      };

      button.dispatchEvent(
        new CustomEvent('craft-reorder-start', {bubbles: true, composed: true})
      );
      press('ArrowDown');
      press('ArrowDown');
      press('Enter');
      await nextTick();

      expect(updates.at(-1)).toEqual([6, 7, 5]);
    });

    // The bodies render from `value`, not the server's element list, so a
    // selection can't target an element that isn't on screen.
    /** Select-all checkboxes: the toolbar's, plus any a body draws of its own. */
    function selectAllBoxes(root: HTMLElement): HTMLElement[] {
      return [...root.querySelectorAll<HTMLElement>('craft-checkbox')].filter(
        (box) => box.closest('.card-grid > li, .thumbsview > li') === null
      );
    }

    // The toolbar above the list owns select-all; the bodies would otherwise
    // draw a second one.
    it('draws only one select-all in a card or thumb mode', async () => {
      for (const viewMode of ['cards', 'cards-grid', 'thumbs'] as const) {
        const root = await mount({props: {viewMode, limit: 3}, value: [5, 6]});

        // The bodies' own select-all headers are gone; the per-element
        // checkboxes inside each card or tile stay.
        expect(root.querySelector('.card-grid-header')).toBeNull();
        expect(root.querySelector('.thumbsview-header')).toBeNull();
        expect(selectAllBoxes(root)).toHaveLength(1);

        app?.unmount();
        container?.remove();
      }
    });

    // The thumb belongs in the card's own `thumbnail` slot, not inline in the
    // content, so the card can lay it out and align it.
    it('puts a card thumbnail in the card’s thumbnail slot', async () => {
      const root = await mount({
        props: {
          viewMode: 'cards',
          elements: [
            {
              id: 5,
              label: 'One',
              cardThumbHtml: '<img class="a-thumb" />',
              thumbAlignment: 'start',
            },
          ],
        },
        value: [5],
      });
      const card = root.querySelector('craft-card')!;

      expect(card.querySelector('[slot="thumbnail"] .a-thumb')).not.toBeNull();
      expect(card.getAttribute('thumb-alignment')).toBe('start');
    });

    it('draws no thumbnail region when the server baked it into the content', async () => {
      const root = await mount({
        props: {viewMode: 'cards', elements: [{id: 5, label: 'One'}]},
        value: [5],
      });

      expect(root.querySelector('craft-card [slot="thumbnail"]')).toBeNull();
    });

    it('stacks cards one per row in cards mode', async () => {
      const root = await mount({props: {viewMode: 'cards'}, value: [5, 6]});

      expect(root.querySelector('ul.card-grid')!.className).toContain(
        'card-grid--single'
      );
    });

    it('lays cards out in a grid in cards-grid mode', async () => {
      const root = await mount({
        props: {viewMode: 'cards-grid'},
        value: [5, 6],
      });

      expect(root.querySelector('ul.card-grid')!.className).not.toContain(
        'card-grid--single'
      );
    });

    it('draws a card per related element, not per server-rendered element', async () => {
      const root = await mount({props: {viewMode: 'cards'}, value: [5, 6, 7]});

      expect(root.querySelectorAll('.card-grid > li')).toHaveLength(3);
    });

    // The bodies take a `selection`, so the field's own gate reaches them.
    it('carries the selectable gate into a card body', async () => {
      const root = await mount({
        props: {viewMode: 'cards', limit: 1},
        value: [5],
      });

      expect(root.querySelector('.card-grid-header')).toBeNull();
    });
  });
  describe('double-click to edit', () => {
    function chip(root: HTMLElement): HTMLElement {
      return root.querySelector('craft-chip')!;
    }

    /**
     * A dblclick whose composed path starts at `origin`, as a real one would.
     *
     * Non-bubbling on purpose: happy-dom invokes a listener on the event's own
     * target in both the at-target and bubbling phases, so a bubbling dispatch
     * would double-count a handler a real browser fires once.
     */
    function doubleClick(target: HTMLElement, origin: Element = target): void {
      const event = new MouseEvent('dblclick', {bubbles: false});
      Object.defineProperty(event, 'composedPath', {
        value: () => [origin, target],
      });
      target.dispatchEvent(event);
    }

    it('opens the editor when the chip body is double-clicked', async () => {
      const root = await mount({value: [5]});

      doubleClick(chip(root));

      expect(stub.openSlideout).toHaveBeenCalledOnce();
      const [href] = stub.openSlideout.mock.calls[0] as unknown as [string];
      expect(
        new URL(href, 'https://example.test').searchParams.get('elementId')
      ).toBe('5');
    });

    it.each([
      'CraftCms\\Cms\\Entry\\Elements\\Entry',
      'CraftCms\\Cms\\Asset\\Elements\\Asset',
    ])(
      'opens %s in the generic editor when it has no edit URL',
      async (elementType) => {
        const root = await mount({
          props: {
            elementType,
            elements: [{id: 5, label: 'Some element', siteId: 2}],
          },
          value: [5],
        });

        doubleClick(chip(root));

        expect(stub.openSlideout).toHaveBeenCalledOnce();
        const [href] = stub.openSlideout.mock.calls[0] as unknown as [string];
        const url = new URL(href, 'https://example.test');
        expect(url.pathname).toMatch(/\/elements\/edit$/);
        expect(url.searchParams.get('elementType')).toBe(elementType);
        expect(url.searchParams.get('elementId')).toBe('5');
        expect(url.searchParams.get('siteId')).toBe('2');
      }
    );

    it('opens an element’s own edit screen in a Vue slideout', async () => {
      const root = await mount({
        props: {
          elementType: 'CraftCms\\Cms\\Asset\\Elements\\Asset',
          elements: [
            {id: 5, label: 'Some asset', cpEditUrl: '/admin/assets/edit/5'},
          ],
        },
        value: [5],
      });

      doubleClick(chip(root));

      expect(stub.openSlideout).toHaveBeenCalledWith(
        '/admin/assets/edit/5',
        expect.objectContaining({onSaved: expect.any(Function)})
      );
    });

    it('swaps in an image saved as a new asset from the editor', async () => {
      const root = await mount({value: [5, 6]});

      doubleClick(chip(root));
      const [, options] = stub.openSlideout.mock.calls[0] as unknown as [
        string,
        {onSaved: (result: {data?: Record<string, unknown>}) => void},
      ];
      options.onSaved({data: {replacedAssetId: 5, newAssetId: 9}});

      expect(updates.at(-1)).toEqual([9, 6]);
    });

    it('stays put when the double-click lands on the chip’s checkbox', async () => {
      const root = await mount({props: {limit: 3}, value: [5]});
      // `craft-chip` renders its own checkbox in shadow DOM; the composed path
      // is what surfaces it.
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';

      doubleClick(chip(root), checkbox);

      expect(stub.openSlideout).not.toHaveBeenCalled();
    });

    it('stays put when the double-click lands on a button in the chip', async () => {
      const root = await mount({value: [5]});
      const button = document.createElement('button');

      doubleClick(chip(root), button);

      expect(stub.openSlideout).not.toHaveBeenCalled();
    });
  });
  describe('selection toolbar', () => {
    function selectAllBox(root: HTMLElement): HTMLElement | null {
      return root.querySelector('craft-checkbox');
    }

    /** Scoped to the toolbar: the dev view-mode toggle also carries `.text-xs`. */
    function countText(root: HTMLElement): string {
      const bar = selectAllBox(root)?.parentElement;

      return bar?.querySelector('.text-xs')?.textContent?.trim() ?? '';
    }

    function clearButton(root: HTMLElement): HTMLElement | undefined {
      return [...root.querySelectorAll<HTMLElement>('craft-button')].find(
        (button) => button.textContent?.includes('Clear selection')
      );
    }

    /** The toolbar's own menu — each chip carries one too. */
    function actionsMenu(root: HTMLElement): HTMLElement | null {
      return toolbarMenu(root);
    }

    function check(box: HTMLElement, checked: boolean): void {
      toggleCheckbox(box, checked);
    }

    function selectFirstChip(root: HTMLElement): void {
      root.querySelector('craft-chip')!.dispatchEvent(
        new CustomEvent('craft-selection-change', {
          detail: {selected: true, shiftKey: false},
        })
      );
    }

    it('has no toolbar on a field that can’t be selected', async () => {
      const root = await mount({props: {limit: 1}, value: [5]});

      expect(root.querySelector('.element-selections-header')).toBeNull();
    });

    it('shows the add control, but no toolbar, on an empty field', async () => {
      const root = await mount({props: {limit: 1}, value: []});

      expect(root.querySelector('.element-selections-header')).toBeNull();
      expect(addButton(root)).not.toBeNull();
    });

    it('puts the add and upload controls below the selections', async () => {
      const root = await mount({
        props: {limit: 3, canUpload: true},
        value: [5],
      });
      const stage = root.querySelector('.elements-stage')!;
      const following = (element: Element) =>
        stage.compareDocumentPosition(element) &
        Node.DOCUMENT_POSITION_FOLLOWING;

      expect(stage.contains(addButton(root))).toBe(false);
      expect(following(addButton(root)!)).toBeTruthy();
      expect(following(uploadButton(root)!)).toBeTruthy();
      expect(
        root.querySelector(
          '.element-selections-header [data-element-select-add]'
        )
      ).toBeNull();
    });

    it('has a toolbar on a read-only field too', async () => {
      const root = await mount({
        props: {limit: 3},
        value: [5, 6],
        editable: false,
      });

      expect(root.querySelector('.element-selections-header')).not.toBeNull();
    });

    it('shows no count, clear button or actions until something is selected', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      expect(selectAllBox(root)).not.toBeNull();
      expect(countText(root)).toBe('');
      expect(clearButton(root)).toBeUndefined();
      expect(actionsMenu(root)?.classList.contains('invisible')).toBe(true);
    });

    it('counts the selection once something is selected', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      selectFirstChip(root);
      await nextTick();

      expect(countText(root)).toContain('1');
      expect(clearButton(root)).toBeDefined();
      expect(actionsMenu(root)?.classList.contains('invisible')).toBe(false);
    });

    it('counts every selected item', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6, 7]});

      check(selectAllBox(root)!, true);
      await nextTick();

      expect(countText(root)).toContain('3');
    });

    it('selects everything from the toolbar checkbox', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6, 7]});

      check(selectAllBox(root)!, true);
      await nextTick();

      expect(
        [...root.querySelectorAll('craft-chip')].map((chip) =>
          chip.hasAttribute('selected')
        )
      ).toEqual([true, true, true]);
    });

    it('deselects everything when the toolbar checkbox is cleared', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      check(selectAllBox(root)!, true);
      await nextTick();
      check(selectAllBox(root)!, false);
      await nextTick();

      expect(
        [...root.querySelectorAll('craft-chip')].some((chip) =>
          chip.hasAttribute('selected')
        )
      ).toBe(false);
    });

    it('clears the selection from the clear button', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      selectFirstChip(root);
      await nextTick();
      clearButton(root)!.dispatchEvent(
        new MouseEvent('click', {bubbles: true})
      );
      await nextTick();

      expect(countText(root)).toBe('');
      expect(clearButton(root)).toBeUndefined();
      expect(
        [...root.querySelectorAll('craft-chip')].some((chip) =>
          chip.hasAttribute('selected')
        )
      ).toBe(false);
    });

    it('reflects a partial selection as indeterminate, and a full one as checked', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});
      const box = selectAllBox(root)! as HTMLElement & {
        checked?: boolean;
        indeterminate?: boolean;
      };

      selectFirstChip(root);
      await nextTick();
      expect({checked: box.checked, indeterminate: box.indeterminate}).toEqual({
        checked: false,
        indeterminate: true,
      });

      check(box, true);
      await nextTick();
      expect({checked: box.checked, indeterminate: box.indeterminate}).toEqual({
        checked: true,
        indeterminate: false,
      });
    });
  });
  describe('bulk actions', () => {
    const copyable = [
      {id: 5, label: 'One', canCopy: true, siteId: 1},
      {id: 6, label: 'Two', canCopy: true, siteId: 1},
      {id: 7, label: 'Three', canCopy: false},
    ];

    function selectAllBox(root: HTMLElement): HTMLElement | null {
      return root.querySelector('craft-checkbox');
    }

    function bulkMenu(root: HTMLElement): any {
      return toolbarMenu(root);
    }

    function labels(root: HTMLElement): string[] {
      return actionLabels(bulkMenu(root));
    }

    async function mountSelected(
      props: Record<string, unknown> = {},
      editable = true
    ) {
      const root = await mount({
        props: {limit: 5, elements: copyable, ...props},
        value: [5, 6, 7],
        editable,
      });

      const box = selectAllBox(root)!;
      toggleCheckbox(box, true);
      await nextTick();

      return root;
    }

    it('offers Copy and Remove for a selection', async () => {
      const root = await mountSelected();

      expect(labels(root)).toEqual(['Copy selected', 'Remove selected']);
    });

    it('removes every selected element', async () => {
      const root = await mountSelected();

      menuItem(bulkMenu(root)!, 'Remove selected').click();
      await nextTick();

      expect(updates.at(-1)).toEqual([]);
    });

    it('removes only the selection, leaving the rest related', async () => {
      const root = await mount({
        props: {limit: 5, elements: copyable},
        value: [5, 6, 7],
      });

      root.querySelector('craft-chip')!.dispatchEvent(
        new CustomEvent('craft-selection-change', {
          detail: {selected: true, shiftKey: false},
        })
      );
      await nextTick();

      menuItem(bulkMenu(root)!, 'Remove selected').click();
      await nextTick();

      expect(updates.at(-1)).toEqual([6, 7]);
    });

    it('copies the selected elements through the clipboard', async () => {
      const copyElements = stub.copyElements;

      const root = await mountSelected();
      menuItem(bulkMenu(root)!, 'Copy selected').click();

      // Only the two the server said may be copied.
      expect(copyElements).toHaveBeenCalledTimes(1);
      expect(copyElements.mock.calls[0]![0].map((d: any) => d.id)).toEqual([
        5, 6,
      ]);
    });

    it('drops Copy when nothing selected can be copied', async () => {
      const root = await mountSelected({
        elements: [
          {id: 5, label: 'One'},
          {id: 6, label: 'Two'},
          {id: 7, label: 'Three'},
        ],
      });

      expect(labels(root)).toEqual(['Remove selected']);
    });

    /** What's related can be copied from a read-only field, but not removed from it. */
    it('offers only Copy for a selection on a read-only field', async () => {
      const root = await mountSelected({}, false);

      expect(labels(root)).toEqual(['Copy selected']);
    });
  });
  describe('element actions', () => {
    function menuLabels(root: HTMLElement): string[] {
      const menu = root.querySelector(
        'craft-chip [slot="suffix"] craft-action-menu'
      ) as any;

      return actionLabels(menu);
    }

    /**
     * An element type's extras — an asset's Preview file, Download, Show in
     * folder, Open in Image Editor — are described by the server, so the field
     * renders whatever it's given rather than a fixed list.
     */
    it('renders the action menu the server described', async () => {
      const root = await mount({
        props: {
          elements: [
            {
              id: 5,
              label: 'photo.jpg',
              actions: [
                {
                  label: 'Preview file',
                  icon: 'view',
                  behavior: {type: 'previewFile', assetId: 5},
                },
                {
                  label: 'Download',
                  icon: 'download',
                  behavior: {
                    type: 'download',
                    actionUrl: '/download',
                    params: {assetId: 5},
                  },
                },
                {
                  label: 'Show in folder',
                  icon: 'magnifying-glass',
                  behavior: {type: 'link', href: '/show-in-folder'},
                },
                {
                  label: 'Open in Image Editor',
                  icon: 'edit',
                  behavior: {type: 'editImage', assetId: 5},
                },
              ],
            },
          ],
        },
        value: [5],
      });

      expect(menuLabels(root)).toEqual([
        'Preview file',
        'Download',
        'Show in folder',
        'Open in Image Editor',
        '---',
        'Replace',
        '---',
        'Remove',
      ]);
    });

    // The server can put a rule between its own groups; it survives the mapping
    // into menu items rather than turning into a broken button.
    it('renders a separator the server described', async () => {
      const root = await mount({
        props: {
          elements: [
            {
              id: 5,
              label: 'photo.jpg',
              actions: [
                {
                  label: 'Download',
                  behavior: {type: 'download', actionUrl: '/d', params: {}},
                },
                {type: 'hr'},
                {
                  label: 'Open in Image Editor',
                  behavior: {type: 'editImage', assetId: 5},
                },
              ],
            },
          ],
        },
        value: [5],
      });

      expect(menuLabels(root).slice(0, 3)).toEqual([
        'Download',
        '---',
        'Open in Image Editor',
      ]);
    });

    it('dispatches a described action when its item is clicked', async () => {
      const root = await mount({
        props: {
          elements: [
            {
              id: 5,
              label: 'photo.jpg',
              actions: [
                {
                  label: 'Show in folder',
                  behavior: {type: 'link', href: '/show-in-folder'},
                },
              ],
            },
          ],
        },
        value: [5],
      });
      const open = vi.fn();
      vi.stubGlobal('open', open);

      const menu = root.querySelector(
        'craft-chip [slot="suffix"] craft-action-menu'
      )!;
      menuItem(menu, 'Show in folder').click();

      expect(open).toHaveBeenCalledWith('/show-in-folder', '_self', undefined);
    });

    // The selector modal reports only a label, so a freshly picked element has
    // no descriptors until the next server render.
    it('falls back to client-derived actions for an element with none described', async () => {
      const root = await mount({
        props: {
          elementDisplayName: 'entry',
          elements: [
            {
              id: 5,
              label: 'Some entry',
              url: 'https://example.test',
              canEdit: true,
            },
          ],
        },
        value: [5],
      });

      expect(menuLabels(root)).toEqual([
        'View in a new tab',
        '---',
        'Edit entry',
        'Replace',
        '---',
        'Remove',
      ]);
    });
  });
  describe('card actions', () => {
    const asset = {
      id: 5,
      label: 'photo.jpg',
      canEdit: true,
      actions: [
        {
          label: 'Preview file',
          icon: 'view',
          behavior: {type: 'previewFile', assetId: 5},
        },
      ],
    };

    /**
     * Scoped to the header slot on purpose. `craft-card`'s `actions` slot is
     * fallback content inside its `header` slot, so anything supplied as
     * `slot="actions"` alongside a supplied header is never slotted and never
     * renders — while still matching a plain light-DOM query.
     */
    function cardMenu(root: HTMLElement): any {
      return root.querySelector('craft-card [slot="header"] craft-action-menu');
    }

    /** Selected by its label: `icon` is a property on craft-button, not an attribute. */
    function pencil(root: HTMLElement): HTMLElement | null {
      return root.querySelector(
        'craft-card [slot="header"] craft-button[aria-label="Edit asset"]'
      );
    }

    it('gives a card its action menu', async () => {
      const root = await mount({
        props: {
          viewMode: 'cards',
          elementDisplayName: 'asset',
          elements: [asset],
        },
        value: [5],
      });

      expect(cardMenu(root)).not.toBeNull();
      expect(actionLabels(cardMenu(root))).toContain('Preview file');
    });

    // The pencil covers editing on a card, so the menu doesn't repeat it.
    it('gives a card a pencil to the editor and drops Edit from its menu', async () => {
      const root = await mount({
        props: {
          viewMode: 'cards',
          elementDisplayName: 'asset',
          elements: [asset],
        },
        value: [5],
      });

      expect(pencil(root)).not.toBeNull();
      expect(pencil(root)!.closest('craft-card')).not.toBeNull();
      expect(actionLabels(cardMenu(root))).not.toContain('Edit asset');
    });

    it('opens the editor from the card pencil', async () => {
      const root = await mount({
        props: {
          viewMode: 'cards',
          elementDisplayName: 'asset',
          elements: [asset],
        },
        value: [5],
      });

      pencil(root)!.dispatchEvent(new MouseEvent('click', {bubbles: true}));

      expect(stub.openSlideout).toHaveBeenCalledOnce();
    });

    it('offers no pencil for an element the user can’t edit', async () => {
      const root = await mount({
        props: {
          viewMode: 'cards',
          elementDisplayName: 'asset',
          elements: [{...asset, canEdit: false}],
        },
        value: [5],
      });

      expect(pencil(root)).toBeNull();
    });

    // A chip keeps editing in its menu rather than as a separate control.
    it('keeps Edit in a chip’s menu, with no pencil', async () => {
      const root = await mount({
        props: {
          viewMode: 'list',
          elementDisplayName: 'asset',
          elements: [asset],
        },
        value: [5],
      });
      const menu = root.querySelector(
        'craft-chip [slot="suffix"] craft-action-menu'
      ) as any;

      expect(pencil(root)).toBeNull();
      expect(actionLabels(menu)).toContain('Edit asset');
    });
  });
  describe('thumb actions', () => {
    const asset = {
      id: 5,
      label: 'photo.jpg',
      canEdit: true,
      actions: [
        {
          label: 'Preview file',
          icon: 'view',
          behavior: {type: 'previewFile', assetId: 5},
        },
      ],
    };

    async function mountThumbs() {
      return mount({
        props: {
          viewMode: 'thumbs',
          elementDisplayName: 'asset',
          elements: [asset],
        },
        value: [5],
      });
    }

    function thumbMenu(root: HTMLElement): any {
      return root.querySelector('.thumbsview .thumb-actions craft-action-menu');
    }

    it('gives a thumbnail its action menu', async () => {
      const root = await mountThumbs();

      expect(thumbMenu(root)).not.toBeNull();
      expect(actionLabels(thumbMenu(root))).toContain('Preview file');
    });

    // The label links to the element, so the actions sit in the chip's suffix,
    // apart from it, or reaching for one would navigate instead.
    it('keeps the actions outside the tile link', async () => {
      const root = await mountThumbs();

      expect(thumbMenu(root)!.closest('[slot="suffix"]')).not.toBeNull();
      expect(thumbMenu(root)!.closest('a, .thumb-label')).toBeNull();
    });

    // Thumbs follow the chips: editing lives in the menu, not as its own button.
    it('keeps Edit in the thumbnail menu, with no pencil', async () => {
      const root = await mountThumbs();

      expect(
        root.querySelector('craft-button[aria-label="Edit asset"]')
      ).toBeNull();
      expect(actionLabels(thumbMenu(root))).toContain('Edit asset');
    });
  });
  describe('menu grouping', () => {
    it('never opens or closes on a separator', async () => {
      const root = await mount({props: {elements: [{id: 5, label: 'One'}]}});
      const labels = actionLabels(menus(root)[0]);

      expect(labels.at(0)).not.toBe('---');
      expect(labels.at(-1)).not.toBe('---');
    });

    // A read-only field has no Replace or Remove, so the sections either side
    // of them collapse rather than leaving a stray rule.
    it('drops the separator when a section is empty', async () => {
      const root = await mount({
        props: {
          elementDisplayName: 'entry',
          elements: [{id: 5, label: 'One', canEdit: true}],
        },
        editable: false,
      });

      expect(actionLabels(menus(root)[0])).toEqual(['Edit entry']);
    });
  });
  describe('reordering', () => {
    function handles(root: HTMLElement): HTMLElement[] {
      return [...root.querySelectorAll<HTMLElement>('craft-reorder-button')];
    }

    function orientations(root: HTMLElement): (string | null)[] {
      return handles(root).map((handle) => handle.getAttribute('orientation'));
    }

    it('gives every card a reorder handle when the field is sortable', async () => {
      const root = await mount({props: {viewMode: 'cards'}, value: [5, 6]});

      expect(handles(root)).toHaveLength(2);
    });

    it('offers no handles on a field that can’t be sorted', async () => {
      // One related element: nothing to reorder.
      const root = await mount({props: {viewMode: 'cards'}, value: [5]});

      expect(handles(root)).toHaveLength(0);
    });

    it('reorders the value from a card handle', async () => {
      const root = await mount({props: {viewMode: 'cards'}, value: [5, 6, 7]});

      handles(root)[1]!.dispatchEvent(
        new CustomEvent('craft-reorder', {detail: {direction: 'up'}})
      );
      await nextTick();

      expect(updates.at(-1)).toEqual([6, 5, 7]);
    });

    // Cards drag the selection with them, as Craft 5's did, so a reorder of a
    // selected card lands the whole selection together, in order.
    it('moves the whole selection with a selected card', async () => {
      const root = await mount({
        props: {viewMode: 'cards'},
        value: [5, 6, 7, 8],
      });
      for (const index of [0, 2]) {
        const box = root.querySelectorAll<HTMLInputElement>(
          '.card-grid > li craft-checkbox'
        )[index]!;
        box.checked = true;
        box.dispatchEvent(new Event('change', {bubbles: true}));
      }
      await nextTick();

      handles(root)[2]!.dispatchEvent(
        new CustomEvent('craft-reorder', {detail: {direction: 'down'}})
      );
      await nextTick();

      expect(updates.at(-1)).toEqual([6, 8, 5, 7]);
    });

    /**
     * A wrapping layout runs in reading order, so its moves read as
     * forward/backward; a single column reads as up/down.
     */
    it('moves forward and backward in a card grid', async () => {
      const root = await mount({
        props: {viewMode: 'cards-grid'},
        value: [5, 6],
      });

      expect(orientations(root)).toEqual(['horizontal', 'horizontal']);
    });

    it('moves up and down in a single-column card list', async () => {
      const root = await mount({props: {viewMode: 'cards'}, value: [5, 6]});

      expect(orientations(root)).toEqual(['vertical', 'vertical']);
    });

    it('gives every thumbnail a reorder handle', async () => {
      const root = await mount({props: {viewMode: 'thumbs'}, value: [5, 6]});

      expect(
        root.querySelectorAll('.thumbsview craft-reorder-button')
      ).toHaveLength(2);
    });

    it('reorders the value from a thumbnail handle', async () => {
      const root = await mount({props: {viewMode: 'thumbs'}, value: [5, 6, 7]});

      root
        .querySelectorAll('.thumbsview craft-reorder-button')[1]!
        .dispatchEvent(
          new CustomEvent('craft-reorder', {detail: {direction: 'up'}})
        );
      await nextTick();

      expect(updates.at(-1)).toEqual([6, 5, 7]);
    });

    // A thumbnail grid wraps, so it reads in reading order like a card grid.
    it('moves forward and backward in a thumbnail grid', async () => {
      const root = await mount({props: {viewMode: 'thumbs'}, value: [5, 6]});

      expect(orientations(root)).toEqual(['horizontal', 'horizontal']);
    });

    it('moves forward and backward in an inline list', async () => {
      const root = await mount({
        props: {viewMode: 'list-inline'},
        value: [5, 6],
      });

      expect(orientations(root)).toEqual(['horizontal', 'horizontal']);
    });

    it('moves up and down in a stacked list', async () => {
      const root = await mount({props: {viewMode: 'list'}, value: [5, 6]});

      expect(orientations(root)).toEqual(['vertical', 'vertical']);
    });
  });
  describe('destructive actions', () => {
    // The property, which an item in a closed menu only reflects once it renders.
    function variantOf(menu: Element, label: string): string | undefined {
      return (menuItem(menu, label) as HTMLElement & {variant?: string})
        .variant;
    }

    it('marks the chip’s Remove as danger', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      expect(variantOf(menus(root)[0], 'Remove')).toBe('danger');
    });

    it('leaves the chip’s other actions unstyled', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      // The element's own default, not a variant the descriptor asked for.
      expect(variantOf(menus(root)[0], 'Replace')).toBe('neutral');
    });

    it('marks the toolbar’s Remove selected as danger', async () => {
      const root = await mount({props: {limit: 3}, value: [5, 6]});

      root.querySelector('craft-chip')!.dispatchEvent(
        new CustomEvent('craft-selection-change', {
          detail: {selected: true, shiftKey: false},
        })
      );
      await nextTick();

      const menu = toolbarMenu(root) as any;

      expect(variantOf(menu, 'Remove selected')).toBe('danger');
    });

    // The server flags its own; the mapper turns that into the same variant.
    it('marks a server-described destructive action as danger', async () => {
      const root = await mount({
        props: {
          elements: [
            {
              id: 5,
              label: 'photo.jpg',
              actions: [
                {
                  label: 'Delete asset',
                  destructive: true,
                  behavior: {type: 'link', href: '/x'},
                },
              ],
            },
          ],
        },
        value: [5],
      });

      expect(variantOf(menus(root)[0], 'Delete asset')).toBe('danger');
    });
  });
});
