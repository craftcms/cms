<script setup lang="ts">
  import {effectScope, onScopeDispose, watch, type EffectScope} from 'vue';
  import type {IndexingSession} from '@craftcms/ui/services/AssetIndexer';
  import type {UiNodePayload} from '@/modules/ui/types';
  import IndexingSessions from './IndexingSessions.vue';
  import {useAssetIndexer} from '@/modules/utilities/composables/useAssetIndexer';

  defineOptions({inheritAttrs: false});

  const props = defineProps<{
    node: UiNodePayload<{sessions: IndexingSession[]}>;
  }>();

  const {hasSessions} = useAssetIndexer();
  let scope: EffectScope | null = null;

  // Each page load brings the sessions as they stand, which the indexer
  // resumes, so it starts over only when they've changed.
  watch(
    () => JSON.stringify(props.node.props.sessions),
    () => {
      scope?.stop();
      scope = effectScope();
      scope.run(() =>
        useAssetIndexer({existingSessions: props.node.props.sessions})
      );
    },
    {immediate: true}
  );

  onScopeDispose(() => scope?.stop());
</script>

<template>
  <div v-if="hasSessions" :data-ui-node="node.uid">
    <IndexingSessions />
  </div>
</template>
