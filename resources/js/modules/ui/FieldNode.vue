<script setup lang="ts">
  import '@craftcms/ui/components/field/field';
  import {showError, showNotice} from '@/modules/messages/messages';
  // Leaf module, not the barrel — the barrel registers every `craft-*` element.
  import {actionClient, isHttpError} from '@craftcms/ui';
  import {t} from '@craftcms/ui/utilities/translate';
  import {useEventListener} from '@vueuse/core';
  import {
    computed,
    getCurrentInstance,
    inject,
    onErrorCaptured,
    provide,
    shallowRef,
    useTemplateRef,
    watch,
  } from 'vue';
  import FieldChangesModal, {
    type CompareFieldChangesDetail,
  } from './FieldChangesModal.vue';
  import {revealElement} from '@/common/utils/dom';
  import {announce} from '@/common/announcer';
  import {assistantApi} from '@/bootstrap/assistant';
  import {addElementField} from '@/modules/ai/assistant/element-context';
  import {
    AssistantEditorKey,
    assistantContainer,
    type ApplyAssistantProposalDetail,
  } from '@/modules/ai/assistant/context';
  import UiNodeList from './UiNodeList.vue';
  import type {ActionItems} from '@/common/types';
  import {isCopiedText, pastesInto} from '@/common/craft/system-clipboard';
  import {
    copyFieldValue,
    fieldValueFormats,
    useCopiedFieldValue,
    type CopiedFieldValue,
  } from './copiedFieldValue';
  import {UiFieldOutletsKey} from './fieldOutlets';
  import {
    FieldActionItems,
    FieldLabelSrOnly,
    uiChangeFromEvent,
    fieldId,
    scopedId,
    UiFieldIdScope,
    pathsMatch,
    controlValueAt,
  } from './runtime';
  import {stripEmphasis} from '@/common/utils/emphasis';
  import {useUiRenderer} from './renderer/context';
  import {acceptsValue, readControlValue} from './valueAccess';
  import type {
    UiChange,
    UiChangeKind,
    UiControlPayload,
    UiNodePayload,
    UiPayload,
    UiValue,
  } from './types';

  /**
   * A field action that generates the field’s value on the server, such as
   * alt text written by AI. The value fills the field without being saved,
   * for a field whose control says it can be given one from outside.
   */
  const GENERATE_VALUE_EVENT = 'craft:generate-field-value';

  type GenerateValueDetail = {
    trigger?: unknown;
    url: string;
    params: Record<string, unknown>;
  };

  /**
   * Field actions that copy the field's value to the clipboard, and paste a
   * value copied from a field of the same type, for a field whose control
   * says it can be read and written. The server sends the paste action
   * hidden; it's shown while there's something on the clipboard to paste.
   */
  const COPY_VALUE_EVENT = 'craft:copy-field-value';
  const PASTE_VALUE_EVENT = 'craft:paste-field-value';

  type FieldActionItem = {
    type?: string;
    hidden?: boolean;
    action?: {name?: string};
  };

  function isShownAction(item: FieldActionItem): boolean {
    return item.type !== 'hr' && !item.hidden;
  }

  type GenerateValueResponse = {
    value: UiValue;
    message?: string;
  };

  type FieldNodeProps = {
    id?: string;
    label?: string | null;
    labelHtml?: string;
    /** Visually hides the label, keeping it available to screen readers. */
    labelSrOnly?: boolean;
    fieldset?: boolean;
    showStatus?: boolean;
    headingSuffix?: string;
    headingPrefix?: string;
    translatable?: boolean;
    translationDescription?: string;
    orientation?: 'ltr' | 'rtl';
    inputWidth?: 'full' | 'auto';
    instructions?: string | null;
    instructionsHtml?: string;
    required?: boolean;
    instructionsPosition?: 'before' | 'after';
    instructionsSrOnly?: boolean;
    tip?: string;
    tipHtml?: string;
    warning?: string;
    warningHtml?: string;
    layoutUid?: string;
    /** The field type's icon, for places that list fields by name. */
    icon?: string;
    width?: number;
    status?: string;
    statusLabel?: string;
    /** A short badge right after the label, like the read-only one. */
    labelBadge?: string | null;
    hasActions?: boolean;
    /** Hidden from view; the control still resolves and still holds its value. */
    hidden?: boolean;
  };

  const props = defineProps<{
    node: UiNodePayload<FieldNodeProps>;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();
  const resolvedNode = shallowRef(props.node);
  watch(
    () => props.node,
    (node) => (resolvedNode.value = node)
  );
  const {
    fail: invalidate,
    setValue: writeValue,
    overrides,
    modifiedGroups,
    changedPaths,
  } = useUiRenderer();
  provide(
    FieldLabelSrOnly,
    computed(() => Boolean(resolvedNode.value.props.labelSrOnly))
  );
  const components = getCurrentInstance()!.appContext.components;
  const control = computed(() => resolvedNode.value.control!);
  const component = computed(() => {
    const component = components[control.value.component];

    if (!component) {
      throw new Error(
        `Failed to render UI Control [${control.value.type}] with component [${control.value.component}] at [${control.value.path.join('.')}]: component is not registered.`
      );
    }

    return component;
  });
  const override = computed(() => overrides[control.value.path.join('.')]);
  const copiedValue = useCopiedFieldValue();
  /** How the field's control rewrites its menu, if it does (see FieldActionItems). */
  const actionItemsResolver = shallowRef<
    ((items: ActionItems) => ActionItems) | undefined
  >();
  provide(FieldActionItems, actionItemsResolver);

  /**
   * Whether the clipboard holds a value this field's control takes, on the
   * same terms as the Compare screen's copy arrows.
   */
  function canPaste(): boolean {
    const copied = copiedValue.value;

    return copied !== null && acceptsValue(control.value, copied, copied);
  }

  /**
   * The field's action menus, without the ones that generate its value when
   * its control doesn't say it can be given one from outside, or the copy
   * action while it's blank, and with the paste action shown when there's a
   * value it can take.
   */
  const actions = computed(() => {
    const children = (resolvedNode.value.children ?? []).filter(
      (child) => child.component !== 'craft:action'
    );

    return children.flatMap((child) => {
      if (child.component !== 'craft:action-menu') {
        return [child];
      }

      // SAFETY: an action menu node's props are its menu's, not a field's.
      const {items = []} = child.props as unknown as {
        items?: FieldActionItem[];
      };
      const filtered = items.flatMap((item) => {
        const name = item.action?.name;

        if (name === GENERATE_VALUE_EVENT && !control.value.writable) {
          return [];
        }

        if (name === COPY_VALUE_EVENT && !copyableValue()) {
          return [];
        }

        if (name === PASTE_VALUE_EVENT && canPaste()) {
          return [{...item, hidden: false}];
        }

        return [item];
      });

      // A menu of hidden items would open empty, as the field's control
      // leaves them: it may show some, as a Matrix does its selection's.
      const resolved = (actionItemsResolver.value?.(
        filtered as unknown as ActionItems
      ) ?? filtered) as FieldActionItem[];
      if (!resolved.some(isShownAction)) {
        return [];
      }

      return filtered.length === items.length &&
        filtered.every((item, i) => item === items[i])
        ? [child]
        : [{...child, props: {...child.props, items: filtered}}];
    });
  });

  /** Controls in the field's heading, such as a “Hide” checkbox, which sit at its end. */
  const endActions = computed(() =>
    (resolvedNode.value.children ?? []).filter(
      (child) => child.component === 'craft:action'
    )
  );

  // A nested UI's fields stay in its control, even when they share layout UIDs
  // with the form's own fields.
  provide(UiFieldOutletsKey, null);

  onErrorCaptured((error) => {
    invalidate(
      `Failed to render UI Control [${control.value.type}] with component [${control.value.component}] at [${control.value.path.join('.')}]: ${error instanceof Error ? error.message : String(error)}`
    );

    return false;
  });

  const editable = computed(() => control.value.mode === 'editable');
  const controlErrors = computed(() =>
    props.errors.flatMap((error) =>
      pathsMatch(error.path, control.value.path) ? error.messages : []
    )
  );
  const value = computed(() => controlValueAt(props.values, control.value));
  const refreshable = computed(
    () => props.refreshable && Boolean(control.value.reactive)
  );

  const showStatus = computed(
    () => resolvedNode.value.props.showStatus !== false
  );
  const modified = computed(
    () => showStatus.value && (holdsChange() || modifiedByServer())
  );

  /**
   * Whether something changed inside this field, for a field holding nested
   * uis.
   *
   * Craft 5's element editor marks a changed input's field and every enclosing
   * field — `parentsUntil(this.$container, '.field')`. That's what puts the
   * badge on a Matrix field whose block was edited even when the block was
   * created in this draft, which the server has no change record for yet. Only
   * the enclosing fields, though: a field inside a block doesn't badge on its
   * own, the block's field says it.
   */
  function holdsChange(): boolean {
    if (!control.value.nestsUis) {
      return false;
    }

    const own = control.value.path.join('.');

    for (const path of changedPaths.value) {
      if (path === own || path.startsWith(`${own}.`)) {
        return true;
      }
    }

    return false;
  }

  /**
   * The server's modified groups, for controls of the element this UI is
   * for. A control inside a nested UI inherits its owner's delta group, so it
   * would otherwise badge whenever the field holding it changed.
   */
  function modifiedByServer(): boolean {
    if (props.scope.length > control.value.deltaGroup.length) {
      return false;
    }

    return modifiedGroups.value.has(control.value.deltaGroup.join('.'));
  }

  function setValue(
    value: UiValue,
    kind: UiChangeKind = 'discrete',
    /**
     * Either an updated control definition (nested Blocks controls) or a
     * fully formed change (editable table rows bound to their own paths).
     */
    detail?: UiControlPayload<object> | UiChange
  ): void {
    writeValue(control.value.path, value);

    if (detail && !('component' in detail)) {
      emit('change', detail);

      return;
    }

    emit('change', {
      kind,
      path: control.value.path,
      scope: props.scope,
      refreshable: refreshable.value,
      reloadsScreen: control.value.reloadsScreen,
      control: detail,
    });
  }

  function renderOverride() {
    return override.value?.({
      control: control.value,
      value: value.value,
      values: props.values,
      errors: props.errors,
      label: resolvedNode.value.props.label ?? undefined,
      editable: editable.value,
      invalid: controlErrors.value.length > 0,
      required: Boolean(resolvedNode.value.props.required),
      setValue,
    });
  }

  function onChange(change: UiChange | Event): void {
    const uiChange = uiChangeFromEvent(change);

    if (uiChange) {
      emit('change', uiChange);
    }
  }

  const field = useTemplateRef<HTMLElement>('field');
  const compareDetail = shallowRef<CompareFieldChangesDetail>();

  useEventListener(window, 'craft:compare-field-changes', (event: Event) => {
    const detail = (event as CustomEvent<CompareFieldChangesDetail>).detail;

    if (
      detail?.trigger instanceof HTMLElement &&
      detail.trigger.closest('craft-field') === field.value
    ) {
      compareDetail.value = detail;
    }
  });

  const assistantEditor = inject(AssistantEditorKey, null);
  const fieldIdScope = inject(UiFieldIdScope, undefined);

  // Adds this field to the AI assistant's context, and opens the assistant.
  useEventListener(window, 'craft:add-to-ai-assistant', (event: Event) => {
    const detail = (event as CustomEvent<{trigger?: unknown}>).detail;

    if (
      !assistantEditor ||
      !(detail?.trigger instanceof HTMLElement) ||
      detail.trigger.closest('craft-field') !== field.value
    ) {
      return;
    }

    const editorScope = assistantEditor.scope();
    const path = control.value.path;

    if (!pathsMatch(path.slice(0, editorScope.length), editorScope)) {
      return;
    }

    addElementField(assistantEditor, {
      path: path.slice(editorScope.length).join('.'),
      label: resolvedNode.value.props.label ?? path.at(-1) ?? '',
    });
    assistantApi.open();
  });

  useEventListener(
    window,
    'craft:apply-ai-assistant-proposal',
    (event: Event) => {
      const detail = (event as CustomEvent<ApplyAssistantProposalDetail>)
        .detail;
      const {proposal, container, reveal} = detail;

      if (
        !field.value ||
        assistantContainer(field.value) !== container ||
        !pathsMatch(proposal.path, control.value.path)
      ) {
        return;
      }

      if (proposal.node) {
        resolvedNode.value = proposal.node;
      }

      setValue(proposal.value);
      detail.applied = true;

      // The field may be on another tab than the one showing.
      if (reveal) {
        void revealElement(field.value);
      }
    }
  );

  /** Whether a field action was chosen from this field's own menu. */
  function triggeredHere(detail: {trigger?: unknown} | undefined): boolean {
    return (
      detail?.trigger instanceof HTMLElement &&
      detail.trigger.closest('craft-field') === field.value
    );
  }

  /**
   * The field's value as it's copied, or `null` when it can't be read, or
   * it's blank, with no text to copy.
   */
  function copyableValue(): CopiedFieldValue | null {
    const snapshot = readControlValue(control.value, props.values);

    if (!snapshot) {
      return null;
    }

    // A value that was never set reads as the control's empty value.
    snapshot.value ??= value.value ?? null;

    // Relations are drawn from the elements the server last rendered, which
    // can include ones removed since, or be in another order.
    const elements = snapshot.props?.elements;

    if (Array.isArray(elements)) {
      const selected = snapshot.value;
      const ids = Array.isArray(selected)
        ? selected
        : selected === null || selected === ''
          ? []
          : [selected];
      const byId = new Map(
        elements.map((element) => [
          String((element as {id?: unknown} | null)?.id),
          element,
        ])
      );
      snapshot.props = {
        ...snapshot.props,
        elements: ids.flatMap((id) => byId.get(String(id)) ?? []),
      };
    }

    const copied: CopiedFieldValue = {
      ...snapshot,
      component: control.value.component,
      valueScope: control.value.valueScope,
      label: resolvedNode.value.props.label ?? null,
      ...fieldValueFormats(control.value, snapshot),
    };

    return copied.text.trim() ? copied : null;
  }

  useEventListener(window, COPY_VALUE_EVENT, (event: Event) => {
    if (!triggeredHere((event as CustomEvent<{trigger?: unknown}>).detail)) {
      return;
    }

    const copied = copyableValue();

    if (copied) {
      copyFieldValue(copied);
    }
  });

  useEventListener(window, PASTE_VALUE_EVENT, (event: Event) => {
    const detail = (event as CustomEvent<{trigger?: unknown}>).detail;
    const copied = copiedValue.value;

    if (triggeredHere(detail) && copied && canPaste()) {
      pasteValue(copied);
    }
  });

  /**
   * Pastes the copied value when Ctrl/Cmd+V is pressed within the field,
   * outside anything text is typed into, and the system clipboard still holds
   * the text it was copied as. What's pasted is the stored value, never
   * what's on the clipboard.
   */
  useEventListener(field, 'paste', (event: ClipboardEvent) => {
    const copied = copiedValue.value;

    if (
      event.defaultPrevented ||
      !copied ||
      !pastesInto(event, field.value) ||
      !isCopiedText(
        copied.text,
        event.clipboardData?.getData('text/plain') ?? ''
      ) ||
      !canPaste()
    ) {
      return;
    }

    event.preventDefault();
    pasteValue(copied);
  });

  /**
   * Pastes the copied value alone. The props it was copied with stay behind:
   * any script on the site could have changed them in storage, so the control
   * draws the value itself, as relation fields fetch the elements' chips.
   */
  function pasteValue(copied: CopiedFieldValue): void {
    // Each field gets its own copy, so editing one doesn't change another.
    setValue(structuredClone(copied.value));
    announce(t('Value pasted.'));
  }

  const generating = shallowRef(false);

  useEventListener(window, GENERATE_VALUE_EVENT, async (event: Event) => {
    const detail = (event as CustomEvent<GenerateValueDetail>).detail;

    if (
      !detail ||
      !(detail.trigger instanceof HTMLElement) ||
      detail.trigger.closest('craft-field') !== field.value ||
      !control.value.writable ||
      generating.value
    ) {
      return;
    }

    generating.value = true;

    try {
      const {data} = await actionClient.post<GenerateValueResponse>(
        detail.url,
        detail.params
      );

      setValue(data.value);

      if (data.message) {
        showNotice(data.message);
      }
    } catch (error) {
      const message = isHttpError<{message?: string}>(error)
        ? error.response?.data?.message
        : undefined;
      showError(message ?? t('Couldn’t generate a value for this field.'));
    } finally {
      generating.value = false;
    }
  });
</script>

<template>
  <craft-field
    ref="field"
    :id="resolvedNode.props.id ?? scopedId(fieldIdScope, fieldId(control.path))"
    .translatable="Boolean(resolvedNode.props.translatable)"
    .fieldset="Boolean(resolvedNode.props.fieldset)"
    :translation-description="resolvedNode.props.translationDescription"
    :orientation="resolvedNode.props.orientation"
    :width="resolvedNode.props.inputWidth"
    :label-sr-only="resolvedNode.props.labelSrOnly || undefined"
    :help-text="
      resolvedNode.props.instructionsHtml
        ? undefined
        : (resolvedNode.props.instructions ?? undefined)
    "
    :instructions-position="resolvedNode.props.instructionsPosition"
    :instructions-sr-only="resolvedNode.props.instructionsSrOnly || undefined"
    .required="Boolean(resolvedNode.props.required)"
    .readOnly="control.mode === 'readOnly'"
    .disabled="control.mode === 'disabled'"
    .hasErrors="controlErrors.length > 0"
    :status="
      showStatus
        ? modified
          ? 'modified'
          : resolvedNode.props.status
        : undefined
    "
    :status-label="
      !showStatus
        ? undefined
        : modified
          ? t('This field has been modified.')
          : resolvedNode.props.statusLabel
    "
    :class="{
      [`width-${resolvedNode.props.width}`]: Boolean(resolvedNode.props.width),
      hidden: Boolean(resolvedNode.props.hidden),
    }"
    :hidden="resolvedNode.props.hidden || undefined"
    :data-layout-element="resolvedNode.props.layoutUid"
    :data-icon="resolvedNode.props.icon || undefined"
    :aria-busy="generating || undefined"
  >
    <span
      v-if="resolvedNode.props.labelHtml !== undefined"
      slot="label"
      v-html="resolvedNode.props.labelHtml"
    />
    <span v-else-if="resolvedNode.props.label != null" slot="label">{{
      resolvedNode.props.label
    }}</span>
    <span
      v-if="resolvedNode.props.headingPrefix"
      slot="heading-prefix"
      v-html="resolvedNode.props.headingPrefix"
    />
    <span
      v-if="resolvedNode.props.headingSuffix"
      slot="heading-suffix"
      v-html="resolvedNode.props.headingSuffix"
    />
    <span
      v-if="resolvedNode.props.labelBadge"
      slot="label-badge"
      class="field-node__label-badge"
      >{{ resolvedNode.props.labelBadge }}</span
    >
    <div v-if="actions.length" slot="actions">
      <UiNodeList
        layout="none"
        :nodes="actions"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="props.refreshable"
        @change="onChange"
      />
    </div>
    <div v-if="endActions.length" slot="end-actions">
      <UiNodeList
        layout="none"
        :nodes="endActions"
        :values="values"
        :errors="errors"
        :touched-paths="touchedPaths"
        :scope="scope"
        :refreshable="props.refreshable"
        @change="onChange"
      />
    </div>
    <span
      v-if="resolvedNode.props.instructionsHtml"
      slot="help-text"
      v-html="resolvedNode.props.instructionsHtml"
    />
    <span
      v-if="resolvedNode.props.tipHtml"
      slot="tip"
      v-html="resolvedNode.props.tipHtml"
    />
    <span
      v-if="resolvedNode.props.warningHtml"
      slot="warning"
      v-html="resolvedNode.props.warningHtml"
    />
    <div
      v-if="override"
      slot="input"
      data-ui-control-override
      :aria-invalid="controlErrors.length ? 'true' : undefined"
      :data-ui-control-path="JSON.stringify(control.path)"
      :data-ui-touched="touchedPaths.has(JSON.stringify(control.path))"
    >
      <component :is="renderOverride" />
    </div>
    <component
      v-else
      :is="component"
      slot="input"
      :control="control"
      :value="value"
      :label="resolvedNode.props.label ?? undefined"
      :editable="editable"
      :invalid="controlErrors.length > 0"
      :required="Boolean(resolvedNode.props.required)"
      :values="values"
      :errors="errors"
      :touched-paths="touchedPaths"
      :ui-scope="scope"
      :ui-refreshable="refreshable"
      :aria-invalid="controlErrors.length ? 'true' : undefined"
      :data-ui-control-path="JSON.stringify(control.path)"
      :data-ui-touched="touchedPaths.has(JSON.stringify(control.path))"
      @update:value="setValue"
      @change="onChange"
    />
    <ul v-if="controlErrors.length" slot="feedback" class="error-list">
      <li v-for="error in controlErrors" :key="error">
        {{ stripEmphasis(error) }}
      </li>
    </ul>
  </craft-field>
  <FieldChangesModal
    :detail="compareDetail"
    @close="compareDetail = undefined"
  />
</template>

<style scoped>
  .field-node__label-badge {
    background-color: var(--c-color-violet-fill-quiet);
    color: var(--c-color-violet-on-quiet);
    border-color: var(--c-color-violet-border-quiet);
  }
</style>
