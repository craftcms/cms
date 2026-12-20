<script setup lang="ts">
  /**
   * The mapped fields existing elements can be found by. An element has to match on
   * every ticked one.
   */
  import '@craftcms/ui/components/checkbox/checkbox';
  import '@craftcms/ui/components/field/field';
  import {t} from '@craftcms/ui';
  import {computed} from 'vue';
  import {isMatchKey, setMatchKey} from './matching';
  import {getAt, hasMapping, isCompoundMappingColumn} from './paths';
  import {
    useMappingContext,
    type MappingColumn,
    type MappingColumnEntry,
  } from './types';

  const {groups} = defineProps<{
    groups: Array<{label: string | null; cols: MappingColumnEntry[]}>;
  }>();

  const context = useMappingContext();

  /** A container has no value of its own to match on: its nested columns decide that in its panel. */
  function canMatch(col: MappingColumn): boolean {
    return (
      !col.isContainer &&
      Boolean(col.canBeMatchCriteria) &&
      hasMapping(getAt(context.values.map, col.prefixedHandleAsArray))
    );
  }

  const matchableGroups = computed(() =>
    groups
      .map((group) => ({
        label: group.label,
        cols: group.cols
          .flatMap((entry) =>
            isCompoundMappingColumn(entry) ? entry.subfields : [entry]
          )
          .filter(canMatch),
      }))
      .filter((group) => group.cols.length)
  );

  function onChange(col: MappingColumn, event: Event): void {
    const checkbox = event.currentTarget as {checked?: boolean} | null;
    setMatchKey(context.values, col, Boolean(checkbox?.checked));
  }
</script>

<template>
  <craft-field fieldset>
    <span slot="label">{{ t('Fields to match on') }}</span>
    <span slot="help-text">{{
      t('Existing elements are found by every ticked field, to update them.')
    }}</span>
    <div slot="input" class="match-fields">
      <p v-if="!matchableGroups.length" class="match-fields__empty">
        {{ t('Map a field that can be matched on to choose it here.') }}
      </p>
      <div
        v-for="(group, index) in matchableGroups"
        :key="group.label ?? index"
        class="match-fields__group"
      >
        <span v-if="group.label" class="match-fields__group-label">{{
          group.label
        }}</span>
        <craft-checkbox
          v-for="col in group.cols"
          :key="col.prefixedHandle"
          :label="col.label"
          .checked="isMatchKey(context.values, col)"
          .disabled="!context.editable"
          @change="onChange(col, $event)"
        ></craft-checkbox>
      </div>
    </div>
  </craft-field>
</template>

<style scoped>
  .match-fields,
  .match-fields__group {
    display: grid;
    gap: var(--c-spacing-sm);
  }

  .match-fields {
    gap: var(--c-spacing-md);
  }

  .match-fields__group-label {
    font-weight: 600;
  }

  .match-fields__empty {
    margin: 0;
    color: var(--c-text-quiet);
  }
</style>
