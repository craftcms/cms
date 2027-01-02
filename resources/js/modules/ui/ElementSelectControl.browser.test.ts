import '../../../css/cp.css';
import '@craftcms/ui/components/action-menu/action-menu';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/card/card';
import '@craftcms/ui/components/checkbox/checkbox';
import '@craftcms/ui/components/chip/chip';
import '@craftcms/ui/components/reorder-button/reorder-button';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, ref, type App} from 'vue';
import {ConfigService} from '@craftcms/ui/services/Config';
import {expectOwnTarget} from '@/test/expect-own-target';
import type {UiControlPayload} from './types';
import ElementSelectControl from './ElementSelectControl.vue';

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/ui')>()),
  actionClient: {post: async () => ({data: {elements: []}})},
}));

if (!customElements.get('craft-element-select-input')) {
  customElements.define(
    'craft-element-select-input',
    class extends HTMLElement {}
  );
}

let app: App | undefined;

beforeEach(() => {
  // A real icon's viewBox, so the stub sizes like one instead of spilling
  // over the buttons beside it at the default 300×150.
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response('<svg viewBox="0 0 16 16"></svg>'))
  );
  vi.stubGlobal('Craft', {siteId: 1});
  ConfigService.getInstance().initialize({
    elementTypeNames: {
      'CraftCms\\Cms\\Elements\\Entry': [
        'Entry',
        'Entries',
        'entry',
        'entries',
      ],
    },
  });
});

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  vi.unstubAllGlobals();
  ConfigService.resetInstance();
});

async function mount(
  viewMode: 'cards' | 'thumbs',
  ids: number[],
  value = ref(ids)
) {
  const container = document.createElement('div');
  container.style.width = '380px';
  document.body.append(container);
  app = createApp({
    render: () =>
      h(ElementSelectControl, {
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\ElementSelect',
          component: 'craft:element-select',
          props: {
            elementType: 'CraftCms\\Cms\\Elements\\Entry',
            elementDisplayName: 'entry',
            elementPluralDisplayName: 'entries',
            customElement: 'craft-element-select-input',
            elements: ids.map((id) => ({
              id,
              label: `Entry ${id}`,
              canEdit: true,
              cardHeaderHtml: `Entry ${id}`,
            })),
            sources: null,
            criteria: {},
            selectionLabel: 'Add an entry',
            limit: null,
            showSiteMenu: false,
            viewMode,
          },
          path: ['related'],
          mode: 'editable',
          deltaGroup: ['related'],
        } as UiControlPayload<any>,
        value: value.value,
        editable: true,
      }),
  });
  app.mount(container);
  await vi.dynamicImportSettled();
  await nextTick();
  await customElements.whenDefined('craft-action-menu');
  await new Promise(requestAnimationFrame);

  return container;
}

async function settle(): Promise<void> {
  await nextTick();
  await new Promise(requestAnimationFrame);
}

/**
 * The boxes a pointer has to hit in an element's header: the edit button, the
 * action menu's invoker, and the drag handle's button.
 */
async function headerTargets(item: Element): Promise<Element[]> {
  const reorder = item.querySelector('craft-reorder-button');
  await (reorder as any)?.updateComplete;
  const reorderButton = reorder?.shadowRoot?.querySelector('craft-button');

  return [
    item.querySelector('craft-button[aria-label^="Edit"]'),
    item.querySelector('craft-action-menu craft-button[slot="invoker"]'),
    reorderButton,
  ].filter(
    (target): target is Element => target !== null && target !== undefined
  );
}

describe('ElementSelectControl', () => {
  // WCAG 2.5.8: the action menu's invoker used to be flush on every side, so it
  // covered part of the edit button and the drag handle beside it.
  it.each([
    ['cards', [5, 6], 3],
    ['cards', [5], 2],
    ['thumbs', [5, 6], 2],
    ['thumbs', [5], 1],
  ] as const)(
    'gives each header button in %s view (%j) a target of its own',
    async (viewMode, ids, count) => {
      const root = await mount(viewMode, [...ids]);
      const items = root.querySelectorAll('.elements-stage li');

      for (const item of items) {
        const targets = await headerTargets(item);
        expect(targets).toHaveLength(count);
        targets.forEach((target) => expectOwnTarget(target));
      }
    }
  );

  it.each(['cards', 'thumbs'] as const)(
    'keeps the first %s header’s buttons apart once a second relation adds a drag handle',
    async (viewMode) => {
      const value = ref([5]);
      const root = await mount(viewMode, [5, 6], value);

      value.value = [5, 6];
      await settle();

      const first = root.querySelector('.elements-stage li')!;
      const targets = await headerTargets(first);
      expect(targets).toHaveLength(viewMode === 'cards' ? 3 : 2);
      targets.forEach((target) => expectOwnTarget(target));
    }
  );
});
