import type {Meta, StoryObj} from '@storybook/vue3-vite';
import {type Component, defineComponent, type PropType, ref} from 'vue';
import DragList from './DragList.vue';

interface Fruit {
  id: number;
  name: string;
}

const fruits = (count = 6): Fruit[] =>
  ['Apple', 'Banana', 'Cherry', 'Date', 'Elderberry', 'Fig', 'Grape', 'Kiwi']
    .slice(0, count)
    .map((name, i) => ({id: i + 1, name}));

/**
 * Moves the items `carried` with the one at `from`, keeping their order, so
 * that one lands at `to`. `reorder` reports only the grabbed item; a list
 * that drags a selection moves the rest itself.
 */
function moveCarried<T>(items: T[], from: number, to: number, carried: T[]) {
  const grabbed = items[from]!;
  const rest = items.filter((item) => !carried.includes(item));
  const at = Math.max(0, Math.min(rest.length, to - carried.indexOf(grabbed)));
  rest.splice(at, 0, ...carried);
  items.splice(0, items.length, ...rest);
}

/**
 * A `DragList` of named items, each with a `craft-reorder-button` as its
 * handle. The button's Move up and Move down go through the slot's
 * `moveTo`, and the list adds Move, for moving with the arrow keys.
 */
const FruitList = defineComponent({
  // Generic over its item type, which a `components` entry can't take.
  components: {DragList: DragList as Component},
  props: {
    orientation: {
      type: String as PropType<'vertical' | 'horizontal' | 'grid'>,
      default: 'vertical',
    },
    indicator: {type: String as PropType<'line' | 'shadow'>, default: 'line'},
    count: {type: Number, default: 6},
    selectable: {type: Boolean, default: false},
  },
  setup(props) {
    const items = ref(fruits(props.count));
    const selected = ref<Fruit[]>([]);

    /** The items a drag of `item` carries: the selection, if it's in it. */
    function draggees(item: Fruit): Fruit[] {
      return selected.value.includes(item)
        ? items.value.filter((other) => selected.value.includes(other))
        : [item];
    }

    function reorder(from: number, to: number) {
      moveCarried(items.value, from, to, draggees(items.value[from]!));
    }

    function toggle(item: Fruit) {
      selected.value = selected.value.includes(item)
        ? selected.value.filter((other) => other !== item)
        : [...selected.value, item];
    }

    const listClass = {
      vertical: 'flex flex-col gap-sm max-w-[20rem]',
      horizontal: 'flex flex-wrap gap-sm',
      grid: 'grid grid-cols-[repeat(3,10rem)] gap-sm',
    };
    const itemClass =
      'flex items-center gap-sm py-xs px-sm border border-[var(--c-color-neutral-border-quiet)] rounded-md bg-[var(--c-surface-raised)]';

    return {items, selected, draggees, reorder, toggle, listClass, itemClass};
  },
  template: `
    <DragList
      :class="listClass[orientation]"
      :items="items"
      :item-key="(item) => item.id"
      :item-label="(item) => item.name"
      :item-class="() => itemClass"
      :orientation="orientation"
      :indicator="indicator"
      :draggees="selectable ? draggees : undefined"
      @reorder="reorder"
    >
      <template #item="{item, index, setHandleRef, position, orientation: buttonOrientation, moveTo}">
        <craft-checkbox
          v-if="selectable"
          :checked="selected.includes(item)"
          :label="'Select ' + item.name"
          label-hidden
          @change="toggle(item)"
        ></craft-checkbox>
        <span class="flex-1">{{ item.name }}</span>
        <craft-reorder-button
          :ref="setHandleRef"
          :label="'Reorder ' + item.name"
          :position="position"
          :orientation="buttonOrientation"
          @craft-reorder="(e) => moveTo(e.detail.direction === 'up' ? index - 1 : index + 2)"
        ></craft-reorder-button>
      </template>
    </DragList>
  `,
});

const meta = {
  title: 'CP/DragList',
  component: FruitList,
  args: {
    orientation: 'vertical',
    indicator: 'line',
    count: 6,
    selectable: false,
  },
  argTypes: {
    orientation: {
      control: 'inline-radio',
      options: ['vertical', 'horizontal', 'grid'],
    },
    indicator: {control: 'inline-radio', options: ['line', 'shadow']},
  },
  parameters: {
    docs: {
      description: {
        component:
          'A list whose items can be dragged into a new order, the way ' +
          "Craft's own lists are: a line shows where the item will land " +
          '(or a shadow, with `indicator="shadow"`), and a copy of it follows ' +
          'the pointer. Drag an item by its reorder button, or open the ' +
          'button and choose Move to move it with the arrow keys. ' +
          'See Plugins/Drag and Drop.\n\n' +
          "`import {DragList} from '@craftcms/cp';`",
      },
    },
  },
} satisfies Meta<typeof FruitList>;

export default meta;

type Story = StoryObj<typeof meta>;

/** A stacked list, with a line in the gap where the item will land. */
export const Vertical: Story = {};

/**
 * Items in a row that wraps. The line stands upright between items, and the
 * reorder button's moves read Move forward and Move backward.
 */
export const Horizontal: Story = {
  args: {orientation: 'horizontal'},
};

/** A grid of tiles, such as cards. Drops follow the pointer across rows. */
export const Grid: Story = {
  args: {orientation: 'grid', count: 8},
};

/**
 * The dragged item leaves the list, and a placeholder its size takes the
 * slot it would land in. Use it where items differ in size and the line
 * would hide how the list reflows, as the field layout designer does.
 */
export const Shadow: Story = {
  args: {indicator: 'shadow'},
};

/**
 * Check a few items, then drag one of them: the rest of the selection comes
 * along as a stack of copies, and lands with it.
 */
export const DragASelection: Story = {
  args: {selectable: true},
};
