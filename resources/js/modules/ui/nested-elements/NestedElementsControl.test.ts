import {createApp, h, nextTick, provide, reactive, shallowRef} from 'vue';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {openActionMenus} from '@/test/action-menus';
import {ConfigService} from '@craftcms/ui/services/Config';
import {useAnnouncer} from '@/common/composables/useAnnouncer';
import type {Selectable} from '@/common/composables/useSelectable';
import type {ActionItemButton} from '@/common/types';
import {
  NestedOwnerEditorKey,
  type NestedOwnerContext,
} from '@/modules/elements/nested-owner';
import {registerPreview} from '@/modules/elements/live-preview/previews';
import type {LivePreviewController} from '@/modules/elements/live-preview/useLivePreview';
import type {UiControlPayload} from '../types';
import type {NestedElementsProps, NestedElement} from './nested-elements';
import NestedElementsControl from './NestedElementsControl.vue';
import {provideUiPreview} from '../uiPreview';
import {
  DELETE_ACTION,
  nestedElementAction,
  standardNestedActions,
} from './nested-index.fixture';

const request = vi.hoisted(() => ({post: vi.fn()}));
const actions = vi.hoisted(() => ({run: vi.fn(async () => {})}));
const slideout = vi.hoisted(() => vi.fn().mockResolvedValue(null));
vi.mock('@/common/slideouts', () => ({
  openSlideout: slideout,
}));
const copiedElements = vi.hoisted(() => ({
  value: [] as Array<{type: string; data?: Record<string, unknown>}>,
}));
vi.mock('@/modules/matrix/copied-elements', () => ({
  useCopiedElements: () => shallowRef(copiedElements.value),
}));
vi.mock('@craftcms/ui', async (original) => ({
  ...(await original<Record<string, unknown>>()),
  actionClient: request,
}));
vi.mock('@craftcms/ui/actions.mjs', () => ({runAction: actions.run}));
vi.mock('@/modules/elements/components/ElementCards.vue', () => ({
  default: {
    props: ['data', 'selection', 'itemBehavior', 'selectable', 'readOnly'],
    emits: ['reorder'],
    setup(
      props: {
        data: Array<{
          id: number;
          cardHeaderHtml: string;
          editUrl?: string;
          cardAttributes?: {class?: string};
        }>;
        selection: Selectable<number>;
        selectable: boolean;
        readOnly: boolean;
        itemBehavior?: {
          attrs: (card: {id: number}) => Record<string, unknown>;
        };
      },
      {
        slots,
        emit,
      }: {
        slots: Record<string, (data: unknown) => unknown>;
        emit: (event: 'reorder', from: number, to: number) => void;
      }
    ) {
      return () =>
        h(
          'ul',
          {
            onCraftReorder: (event: CustomEvent<{from: number; to: number}>) =>
              emit('reorder', event.detail.from, event.detail.to),
          },
          props.data.map((card) =>
            h(
              'li',
              {
                key: card.id,
                class: card.cardAttributes?.class,
                ...props.itemBehavior?.attrs(card),
              },
              [
                props.selectable && !props.readOnly
                  ? h('button', {
                      type: 'button',
                      'aria-label': `Select ${card.id}`,
                      onClick: () => props.selection.toggle(card.id),
                    })
                  : null,
                card.editUrl
                  ? h('a', {href: card.editUrl}, `Edit ${card.id}`)
                  : null,
                h('span', {innerHTML: card.cardHeaderHtml}),
                slots.actions?.({element: card}) as never,
              ]
            )
          )
        );
    },
  },
}));
describe('NestedElementsControl', () => {
  let root: HTMLElement;
  let app: ReturnType<typeof createApp>;

  afterEach(() => {
    app?.unmount();
    root?.remove();
    request.post.mockReset();
    actions.run.mockClear();
    slideout.mockClear();
    copiedElements.value = [];
    ConfigService.resetInstance();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  function menuAction(
    elementId: number,
    action: string,
    label: string
  ): ActionItemButton {
    const item = standardNestedActions.find((candidate) =>
      candidate.key.endsWith(
        action === 'copy'
          ? '\\Copy'
          : action === 'duplicate'
            ? '\\Duplicate'
            : '\\Delete'
      )
    )!;

    return nestedElementAction(elementId, item, label) as ActionItemButton;
  }

  function nestedElement(
    element: Pick<NestedElement, 'id'> & Partial<NestedElement>
  ): NestedElement {
    return {
      siteId: null,
      entryTypeId: null,
      ownerId: null,
      capabilities: {
        copyable: true,
        duplicatable: true,
        deletable: true,
      },
      ownerIsCanonical: true,
      isUnpublishedDraft: false,
      ownerIsUnpublishedDraft: false,
      primaryOwnerId: null,
      isCanonical: true,
      editUrl: null,
      cpEditUrl: null,
      actionMenuItems: [],
      cardAttributes: {},
      cardHeaderHtml: '',
      cardActionsHtml: '',
      cardContentHtml: '',
      cardFooterHtml: '',
      cardThumbHtml: '',
      thumbAlignment: 'end',
      ...element,
    };
  }

  function mount(
    options: {
      prepare?: () => Promise<NestedOwnerContext | null>;
      refresh?: () => Promise<void>;
      editable?: boolean;
      preview?: boolean;
      cards?: NestedElement[];
      manager?: Partial<NonNullable<NestedElementsProps['manager']>>;
    } = {}
  ) {
    ConfigService.getInstance().initialize({
      elementTypeNames: {Entry: ['Entry', 'Entries', 'entry', 'entries']},
    });
    vi.stubGlobal('Craft', {
      openSlideout: vi.fn(),
      cp: {},
      broadcaster: new EventTarget(),
    });
    root = document.createElement('div');
    document.body.append(root);
    const control = reactive<UiControlPayload<NestedElementsProps>>({
      type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElements',
      component: 'craft:nested-elements',
      mode: 'editable',
      deltaGroup: ['fields', 'cards'],
      path: ['fields', 'cards'],
      props: {
        viewMode: 'cards' as const,
        manager: {
          ownerElementType: 'Entry',
          ownerId: 31,
          ownerSiteId: 1,
          attribute: 'field:cards',
          fieldId: 7,
          elementType: 'Entry',
          canCreate: false,
          canPaste: false,
          sortable: true,
          createAttributes: [{label: 'Entry', attributes: {}}],
          pasteableData: null,
          ...options.manager,
        },
        cards: options.cards ?? [
          nestedElement({
            id: 14,
            siteId: 1,
            cardHeaderHtml: '<b>Card</b>',
            actionMenuItems: [menuAction(14, 'delete', 'Delete entry')],
          }),
        ],
      },
    });

    const prepare =
      options.prepare ??
      vi.fn(async () => ({
        ownerId: 73,
        ownerIsDerivative: false,
        ownerIsInDerivativeTree: true,
        ownerIsUnpublishedDraft: false,
        requiresDerivative: true,
      }));
    const refresh = options.refresh ?? vi.fn(async () => {});
    app = createApp({
      setup() {
        provide(NestedOwnerEditorKey, {prepare, refresh});
        if (options.preview) {
          provideUiPreview();
        }

        return () =>
          h(NestedElementsControl as any, {
            editable: options.editable ?? true,
            value: null,
            control,
          });
      },
    });
    app.mount(root);

    return {
      control,
      prepare,
      refresh,
    };
  }

  async function action(label: string): Promise<HTMLElement | undefined> {
    openActionMenus(root);
    await nextTick();

    return [...root.querySelectorAll<HTMLElement>('craft-action-item')].find(
      (item) => item.textContent?.trim() === label
    );
  }

  it('does not mutate when owner preparation fails', async () => {
    const prepare = vi.fn().mockResolvedValue(null);
    mount({prepare});

    (await action('Delete entry'))!.click();
    await vi.waitFor(() =>
      expect(root.textContent).toContain('No nested elements were changed')
    );

    expect(prepare).toHaveBeenCalledOnce();
    expect(actions.run).not.toHaveBeenCalled();
  });

  it('does not mutate when draft preparation returns a published owner tree', async () => {
    const prepare = vi.fn().mockResolvedValue({
      ownerId: 31,
      ownerIsDerivative: false,
      ownerIsInDerivativeTree: false,
      ownerIsUnpublishedDraft: false,
      requiresDerivative: true,
    });
    mount({prepare});

    (await action('Delete entry'))!.click();
    await vi.waitFor(() =>
      expect(root.textContent).toContain('Could not prepare the owner draft')
    );

    expect(actions.run).not.toHaveBeenCalled();
  });

  it('uses the prepared owner and refreshes its UI once after a mutation', async () => {
    request.post.mockResolvedValue({data: {}});
    window.confirm = vi.fn().mockReturnValue(true);
    const refresh = vi.fn(async () => {});
    const {prepare} = mount({refresh});

    window.dispatchEvent(
      new CustomEvent('craft:nested-element-action', {
        detail: {
          action: 'element-action',
          elementId: 14,
          item: standardNestedActions.find(
            (candidate) => candidate.key === DELETE_ACTION
          ),
          trigger: document.body,
        },
      })
    );
    await nextTick();

    expect(prepare).not.toHaveBeenCalled();

    (await action('Delete entry'))!.click();
    await vi.waitFor(() => expect(refresh).toHaveBeenCalledOnce());

    expect(prepare).toHaveBeenCalledOnce();
    expect(actions.run).toHaveBeenCalledWith(
      expect.objectContaining({
        url: expect.stringContaining('element-indexes/perform-action'),
        body: expect.objectContaining({
          elementAction: DELETE_ACTION,
          ownerId: 73,
          context: 'embeddedIndex',
          source: '__IMP__',
          elementIds: [14],
        }),
      }),
      expect.anything()
    );
    expect(
      request.post.mock.calls.some(([url]) =>
        String(url).includes('element-indexes/get-elements')
      )
    ).toBe(false);
  });

  it('keeps a dropped card in its new place while the reorder saves, and puts it back if it fails', async () => {
    let rejectReorder!: (error: Error) => void;
    request.post.mockImplementation(
      () =>
        new Promise((_resolve, reject) => {
          rejectReorder = reject;
        })
    );
    const cards = (): NestedElement[] =>
      [14, 15, 16].map((id) => nestedElement({id, siteId: 1}));
    const {control} = mount({cards: cards()});
    const order = (): string[] =>
      [...root.querySelectorAll<HTMLElement>('li')].map(
        (card) => card.dataset.nestedId!
      );

    root
      .querySelector('ul')!
      .dispatchEvent(
        new CustomEvent('craft-reorder', {detail: {from: 0, to: 2}})
      );
    await nextTick();

    expect(order()).toEqual(['15', '16', '14']);

    // Preparing the owner saves its draft, which re-renders the field as it
    // stood before the reorder.
    control.props.cards = cards();
    await nextTick();

    expect(order()).toEqual(['15', '16', '14']);

    await vi.waitFor(() => expect(request.post).toHaveBeenCalled());
    rejectReorder(new Error('Nope'));
    await vi.waitFor(() => expect(order()).toEqual(['14', '15', '16']));
  });

  it('preserves server actions without rebuilding actions from capability flags', async () => {
    const opened = vi.fn();
    window.addEventListener('plugin:open', opened, {once: true});
    mount({
      cards: [
        nestedElement({
          id: 14,
          actionMenuItems: [
            {
              type: 'button',
              label: 'Open in plugin',
              icon: 'star',
              action: {
                type: 'event',
                name: 'plugin:open',
                detail: {elementId: 14},
              },
            },
          ],
        }),
      ],
    });

    expect(await action('Delete entry')).toBeUndefined();
    expect(await action('Duplicate')).toBeUndefined();
    const item = (await action('Open in plugin'))!;
    expect(item).toHaveProperty('icon', 'star');
    item.click();
    await vi.waitFor(() => expect(opened).toHaveBeenCalledOnce());

    expect((opened.mock.calls[0]![0] as CustomEvent).detail.elementId).toBe(14);
    expect(request.post).not.toHaveBeenCalled();
  });

  it.each(['buttons', 'menu'])(
    'creates the chosen type from %s and retains its opener',
    async (presentation) => {
      request.post.mockResolvedValue({
        data: {
          cpEditUrl: '/admin/edit/92',
          element: {id: 92, siteId: 1, draftId: 44},
        },
      });
      const {prepare, refresh} = mount({
        manager: {
          canCreate: true,
          createAttributes: [
            {label: 'Text', icon: 'align-left', attributes: {typeId: 9}},
            {
              label: 'Quote',
              icon: 'quote-left',
              group: presentation === 'menu' ? 'Content' : undefined,
              attributes: {typeId: 17},
            },
          ],
        },
      });
      await nextTick();

      const target =
        presentation === 'menu'
          ? (await action('Quote'))!
          : [
              ...root.querySelectorAll<HTMLElement>('[data-create-element]'),
            ].find((button) => button.textContent?.trim() === 'Add Quote')!;
      const opener =
        presentation === 'menu'
          ? root.querySelector('[data-create-element]')
          : target;

      expect((target as HTMLElement & {icon: string}).icon).toBe('quote-left');
      target.click();
      await vi.waitFor(() => expect(refresh).toHaveBeenCalledOnce());

      expect(prepare).toHaveBeenCalledOnce();
      expect(request.post).toHaveBeenCalledWith(
        expect.stringContaining('elements/create'),
        {elementType: 'Entry', ownerId: 73, fieldId: 7, siteId: 1, typeId: 17}
      );
      const editUrl = new URL(
        slideout.mock.calls[0]![0],
        window.location.origin
      );
      expect(editUrl.pathname).toBe('/admin/actions/elements/edit');
      expect(Object.fromEntries(editUrl.searchParams)).toEqual({
        elementId: '92',
        siteId: '1',
        fieldId: '7',
        ownerId: '73',
        draftId: '44',
        fresh: '1',
      });
      expect(slideout).toHaveBeenCalledWith(
        expect.any(String),
        expect.objectContaining({opener})
      );
    }
  );

  it('restores focus by position when a saved child has a new identity', async () => {
    const refresh = vi.fn(async () => {
      control.props.cards = [
        nestedElement({
          id: 28,
          siteId: 1,
          ownerId: 31,
          editUrl: '/edit/28',
          cardAttributes: {data: {editable: true}},
        }),
      ];
    });
    const {control} = mount({
      refresh,
      cards: [
        nestedElement({
          id: 18,
          siteId: 1,
          ownerId: 31,
          editUrl:
            '/admin/actions/elements/edit?elementId=18&siteId=1&fieldId=7&ownerId=31&draftId=6&prevalidate=1',
          cardAttributes: {data: {editable: true}},
        }),
      ],
    });
    await nextTick();
    const button = root.querySelector<HTMLElement>('[data-edit-element]')!;
    button.click();
    await vi.waitFor(() => expect(slideout).toHaveBeenCalledOnce());
    const editUrl = new URL(slideout.mock.lastCall![0], window.location.origin);
    expect(Object.fromEntries(editUrl.searchParams)).toEqual({
      elementId: '18',
      siteId: '1',
      fieldId: '7',
      ownerId: '31',
      draftId: '6',
      prevalidate: '1',
    });
    const options = slideout.mock.lastCall![1];

    options.opener.focus();
    await vi.waitFor(() =>
      expect(document.activeElement?.getAttribute('href')).toContain(
        'elementId=18'
      )
    );
    options.onSaved();
    options.opener.focus();
    await vi.waitFor(() => {
      expect(refresh).toHaveBeenCalledOnce();
      expect(document.activeElement?.getAttribute('href')).toBe('/edit/28');
    });
  });

  it('uses the refreshed server edit URL after preparing an owner draft', async () => {
    const serverEditUrl =
      '/admin/actions/elements/edit?elementId=18&siteId=1&fieldId=7&ownerId=31';
    const {control} = mount({
      cards: [
        nestedElement({
          id: 18,
          siteId: 1,
          ownerId: 31,
          editUrl: serverEditUrl,
          cardAttributes: {data: {editable: true}},
        }),
      ],
    });
    await nextTick();

    root.querySelector<HTMLAnchorElement>('a[href]')!.click();
    await vi.waitFor(() => expect(slideout).toHaveBeenCalledOnce());
    expect(await slideout.mock.lastCall![1].prepareNestedOwner()).toBe(73);

    control.props.cards = [
      nestedElement({
        id: 18,
        siteId: 1,
        ownerId: 31,
        editUrl: serverEditUrl,
        cardAttributes: {data: {editable: true}},
      }),
    ];
    await nextTick();
    root.querySelector<HTMLAnchorElement>('a[href]')!.click();
    await vi.waitFor(() => expect(slideout).toHaveBeenCalledTimes(2));

    expect(
      new URL(
        slideout.mock.lastCall![0],
        window.location.origin
      ).searchParams.get('ownerId')
    ).toBe('31');
  });

  it('opens the entry’s own edit page in a new tab on a modified click', async () => {
    const open = vi.spyOn(window, 'open').mockReturnValue(null);
    mount({
      cards: [
        nestedElement({
          id: 18,
          editUrl: '/admin/actions/elements/edit?elementId=18',
          cpEditUrl: '/admin/entries/pages/18',
          cardAttributes: {data: {editable: true}},
        }),
      ],
    });
    await nextTick();

    root
      .querySelector('[data-nested-id="18"] span')!
      .dispatchEvent(
        new MouseEvent('dblclick', {bubbles: true, ctrlKey: true})
      );

    expect(open).toHaveBeenCalledWith(
      '/admin/entries/pages/18',
      '_blank',
      'noopener'
    );
    expect(slideout).not.toHaveBeenCalled();
  });

  it('reloads Live Preview on each nested editor save', async () => {
    const preview = {refresh: vi.fn(async () => {})};
    const unregister = registerPreview(
      preview as unknown as LivePreviewController
    );
    mount({
      cards: [
        nestedElement({
          id: 41,
          editUrl: '/admin/actions/elements/edit?elementId=41',
          cardAttributes: {data: {editable: true}},
        }),
      ],
    });
    await nextTick();
    root
      .querySelector('[data-nested-id="41"] span')!
      .dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));
    await vi.waitFor(() => expect(slideout).toHaveBeenCalledOnce());
    const {onSaved} = slideout.mock.lastCall![1];

    onSaved({draft: true});
    expect(preview.refresh).toHaveBeenCalledOnce();
    onSaved();
    expect(preview.refresh).toHaveBeenCalledTimes(2);
    unregister();
  });

  it('refreshes the owner once a nested editor’s draft saves settle', async () => {
    const {refresh} = mount({
      cards: [
        nestedElement({
          id: 41,
          editUrl: '/admin/actions/elements/edit?elementId=41',
          cardAttributes: {data: {editable: true}},
        }),
      ],
    });
    await nextTick();
    root
      .querySelector('[data-nested-id="41"] span')!
      .dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));
    await vi.waitFor(() =>
      expect(
        slideout.mock.calls.find(([url]) => url.includes('elementId=41'))
      ).toBeDefined()
    );
    const {onSaved} = slideout.mock.calls.find(([url]) =>
      url.includes('elementId=41')
    )![1];

    vi.useFakeTimers();
    onSaved({draft: true});
    onSaved({draft: true});
    await vi.advanceTimersByTimeAsync(999);
    expect(refresh).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1);
    expect(refresh).toHaveBeenCalledOnce();

    onSaved({draft: true});
    onSaved();
    await vi.advanceTimersByTimeAsync(1000);
    expect(refresh).toHaveBeenCalledTimes(2);
  });

  it('announces deletion and passes the standard confirmation to the action runner', async () => {
    const {refresh} = mount();

    (await action('Delete entry'))!.click();
    expect(useAnnouncer().announcement.value).toBe('Loading');
    await vi.waitFor(() => expect(refresh).toHaveBeenCalledOnce());

    expect(actions.run).toHaveBeenCalledWith(
      expect.objectContaining({
        confirm: 'Are you sure you want to delete the selected entries?',
      }),
      expect.anything()
    );
    await vi.waitFor(() =>
      expect(useAnnouncer().announcement.value).toBe('Loading complete')
    );
  });

  it('offers paste only for copied entries with an allowed entry type', async () => {
    copiedElements.value = [
      {type: 'Entry', data: {entryTypeId: 17}},
      {type: 'Entry', data: {entryTypeId: 23}},
    ];
    mount({
      manager: {
        canPaste: true,
        canCreate: true,
        pasteableData: {attribute: 'entryTypeId', values: [17, 23]},
      },
    });
    await nextTick();

    expect(
      [...root.querySelectorAll('craft-button')].some(
        (button) => button.textContent?.trim() === 'Paste entries'
      )
    ).toBe(true);
  });

  it('hides paste when a copied entry type is not allowed', async () => {
    copiedElements.value = [{type: 'Entry', data: {entryTypeId: 41}}];
    mount({
      manager: {
        canPaste: true,
        canCreate: true,
        pasteableData: {attribute: 'entryTypeId', values: [17, 23]},
      },
    });
    await nextTick();

    expect(root.textContent).not.toContain('Paste entry');
  });

  it('does not expose selection or mutation actions in read-only mode', async () => {
    const {prepare} = mount({
      editable: false,
      cards: [
        nestedElement({
          id: 14,
          editUrl: '/edit/14',
          cardAttributes: {
            data: {editable: true},
          },
          actionMenuItems: [
            menuAction(14, 'delete', 'Delete entry'),
            menuAction(14, 'duplicate', 'Duplicate'),
          ],
        }),
      ],
    });

    expect(root.querySelector('[aria-label="Select 14"]')).toBeNull();
    expect(await action('Delete entry')).toBeUndefined();
    expect(await action('Duplicate')).toBeUndefined();

    await nextTick();
    root.querySelector<HTMLElement>('[data-edit-element]')!.click();
    await vi.waitFor(() => expect(slideout).toHaveBeenCalledOnce());
    expect(slideout.mock.lastCall![0]).toBe('/edit/14');
    expect(slideout.mock.lastCall![1].prepareNestedOwner).toBeUndefined();
    expect(prepare).not.toHaveBeenCalled();
  });

  function selectionToolbar(): HTMLElement | null {
    return root.querySelector('.element-selections-header');
  }

  /** A card's delete item, with the label it takes for several cards. */
  function deleteItem(elementId: number): ActionItemButton {
    const item = menuAction(elementId, 'delete', 'Delete entry');
    const action = item.action as unknown as {detail: Record<string, unknown>};

    return {
      ...item,
      action: {
        ...action,
        detail: {...action.detail, bulkLabel: 'Delete selected entries'},
      },
    } as unknown as ActionItemButton;
  }

  function twoCards(): NestedElement[] {
    return [14, 15].map((id) =>
      nestedElement({id, siteId: 1, actionMenuItems: [deleteItem(id)]})
    );
  }

  it('labels Select all until cards are selected, then counts them', async () => {
    mount({cards: twoCards()});
    await nextTick();

    const selectAll = selectionToolbar()!.querySelector(
      'craft-checkbox'
    ) as HTMLElement & {labelSrOnly: boolean};
    expect(selectAll.labelSrOnly).toBe(false);

    root.querySelector<HTMLElement>('[aria-label="Select 14"]')!.click();
    await nextTick();

    expect(selectAll.labelSrOnly).toBe(true);
    expect(selectionToolbar()!.textContent).toContain('1 entry selected');
  });

  it('runs the toolbar’s actions on every selected card', async () => {
    const {refresh} = mount({cards: twoCards()});
    await nextTick();
    root.querySelector<HTMLElement>('[aria-label="Select 14"]')!.click();
    root.querySelector<HTMLElement>('[aria-label="Select 15"]')!.click();
    await nextTick();

    openActionMenus(selectionToolbar()!);
    await nextTick();
    const items = [
      ...selectionToolbar()!.querySelectorAll<HTMLElement>('craft-action-item'),
    ];
    expect(items.map((item) => item.textContent?.trim())).toEqual([
      'Delete selected',
    ]);

    items[0]!.click();
    await vi.waitFor(() => expect(refresh).toHaveBeenCalledOnce());
    expect(actions.run).toHaveBeenLastCalledWith(
      expect.objectContaining({
        body: expect.objectContaining({elementIds: [14, 15]}),
      }),
      expect.anything()
    );
  });

  it('names a selected card’s menu items for the whole selection', async () => {
    mount({cards: twoCards()});
    await nextTick();
    const labels = async () => {
      const card = root.querySelector<HTMLElement>('li[data-nested-id="14"]')!;
      openActionMenus(card);
      await nextTick();

      return [...card.querySelectorAll('craft-action-item')].map((item) =>
        item.textContent?.trim()
      );
    };

    root.querySelector<HTMLElement>('[aria-label="Select 14"]')!.click();
    await nextTick();
    expect(await labels()).toEqual(['Delete entry']);

    root.querySelector<HTMLElement>('[aria-label="Select 15"]')!.click();
    await nextTick();
    expect(await labels()).toEqual(['Delete selected entries']);
  });

  it('offers no selection when the field is limited to one entry and holds one', async () => {
    mount({manager: {maxElements: 1}});
    await nextTick();

    expect(selectionToolbar()).toBeNull();
    expect(root.querySelector('[aria-label="Select 14"]')).toBeNull();
  });

  it('keeps the selection when a field limited to one entry holds more', async () => {
    mount({manager: {maxElements: 1}, cards: twoCards()});
    await nextTick();

    expect(selectionToolbar()).not.toBeNull();
    expect(root.querySelector('[aria-label="Select 15"]')).not.toBeNull();
  });

  it('opens cards in a new tab rather than a slideout in a preview', async () => {
    mount({
      editable: false,
      preview: true,
      cards: [
        nestedElement({
          id: 14,
          editUrl: '/edit/14',
          cardAttributes: {data: {editable: true, label: 'Intro'}},
        }),
        nestedElement({
          id: 15,
          editUrl: '/edit/15',
          cardAttributes: {data: {}},
        }),
      ],
    });
    await nextTick();

    expect(root.querySelector('[data-edit-element]')).toBeNull();
    const links = root.querySelectorAll<HTMLElement>('[data-open-element]');
    expect(links).toHaveLength(1);
    expect(links[0]!.getAttribute('href')).toBe('/edit/14');
    expect((links[0] as HTMLElement & {target: string}).target).toBe('_blank');
    expect(links[0]!.getAttribute('aria-label')).toBe(
      'Open Intro in a new tab'
    );
  });

  it('gives the edit button the card’s color, like its action menu button', async () => {
    mount({
      cards: [
        nestedElement({
          id: 18,
          siteId: 1,
          ownerId: 31,
          editUrl: '/admin/actions/elements/edit?elementId=18',
          cardAttributes: {data: {editable: true}},
        }),
      ],
    });
    await nextTick();

    expect(
      root.querySelector('[data-edit-element]')!.hasAttribute('inherit')
    ).toBe(true);
  });

  it('marks invalid cards without requesting index data', async () => {
    mount();
    const control = root.querySelector('.nested-elements')!;
    control.dispatchEvent(
      new CustomEvent('craft:nested-validation', {
        bubbles: true,
        detail: {ids: [14]},
      })
    );
    await nextTick();

    expect(root.querySelector('[data-nested-id="14"]')?.classList).toContain(
      'error'
    );
    expect(request.post).not.toHaveBeenCalled();
  });
});
