<script setup lang="ts">
  import type {UiNodePayload} from './types';

  defineOptions({inheritAttrs: false});

  defineProps<{
    node: UiNodePayload<{text: string; monospace: boolean}>;
  }>();
</script>

<template>
  <div
    class="whitespace-pre-wrap wrap-anywhere"
    :class="{'font-mono text-xs': node.props.monospace}"
    :data-ui-node="node.uid"
    v-text="node.props.text"
  ></div>
</template>
