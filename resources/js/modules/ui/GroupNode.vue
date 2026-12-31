<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/field/field';
  import '@craftcms/ui/components/field-group/field-group';
  import '@craftcms/ui/components/disclosure/disclosure';
  import '@craftcms/ui/components/icon/icon';
  import '@craftcms/ui/components/spinner/spinner';
  import {t} from '@craftcms/ui/utilities/translate';
  import {useMounted} from '@vueuse/core';
  import {
    computed,
    inject,
    provide,
    ref,
    useId,
    watch,
    type ComputedRef,
    type InjectionKey,
  } from 'vue';
  import {useDelayedLoading} from '@/common/composables/useDelayedLoading';
  import UiLayoutList from './UiLayoutList.vue';
  import UiNodeList from './UiNodeList.vue';
  import {collapsedState, rememberCollapsedState} from './collapsedSections';
  import type {UiLayout} from './layout';
  import {useOptionalUiRenderer} from './renderer/context';
  import {useOutlets} from './outlets';
  import {nodeHasErrors, routeErrorsToOutlets} from './runtime';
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
    /** Puts a collapsible group's button in a heading — see `Nodes\Group::heading()`. */
    heading?: boolean;
    /** Sets the group apart from the fields around it — see `Nodes\Group::viewMode()`. */
    viewMode?: 'inline' | 'grouped' | 'pane';
    /** The label's level, when it's under a heading that isn't one of the groups it's in. */
    headingLevel?: number;
    labelHidden?: boolean;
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
  const headingLevelKey: InjectionKey<ComputedRef<number>> = Symbol.for(
    'craft.ui.groupHeadingLevel'
  );
  const inheritedHeadingLevel = inject(
    headingLevelKey,
    computed(() => 2)
  );
  // Computed, as a refresh replaces the node's props without remounting it.
  const headingLevel = computed(
    () => props.node.props.headingLevel ?? inheritedHeadingLevel.value
  );
  const labelId = useId();
  const isCollapsibleHeading = computed(() =>
    Boolean(
      props.node.props.collapsible &&
      props.node.props.heading &&
      !props.node.props.asField
    )
  );
  /** Its label only names it, so there's no heading. */
  const isLabelHidden = computed(() =>
    Boolean(
      props.node.props.label &&
      props.node.props.labelHidden &&
      !props.node.props.collapsible &&
      !props.node.props.asField
    )
  );
  const isSection = computed(() =>
    Boolean(
      props.node.props.label &&
      !isLabelHidden.value &&
      !props.node.props.asField &&
      (!props.node.props.collapsible || isCollapsibleHeading.value)
    )
  );
  provide(
    headingLevelKey,
    computed(() =>
      isSection.value
        ? Math.min(headingLevel.value + 1, 6)
        : inheritedHeadingLevel.value
    )
  );
  /**
   * Its label names it, as nothing else says which fields it holds. A
   * fieldset's legend already does.
   */
  const isNamedGroup = computed(() =>
    Boolean(
      props.node.props.viewMode &&
      isSection.value &&
      !props.node.props.collapsible &&
      !props.node.props.fieldset
    )
  );
  /** The box or pane its fields are in, if any. */
  const isFramed = computed(() =>
    ['grouped', 'pane'].includes(props.node.props.viewMode ?? '')
  );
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

  /** The group's fields, including ones in groups within it, but not the ones nested in a field. */
  const fields = computed(() => {
    const visibleFields = (nodes: UiNodePayload[]): UiNodePayload[] =>
      nodes.flatMap((node) => {
        if (node.props.hidden || node.component === 'craft:hidden-field') {
          return [];
        }

        return node.control || node.props.asField
          ? [node]
          : visibleFields(node.children ?? []);
      });

    return visibleFields(props.node.children ?? []);
  });
  const fieldsWithErrors = computed(() => {
    if (!props.node.props.collapsible) {
      return [];
    }

    const {errors, outlets} = routeErrorsToOutlets(fields.value, props.errors);

    return fields.value
      .filter((node) => nodeHasErrors(node, errors, outlets))
      .map((node) => node.uid ?? node.control?.path.join('.') ?? '');
  });

  // Not in the template, where the message's `}}` would end the interpolation.
  const errorSummary = computed(() =>
    t('{count, plural, =1{# field has an error} other{# fields have errors}}', {
      count: fieldsWithErrors.value.length,
    })
  );

  const open = ref(
    (isCollapsibleHeading.value ? collapsedState(props.node.uid) : undefined) ??
      props.node.props.expanded ??
      false
  );

  watch(
    () => props.node.props.expanded,
    (expanded) => (open.value = expanded ?? false)
  );

  // An error opens the group once. After that it can be closed again, with the
  // error still noted under its heading.
  watch(
    fieldsWithErrors,
    (fields, previous) => {
      if (fields.some((field) => !previous?.includes(field))) {
        open.value = true;
      }
    },
    {immediate: true}
  );

  /**
   * Remembers what the user chose, but not what was opened for them, which
   * doesn't click the invoker. Not limited to trusted clicks, as `craft-button`
   * handles <kbd>Enter</kbd> and <kbd>Space</kbd> by calling `click()`.
   */
  function onDisclosureClick(event: MouseEvent): void {
    const target = event.target as Element;

    if (
      isCollapsibleHeading.value &&
      target.closest('[slot="invoker"]')?.parentElement === event.currentTarget
    ) {
      rememberCollapsedState(
        props.node.uid,
        (event.currentTarget as HTMLElementTagNameMap['craft-disclosure']).open
      );
    }
  }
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
      :heading-level="isCollapsibleHeading ? headingLevel : undefined"
      :appearance="
        node.props.collapsible && (isCollapsibleHeading || isFramed)
          ? 'plain'
          : undefined
      "
      :searchable="isCollapsibleHeading || undefined"
      :role="isNamedGroup || isLabelHidden ? 'group' : undefined"
      :aria-label="isLabelHidden ? node.props.label : undefined"
      :aria-labelledby="isNamedGroup ? labelId : undefined"
      ref="container"
      .open="
        node.props.collapsible && !headerOnly ? !locked && open : undefined
      "
      :class="{
        [`width-${node.props.width}`]: Boolean(node.props.width),
        hidden: Boolean(node.props.hidden),
        'group-container': true,
        'group-has-header': headerCount > 0,
        'collapsible-heading': isCollapsibleHeading,
        [`group-view-mode group-view-mode--${node.props.viewMode}`]: Boolean(
          node.props.viewMode && (isFramed || !node.props.collapsible)
        ),
      }"
      :hidden="node.props.hidden || undefined"
      :data-ui-node="node.uid"
      :aria-busy="showLoading || undefined"
      v-on="
        node.props.collapsible && !headerOnly
          ? {
              click: onDisclosureClick,
              // Popovers and tooltips within it fire these too, and they bubble.
              'craft-show': (event: Event) =>
                event.target === event.currentTarget && (open = true),
              'craft-hide': (event: Event) =>
                event.target === event.currentTarget && (open = false),
            }
          : {}
      "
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
      <div
        v-if="
          node.props.collapsible && !headerOnly && fieldsWithErrors.length > 0
        "
        slot="summary"
      >
        <strong class="group-errors">
          <craft-icon name="triangle-exclamation" />
          {{ errorSummary }}
        </strong>
      </div>
      <template
        v-if="!node.props.collapsible && node.props.label && !isLabelHidden"
      >
        <legend
          v-if="node.props.fieldset"
          :class="{'sr-only': node.props.labelSrOnly}"
        >
          {{ node.props.label }}
        </legend>
        <component
          :is="`h${headingLevel}`"
          v-else
          :id="isNamedGroup ? labelId : undefined"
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
        v-if="!headerOnly"
        :slot="node.props.collapsible ? 'content' : undefined"
        :layout="
          node.props.layout ??
          (isCollapsibleHeading ? undefined : {direction: 'vertical'})
        "
        :field-group="
          isCollapsibleHeading || node.props.viewMode
            ? {separated: true}
            : undefined
        "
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

  /* As above a plain heading; see `HeadingNode.vue`. */
  craft-field-group > .collapsible-heading:not(:first-child),
  .ui-node-list > craft-field-group:not(:first-child) > .collapsible-heading {
    margin-block-start: calc(
      var(--gap, var(--c-field-group-gap, var(--c-spacing-lg))) / 2
    );
  }

  /* The space there'd be between a plain heading and its fields. */
  .collapsible-heading > [slot='content']:not([hidden]) {
    margin-block-start: var(
      --gap,
      var(--c-field-group-gap, var(--c-spacing-lg))
    );
  }

  .collapsible-heading > [slot='summary'] {
    margin-block-start: var(--c-spacing-sm);
  }

  .group-errors {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm);
    margin-block: var(--c-spacing-xs);
    color: var(--c-color-danger-on-quiet);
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
