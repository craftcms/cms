<script setup lang="ts">
  import {t} from '@craftcms/ui/utilities/translate';
  import {computed, ref, watch} from 'vue';
  import {useApiClient, useFetch} from '@/common/composables/useFetch';
  import Update from '@/modules/updater/components/Update.vue';
  import {router} from '@inertiajs/vue3';
  import UpdaterController from '@actions/Updates/UpdaterController';
  import UpdatesController from '@actions/Updates/UpdatesController';
  import type {UiValues} from '@/modules/ui/types';
  import type {SecurityAdvisory} from '@/common/types';

  interface Release extends UiValues {
    version: string;
    date: string | null;
    critical: boolean;
    notes: string | null;
    securityAdvisories?: SecurityAdvisory[];
  }

  interface UpdateInfo extends UiValues {
    status: string;
    statusText?: string;
    renewalPrice: string | null;
    renewalCurrency: string | null;
    renewalUrl: string | null;
    releases: Release[];
    phpConstraint: string | null;
    packageName: string;
    abandoned: boolean;
    replacementName: string | null;
    replacementHandle: string | null;
    replacementUrl: string | null;
    handle: string;
    name: string;
    latestVersion: string | null;
    ctaText?: string;
    ctaUrl?: string | false;
    altCtaText?: string;
    altCtaUrl?: string;
  }

  interface UpdatesCollection extends UiValues {
    cms: UpdateInfo;
    plugins: UpdateInfo[];
  }

  interface UpdatesResponse extends UiValues {
    total: number;
    critical: boolean;
    allowUpdates: boolean;
    allowPurchases: boolean;
    updates: UpdatesCollection;
  }

  // State & API

  const {data: updatesData, isSuccess: apiSuccess} =
    useApiClient<UpdatesResponse>('updates', {
      params: {
        forceRefresh: true,
        includeDetails: true,
        includeSecurityAdvisories: 1,
      },
    });

  const {execute, data, isError, isSuccess} = useFetch<UpdatesResponse>(
    UpdatesController.cache().url,
    {
      method: 'post',
      immediate: false,
    }
  );

  watch(apiSuccess, () => {
    if (apiSuccess.value && updatesData.value) {
      execute({updates: updatesData.value, includeDetails: true});
    }
  });

  // Computed Properties

  const allowUpdates = computed(() => data.value?.allowUpdates ?? false);

  const cmsUpdate = computed(() => {
    const cms = data.value?.updates?.cms;
    if (!cms) {
      return null;
    }
    if (cms.releases.length === 0 && !cms.abandoned) {
      return null;
    }
    return cms;
  });

  const pluginUpdates = computed(() => {
    const plugins = data.value?.updates?.plugins ?? [];
    return plugins.filter(
      (p: UpdateInfo) => p.releases.length > 0 || p.abandoned
    );
  });

  const showUpdates = computed(() => {
    return cmsUpdate.value !== null || pluginUpdates.value.length > 0;
  });

  const availableUpdatesCount = computed(() => {
    let count = 0;
    if (cmsUpdate.value && isAvailable(cmsUpdate.value)) {
      count++;
    }
    pluginUpdates.value.forEach((p: UpdateInfo) => {
      if (isAvailable(p)) {
        count++;
      }
    });
    return count;
  });

  const installableUpdates = computed(() => {
    const updates: UpdateInfo[] = [];
    if (cmsUpdate.value && isInstallable(cmsUpdate.value)) {
      updates.push(cmsUpdate.value);
    }
    pluginUpdates.value.forEach((p: UpdateInfo) => {
      if (isInstallable(p)) {
        updates.push(p);
      }
    });
    return updates;
  });

  const headingText = computed(() => {
    return t(
      '{num, plural, =1{# Available Update} other{# Available Updates}}',
      {
        num: availableUpdatesCount.value,
      }
    );
  });

  // Helper Functions

  function isInstallable(update: UpdateInfo): boolean {
    if (update.status === 'phpIssue' || update.status === 'expired') {
      return false;
    }
    if (!update.releases.length) {
      return false;
    }
    if (update.latestVersion === null) {
      return false;
    }
    return true;
  }

  function isAvailable(update: UpdateInfo): boolean {
    if (update.status === 'phpIssue') {
      return false;
    }
    if (!update.releases.length) {
      return false;
    }
    if (update.latestVersion === null) {
      return false;
    }
    return true;
  }

  // Update All Functionality

  const isUpdatingAll = ref(false);

  function startUpdateAll() {
    if (installableUpdates.value.length === 0) {
      return;
    }

    isUpdatingAll.value = true;

    // Build the install and packageNames objects
    const install: Record<string, string> = {};
    const packageNames: Record<string, string> = {};

    installableUpdates.value.forEach((update) => {
      install[update.handle] = `^${update.latestVersion}`;
      packageNames[update.handle] = update.packageName;
    });

    router.post(
      UpdaterController.index(),
      {
        return: 'utilities/updates',
        install,
        packageNames,
      },
      {
        onFinish: () => {
          isUpdatingAll.value = false;
        },
      }
    );
  }
</script>

<template>
  <!-- Error State -->
  <craft-empty
    v-if="isError"
    icon="triangle-exclamation"
    :label="t('Unable to fetch updates at this time.')"
  ></craft-empty>

  <!-- Success State -->
  <template v-else-if="isSuccess">
    <!-- No Updates Available -->
    <craft-empty
      v-if="!showUpdates"
      icon="circle-check"
      :label="t('You’re all up to date!')"
    ></craft-empty>

    <!-- Updates Available -->
    <div v-else class="updates-utility">
      <!-- Header with Update All button -->
      <div
        v-if="allowUpdates && installableUpdates.length > 1"
        class="updates-header"
      >
        <h1 class="text-2xl font-semibold">{{ headingText }}</h1>
        <craft-button
          type="button"
          variant="accent"
          .loading="isUpdatingAll"
          @click="startUpdateAll"
        >
          {{ t('Update all') }}
        </craft-button>
      </div>

      <!-- Updates Grid -->
      <div class="updates-grid">
        <!-- CMS Update -->
        <Update
          v-if="cmsUpdate"
          v-bind="cmsUpdate"
          :allow-updates="allowUpdates"
          :allow-purchases="data?.allowPurchases ?? false"
        />

        <!-- Plugin Updates -->
        <Update
          v-for="plugin in pluginUpdates"
          :key="plugin.handle"
          v-bind="plugin"
          :allow-updates="allowUpdates"
          :allow-purchases="data?.allowPurchases ?? false"
        />
      </div>
    </div>
  </template>

  <!-- Loading State -->
  <craft-empty v-else :label="t('Checking for updates…')">
    <craft-spinner
      slot="graphic"
      style="--size: 3rem"
      .visible="true"
    ></craft-spinner>
  </craft-empty>
</template>

<style scoped lang="scss">
  .updates-utility {
    padding: var(--c-spacing-lg);
  }

  .updates-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-block-end: var(--c-spacing-xl);
  }

  .updates-grid {
    display: grid;
    gap: var(--c-spacing-xl);
  }

  /**
  Compat styles because markup comes from Craftnet/the API and we don't want
  to change the markup right now
  */
  :deep(blockquote) {
    margin: 0;
    padding-block: 0.5em;
    padding-inline: 1em;
    border-radius: var(--c-radius-md);
    border: 1px solid var(--c-color-neutral-border-quiet);
    background-color: var(--c-color-neutral-fill-quiet);
    color: var(--c-color-neutral-on-quiet);
  }

  :deep(blockquote.warning) {
    border: 1px solid var(--c-color-warning-border-quiet);
    background-color: var(--c-color-warning-fill-quiet);
    color: var(--c-color-warning-on-quiet);
  }

  :deep(blockquote.note) {
    border: 1px solid var(--c-color-info-border-quiet);
    background-color: var(--c-color-info-fill-quiet);
    color: var(--c-color-info-on-quiet);
  }

  :deep(blockquote.note.ineligible) {
    border: 1px solid var(--c-color-warning-border-quiet);
    background-color: var(--c-color-warning-fill-quiet);
    color: var(--c-color-warning-on-quiet);
  }
</style>
