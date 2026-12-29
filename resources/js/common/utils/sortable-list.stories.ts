import type {Meta, StoryObj} from '@storybook/vue3-vite';
import {
  defineComponent,
  onBeforeUnmount,
  onMounted,
  type PropType,
  ref,
} from 'vue';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {SortableList, type SortableListOptions} from './sortable-list';

const names = ['Apple', 'Banana', 'Cherry', 'Date', 'Elderberry', 'Fig'];

/** An item as a server template would render it. */
const itemHtml = (name: string) =>
  `<li class="flex items-center gap-sm py-xs px-sm border border-[var(--c-color-neutral-border-quiet)] rounded-md bg-[var(--c-surface-raised)]" data-name="${name}">` +
  `<span class="flex-1">${name}</span>` +
  `<craft-reorder-button move-mode label="Reorder ${name}"></craft-reorder-button>` +
  `</li>`;

/**
 * Wires `SortableList` to a rendered list, as a plugin's script would: the
 * sorter, keyboard Move, Move up and Move down, and each button's `position`.
 */
function sortable(
  list: HTMLElement,
  options: Pick<SortableListOptions, 'orientation' | 'indicator' | 'lists'>
): SortableList {
  // Every item, and each group's end item, in document order.
  const items = () => [...list.querySelectorAll<HTMLElement>('li[data-name]')];
  const isEnd = (li: HTMLElement) => li.classList.contains('sl-end');
  const movable = () => items().filter((li) => !isEnd(li));

  // Keeps Move up and Move down disabled at the ends of the list.
  const updatePositions = () => {
    const all = movable();
    all.forEach((li, index) => {
      li.querySelector<CraftReorderButton>('craft-reorder-button')!.position =
        all.length === 1
          ? 'only'
          : index === 0
            ? 'first'
            : index === all.length - 1
              ? 'last'
              : 'middle';
    });
  };

  const sorter = new SortableList({
    list,
    getItems: items,
    handle: 'craft-reorder-button',
    getLabel: (li) => li.dataset.name ?? li.innerText.trim(),
    onSort: updatePositions,
    ...options,
  });

  // The button's Move: arrow keys pick a place, Enter drops it there.
  list.addEventListener('craft-reorder-start', (event) => {
    const button = event.target as CraftReorderButton;
    sorter.startKeyboardMove(button.closest('li')!, button);
  });

  // The button's Move up and Move down.
  list.addEventListener('craft-reorder', (event) => {
    const li = (event.target as HTMLElement).closest('li')!;
    const all = movable();
    const index = all.indexOf(li);
    const {direction} = (event as CustomEvent<{direction: 'up' | 'down'}>)
      .detail;

    const previous = all[index - 1];
    const next = all[index + 1];

    // Into the next group, it goes first; into the previous one, last.
    if (direction === 'up' && previous) {
      if (previous.parentElement === li.parentElement) {
        previous.before(li);
      } else {
        previous.after(li);
      }
    } else if (direction === 'down' && next) {
      if (next.parentElement === li.parentElement) {
        next.after(li);
      } else {
        next.before(li);
      }
    }
    updatePositions();
  });

  updatePositions();
  return sorter;
}

const ServerList = defineComponent({
  props: {
    orientation: {
      type: String as PropType<'vertical' | 'horizontal'>,
      default: 'vertical',
    },
    indicator: {type: String as PropType<'line' | 'shadow'>, default: 'line'},
    /** Splits the items into groups, each closed by an end item. */
    grouped: {type: Boolean, default: false},
  },
  setup(props) {
    const root = ref<HTMLElement>();
    let sorter: SortableList | null = null;

    onMounted(() => {
      const list = root.value!;
      list.innerHTML = props.grouped
        ? ['Fruit', 'Berries']
            .map(
              (group, g) =>
                `<li class="flex flex-col gap-xs w-[14rem]"><strong>${group}</strong>` +
                `<ul class="flex flex-col gap-sm m-0 p-0 list-none">` +
                names
                  .slice(g * 3, g * 3 + 3)
                  .map(itemHtml)
                  .join('') +
                `<li class="sl-end min-h-[1rem]" data-name="${group}"></li></ul></li>`
            )
            .join('')
        : names.map(itemHtml).join('');

      sorter = sortable(list, {
        orientation: props.orientation,
        indicator: props.indicator,
        lists: props.grouped
          ? {
              isEnd: (li) => li.classList.contains('sl-end'),
              getLabel: (end) => end.dataset.name ?? '',
            }
          : undefined,
      });
    });

    onBeforeUnmount(() => sorter?.destroy());

    const listClass = props.grouped
      ? 'flex gap-lg'
      : props.orientation === 'horizontal'
        ? 'flex flex-wrap gap-sm'
        : 'flex flex-col gap-sm max-w-[20rem]';

    return {root, listClass};
  },
  template: `<ul ref="root" :class="[listClass, 'm-0 p-0 list-none']"></ul>`,
});

const meta = {
  title: 'CP/SortableList',
  component: ServerList,
  args: {orientation: 'vertical', indicator: 'line', grouped: false},
  argTypes: {
    orientation: {
      control: 'inline-radio',
      options: ['vertical', 'horizontal'],
    },
    indicator: {control: 'inline-radio', options: ['line', 'shadow']},
  },
  parameters: {
    docs: {
      description: {
        component:
          "Drag reordering for a list Vue doesn't render, such as one in a " +
          'Twig template, with the same look as `DragList`. Give it the ' +
          "list, its items and a handle selector; each item's " +
          '`craft-reorder-button` also offers Move up, Move down and Move. ' +
          'See Plugins/Drag and Drop for the wiring.\n\n' +
          "`import {SortableList} from '@craftcms/cp';`",
      },
    },
  },
} satisfies Meta<typeof ServerList>;

export default meta;

type Story = StoryObj<typeof meta>;

/** A stacked list, with a line in the gap where the item will land. */
export const Vertical: Story = {};

/** Items in a row that wraps, such as chips. */
export const Horizontal: Story = {
  args: {orientation: 'horizontal'},
};

/** The dragged item leaves the list, and a placeholder takes its new slot. */
export const Shadow: Story = {
  args: {indicator: 'shadow'},
};

/**
 * Two lists that items move between, by pointer or keyboard. Each ends with
 * an empty item that can't be dragged, so an item can land at the end of a
 * list, even an empty one. Keyboard Move names the list it lands in.
 */
export const Groups: Story = {
  args: {grouped: true},
};
