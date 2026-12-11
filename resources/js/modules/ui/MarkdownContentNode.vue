<script setup lang="ts">
  import {useTemplateRef} from 'vue';
  import {useHighlightedCode} from '@/common/composables/useHighlightedCode';
  import type {UiNodePayload} from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      html: string;
      displayInPane: boolean;
      width: number;
    }>;
  }>();

  useHighlightedCode(useTemplateRef('root'), () => props.node.props.html);
</script>

<template>
  <craft-pane
    v-if="node.props.displayInPane"
    ref="root"
    appearance="outline-fill"
    class="markdown prose"
    :class="`width-${node.props.width}`"
    :data-ui-node="node.uid"
    v-html="node.props.html"
  ></craft-pane>
  <div
    v-else
    ref="root"
    class="markdown prose"
    :class="`width-${node.props.width}`"
    :data-ui-node="node.uid"
    v-html="node.props.html"
  ></div>
</template>
