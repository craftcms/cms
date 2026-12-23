<script setup lang="ts">
  import CodeHighlight from '@/common/components/CodeHighlight.vue';

  defineProps<{
    data: any;
  }>();
</script>

<template>
  <craft-pane variant="code" padding="md">
    <CodeHighlight language="json" :value="data" class="var-dump" />
  </craft-pane>
</template>

<style scoped>
  .var-dump {
    font-size: 0.7rem;
  }
</style>
