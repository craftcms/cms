<script setup lang="ts">
  /**
   * Craft CMS Canary's updates, as a row of the “About Craft CMS” view, in
   * place of Craft's own updates: whether it's up to date, with a button to
   * ask Packagist again, a newer release that check found, with a button to
   * install it, the version being installed, the version installed since the
   * page loaded, with a button to reload, or the version that failed and why.
   *
   * @internal
   */
  import {useIntervalFn, useNow} from '@vueuse/core';
  import {formattingLocale, t} from '@craftcms/ui';
  import {
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    useId,
    useTemplateRef,
  } from 'vue';
  import {
    canaryUpdate,
    changesUrl,
    findUpdate,
    installUpdate,
  } from '@/modules/canary/auto-update';
  import AboutCraftRow from './AboutCraftRow.vue';

  const current = computed(() => canaryUpdate.current);
  const checking = ref(false);
  /** Whether this tab's last check couldn't reach the server. */
  const requestFailed = ref(false);
  /**
   * The newer build the last check found, from this row or any other, unless
   * one's installing or installed since.
   */
  const available = computed(() =>
    current.value.status === 'idle' || current.value.status === 'failed'
      ? canaryUpdate.available
      : null
  );

  /** What changed in the build that's available, or that was just installed. */
  const changes = computed(() => {
    const version =
      current.value.status === 'updated'
        ? current.value.version
        : available.value;

    return version ? changesUrl(version) : null;
  });

  /**
   * While nothing's installing, whether Craft knows it's up to date: neither
   * Packagist nor the server failed to answer the last check, and Packagist
   * has answered one.
   */
  const idleState = computed<'upToDate' | 'unavailable' | 'unchecked'>(() => {
    if (requestFailed.value || canaryUpdate.checkFailed) {
      return 'unavailable';
    }

    return canaryUpdate.checkedAt ? 'upToDate' : 'unchecked';
  });
  /** Told to screen readers as a check starts and ends, then cleared. */
  const announcement = ref('');
  let clearTimer: ReturnType<typeof setTimeout> | undefined;
  const checkButton = useTemplateRef<HTMLElement>('checkButton');
  const checkButtonId = `canary-update-check-${useId()}`;
  const updateButton = useTemplateRef<HTMLElement>('updateButton');
  const titleEl = useTemplateRef<HTMLElement>('titleEl');

  onBeforeUnmount(() => clearTimeout(clearTimer));

  function announce(message: string) {
    clearTimeout(clearTimer);
    announcement.value = message;
    clearTimer = setTimeout(() => (announcement.value = ''), 5000);
  }

  function isFocused(element: HTMLElement | null): boolean {
    return !!element && element.contains(document.activeElement);
  }

  /** Asks Packagist for a newer release, without installing it. */
  async function check() {
    if (checking.value) return;

    checking.value = true;
    announce(t('Checking for updates…'));
    // Read now, as the button can go as soon as the check shares what it found
    const hadFocus = isFocused(checkButton.value);

    try {
      const {answered} = await findUpdate({refresh: true});
      requestFailed.value = !answered && !canaryUpdate.checkFailed;
      announce(title.value);
      await nextTick();

      // With a build to install, the button's gone, so its focus goes to the
      // one that installs it, unless someone moved it elsewhere meanwhile.
      const focusLost =
        !document.activeElement ||
        document.activeElement === document.body ||
        isFocused(checkButton.value);
      if (available.value && hadFocus && focusLost) {
        updateButton.value?.focus();
      }
    } finally {
      checking.value = false;
    }
  }

  /**
   * Installs the release the check found. Its button goes while it installs,
   * so its focus goes to the row's line, which says so.
   */
  async function update() {
    if (!available.value) return;

    const hadFocus = isFocused(updateButton.value);
    const installing = installUpdate(available.value);
    await nextTick();

    if (hadFocus) {
      titleEl.value?.focus();
    }

    await installing;
  }

  const title = computed(() => {
    switch (current.value.status) {
      case 'updating':
        return t('Updating to {version}…', {version: current.value.version});
      case 'updated':
        return t('Updated to {version}', {version: current.value.version});
      case 'failed':
        if (available.value) {
          return t('{version} is available', {version: available.value});
        }

        return t('Couldn’t update to {version}', {
          version: current.value.version,
        });
      default:
        if (available.value) {
          return t('{version} is available', {version: available.value});
        }

        switch (idleState.value) {
          case 'upToDate':
            return t('Up to date');
          case 'unavailable':
            return t('Unable to fetch updates at this time.');
          default:
            return t('Not checked yet');
        }
    }
  });

  // Kept current, so “Checked 5 minutes ago” doesn't go stale on screen
  const now = useNow({
    scheduler: (callback) => useIntervalFn(callback, 60_000),
  });

  /** When Packagist last answered, such as “5 minutes ago”. */
  const checkedAgo = computed(() => {
    if (!canaryUpdate.checkedAt) {
      return null;
    }

    const seconds = Math.round(
      canaryUpdate.checkedAt - now.value.getTime() / 1000
    );
    const format = new Intl.RelativeTimeFormat(formattingLocale(), {
      numeric: 'auto',
    });
    const units: Array<[Intl.RelativeTimeFormatUnit, number]> = [
      ['day', 86_400],
      ['hour', 3_600],
      ['minute', 60],
    ];

    for (const [unit, size] of units) {
      if (Math.abs(seconds) >= size) {
        return format.format(Math.round(seconds / size), unit);
      }
    }

    return format.format(0, 'second');
  });

  function reload() {
    window.location.reload();
  }
</script>

<template>
  <div class="sr-only" role="status">{{ announcement }}</div>
  <AboutCraftRow
    :tone="current.status === 'updated' || available ? 'accent' : undefined"
    class="canary-update-row"
    :data-status="current.status"
  >
    <template #icon>
      <craft-spinner v-if="current.status === 'updating'"></craft-spinner>
      <craft-icon
        v-else-if="current.status === 'updated' || available"
        name="circle-arrow-up"
      ></craft-icon>
      <craft-icon
        v-else-if="current.status === 'failed'"
        class="canary-update-row__failed"
        name="triangle-exclamation"
      ></craft-icon>
      <craft-icon
        v-else-if="idleState === 'unavailable'"
        name="triangle-exclamation"
      ></craft-icon>
      <craft-icon
        v-else-if="idleState === 'unchecked'"
        name="circle-question"
      ></craft-icon>
      <craft-icon v-else name="circle-check"></craft-icon>
    </template>
    <span ref="titleEl" class="about-craft-row__title" tabindex="-1">{{
      title
    }}</span>
    <span v-if="current.status === 'updating'" class="about-craft-row__detail">
      {{ t('Pages may not load until it’s done.') }}
    </span>
    <span v-else-if="changes" class="about-craft-row__detail">
      <a
        :href="changes"
        target="_blank"
        rel="noopener"
        class="canary-update-row__changes"
      >
        {{ t('Compare changes') }}
        <craft-icon name="arrow-up-right-from-square"></craft-icon>
        <span class="sr-only">{{ t('Opens in a new window') }}</span>
      </a>
    </span>
    <!-- With a release to install, that's what matters -->
    <template v-else-if="available"></template>
    <span
      v-else-if="current.status === 'failed'"
      class="about-craft-row__detail canary-update-row__error"
      >{{ current.error }}</span
    >
    <!-- Only says when it last checked if that check says it's up to date.
         Otherwise it's kept a line tall. -->
    <span
      v-else-if="current.status === 'idle'"
      class="about-craft-row__detail"
      >{{
        idleState === 'upToDate' && checkedAgo
          ? t('Checked {time}', {time: checkedAgo})
          : '\u00a0'
      }}</span
    >
    <template v-if="current.status !== 'updating'" #action>
      <craft-button
        v-if="current.status === 'updated'"
        variant="primary"
        size="small"
        class="canary-update-row__reload"
        @click="reload"
        >{{ t('Reload') }}</craft-button
      >
      <craft-button
        v-else-if="available"
        ref="updateButton"
        type="button"
        variant="primary"
        size="small"
        class="canary-update-row__update"
        @click="update"
        >{{ t('Update') }}</craft-button
      >
      <!-- Spins in place while it checks, keeping its size and focus -->
      <craft-button
        v-else
        :id="checkButtonId"
        ref="checkButton"
        type="button"
        icon="arrows-rotate"
        variant="plain"
        flush
        class="canary-update-row__check"
        .loading="checking"
        @click="check()"
      ></craft-button>
      <!-- Names the button, and shows sighted people what it does -->
      <craft-tooltip
        v-if="!available && current.status !== 'updated'"
        :for="checkButtonId"
        invoker-relation="label"
        >{{ t('Check for updates') }}</craft-tooltip
      >
    </template>
  </AboutCraftRow>
</template>

<style scoped>
  .canary-update-row__failed {
    color: var(--c-color-red-fill-loud);
  }

  .canary-update-row__error {
    overflow-wrap: anywhere;
  }

  .canary-update-row__changes {
    display: inline-flex;
    gap: var(--c-spacing-xs);
    align-items: center;
    color: inherit;
    text-decoration: underline;
  }
</style>
