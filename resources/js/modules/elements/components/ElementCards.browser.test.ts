import '../../../../css/cp.css';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, type App} from 'vue';
import ElementCards from './ElementCards.vue';
import {useSelectable} from '@/common/composables/useSelectable';

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: {readOnly: false}}),
}));

let app: App | undefined;

beforeEach(() => {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response('<svg></svg>'))
  );
});

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  vi.unstubAllGlobals();
});

async function mountGrid(width: string): Promise<HTMLElement> {
  const data = [5, 6].map((id) => ({
    id,
    label: `Entry ${id}`,
    cardHeaderHtml: `Entry ${id}`,
    cardContentHtml: '',
    cardFooterHtml: '',
  }));
  const selection = useSelectable<number>({ids: data.map((card) => card.id)});
  const container = document.createElement('div');
  container.style.width = width;
  document.body.append(container);
  app = createApp({
    render: () =>
      h(ElementCards, {data, selection, selectable: true, sortable: true}),
  });
  app.mount(container);
  await nextTick();
  await customElements.whenDefined('craft-card');
  return container;
}

it('fits its cards and their reorder handles in a container narrower than a column', async () => {
  // A relation field's width at a 320px-wide viewport.
  const container = await mountGrid('248px');
  const right = container.getBoundingClientRect().right;
  const cards = [...container.querySelectorAll('.card-grid > li')];
  const handles = [...container.querySelectorAll('[data-drag-handle]')];

  expect(cards).toHaveLength(2);
  expect(handles).toHaveLength(2);
  for (const element of [...cards, ...handles]) {
    expect(element.getBoundingClientRect().right).toBeLessThanOrEqual(right);
  }
});

it('still puts cards side by side when there is room for two columns', async () => {
  const container = await mountGrid('600px');
  const [first, second] = [
    ...container.querySelectorAll('.card-grid > li'),
  ].map((card) => card.getBoundingClientRect());

  expect(second!.top).toBe(first!.top);
  expect(second!.left).toBeGreaterThan(first!.right);
});
