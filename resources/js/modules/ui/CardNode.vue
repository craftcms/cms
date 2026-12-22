<script setup lang="ts">
  import {computed} from 'vue';
  import UiLayoutList from './UiLayoutList.vue';
  import UiNodeList from './UiNodeList.vue';
  import type {UiLayout} from './layout';
  import type {UiChange, UiNodePayload, UiPayload} from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      label: string | null;
      actions: string[];
      layout?: UiLayout;
    }>;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();

  const isAction = (child: UiNodePayload) =>
    props.node.props.actions.includes(child.uid ?? '');
  const actions = computed(() =>
    (props.node.children ?? []).filter((child) => isAction(child))
  );
  const body = computed(() =>
    (props.node.children ?? []).filter((child) => !isAction(child))
  );
</script>

<template>
  <craft-card :data-ui-node="node.uid">
    <span v-if="node.props.label" slot="label" class="font-medium">
      {{ node.props.label }}
    </span>
    <div v-if="actions.length" slot="actions" class="card-actions">
      <UiNodeList
        layout="none"
        :nodes="actions"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="refreshable"
        @change="emit('change', $event)"
      />
    </div>
    <UiLayoutList
      :layout="node.props.layout"
      :nodes="body"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :scope="scope"
      :refreshable="refreshable"
      @change="emit('change', $event)"
    />
  </craft-card>
</template>

<style scoped>
  .card-actions {
    display: flex;
    gap: var(--c-spacing-xs);
  }
</style>
