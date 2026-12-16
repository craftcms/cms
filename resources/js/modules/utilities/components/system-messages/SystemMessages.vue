<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {ref} from 'vue';
  import SummaryCard from '@/common/components/SummaryCard.vue';
  import type {BaseOption} from '@/common/types';
  import type {SystemMessageData} from '@/modules/utilities/types/utilities';
  import {openSystemMessageEditor} from './open-editor';

  const props = defineProps<{
    messages: Array<Omit<SystemMessageData, 'language'>>;
    locales: Array<BaseOption>;
    primaryLanguage: string;
    /** The level of each message's heading, so it fits under the headings around the list. */
    headingLevel?: number;
  }>();

  /**
   * `messages` comes from a server-built UI that doesn't reload when a message
   * is saved. Reloading it would remount this component and drop focus from
   * the editor's opener, so saved copies are applied to this local list
   * instead. Copy each message so saving never writes through to the props.
   */
  const localMessages = ref(props.messages.map((message) => ({...message})));

  type Segment = {text: string} | {variable: string};

  /**
   * Splits a message's Twig into text and the variables it outputs, so the
   * variables show as chips. Everything else, including tags such as
   * `{% if link %}`, shows as written.
   */
  function segments(template: string): Segment[] {
    const parts: Segment[] = [];
    const pattern = /\{\{-?\s*(.+?)\s*-?\}\}/gs;
    let index = 0;

    for (const match of template.matchAll(pattern)) {
      if (match.index > index) {
        parts.push({text: template.slice(index, match.index)});
      }

      parts.push({variable: match[1] ?? ''});

      index = match.index + match[0].length;
    }

    if (index < template.length) {
      parts.push({text: template.slice(index)});
    }

    return parts;
  }

  const name = (message: {heading: string}) =>
    message.heading.replace(/:$/, '');

  function openEditor(
    message: Omit<SystemMessageData, 'language'>,
    event: MouseEvent
  ) {
    openSystemMessageEditor(message, props.locales, props.primaryLanguage, {
      opener: event.currentTarget as HTMLElement,
      onSaved: ({data}) => {
        // The list shows the primary language's copy.
        if (data?.language !== props.primaryLanguage) {
          return;
        }

        const saved = localMessages.value.find((m) => m.key === message.key);

        if (saved) {
          saved.subject = String(data.subject);
          saved.body = String(data.body);
        }
      },
    });
  }
</script>

<template>
  <div class="grid gap-lg">
    <SummaryCard
      v-for="message in localMessages"
      :key="message.key"
      :heading-level="headingLevel"
    >
      <template #title>{{ name(message) }}</template>
      <template #subtitle>
        {{ t('Subject') }}:
        <template v-for="(part, i) in segments(message.subject)" :key="i">
          <code v-if="'variable' in part" class="system-message-variable">{{
            part.variable
          }}</code>
          <template v-else>{{ part.text }}</template>
        </template>
      </template>
      <template #actions>
        <craft-button
          type="button"
          variant="plain"
          icon
          size="small"
          @click="openEditor(message, $event)"
        >
          <craft-icon
            name="pencil"
            :label="t('Edit “{name}”', {name: name(message)})"
          ></craft-icon>
        </craft-button>
      </template>

      <p class="system-message-body m-0">
        <template v-for="(part, i) in segments(message.body)" :key="i">
          <code v-if="'variable' in part" class="system-message-variable">{{
            part.variable
          }}</code>
          <template v-else>{{ part.text }}</template>
        </template>
      </p>
    </SummaryCard>
  </div>
</template>

<style scoped>
  .system-message-body {
    margin: 0;
    white-space: pre-line;
    overflow-wrap: anywhere;
  }

  .system-message-variable {
    padding-block: 0;
    padding-inline: 0.25em;
    border-radius: var(--c-radius-sm);
    background-color: var(--c-color-blue-fill-quiet);
    color: var(--c-color-blue-on-quiet);
    font-size: 0.9em;
    white-space: nowrap;
  }
</style>
