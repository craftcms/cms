<script setup lang="ts">
  import {useTemplateRef} from 'vue';
  import {useHighlightedCode} from '@/common/composables/useHighlightedCode';
  import type {UiNodePayload} from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      html: string;
      width: number;
      inert?: boolean;
    }>;
  }>();

  useHighlightedCode(useTemplateRef('root'), () => props.node.props.html);
</script>

<template>
  <div
    ref="root"
    :inert="node.props.inert ?? true"
    :class="`width-${node.props.width}`"
    :data-ui-node="node.uid"
    v-html="node.props.html"
  ></div>
</template>
