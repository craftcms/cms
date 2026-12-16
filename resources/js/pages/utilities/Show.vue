<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {initLegacyUi} from '@/common/craft/legacy-ui';
  import DynamicHtmlRenderer from '@/common/components/DynamicHtmlRenderer.vue';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import UiPage from '@/pages/Ui.vue';
  import type {UiPayload} from '@/modules/ui/types';
  import type {UrlMethodPair} from '@inertiajs/core';
  import {nextTick, useTemplateRef, watch} from 'vue';

  // No nav of its own: the utilities hang off the Utilities item in the main
  // navigation, so a utility is a plain page with no sidebar beside it.
  const props = defineProps<{
    id: string;
    title: string;
    /** Takes the place of `contentHtml` when the utility describes its content as UI nodes. */
    ui?: UiPayload | null;
    /** Where `ui` is submitted, from the footer, when the utility is a form. */
    submit?: UrlMethodPair | null;
    submitButtonLabel?: string | null;
    resetOnSuccess?: boolean;
    contentHtml?: string;
    toolbarHtml?: string;
    footerHtml?: string;
    contentMaxWidth?: boolean | string;
    viewData?: unknown;
  }>();

  // Only set when the utility opts in, so a utility's own component can still
  // constrain the content through `useAppLayout()`.
  useAppLayout(() => ({
    title: props.title,
    ...(props.contentMaxWidth ? {contentMaxWidth: props.contentMaxWidth} : {}),
  }));

  const content = useTemplateRef<HTMLElement>('content');
  const footer = useTemplateRef<HTMLElement>('footer');

  /**
   * Starts the legacy UI (form-submit links, menus, …) in a utility's
   * server-rendered markup, which is inert without it. Utility content renders
   * through `DynamicHtmlRenderer`, not `HtmlFragmentRenderer`, so it needs
   * doing here, after `nextTick` so the compiled markup is in the document.
   */
  function bootLegacyUi(element: HTMLElement | null): void {
    if (element) {
      initLegacyUi(element);
    }
  }

  watch(
    () => [props.contentHtml, props.footerHtml],
    async () => {
      await nextTick();
      bootLegacyUi(content.value);
      bootLegacyUi(footer.value);
    },
    {immediate: true}
  );
</script>

<template>
  <LayoutSlot name="content-actions">
    <DynamicHtmlRenderer
      v-if="toolbarHtml"
      :html="toolbarHtml"
    ></DynamicHtmlRenderer>
  </LayoutSlot>
  <!-- A utility runs an action rather than saving, so it has no save shortcut
       or "Save and continue editing". -->
  <UiPage
    v-if="ui"
    :ui="ui"
    :submit="submit ?? undefined"
    :submit-button-label="submitButtonLabel ?? undefined"
    :save-shortcut="false"
    :reset-on-success="resetOnSuccess"
    :default-form-actions="[]"
    :error-summary-title="t('Couldn’t run {utility}.', {utility: title})"
    :content-max-width="contentMaxWidth"
  />
  <CpContainer v-else class="py-lg">
    <div ref="content">
      <DynamicHtmlRenderer v-if="contentHtml" :html="contentHtml" />
    </div>
  </CpContainer>
  <div ref="footer">
    <DynamicHtmlRenderer v-if="footerHtml" :html="footerHtml" />
  </div>
</template>
