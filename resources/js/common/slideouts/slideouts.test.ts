import {
  createApp,
  defineComponent,
  h,
  isProxy,
  nextTick,
  ref,
  shallowRef,
  type Component,
} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {computeAccessibleName} from 'dom-accessibility-api';
import type {ScreenPageProps} from '@/common/composables/screen';
import type {UiPayload} from '@/modules/ui/types';
import {registerPreview} from '@/modules/elements/live-preview/previews';
import type {LivePreviewController} from '@/modules/elements/live-preview/useLivePreview';
import {standInCheckVisibility} from '@/test/check-visibility';

const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', () => ({confirmInDialog}));

const fetchSlideoutPage = vi.fn();

// The real save controls are web components the test DOM can't construct.
// Record what the footer hands them instead.
const saveMenu = vi.hoisted(() => ({
  actions: null as null | Array<{label?: string; onClick?: () => void}>,
}));

vi.mock('@/common/components/FormActions.vue', async () => {
  const {h} = await import('vue');

  return {
    default: {
      name: 'FormActions',
      props: ['form', 'actionItems'],
      setup(
        props: {actionItems: typeof saveMenu.actions},
        {slots}: {slots: Record<string, () => unknown>}
      ) {
        return () => {
          saveMenu.actions = props.actionItems;

          return h(
            'div',
            {class: 'form-actions'},
            slots['primary-action']?.() as never
          );
        };
      },
    },
  };
});

const {
  closeAllSlideouts,
  closeSlideout,
  notifySlideoutSaved,
  openSlideout,
  openSlideoutWith,
  reloadSlideout,
  setSlideoutPageLoader,
  setSlideoutDirtyCheck,
  setSlideoutBusy,
  setSlideoutSettle,
  slideoutPanels,
} = await import('./store');
const {registerPanel, stackedPanels, unregisterPanel} =
  await import('./panel-stack');
const SlideoutPanel = (await import('./SlideoutPanel.vue')).default;
const {useSlideoutControl} = await import('./useSlideout');
const LayoutSlot = (await import('@/common/components/LayoutSlot.vue')).default;
const {useAppLayout} = await import('@/common/composables/useAppLayout');

const apps: Array<{unmount(): void; root: HTMLElement}> = [];

function required<T>(value: T | null | undefined, message: string): T {
  if (value === null || value === undefined) throw new Error(message);

  return value;
}

function mount(component: Component, props?: ScreenPageProps): HTMLElement {
  const root = document.createElement('div');
  document.body.appendChild(root);
  const app = createApp(component, props);
  app.config.compilerOptions.isCustomElement = (tag) => tag.includes('-');
  app.mount(root);
  apps.push({unmount: () => app.unmount(), root});

  return root;
}

beforeEach(() => {
  fetchSlideoutPage.mockReset();
  setSlideoutPageLoader(fetchSlideoutPage);
});

afterEach(() => {
  setSlideoutPageLoader();
  closeAllSlideouts();

  while (apps.length) {
    const entry = required(apps.pop(), 'Expected a mounted app.');
    entry.unmount();
    entry.root.remove();
  }

  document.body.innerHTML = '';
});

/** An opener sitting inside a rendered panel, as the DOM would have it. */
function openerInPanel(panelId: string): HTMLElement {
  const panel = document.createElement('div');
  panel.dataset.slideoutId = panelId;
  const button = document.createElement('button');
  panel.appendChild(button);
  document.body.appendChild(panel);

  return button;
}

describe('slideout store', () => {
  standInCheckVisibility();

  it('nests a panel opened from inside another', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const first = (await openSlideout('/a'))!;
    await openSlideout('/b', {opener: openerInPanel(first.id)});

    const panels = slideoutPanels();

    expect(panels).toHaveLength(2);
    expect(panels.map((p) => p.href)).toEqual(['/a', '/b']);
    // The container id is what the server namespaces inputs against, so two
    // slideouts of the same screen must not share one.
    expect(panels[0]!.containerId).not.toBe(panels[1]!.containerId);
  });

  it('nests a panel opened from inside a web component in another', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const first = (await openSlideout('/a'))!;
    const host = document.createElement('div');
    openerInPanel(first.id).after(host);
    const button = document.createElement('button');
    host.attachShadow({mode: 'open'}).append(button);
    await openSlideout('/b', {opener: button});

    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a', '/b']);
  });

  it('nests a panel opened from a popover mounted outside the panel it was opened in', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const first = (await openSlideout('/a'))!;
    // As the Markdown field's link popover is: on <body>, anchored to its
    // toolbar button in the panel
    const popover = document.createElement('craft-popover') as HTMLElement & {
      anchor?: HTMLElement;
    };
    popover.anchor = openerInPanel(first.id);
    const button = document.createElement('button');
    popover.append(button);
    document.body.append(popover);
    await openSlideout('/b', {opener: button});

    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a', '/b']);
  });

  it('replaces the open panel when opened from the base page again', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    // Double-clicking a second row on an index: the opener is in the page, not
    // in a panel, so this swaps rather than stacks.
    await openSlideout('/a', {opener: document.createElement('button')});
    await openSlideout('/b', {opener: document.createElement('button')});

    expect(slideoutPanels().map((p) => p.href)).toEqual(['/b']);
  });

  it('drops deeper panels when reopening from an outer one', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const first = (await openSlideout('/a'))!;
    const opener = openerInPanel(first.id);
    await openSlideout('/b', {opener});
    await openSlideout('/c', {opener});

    // `/c` was opened from the first panel, so it takes `/b`'s place.
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a', '/c']);
  });

  it('closes nested panels along with the one they were opened from', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const first = (await openSlideout('/a'))!;
    await openSlideout('/b', {opener: openerInPanel(first.id)});

    void closeSlideout(first.id);

    // The nested panel has nowhere to sit once its parent is gone.
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('stays open while busy, unless forced', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const panel = (await openSlideout('/a'))!;
    setSlideoutBusy(panel.id, true);

    void closeSlideout(panel.id);
    expect(slideoutPanels()).toHaveLength(1);

    // Nor does opening another panel replace it.
    await openSlideout('/b');
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a']);

    setSlideoutBusy(panel.id, false);
    void closeSlideout(panel.id);
    expect(slideoutPanels()).toHaveLength(0);

    const forced = (await openSlideout('/a'))!;
    setSlideoutBusy(forced.id, true);
    void closeSlideout(forced.id, {force: true});
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('sends the container id with the request', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const panel = required(
      await openSlideout('/a'),
      'Expected the failed slideout.'
    );

    expect(fetchSlideoutPage).toHaveBeenCalledWith('/a', panel.containerId);
  });

  it('restores focus to the opener on close', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });

    const opener = document.createElement('button');
    document.body.appendChild(opener);
    const focus = vi.spyOn(opener, 'focus');

    const panel = (await openSlideout('/a', {opener}))!;
    void closeSlideout(panel.id);

    expect(focus).toHaveBeenCalled();
    expect(slideoutPanels()).toHaveLength(0);

    opener.remove();
  });

  it('focuses what returnFocus returns on close', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
    const hidden = document.createElement('div');
    hidden.hidden = true;
    const opener = document.createElement('button');
    hidden.appendChild(opener);
    const target = document.createElement('button');
    document.body.append(hidden, target);
    const returnFocus = vi.fn(() => target);

    const panel = (await openSlideout('/a', {opener, returnFocus}))!;
    void closeSlideout(panel.id);

    expect(returnFocus).toHaveBeenCalledWith(opener);
    expect(document.activeElement).toBe(target);
  });

  it('falls back to the opener when returnFocus finds nothing', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
    const opener = document.createElement('button');
    document.body.appendChild(opener);

    const panel = (await openSlideout('/a', {
      opener,
      returnFocus: () => null,
    }))!;
    void closeSlideout(panel.id);

    expect(document.activeElement).toBe(opener);
  });

  it('sends focus to the menu’s button when the item that opened it is hidden', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
    const container = document.createElement('div');
    container.innerHTML = `
      <craft-action-menu>
        <button slot="invoker">Actions</button>
        <div slot="content"><button>Entry type settings</button></div>
      </craft-action-menu>
    `;
    document.body.append(container);
    const invoker = container.querySelector<HTMLElement>('[slot="invoker"]');
    const item = container.querySelector<HTMLElement>(
      '[slot="content"] button'
    )!;

    const panel = (await openSlideout('/a', {opener: item}))!;
    container.querySelector<HTMLElement>('[slot="content"]')!.hidden = true;
    void closeSlideout(panel.id);

    expect(document.activeElement).toBe(invoker);
    container.remove();
  });

  it('sends focus to the panel it was opened from once the opener’s menu is gone', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
    const outer = (await openSlideout('/outer'))!;
    const origin = document.createElement('div');
    origin.tabIndex = -1;
    origin.dataset.slideoutId = outer.id;
    origin.innerHTML = `
      <craft-action-menu>
        <button slot="invoker">Actions</button>
        <div slot="content"><button>Entry type settings</button></div>
      </craft-action-menu>
    `;
    document.body.append(origin);
    const item = origin.querySelector<HTMLElement>('[slot="content"] button')!;

    const panel = (await openSlideout('/a', {opener: item}))!;
    origin.querySelector('craft-action-menu')!.remove();
    void closeSlideout(panel.id);

    expect(document.activeElement).toBe(origin);
    origin.remove();
    void closeSlideout(outer.id, {force: true});
  });

  it('surfaces a load failure on the panel instead of throwing', async () => {
    fetchSlideoutPage.mockRejectedValue(new Error('boom'));

    const panel = (await openSlideout('/a'))!;

    expect(panel.loading).toBe(false);
    expect(panel.error).toBe('boom');
  });
});

describe('locally-built panels', () => {
  const Local = defineComponent({render: () => h('div', 'local')});

  it('opens without fetching a screen', async () => {
    const panel = await openSlideoutWith(Local, {foo: 'bar'});

    expect(fetchSlideoutPage).not.toHaveBeenCalled();
    expect(panel).not.toBeNull();
    expect(panel?.component).toStrictEqual(Local);
    expect(panel?.props).toEqual({foo: 'bar'});
    expect(panel?.loading).toBe(false);
    expect(panel?.href).toBe('');
  });

  it('stacks against fetched panels like any other', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: {render: () => null},
      props: {},
      url: '/one',
    });
    const first = await openSlideout('/one');
    void openSlideoutWith(
      Local,
      {},
      {
        opener: openerInPanel(
          required(first, 'Expected the first slideout.').id
        ),
      }
    );

    expect(slideoutPanels()).toHaveLength(2);
  });

  it('replaces an existing panel when opened from the base page', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: {render: () => null},
      props: {},
      url: '/one',
    });
    await openSlideout('/one');
    void openSlideoutWith(Local);

    expect(slideoutPanels()).toHaveLength(1);
  });

  it('honors the unsaved-changes prompt of the panel it replaces', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: {render: () => null},
      props: {},
      url: '/one',
    });
    const first = await openSlideout('/one');
    setSlideoutDirtyCheck(
      required(first, 'Expected the first slideout.').id,
      () => true
    );
    confirmInDialog.mockResolvedValue(false);

    const panel = await openSlideoutWith(Local);

    expect(confirmInDialog).toHaveBeenCalled();
    expect(panel).toBeNull();
    expect(slideoutPanels()).toHaveLength(1);
  });
});

describe('reporting a save to the opener', () => {
  beforeEach(() => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
  });

  it('hands the result to the opener’s handler', async () => {
    const onSaved = vi.fn();
    const panel = (await openSlideout('/a', {onSaved}))!;

    expect(notifySlideoutSaved(panel.id, {data: {id: 7}})).toBe(true);
    expect(onSaved).toHaveBeenCalledWith({data: {id: 7}});
  });

  /**
   * The caller's cue to fall back to reloading the page behind — the only
   * refresh a panel opened from an arbitrary place can safely do.
   */
  it('reports back that nobody was listening', async () => {
    const panel = (await openSlideout('/a'))!;

    expect(notifySlideoutSaved(panel.id)).toBe(false);
  });

  /**
   * Closing drops the panel from the store, handler and all. Save paths have
   * to notify first, and this is what goes red when one stops doing that.
   */
  it('finds nothing once the panel has closed', async () => {
    const onSaved = vi.fn();
    const panel = (await openSlideout('/a', {onSaved}))!;

    void closeSlideout(panel.id, {force: true});

    expect(notifySlideoutSaved(panel.id)).toBe(false);
    expect(onSaved).not.toHaveBeenCalled();
  });
});

describe('telling the opener the panel closed', () => {
  beforeEach(() => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
  });

  it('calls the handler when the panel closes', async () => {
    const onClosed = vi.fn();
    const panel = (await openSlideout('/a', {onClosed}))!;

    expect(onClosed).not.toHaveBeenCalled();

    void closeSlideout(panel.id, {force: true});

    expect(onClosed).toHaveBeenCalledTimes(1);
  });

  it('calls it for nested panels closed along with their parent', async () => {
    const onClosed = vi.fn();
    const first = (await openSlideout('/a'))!;
    await openSlideout('/b', {opener: openerInPanel(first.id), onClosed});

    void closeSlideout(first.id, {force: true});

    expect(onClosed).toHaveBeenCalledTimes(1);
  });
});

describe('discarding unsaved changes', () => {
  let confirmSpy: typeof confirmInDialog;

  beforeEach(() => {
    confirmSpy = confirmInDialog.mockReset().mockResolvedValue(true);

    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/a',
    });
  });

  /** Open a panel and mark it as holding unsaved changes. */
  async function openDirty(href = '/a', options = {}) {
    const panel = (await openSlideout(href, options))!;
    setSlideoutDirtyCheck(panel.id, () => true);

    return panel;
  }

  it('does not prompt when nothing is dirty', async () => {
    const panel = (await openSlideout('/a'))!;

    void closeSlideout(panel.id);

    expect(confirmSpy).not.toHaveBeenCalled();
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('prompts before closing a dirty panel, and closes when confirmed', async () => {
    const panel = await openDirty();

    await closeSlideout(panel.id);

    expect(confirmSpy).toHaveBeenCalledWith({
      label: 'Discard changes',
      message:
        'Are you sure you want to close this screen? Any changes will be lost.',
      confirmLabel: 'Discard',
    });
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('keeps the panel open when the prompt is declined', async () => {
    confirmSpy.mockResolvedValue(false);
    const panel = await openDirty();

    await closeSlideout(panel.id);

    expect(slideoutPanels().map((p) => p.id)).toEqual([panel.id]);
  });

  it('prompts before closing a clean panel when its opener asks to confirm', async () => {
    confirmSpy.mockResolvedValue(false);
    let confirmClose = true;
    const panel = (await openSlideout('/a', {
      confirmClose: () => confirmClose,
    }))!;

    await closeSlideout(panel.id);

    expect(confirmSpy).toHaveBeenCalledOnce();
    expect(slideoutPanels().map((p) => p.id)).toEqual([panel.id]);

    confirmClose = false;
    await closeSlideout(panel.id);

    expect(confirmSpy).toHaveBeenCalledOnce();
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('stays open while beforeClose runs, and when it resolves with false', async () => {
    let finish!: (result: boolean) => void;
    const beforeClose = vi.fn(
      () => new Promise<boolean>((resolve) => (finish = resolve))
    );
    const panel = (await openSlideout('/a', {beforeClose}))!;

    const closing = closeSlideout(panel.id);
    void closeSlideout(panel.id);
    expect(beforeClose).toHaveBeenCalledOnce();
    expect(slideoutPanels().map((p) => p.id)).toEqual([panel.id]);

    finish(false);
    await closing;
    expect(slideoutPanels().map((p) => p.id)).toEqual([panel.id]);

    const closingAgain = closeSlideout(panel.id);
    finish(true);
    await closingAgain;
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('marks the panel closing, and settles its saves, before beforeClose runs', async () => {
    const calls: string[] = [];
    let finishSave!: () => void;
    let panel!: NonNullable<Awaited<ReturnType<typeof openSlideout>>>;
    panel = (await openSlideout('/a', {
      beforeClose: async () => {
        calls.push(`beforeClose closing=${panel.closing}`);
        return false;
      },
    }))!;
    setSlideoutSettle(panel.id, () => {
      calls.push(`settle closing=${panel.closing}`);
      return new Promise<void>((resolve) => (finishSave = resolve));
    });

    const closing = closeSlideout(panel.id);
    await Promise.resolve();
    expect(calls).toEqual(['settle closing=true']);

    finishSave();
    await closing;
    expect(calls).toEqual(['settle closing=true', 'beforeClose closing=true']);
    expect(panel.closing).toBe(false);
  });

  it('settles every closing panel’s saves before any beforeClose runs', async () => {
    const calls: string[] = [];
    let finishOwnerSave!: () => void;
    const owner = (await openSlideout('/a'))!;
    setSlideoutSettle(owner.id, () => {
      calls.push('owner settle');
      return new Promise<void>((resolve) => (finishOwnerSave = resolve));
    });
    await openSlideout('/b', {
      opener: openerInPanel(owner.id),
      beforeClose: async () => {
        calls.push('nested beforeClose');
      },
    });

    const closing = closeSlideout(owner.id);
    await Promise.resolve();
    expect(calls).toEqual(['owner settle']);

    finishOwnerSave();
    await closing;
    expect(calls).toEqual(['owner settle', 'nested beforeClose']);
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('skips beforeClose when a save starts while the prompt is open', async () => {
    let answer!: (confirmed: boolean) => void;
    confirmSpy.mockImplementation(
      () => new Promise<boolean>((resolve) => (answer = resolve))
    );
    const beforeClose = vi.fn(async () => true);
    const panel = await openDirty('/a', {beforeClose});

    const closing = closeSlideout(panel.id);
    setSlideoutBusy(panel.id, true);
    answer(true);
    await closing;

    expect(beforeClose).not.toHaveBeenCalled();
    expect(slideoutPanels().map((p) => p.id)).toEqual([panel.id]);
  });

  it('tells the screen it’s closing while beforeClose runs', async () => {
    let control = null as ReturnType<typeof useSlideoutControl>;
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({
        setup() {
          control = useSlideoutControl();
          return () => h('div');
        },
      }),
      props: {},
      url: '/a',
    });
    let finish!: (result: boolean) => void;
    const panel = (await openSlideout('/a', {
      beforeClose: () => new Promise<boolean>((resolve) => (finish = resolve)),
    }))!;
    mount(defineComponent({render: () => h(SlideoutPanel, {instance: panel})}));
    await vi.waitFor(() => expect(control).not.toBeNull());
    const screen = required(control, 'Expected the screen’s control.');

    expect(screen.closing).toBe(false);
    const closing = closeSlideout(panel.id);
    await vi.waitFor(() => expect(screen.closing).toBe(true));

    finish(false);
    await closing;
    expect(screen.closing).toBe(false);
  });

  it('keeps a closed panel marked closing through its teardown', async () => {
    let closingWhenClosed: boolean | undefined;
    const panel = (await openSlideout('/a', {
      beforeClose: async () => {},
      onClosed: () => (closingWhenClosed = panel.closing),
    }))!;

    await closeSlideout(panel.id);

    expect(slideoutPanels()).toHaveLength(0);
    expect(closingWhenClosed).toBe(true);
  });

  it('runs the beforeClose hooks of nested panels closed with their parent, innermost first', async () => {
    const calls: string[] = [];
    const first = (await openSlideout('/a', {
      beforeClose: async () => {
        calls.push('first');
        return false;
      },
    }))!;
    const opener = openerInPanel(first.id);
    const focus = vi.spyOn(opener, 'focus');
    await openSlideout('/b', {
      opener,
      beforeClose: async () => {
        calls.push('nested');
      },
    });

    await closeSlideout(first.id);

    expect(calls).toEqual(['nested', 'first']);
    // The parent vetoed, so only the nested panel, whose hook let go, closed,
    // and focus went back to the parent
    expect(slideoutPanels().map((p) => p.id)).toEqual([first.id]);
    expect(focus).toHaveBeenCalled();
  });

  it('runs beforeClose before replacing a panel, and keeps it when the hook vetoes', async () => {
    let result = false;
    const beforeClose = vi.fn(async () => result);
    await openSlideout('/a', {
      opener: document.createElement('button'),
      beforeClose,
    });

    const second = await openSlideout('/b', {
      opener: document.createElement('button'),
    });

    expect(beforeClose).toHaveBeenCalledOnce();
    expect(second).toBeNull();
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a']);

    result = true;
    await openSlideout('/b', {opener: document.createElement('button')});

    expect(beforeClose).toHaveBeenCalledTimes(2);
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/b']);
  });

  it('honors confirmClose and beforeClose on locally-built panels', async () => {
    confirmSpy.mockResolvedValue(true);
    const beforeClose = vi.fn(async () => false);
    const panel = (await openSlideoutWith(
      defineComponent({render: () => null}),
      {},
      {confirmClose: () => true, beforeClose}
    ))!;

    await closeSlideout(panel.id);

    expect(confirmSpy).toHaveBeenCalledOnce();
    expect(beforeClose).toHaveBeenCalledOnce();
    expect(slideoutPanels().map((p) => p.id)).toEqual([panel.id]);
  });

  it('prompts before a dirty panel is replaced', async () => {
    // The silent-loss case: double-clicking a second row on an index replaces
    // whatever is open, with no close button involved.
    confirmSpy.mockResolvedValue(false);
    const first = await openDirty('/a', {
      opener: document.createElement('button'),
    });

    const second = await openSlideout('/b', {
      opener: document.createElement('button'),
    });

    expect(confirmSpy).toHaveBeenCalled();
    // Declining leaves the original panel untouched and opens nothing.
    expect(second).toBeNull();
    expect(slideoutPanels().map((p) => p.href)).toEqual([first.href]);
  });

  it('replaces a dirty panel once the prompt is accepted', async () => {
    await openDirty('/a', {opener: document.createElement('button')});

    const second = await openSlideout('/b', {
      opener: document.createElement('button'),
    });

    expect(second).not.toBeNull();
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/b']);
  });

  it('asks once when closing a parent with dirty nested panels', async () => {
    const first = required(
      await openSlideout('/a'),
      'Expected the first slideout.'
    );
    const nested = (await openSlideout('/b', {
      opener: openerInPanel(first.id),
    }))!;
    setSlideoutDirtyCheck(nested.id, () => true);

    await closeSlideout(first.id);

    // One prompt for the whole subtree, not one per panel.
    expect(confirmSpy).toHaveBeenCalledTimes(1);
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('skips the prompt for a forced close, as used after a save', async () => {
    const panel = await openDirty();

    void closeSlideout(panel.id, {force: true});

    expect(confirmSpy).not.toHaveBeenCalled();
    expect(slideoutPanels()).toHaveLength(0);
  });

  it('forgets a panel dirty check once it closes', async () => {
    const panel = await openDirty();
    void closeSlideout(panel.id, {force: true});

    // Ids aren't reused, but a stale predicate would wrongly guard later panels.
    const next = (await openSlideout('/c'))!;
    void closeSlideout(next.id);

    expect(confirmSpy).not.toHaveBeenCalled();
  });
});

describe('SlideoutHost', () => {
  async function mountHost() {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/screen',
    });

    const SlideoutHost = (await import('./SlideoutHost.vue')).default;
    const root = mount(
      defineComponent({
        render: () => h(SlideoutHost, {assetVersion: 'test-version'}),
      })
    );
    await nextTick();

    return root;
  }

  /**
   * The shade is created once and left in the document between slideouts, so
   * "closed" means not `.is-visible` rather than not present. The stylesheet
   * makes it inert in that state.
   */
  it('shows no shade until a slideout is open', async () => {
    const root = await mountHost();

    expect(document.querySelector('.cp-slideout-shade.is-visible')).toBeNull();
    expect(root).toBeTruthy();
  });

  it('shows a shade while a slideout is open', async () => {
    await mountHost();
    await openSlideout('/a');
    await nextTick();

    const shade = document.querySelector('.cp-slideout-shade');

    expect(shade).not.toBeNull();
    expect(shade!.classList.contains('is-visible')).toBe(true);
    /**
     * The shade must NOT be `.slideout-shade`: the legacy stylesheet owns
     * that class and hides it with `:not(.visible) { display: none }` until
     * its own JS marks it visible, which would stop this one rendering.
     */
    expect(shade!.classList.contains('slideout-shade')).toBe(false);
  });

  it('places the first Vue slideout above an open legacy slideout', async () => {
    await mountHost();
    const legacy = document.body.appendChild(document.createElement('div'));
    legacy.className = 'slideout-container';

    await openSlideout('/a');
    await nextTick();

    const panel = document.querySelector('.slideout-panel')!;
    expect(
      legacy.compareDocumentPosition(panel) & Node.DOCUMENT_POSITION_FOLLOWING
    ).not.toBe(0);
  });

  it('nests a panel opened from a legacy slideout above the ones below it', async () => {
    await mountHost();
    const confirmSpy = vi.fn(() => false);
    Object.defineProperty(window, 'confirm', {
      configurable: true,
      writable: true,
      value: confirmSpy,
    });

    const first = (await openSlideout('/a'))!;
    setSlideoutDirtyCheck(first.id, () => true);
    await nextTick();

    // A legacy CpScreenSlideout opened over the Vue panel. It has no
    // `data-slideout-id`, so it's only visible to the store via the stack.
    const legacy = {
      element: document.body.appendChild(document.createElement('div')),
      position() {},
      handleShadeClick() {},
    };
    registerPanel(legacy);
    const opener = legacy.element.appendChild(document.createElement('button'));

    try {
      await openSlideout('/b', {opener});
      await nextTick();
      await openSlideout('/c', {opener});
      await nextTick();
    } finally {
      unregisterPanel(legacy);
    }

    // The dirty panel under the legacy slideout is left alone, while one
    // stacked above it is still replaced.
    expect(confirmSpy).not.toHaveBeenCalled();
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a', '/c']);
  });

  it('stacks a Vue panel over a legacy one, with the shade between them', async () => {
    await mountHost();
    const first = (await openSlideout('/a'))!;
    await nextTick();

    // A legacy slideout's `.slideout` sits inside a body-level container.
    const container = document.body.appendChild(document.createElement('div'));
    const legacy = {
      element: container.appendChild(document.createElement('div')),
      position() {},
      handleShadeClick() {},
    };
    registerPanel(legacy);

    try {
      const shade = document.querySelector('.cp-slideout-shade')!;
      expect(shade.nextElementSibling).toBe(container);

      const opener = legacy.element.appendChild(
        document.createElement('button')
      );
      const second = (await openSlideout('/b', {opener}))!;
      await nextTick();

      const panel = (id: string) =>
        document.querySelector(`[data-slideout-id="${id}"]`)!;
      const follows = (a: Node, b: Node) =>
        (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;

      expect(follows(container, panel(second.id))).toBe(true);
      expect(shade.nextElementSibling).toBe(panel(second.id));
      expect(follows(panel(first.id), shade)).toBe(true);
    } finally {
      unregisterPanel(legacy);
    }
  });

  it('hides the shade again once the last slideout closes', async () => {
    await mountHost();
    const panel = (await openSlideout('/a'))!;
    await nextTick();

    void closeSlideout(panel.id, {force: true});
    await nextTick();

    const shade = document.querySelector('.cp-slideout-shade')!;

    expect(shade.classList.contains('is-visible')).toBe(false);
  });

  it('closes the top slideout when the shade is clicked', async () => {
    await mountHost();
    const first = (await openSlideout('/a'))!;
    await openSlideout('/b', {opener: openerInPanel(first.id)});
    await nextTick();

    required(
      document.querySelector<HTMLElement>('.cp-slideout-shade'),
      'Expected the slideout shade.'
    ).click();
    await nextTick();

    // Only the top one — clicking again closes the next.
    expect(slideoutPanels().map((p) => p.href)).toEqual(['/a']);
  });

  it('covers only Live Preview’s editor pane while a preview is open', async () => {
    await mountHost();
    const editor = document.body.appendChild(document.createElement('div'));
    Object.defineProperty(editor, 'offsetWidth', {value: 480});
    const editorCovers = ref(0);
    const unregister = registerPreview({
      isOpen: ref(true),
      editor: shallowRef(editor),
      editorCovers,
    } as unknown as LivePreviewController);

    try {
      await openSlideout('/a');
      await nextTick();

      const panel = document.querySelector<HTMLElement>('.slideout-panel')!;
      expect(panel.classList.contains('slideout-panel--in-preview')).toBe(true);
      expect(panel.style.getPropertyValue('--slideout-preview-width')).toBe(
        '480px'
      );
      expect(
        document.querySelector<HTMLElement>('.cp-slideout-shade')!.style.width
      ).toBe('480px');
      expect(panel.querySelector('.slideout-panel__resize-handle')).toBeNull();
      // What lifts the preview's own resize handle over the panel.
      expect(editorCovers.value).toBe(1);
    } finally {
      unregister();
    }
  });
});

describe('SlideoutPanel', () => {
  /** Mount a panel around a page component, as the host does. */
  async function mountPanel(page: Component, props: ScreenPageProps = {}) {
    fetchSlideoutPage.mockResolvedValue({
      component: page,
      props,
      url: '/screen',
    });

    const instance = required(
      await openSlideout('/screen'),
      'Expected the screen slideout.'
    );

    const root = mount(
      defineComponent({
        render: () => h(SlideoutPanel, {instance}),
      })
    );

    await nextTick();
    await nextTick();

    return {root, instance};
  }

  it('spreads stacked panels across the space beside the newest one', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/screen',
    });

    const instance = (await openSlideout('/screen'))!;

    const root = mount(
      defineComponent({
        // Second of two: sits flush against the edge, so the whole leftover
        // width. The outer one gets half of it and peeks out behind.
        render: () => h(SlideoutPanel, {instance}),
      })
    );
    await nextTick();

    const panel = root.querySelector<HTMLElement>('.slideout-panel')!;

    // Derived from the width rather than Craft 5's hard-coded `45vw`, so
    // changing `--slideout-width` keeps the stack geometry correct.
    expect(panel.getAttribute('style')).toContain(
      'calc(100vw - var(--slideout-panel-width))'
    );
  });

  // Resized narrow, an even spread across the room beside the newest panel
  // would leave gaps between them. Each step stops at half a panel instead.
  it('keeps outer panels overlapping the ones above them', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}));
    const panel = root.querySelector<HTMLElement>('.slideout-panel')!;
    const above = {
      element: document.createElement('div'),
      position: () => {},
      handleShadeClick: () => {},
    };

    registerPanel(above);
    await nextTick();

    expect(panel.getAttribute('style')).toContain(
      'min((100vw - var(--slideout-panel-width)) / 2, var(--slideout-panel-width) / 2)'
    );

    unregisterPanel(above);
  });

  it('resizes from its inner edge, as the details column does', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}));
    const panel = root.querySelector<HTMLElement>('.slideout-panel')!;
    const handle = panel.querySelector<HTMLElement>('[role="separator"]')!;

    expect(handle.getAttribute('aria-label')).toBe('Resize slideout');

    // End jumps to the widest the panel may be, which lands on the variable
    // the stack offset reads too.
    handle.dispatchEvent(
      new KeyboardEvent('keydown', {key: 'End', bubbles: true})
    );
    await nextTick();

    expect(panel.style.getPropertyValue('--slideout-width')).toBe(
      `${handle.getAttribute('aria-valuemax')}px`
    );

    localStorage.clear();
  });

  /**
   * The panel joins the stack shared with the legacy jQuery slideouts, rather
   * than positioning itself from its index in the Vue list — that's what lets
   * the two interleave.
   */
  it('joins the shared panel stack for as long as it is mounted', async () => {
    await mountPanel(defineComponent({render: () => h('div')}));

    expect(stackedPanels()).toHaveLength(1);

    // The host renders one of these per open slideout, so closing a panel
    // reaches the stack as an unmount.
    const app = apps.pop()!;
    app.unmount();
    app.root.remove();
    await nextTick();

    expect(stackedPanels()).toHaveLength(0);
  });

  /**
   * Browsers refuse `aria-hidden` on an ancestor of the focused element, so
   * the page behind can only be hidden once focus has left the opener — which,
   * for a nested slideout, lives in the panel being hidden.
   */
  it('moves focus off its opener before hiding the page behind it', async () => {
    const outer = document.createElement('div');
    const opener = document.createElement('button');
    outer.appendChild(opener);
    document.body.appendChild(outer);
    opener.focus();

    let focusedWhenHidden: Element | null | undefined;
    const {value: setAttribute} = Object.getOwnPropertyDescriptor(
      Element.prototype,
      'setAttribute'
    )!;
    const spy = vi
      .spyOn(Element.prototype, 'setAttribute')
      .mockImplementation(function (this: Element, name, value) {
        if (name === 'aria-hidden' && value === 'true' && this === outer) {
          focusedWhenHidden = document.activeElement;
        }
        Reflect.apply(setAttribute, this, [name, value]);
      });

    let root: HTMLElement;
    try {
      ({root} = await mountPanel(defineComponent({render: () => h('div')})));
    } finally {
      spy.mockRestore();
    }

    expect(outer.getAttribute('aria-hidden')).toBe('true');
    expect(focusedWhenHidden).not.toBe(opener);
    // Browsers won't focus a plain div at all without one, so the panel
    // couldn't take focus until its screen loaded.
    expect(
      root.querySelector('.slideout-panel')?.getAttribute('tabindex')
    ).toBe('-1');
  });

  it('gives announcements a live region inside the panel', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}));
    const region = root.querySelector(
      '.slideout-panel > [data-slideout-live-region]'
    );

    expect(region?.getAttribute('role')).toBe('status');
    expect(region?.getAttribute('aria-atomic')).toBe('false');
  });

  it('keeps the page component out of the reactive store', async () => {
    const {instance} = await mountPanel(
      defineComponent({render: () => h('div')})
    );

    expect(isProxy(instance.component)).toBe(false);
  });

  it('keeps the tab panel ids of stacked slideouts showing the same screen apart', async () => {
    // A tab strip finds its panels by id, so a shared id lets one slideout's
    // tabs show and hide another's panels.
    const TabNode = (await import('@/modules/ui/TabNode.vue')).default;
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({
        render: () =>
          h(TabNode, {
            node: {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
              component: 'craft:tab',
              props: {label: 'Settings'},
              uid: 'settings',
              children: [],
            },
            values: {},
            errors: [],
            touchedPaths: new Set<string>(),
            scope: [],
            refreshable: false,
          }),
      }),
      props: {},
      url: '/settings/entry-types/1',
    });
    const outer = required(
      await openSlideout('/settings/entry-types/1'),
      'Expected the outer slideout.'
    );
    const inner = required(
      await openSlideout('/settings/entry-types/1', {
        opener: openerInPanel(outer.id),
      }),
      'Expected the inner slideout.'
    );
    const roots = [outer, inner].map((instance) =>
      mount(defineComponent({render: () => h(SlideoutPanel, {instance})}))
    );
    await nextTick();
    await nextTick();

    const ids = roots.map(
      (root) => root.querySelector('[data-ui-tab="settings"]')?.id
    );

    expect(ids[0]).toContain('ui-tab-settings');
    expect(ids[1]).toContain('ui-tab-settings');
    expect(ids[0]).not.toBe(ids[1]);
  });

  it('presents itself to assistive technology as a modal dialog', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}));
    const panel = root.querySelector<HTMLElement>('.slideout-panel')!;

    expect(panel.getAttribute('aria-modal')).toBe('true');
    expect(panel.getAttribute('role')).toBe('dialog');
  });

  it('is named by its screen’s title', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}), {
      title: 'Create a new address',
    });

    expect(computeAccessibleName(root.querySelector('.slideout-panel')!)).toBe(
      'Create a new address'
    );
  });

  describe('once a fetched screen loads', () => {
    /** A screen with a link ahead of its first field. */
    const Screen = defineComponent({
      render: () =>
        h('div', [
          h('a', {href: '#help'}, 'Help'),
          h('label', ['Label ', h('input')]),
        ]),
    });

    /**
     * Opens a panel that renders while its screen is still loading, as a
     * fetched screen does, and resolves once the screen is in.
     */
    async function openLoadingPanel(): Promise<void> {
      let finishLoading!: () => void;
      fetchSlideoutPage.mockImplementation(
        () =>
          new Promise((resolve) => {
            finishLoading = () =>
              resolve({
                component: Screen,
                props: {title: 'Create a new address'},
                url: '/screen',
              });
          })
      );

      const opening = openSlideout('/screen');
      const instance = required(slideoutPanels().at(-1), 'Expected a panel.');
      mount(defineComponent({render: () => h(SlideoutPanel, {instance})}));
      await nextTick();

      // Parked on the panel while there's nothing in it to focus.
      expect(document.activeElement?.classList).toContain('slideout-panel');

      finishLoading();
      await opening;
    }

    function focusedName(): string {
      return document.activeElement
        ? computeAccessibleName(document.activeElement)
        : '';
    }

    standInCheckVisibility();
    afterEach(() => {
      vi.unstubAllGlobals();
    });

    it('moves focus to its title, with "Disable autofocus" on', async () => {
      await openLoadingPanel();

      await vi.waitFor(() =>
        expect(document.activeElement?.tagName).toBe('H2')
      );
      expect(focusedName()).toBe('Create a new address');
    });

    it('moves focus to its first field, with autofocus preferred', async () => {
      vi.stubGlobal('Craft', {autofocusPreferred: true});

      await openLoadingPanel();

      await vi.waitFor(() => expect(focusedName()).toBe('Label'));
    });
  });

  /**
   * Escape goes through the UI layer manager rather than a window listener, so
   * it closes one thing: whichever layer is on top, across both slideout
   * stacks and every modal, HUD, and menu.
   */
  it('closes on Escape via the layer manager', async () => {
    await mountPanel(defineComponent({render: () => h('div')}));

    const event = new KeyboardEvent('keydown', {key: 'Escape'});
    Object.defineProperty(event, 'keyCode', {value: 27});
    document.body.dispatchEvent(event);
    await nextTick();

    expect(slideoutPanels()).toHaveLength(0);
  });

  it('applies a per-panel width override', async () => {
    fetchSlideoutPage.mockResolvedValue({
      component: defineComponent({render: () => h('div')}),
      props: {},
      url: '/screen',
    });

    const instance = (await openSlideout('/screen', {width: '40rem'}))!;

    const root = mount(
      defineComponent({
        render: () => h(SlideoutPanel, {instance}),
      })
    );
    await nextTick();

    expect(
      root.querySelector<HTMLElement>('.slideout-panel')!.getAttribute('style')
    ).toContain('--slideout-width: 40rem');
  });

  it('renders the page inside the slideout shell, not the full-page shell', async () => {
    const Page = defineComponent({
      render: () => h('div', {class: 'page-content'}, 'hello'),
    });

    const {root} = await mountPanel(Page);

    // The slideout shell's chrome, and none of PageScreen's.
    expect(root.querySelector('.slideout-screen')).not.toBeNull();
    expect(root.querySelector('.cp__header')).toBeNull();
    expect(root.querySelector('.page-content')?.textContent).toBe('hello');
  });

  /**
   * A save that keeps the panel open reloads it this way while the form is
   * still submitting, so the screen has to stay mounted, holding what was
   * typed meanwhile, and show the saved props by the time the reload resolves.
   */
  it('reloads in place when asked to preserve state', async () => {
    let setups = 0;
    const Page = defineComponent({
      props: {label: {type: String, default: ''}},
      setup(props) {
        setups++;
        const typed = ref('');

        return () =>
          h('input', {
            class: 'page-input',
            'data-label': props.label,
            value: typed.value,
            onInput: (event: Event) =>
              (typed.value = (event.target as HTMLInputElement).value),
          });
      },
    });
    const {root, instance} = await mountPanel(Page, {label: 'Before'});
    const input = () =>
      required(
        root.querySelector<HTMLInputElement>('.page-input'),
        'Expected the page input.'
      );
    input().value = 'typed';
    input().dispatchEvent(new Event('input'));

    fetchSlideoutPage.mockResolvedValue({
      component: Page,
      props: {label: 'After'},
      url: '/screen',
    });
    await reloadSlideout(instance.id, {preserveState: true});

    expect(input().dataset.label).toBe('After');
    expect(input().value).toBe('typed');
    expect(setups).toBe(1);

    fetchSlideoutPage.mockRejectedValue(new Error('boom'));
    await expect(
      reloadSlideout(instance.id, {preserveState: true})
    ).rejects.toThrow('boom');
    await nextTick();

    expect(input().dataset.label).toBe('After');
    expect(input().value).toBe('typed');
    expect(setups).toBe(1);
  });

  it("titles itself from the slideout's own props, not the page behind it", async () => {
    // `usePage()` always resolves to the base page, so a shell reading its
    // chrome from there shows the title of whatever is open underneath.
    const {root} = await mountPanel(defineComponent({render: () => h('div')}), {
      title: 'Edit entry type',
    });

    expect(root.querySelector('.slideout-screen__title')?.textContent).toBe(
      'Edit entry type'
    );
  });

  it('takes the edit URL a screen sets through useAppLayout', async () => {
    const Screen = defineComponent({
      setup() {
        useAppLayout(() => ({editUrl: '/admin/edit/25'}));

        return () => h('div');
      },
    });
    const {root} = await mountPanel(Screen, {});
    await nextTick();

    expect(
      root.querySelector<HTMLAnchorElement>('.slideout-screen__edit-link')?.href
    ).toContain('/admin/edit/25');
  });

  it('leaves out the footer when a screen hides it through useAppLayout', async () => {
    const Screen = defineComponent({
      setup() {
        useAppLayout(() => ({hideFooter: true}));

        return () => h('div');
      },
    });
    const {root} = await mountPanel(Screen, {});
    await nextTick();

    expect(root.querySelector('.slideout-screen__footer')).toBeNull();
  });

  it('reads the edit URL from the slideout props', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}), {
      screen: {editUrl: '/admin/entries/5'},
    });

    expect(
      root.querySelector<HTMLAnchorElement>('.slideout-screen__edit-link')?.href
    ).toContain('/admin/entries/5');
  });

  it('routes a page LayoutSlot into the slideout own details outlet', async () => {
    // The regression this whole scoping refactor exists to prevent: with a
    // global registry this content would teleport into the base page.
    const Page = defineComponent({
      render: () =>
        h(LayoutSlot, {name: 'content-details'}, () =>
          h('span', {class: 'detail'}, 'side info')
        ),
    });

    const {root} = await mountPanel(Page);

    const details = root.querySelector('.screen-details-layout__details')!;

    expect(details.querySelector('.detail')?.textContent).toBe('side info');
  });

  it('closes when the shell close button is pressed', async () => {
    const {root} = await mountPanel(defineComponent({render: () => h('div')}));

    expect(slideoutPanels()).toHaveLength(1);

    root.querySelector<HTMLElement>('[data-slideout-close]')!.click();
    await nextTick();

    expect(slideoutPanels()).toHaveLength(0);
  });

  it('reaches a page save handler registered through useAppLayout', async () => {
    // The shell's save button sits above the page in the tree, so this only
    // works via the panel's props store.
    const onSave = vi.fn();

    const Page = defineComponent({
      setup() {
        const form: UiPayload = {
          scope: [],
          refreshable: false,
          nodes: [],
          values: {},
          errors: [],
          globalErrors: [],
        };
        useAppLayout({form, onSave});

        return () => h('div');
      },
    });

    const {root} = await mountPanel(Page);
    await nextTick();

    root
      .querySelector<HTMLElement>('form.slideout-screen')!
      .dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
    await nextTick();

    expect(onSave).toHaveBeenCalled();
  });

  describe('primary action', () => {
    const FormPage = defineComponent({
      setup() {
        const form: UiPayload = {
          scope: [],
          refreshable: false,
          nodes: [],
          values: {},
          errors: [],
          globalErrors: [],
        };
        useAppLayout({form});

        return () =>
          h(LayoutSlot, {name: 'primary-action'}, () =>
            h('button', {class: 'from-page'}, 'Publish')
          );
      },
    });

    const outlet = (root: HTMLElement) =>
      root.querySelector('[data-layout-slot="primary-action"]');

    it('renders the response’s button in place of Save', async () => {
      const Page = defineComponent({
        setup() {
          useAppLayout({form: {} as UiPayload});

          return () => h('div');
        },
      });

      const {root} = await mountPanel(Page, {
        primaryAction:
          '<craft-button type="submit" variant="fill">Apply</craft-button>',
      });
      await nextTick();

      const button = root.querySelector('.form-actions craft-button');

      expect(button?.textContent).toBe('Apply');
      expect(button?.getAttribute('variant')).toBe('fill');
    });

    it('lets the page replace it with a layout slot', async () => {
      const {root} = await mountPanel(FormPage, {
        primaryAction: '<craft-button type="submit">Apply</craft-button>',
      });
      await nextTick();

      expect(outlet(root)?.querySelector('.from-page')?.textContent).toBe(
        'Publish'
      );
      expect(root.querySelector('.form-actions craft-button')).toBeNull();
    });
  });

  it('offers only "Save and continue editing" in the Save menu', async () => {
    const onSave = vi.fn();

    const Page = defineComponent({
      setup() {
        const form: UiPayload = {
          scope: [],
          refreshable: false,
          nodes: [],
          values: {},
          errors: [],
          globalErrors: [],
        };
        useAppLayout({
          form,
          onSave,
          formActions: [{label: 'Save and add another', onClick: vi.fn()}],
        });

        return () => h('div');
      },
    });

    const {instance} = await mountPanel(Page);
    await nextTick();

    expect(saveMenu.actions?.map((action) => action.label)).toEqual([
      'Save and continue editing',
    ]);

    // Saves without closing: in a slideout, that's what `redirect: false` means.
    saveMenu.actions?.[0]?.onClick?.();

    expect(onSave).toHaveBeenCalledWith({redirect: false});
    expect(slideoutPanels().map((panel) => panel.id)).toContain(instance.id);
  });
});

describe('overlapping reloads', () => {
  it('keeps the newest screen when an older reload finishes last', async () => {
    const component = defineComponent({render: () => h('div')});
    fetchSlideoutPage.mockResolvedValue({
      component,
      props: {page: 1},
      url: '/q',
    });
    const panel = required(await openSlideout('/q'), 'Expected the slideout.');

    let finishOld!: (page: object) => void;
    fetchSlideoutPage.mockReturnValueOnce(
      new Promise((resolve) => (finishOld = resolve))
    );
    const old = reloadSlideout(panel.id, {preserveState: true});
    fetchSlideoutPage.mockResolvedValueOnce({
      component,
      props: {page: 2},
      url: '/q?p=2',
    });
    const newer = reloadSlideout(panel.id, {
      href: '/q?p=2',
      preserveState: true,
    });
    await newer;

    finishOld({component, props: {page: 1}, url: '/q'});
    await old;

    const current = slideoutPanels().find((p) => p.id === panel.id);
    expect(current?.props).toEqual({page: 2});
    expect(current?.href).toBe('/q?p=2');
  });
});

describe('a kept-state reload over a spinner', () => {
  it('clears the spinner it supersedes', async () => {
    const component = defineComponent({render: () => h('div')});
    fetchSlideoutPage.mockResolvedValue({
      component,
      props: {page: 1},
      url: '/q',
    });
    const panel = required(await openSlideout('/q'), 'Expected the slideout.');

    let finishOld!: (page: object) => void;
    fetchSlideoutPage.mockReturnValueOnce(
      new Promise((resolve) => (finishOld = resolve))
    );
    const old = reloadSlideout(panel.id);
    fetchSlideoutPage.mockResolvedValueOnce({
      component,
      props: {page: 2},
      url: '/q',
    });
    await reloadSlideout(panel.id, {preserveState: true});
    finishOld({component, props: {page: 1}, url: '/q'});
    await old;

    const current = slideoutPanels().find((p) => p.id === panel.id);
    expect(current?.loading).toBe(false);
    expect(current?.props).toEqual({page: 2});
  });
});

describe('a superseded kept-state reload that fails', () => {
  it('waits for the newer reload instead of rejecting', async () => {
    const component = defineComponent({render: () => h('div')});
    fetchSlideoutPage.mockResolvedValue({
      component,
      props: {page: 1},
      url: '/q',
    });
    const panel = required(await openSlideout('/q'), 'Expected the slideout.');

    let failOld!: (error: Error) => void;
    fetchSlideoutPage.mockReturnValueOnce(
      new Promise((_resolve, reject) => (failOld = reject))
    );
    const old = reloadSlideout(panel.id, {preserveState: true});
    fetchSlideoutPage.mockResolvedValueOnce({
      component,
      props: {page: 2},
      url: '/q?p=2',
    });
    await reloadSlideout(panel.id, {href: '/q?p=2', preserveState: true});

    failOld(new Error('boom'));
    await expect(old).resolves.toBeUndefined();

    const current = slideoutPanels().find((p) => p.id === panel.id);
    expect(current?.props).toEqual({page: 2});
  });
});
