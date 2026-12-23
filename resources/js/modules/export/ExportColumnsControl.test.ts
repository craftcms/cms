import {createApp, h, nextTick, type App} from 'vue';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {createCpComponentRegistry} from '@/bootstrap/components';
import UiRenderer from '@/modules/ui/UiRenderer.vue';
import {registerUiComponents} from '@/modules/ui/register';
import type {UiPayload, UiValues} from '@/modules/ui/types';
import {
  openNestedColumns,
  type OpenNestedColumnsOptions,
} from './nested-columns-slideout';

const slideout = vi.hoisted(() => ({
  options: undefined as OpenNestedColumnsOptions | undefined,
}));

vi.mock('./nested-columns-slideout', () => ({
  openNestedColumns: vi.fn(async (options: OpenNestedColumnsOptions) => {
    slideout.options = options;
    return true;
  }),
}));

let app: App | undefined;
let form: HTMLFormElement;

afterEach(() => {
  app?.unmount();
  form?.remove();
  slideout.options = undefined;
  vi.mocked(openNestedColumns).mockClear();
});

async function settle() {
  await vi.dynamicImportSettled();
  await nextTick();
  for (const element of document.body.querySelectorAll('*')) {
    if ('updateComplete' in element) await element.updateComplete;
  }
  await nextTick();
}

function payload(
  values: UiValues,
  serverRows: string[],
  options: UiValues
): UiPayload {
  return {
    scope: [],
    refreshable: true,
    values,
    errors: [],
    globalErrors: [],
    nodes: [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Columns'},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\ExportColumns',
          component: 'craft:export-columns',
          mode: 'editable',
          path: ['columns'],
          deltaGroup: ['columns'],
          props: {
            columns: {column: {heading: 'Column', type: 'heading'}},
            keyed: true,
            nestedRows: {contacts: 'Contacts fields'},
            nestedUrl: '/actions/export/nested-columns',
            nestedRequest: {type: 'Entries', settings: [], path: []},
            ...options,
          },
          uis: serverRows.map((key) => ({
            scope: ['columns', key],
            refreshable: true,
            nodes: [],
          })),
        },
      },
    ],
  };
}

async function mount(
  values: UiValues,
  serverRows: string[],
  onMutation?: (values: UiValues) => void,
  options: UiValues = {}
): Promise<void> {
  form = document.createElement('form');
  const host = document.createElement('div');
  form.append(host);
  document.body.append(form);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: payload(values, serverRows, options),
        'onUpdate:mutation': onMutation,
      }),
  });
  const registry = createCpComponentRegistry();
  registerUiComponents(registry);
  registry.install(app);
  app.mount(host);
  await settle();
}

function nestedInputs(): Record<string, string> {
  return Object.fromEntries(
    [
      ...form.querySelectorAll<HTMLInputElement>(
        'input[type="hidden"][name^="columns[contacts][nested]"]'
      ),
    ].map((input) => [input.name, input.value])
  );
}

describe('Export columns', () => {
  it('filters the table without changing which columns the form exports', async () => {
    const columns = {
      id: {column: 'ID', include: true},
      title: {column: 'Title', include: false},
      notes: {
        column: 'Notes',
        include: true,
        layouts: {article: {mask: 'hash'}},
      },
    };
    await mount({columns}, Object.keys(columns), undefined, {
      allowReorder: true,
      columns: {
        column: {heading: 'Column', type: 'heading'},
        include: {heading: 'Include', type: 'checkbox'},
      },
      layouts: {
        owner: 'entry type',
        allLabel: 'All entry types',
        names: [
          {label: 'News', value: 'news'},
          {label: 'Article', value: 'article'},
        ],
      },
      layoutRows: {notes: {layouts: ['article']}},
    });
    const filter = form.querySelector('select')!;
    const visible = () =>
      form.querySelectorAll('tbody tr:not([hidden])').length;
    expect(visible()).toBe(3);
    expect(form.querySelector('craft-reorder-button')).not.toBeNull();
    filter.value = 'news';
    filter.dispatchEvent(new Event('change', {bubbles: true}));
    await settle();
    expect(visible()).toBe(2);
    expect(form.querySelector('craft-reorder-button')).toBeNull();
    expect(
      new FormData(form).get('columns[notes][layouts][article][mask]')
    ).toBe('hash');
    expect(form.textContent).toContain('All 2 columns are still exported');
    form.querySelector<HTMLElement>('[role=status] + craft-button')!.click();
    await settle();
    expect(document.activeElement).toBe(filter);
    expect(visible()).toBe(3);
  });

  it('submits each column’s nested fields with the form, as its slideout applies them', async () => {
    await mount(
      {
        columns: {
          title: {column: 'Title'},
          contacts: {
            column: 'Contacts',
            nested: {
              contact: {columnMode: 'chosen', columns: [{key: 'phone'}]},
            },
          },
        },
      },
      ['title', 'contacts']
    );

    expect(nestedInputs()).toEqual({
      'columns[contacts][nested][contact][columnMode]': 'chosen',
      'columns[contacts][nested][contact][columns][0][key]': 'phone',
    });
    expect(
      form.querySelector('craft-button[aria-label^="Choose fields for Title"]')
    ).toBeNull();

    form
      .querySelector<HTMLElement>(
        'craft-button[aria-label="Choose fields for Contacts"]'
      )!
      .click();
    await vi.waitFor(() => expect(slideout.options).toBeDefined());

    expect(slideout.options!.request).toEqual({
      type: 'Entries',
      settings: [],
      path: ['contacts'],
    });
    expect(slideout.options!.nested).toEqual({
      contact: {columnMode: 'chosen', columns: [{key: 'phone'}]},
    });

    slideout.options!.apply({
      contact: {
        columnMode: 'all',
        columns: [{key: 'phone', mask: 'hash'}],
      },
    });
    await settle();

    expect(nestedInputs()).toEqual({
      'columns[contacts][nested][contact][columnMode]': 'all',
      'columns[contacts][nested][contact][columns][0][key]': 'phone',
      'columns[contacts][nested][contact][columns][0][mask]': 'hash',
    });
  });

  it('drops the rows of columns the source no longer has', async () => {
    const onMutation = vi.fn();
    await mount(
      {
        columns: {
          title: {column: 'Title'},
          oldField: {column: 'Old Field'},
          contacts: {column: 'Contacts'},
        },
      },
      ['title', 'contacts'],
      onMutation
    );

    expect(form.textContent).not.toContain('Old Field');
    expect(onMutation).toHaveBeenLastCalledWith(
      expect.objectContaining({
        columns: {title: {column: 'Title'}, contacts: {column: 'Contacts'}},
      }),
      expect.anything()
    );
  });
});
