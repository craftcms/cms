<script setup lang="ts">
  import '@craftcms/ui/components/field/field';
  import '@craftcms/ui/components/field-group/field-group';
  import '@craftcms/ui/components/disclosure/disclosure';
  import '@craftcms/ui/components/spinner/spinner';
  import {t} from '@craftcms/ui/utilities/translate';
  import {useMounted} from '@vueuse/core';
  import {computed, inject, provide, type InjectionKey} from 'vue';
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
    /** Renders the group as one field rather than a section — see `Nodes\Group`. */
    asField?: boolean;
    /** Renders the children straight into the surrounding grid — see `Nodes\Group`. */
    flat?: boolean;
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
  /** A refresh can open the section, but doesn't close it on whoever is working in it. */
  const expanded = computed<boolean>(
    (previous) => previous || Boolean(props.node.props.expanded)
  );
  const outlets = useOutlets();
  const outlet = outlets.outlet(() => props.node.props.outlet);
  const outletPending = outlets.pending(() => props.node.props.outlet);
  const mounted = useMounted();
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
    <div
      v-else-if="node.props.flat"
      :class="{'group-flat': true, 'group-fields-loading': showLoading}"
      :hidden="node.props.hidden || undefined"
      :data-ui-node="node.uid"
      :aria-busy="showLoading || undefined"
    >
      <UiNodeList
        :nodes="node.children ?? []"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="refreshable"
        @change="emit('change', $event)"
      />
      <craft-spinner v-if="showLoading" class="group-spinner" role="status">
        {{ t('Loading') }}
      </craft-spinner>
    </div>
    <component
      v-else
      :is="
        node.props.collapsible
          ? 'craft-disclosure'
          : node.props.label && node.props.fieldset
            ? 'fieldset'
            : 'div'
      "
      :label="node.props.collapsible ? node.props.label : undefined"
      .open="node.props.collapsible ? expanded : undefined"
      :class="{
        [`width-${node.props.width}`]: Boolean(node.props.width),
        hidden: Boolean(node.props.hidden),
        'group-container': true,
      }"
      :hidden="node.props.hidden || undefined"
      :data-ui-node="node.uid"
      :aria-busy="showLoading || undefined"
    >
      <template v-if="!node.props.collapsible && node.props.label">
        <legend
          v-if="node.props.fieldset"
          :class="{'sr-only': node.props.labelSrOnly}"
        >
          {{ node.props.label }}
        </legend>
        <component
          :is="`h${headingLevel}`"
          v-else
          :class="{
            'group-label': true,
            [`cp-h${headingLevel}`]: true,
            'sr-only': node.props.labelSrOnly,
          }"
        >
          {{ node.props.label }}
        </component>
      </template>
      <UiLayoutList
        :slot="node.props.collapsible ? 'content' : undefined"
        :layout="node.props.layout ?? {direction: 'vertical'}"
        :class="{'group-fields-loading': showLoading}"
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

  .group-spinner {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: wait;
  }
</style>
