<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/field/field';
  import '@craftcms/ui/components/field-group/field-group';
  import '@craftcms/ui/components/disclosure/disclosure';
  import '@craftcms/ui/components/spinner/spinner';
  import {t} from '@craftcms/ui/utilities/translate';
  import {useMounted} from '@vueuse/core';
  import {computed, inject, provide, ref, watch, type InjectionKey} from 'vue';
  import {useDelayedLoading} from '@/common/composables/useDelayedLoading';
  import UiLayoutList from './UiLayoutList.vue';
  import UiNodeList from './UiNodeList.vue';
  import type {UiLayout} from './layout';
  import {useOptionalUiRenderer} from './renderer/context';
  import {useOutlets} from './outlets';
  import type {UiChange, UiNodePayload, UiPayload} from './types';

  type GroupNodeProps = {
    label?: string | null;
    labelHtml?: string;
    labelSrOnly?: boolean;
    headingPrefix?: string;
    headingSuffix?: string;
    translatable?: boolean;
    translationDescription?: string;
    orientation?: 'ltr' | 'rtl';
    inputWidth?: 'full' | 'auto';
    status?: string;
    statusLabel?: string;
    showStatus?: boolean;
    collapsible?: boolean;
    expanded?: boolean;
    /** False keeps a collapsible group collapsed, with its expand button disabled. */
    expandable?: boolean;
    /** Text beside a collapsible group's label, shown while it's collapsed. */
    summary?: string;
    /** How many leading children render on a collapsible group's header row. */
    headerCount?: number;
    /** Renders the group as one field rather than a section — see `Nodes\Group`. */
    asField?: boolean;
    /** Renders a labelled section as a `fieldset` rather than under a heading. */
    fieldset?: boolean;
    required?: boolean;
    instructions?: string | null;
    instructionsHtml?: string;
    instructionsPosition?: 'before' | 'after';
    tip?: string;
    tipHtml?: string;
    warning?: string;
    warningHtml?: string;
    layoutUid?: string;
    width?: number;
    /** Absolute path of the reactive control whose refresh loads this group. */
    dependsOn?: string[];
    /** Hidden from view; children still resolve and still hold their values. */
    hidden?: boolean;
    /** A named outlet to render in, when one is present — see `outlets.ts`. */
    outlet?: string;
    layout?: UiLayout;
  };

  const props = defineProps<{
    node: UiNodePayload<GroupNodeProps>;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();
  /** Nested sections take the next heading level down. */
  const headingLevelKey: InjectionKey<number> = Symbol.for(
    'craft.ui.groupHeadingLevel'
  );
  const headingLevel = inject(headingLevelKey, 2);
  const isSection = Boolean(
    props.node.props.label &&
    !props.node.props.asField &&
    !props.node.props.collapsible
  );
  if (isSection) {
    provide(headingLevelKey, Math.min(headingLevel + 1, 6));
  }
  const refreshingFields = useOptionalUiRenderer()?.refreshingFields;
  const loading = computed(() => {
    if (!props.node.props.dependsOn) {
      return false;
    }

    return Boolean(
      refreshingFields?.value.has(JSON.stringify(props.node.props.dependsOn))
    );
  });
  const showLoading = useDelayedLoading(loading);
  const outlets = useOutlets();
  const outlet = outlets.outlet(() => props.node.props.outlet);
  const outletPending = outlets.pending(() => props.node.props.outlet);
  const mounted = useMounted();
  const headerCount = computed(() =>
    props.node.props.collapsible ? (props.node.props.headerCount ?? 0) : 0
  );
  const headerNodes = computed(() =>
    (props.node.children ?? []).slice(0, headerCount.value)
  );
  const bodyNodes = computed(() =>
    (props.node.children ?? []).slice(headerCount.value)
  );
  const locked = computed(
    () =>
      Boolean(props.node.props.collapsible) &&
      props.node.props.expandable === false
  );
  const customInvoker = computed(
    () =>
      Boolean(props.node.props.collapsible) &&
      (headerCount.value > 0 ||
        Boolean(props.node.props.summary) ||
        locked.value)
  );
  /** A collapsible group with only header children has nothing to expand, so it renders as a plain row. */
  const headerOnly = computed(
    () => headerCount.value > 0 && bodyNodes.value.length === 0
  );
  const container = ref<HTMLElement & {hide?: () => void}>();

  watch(locked, (isLocked) => {
    if (isLocked) {
      container.value?.hide?.();
    }
  });
  /**
   * Holds back a group bound for an outlet until the outlet is registered, or
   * known not to be coming. Waiting for mount lets controls later in the form
   * mark their outlets as pending first.
   */
  const awaitingOutlet = computed(
    () =>
      Boolean(props.node.props.outlet) &&
      !outlet.value &&
      (!mounted.value || outletPending.value)
  );
</script>

<template>
  <Teleport v-if="!awaitingOutlet" :to="outlet" :disabled="!outlet">
    <craft-field
      v-if="node.props.asField"
      fieldset
      :label-sr-only="node.props.labelSrOnly || undefined"
      .translatable="Boolean(node.props.translatable)"
      :translation-description="node.props.translationDescription"
      :orientation="node.props.orientation"
      :width="node.props.inputWidth"
      :status="node.props.showStatus === false ? undefined : node.props.status"
      :status-label="
        node.props.showStatus === false ? undefined : node.props.statusLabel
      "
      :required="node.props.required || undefined"
      :help-text="
        node.props.instructionsHtml
          ? undefined
          : (node.props.instructions ?? undefined)
      "
      :instructions-position="node.props.instructionsPosition"
      :class="{
        [`width-${node.props.width}`]: Boolean(node.props.width),
        hidden: Boolean(node.props.hidden),
        'group-container': true,
      }"
      :hidden="node.props.hidden || undefined"
      :data-ui-node="node.uid"
      :data-layout-element="node.props.layoutUid"
      :aria-busy="showLoading || undefined"
    >
      <span
        v-if="node.props.labelHtml !== undefined"
        slot="label"
        v-html="node.props.labelHtml"
      />
      <span v-else-if="node.props.label != null" slot="label">{{
        node.props.label
      }}</span>
      <span
        v-if="node.props.headingPrefix"
        slot="heading-prefix"
        v-html="node.props.headingPrefix"
      />
      <span
        v-if="node.props.headingSuffix"
        slot="heading-suffix"
        v-html="node.props.headingSuffix"
      />
      <span
        v-if="node.props.instructionsHtml"
        slot="help-text"
        v-html="node.props.instructionsHtml"
      />
      <span v-if="node.props.tipHtml" slot="tip" v-html="node.props.tipHtml" />
      <span
        v-if="node.props.warningHtml"
        slot="warning"
        v-html="node.props.warningHtml"
      />
      <!-- One field group, which the fieldset's sub-label styles expect as its direct child. -->
      <UiLayoutList
        slot="input"
        :layout="node.props.layout"
        list-layout="grid"
        :class="{
          'auto-widths': !node.props.layout,
          'group-fields-loading': showLoading,
        }"
        :nodes="node.children ?? []"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="refreshable"
        @change="emit('change', $event)"
      />
      <craft-spinner
        v-if="showLoading"
        slot="input"
        class="group-spinner"
        role="status"
      >
        {{ t('Loading') }}
      </craft-spinner>
    </craft-field>
    <component
      v-else
      :is="
        headerOnly
          ? 'div'
          : node.props.collapsible
            ? 'craft-disclosure'
            : node.props.label && node.props.fieldset
              ? 'fieldset'
              : 'div'
      "
      :label="
        node.props.collapsible && !customInvoker ? node.props.label : undefined
      "
      ref="container"
      .open="
        node.props.collapsible && !headerOnly
          ? !locked && (node.props.expanded ?? false)
          : undefined
      "
      :class="{
        [`width-${node.props.width}`]: Boolean(node.props.width),
        hidden: Boolean(node.props.hidden),
        'group-container': true,
        'group-has-header': headerCount > 0,
      }"
      :hidden="node.props.hidden || undefined"
      :data-ui-node="node.uid"
      :aria-busy="showLoading || undefined"
    >
      <span v-if="headerOnly" class="group-invoker group-row-label">
        {{ node.props.label }}
        <span v-if="node.props.summary" class="group-summary">{{
          node.props.summary
        }}</span>
      </span>
      <craft-button
        v-else-if="customInvoker"
        slot="invoker"
        type="button"
        variant="plain"
        flush
        icon="chevron-right"
        icon-position="suffix"
        class="group-invoker"
        .disabled="locked"
      >
        {{ node.props.label }}
        <span v-if="node.props.summary" class="group-summary">{{
          node.props.summary
        }}</span>
      </craft-button>
      <div v-if="headerCount > 0" slot="invoker" class="group-header">
        <UiNodeList
          layout="none"
          :nodes="headerNodes"
          :values="values"
          :errors="errors"
          :touched-paths="touchedPaths"
          :scope="scope"
          :refreshable="refreshable"
          @change="emit('change', $event)"
        />
      </div>
      <template v-if="!node.props.collapsible && node.props.label">
        <legend v-if="node.props.fieldset">{{ node.props.label }}</legend>
        <component
          :is="`h${headingLevel}`"
          v-else
          :class="{'group-label': true, [`cp-h${headingLevel}`]: true}"
        >
          {{ node.props.label }}
        </component>
      </template>
      <UiLayoutList
        v-if="!headerOnly"
        :slot="node.props.collapsible ? 'content' : undefined"
        :layout="node.props.layout ?? {direction: 'vertical'}"
        :class="{'group-fields-loading': showLoading}"
        :nodes="bodyNodes"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="refreshable"
        @change="emit('change', $event)"
      />
      <craft-spinner
        v-if="showLoading"
        :slot="node.props.collapsible ? 'content' : undefined"
        class="group-spinner"
        role="status"
      >
        {{ t('Loading') }}
      </craft-spinner>
    </component>
  </Teleport>
</template>

<style scoped>
  .group-container {
    position: relative;
  }

  /* A section heading over the group's fields. */
  .group-container > legend {
    margin-block-end: var(--c-spacing-md);
    font-size: var(--c-text-md);
    font-weight: var(--font-weight-semibold);
  }

  /* Dims the fields rather than the group: in Chrome, changing a
     container-type group's opacity inside a fieldset while the spinner is
     added can leave the group's children without layout boxes. */
  .group-fields-loading:is(craft-field-group) > :deep(*),
  .group-fields-loading > :deep(:not(craft-field-group)),
  .group-fields-loading > :deep(craft-field-group > *) {
    opacity: 0.5;
  }

  .group-has-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    column-gap: var(--c-spacing-md);
  }

  .group-has-header > [slot='content'] {
    grid-column: 1 / -1;
  }

  .group-invoker {
    justify-self: start;
    min-width: 0;
  }

  /* Matches the plain craft-button invoker that expandable rows get. */
  .group-row-label {
    color: var(--c-color-neutral-on-quiet);
  }

  .group-summary {
    margin-inline-start: var(--c-spacing-sm);
    color: var(--c-text-quiet);
    font-weight: normal;
  }

  .group-spinner {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: wait;
  }
</style>
