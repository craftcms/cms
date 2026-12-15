import {createApp, h, nextTick, reactive} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {openActionMenus} from '@/test/action-menus';
import {stubUiRenderer} from './renderer/context.test-support';
import ActionMenuNode from './ActionMenuNode.vue';
import ElementSitesControl from './ElementSitesControl.vue';
import FieldNode from './FieldNode.vue';
import type {UiChange, UiNodePayload, UiValues} from './types';

function statusAction(enabled: boolean) {
  return {
    type: 'button',
    label: enabled ? 'Enable for all sites' : 'Disable for all sites',
    action: {
      type: 'event',
      name: 'craft:set-element-site-statuses',
      detail: {enabled},
    },
  };
}

/** The Sites field `HasControlPanelUI::sitesNodes()` sends. */
function sitesNode(
  sites: number[],
  additionalSites: number[] = []
): UiNodePayload {
  return {
    type: 'Field',
    component: 'craft:field',
    props: {label: 'Sites', fieldset: true},
    control: {
      type: 'ElementSites',
      component: 'craft:element-sites',
      path: ['enabledForSite'],
      deltaGroup: ['enabledForSite'],
      mode: 'editable',
      props: {
        sites: sites.map((id, i) => ({
          id,
          name: `Site ${id}`,
          url: null,
          current: i === 0,
          removable: false,
        })),
        additionalSites: additionalSites.map((id) => ({
          id,
          name: `Site ${id}`,
          enabledByDefault: true,
        })),
        withStatuses: true,
        deleteParams: null,
      },
    },
    children: [
      {
        type: 'ActionMenu',
        component: 'craft:action-menu',
        uid: 'element-sites:status-actions',
        props: {
          label: 'Actions',
          items: [statusAction(true), statusAction(false)],
        },
      },
    ],
  } as UiNodePayload;
}

describe('ElementSitesControl', () => {
  let app: ReturnType<typeof createApp>;
  let container: HTMLElement;

  beforeEach(() => {
    vi.stubGlobal('Craft', {systemUid: 'test', cp: {}});
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<svg></svg>'))
    );
    container = document.createElement('div');
    document.body.append(container);
  });

  afterEach(() => {
    app?.unmount();
    container.remove();
    vi.unstubAllGlobals();
  });

  function mount(values: UiValues, node: UiNodePayload) {
    app = createApp({
      setup() {
        return () =>
          h(FieldNode, {
            node,
            values,
            errors: [],
            touchedPaths: new Set<string>(),
            scope: [],
            refreshable: false,
            onChange: (_change: UiChange) => {},
          });
      },
    });
    app.component('craft:element-sites', ElementSitesControl);
    app.component('craft:action-menu', ActionMenuNode);
    app.provide(...stubUiRenderer(values));
    app.mount(container);
  }

  function menu(): Element | null {
    return container.querySelector('craft-field craft-action-menu');
  }

  /** The status actions' labels, with whether each is disabled. */
  function statusActions(): Record<string, boolean> {
    openActionMenus(container);

    return Object.fromEntries(
      [...container.querySelectorAll<HTMLElement>('craft-action-item')]
        .filter((item) => !item.hidden)
        .map((item) => [
          item.textContent!.trim(),
          Boolean((item as HTMLElement & {disabled?: boolean}).disabled),
        ])
    );
  }

  function statusSwitches(): boolean[] {
    return [
      ...container.querySelectorAll<HTMLElement & {checked: boolean}>(
        'craft-switch'
      ),
    ].map((el) => el.checked);
  }

  function choose(label: string): void {
    [...container.querySelectorAll<HTMLElement>('craft-action-item')]
      .find((item) => item.textContent!.trim() === label)!
      .click();
  }

  it('enables or disables every site, disabling the action that would change nothing', async () => {
    const values = reactive<UiValues>({
      enabledForSite: {1: true, 2: false, 3: true},
    });
    mount(values, sitesNode([1, 2, 3]));

    await vi.waitFor(() =>
      expect(statusActions()).toEqual({
        'Enable for all sites': false,
        'Disable for all sites': false,
      })
    );

    choose('Enable for all sites');
    await nextTick();

    expect(values.enabledForSite).toEqual({1: true, 2: true, 3: true});
    await vi.waitFor(() =>
      expect(statusActions()).toEqual({
        'Enable for all sites': true,
        'Disable for all sites': false,
      })
    );
    expect(statusSwitches()).toEqual([true, true, true]);

    choose('Disable for all sites');
    await nextTick();

    expect(values.enabledForSite).toEqual({1: false, 2: false, 3: false});
    await vi.waitFor(() =>
      expect(statusActions()).toEqual({
        'Enable for all sites': false,
        'Disable for all sites': true,
      })
    );
    expect(statusSwitches()).toEqual([false, false, false]);
  });

  it('keeps the actions up to date as switches change', async () => {
    const values = reactive<UiValues>({enabledForSite: {1: true, 2: true}});
    mount(values, sitesNode([1, 2]));

    await vi.waitFor(() =>
      expect(statusActions()['Enable for all sites']).toBe(true)
    );

    const second = container.querySelectorAll<HTMLElement & {checked: boolean}>(
      'craft-switch'
    )[1]!;
    second.checked = false;
    second.dispatchEvent(new Event('change', {bubbles: true}));

    await vi.waitFor(() =>
      expect(statusActions()).toEqual({
        'Enable for all sites': false,
        'Disable for all sites': false,
      })
    );
  });

  it('hides the menu until the element has 2+ sites, and includes added sites', async () => {
    const values = reactive<UiValues>({enabledForSite: {1: false}});
    mount(values, sitesNode([1], [2]));
    await nextTick();

    expect(menu()).toBeNull();

    // Add the other site
    const select = container.querySelector('select')!;
    select.value = '2';
    select.dispatchEvent(new Event('change'));

    await vi.waitFor(() =>
      expect(statusActions()).toEqual({
        'Enable for all sites': false,
        'Disable for all sites': false,
      })
    );

    choose('Enable for all sites');
    await nextTick();

    expect(values.enabledForSite).toEqual({1: true, 2: true});
  });
});
