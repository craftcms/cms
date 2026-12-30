import {router} from '@inertiajs/vue3';
import {createApp, defineComponent, type ComputedRef} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {openSlideout} from '@/common/slideouts';
import type {ActionItem} from '@/common/types';
import {
  openImageEditorDialog,
  type ImageEditorSettings,
} from '@/modules/image-editor/open-image-editor-dialog';
import {elevatedSessionManager} from '@/modules/auth/elevated-session/manager';
import {openUiModal} from '@/modules/ui/open-ui-modal';
import {
  createElementActionMenu,
  useElementActionMenu,
  type ElementActionMenuItem,
} from './useElementActionMenu';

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

vi.mock('@/common/slideouts', () => ({openSlideout: vi.fn()}));
vi.mock('@/modules/image-editor/open-image-editor-dialog', () => ({
  openImageEditorDialog: vi.fn(async () => ({
    closed: new Promise<void>(() => {}),
  })),
}));
vi.mock('@/modules/ui/open-ui-modal', () => ({openUiModal: vi.fn()}));

const {actionPost, deletionManagers} = vi.hoisted(() => ({
  actionPost: vi.fn(),
  deletionManagers: [] as Array<{settings: {onSuccess: () => void}}>,
}));

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<Record<string, unknown>>()),
  actionClient: {post: actionPost},
}));

const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  confirmInDialog,
}));

vi.mock('@/modules/element-deletion-manager', () => ({
  ElementDeletionManager: vi.fn(function (
    this: unknown,
    _type: string,
    _ids: number[],
    settings: {onSuccess: () => void}
  ) {
    deletionManagers.push({settings});
  }),
}));

describe('useElementActionMenu', () => {
  let app: ReturnType<typeof createApp>;
  let container: HTMLElement;

  beforeEach(() => {
    window.Craft = Object.assign(Object.create(null), {
      csrfTokenName: 'CRAFT_CSRF_TOKEN',
      csrfTokenValue: 'token-value',
      cp: {},
    });
  });

  afterEach(() => {
    app?.unmount();
    container?.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    delete window.Craft;
  });

  function mount(
    items: Array<ElementActionMenuItem>
  ): ComputedRef<Array<ActionItem>> {
    let menu!: ComputedRef<Array<ActionItem>>;

    container = document.createElement('div');
    document.body.append(container);
    app = createApp(
      defineComponent({
        setup() {
          menu = useElementActionMenu(() => items);

          return () => null;
        },
      })
    );
    app.mount(container);

    return menu;
  }

  /** Clicks the menu's only item. Every case here builds exactly one. */
  function activate(menu: ComputedRef<Array<ActionItem>>): void {
    const item = menu.value[0];
    if (!item || !('onClick' in item)) {
      throw new Error('Expected one button action.');
    }
    item.onClick?.(new Event('click'));
  }

  it('opens a slideout behavior in a Vue slideout', () => {
    activate(
      mount([
        {
          label: 'Section settings',
          behavior: {type: 'slideout', url: '/admin/settings/sections/1'},
        },
      ])
    );

    expect(openSlideout).toHaveBeenCalledWith('/admin/settings/sections/1', {});
  });

  it('opens its slideout with the menu item as the opener', () => {
    container = document.createElement('div');
    container.innerHTML = `
      <craft-action-menu>
        <button slot="invoker">Actions</button>
        <div slot="content" hidden><craft-action-item></craft-action-item></div>
      </craft-action-menu>
    `;
    document.body.append(container);
    const element = container.querySelector('craft-action-item')!;
    const [item] = createElementActionMenu()([
      {
        label: 'Entry type settings',
        behavior: {type: 'slideout', url: '/admin/settings/entry-types/3'},
      },
    ]);
    if (!item || !('onClick' in item) || !item.onClick) {
      throw new Error('Expected a button action.');
    }
    element.addEventListener('click', item.onClick);

    (element as HTMLElement).click();

    const [url, options] = vi.mocked(openSlideout).mock.lastCall!;
    expect(url).toBe('/admin/settings/entry-types/3');
    expect(options).toEqual({opener: element});
  });

  it('dispatches an event behavior on the window with its detail and trigger', () => {
    container = document.createElement('div');
    container.innerHTML = '<craft-action-item></craft-action-item>';
    document.body.append(container);
    const element = container.querySelector('craft-action-item')!;
    const listener = vi.fn();
    window.addEventListener('my-plugin:open', listener);
    const [item] = createElementActionMenu()([
      {
        label: 'Open my editor',
        behavior: {
          type: 'event',
          name: 'my-plugin:open',
          detail: {elementId: 12},
        },
      },
    ]);
    if (!item || !('onClick' in item) || !item.onClick) {
      throw new Error('Expected a button action.');
    }
    element.addEventListener('click', item.onClick);

    (element as HTMLElement).click();
    window.removeEventListener('my-plugin:open', listener);

    expect(listener).toHaveBeenCalledOnce();
    const {detail} = listener.mock.calls[0]![0] as CustomEvent;
    expect(detail.elementId).toBe(12);
    expect(detail.trigger).toBe(element);
  });

  it("opens the sidebar's entry type rather than the saved one", () => {
    window.Craft!.baseCpUrl = '/admin';
    const toActionItems = createElementActionMenu({
      currentEntryTypeId: () => 7,
    });
    const [item] = toActionItems([
      {
        label: 'Entry type settings',
        behavior: {
          type: 'slideout',
          url: '/admin/settings/entry-types/3',
          entryTypeFromField: true,
        },
      },
    ]);

    if (!item || !('onClick' in item)) {
      throw new Error('Expected a button action.');
    }
    item.onClick?.(new MouseEvent('click'));

    expect(openSlideout).toHaveBeenCalledWith(
      '/admin/settings/entry-types/7',
      {}
    );
  });

  it('posts a submit behavior with its params and redirect', () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);

    const menu = mount([
      {
        label: 'Activate account',
        behavior: {
          type: 'submit',
          actionUrl: '/actions/users/activate-user',
          params: {userId: 5},
          redirect: 'encrypted',
        },
      },
    ]);

    activate(menu);

    expect(post).toHaveBeenCalledWith('/actions/users/activate-user', {
      userId: 5,
      redirect: 'encrypted',
    });
  });

  it('asks before a submit behavior in a dialog named for the item, and stops when it’s dismissed', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);
    confirmInDialog.mockResolvedValueOnce(false);

    const menu = mount([
      {
        label: 'Deactivate',
        destructive: true,
        behavior: {
          type: 'submit',
          actionUrl: '/actions/users/deactivate-user',
          confirm: 'Are you sure?',
        },
      },
    ]);

    activate(menu);

    expect(confirmInDialog).toHaveBeenCalledWith({
      label: 'Deactivate',
      message: 'Are you sure?',
      confirmLabel: 'Deactivate',
      variant: 'danger',
    });
    await new Promise((resolve) => setTimeout(resolve));
    expect(post).not.toHaveBeenCalled();

    confirmInDialog.mockResolvedValueOnce(true);
    activate(menu);
    await vi.waitFor(() =>
      expect(post).toHaveBeenCalledWith('/actions/users/deactivate-user', {})
    );
  });

  it('re-authenticates before a submit behavior that asks for it', async () => {
    // Stands in for the password prompt: confirm straight away.
    const requireElevatedSession = vi
      .spyOn(elevatedSessionManager, 'require')
      .mockResolvedValue(true);
    const post = vi.spyOn(router, 'post').mockImplementation(() => undefined);

    const menu = mount([
      {
        label: 'Sign in as user',
        behavior: {
          type: 'submit',
          actionUrl: '/actions/users/impersonate',
          params: {userId: 5},
          requireElevatedSession: true,
        },
      },
    ]);

    activate(menu);

    expect(requireElevatedSession).toHaveBeenCalled();
    await vi.waitFor(() =>
      expect(post).toHaveBeenCalledWith('/actions/users/impersonate', {
        userId: 5,
      })
    );
  });

  it('submits a download as a real form, so the browser handles the file', () => {
    const submit = vi
      .spyOn(HTMLFormElement.prototype, 'submit')
      .mockImplementation(function (this: HTMLFormElement) {
        // The form removes itself right after submitting, so the fields are
        // read here rather than from the document afterwards.
        fields = Object.fromEntries(
          [...this.querySelectorAll('input')].map((input) => [
            input.name,
            input.value,
          ])
        );
        action = this.action;
      });

    let fields: Record<string, string> = {};
    let action = '';

    const menu = mount([
      {
        label: 'Download',
        behavior: {
          type: 'download',
          actionUrl: 'https://example.test/actions/assets/download-asset',
          params: {assetId: 7},
        },
      },
    ]);

    activate(menu);

    expect(submit).toHaveBeenCalled();
    expect(action).toBe('https://example.test/actions/assets/download-asset');
    expect(fields).toEqual({
      CRAFT_CSRF_TOKEN: 'token-value',
      assetId: '7',
    });
    expect(document.querySelector('form')).toBeNull();
  });

  it('opens a formModal behavior and reloads the page once it’s submitted', () => {
    const reload = vi
      .spyOn(router, 'reload')
      .mockImplementation(() => undefined);

    activate(
      mount([
        {
          label: 'Receive',
          behavior: {
            type: 'formModal',
            modalUrl: 'things/receive-modal',
            actionUrl: 'things/receive',
            params: {thingId: 4},
          },
        },
      ])
    );

    expect(openUiModal).toHaveBeenCalledWith({
      modalUrl: 'things/receive-modal',
      actionUrl: 'things/receive',
      params: {thingId: 4},
      onSubmitted: expect.any(Function),
    });
    expect(reload).not.toHaveBeenCalled();

    vi.mocked(openUiModal).mock.lastCall![0].onSubmitted!({});

    expect(reload).toHaveBeenCalled();
  });

  describe('editImage', () => {
    const settings: ImageEditorSettings = {
      assetId: 7,
      filename: 'photo.jpg',
      focalPoint: null,
      imageWidth: 800,
      imageHeight: 600,
      imageEditorRatios: {Square: 1},
      allowDegreeFractions: false,
      orientation: 'ltr',
    };

    function openEditor(): (result: {newAssetId?: number}) => void {
      activate(
        mount([
          {
            label: 'Open in Image Editor',
            behavior: {type: 'editImage', assetId: 7, settings},
          },
        ])
      );

      expect(openImageEditorDialog).toHaveBeenCalledWith(
        settings,
        expect.any(Function)
      );

      return vi.mocked(openImageEditorDialog).mock.lastCall![1]!;
    }

    it('reloads the page once the image is saved in place', () => {
      const reload = vi
        .spyOn(router, 'reload')
        .mockImplementation(() => undefined);

      openEditor()({});

      expect(reload).toHaveBeenCalled();
    });

    it('leaves the page alone when the image is saved as a new asset', () => {
      const reload = vi
        .spyOn(router, 'reload')
        .mockImplementation(() => undefined);

      openEditor()({newAssetId: 8});

      expect(reload).not.toHaveBeenCalled();
    });
  });

  describe('inside a slideout', () => {
    function slideoutController() {
      return {
        instance: {id: 'slideout-1', containerId: 'container-1'},
        close: vi.fn(),
        reload: vi.fn().mockResolvedValue(undefined),
        saved: vi.fn().mockReturnValue(true),
      };
    }

    function activateIn(
      slideout: ReturnType<typeof slideoutController>,
      item: ElementActionMenuItem
    ): void {
      const [action] = createElementActionMenu({slideout: slideout as never})([
        item,
      ]);
      if (!action || !('onClick' in action)) {
        throw new Error('Expected a button action.');
      }
      action.onClick?.(new MouseEvent('click'));
    }

    beforeEach(() => {
      actionPost.mockReset();
      deletionManagers.length = 0;
      window.Craft!.cp = {} as never;
    });

    it('submits without visiting, then reloads the panel', async () => {
      const visit = vi
        .spyOn(router, 'post')
        .mockImplementation(() => undefined);
      actionPost.mockResolvedValue({data: {message: 'Entry is valid.'}});
      const slideout = slideoutController();

      activateIn(slideout, {
        label: 'Validate entry',
        behavior: {
          type: 'submit',
          actionUrl: '/actions/elements/validate',
          params: {elementId: 5},
          redirect: 'encrypted',
        },
      });

      await vi.waitFor(() => expect(slideout.reload).toHaveBeenCalledOnce());
      expect(visit).not.toHaveBeenCalled();
      expect(actionPost).toHaveBeenCalledWith('/actions/elements/validate', {
        elementId: 5,
      });
      expect(messages.showNotice).toHaveBeenCalledWith('Entry is valid.');
      expect(slideout.saved).toHaveBeenCalledWith({
        draft: true,
        data: {message: 'Entry is valid.'},
      });
      expect(slideout.close).not.toHaveBeenCalled();
    });

    it('closes the panel after a destructive submission', async () => {
      actionPost.mockResolvedValue({data: {}});
      const slideout = slideoutController();

      activateIn(slideout, {
        label: 'Delete draft',
        destructive: true,
        behavior: {
          type: 'submit',
          actionUrl: '/actions/elements/delete-draft',
          params: {draftId: 3},
        },
      });

      await vi.waitFor(() =>
        expect(slideout.close).toHaveBeenCalledWith({force: true})
      );
      expect(slideout.saved).toHaveBeenCalledWith({data: {}});
      expect(slideout.reload).not.toHaveBeenCalled();
    });

    it('reports a failed submission without touching the panel', async () => {
      actionPost.mockRejectedValue({
        response: {data: {message: 'Couldn’t validate entry.'}},
      });
      const slideout = slideoutController();

      activateIn(slideout, {
        label: 'Validate entry',
        behavior: {type: 'submit', actionUrl: '/actions/elements/validate'},
      });

      await vi.waitFor(() =>
        expect(messages.showError).toHaveBeenCalledWith(
          'Couldn’t validate entry.'
        )
      );
      expect(slideout.saved).not.toHaveBeenCalled();
      expect(slideout.reload).not.toHaveBeenCalled();
    });

    it('closes the panel rather than navigating after a deletion', () => {
      const visit = vi
        .spyOn(router, 'visit')
        .mockImplementation(() => undefined);
      const slideout = slideoutController();

      activateIn(slideout, {
        label: 'Delete entry',
        destructive: true,
        behavior: {
          type: 'delete',
          elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
          elementId: 5,
          siteId: 1,
          confirm: 'Are you sure?',
          redirect: '/admin/entries',
        },
      });
      deletionManagers[0]!.settings.onSuccess();

      expect(slideout.saved).toHaveBeenCalledOnce();
      expect(slideout.close).toHaveBeenCalledWith({force: true});
      expect(visit).not.toHaveBeenCalled();
    });

    it('reloads the panel once an image is saved in place', () => {
      const reload = vi
        .spyOn(router, 'reload')
        .mockImplementation(() => undefined);
      const slideout = slideoutController();

      activateIn(slideout, {
        label: 'Open in Image Editor',
        behavior: {
          type: 'editImage',
          assetId: 7,
          settings: {} as ImageEditorSettings,
        },
      });
      vi.mocked(openImageEditorDialog).mock.lastCall![1]!({});

      expect(slideout.reload).toHaveBeenCalledOnce();
      expect(reload).not.toHaveBeenCalled();
    });

    it('hands an image saved as a new asset to the opener, then closes', () => {
      const slideout = slideoutController();

      activateIn(slideout, {
        label: 'Open in Image Editor',
        behavior: {
          type: 'editImage',
          assetId: 7,
          settings: {} as ImageEditorSettings,
        },
      });
      vi.mocked(openImageEditorDialog).mock.lastCall![1]!({newAssetId: 8});

      expect(slideout.saved).toHaveBeenCalledWith({
        data: {replacedAssetId: 7, newAssetId: 8},
      });
      expect(slideout.close).toHaveBeenCalledWith({force: true});
    });
  });
});
