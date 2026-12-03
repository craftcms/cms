<script setup lang="ts">
  import {openSlideout} from '@/common/slideouts';
  import type {UiNodePayload} from './types';

  defineOptions({inheritAttrs: false});

  const props = defineProps<{
    node: UiNodePayload<{
      label: string;
      icon: string | null;
      iconOnly: boolean;
      url: string | null;
      slideout: boolean;
    }>;
  }>();

  function onClick(event: MouseEvent): void {
    // A modified click still follows the link, to open the screen in a tab.
    if (
      !props.node.props.slideout ||
      !props.node.props.url ||
      event.altKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey
    ) {
      return;
    }

    event.preventDefault();
    void openSlideout(props.node.props.url, {
      opener: event.currentTarget as HTMLElement,
    });
  }
</script>

<template>
  <craft-button
    type="button"
    :href="node.props.url ?? undefined"
    :variant="node.props.iconOnly ? 'plain' : undefined"
    :size="node.props.iconOnly ? 'small' : undefined"
    :icon="node.props.iconOnly ? '' : undefined"
    :data-ui-node="node.uid"
    @click="onClick"
  >
    <craft-icon
      v-if="node.props.icon"
      :name="node.props.icon"
      :label="node.props.iconOnly ? node.props.label : undefined"
    ></craft-icon>
    <template v-if="!node.props.iconOnly">{{ node.props.label }}</template>
  </craft-button>
</template>
