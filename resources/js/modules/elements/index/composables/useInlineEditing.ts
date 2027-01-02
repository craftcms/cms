import {serializeFormInputs, t} from '@craftcms/ui';
import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
import {firstFocusableWithin} from '@/common/utils/dom';
import type {CellContext} from '@tanstack/vue-table';
import type {CraftTableFeatures} from '@/common/table/craftTable';
import {h, nextTick, ref, toValue, type MaybeRefOrGetter, type Ref} from 'vue';
import {useShortcut} from '@/common/shortcuts';
import DynamicHtmlRenderer from '@/common/components/DynamicHtmlRenderer.vue';
import type {InlineAttributeUiHost} from '@/modules/ui/inline-attribute-ui-host';
import {findDeltaData} from '@/common/craft/delta';
import {showError, showNotice} from '@/modules/messages/messages';

export type InlineEditingErrors = Record<
  string | number,
  Record<string, string[]>
>;

export interface InlineEditingSaveResult {
  errors?: InlineEditingErrors;
  message?: string;
}

export interface InlineEditableRow extends Record<string, unknown> {
  id: string | number;
  inlineEditable?: boolean;
  /** Provisional drafts' inputs are named after the draft, not the row's canonical element */
  inlineInputId?: string | number;
  inlineInputHtml?: Record<string, string>;
}

export function useInlineEditing<Row extends InlineEditableRow>(options: {
  container: Readonly<Ref<HTMLElement | null | undefined>>;
  editableRows: MaybeRefOrGetter<Row[]>;
  busy: MaybeRefOrGetter<boolean>;
  loading: MaybeRefOrGetter<boolean>;
  load(editable: boolean): Promise<void>;
  save(body: URLSearchParams): Promise<InlineEditingSaveResult | false>;
}) {
  const editingIds = ref<Array<string | number>>([]);

  useShortcut('Mod+S', () => void save(), {
    description: () => t('Save'),
    group: () => t('Forms'),
    isAvailable: () => editingIds.value.length > 0,
  });
  const errors = ref<InlineEditingErrors>({});
  let initialInputs = '';

  function renderCell(
    context: CellContext<CraftTableFeatures, Row, unknown>,
    showErrors: boolean
  ) {
    const entry = context.row.original;
    const columnId = context.column.id;
    const html = editingIds.value.includes(entry.id)
      ? entry.inlineInputHtml?.[columnId]
      : null;
    // Through the column's accessor, which reads cells the row sends apart from its own data
    const value = context.getValue();
    const fallback =
      typeof value === 'string' || typeof value === 'number'
        ? String(value)
        : '';

    return h('div', {'data-inline-id': entry.id}, [
      h(DynamicHtmlRenderer, {
        html: html || fallback,
      }),
      ...(showErrors
        ? Object.values(errors.value[entry.id] ?? {})
            .flat()
            .map((message) => h('p', {role: 'alert'}, message))
        : []),
    ]);
  }

  function hosts(): InlineAttributeUiHost[] {
    return [
      ...(options.container.value?.querySelectorAll<InlineAttributeUiHost>(
        'craft-inline-attribute-ui'
      ) ?? []),
    ];
  }

  async function start(): Promise<void> {
    await options.load(true);

    // The index can be replaced while its inputs load, such as by an error message
    if (!options.container.value) {
      return;
    }

    editingIds.value = toValue(options.editableRows)
      .filter((entry) => Boolean(entry.inlineInputHtml))
      .map((entry) => entry.id);
    await nextTick();

    const uiHosts = hosts();
    await Promise.all(uiHosts.map((host) => host.ready));
    initialInputs = serializeFormInputs(options.container.value!);

    if (!uiHosts[0]?.focusFirst()) {
      const firstCell =
        options.container.value?.querySelector<HTMLElement>('[data-inline-id]');
      if (firstCell) {
        firstFocusableWithin(firstCell)?.focus();
      }
    }
  }

  function clear(): void {
    editingIds.value = [];
    errors.value = {};
    initialInputs = '';
  }

  async function cancel(): Promise<void> {
    const container = options.container.value;
    if (!container) {
      return;
    }

    if (
      initialInputs !== serializeFormInputs(container) &&
      !(await confirmInDialog({
        label: t('Discard changes'),
        message: t('Are you sure you want to cancel your changes?'),
        confirmLabel: t('Discard'),
      }))
    ) {
      return;
    }

    clear();
  }

  async function save(): Promise<void> {
    const container = options.container.value;
    if (!container || toValue(options.busy) || toValue(options.loading)) {
      return;
    }

    const uiHosts = hosts();
    if (uiHosts.some((host) => !host.canSubmit())) {
      return;
    }

    const submittedInputs = serializeFormInputs(container);
    const body = new URLSearchParams(
      findDeltaData(
        initialInputs.replaceAll('+', '%20'),
        submittedInputs.replaceAll('+', '%20'),
        toValue(options.editableRows)
          .filter((entry) => editingIds.value.includes(entry.id))
          .map((entry) => `inline[element-${entry.inlineInputId ?? entry.id}]`)
      )
    );
    if (!body.has('modifiedDeltaNames[]')) {
      clear();
      showNotice(t('No changes to save.'));

      return;
    }

    const result = await options.save(body);
    if (result === false) {
      return;
    }

    if (result.errors && Object.keys(result.errors).length) {
      errors.value = result.errors;
      showError(t('Couldn’t save.'));

      for (const host of uiHosts) {
        host.errors =
          result.errors[
            Number(
              host.closest('[data-inline-id]')?.getAttribute('data-inline-id')
            )
          ] ?? {};
      }

      return;
    }

    clear();
    showNotice(result.message ?? t('Changes saved.'));
  }

  function onKeydown(event: KeyboardEvent): void {
    const plainTextareaEnter =
      event.target instanceof HTMLTextAreaElement &&
      !event.ctrlKey &&
      !event.metaKey;
    const shouldSave =
      (event.key === 'Enter' && !plainTextareaEnter) ||
      ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's');
    if (!shouldSave || !editingIds.value.length) {
      return;
    }

    event.preventDefault();
    event.stopPropagation();
    void save();
  }

  return {
    editingIds,
    errors,
    renderCell,
    start,
    clear,
    cancel,
    save,
    onKeydown,
  };
}
