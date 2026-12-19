<script setup lang="ts">
  import {formattingLang} from '@craftcms/ui';
  import {computed} from 'vue';
  import {releaseDateParts} from '@/modules/releases/types';

  const props = defineProps<{
    value: string;
  }>();

  const parts = computed(() => releaseDateParts(props.value));
</script>

<!-- The date is in the formatting locale, so it's marked with its language when
     that isn't the interface's; the zone's abbreviation is in English. -->
<template>
  <time v-if="parts" :datetime="value"
    ><span :lang="formattingLang(parts.date)">{{ parts.date }}</span
    ><template v-if="parts.zone">{{ ` ${parts.zone}` }}</template></time
  >
</template>
