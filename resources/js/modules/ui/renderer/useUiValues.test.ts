import {describe, expect, it} from 'vite-plus/test';
import type {UiPayload} from '../types';
import {useUiValues} from './useUiValues';

describe('useUiValues', () => {
  const group = ['fields', 'matrix'];
  const nested = [...group, 'entries', 'block1', 'fields', 'ink'];
  const nodes = [
    {
      control: {
        path: group,
        deltaGroup: group,
        mode: 'editable',
        uis: [
          {
            nodes: [
              {
                control: {
                  path: nested,
                  deltaGroup: group,
                  mode: 'editable',
                  initialValue: 'gone',
                },
              },
            ],
          },
        ],
      },
    },
  ] as unknown as UiPayload['nodes'];
  const source = {
    fields: {matrix: {entries: {block1: {fields: {ink: 'base64:dGVhbA=='}}}}},
  };
  const empty = (): UiPayload => ({
    scope: [],
    refreshable: false,
    nodes: [],
    values: {},
    errors: [],
    globalErrors: [],
  });

  it('submits a deferred nested control’s value shown in place of the one the server holds', () => {
    const state = useUiValues(empty());

    state.adoptDeferred(nodes, source);

    expect(state.mutation(nodes)).toEqual(source);
  });

  it('submits a reused nested control’s value shown in place of the one the server holds', () => {
    const state = useUiValues(empty());

    state.adoptBaseline([[...group, 'entries', 'block1']], source, nodes);
    state.adopt({...empty(), nodes, values: source});

    expect(state.mutation(nodes)).toEqual(source);
  });
});
