import {createApp, h, nextTick} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import ElementCards from './ElementCards.vue';
import {useSelectable} from '@/common/composables/useSelectable';
import {cardOf} from '@/test/card-select';

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: {readOnly: false}}),
}));

describe('ElementCards', () => {
  let app: ReturnType<typeof createApp> | undefined;
  let container: HTMLElement | undefined;

  const cards = [
    {
      id: 5,
      label: 'Homepage',
      cardHeaderHtml: '',
      cardActionsHtml: '<button data-server-action>Server action</button>',
      cardContentHtml: '',
      cardFooterHtml: '',
    },
    {
      id: 6,
      label: 'Untitled entry',
      cardHeaderHtml: '',
      cardContentHtml: '',
      cardFooterHtml: '',
    },
  ];

  beforeEach(() => {
    // `craft-icon`s fetch their SVGs; left in flight they're aborted at
    // teardown and reported as unhandled errors.
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<svg></svg>'))
    );
  });

  afterEach(() => {
    app?.unmount();
    container?.remove();
    vi.unstubAllGlobals();
  });

  function mount(props: Record<string, unknown> = {}) {
    const data = (props.data as typeof cards | undefined) ?? cards;
    const selection = useSelectable<number>({ids: data.map((card) => card.id)});

    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(ElementCards, {data, selection, selectable: true, ...props} as any),
    });
    app.mount(container);

    return {root: container, selection};
  }

  it.each([
    ['nothing', {}, null],
    [
      'a disabled stand-in that assistive tech skips',
      {placeholderSelectAll: true},
      true,
    ],
  ])(
    'heads cards that can’t be selected with %s',
    async (_, props, disabled) => {
      const {root} = mount({selectable: false, ...props});
      await nextTick();

      const header = root.querySelector('.card-grid-header');
      const checkbox = header?.querySelector('craft-checkbox') as
        | (HTMLElement & {disabled?: boolean})
        | null
        | undefined;

      expect(checkbox?.disabled ?? null).toBe(disabled);
      if (disabled) {
        expect(header!.getAttribute('aria-hidden')).toBe('true');
        expect(header!.hasAttribute('inert')).toBe(true);
      }
    }
  );

  it("labels each card's checkbox with that card's own title", async () => {
    const {root} = mount();
    await nextTick();

    const labels = [...root.querySelectorAll('li')].map(
      (item) => cardOf(item).selectLabel
    );

    expect(labels).toEqual(['Select Homepage', 'Select Untitled entry']);
  });

  it("puts the server's card classes on the card, and its element class on the list item", async () => {
    const {root} = mount({
      data: [
        {
          ...cards[0],
          cardAttributes: {class: ['element', 'card', 'listener-class']},
        },
      ],
    });
    await nextTick();

    const card = root.querySelector('craft-card');

    expect(card?.classList).toContain('listener-class');
    expect(card?.classList).not.toContain('element');
    expect(card?.closest('.element')?.tagName).toBe('LI');
  });

  it('reads class lists the server sends with gaps in their keys', async () => {
    const {root} = mount({
      data: [
        {
          ...cards[0],
          cardAttributes: {class: {0: 'card', 2: 'listener-class'}},
        },
      ],
    });
    await nextTick();

    expect(root.querySelector('craft-card')?.classList).toContain(
      'listener-class'
    );
  });

  it('renders server-provided card actions when the host does not replace them', async () => {
    const {root} = mount();
    await nextTick();

    expect(root.querySelector('[data-server-action]')?.textContent).toBe(
      'Server action'
    );
  });

  // A relational field opens the element's slideout from this.
  it('asks to edit a double-clicked card, but not from its controls', async () => {
    const onEdit = vi.fn();
    const {root} = mount({onEdit});
    await nextTick();

    const first = root.querySelector('.card-grid > *')!;
    // Custom elements aren't defined here, so a plain button stands in for the
    // checkbox and the other controls a double-click should leave alone.
    const control = document.createElement('button');
    first.append(control);
    control.dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));
    expect(onEdit).not.toHaveBeenCalled();

    first.dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));
    expect(onEdit).toHaveBeenCalledWith(expect.objectContaining({id: 5}));
  });

  // An asset folder opens on double-click rather than being edited.
  it('leaves a double-click its item behavior handled alone', async () => {
    const onEdit = vi.fn();
    const onDblClick = vi.fn(() => true);
    const {root} = mount({onEdit, itemBehavior: {onDblClick}});
    await nextTick();

    const event = new MouseEvent('dblclick', {bubbles: true, cancelable: true});
    root.querySelector('.card-grid > *')!.dispatchEvent(event);

    expect(onDblClick).toHaveBeenCalledWith(
      expect.objectContaining({id: 5}),
      event
    );
    expect(event.defaultPrevented).toBe(true);
    expect(onEdit).not.toHaveBeenCalled();
  });
});
