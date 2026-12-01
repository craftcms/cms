<script lang="ts">
  /** Handle of the check rerun after one of its actions succeeded, retained until the page renders its updated result. */
  let rerunHandle: string | null = null;
</script>

<script setup lang="ts">
  /**
   * The Health utility's list of checks, grouped by status with problems
   * first. Each row shows the check's latest result, the notification it sends
   * when it fails, and when it last ran.
   */
  import {
    formatDate,
    t,
    type ActionFeedback,
    type BaseAction,
  } from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import {computed, onMounted, useTemplateRef, watch} from 'vue';
  import {announce} from '@/common/announcer';
  import ActionList from '@/common/components/ActionList.vue';
  import MarkdownHtml from '@/common/components/MarkdownHtml.vue';
  import {useSlideoutOpener} from '@/common/slideouts';
  import type {ActionItem} from '@/common/types';

  type Status = 'failed' | 'unknown' | 'pending' | 'passed';

  interface HealthCheck {
    handle: string;
    label: string;
    status: Status;
    statusLabel: string;
    /** The result, or the check’s description, as HTML from Markdown. */
    messageHtml: string;
    dateChecked: string | null;
    actions: CraftCms.Cms.Cp.Data.ActionItem[];
    notification: {
      label: string;
      enabled: boolean;
      /** Only set for users who can edit notifications. */
      editUrl: string | null;
    } | null;
  }

  const props = defineProps<{
    checks: HealthCheck[];
    /** Runs the checks, or only the one posted as `check`. */
    runAction: string;
  }>();

  const statusIcons: Record<Status, string> = {
    failed: 'circle-xmark',
    unknown: 'circle-exclamation',
    pending: 'clock',
    passed: 'circle-check',
  };

  const statusFills: Record<Status, string> = {
    failed: 'red',
    unknown: 'amber',
    pending: 'gray',
    passed: 'green',
  };

  const groups = computed(() =>
    [
      {
        key: 'attention',
        heading: t('Needs attention'),
        statuses: ['failed', 'unknown'],
      },
      {key: 'pending', heading: t('Not checked yet'), statuses: ['pending']},
      {key: 'passed', heading: t('Passed'), statuses: ['passed']},
    ]
      .map((group) => ({
        ...group,
        checks: props.checks
          .filter((check) => group.statuses.includes(check.status))
          // Failures before checks that couldn't run
          .sort(
            (a, b) =>
              group.statuses.indexOf(a.status) -
              group.statuses.indexOf(b.status)
          ),
      }))
      .filter((group) => group.checks.length)
  );

  function notificationLabel(
    notification: NonNullable<HealthCheck['notification']>
  ): string {
    return notification.enabled
      ? notification.label
      : t('{notification} (off)', {notification: notification.label});
  }

  /** Maps a check's actions for `ActionList`, as the command palette maps an item's. */
  function actionItems(check: HealthCheck): ActionItem[] {
    return check.actions.map(
      (action): ActionItem =>
        action.href
          ? {
              type: 'link',
              href: action.href,
              label: action.label ?? '',
              icon: action.icon ?? undefined,
              external: action.external,
              attrs: action.linkAttributes as Record<string, string>,
              disabled: action.disabled,
            }
          : {
              label: action.label ?? '',
              icon: action.icon ?? undefined,
              action: (action.action as BaseAction | null) ?? undefined,
              feedback: (action.feedback as ActionFeedback | null) ?? undefined,
              variant: action.variant ?? undefined,
              disabled: action.disabled,
            }
    );
  }

  /** Runs a check again once one of its actions works, so its row shows whether that fixed it. */
  function onActionStateChange(check: HealthCheck, event: Event): void {
    if ((event as CustomEvent<{state: string}>).detail.state !== 'success') {
      return;
    }

    rerunHandle = check.handle;
    router.post(
      props.runAction,
      {check: check.handle},
      {
        preserveScroll: true,
        onError: () => {
          rerunHandle = null;
        },
      }
    );
  }

  /**
   * Focuses a rerun check's name and announces its new status, since the action's button is gone once the check
   * passes and the check can move to another group.
   */
  function settleRerun(): void {
    const check = props.checks.find(({handle}) => handle === rerunHandle);

    if (!check) {
      return;
    }

    rerunHandle = null;
    // Inertia is still swapping the page in when this mounts, and the old page's copy of this list can still be in
    // the document, so this waits a frame and looks within this copy
    requestAnimationFrame(() => {
      root.value
        ?.querySelector<HTMLElement>(`#${CSS.escape(headingId(check))}`)
        ?.focus();
      announce(
        t('{check}: {status}', {check: check.label, status: check.statusLabel})
      );
    });
  }

  const root = useTemplateRef<HTMLElement>('root');

  // The page's HTML changes with the results, which mounts this component again
  onMounted(settleRerun);
  watch(() => props.checks, settleRerun, {flush: 'post'});

  function headingId(check: HealthCheck): string {
    // Handles have no spaces, so they can be part of an ID as they are, which keeps IDs unique
    return `health-check-${check.handle}`;
  }

  const {open} = useSlideoutOpener();

  function editNotification(url: string, event: MouseEvent): void {
    // A modified click still follows the link, to open the screen in a tab.
    if (
      event.altKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey ||
      event.button !== 0
    ) {
      return;
    }

    event.preventDefault();
    void open(url, {
      opener: event.currentTarget as HTMLElement,
      onSaved: () => router.reload(),
    });
  }
</script>

<template>
  <div ref="root" class="grid gap-xl">
    <p v-if="!checks.length" class="m-0 text-quiet">
      {{ t('No health checks are registered.') }}
    </p>
    <section
      v-for="group in groups"
      :key="group.key"
      :aria-labelledby="`health-${group.key}`"
      class="grid gap-sm"
    >
      <h2 :id="`health-${group.key}`" class="cp-h4 m-0">
        {{ group.heading }} ({{ group.checks.length }})
      </h2>
      <craft-card>
        <ul class="m-0 grid list-none gap-lg p-0" role="list">
          <li v-for="check in group.checks" :key="check.handle">
            <craft-media-item>
              <craft-icon
                slot="thumbnail"
                class="health-check__icon"
                appearance="badge"
                :name="statusIcons[check.status]"
                :label="check.statusLabel"
                :data-color="statusFills[check.status]"
              ></craft-icon>
              <span slot="heading" :id="headingId(check)" tabindex="-1">{{
                check.label
              }}</span>
              <div class="grid gap-sm">
                <MarkdownHtml :html="check.messageHtml" />
                <div
                  v-if="check.notification || check.dateChecked"
                  class="flex flex-wrap gap-x-lg gap-y-xs"
                >
                  <span v-if="check.notification">
                    {{ t('Notifies:') }}
                    <a
                      v-if="check.notification.editUrl"
                      :href="check.notification.editUrl"
                      @click="
                        editNotification(check.notification.editUrl, $event)
                      "
                      >{{ notificationLabel(check.notification) }}</a
                    >
                    <template v-else>{{
                      notificationLabel(check.notification)
                    }}</template>
                  </span>
                  <span v-if="check.dateChecked">{{
                    t('Checked {date}', {
                      date: formatDate(check.dateChecked, {
                        dateStyle: 'medium',
                        timeStyle: 'short',
                      }),
                    })
                  }}</span>
                </div>
                <div
                  v-if="check.actions.length"
                  class="mt-xs flex flex-wrap gap-sm"
                  @craft-state-change="onActionStateChange(check, $event)"
                >
                  <ActionList :actions="actionItems(check)" />
                </div>
              </div>
            </craft-media-item>
          </li>
        </ul>
      </craft-card>
    </section>
  </div>
</template>

<style scoped>
  .health-check__icon {
    --c-icon-size: var(--c-size-icon-lg);
  }
</style>
