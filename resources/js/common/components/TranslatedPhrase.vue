<script setup lang="ts">
  import {computed} from 'vue';
  import {splitPhrase} from '@/common/utils/phrase';

  const props = defineProps<{
    /** The translated phrase, with its parts put in by `phrasePart()`. */
    text: string;
  }>();

  const pieces = computed(() => splitPhrase(props.text));
</script>

<template>
  <template v-for="(piece, index) in pieces" :key="index">
    <slot v-if="index % 2" :name="piece"></slot>
    <template v-else>{{ piece }}</template>
  </template>
</template>
