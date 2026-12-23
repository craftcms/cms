import {t} from '@craftcms/ui';
import {hasMapping} from '@/modules/import/mapping/paths';
import {matchModeLabel} from '@/modules/import/mapping/matching';
import type {ImportStep} from '@/modules/import/mapping/types';
import type {StepSummary} from './step-slideout';

export interface RowFilterCondition {
  key?: string | null;
  /** “is one of” when left out. */
  operator?: string | null;
  /** The form holds a lone value for operators that only take one. */
  values?: string[] | string | null;
}

/** A condition as a phrase, or `null` if it isn't filled in. */
function conditionSummary({
  key,
  operator,
  values,
}: RowFilterCondition): string | null {
  const labels: Record<string, string> = {
    '=': t('equals'),
    '!=': t('does not equal'),
    bw: t('begins with'),
    ew: t('ends with'),
    '**': t('contains'),
    notempty: t('has a value'),
    empty: t('is empty'),
    in: t('is one of'),
    ni: t('is not one of'),
  };
  const name = operator || 'in';
  const phrase = `${key} ${labels[name] ?? name}`;

  if (!key) return null;
  if (name === 'empty' || name === 'notempty') return phrase;

  const list = [values ?? []].flat().filter((value) => value !== '');

  if (!list.length) return null;

  return `${phrase} ${name === 'in' || name === 'ni' ? list.join(', ') : list[0]}`;
}

/** The step's row filter, which the form holds keyed by index rather than as a list. */
export function rowFilterConditions(
  step: ImportStep | null | undefined
): RowFilterCondition[] {
  return Object.values(
    (step?.settings?.rowFilter ?? {}) as Record<string, RowFilterCondition>
  );
}

/**
 * A step's settings as the server summed them up, plus what it does with items that match
 * and its row filter, which are read from the step so they follow edits the summary hasn't.
 */
export function stepSettingRows(
  step: ImportStep | null | undefined,
  summary: StepSummary | null | undefined
): Array<{label: string; value: string}> {
  const settings =
    !step || Array.isArray(step.settings) ? {} : (step.settings ?? {});
  const matching = Object.values(
    (settings.matchCriteria ?? {}) as Record<string, unknown>
  ).some((value) => hasMapping(value));
  const mode = settings.matchMode as string | null | undefined;
  const rowFilter = rowFilterConditions(step)
    .map(conditionSummary)
    .filter((summary) => summary !== null);

  return [
    ...(summary?.settings ?? []),
    ...(matching && mode && matchModeLabel(mode)
      ? [{label: t('If matched'), value: matchModeLabel(mode)!}]
      : []),
    ...(rowFilter.length
      ? [{label: t('Row Filter'), value: rowFilter.join('; ')}]
      : []),
  ];
}

/**
 * Where a step's items go, as the list of plans names it beside the step's type: its
 * settings but the site, e.g. “Guides › Guide”. A summed-up setting carries its key.
 */
export function stepDestination(
  settings: ReadonlyArray<{key?: string; value: string}>
): string {
  return settings
    .filter((setting) => setting.key !== 'site')
    .map((setting) => setting.value)
    .join(' › ');
}
