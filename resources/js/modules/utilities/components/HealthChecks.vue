<script lang="ts">
  /** Handle of the check that was run on its own, retained until the page renders its updated result. */
  let rerunHandle: string | null = null;
</script>

<script setup lang="ts">
  /**
   * The Health utility's list of checks, grouped by status with problems
   * first. Each row shows the check's latest result, the notification it sends
   * when it fails, and when it last ran and runs next.
   */
  import {
    formatDate,
    t,
    type ActionFeedback,
    type BaseAction,
  } from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import {computed, onMounted, ref, useTemplateRef, watch} from 'vue';
  import {announce} from '@/common/announcer';
  import ActionList from '@/common/components/ActionList.vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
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
    /** When the scheduler next runs it. */
    nextCheck: string;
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
    failed: 'triangle-exclamation',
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
        color: 'danger',
        icon: 'circle-exclamation',
      },
      {
        key: 'pending',
        heading: t('Not checked yet'),
        statuses: ['pending'],
        color: 'neutral',
        icon: 'clock',
      },
      {
        key: 'passed',
        heading: t('Passed'),
        statuses: ['passed'],
        color: 'success',
        icon: 'circle-check',
      },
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
    return check.actions.map((action): ActionItem =>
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

  /** Handle of the check that's running, as only one runs at a time. */
  const running = ref<string | null>(null);

  function menuItems(check: HealthCheck): ActionItem[] {
    return [
      {
        label: t('Run check'),
        icon: 'arrows-rotate',
        disabled: running.value !== null,
        onClick: () => runCheck(check),
      },
    ];
  }

  function runCheck(check: HealthCheck): void {
    if (running.value !== null) {
      return;
    }

    const forgetRerun = () => {
      rerunHandle = null;
    };

    rerunHandle = check.handle;
    running.value = check.handle;
    router.post(
      props.runAction,
      {check: check.handle},
      {
        preserveScroll: true,
        onError: forgetRerun,
        onHttpException: forgetRerun,
        onNetworkError: forgetRerun,
        onFinish: () => {
          running.value = null;
        },
      }
    );
  }

  /** Runs a check again once one of its actions works, so its row shows whether that fixed it. */
  function onActionStateChange(check: HealthCheck, event: Event): void {
    if ((event as CustomEvent<{state: string}>).detail.state === 'success') {
      runCheck(check);
    }
  }

  /**
   * Focuses a rerun check's name and announces its new status, since the button that ran it is replaced along with
   * the page's HTML, and the check can move to another group.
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

  function formatDateTime(date: string): string {
    return formatDate(date, {dateStyle: 'medium', timeStyle: 'short'});
  }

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
  <div ref="root" class="grid gap-lg">
    <p v-if="!checks.length" class="m-0 text-quiet">
      {{ t('No health checks are registered.') }}
    </p>
    <section
      v-for="group in groups"
      :key="group.key"
      :aria-labelledby="`health-${group.key}`"
    >
      <craft-card appearance="alt" :data-color="group.color">
        <div slot="label" class="flex items-center gap-md">
          <craft-icon :name="group.icon"></craft-icon>
          <h2 :id="`health-${group.key}`" class="cp-h4">
            {{ group.heading }} ({{ group.checks.length }})
          </h2>
        </div>

        <ul class="m-0 grid list-none p-0" role="list">
          <li
            v-for="(check, idx) in group.checks"
            :key="check.handle"
            :class="{
              'pbs-(--c-card-body-padding-block)': idx !== 0,
              'pbe-(--c-card-body-padding-block) border-b border-b-neutral-border-quiet':
                idx !== group.checks.length - 1,
            }"
          >
            <craft-icon-text>
              <craft-icon
                slot="icon"
                :name="statusIcons[check.status]"
                :label="check.statusLabel"
                :data-color="statusFills[check.status]"
              ></craft-icon>

              <div class="flex items-baseline gap-sm">
                <h3
                  :id="headingId(check)"
                  class="cp-h3 min-w-0 flex-1"
                  tabindex="-1"
                >
                  {{ check.label }}
                </h3>
                <div class="flex items-center">
                  <craft-popover>
                    <craft-button
                      slot="invoker"
                      type="button"
                      icon="circle-info"
                      variant="plain"
                      size="small"
                      :aria-label="t('Details for {name}', {name: check.label})"
                    ></craft-button>
                    <div slot="content" class="flex flex-col gap-lg p-lg">
                      <div v-if="check.dateChecked">
                        <div class="text-xs font-bold">
                          {{ t('Last check:') }}
                        </div>
                        <div>{{ formatDateTime(check.dateChecked) }}</div>
                      </div>
                      <div>
                        <div class="text-xs font-bold">
                          {{ t('Next check:') }}
                        </div>
                        <div>{{ formatDateTime(check.nextCheck) }}</div>
                      </div>
                      <div v-if="check.notification">
                        <div class="text-xs font-bold">
                          {{ t('Notifies:') }}
                        </div>
                        <div>
                          <a
                            v-if="check.notification.editUrl"
                            :href="check.notification.editUrl"
                            @click="
                              editNotification(
                                check.notification.editUrl,
                                $event
                              )
                            "
                            >{{ notificationLabel(check.notification) }}</a
                          >
                          <template v-else>{{
                            notificationLabel(check.notification)
                          }}</template>
                        </div>
                      </div>
                    </div>
                  </craft-popover>
                  <ActionMenu
                    flush="inline-end block"
                    :label="t('Actions for {name}', {name: check.label})"
                    :actions="menuItems(check)"
                  />
                </div>
              </div>

              <div class="mt-sm">
                <MarkdownHtml :html="check.messageHtml" />
                <div
                  v-if="check.actions.length"
                  class="mt-md flex flex-wrap gap-sm"
                  @craft-state-change="onActionStateChange(check, $event)"
                >
                  <ActionList size="small" :actions="actionItems(check)" />
                </div>
              </div>
            </craft-icon-text>
          </li>
        </ul>
      </craft-card>
    </section>
  </div>
</template>
