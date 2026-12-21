<script setup lang="ts">
  import {nextTick, onBeforeUnmount, ref, useTemplateRef, watch} from 'vue';
  import DragList from '@/common/components/DragList.vue';
  import {SortableList} from '@/common/utils/sortable-list';

  /**
   * A long DragList and a long SortableList, to feel how drags scale. They
   * stay empty until a length is picked, so they don't slow every load of the
   * page.
   */
  const count = ref(0);
  const items = ref<Array<{id: number; label: string}>>([]);
  const serverList = useTemplateRef<HTMLUListElement>('server-list');
  let sortable: SortableList | null = null;

  function itemsOf(n: number) {
    return Array.from({length: n}, (_, i) => ({id: i, label: `Item ${i + 1}`}));
  }

  /** The server-style list, built outside Vue as a template would render it. */
  function buildServerList(n: number) {
    const list = serverList.value;
    if (!list) {
      return;
    }

    sortable?.destroy();
    list.replaceChildren(
      ...itemsOf(n).map(({label}) => {
        const li = document.createElement('li');
        li.className = 'stress-item';
        li.innerHTML = `<craft-reorder-button></craft-reorder-button><span>${label}</span>`;
        return li;
      })
    );
    sortable = new SortableList({
      list,
      getItems: () => [...list.children] as HTMLElement[],
      handle: 'craft-reorder-button',
      onSort: () => {},
    });
  }

  watch(
    count,
    async (n) => {
      items.value = itemsOf(n);
      await nextTick();
      buildServerList(n);
    },
    {immediate: true}
  );

  onBeforeUnmount(() => sortable?.destroy());

  function reorder(from: number, to: number) {
    const [item] = items.value.splice(from, 1);
    items.value.splice(to, 0, item!);
  }
</script>

<template>
  <div>
    <label class="flex items-center gap-sm mb-md">
      Items
      <select v-model.number="count">
        <option :value="0">None</option>
        <option :value="100">100</option>
        <option :value="1000">1,000</option>
        <option :value="5000">5,000</option>
      </select>
    </label>
    <div v-if="count" class="grid grid-cols-2 gap-md">
      <div>
        <h4 class="mb-sm">DragList</h4>
        <DragList
          class="stress-list grid gap-xs"
          data-stress="drag-list"
          :items="items"
          :item-key="(item) => item.id"
          :item-label="(item) => item.label"
          :item-class="() => 'stress-item'"
          @reorder="reorder"
        >
          <template #item="{item, setHandleRef, position}">
            <craft-reorder-button
              :ref="setHandleRef"
              :position="position"
            ></craft-reorder-button>
            <span>{{ item.label }}</span>
          </template>
        </DragList>
      </div>
      <div>
        <h4 class="mb-sm">SortableList</h4>
        <ul
          ref="server-list"
          class="stress-list grid gap-xs m-0 p-0 list-none"
          data-stress="sortable-list"
        ></ul>
      </div>
    </div>
  </div>
</template>

<style scoped>
  .stress-list {
    max-block-size: 30rem;
    overflow: auto;
  }

  .stress-list :deep(.stress-item) {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-xs);
    padding: var(--c-spacing-xs);
    border: 1px solid var(--c-color-neutral-border-quiet);
    border-radius: var(--c-radius-md);
  }
</style>
