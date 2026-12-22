import {ref} from 'vue';
import {beforeEach, expect, it, vi} from 'vite-plus/test';
import type {ImportStep} from '@/modules/import/mapping/types';
import {useRowFilterSuggestions} from './row-filter-suggestions';

const post = vi.hoisted(() => vi.fn());

vi.mock('@craftcms/ui', () => ({
  actionClient: {post},
  t: (message: string) => message,
}));

function step(overrides: Partial<ImportStep> = {}): ImportStep {
  return {
    uid: 'step-1',
    type: 'CraftCms\\Cms\\Entry\\Import\\EntryImporter',
    source: 'blog.json',
    transformer: null,
    batchSize: null,
    enabled: true,
    settings: {},
    ...overrides,
  };
}

beforeEach(() => {
  post.mockReset().mockResolvedValue({
    data: [
      {key: 'status', values: ['live']},
      {key: 'type', values: ['news', 'events']},
    ],
  });
});

it('suggests the data’s keys, and the values of the chosen one', async () => {
  const current = ref(step());
  const {keyOptions, valueOptions, load} = useRowFilterSuggestions(current);
  await load();

  expect(keyOptions.value.map(({value}) => value)).toEqual(['status', 'type']);
  expect(valueOptions(0)).toEqual([]);

  current.value = step({settings: {rowFilter: [{key: 'type', values: []}]}});
  expect(valueOptions(0).map(({value}) => value)).toEqual(['news', 'events']);
});

it('reads the data again only when the step reads other data', async () => {
  const current = ref(step());
  const {load} = useRowFilterSuggestions(current);
  await load();
  current.value = step({
    type: null,
    settings: {rowFilter: [{key: 'type', values: []}]},
  });
  await load();
  expect(post).toHaveBeenCalledOnce();

  current.value = step({source: 'other.json'});
  await load();
  expect(post).toHaveBeenCalledTimes(2);
});

it('tries again after failing to load', async () => {
  post.mockRejectedValueOnce(new Error('Offline'));
  const {keyOptions, load} = useRowFilterSuggestions(ref(step()));

  await load();
  expect(keyOptions.value).toEqual([]);

  await load();
  expect(keyOptions.value).toHaveLength(2);
});
