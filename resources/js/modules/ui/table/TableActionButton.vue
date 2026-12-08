<script setup lang="ts">
  import {actionClient} from '@craftcms/ui';
  import {shallowRef} from 'vue';
  import {
    showError,
    showMessagesFromResponse,
  } from '@/modules/messages/messages';
  import type {TableAction} from '../table-types';

  const props = defineProps<{action: TableAction}>();
  const emit = defineEmits<{
    /** The action was performed. */
    done: [];
  }>();

  const pending = shallowRef(false);

  async function perform(): Promise<void> {
    const {url, params, confirm: message} = props.action;

    if (pending.value || (message && !window.confirm(message))) {
      return;
    }

    pending.value = true;

    try {
      const {data} = await actionClient.post(url, params ?? {});
      showMessagesFromResponse(data);
      emit('done');
    } catch (error: any) {
      showError(error?.response?.data?.message);
    } finally {
      pending.value = false;
    }
  }
</script>

<template>
  <craft-button
    type="button"
    size="small"
    v-bind="action.variant ? {variant: action.variant} : {}"
    :aria-label="
      action.context ? `${action.label} ${action.context}` : undefined
    "
    .loading="pending"
    @click="perform"
  >
    <craft-icon v-if="action.icon" :name="action.icon" slot="prefix" />
    {{ action.label }}
  </craft-button>
</template>
