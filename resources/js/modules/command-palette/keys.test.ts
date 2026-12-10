import {expect, it, vi} from 'vite-plus/test';
import {hotkeyKeys} from './keys';

vi.mock('@tanstack/hotkeys', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@tanstack/hotkeys')>()),
  detectPlatform: () => 'windows',
}));

it('shows a shortcut bound to a physical letter key as that letter', () => {
  expect(hotkeyKeys('Alt+Shift+[KeyM]')).toEqual([
    {symbol: 'Alt', name: 'Alt'},
    {symbol: 'Shift', name: 'Shift'},
    {symbol: 'M', name: 'M'},
  ]);
});
