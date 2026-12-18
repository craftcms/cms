import {setIconResolver} from '@craftcms/ui/utilities/icons';
import {detectPlatform} from '@tanstack/hotkeys';
import {nothing} from 'lit';
import {afterEach, beforeAll, describe, expect, it, vi} from 'vite-plus/test';
import {
  createApp,
  defineComponent,
  effectScope,
  h,
  nextTick,
  provide,
  ref,
  type App,
} from 'vue';
import {
  ScreenContextKey,
  ScreenDetailsOverlayKey,
  ScreenDetailsRailKey,
  type ScreenMode,
} from '@/common/composables/screen';
import {
  ScreenPanelsKey,
  createScreenPanels,
  type ScreenPanels,
} from '@/common/composables/screenPanels';
import {useResizable} from '@/common/composables/useResizable';
import {announcement} from '@/common/announcer';
import DetailsPanels from './DetailsPanels.vue';
import ScreenPanel from './ScreenPanel.vue';
import type {DetailsColumnSlide} from './detailsPanels';

vi.mock('@craftcms/ui', () => ({t: (message: string) => message}));

const stack = vi.hoisted(() => ({top: null as unknown}));

vi.mock('@/common/slideouts/panel-stack', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  topStackedPanel: () => stack.top,
}));

let app: App | undefined;

beforeAll(() => setIconResolver(() => nothing));

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  window.history.replaceState(null, '', '/');
  localStorage.clear();
  stack.top = null;
  announcement.value = null;
  vi.useRealTimers();
});

let registry: ScreenPanels;
/** Whether the page’s panels are mounted, which tests flip to change pages. */
const pagePanels = ref(true);
/** Whether the shell’s chat panel is mounted. */
const chatPanel = ref(false);
/** Whether a page panel that comes first in the rail is mounted, after the others. */
const latePanel = ref(false);
/** Whether a panel with its own SVG icon is mounted. */
const svgIconPanel = ref(false);
/** Whether a page panel the page opens itself, with no trigger, is mounted. */
const triggerlessPanel = ref(false);
/** Whether the shell is overlaying the column, which tests can flip. */
const overlay = ref(false);

/** The page’s panels, as a page adds them. */
const PagePanels = defineComponent({
  setup: () => () => [
    h(ScreenPanel, {id: 'info', label: 'Info', icon: 'info'}, () =>
      h('p', 'Info content')
    ),
    h(ScreenPanel, {id: 'history', label: 'History', icon: 'clock'}, () =>
      h('div', [
        h('p', 'History content'),
        h('button', {type: 'button', class: 'inner'}, 'Inner'),
      ])
    ),
  ],
});

async function mount(
  rail: string | null,
  {
    syncLocationHash = false,
    overlaid = false,
    screenMode = 'page' as ScreenMode,
    chat = false,
    triggerless = false,
    slides = {} as {
      reveal?: () => void;
      conceal?: () => DetailsColumnSlide | null;
    },
  } = {}
): Promise<HTMLElement> {
  document.body.innerHTML = '<div id="details"></div><div id="rail"></div>';
  overlay.value = overlaid;
  pagePanels.value = true;
  chatPanel.value = chat;
  latePanel.value = false;
  svgIconPanel.value = false;
  triggerlessPanel.value = triggerless;
  registry = createScreenPanels();

  app = createApp(
    defineComponent({
      setup() {
        provide(ScreenContextKey, {mode: screenMode});
        provide(ScreenDetailsRailKey, rail);
        provide(ScreenDetailsOverlayKey, overlay);
        provide(ScreenPanelsKey, registry);

        return () => [
          h(DetailsPanels, {registry, syncLocationHash, ...slides}),
          pagePanels.value ? h(PagePanels, {key: pageKey.value}) : null,
          latePanel.value
            ? h(
                ScreenPanel,
                {id: 'late', label: 'Late', icon: 'clock', order: -1},
                () => h('p', 'Late content')
              )
            : null,
          svgIconPanel.value
            ? h(
                ScreenPanel,
                {
                  id: 'news',
                  label: 'News',
                  icon: 'newspaper',
                  iconSvg:
                    '<svg viewBox="0 0 16 16"><path d="M0 0h16v16H0z"/></svg>',
                },
                () => h('p', 'News content')
              )
            : null,
          triggerlessPanel.value
            ? h(
                ScreenPanel,
                {
                  id: 'settings',
                  label: 'Settings',
                  icon: 'gear',
                  order: -10,
                  withoutTrigger: true,
                },
                () => h('p', 'Settings content')
              )
            : null,
          chatPanel.value
            ? h(
                ScreenPanel,
                {
                  id: 'chat',
                  label: 'Chat',
                  icon: 'sparkles',
                  order: -100,
                  persistent: true,
                  initialFocus: () =>
                    document.querySelector<HTMLElement>('.chat-box'),
                },
                () => h('textarea', {class: 'chat-box'})
              )
            : null,
        ];
      },
    })
  );
  app.mount('#details');
  await settle();

  return document.getElementById('details')!;
}

/** Changes `PagePanels`’ key, so its panels go and come back as a new page’s. */
const pageKey = ref(0);

async function settle(): Promise<void> {
  for (let i = 0; i < 4; i++) {
    await nextTick();
  }
}

function trigger(id: string): HTMLButtonElement {
  return document.querySelector<HTMLButtonElement>(
    `button#details-panel-${id}`
  )!;
}

function panel(id: string): HTMLElement {
  return document.getElementById(`details-panel-${id}-panel`)!;
}

function heading(id: string): HTMLElement {
  return panel(id).querySelector<HTMLElement>('h3')!;
}

it('puts the triggers in the rail and the panels in place', async () => {
  const details = await mount('#rail');
  const rail = document.getElementById('rail')!;
  const group = rail.querySelector('[role="group"]');

  expect(group?.getAttribute('aria-label')).toBe('Panels');
  expect(
    [...rail.querySelectorAll('craft-disclosure > button')].map((button) =>
      button.getAttribute('aria-controls')
    )
  ).toEqual(['details-panel-info-panel', 'details-panel-history-panel']);
  expect(details.querySelector('craft-disclosure')).toBeNull();
  expect(panel('info').textContent).toContain('Info content');
  expect(panel('history').textContent).toContain('History content');
  expect(panel('info').getAttribute('aria-labelledby')).toBe(
    heading('info').id
  );
});

it('names what needs attention in a panel on its trigger', async () => {
  await mount('#rail');
  registry.register({
    id: 'runs',
    label: 'Runs',
    headingId: 'runs-heading',
    icon: 'clock',
    alert: 'The latest run failed.',
  });
  await settle();

  expect(trigger('runs').textContent).toContain('The latest run failed.');
  expect(trigger('info').textContent?.trim()).toBe('');
});

it('stays folded to the rail when the shell mounts it overlaid', async () => {
  await mount('#rail', {overlaid: true});

  expect(panel('info').hidden).toBe(true);
  expect(trigger('info').getAttribute('aria-expanded')).toBe('false');
});

// Resizing a slideout narrow and back shouldn't lose the person's panel.
it('reopens the panel the shell folded away once there’s room again', async () => {
  await mount('#rail');

  trigger('history').click();
  await settle();

  overlay.value = true;
  await settle();
  expect(panel('history').hidden).toBe(true);

  overlay.value = false;
  await settle();
  expect(panel('history').hidden).toBe(false);
  expect(panel('info').hidden).toBe(true);
});

it('leaves a panel closed that the person closed', async () => {
  await mount('#rail');

  trigger('info').click();
  await settle();

  overlay.value = true;
  await settle();
  overlay.value = false;
  await settle();

  expect(panel('info').hidden).toBe(true);
  expect(trigger('info').getAttribute('aria-expanded')).toBe('false');
});

describe('overlaying a page', () => {
  async function openOverlaid(): Promise<HTMLElement> {
    const details = await mount('#rail', {overlaid: true});
    trigger('info').click();
    await settle();
    expect(panel('info').hidden).toBe(false);

    return details;
  }

  function outsideIn(parent: HTMLElement): HTMLButtonElement {
    const button = document.createElement('button');
    parent.append(button);

    return button;
  }

  it('closes on a click elsewhere on the page', async () => {
    const details = await openOverlaid();

    outsideIn(details).click();
    await settle();

    expect(panel('info').hidden).toBe(true);
  });

  it('stays open on a click inside the panel or the rail', async () => {
    await openOverlaid();

    panel('info').click();
    document.getElementById('rail')!.click();
    await settle();

    expect(panel('info').hidden).toBe(false);
  });

  it('stays open on a click in something opened over the page', async () => {
    await openOverlaid();

    outsideIn(document.body).click();
    await settle();

    expect(panel('info').hidden).toBe(false);
  });

  it('stays open while it’s resized from a handle outside it', async () => {
    const details = await openOverlaid();
    const handle = outsideIn(details);
    const scope = effectScope();
    scope
      .run(() => useResizable({target: details, minSize: 200, maxSize: 600}))!
      .setHandle(handle);
    await settle();

    handle.dispatchEvent(new PointerEvent('pointerdown', {bubbles: true}));
    details.dispatchEvent(new PointerEvent('pointerup', {bubbles: true}));
    details.click();
    await settle();

    expect(panel('info').hidden).toBe(false);
    scope.stop();
  });

  it('closes on a click elsewhere after a resize handle was pressed', async () => {
    const details = await openOverlaid();
    const handle = outsideIn(details);
    const scope = effectScope();
    scope
      .run(() => useResizable({target: details, minSize: 200, maxSize: 600}))!
      .setHandle(handle);
    await settle();

    vi.useFakeTimers({toFake: ['setTimeout', 'clearTimeout']});
    handle.dispatchEvent(new PointerEvent('pointerdown', {bubbles: true}));
    details.dispatchEvent(new PointerEvent('pointerup', {bubbles: true}));
    await vi.runAllTimersAsync();
    outsideIn(details).click();
    await settle();

    expect(panel('info').hidden).toBe(true);
    scope.stop();
  });

  it('switches panels from the rail', async () => {
    await openOverlaid();

    trigger('history').click();
    await settle();

    expect(panel('history').hidden).toBe(false);
  });
});

it('stays open on a click elsewhere when there’s room beside the content', async () => {
  const details = await mount('#rail');
  const button = document.createElement('button');
  details.append(button);

  button.click();
  await settle();

  expect(panel('info').hidden).toBe(false);
});

it('starts folded to the rail in a slideout', async () => {
  await mount('#rail', {screenMode: 'slideout'});

  expect(panel('info').hidden).toBe(true);
  expect(trigger('info').getAttribute('aria-expanded')).toBe('false');
});

describe('in slideouts', () => {
  async function reopenSlideout(): Promise<void> {
    app?.unmount();
    await mount('#rail', {screenMode: 'slideout'});
  }

  it('opens the next slideout on the panel the person left open', async () => {
    await mount('#rail', {screenMode: 'slideout'});
    trigger('history').click();
    await settle();

    await reopenSlideout();

    expect(panel('history').hidden).toBe(false);
    expect(trigger('history').getAttribute('aria-expanded')).toBe('true');
  });

  it('keeps the next slideout folded once the person folds the column', async () => {
    await mount('#rail', {screenMode: 'slideout'});
    trigger('history').click();
    await settle();
    trigger('history').click();
    await settle();

    await reopenSlideout();

    expect(panel('history').hidden).toBe(true);
    expect(panel('info').hidden).toBe(true);
  });

  it('falls back to the first panel when the remembered one is missing', async () => {
    localStorage.setItem('Slideout.detailsPanel', JSON.stringify('missing'));

    await mount('#rail', {screenMode: 'slideout'});

    expect(panel('info').hidden).toBe(false);
  });

  it('doesn’t remember a panel the shell folded for lack of room', async () => {
    await mount('#rail', {screenMode: 'slideout'});
    trigger('history').click();
    await settle();

    overlay.value = true;
    await settle();

    await reopenSlideout();

    expect(panel('history').hidden).toBe(false);
  });

  it('leaves pages to the URL hash', async () => {
    localStorage.setItem('Slideout.detailsPanel', JSON.stringify(null));

    await mount('#rail');

    expect(panel('info').hidden).toBe(false);
  });
});

it('leaves the URL hash alone as the panels unmount', async () => {
  window.history.replaceState(null, '', '/#info');
  await mount('#rail', {syncLocationHash: true});

  app!.unmount();
  app = undefined;
  await settle();

  expect(window.location.hash).toBe('#info');
});

it('opens on the first panel that isn’t closed by default, or stays folded', () => {
  const panels = createScreenPanels();
  const add = (id: string, closedByDefault = false) =>
    panels.register({
      id,
      label: id,
      headingId: `${id}-heading`,
      icon: 'clock',
      closedByDefault,
    });

  add('runs', true);
  panels.start(undefined);
  expect(panels.openPanelId.value).toBeNull();

  add('info');
  panels.start(undefined);
  expect(panels.openPanelId.value).toBe('info');
});

it('starts open on a page with room beside the content', async () => {
  await mount('#rail');

  expect(panel('info').hidden).toBe(false);
});

it('labels each trigger with a tooltip', async () => {
  await mount('#rail');

  expect(
    [...document.querySelectorAll('#rail craft-tooltip')].map((tooltip) => [
      tooltip.getAttribute('for'),
      tooltip.textContent?.trim(),
    ])
  ).toEqual([
    ['details-panel-info', 'Info'],
    ['details-panel-history', 'History'],
  ]);
});

it('shows a panel’s own SVG in place of its named icon, labeled', async () => {
  await mount('#rail');
  svgIconPanel.value = true;
  await settle();

  const icon = trigger('news').querySelector('craft-icon')!;

  expect(icon.querySelector(':scope > svg')?.getAttribute('viewBox')).toBe(
    '0 0 16 16'
  );
  expect(icon.name).toBeUndefined();
  expect(icon.label).toBe('News');
});

it('keeps the triggers beside their panels without a rail', async () => {
  const details = await mount(null);

  expect(document.getElementById('rail')!.childElementCount).toBe(0);
  expect(details.querySelectorAll('craft-disclosure > button')).toHaveLength(2);
  expect(details.contains(panel('info'))).toBe(true);
});

describe.each([
  {mode: 'rail', rail: '#rail'},
  {mode: 'slideout', rail: null},
])('in $mode mode', ({rail}) => {
  it('opens the first panel without moving focus', async () => {
    await mount(rail);

    expect(trigger('info').getAttribute('aria-expanded')).toBe('true');
    expect(trigger('history').getAttribute('aria-expanded')).toBe('false');
    expect(panel('info').hidden).toBe(false);
    expect(panel('history').hidden).toBe(true);
    expect(document.activeElement).toBe(document.body);
  });

  it('opens one panel at a time and moves focus to its heading', async () => {
    await mount(rail);

    trigger('history').click();
    await settle();

    expect(trigger('history').getAttribute('aria-expanded')).toBe('true');
    expect(trigger('info').getAttribute('aria-expanded')).toBe('false');
    expect(panel('history').hidden).toBe(false);
    expect(panel('info').hidden).toBe(true);
    expect(document.activeElement).toBe(heading('history'));
  });

  it('closes the open panel from its trigger, leaving focus there', async () => {
    await mount(rail);

    trigger('info').focus();
    trigger('info').click();
    await settle();

    expect(trigger('info').getAttribute('aria-expanded')).toBe('false');
    expect(panel('info').hidden).toBe(true);
    expect(document.activeElement).toBe(trigger('info'));
  });

  it('closes on Escape from inside the panel and returns focus to its trigger', async () => {
    await mount(rail);

    trigger('history').click();
    await settle();
    panel('history')
      .querySelector<HTMLElement>('.inner')!
      .dispatchEvent(
        new KeyboardEvent('keydown', {key: 'Escape', bubbles: true})
      );
    await settle();

    expect(panel('history').hidden).toBe(true);
    expect(trigger('history').getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(trigger('history'));
  });

  it('leaves Escape to a control inside the panel that handled it', async () => {
    await mount(rail);

    const event = new KeyboardEvent('keydown', {
      key: 'Escape',
      bubbles: true,
      cancelable: true,
    });
    event.preventDefault();
    heading('info').dispatchEvent(event);
    await settle();

    expect(panel('info').hidden).toBe(false);
  });

  it('closes from the panel’s close button and returns focus to its trigger', async () => {
    await mount(rail);

    panel('info')
      .querySelector<HTMLElement>('craft-button[aria-label="Close {tab}"]')!
      .click();
    await settle();

    expect(panel('info').hidden).toBe(true);
    expect(document.activeElement).toBe(trigger('info'));
  });
});

it('opens a panel from the URL hash without moving focus', async () => {
  window.history.replaceState(null, '', '#history');
  await mount('#rail', {syncLocationHash: true});

  expect(panel('history').hidden).toBe(false);
  expect(document.activeElement).toBe(document.body);
});

it('moves focus into a panel its screen opens', async () => {
  await mount('#rail');

  registry.open('history');
  await settle();

  expect(panel('history').hidden).toBe(false);
  expect(document.activeElement).toBe(heading('history'));
});

it('moves focus to what its screen asks for in a panel it opens', async () => {
  await mount('#rail');

  registry.open('history', {
    focus: () => panel('history').querySelector<HTMLElement>('.inner'),
  });
  await settle();

  expect(panel('history').hidden).toBe(false);
  expect(document.activeElement?.className).toBe('inner');
});

it('falls back to the panel’s heading when what its screen asks for isn’t there', async () => {
  await mount('#rail');

  registry.open('history', {focus: () => null});
  await settle();

  expect(document.activeElement).toBe(heading('history'));
});

describe('with panels that stay from page to page', () => {
  it('adds them to the rail, but opens on the page’s own first panel', async () => {
    await mount('#rail', {chat: true});

    expect(
      [...document.querySelectorAll('#rail craft-disclosure > button')].map(
        (button) => button.id
      )
    ).toEqual([
      'details-panel-chat',
      'details-panel-info',
      'details-panel-history',
    ]);
    expect(panel('info').hidden).toBe(false);
  });

  it('opens one on request, with focus where the panel wants it, once it’s there', async () => {
    await mount('#rail');

    registry.open('chat');
    await settle();
    expect(panel('info').hidden).toBe(false);

    chatPanel.value = true;
    await settle();

    expect(panel('chat').hidden).toBe(false);
    expect(document.activeElement?.className).toBe('chat-box');
  });

  it('keeps one open on the next page', async () => {
    await mount('#rail', {chat: true});
    trigger('chat').click();
    await settle();

    pageKey.value++;
    await settle();

    expect(panel('chat').hidden).toBe(false);
    expect(panel('info').hidden).toBe(true);
  });

  it('folds the column on a page without panels of its own', async () => {
    await mount('#rail', {chat: true});

    pagePanels.value = false;
    await settle();

    expect(trigger('chat').getAttribute('aria-expanded')).toBe('false');
    expect(document.querySelector('#details section:not([hidden])')).toBeNull();
  });
});

it('opens the next page on its own first panel', async () => {
  await mount('#rail');
  trigger('history').click();
  await settle();

  pageKey.value++;
  await settle();

  expect(panel('info').hidden).toBe(false);
  expect(panel('history').hidden).toBe(true);
});

it('opens on a page panel that arrives later but comes first, until one is chosen', async () => {
  await mount('#rail');

  latePanel.value = true;
  await settle();
  expect(panel('late').hidden).toBe(false);

  latePanel.value = false;
  await settle();
  trigger('history').click();
  await settle();
  latePanel.value = true;
  await settle();

  expect(panel('history').hidden).toBe(false);
});

describe('remembering a folded column on pages', () => {
  it('opens the next page folded once the person folds the column', async () => {
    await mount('#rail');
    trigger('info').click();
    await settle();

    pageKey.value++;
    await settle();

    expect(panel('info').hidden).toBe(true);
    expect(panel('history').hidden).toBe(true);
  });

  it('opens the next page on its first panel again once the person opens one', async () => {
    await mount('#rail');
    trigger('info').click();
    await settle();
    trigger('history').click();
    await settle();

    pageKey.value++;
    await settle();

    expect(panel('info').hidden).toBe(false);
  });

  it('still opens the panel the URL hash names', async () => {
    localStorage.setItem('Page.detailsFolded', 'true');
    window.history.replaceState(null, '', '/#history');

    await mount('#rail', {syncLocationHash: true});

    expect(panel('history').hidden).toBe(false);
  });

  it('stays folded for a URL hash that names no panel', async () => {
    localStorage.setItem('Page.detailsFolded', 'true');
    window.history.replaceState(null, '', '/#content-main');

    await mount('#rail', {syncLocationHash: true});

    expect(panel('info').hidden).toBe(true);
    expect(panel('history').hidden).toBe(true);
  });

  it('opens the panel the URL hash names once it arrives', async () => {
    localStorage.setItem('Page.detailsFolded', 'true');
    window.history.replaceState(null, '', '/#late');

    await mount('#rail', {syncLocationHash: true});
    expect(panel('info').hidden).toBe(true);

    latePanel.value = true;
    await settle();

    expect(panel('late').hidden).toBe(false);
  });

  it('drops the folded panel from the URL hash', async () => {
    window.history.replaceState(null, '', '/#info');
    await mount('#rail', {syncLocationHash: true});

    trigger('info').click();
    await settle();

    expect(window.location.hash).toBe('');
  });

  it('doesn’t remember a column closed while the shell overlays it', async () => {
    await mount('#rail', {overlaid: true});
    trigger('info').click();
    await settle();
    trigger('info').click();
    await settle();

    app!.unmount();
    await mount('#rail');

    expect(panel('info').hidden).toBe(false);
  });
});

describe('with a panel the page opens itself', () => {
  it('leaves it out of the rail, and doesn’t open on it', async () => {
    await mount('#rail', {triggerless: true});

    expect(trigger('settings')).toBeNull();
    expect(panel('settings').hidden).toBe(true);
    expect(panel('info').hidden).toBe(false);
  });

  it('opens and closes it when the page asks', async () => {
    await mount('#rail', {triggerless: true});

    registry.open('settings');
    await settle();
    expect(panel('settings').hidden).toBe(false);

    registry.close('settings');
    await settle();
    expect(panel('settings').hidden).toBe(true);
  });

  it('doesn’t fold the next page when it closes', async () => {
    await mount('#rail', {triggerless: true});
    registry.open('settings');
    await settle();
    registry.close('settings');
    await settle();

    expect(localStorage.getItem('Page.detailsFolded')).not.toBe('true');
  });

  it('opens it from the URL hash', async () => {
    window.history.replaceState(null, '', '/#settings');

    await mount('#rail', {syncLocationHash: true, triggerless: true});

    expect(panel('settings').hidden).toBe(false);
  });
});

describe('sliding the column', () => {
  /** A slide that finishes when the test says. */
  function slide() {
    let finish!: () => void;
    const handle = {
      finished: new Promise<void>((resolve) => (finish = resolve)),
      cancel: vi.fn(),
      reverse: vi.fn(),
    };

    return {handle, finish: () => finish()};
  }

  it('slides it open when a panel opens on it folded', async () => {
    const reveal = vi.fn();
    await mount('#rail', {slides: {reveal}});
    trigger('info').click();
    await settle();
    expect(reveal).not.toHaveBeenCalled();

    trigger('info').click();
    await settle();
    expect(reveal).toHaveBeenCalledOnce();

    trigger('history').click();
    await settle();
    expect(reveal).toHaveBeenCalledOnce();
  });

  it('slides it shut before the panel closes', async () => {
    const {handle, finish} = slide();
    await mount('#rail', {slides: {conceal: () => handle}});

    trigger('info').click();
    await settle();
    expect(panel('info').hidden).toBe(false);
    expect(registry.closingPanelId.value).toBe('info');
    expect(trigger('info').getAttribute('aria-expanded')).toBe('false');

    finish();
    await settle();
    expect(panel('info').hidden).toBe(true);
    expect(registry.closingPanelId.value).toBeNull();
    expect(handle.cancel).toHaveBeenCalled();
  });

  it('slides it back open when the panel opens again on its way out', async () => {
    const {handle, finish} = slide();
    await mount('#rail', {slides: {conceal: () => handle}});

    trigger('info').click();
    await settle();
    trigger('info').click();
    await settle();
    expect(handle.reverse).toHaveBeenCalled();

    finish();
    await settle();
    expect(panel('info').hidden).toBe(false);
    expect(trigger('info').getAttribute('aria-expanded')).toBe('true');
  });

  it('doesn’t slide it while the shell overlays it', async () => {
    const conceal = vi.fn(() => null);
    await mount('#rail', {overlaid: true, slides: {conceal}});
    trigger('info').click();
    await settle();
    trigger('info').click();
    await settle();

    expect(conceal).not.toHaveBeenCalled();
    expect(panel('info').hidden).toBe(true);
  });
});

describe('Mod+Shift+Backslash', () => {
  const mod = detectPlatform() === 'mac' ? 'metaKey' : 'ctrlKey';

  function press(): void {
    (document.activeElement ?? document.body).dispatchEvent(
      new KeyboardEvent('keydown', {
        key: '|',
        code: 'Backslash',
        shiftKey: true,
        [mod]: true,
        bubbles: true,
        cancelable: true,
        composed: true,
      })
    );
  }

  function focusField(): HTMLInputElement {
    const field = document.createElement('input');
    document.body.append(field);
    field.focus();

    return field;
  }

  it('folds the open panel and reopens it, leaving focus where it was', async () => {
    await mount('#rail');
    trigger('history').click();
    await settle();
    const field = focusField();

    press();
    await settle();

    expect(panel('history').hidden).toBe(true);
    expect(document.activeElement).toBe(field);
    expect(announcement.value).toBe('Sidebar collapsed');

    press();
    await settle();

    expect(panel('history').hidden).toBe(false);
    expect(document.activeElement).toBe(field);
    expect(announcement.value).toBe('Sidebar expanded');
  });

  it('opens the first panel on a page it didn’t fold', async () => {
    localStorage.setItem('Page.detailsFolded', 'true');
    await mount('#rail');
    expect(panel('info').hidden).toBe(true);

    press();
    await settle();

    expect(panel('info').hidden).toBe(false);
  });

  it('hands focus to the panel’s trigger when it was inside the panel', async () => {
    await mount('#rail');
    trigger('history').click();
    await settle();
    panel('history').querySelector<HTMLElement>('.inner')!.focus();

    press();
    await settle();

    expect(document.activeElement).toBe(trigger('history'));
  });

  it('remembers the fold for the next page', async () => {
    await mount('#rail');
    focusField();

    press();
    await settle();
    pageKey.value++;
    await settle();

    expect(panel('info').hidden).toBe(true);
  });

  it('is left alone while a slideout is open over the page', async () => {
    await mount('#rail');
    stack.top = {};

    press();
    await settle();

    expect(panel('info').hidden).toBe(false);
  });

  it('leaves a slideout’s own column alone', async () => {
    await mount('#rail', {screenMode: 'slideout'});

    press();
    await settle();

    expect(panel('info').hidden).toBe(true);
  });
});
