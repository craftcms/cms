<script setup lang="ts">
  /**
   * Renders the `SystemMessages` UI node, used by the System Messages utility
   * and notification settings.
   */
  import type {BaseOption} from '@/common/types';
  import type {UiNodePayload} from '@/modules/ui/types';
  import type {SystemMessageData} from '@/modules/utilities/types/utilities';
  import SystemMessages from './SystemMessages.vue';

  defineProps<{
    node: UiNodePayload<{
      messages: Array<Omit<SystemMessageData, 'language'>>;
      locales: Array<BaseOption>;
      primaryLanguage: string;
      headingLevel: number;
    }>;
  }>();
</script>

<template>
  <div :data-ui-node="node.uid">
    <SystemMessages
      :messages="node.props.messages"
      :locales="node.props.locales"
      :primary-language="node.props.primaryLanguage"
      :heading-level="node.props.headingLevel"
    />
  </div>
</template>
