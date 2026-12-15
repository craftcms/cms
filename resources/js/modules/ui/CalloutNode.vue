<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {ref} from 'vue';
  import {dismissTip, isTipDismissed} from './dismissedTips';
  import type {UiNodePayload} from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      html: string;
      variant: string;
      appearance?: string;
      padding?: string | number;
      icon?: string;
      dismissible: boolean;
      width: number;
    }>;
  }>();

  // A dismissed tip stays dismissed across loads, keyed by layout element UID.
  const dismissed = ref(
    props.node.props.dismissible && isTipDismissed(props.node.uid)
  );

  function dismiss(): void {
    if (props.node.uid) {
      dismissTip(props.node.uid);
    }

    dismissed.value = true;
  }
</script>

<template>
  <craft-callout
    v-if="!dismissed"
    :class="`width-${node.props.width}`"
    :data-ui-node="node.uid"
    :variant="node.props.variant"
    v-bind="{
      ...(node.props.appearance ? {appearance: node.props.appearance} : {}),
      ...(node.props.padding !== undefined
        ? {padding: node.props.padding}
        : {}),
    }"
    :icon="node.props.icon"
    :data-dismissible="node.props.dismissible || undefined"
  >
    <div class="prose" v-html="node.props.html"></div>

    <craft-button
      v-if="node.props.dismissible"
      slot="dismiss"
      type="button"
      variant="plain"
      inherit
      size="small"
      icon="xmark-large"
      :aria-label="t('Dismiss')"
      @click="dismiss"
    ></craft-button>
  </craft-callout>
</template>
