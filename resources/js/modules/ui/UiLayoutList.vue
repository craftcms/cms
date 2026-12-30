<script setup lang="ts">
  /**
   * Nodes in a layout, or in `listLayout` without one. A column keeps runs of
   * fields on the field grid; a row makes each node its own item, so its width
   * can be its share of the row.
   */
  import {computed} from 'vue';
  import UiNodeList from './UiNodeList.vue';
  import {layoutClasses, layoutStyle, type UiLayout} from './layout';
  import type {
    UiChange,
    UiNodeListLayout,
    UiNodePayload,
    UiPayload,
  } from './types';

  const props = defineProps<{
    layout?: UiLayout | null;
    listLayout?: UiNodeListLayout;
    nodes: UiNodePayload[];
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
    /** Attributes for each field group, such as `separated`. */
    fieldGroup?: Record<string, unknown>;
  }>();
  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();

  const classes = computed(() =>
    props.layout ? layoutClasses(props.layout) : undefined
  );
  const style = computed(() =>
    props.layout ? layoutStyle(props.layout) : undefined
  );
</script>

<template>
  <div
    v-if="layout?.direction === 'horizontal'"
    :class="classes"
    :style="style"
  >
    <UiNodeList
      layout="none"
      :nodes="nodes"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :scope="scope"
      :refreshable="refreshable"
      @change="emit('change', $event)"
    />
  </div>
  <UiNodeList
    v-else
    :layout="layout ? 'stack' : listLayout"
    :class="classes"
    :style="style"
    :nodes="nodes"
    :values="values"
    :errors="errors"
    :touched-paths="touchedPaths"
    :scope="scope"
    :refreshable="refreshable"
    :field-group="fieldGroup"
    @change="emit('change', $event)"
  />
</template>
