import {setIconResolver} from '@craftcms/ui/utilities/icons';
import {nothing} from 'lit';
import {afterEach, beforeAll, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser';
import {createApp, defineComponent, h, nextTick, ref, type App} from 'vue';
import type {ElementEditPayload} from '@/modules/elements/composables/useElementEditor';
import {DetailsScreen} from '@/test/DetailsScreen';
import ElementDetailsPanels from './ElementDetailsPanels.vue';
import '../../../../css/cp.css';

vi.mock('@craftcms/ui', () => ({t: (message: string) => message}));
vi.mock('./RevisionsList.vue', () => ({default: {render: () => null}}));
vi.mock('@/modules/activity/components/ActivityTimelineComment.vue', () => ({
  default: {render: () => h('div', {style: 'block-size: 6rem'})},
}));

// Loaded, with more events than the column has room for.
vi.mock('@/modules/activity/composables/useActivityTimeline', async () => {
  const {ref} = await import('vue');
  const event = {render: () => h('p', {style: 'block-size: 3rem'}, 'Event')};
  const events = Array.from({length: 40}, (_, id) => ({
    id,
    component: event,
    props: {},
  }));

  return {
    useActivityTimeline: () => ({
      addOrUpdateEvent: () => {},
      dayGroups: ref([{key: 'today', label: 'Today', events}]),
      events: ref(events),
      hasLoaded: ref(true),
      load: () => {},
      scrollToEnd: async () => {},
      status: ref('loaded'),
    }),
  };
});

let app: App | undefined;
let container: HTMLElement | undefined;
let classicScrollbars: HTMLStyleElement | undefined;

beforeAll(() => setIconResolver(() => nothing));

afterEach(() => {
  app?.unmount();
  container?.remove();
  classicScrollbars?.remove();
  classicScrollbars = undefined;
  app = undefined;
  container = undefined;
});

async function settle(): Promise<void> {
  for (let i = 0; i < 4; i++) {
    await vi.dynamicImportSettled();
    await nextTick();
  }
}

/** Renders the editor's panels in a details column, with Activity open. */
async function openActivity(): Promise<void> {
  const detailsPanels = ref<{select: (panelId: string) => void} | null>(null);

  container = document.createElement('div');
  container.style.cssText = 'inline-size: 480px; block-size: 400px';
  document.body.append(container);
  app = createApp(
    defineComponent({
      setup: () => () =>
        h(DetailsScreen, () =>
          h(ElementDetailsPanels, {
            ref: detailsPanels,
            payload: {
              activityTimelineUrl: '/activity',
            } as ElementEditPayload,
            activityTimelineVersion: 0,
            updatePayload: vi.fn(),
            submitAction: vi.fn(),
          })
        ),
    })
  );
  app.config.compilerOptions.isCustomElement = (tag) => tag.includes('-');
  app.mount(container);
  await settle();
  detailsPanels.value?.select('activity');
  await settle();
}

/** The open panel's section, or a closed one's, by its heading. */
function panelSection(label?: string): HTMLElement {
  const sections = [...container!.querySelectorAll<HTMLElement>('section')];

  return label
    ? sections.find(
        (section) => section.querySelector('h3')?.textContent?.trim() === label
      )!
    : sections.find((section) => !section.hidden)!;
}

it('scrolls the activity timeline out to the edges of its panel', async () => {
  // Scrollbars that take room, as on Windows, rather than overlay ones, which
  // can't show a gutter. Styling them is what makes Chromium draw them so;
  // standard scrollbar styles anywhere above would switch that off.
  classicScrollbars = document.createElement('style');
  classicScrollbars.textContent = `
    * { scrollbar-width: auto !important; scrollbar-color: auto !important; }
    ::-webkit-scrollbar { inline-size: 12px; }
    ::-webkit-scrollbar-thumb { background: gray; }
  `;
  document.head.append(classicScrollbars);

  await openActivity();

  const section = panelSection();
  const scroller = section.querySelector<HTMLElement>(
    '.activity-timeline__scroll'
  )!;
  // It has more than it can show, with a scrollbar that takes up room.
  expect(scroller.scrollHeight).toBeGreaterThan(scroller.clientHeight);
  expect(scroller.offsetWidth - scroller.clientWidth).toBeGreaterThan(0);

  // Its scrollbar sits at the panel's edges, with no empty gutter beside it
  // from a body that keeps room for a scrollbar of its own.
  const sectionRect = section.getBoundingClientRect();
  const scrollerRect = scroller.getBoundingClientRect();
  expect(scrollerRect.left).toBe(sectionRect.left);
  expect(scrollerRect.right).toBe(sectionRect.right);
});

it('gives the activity timeline the same scrollbar as other panels', async () => {
  await openActivity();

  const scroller = panelSection().querySelector<HTMLElement>(
    '.activity-timeline__scroll'
  )!;
  // The Info panel's body, after its header, which scrolls the way every
  // other panel's does.
  const infoBody = panelSection('Info').children[1]!;

  // Both at rest: hovering or focusing within a scroller reveals its thumb,
  // and the pointer could be anywhere an earlier test left it.
  (document.activeElement as HTMLElement | null)?.blur();
  const elsewhere = document.createElement('div');
  elsewhere.style.cssText =
    'position: fixed; inset-block-end: 0; inset-inline-end: 0; inline-size: 8px; block-size: 8px';
  document.body.append(elsewhere);
  await userEvent.hover(elsewhere);
  elsewhere.remove();
  expect(scroller.matches(':hover, :focus-within')).toBe(false);
  expect(infoBody.matches(':hover, :focus-within')).toBe(false);

  const info = getComputedStyle(infoBody);
  // Its styles apply, rather than the defaults that would match anything.
  expect(info.scrollbarWidth).toBe('thin');
  expect(info.animationName).not.toBe('none');

  const timeline = getComputedStyle(scroller);
  for (const property of [
    'scrollbarWidth',
    'scrollbarColor',
    'scrollbarGutter',
    'animationName',
    'animationTimeline',
  ] as const) {
    expect(timeline[property], property).toBe(info[property]);
  }
});
