<script setup lang="ts">
  /**
   * A table row's "…" menu whose `http` actions run in place. While one of its
   * requests is in flight, a spinner stands in for the menu, and the page
   * updates the row from the response once it succeeds (see
   * `useRowActionUpdates`).
   *
   * The menu is hidden rather than removed while the request runs, so the
   * item that ran it stays in the document and its success or error
   * `craft-state-change` still bubbles up to the table. It keeps its space,
   * so the row doesn't shift.
   */
  import {
    computed,
    nextTick,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
  } from 'vue';
  import {t} from '@craftcms/ui';
  import ActionMenu, {
    type ActionItems,
  } from '@/common/components/ActionMenu.vue';

  defineOptions({inheritAttrs: false});

  const props = defineProps<{
    actions: ActionItems;
    /** The row's name, so the spinner can say what's running on what. */
    name?: string;
  }>();

  const busy = ref(false);
  /** The label of the item whose request is running. */
  const runningAction = ref('');
  const spinnerLabel = computed(() =>
    props.name && runningAction.value
      ? t('Running “{action}” for {name}', {
          action: runningAction.value,
          name: props.name,
        })
      : t('Loading')
  );

  /**
   * The items stay as they were while a request runs. If the row changed
   * meanwhile, new items would replace the one running it, and its success
   * or error event would fire on a detached element.
   */
  const shownActions = shallowRef(props.actions);
  watch([() => props.actions, busy], ([actions, isBusy]) => {
    if (!isBusy) {
      shownActions.value = actions;
    }
  });
  const root = useTemplateRef<HTMLElement>('root');
  const spinner = useTemplateRef<HTMLElement>('spinner');

  function hasFocus(): boolean {
    return !!root.value?.contains(document.activeElement);
  }

  /**
   * Focus follows the swap, so a keyboard or screen reader user isn't left
   * on a hidden invoker: onto the spinner, which says it's loading, and back
   * to the invoker once the request settles.
   */
  async function onStateChange(event: Event): Promise<void> {
    const {state, actionType} = (event as CustomEvent).detail ?? {};

    if (actionType !== 'http') {
      return;
    }

    if (state === 'loading') {
      runningAction.value =
        (event.target as HTMLElement | null)?.textContent?.trim() ?? '';
      const refocus =
        hasFocus() ||
        !document.activeElement ||
        document.activeElement === document.body;
      busy.value = true;
      await nextTick();
      if (refocus) {
        spinner.value?.focus();
      }
    } else if (busy.value && (state === 'success' || state === 'error')) {
      const refocus = hasFocus();
      busy.value = false;
      await nextTick();
      if (refocus) {
        root.value
          ?.querySelector<HTMLElement>('craft-action-menu > [slot="invoker"]')
          ?.focus();
      }
    }
  }
</script>

<template>
  <div ref="root" class="row-action-menu" @craft-state-change="onStateChange">
    <craft-spinner
      v-if="busy"
      ref="spinner"
      :label="spinnerLabel"
    ></craft-spinner>
    <ActionMenu
      v-bind="$attrs"
      :style="busy ? {visibility: 'hidden'} : undefined"
      :actions="shownActions"
    />
  </div>
</template>

<style scoped lang="scss">
  .row-action-menu {
    position: relative;
    display: inline-flex;
  }

  craft-spinner {
    --size: 1em;

    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
  }
</style>
