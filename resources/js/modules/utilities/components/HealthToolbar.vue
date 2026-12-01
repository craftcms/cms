<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {Form} from '@inertiajs/vue3';

  defineProps<{
    action: string;
  }>();
</script>

<template>
  <div>
    <Form v-slot="{processing}" :action="action" method="post">
      <craft-button .loading="processing" type="submit">
        {{ t('Run checks') }}
      </craft-button>
    </Form>
  </div>
</template>
