<script setup lang="ts">
  /**
   * Settings → Notifications. Lists each notification type like the System
   * Messages utility does: a card summarizing where it goes, with a switch and
   * an Edit button that opens the type's settings in a slideout.
   */
  import {t} from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import CpContainer from '@/common/components/CpContainer.vue';
  import SummaryCard from '@/common/components/SummaryCard.vue';
  import {useSlideoutOpener} from '@/common/slideouts';
  import type {BaseOption} from '@/common/types';
  import {openSystemMessageEditor} from '@/modules/utilities/components/system-messages/open-editor';
  import type {SystemMessageData} from '@/modules/utilities/types/utilities';

  interface NotificationSummary {
    handle: string;
    label: string;
    description: string | null;
    plugin: string | null;
    /** An environment variable's name when the status comes from one. */
    enabled: boolean | string;
    recipients: string;
    channels: Array<{label: string; icon: string}>;
    /** Only set when the user can edit it. */
    systemMessage: Omit<SystemMessageData, 'language'> | null;
    editUrl: string;
    statusUrl: string;
  }

  const props = defineProps<{
    notifications: NotificationSummary[];
    readOnly: boolean;
    systemMessageLocales: Array<BaseOption>;
    primaryLanguage: string;
  }>();

  const {open} = useSlideoutOpener();

  function edit(notification: NotificationSummary, event: MouseEvent): void {
    void open(notification.editUrl, {
      opener: event.currentTarget as HTMLElement,
      onSaved: () => router.reload({only: ['notifications']}),
    });
  }

  const messageName = (message: {heading: string}) =>
    message.heading.replace(/:$/, '');

  function editSystemMessage(
    message: Omit<SystemMessageData, 'language'>,
    event: MouseEvent
  ): void {
    openSystemMessageEditor(
      message,
      props.systemMessageLocales,
      props.primaryLanguage,
      {
        opener: event.currentTarget as HTMLElement,
        // Each card holds a copy of its message, which the next edit starts from.
        onSaved: () => router.reload({only: ['notifications']}),
      }
    );
  }

  function setEnabled(notification: NotificationSummary, event: Event): void {
    const enabled = (event.currentTarget as HTMLInputElement).checked;
    notification.enabled = enabled;

    router.post(
      notification.statusUrl,
      {enabled},
      {
        only: ['notifications'],
        preserveScroll: true,
        // Put the switch back if the change didn't save.
        onError: () => router.reload({only: ['notifications']}),
      }
    );
  }
</script>

<template>
  <CpContainer>
    <p class="mb-lg text-quiet">
      {{
        t(
          'Craft and plugins send these notifications. Choose who receives each one and the channels it goes to, or disable it.'
        )
      }}
    </p>

    <div class="grid gap-lg">
      <SummaryCard
        v-for="notification in notifications"
        :key="notification.handle"
        :heading-id="`notification-${notification.handle}`"
      >
        <template #title>{{ notification.label }}</template>
        <template v-if="notification.plugin" #badge>
          <craft-badge size="small">{{ notification.plugin }}</craft-badge>
        </template>
        <template v-if="notification.description" #subtitle>
          {{ notification.description }}
        </template>

        <template #actions>
          <!-- A status from an environment variable can't change here. -->
          <span
            v-if="typeof notification.enabled === 'string'"
            class="flex items-center gap-sm"
          >
            <craft-indicator fill="success"></craft-indicator>
            <code>{{ notification.enabled }}</code>
          </span>
          <craft-switch
            v-else
            size="small"
            :labelled-by="`notification-${notification.handle}`"
            .checked="notification.enabled"
            .disabled="readOnly"
            @change="setEnabled(notification, $event)"
          ></craft-switch>
          <craft-button
            type="button"
            variant="plain"
            icon
            size="small"
            @click="edit(notification, $event)"
          >
            <craft-icon
              :name="readOnly ? 'eye' : 'pencil'"
              :label="
                readOnly
                  ? t('View “{name}”', {name: notification.label})
                  : t('Edit “{name}”', {name: notification.label})
              "
            ></craft-icon>
          </craft-button>
        </template>

        <div class="@container">
          <dl class="notification-summary m-0">
            <div class="contents">
              <dt class="text-quiet">{{ t('Recipients') }}</dt>
              <dd class="m-0">{{ notification.recipients }}</dd>
            </div>
            <div class="contents">
              <dt class="text-quiet">{{ t('Channels') }}</dt>
              <dd class="m-0">
                <ul
                  v-if="notification.channels.length"
                  class="m-0 flex list-none flex-wrap gap-sm p-0"
                >
                  <li
                    v-for="channel in notification.channels"
                    :key="channel.label"
                  >
                    <craft-chip :icon="channel.icon" size="small">
                      {{ channel.label }}
                    </craft-chip>
                  </li>
                </ul>
                <span v-else class="text-quiet">{{ t('No channels') }}</span>
              </dd>
            </div>
            <div v-if="notification.systemMessage" class="contents">
              <dt class="text-quiet">{{ t('System Message') }}</dt>
              <dd class="m-0">
                <craft-chip icon="envelope" size="small">
                  {{ messageName(notification.systemMessage) }}
                  <craft-button
                    slot="suffix"
                    type="button"
                    variant="plain"
                    icon
                    size="small"
                    @click="
                      editSystemMessage(notification.systemMessage, $event)
                    "
                  >
                    <craft-icon
                      name="pencil"
                      :label="
                        t('Edit “{name}”', {
                          name: messageName(notification.systemMessage),
                        })
                      "
                    ></craft-icon>
                  </craft-button>
                </craft-chip>
              </dd>
            </div>
          </dl>
        </div>
      </SummaryCard>
    </div>
  </CpContainer>
</template>

<style scoped>
  /* Lines the labels up in one column, and stacks them in narrow cards. */
  .notification-summary {
    display: grid;
    grid-template-columns: max-content 1fr;
    align-items: center;
    gap: var(--c-spacing-sm) var(--c-spacing-lg);
  }

  @container (width < 30rem) {
    .notification-summary {
      grid-template-columns: 1fr;
      row-gap: var(--c-spacing-xs);
    }
  }
</style>
