<script setup lang="ts">
  /**
   * An import's ordered list of steps.
   *
   * The list owns the steps outright: adding, editing, reordering, disabling and
   * deleting all happen against this component's state, and the steps only reach the server when
   * the import's own form is submitted.
   */
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/empty/empty';
  import '@craftcms/ui/components/reorder-button/reorder-button';
  import {computed, shallowRef, useTemplateRef} from 'vue';
  import {t} from '@craftcms/ui';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import {uuid} from '@/common/craft/strings';
  import type {ImportStep} from '@/modules/import/mapping/types';
  import {openStepMapping, openStepNestedMapping} from './step-mapping';
  import {openStepSlideout, type StepSummary} from './step-slideout';
  import StepCard from './StepCard.vue';

  const props = defineProps<{
    editable: boolean;
    /** Every importer type a step can be, for labeling the summary rows. */
    importerTypes: Array<{value: string; label: string}>;
    /** Server-side errors, keyed `steps.<step uid>.<attribute>`. */
    errors?: Record<string, string[]>;
    /** Each saved step's own page, by its uid. */
    stepEditUrls?: Record<string, string>;
    /** Each saved step's mapping page, by its uid. */
    stepMappingUrls?: Record<string, string>;
  }>();

  const steps = defineModel<ImportStep[]>({required: true});

  /**
   * Each step at a glance, by its uid: as the plan was loaded, then as each slideout
   * applies it, which is handed back so the page's preview names the steps the same way.
   */
  const summaries = defineModel<Record<string, StepSummary>>('stepSummaries', {
    default: () => ({}),
  });

  function summaryFor(uid: string): StepSummary | null {
    return summaries.value[uid] ?? null;
  }

  const addButton = useTemplateRef<HTMLElement>('addButton');

  /** A slideout that couldn't be opened, as opposed to a server validation error. */
  const requestError = shallowRef<string | null>(null);

  /** The slideout being opened: a step's, by its uid, or `new` for Add. */
  const opening = shallowRef<{
    uid: string;
    slideout: 'settings' | 'mapping' | {nested: string};
  } | null>(null);

  function openingFor(
    uid: string
  ): 'settings' | 'mapping' | {nested: string} | null {
    return opening.value?.uid === uid ? opening.value.slideout : null;
  }

  const {setItemRef, setHandleRef, getDropState, getRowPosition} =
    useReorderableItems({
      getItemIds: () => steps.value.map((step) => step.uid),
      enabled: () => props.editable && steps.value.length > 1,
      onReorder: (from, to) => reorder(from, to),
    });

  const errorsByStep = computed(() => {
    const byStep: Record<string, string[]> = {};

    for (const [path, messages] of Object.entries(props.errors ?? {})) {
      const uid = /^steps\.([^.]+)\./.exec(path)?.[1];

      if (uid === undefined) {
        continue;
      }

      byStep[uid] = [...(byStep[uid] ?? []), ...messages];
    }

    return byStep;
  });

  /** A slideout that failed to open. Errors about the list as a whole belong to its form field. */
  const listErrors = computed(() =>
    requestError.value ? [requestError.value] : []
  );

  function newStep(): ImportStep {
    return {
      // a plain UUID: the server caps a step's uid at 36 characters
      uid: uuid(),
      type: null,
      source: null,
      transformer: null,
      batchSize: null,
      enabled: true,
      settings: {},
    };
  }

  const typeLabels = computed(() =>
    Object.fromEntries(
      props.importerTypes.map((type) => [type.value, type.label])
    )
  );

  function typeLabel(step: ImportStep): string {
    return step.type
      ? (typeLabels.value[step.type] ?? step.type)
      : t('Choose an importer');
  }

  function reorder(from: number, to: number): void {
    if (to < 0 || to >= steps.value.length) {
      return;
    }

    const next = [...steps.value];
    const [moved] = next.splice(from, 1);

    if (!moved) {
      return;
    }

    next.splice(to, 0, moved);
    steps.value = next;
  }

  const enabledCount = computed(
    () => steps.value.filter((step) => step.enabled).length
  );

  /** A step can only be disabled while another step stays enabled. */
  function canToggle(step: ImportStep): boolean {
    return props.editable && (!step.enabled || enabledCount.value > 1);
  }

  function toggleEnabled(step: ImportStep): void {
    steps.value = steps.value.map((existing) =>
      existing.uid === step.uid
        ? {...existing, enabled: !existing.enabled}
        : existing
    );
  }

  function replace(uid: string, step: ImportStep): void {
    steps.value = steps.value.map((existing) =>
      existing.uid === uid ? {...step, uid} : existing
    );
  }

  function remove(step: ImportStep): void {
    if (
      !window.confirm(t('Are you sure you want to delete this import step?'))
    ) {
      return;
    }

    steps.value = steps.value.filter((existing) => existing.uid !== step.uid);
  }

  /**
   * Opening a step's slideout asks the server to build its form, so it can fail. Report it
   * rather than letting the rejection go unhandled, which reads as the button doing nothing.
   */
  async function openStep(
    uid: string,
    options: Parameters<typeof openStepSlideout>[0],
    title: string
  ): Promise<void> {
    if (opening.value !== null) {
      return;
    }

    requestError.value = null;
    opening.value = {uid, slideout: 'settings'};

    try {
      await openStepSlideout(options, title);
    } catch (error) {
      requestError.value =
        error instanceof Error && error.message
          ? error.message
          : t('Couldn’t open this step.');
    } finally {
      opening.value = null;
    }
  }

  async function add(): Promise<void> {
    const step = newStep();

    await openStep(
      'new',
      {
        step,
        editable: props.editable,
        opener: addButton.value,
        apply: (applied, summary) => {
          steps.value = [...steps.value, {...applied, uid: step.uid}];
          summaries.value = {
            ...summaries.value,
            [step.uid]: summary,
          };
        },
      },
      t('Add an import step')
    );
  }

  async function edit(
    step: ImportStep,
    opener: HTMLElement | null
  ): Promise<void> {
    await openStep(
      step.uid,
      {
        step,
        editable: props.editable,
        editUrl: props.stepEditUrls?.[step.uid] ?? null,
        mappingUrl: props.stepMappingUrls?.[step.uid] ?? null,
        opener,
        apply: (applied, summary) => {
          replace(step.uid, applied);
          summaries.value = {
            ...summaries.value,
            [step.uid]: summary,
          };
        },
      },
      t('Edit import step')
    );
  }

  /** Opens a step's mapping straight from the list, without its settings slideout. */
  async function editMapping(
    step: ImportStep,
    opener: HTMLElement | null
  ): Promise<void> {
    if (opening.value !== null) {
      return;
    }

    requestError.value = null;
    opening.value = {uid: step.uid, slideout: 'mapping'};

    try {
      await openStepMapping(
        {
          step,
          editable: props.editable,
          editUrl: props.stepMappingUrls?.[step.uid] ?? null,
          opener,
          apply: (values) => {
            // PHP sends empty settings as `[]`, which can't be spread into
            const settings = Array.isArray(step.settings)
              ? {}
              : (step.settings ?? {});
            replace(step.uid, {...step, settings: {...settings, ...values}});
          },
        },
        props.editable ? t('Edit mapping') : t('View mapping')
      );
    } catch (error) {
      requestError.value =
        error instanceof Error && error.message
          ? error.message
          : t('Couldn’t open the mapping.');
    } finally {
      opening.value = null;
    }
  }

  /** Opens a container column's mapping straight from its row in the step's card. */
  async function editNestedMapping(
    step: ImportStep,
    key: string,
    opener: HTMLElement
  ): Promise<void> {
    if (opening.value !== null) {
      return;
    }

    requestError.value = null;
    opening.value = {uid: step.uid, slideout: {nested: key}};

    try {
      await openStepNestedMapping({
        step,
        key,
        editable: props.editable,
        opener,
        apply: (values) => {
          // PHP sends empty settings as `[]`, which can't be spread into
          const settings = Array.isArray(step.settings)
            ? {}
            : (step.settings ?? {});
          replace(step.uid, {...step, settings: {...settings, ...values}});
        },
      });
    } catch (error) {
      requestError.value =
        error instanceof Error && error.message
          ? error.message
          : t('Couldn’t open the mapping.');
    } finally {
      opening.value = null;
    }
  }
</script>

<template>
  <!-- the add button stays when there are no steps, so the first one can be added -->
  <div class="step-list">
    <craft-empty v-if="!steps.length" :label="t('No steps yet.')">
      <craft-button
        ref="addButton"
        type="button"
        icon="plus"
        variant="dashed"
        .loading="openingFor('new') !== null"
        @click="add"
        class="step-list__add w-full"
      >
        {{ t('Add a step') }}
      </craft-button>
    </craft-empty>
    <ol v-else class="grid gap-md" role="list">
      <StepCard
        v-for="(step, index) in steps"
        :key="step.uid"
        :ref="
          (el) => setItemRef(el as Parameters<typeof setItemRef>[0], step.uid)
        "
        :step="step"
        :number="index + 1"
        :type-label="typeLabel(step)"
        :summary="summaryFor(step.uid)"
        :editable="editable"
        :can-toggle="canToggle(step)"
        :invalid="Boolean(errorsByStep[step.uid])"
        :opening="openingFor(step.uid)"
        :over="getDropState(step.uid).type === 'is-over'"
        @edit="edit(step, $event)"
        @edit-mapping="editMapping(step, $event)"
        @edit-nested-mapping="
          (key, opener) => editNestedMapping(step, key, opener)
        "
        @toggle-enabled="toggleEnabled(step)"
        @remove="remove(step)"
      >
        <template #handle>
          <craft-reorder-button
            v-if="editable && steps.length > 1"
            :ref="
              (el: Parameters<typeof setHandleRef>[0]) =>
                setHandleRef(el, step.uid)
            "
            :position="getRowPosition(index)"
            size="small"
            @craft-reorder="
              reorder(
                index,
                index + ($event.detail.direction === 'up' ? -1 : 1)
              )
            "
          ></craft-reorder-button>
        </template>
      </StepCard>
    </ol>

    <ul v-if="listErrors.length" class="error-list" role="alert">
      <li v-for="error in listErrors" :key="error">{{ error }}</li>
    </ul>

    <div v-if="editable && steps.length">
      <craft-button
        ref="addButton"
        type="button"
        icon="plus"
        variant="plain"
        .loading="openingFor('new') !== null"
        @click="add"
        class="step-list__add w-full"
      >
        {{ t('Add a step') }}
      </craft-button>
    </div>
  </div>
</template>

<style scoped>
  .step-list {
    /* as wide as the ring around a step on a run's page */
    --_frame: 4px;
    --c-run-indicator-size: calc(20rem / 16);
    display: grid;
    gap: var(--_frame);
    /* room above and below for the tray, which takes none */
    margin-block: var(--_frame);
    margin-inline: 0;
    /* the tray reaches past the cards as a spread shadow rather than padding, so their edges line up with the field's label */
    background-color: var(--c-color-neutral-fill-quiet);
    border-radius: var(--c-radius-lg);
    box-shadow: 0 0 0 var(--_frame) var(--c-color-neutral-fill-quiet);
  }

  /* inset from the tray's corners as the cards are, so its corners follow the tray's */
  .step-list__add {
    --c-button-radius: var(--c-radius-lg);
  }
</style>
