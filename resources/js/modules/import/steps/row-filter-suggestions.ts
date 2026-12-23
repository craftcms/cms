import {computed, shallowRef, type Ref} from 'vue';
import {actionClient} from '@craftcms/ui';
import type {ComboboxOption} from '@craftcms/ui/components/combobox/combobox';
import {rowFilterSuggestions} from '@actions/Import/ImportPlansController';
import type {ImportStep} from '@/modules/import/mapping/types';
import {rowFilterConditions} from './step-settings';

interface RowFilterSuggestion {
  key: string;
  values: string[];
}

/** What decides which data the suggestions are read from. */
function dataKey(step: ImportStep): string {
  const {dataType, dataTypeSettings} = (step.settings ?? {}) as Record<
    string,
    unknown
  >;

  return JSON.stringify([step.source, dataType, dataTypeSettings]);
}

function toOptions(values: string[]): ComboboxOption[] {
  return values.map((value) => ({label: value, value}));
}

/**
 * Suggestions for a step's row filter from its data, which is only read once `load()` is
 * called, as it may have to be downloaded, and again only when the step reads other data.
 */
export function useRowFilterSuggestions(step: Ref<ImportStep>) {
  const suggestions = shallowRef<RowFilterSuggestion[]>([]);
  let loaded: string | null = null;

  async function load(): Promise<void> {
    const key = dataKey(step.value);

    if (key === loaded) {
      return;
    }

    loaded = key;
    suggestions.value = [];

    try {
      const {data} = await actionClient.post<RowFilterSuggestion[]>(
        rowFilterSuggestions().url,
        {step: step.value}
      );

      if (key === loaded) {
        suggestions.value = data;
      }
    } catch {
      // the fields can still be typed in, and are tried again the next time one is focused
      if (key === loaded) {
        loaded = null;
      }
    }
  }

  const keyOptions = computed(() =>
    toOptions(suggestions.value.map(({key}) => key))
  );

  /** The values suggested for the condition at an index, by the key chosen in it. */
  function valueOptions(index: number): ComboboxOption[] {
    const key = rowFilterConditions(step.value)[index]?.key?.trim();

    return toOptions(
      suggestions.value.find((suggestion) => suggestion.key === key)?.values ??
        []
    );
  }

  return {keyOptions, valueOptions, load};
}
