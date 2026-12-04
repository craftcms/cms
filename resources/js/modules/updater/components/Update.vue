<script setup lang="ts">
  import {t} from '@craftcms/ui/utilities/translate';
  import Release from '@/modules/updater/components/Release.vue';
  import {computed, ref} from 'vue';
  import {useTimeoutFn} from '@vueuse/core';
  import CpButtonLink from '@/common/components/CpButtonLink.vue';
  import UpdaterController from '@actions/Updates/UpdaterController';
  import {Form} from '@inertiajs/vue3';
  import type {SecurityAdvisory} from '@/common/types';

  interface ReleaseInfo {
    version: string;
    date: string | null;
    critical: boolean;
    notes: string | null;
    securityAdvisories?: SecurityAdvisory[];
  }

  const props = withDefaults(
    defineProps<{
      name?: string;
      handle?: string;
      packageName?: string;
      releases?: ReleaseInfo[];
      status?: string;
      statusText?: string;
      abandoned?: boolean;
      latestVersion?: string | null;
      ctaText?: string;
      ctaUrl?: string | false;
      altCtaText?: string;
      altCtaUrl?: string;
      allowUpdates?: boolean;
      allowPurchases?: boolean;
    }>(),
    {
      releases: () => [],
      status: 'eligible',
      abandoned: false,
      allowUpdates: true,
      allowPurchases: false,
    }
  );

  // Computed: should we show the update button?
  const showUpdateCta = computed(() => {
    return (
      (props.ctaUrl ? props.allowPurchases : props.allowUpdates) &&
      props.latestVersion &&
      props.ctaUrl !== undefined
    );
  });

  // Computed: CTA button text
  const ctaButtonText = computed(() => {
    return props.ctaText || t('Update');
  });

  // Copy handle to clipboard
  const initialHandleLabel = t('Copy plugin handle');
  const copyHandleLabel = ref(initialHandleLabel);
  const {start: resetHandleLabelLater} = useTimeoutFn(
    () => {
      copyHandleLabel.value = initialHandleLabel;
    },
    1500,
    {immediate: false}
  );

  async function copyHandle() {
    try {
      await navigator.clipboard.writeText(props.handle ?? '');
      copyHandleLabel.value = t('Copied!');
      resetHandleLabelLater();
    } catch (error: unknown) {
      console.error(error);
      copyHandleLabel.value = t('Failed to copy');
    }
  }

  // Copy package name to clipboard
  const initialPackageLabel = t('Copy package name');
  const copyPackageLabel = ref(initialPackageLabel);
  const {start: resetPackageLabelLater} = useTimeoutFn(
    () => {
      copyPackageLabel.value = initialPackageLabel;
    },
    1500,
    {immediate: false}
  );

  async function copyPackage() {
    try {
      await navigator.clipboard.writeText(props.packageName ?? '');
      copyPackageLabel.value = t('Copied!');
      resetPackageLabelLater();
    } catch (error: unknown) {
      console.error(error);
      copyPackageLabel.value = t('Failed to copy');
    }
  }
</script>

<template>
  <div class="update">
    <div class="update-header">
      <h2 class="cp-h2">{{ name }}</h2>

      <div class="update-actions">
        <!-- Primary CTA -->
        <template v-if="showUpdateCta">
          <!-- External URL CTA -->
          <CpButtonLink
            v-if="ctaUrl"
            :href="ctaUrl"
            target="_blank"
            variant="primary"
          >
            {{ ctaButtonText }}
          </CpButtonLink>
          <!-- Update button -->
          <Form
            v-else
            :action="UpdaterController.index()"
            method="post"
            v-slot="{processing}"
          >
            <input type="hidden" name="return" value="utilities/updates" />
            <input
              type="hidden"
              :name="`install[${handle}]`"
              :value="`^${latestVersion}`"
            />
            <input
              type="hidden"
              :name="`packageNames[${handle}]`"
              :value="packageName"
            />
            <craft-button type="submit" variant="accent" .loading="processing">
              {{ ctaButtonText }}
            </craft-button>
          </Form>
        </template>

        <!-- Alternative CTA -->
        <template v-if="allowUpdates && altCtaText">
          <!-- External URL Alt CTA -->
          <CpButtonLink v-if="altCtaUrl" :href="altCtaUrl">
            {{ altCtaText }}
          </CpButtonLink>
        </template>

        <!-- Action Menu -->
        <craft-action-menu>
          <craft-button type="button" slot="invoker" icon>
            <craft-icon name="ellipsis" :label="t('Actions')"></craft-icon>
          </craft-button>

          <div slot="content">
            <craft-action-item
              icon="custom-icons/clone-dashed"
              @click="copyHandle"
            >
              {{ copyHandleLabel }}
            </craft-action-item>
            <craft-action-item
              icon="custom-icons/clone-dashed"
              @click="copyPackage"
            >
              {{ copyPackageLabel }}
            </craft-action-item>
          </div>
        </craft-action-menu>
      </div>
    </div>

    <!-- Abandoned Notice -->
    <blockquote v-if="abandoned" class="note">
      <p v-html="statusText"></p>
    </blockquote>

    <!-- Ineligible Notice (expired license, PHP issues, etc.) -->
    <blockquote v-else-if="status !== 'eligible'" class="note ineligible">
      <p v-html="statusText"></p>
    </blockquote>

    <!-- Releases -->
    <div class="releases">
      <Release
        v-for="release in releases"
        :key="release.version"
        v-bind="release"
      />
    </div>
  </div>
</template>

<style scoped lang="scss">
  .update {
  }

  .update-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-block-end: var(--c-spacing-md);
    border-block-end: 1px solid var(--c-color-neutral-border-quiet);
    margin-block-end: var(--c-spacing-lg);
  }

  .update-actions {
    display: flex;
    gap: var(--c-spacing-md);
    align-items: center;
  }

  .note {
    background: var(--c-color-warning-fill-quiet);
    border-inline-start: 3px solid var(--c-color-warning-border-quiet);
    padding: var(--c-spacing-md);
    margin-block-end: var(--c-spacing-md);
    border-radius: var(--c-radius-sm);

    &.ineligible {
      background: var(--c-color-neutral-fill-quiet);
      border-inline-start-color: var(--c-color-neutral-border-quiet);
    }

    p {
      margin: 0;
    }
  }

  .releases {
    display: grid;
    gap: var(--c-spacing-sm);
  }
</style>
