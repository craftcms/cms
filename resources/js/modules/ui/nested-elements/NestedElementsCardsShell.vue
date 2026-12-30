<script setup lang="ts">
  import {usePasteElementsShortcut} from '@/modules/elements/composables/usePasteElementsShortcut';
  import {tryOnScopeDispose, useEventListener} from '@vueuse/core';
  import {computed, inject, ref, shallowRef, watch} from 'vue';
  import {useSelectable} from '@/common/composables/useSelectable';
  import {useFocusThroughRedraw} from '@/common/composables/useFocusThroughRedraw';
  import {onElementChanged} from '@/modules/elements/element-instances';
  import {NestedOwnerEditorKey} from '@/modules/elements/nested-owner';
  import NestedElementsCards from './NestedElementsCards.vue';
  import {useNestedElementsControl} from './nested-elements-context';
  import {
    markInvalidElements,
    type NestedElementsProps,
  } from './nested-elements';
  import {
    useNestedElementOperations,
    type NestedElementOperations,
  } from './useNestedElementOperations';

  const props = defineProps<{
    control: NestedElementsProps;
    editable: boolean;
  }>();

  const owner = inject(NestedOwnerEditorKey, null);
  const controlContext = useNestedElementsControl();
  const container = ref<HTMLElement>();
  const invalidElementIds = owner?.invalidElementIds ?? ref(new Set<number>());
  const manager = computed(() => props.control.manager);
  /**
   * A reorder being saved, shown until it's done. Payloads that arrive in the
   * meantime are put in its order too, as preparing the owner re-renders it
   * before the reorder is saved; any card it doesn't name goes last.
   */
  const previewedOrder = shallowRef<number[] | null>(null);
  const orderedCards = computed(() => {
    const order = previewedOrder.value;

    if (!order) {
      return props.control.cards;
    }

    const position = (id: number): number => {
      const index = order.indexOf(id);
      return index < 0 ? order.length : index;
    };

    return [...props.control.cards].sort(
      (a, b) => position(a.id) - position(b.id)
    );
  });
  const cards = computed(() =>
    markInvalidElements(orderedCards.value, invalidElementIds.value)
  );
  const editable = computed(() => props.editable);
  const offset = shallowRef(0);
  const count = computed(() => cards.value.length);
  const canReorder = computed(
    () => props.editable && Boolean(manager.value?.sortable)
  );
  let operations!: NestedElementOperations;
  const selection = useSelectable<number>({
    ids: () => cards.value.map((element) => element.id),
    enabled: editable,
    readOnly: () => !props.editable || operations.busy.value,
  });
  operations = useNestedElementOperations({
    elements: cards,
    previewOrder: (ids) => (previewedOrder.value = ids),
    offset,
    canReorder,
    selection,
    count,
    refresh: async () => {},
    manager,
    owner,
    editable,
    controlPath: controlContext.path,
    container,
    markModified: controlContext.markModified,
  });

  usePasteElementsShortcut(container, {
    canPaste: () => operations.canPaste.value,
    paste: () => operations.paste(),
  });
  watch(cards, () => selection.prune());

  // A focused link in a card that's redrawn, such as one renamed in another
  // tab, keeps focus.
  useFocusThroughRedraw(container, cards, () =>
    cards.value.map(({id}) => id).join()
  );

  // Cards saved in another tab are redrawn by their owner, once for all the
  // cards saved together. Changes made here refresh it where they happen. One
  // saved during an operation here is redrawn once the operation is done,
  // since its refresh may have been sent before the save.
  let refreshQueued = false;
  let changedDuringOperation = false;

  function refreshForChangesElsewhere(): void {
    if (!owner?.refresh || refreshQueued) {
      return;
    }
    refreshQueued = true;
    queueMicrotask(() => {
      refreshQueued = false;
      owner.refresh?.({changedElsewhere: true}).catch(() => {});
    });
  }

  tryOnScopeDispose(
    onElementChanged((id) => {
      const shown =
        id === null
          ? cards.value.length > 0
          : cards.value.some((card) => card.id === id);
      if (!shown) {
        return;
      }
      if (operations.busy.value) {
        changedDuringOperation = true;
        return;
      }
      refreshForChangesElsewhere();
    })
  );
  watch(operations.busy, (busy) => {
    if (!busy && changedDuringOperation) {
      changedDuringOperation = false;
      refreshForChangesElsewhere();
    }
  });

  useEventListener(window, 'craft:nested-validation', (event: Event) => {
    if (
      event.target instanceof Element &&
      event.target.contains(container.value ?? null)
    ) {
      invalidElementIds.value = new Set(
        (event as CustomEvent<{ids: number[]}>).detail.ids
      );
    }
  });
</script>

<template>
  <div ref="container" tabindex="-1" @focus.self="operations.onContainerFocus">
    <div v-if="operations.error.value" role="alert">
      {{ operations.error.value }}
    </div>
    <NestedElementsCards
      :cards="cards"
      :manager="manager"
      :selection="selection"
      :single-column="control.viewMode === 'cards'"
      :editable="editable"
      :operations="operations"
      :quick-edit="operations.quickEdit"
      :edit-opener="container"
    />
  </div>
</template>
