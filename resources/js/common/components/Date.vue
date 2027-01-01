<script setup lang="ts">
  import {formatDate, formattingLang} from '@craftcms/ui';
  import {computed} from 'vue';

  const props = defineProps<{
    value: string | Date;
    options?: Intl.DateTimeFormatOptions;
  }>();

  const formattedValue = computed(() => formatDate(props.value, props.options));
</script>

<template>
  <span :lang="formattingLang(formattedValue)">{{ formattedValue }}</span>
</template>
