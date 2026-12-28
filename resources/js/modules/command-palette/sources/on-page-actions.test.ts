import '@craftcms/ui/components/action-item/action-item';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {reactive} from 'vue';
import {registerShortcut} from '@/common/shortcuts';
import type {CommandPaletteItem} from '../types';
import {createPageActionsProvider, onPageActions} from './on-page-actions';

vi.mock('@/common/composables/useGlobalSidebar', () => ({
  useGlobalSidebar: () => ({
    sidebar: reactive({visibility: 'visible'}),
    toggle: () => {},
  }),
}));

describe('createPageActionsProvider', () => {
  it('finds the page’s actions by their labels and keywords', async () => {
    const provider = createPageActionsProvider(() => [
      {id: 'switch-de', label: 'Switch to German', href: '/admin?site=de'},
      {id: 'nav', label: 'Collapse the global navigation', keywords: 'sidebar'},
    ]);

    expect((await provider.search!('switch')).map(({id}) => id)).toEqual([
      'switch-de',
    ]);
    expect((await provider.search!('sidebar')).map(({id}) => id)).toEqual([
      'nav',
    ]);
    expect(await provider.search!('publish')).toEqual([]);
  });

  it('leaves out actions whose labels only have the query’s letters in order', async () => {
    const provider = createPageActionsProvider(() => [
      {id: 'discard', label: 'Discard changes'},
    ]);

    expect(await provider.search!('caches')).toEqual([]);
  });
});

describe('onPageActions', () => {
  const cleanups: Array<() => void> = [];

  afterEach(() => {
    cleanups.splice(0).forEach((cleanup) => cleanup());
    document.body.innerHTML = '';
  });

  function action(id: string): CommandPaletteItem | undefined {
    return onPageActions([]).find((item) => item.id === id);
  }

  it('shows the global navigation’s shortcut while it works', () => {
    let available = true;
    cleanups.push(
      registerShortcut('Mod+[Backslash]', () => {}, {
        description: 'Collapse or expand the global navigation',
        isAvailable: () => available,
      }).unregister
    );

    expect(action('toggle-global-navigation')?.shortcut).toBe(
      'Mod+[Backslash]'
    );

    available = false;

    expect(action('toggle-global-navigation')?.shortcut).toBeNull();
  });

  it('goes to the messages while there are any, showing the shortcut', async () => {
    expect(action('go-to-messages')).toBeUndefined();

    document.body.innerHTML = '<cp-messages tabindex="-1"></cp-messages>';
    document.documentElement.setAttribute('data-cp-messages', '');
    cleanups.push(() =>
      document.documentElement.removeAttribute('data-cp-messages')
    );
    cleanups.push(
      registerShortcut('Alt+Shift+[KeyM]', () => {}, {
        description: 'Go to messages',
      }).unregister
    );

    const item = action('go-to-messages')!;
    expect(item.label).toBe('Go to messages');
    expect(item.shortcut).toBe('Alt+Shift+[KeyM]');
    await item.run!();
    expect(document.activeElement).toBe(document.querySelector('cp-messages'));
  });

  it('shows the sidebar’s shortcut only when it’s registered', () => {
    document.body.innerHTML = `
      <div class="details-panels__rail">
        <button class="details-panels__trigger" aria-expanded="true">Info</button>
      </div>`;

    expect(action('toggle-sidebar')?.shortcut).toBeNull();

    cleanups.push(
      registerShortcut('Mod+Shift+[Backslash]', () => {}, {
        description: 'Collapse or expand the sidebar',
      }).unregister
    );

    expect(action('toggle-sidebar')?.shortcut).toBe('Mod+Shift+[Backslash]');
  });

  it('lists the items in submenus, except in hidden or disabled ones', async () => {
    document.body.innerHTML = `
      <div data-command-palette-actions>
        <craft-action-menu submenu>
          <craft-action-item slot="invoker" submenu>Media</craft-action-item>
          <div slot="content">
            <craft-action-item>Image</craft-action-item>
            <craft-action-menu submenu disabled>
              <craft-action-item slot="invoker" submenu>Embeds</craft-action-item>
              <div slot="content"><craft-action-item>Video</craft-action-item></div>
            </craft-action-menu>
          </div>
        </craft-action-menu>
        <craft-action-menu submenu hidden>
          <craft-action-item slot="invoker" submenu>Layout</craft-action-item>
          <div slot="content"><craft-action-item>Columns</craft-action-item></div>
        </craft-action-menu>
      </div>`;
    await customElements.whenDefined('craft-action-item');

    const items = onPageActions([])
      .filter((item) => item.id.startsWith('page-action-'))
      .map(({label, description}) => [label, description]);

    // Named by its submenu, which says what choosing it does.
    expect(items).toEqual([['Image', 'Media']]);
  });

  it('carries over the shortcut a page menu item shows', async () => {
    document.body.innerHTML = `
      <div data-command-palette-actions>
        <craft-action-item shortcut='{"key":"S","shift":true}'>Save and add another</craft-action-item>
        <craft-action-item>Copy URL</craft-action-item>
      </div>`;
    await customElements.whenDefined('craft-action-item');

    const items = onPageActions([]).filter((item) =>
      item.id.startsWith('page-action-')
    );

    expect(items.map(({label, shortcut}) => [label, shortcut])).toEqual([
      ['Save and add another', 'Mod+Shift+S'],
      ['Copy URL', null],
    ]);
  });
});
