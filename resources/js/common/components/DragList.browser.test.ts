import {createApp, defineComponent, h, nextTick, ref} from 'vue';
import {afterEach, expect, it} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser';
import '@craftcms/ui/components/reorder-button/reorder-button';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import DragList from './DragList.vue';

let unmount: (() => void) | undefined;

afterEach(() => {
  unmount?.();
  document.body.innerHTML = '';
});

type Item = {id: string};

function move<T>(items: T[], from: number, to: number): void {
  const [item] = items.splice(from, 1);
  items.splice(to, 0, item!);
}

/** A list of items with a reorder button each, rendering `inner` in its first item. */
function list(items: {value: Item[]}, inner?: () => unknown) {
  return h(
    DragList as never,
    {
      items: items.value,
      itemKey: (item: Item) => item.id,
      itemLabel: (item: Item) => item.id,
      onReorder: (from: number, to: number) => move(items.value, from, to),
    },
    {
      item: ({
        item,
        index,
        setHandleRef,
      }: {
        item: Item;
        index: number;
        setHandleRef: (el: unknown) => void;
      }) => [
        h('craft-reorder-button', {ref: setHandleRef, 'data-id': item.id}),
        index === 0 && inner ? inner() : null,
      ],
    }
  );
}

it('moves an item of a nested list without moving the item it’s in', async () => {
  const outer = ref<Item[]>([{id: 'block-a'}, {id: 'block-b'}]);
  const inner = ref<Item[]>([{id: 'field-a'}, {id: 'field-b'}]);
  const app = createApp(
    defineComponent({render: () => list(outer, () => list(inner))})
  );
  const root = document.createElement('div');
  document.body.append(root);
  app.mount(root);
  unmount = () => app.unmount();
  await nextTick();

  const button = document.querySelector<CraftReorderButton>(
    'craft-reorder-button[data-id="field-a"]'
  )!;
  await button.updateComplete;
  button.focus();
  button.dispatchEvent(
    new CustomEvent('craft-reorder-start', {bubbles: true, composed: true})
  );
  await userEvent.keyboard('{ArrowDown}{Enter}');
  await nextTick();

  expect(inner.value.map((item) => item.id)).toEqual(['field-b', 'field-a']);
  expect(outer.value.map((item) => item.id)).toEqual(['block-a', 'block-b']);
});

it('drops along the axis its orientation has now, not the one it started with', async () => {
  const {page} = await import('vite-plus/test/browser');
  const items = ref<Item[]>([{id: 'a'}, {id: 'b'}, {id: 'c'}]);
  const orientation = ref<'vertical' | 'horizontal'>('horizontal');
  const app = createApp(
    defineComponent({
      render: () =>
        h(
          DragList as never,
          {
            items: items.value,
            orientation: orientation.value,
            itemKey: (item: Item) => item.id,
            itemAttrs: () => ({style: 'height: 40px; width: 200px'}),
            style: `display: flex; flex-direction: ${
              orientation.value === 'vertical' ? 'column' : 'row'
            }; list-style: none; padding: 0`,
            onReorder: (from: number, to: number) =>
              move(items.value, from, to),
          },
          {
            item: ({
              item,
              setHandleRef,
            }: {
              item: Item;
              setHandleRef: (el: unknown) => void;
            }) => [h('span', {ref: setHandleRef, 'data-id': item.id}, item.id)],
          }
        ),
    })
  );
  const root = document.createElement('div');
  document.body.append(root);
  app.mount(root);
  unmount = () => app.unmount();

  orientation.value = 'vertical';
  await nextTick();

  const rows = document.querySelectorAll<HTMLElement>('.cp-drag-list > li');
  await page
    .elementLocator(rows[0]!.querySelector('[data-id]')!)
    .dropTo(page.elementLocator(rows[2]!), {targetPosition: {x: 10, y: 35}});
  await nextTick();

  expect(items.value.map((item) => item.id)).toEqual(['b', 'c', 'a']);
});
