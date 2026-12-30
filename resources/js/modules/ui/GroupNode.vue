<script setup lang="ts">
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
    type InjectionKey,
  } from 'vue';
  import {useDelayedLoading} from '@/common/composables/useDelayedLoading';
  import UiLayoutList from './UiLayoutList.vue';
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
    /** Puts a collapsible group's button in a heading — see `Nodes\Group::heading()`. */
    heading?: boolean;
    /** Sets the group apart from the fields around it — see `Nodes\Group::variant()`. */
    variant?: 'plain' | 'box' | 'pane';
    /** The label's level, when it's under a heading that isn't one of the groups it's in. */
    headingLevel?: number;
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
  const inheritedHeadingLevel = inject(headingLevelKey, 2);
  const headingLevel = props.node.props.headingLevel ?? inheritedHeadingLevel;
  const labelId = useId();
  const isCollapsibleHeading = Boolean(
    props.node.props.collapsible &&
    props.node.props.heading &&
    !props.node.props.asField
  );
  const isSection = Boolean(
    props.node.props.label &&
    !props.node.props.asField &&
    (!props.node.props.collapsible || isCollapsibleHeading)
  );
  if (isSection) {
    provide(headingLevelKey, Math.min(headingLevel + 1, 6));
  }
  /** Its label names it, as nothing else says which fields it holds. */
  const isNamedGroup = Boolean(
    props.node.props.variant && isSection && !props.node.props.collapsible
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
    (isCollapsibleHeading ? collapsedState(props.node.uid) : undefined) ??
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
      isCollapsibleHeading &&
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
      :heading-level="isCollapsibleHeading ? headingLevel : undefined"
      :appearance="isCollapsibleHeading ? 'plain' : undefined"
      :searchable="isCollapsibleHeading || undefined"
      :role="isNamedGroup ? 'group' : undefined"
      :aria-labelledby="isNamedGroup ? labelId : undefined"
      .open="node.props.collapsible ? open : undefined"
      :class="{
        [`width-${node.props.width}`]: Boolean(node.props.width),
        hidden: Boolean(node.props.hidden),
        'group-container': true,
        'collapsible-heading': isCollapsibleHeading,
        [`group-variant group-variant--${node.props.variant}`]: Boolean(
          node.props.variant && !node.props.collapsible
        ),
      }"
      :hidden="node.props.hidden || undefined"
      :data-ui-node="node.uid"
      :aria-busy="showLoading || undefined"
      v-on="
        node.props.collapsible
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
      <div
        v-if="node.props.collapsible && fieldsWithErrors.length > 0"
        slot="summary"
      >
        <strong class="group-errors">
          <craft-icon name="triangle-exclamation" />
          {{ errorSummary }}
        </strong>
      </div>
      <template v-if="!node.props.collapsible && node.props.label">
        <legend v-if="node.props.fieldset">{{ node.props.label }}</legend>
        <component
          :is="`h${headingLevel}`"
          v-else
          :id="isNamedGroup ? labelId : undefined"
          :class="{'group-label': true, [`cp-h${headingLevel}`]: true}"
        >
          {{ node.props.label }}
        </component>
      </template>
      <UiLayoutList
        :slot="node.props.collapsible ? 'content' : undefined"
        :layout="
          node.props.layout ??
          (isCollapsibleHeading ? undefined : {direction: 'vertical'})
        "
        :field-group="
          isCollapsibleHeading || node.props.variant
            ? {separated: true}
            : undefined
        "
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

  /* Registered so that `cqi` is measured on the group, and not again on the
     fields that inherit it. */
  @property --_group-reach {
    syntax: '<length>';
    inherits: true;
    initial-value: 0px;
  }

  .group-variant {
    /* Columns with long content mustn't widen the grid. */
    min-inline-size: 0;
  }

  .group-variant > .group-label {
    margin-block: 0 var(--c-spacing-lg);
    font-size: var(--c-text-md);
    font-weight: var(--font-weight-semibold);
  }

  /* As a Content Block field's "grouped" and "pane" view modes; see
     `content-block.css`. */
  .group-variant--box,
  .group-variant--pane {
    /* Half the gap between columns, as in craft-field-group. */
    --_half-gap: calc(
      min(
          var(--c-field-group-separator-spacing, var(--c-spacing-lg)) * 2,
          100cqi / 12
        ) /
        2
    );
    /* How far it reaches into the gap beside another column, so its fields line
       up with ones outside it. Boxes stay at least --c-spacing-md apart. */
    --_group-reach: min(
      var(--c-spacing-lg) + 1px,
      var(--_half-gap) - var(--c-spacing-md) / 2
    );
    /* Puts a changed field's bar on its edge, rather than out in the page's margin. */
    --c-field-indicator-inset: var(--c-spacing-lg);
    padding: var(--c-spacing-lg);
    border: 1px solid var(--c-color-neutral-border-quiet);
    border-radius: var(--c-radius-md);
  }

  .group-variant--pane {
    background-color: var(--c-surface-sunken);
  }

  .group-variant--box:has(+ [data-follows-column]),
  .group-variant--pane:has(+ [data-follows-column]) {
    margin-inline-end: calc(var(--_group-reach) * -1);
    padding-inline-end: calc(var(--_group-reach) - 1px);
  }

  .group-variant--box[data-follows-column],
  .group-variant--pane[data-follows-column] {
    --c-field-indicator-inset: calc(var(--_group-reach) - 1px);
    margin-inline-start: calc(var(--_group-reach) * -1);
    padding-inline-start: calc(var(--_group-reach) - 1px);
  }

  /* A box's edge already sets the columns on both sides of it apart. */
  .group-variant--box[data-follows-column]::before,
  .group-variant--pane[data-follows-column]::before,
  .group-variant--box + :deep([data-follows-column])::before,
  .group-variant--pane + :deep([data-follows-column])::before {
    display: none;
  }

  /* Nothing else shows where one plain group ends and the next one starts. The
     space under the line is the gap that's above it. */
  .group-variant--plain.width-100 + .group-variant--plain.width-100 {
    padding-block-start: var(
      --gap,
      var(--c-field-group-gap, var(--c-spacing-lg))
    );
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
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

  .group-spinner {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: wait;
  }
</style>
