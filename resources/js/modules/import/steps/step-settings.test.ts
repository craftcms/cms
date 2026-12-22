import {expect, it} from 'vite-plus/test';
import type {ImportStep} from '@/modules/import/mapping/types';
import {stepSettingRows} from './step-settings';

function rows(rowFilter: unknown) {
  return stepSettingRows(
    {settings: {rowFilter}} as unknown as ImportStep,
    null
  );
}

it.each([
  ['a list', [{key: 'type', values: ['news', 'events']}]],
  ['keyed by index', {0: {key: 'type', values: ['news', 'events']}}],
])('sums up a row filter given as %s', (_, rowFilter) => {
  expect(rows(rowFilter)).toEqual([
    {label: 'Row Filter', value: 'type is one of news, events'},
  ]);
});

it.each([
  [{key: 'type', operator: '=', values: 'news'}, 'type equals news'],
  [
    {key: 'type', operator: '=', values: ['news', 'events']},
    'type equals news',
  ],
  [{key: 'type', operator: 'empty', values: ['news']}, 'type is empty'],
])('sums up %o by its operator', (condition, value) => {
  expect(rows([condition])).toEqual([{label: 'Row Filter', value}]);
});

it('leaves out a row filter that isn’t filled in', () => {
  expect(rows([{key: null, values: []}])).toEqual([]);
  expect(rows([{key: 'type', operator: '=', values: ''}])).toEqual([]);
  expect(rows(null)).toEqual([]);
});
