<script setup lang="ts">
  /** A mapping panel's two tabs: the mapping table, and how existing elements are matched. */
  import '@craftcms/ui/components/tabs/tabs';
  import '@craftcms/ui/components/tab/tab';
  import {t} from '@craftcms/ui';
  import {useId} from 'vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import MappingTable from './MappingTable.vue';
  import MatchFields from './MatchFields.vue';
  import type {MappingColumnEntry} from './types';

  defineProps<{
    groups: Array<{label: string | null; cols: MappingColumnEntry[]}>;
  }>();

  defineSlots<{
    /** More of the mapping, below its table. */
    default?: () => any;
    /** More of the matching, below the fields to match on. */
    matching?: () => any;
  }>();

  // panels stack, so each needs ids of its own
  const id = useId();
</script>

<template>
  <LayoutSlot name="content-tabs">
    <craft-tabs :label="t('Mapping')">
      <craft-tab slot="tab" :controls="`${id}-mapping`">{{
        t('Mapping')
      }}</craft-tab>
      <craft-tab slot="tab" :controls="`${id}-matching`">{{
        t('Matching')
      }}</craft-tab>
    </craft-tabs>
  </LayoutSlot>

  <section :id="`${id}-mapping`">
    <craft-field-group class="py-md">
      <MappingTable :groups="groups" />
      <slot></slot>
    </craft-field-group>
  </section>

  <section :id="`${id}-matching`" class="hidden">
    <!-- lint-tailwind-ignore -->
    <CpContainer class="pt-6 pb-lg">
      <craft-field-group class="mapping-tabs__matching">
        <MatchFields :groups="groups" />
        <slot name="matching"></slot>
      </craft-field-group>
    </CpContainer>
  </section>
</template>

<style scoped>
  .mapping-tabs__matching {
    --c-field-group-gap: calc(var(--c-spacing) * 6);
  }
</style>
