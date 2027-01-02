import {expect, it} from 'vite-plus/test';
import {expandPostArray} from './forms';

it('keeps explicit numeric keys as keys, as PHP does', () => {
  expect(
    JSON.parse(
      JSON.stringify(
        expandPostArray({'enabledForSite[1]': '1', 'enabledForSite[3]': ''})
      )
    )
  ).toEqual({enabledForSite: {1: '1', 3: ''}});
});

it('appends after the highest numeric key when explicit and implicit indexes mix', () => {
  expect(
    expandPostArray({
      'items[3]': 'first',
      'items[]': 'second',
      'rows[0][title]': 'A',
      'rows[][title]': 'B',
    })
  ).toEqual({
    items: {3: 'first', 4: 'second'},
    rows: {0: {title: 'A'}, 1: {title: 'B'}},
  });
});
