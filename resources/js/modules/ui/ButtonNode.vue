<script setup lang="ts">
  import {computed, inject, useId} from 'vue';
  import {openSlideout} from '@/common/slideouts';
  import {UiFormKey} from './form';
  import type {UiNodePayload} from './types';

  defineOptions({inheritAttrs: false});

  const props = defineProps<{
    node: UiNodePayload<{
      label: string;
      icon: string | null;
      iconOnly: boolean;
      url: string | null;
      slideout: boolean;
      submit?: boolean;
      variant?: string;
      download?: boolean;
    }>;
  }>();
  const form = inject(UiFormKey, null);
  const id = useId();
  // In a Form node, the node sends the request; outside one, the screen's form does.
  const submittedForm = computed(() => (props.node.props.submit ? form : null));

  // Left unset rather than undefined, so the button keeps its default.
  const variant = computed(() =>
    props.node.props.iconOnly ? 'plain' : props.node.props.variant
  );

  function onClick(event: MouseEvent): void {
    if (submittedForm.value) {
      submittedForm.value.submit();
      return;
    }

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
    :type="node.props.submit && !submittedForm ? 'submit' : 'button'"
    .loading="submittedForm?.processing.value ?? false"
    :href="node.props.url ?? undefined"
    :download="node.props.download ? '' : undefined"
    v-bind="variant ? {variant} : {}"
    :size="node.props.iconOnly ? 'small' : undefined"
    :icon="node.props.iconOnly ? '' : undefined"
    :id="node.props.iconOnly ? id : undefined"
    :data-ui-node="node.uid"
    @click="onClick"
  >
    <craft-icon
      v-if="node.props.icon"
      :name="node.props.icon"
      :label="node.props.iconOnly ? node.props.label : undefined"
      :slot="node.props.iconOnly ? undefined : 'prefix'"
    ></craft-icon>
    <template v-if="!node.props.iconOnly">{{ node.props.label }}</template>
  </craft-button>
  <!-- An icon-only button's visible label. Its icon's label still names a link, whose anchor the tooltip can't reach. -->
  <craft-tooltip v-if="node.props.iconOnly" :for="id" invoker-relation="label">
    {{ node.props.label }}
  </craft-tooltip>
</template>
