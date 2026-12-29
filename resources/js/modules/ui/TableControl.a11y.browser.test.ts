import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {createApp, h, nextTick, ref, type App, type Ref} from 'vue';
import '../../../css/cp.css';
import {createCpComponentRegistry} from '@/bootstrap/components';
import UiRenderer from './UiRenderer.vue';
import {registerUiComponents} from './register';
import type {UiNodePayload, UiPayload, UiProperties} from './types';

/**
 * Each editable table cell must be named after its column header and row
 * (WCAG 4.1.2), and tables sharing column keys must not label each other's
 * inputs. Runs in Chromium so the names are the browser's own.
 */

const columns = {
  title: {heading: 'Title', type: 'singleline'},
  enabled: {heading: 'Enabled', type: 'lightswitch'},
  homepage: {heading: 'Homepage', type: 'checkbox'},
  destination: {
    heading: 'Route To',
    type: 'template',
    options: [
      {label: 'news/_entry.twig', value: 'news/_entry.twig'},
      {
        label: 'App\\Http\\Controllers\\PageController@show',
        value: 'App\\Http\\Controllers\\PageController@show',
      },
    ],
  },
};

const cellControls: Array<[string, string, string, string, UiProperties?]> = [
  ['title', 'Title', 'Text', 'craft:text'],
  ['enabled', 'Enabled', 'Lightswitch', 'craft:lightswitch'],
  ['homepage', 'Homepage', 'Checkbox', 'craft:checkbox'],
  [
    'destination',
    'Route To',
    'Combobox',
    'craft:combobox',
    {options: columns.destination.options, showAllOnEmpty: true},
  ],
];

function cells(scope: string[], deltaGroup: string[]): UiNodePayload[] {
  return cellControls.map(([key, label, type, component, props]) => ({
    type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
    component: 'craft:field',
    props: {label, labelSrOnly: true},
    control: {
      type: `CraftCms\\Cms\\Ui\\Controls\\${type}`,
      component,
      props: props ?? {},
      path: [...scope, key],
      mode: 'editable',
      deltaGroup,
    },
  }));
}

function table(path: string, rowKeys: string[]): UiNodePayload {
  return {
    type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
    component: 'craft:field',
    props: {},
    control: {
      type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
      component: 'craft:table',
      nestsUis: true,
      path: [path],
      deltaGroup: [path],
      mode: 'editable',
      props: {
        columns,
        keyed: true,
        defaultValues: row,
        rowTemplate: {scope: [], refreshable: false, nodes: cells([], [path])},
      },
      uis: rowKeys.map((key) => ({
        scope: [path, key],
        refreshable: false,
        nodes: cells([path, key], [path]),
      })),
    },
  };
}

const row = {
  title: 'Craft',
  enabled: true,
  homepage: false,
  destination: '',
};

// Two tables with the same column keys, the way the section form has them.
const payload: UiPayload = {
  scope: [],
  refreshable: false,
  globalErrors: [],
  errors: [],
  values: {
    sites: {default: row, other: row},
    previewTargets: {default: row},
  },
  nodes: [
    table('sites', ['default', 'other']),
    table('previewTargets', ['default']),
  ],
};

let app: App | null = null;
let host: HTMLElement | null = null;

beforeEach(() => {
  vi.stubGlobal(
    'fetch',
    vi.fn().mockResolvedValue(new Response('<svg></svg>'))
  );
});

afterEach(() => {
  app?.unmount();
  app = null;
  host?.remove();
  host = null;
  vi.unstubAllGlobals();
});

async function mount(
  source: UiPayload = payload,
  errors?: Ref<UiPayload['errors']>
): Promise<HTMLElement> {
  host = document.createElement('div');
  document.body.append(host);
  app = createApp({
    render: () => h(UiRenderer, {payload: source, errors: errors?.value}),
  });
  const registry = createCpComponentRegistry();
  registerUiComponents(registry);
  registry.install(app);
  app.mount(host);
  // The table control renders once its chunk loads.
  await vi.dynamicImportSettled();
  await nextTick();

  for (const element of host.querySelectorAll('*')) {
    if ('updateComplete' in element) {
      await (element as {updateComplete: Promise<unknown>}).updateComplete;
    }
  }
  await nextTick();

  return host;
}

const roles: Record<string, 'textbox' | 'switch' | 'checkbox' | 'combobox'> = {
  Title: 'textbox',
  Enabled: 'switch',
  Homepage: 'checkbox',
  'Route To': 'combobox',
};

it('names each cell after its column header and row', async () => {
  await mount();

  // Row 1 appears in both tables, row 2 only in the first.
  const expected = Object.entries(roles).flatMap(
    ([heading, role]): Array<[role: string, name: string, count: number]> => [
      [role, `${heading}, row 1`, 2],
      [role, `${heading}, row 2`, 1],
    ]
  );

  for (const [role, name, count] of expected) {
    const matches = page
      .getByRole(role as (typeof roles)[string], {name, exact: true})
      .elements();

    expect.soft(matches, `${role} "${name}"`).toHaveLength(count);
  }
});

it('names each row after its heading column value when it has one', async () => {
  const openingTime = (scope: string[]): UiNodePayload[] => [
    {
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: 'Opening Time', labelSrOnly: true},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
        component: 'craft:text',
        props: {},
        path: [...scope, 'open'],
        mode: 'editable',
        deltaGroup: ['hours'],
      },
    },
  ];

  await mount({
    scope: [],
    refreshable: false,
    globalErrors: [],
    errors: [],
    values: {
      hours: {
        wed: {day: 'Wednesday', open: '09:00'},
        thu: {day: '  ', open: '10:00'},
      },
    },
    nodes: [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
          component: 'craft:table',
          nestsUis: true,
          path: ['hours'],
          deltaGroup: ['hours'],
          mode: 'editable',
          props: {
            columns: {
              day: {heading: 'Day', type: 'heading'},
              open: {heading: 'Opening Time', type: 'singleline'},
            },
            keyed: true,
            allowReorder: true,
            allowDelete: true,
            rowTemplate: {
              scope: [],
              refreshable: false,
              nodes: openingTime([]),
            },
          },
          uis: ['wed', 'thu'].map((key) => ({
            scope: ['hours', key],
            refreshable: false,
            nodes: openingTime(['hours', key]),
          })),
        },
      },
    ],
  });

  for (const [role, name] of [
    ['textbox', 'Opening Time, Wednesday'],
    ['textbox', 'Opening Time, row 2'],
    ['button', 'Reorder Wednesday'],
    ['button', 'Reorder row 2'],
    ['button', 'Delete Wednesday'],
    ['button', 'Delete row 2'],
  ] as const) {
    expect
      .soft(page.getByRole(role, {name, exact: true}).elements(), name)
      .toHaveLength(1);
  }
});

it('shows each cell’s column heading above its control only in narrow tables', async () => {
  await page.viewport(390, 720);
  const root = await mount();
  const table = root.querySelector('table')!;
  const cellsWithControls = [
    ...table.querySelectorAll<HTMLElement>('tbody tr:first-child td'),
  ].filter((cell) => cell.querySelector('craft-field'));
  expect(cellsWithControls).toHaveLength(Object.keys(roles).length);

  const painted = (element: Element): boolean => {
    const box = element.getBoundingClientRect();
    const hit = document.elementFromPoint(
      box.left + box.width / 2,
      box.top + box.height / 2
    );
    return box.width > 1 && hit !== null && element.contains(hit);
  };

  expect(table.querySelector('thead')!.getBoundingClientRect().height).toBe(0);
  for (const cell of cellsWithControls) {
    const heading = cell.querySelector(
      'craft-field > [slot="label"] > [aria-hidden="true"]'
    )!;
    const control = cell.querySelector('craft-field > [slot="input"]')!;
    expect
      .soft(heading.textContent)
      .toBe(columns[cell.dataset.column as keyof typeof columns].heading);
    expect.soft(painted(heading), heading.textContent!).toBe(true);
    expect
      .soft(heading.getBoundingClientRect().bottom, heading.textContent!)
      .toBeLessThanOrEqual(control.getBoundingClientRect().top);
  }

  await page.viewport(1024, 720);
  await nextTick();
  expect(
    table.querySelector('thead')!.getBoundingClientRect().height
  ).toBeGreaterThan(0);
  for (const cell of cellsWithControls) {
    const heading = cell.querySelector(
      'craft-field > [slot="label"] > [aria-hidden="true"]'
    )!;
    expect.soft(painted(heading), heading.textContent!).toBe(false);
  }
});

it('stacks by the table’s own width, not the viewport’s', async () => {
  await page.viewport(1024, 720);
  const root = await mount();
  const thead = root.querySelector('thead')!;
  expect(thead.getBoundingClientRect().height).toBeGreaterThan(0);

  root.style.width = '390px';
  await vi.waitFor(() => expect(thead.getBoundingClientRect().height).toBe(0));

  root.style.width = '';
  await vi.waitFor(() =>
    expect(thead.getBoundingClientRect().height).toBeGreaterThan(0)
  );
});

it('labels a column without a heading “Value” only in narrow tables', async () => {
  const untitled = (scope: string[]): UiNodePayload[] => [
    {
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: '', labelSrOnly: true},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
        component: 'craft:text',
        props: {},
        path: [...scope, 'col1'],
        mode: 'editable',
        deltaGroup: ['untitled'],
      },
    },
  ];
  await page.viewport(1024, 720);
  const root = await mount({
    scope: [],
    refreshable: false,
    globalErrors: [],
    errors: [],
    values: {untitled: [{col1: 'a'}]},
    nodes: [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
          component: 'craft:table',
          nestsUis: true,
          path: ['untitled'],
          deltaGroup: ['untitled'],
          mode: 'editable',
          props: {
            columns: {col1: {heading: '', type: 'singleline'}},
            rowTemplate: {scope: [], refreshable: false, nodes: untitled([])},
          },
          uis: [
            {
              scope: ['untitled', '0'],
              refreshable: false,
              nodes: untitled(['untitled', '0']),
            },
          ],
        },
      },
    ],
  });
  const visibleText = () =>
    [...root.querySelectorAll('tbody td [slot="label"] span')]
      .filter((span) => span.getBoundingClientRect().width > 1)
      .map((span) => span.textContent!.trim());

  expect(
    page.getByRole('textbox', {name: ', row 1', exact: true}).elements()
  ).toHaveLength(1);
  expect(visibleText()).toEqual([]);

  await page.viewport(390, 720);
  await nextTick();
  expect(
    page.getByRole('textbox', {name: 'Value, row 1', exact: true}).elements()
  ).toHaveLength(1);
  expect(visibleText()).toEqual(['Value']);
});

it('names each cell’s help button and keeps row focus on the inputs in narrow tables', async () => {
  const nameCell = (scope: string[]): UiNodePayload[] => [
    {
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: 'ID', labelSrOnly: true},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Hidden',
        component: 'craft:hidden',
        props: {},
        path: [...scope, 'id'],
        mode: 'editable',
        deltaGroup: ['info'],
      },
    },
    {
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: 'Name', labelSrOnly: true},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
        component: 'craft:text',
        props: {},
        path: [...scope, 'name'],
        mode: 'editable',
        deltaGroup: ['info'],
      },
    },
  ];
  await page.viewport(390, 720);
  const root = await mount({
    scope: [],
    refreshable: false,
    globalErrors: [],
    errors: [],
    values: {
      info: [
        {id: '1', name: 'Alpha'},
        {id: '2', name: 'Beta'},
      ],
    },
    nodes: [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
          component: 'craft:table',
          nestsUis: true,
          path: ['info'],
          deltaGroup: ['info'],
          mode: 'editable',
          props: {
            columns: {
              id: {heading: 'ID', type: 'hidden'},
              name: {
                heading: 'Name',
                type: 'singleline',
                infoHtml: '<p>What it’s called.</p>',
              },
            },
            allowAdd: true,
            rowTemplate: {scope: [], refreshable: false, nodes: nameCell([])},
          },
          uis: ['0', '1'].map((index) => ({
            scope: ['info', index],
            refreshable: false,
            nodes: nameCell(['info', index]),
          })),
        },
      },
    ],
  });

  for (const name of [
    'More info about Name, row 1',
    'More info about Name, row 2',
  ]) {
    expect
      .soft(page.getByRole('button', {name, exact: true}).elements(), name)
      .toHaveLength(1);
  }

  const input = (row: number) =>
    page
      .getByRole('textbox', {name: `Name, row ${row}`, exact: true})
      .element();
  const rowsBefore = root.querySelectorAll('tbody tr').length;

  (input(1) as HTMLElement).focus();
  await userEvent.keyboard('{Enter}');
  await vi.waitFor(() => expect(document.activeElement).toBe(input(2)));

  const icon = root.querySelectorAll('tbody craft-info-icon')[1]!;
  (icon.shadowRoot!.querySelector('craft-button') as HTMLElement).focus();
  await userEvent.keyboard('{Enter}');
  await nextTick();
  expect(root.querySelectorAll('tbody tr')).toHaveLength(rowsBefore);
  expect(icon.contains(document.activeElement)).toBe(true);
  await userEvent.keyboard('{Escape}');

  (root.querySelector('[data-add-row]') as HTMLElement).click();
  await vi.waitFor(() => expect(document.activeElement).toBe(input(3)));
});

it('labels inputs from their own table when tables share column keys', async () => {
  const root = await mount();
  const tables = [...root.querySelectorAll('table')];
  expect(tables).toHaveLength(2);

  for (const tableElement of tables) {
    for (const element of tableElement.querySelectorAll('[aria-labelledby]')) {
      for (const id of element.getAttribute('aria-labelledby')!.split(/\s+/)) {
        const label = id ? document.getElementById(id) : null;

        if (label) {
          expect(
            tableElement.contains(label),
            `#${id} labels an input in another table`
          ).toBe(true);
        }
      }
    }
  }

  const ids = [...root.querySelectorAll('[id]')].map((element) => element.id);
  expect(ids.length).toBe(new Set(ids).size);
});

/** Draws the Title column as Table fields draw single-line text columns. */
/** Controls that big tables preview, swapped in for the title and destination cells. */
const previewedControls: Record<
  string,
  Pick<NonNullable<UiNodePayload['control']>, 'type' | 'component' | 'props'>
> = {
  title: {
    type: 'CraftCms\\Cms\\Ui\\Controls\\Textarea',
    component: 'craft:textarea',
    props: {rows: 1, singleLine: true},
  },
  destination: {
    type: 'CraftCms\\Cms\\Ui\\Controls\\Number',
    component: 'craft:number',
    props: {inputType: 'number'},
  },
};

function withPreviewedCells(node: UiNodePayload): UiNodePayload {
  const control = node.control;
  return {
    ...node,
    control: control && {
      ...control,
      ...previewedControls[String(control.path.at(-1))],
      ...(control.component === 'craft:table'
        ? {
            props: {
              ...control.props,
              rowTemplate: {
                ...(control.props.rowTemplate as {nodes: UiNodePayload[]}),
                nodes: (
                  control.props.rowTemplate as {nodes: UiNodePayload[]}
                ).nodes.map(withPreviewedCells),
              },
            },
          }
        : {}),
      uis: control.uis?.map((ui) => ({
        ...ui,
        nodes: ui.nodes.map(withPreviewedCells),
      })),
    },
  };
}

it('draws big tables’ text and number cells as named inputs that become their controls when focused', async () => {
  const keys = Array.from({length: 70}, (_, index) => `row${index}`);
  const root = await mount({
    scope: [],
    refreshable: false,
    globalErrors: [],
    errors: [],
    values: {
      sites: Object.fromEntries(
        keys.map((key) => [key, {...row, destination: 7}])
      ),
    },
    nodes: [withPreviewedCells(table('sites', keys))],
  });

  const preview = page
    .getByRole('textbox', {name: 'Title, row 3', exact: true})
    .element() as HTMLTextAreaElement;
  expect(preview.closest('td > craft-field')).toBeNull();
  expect(preview.value).toBe('Craft');
  expect(preview.name).toBe('sites[row2][title]');
  expect(
    page.getByRole('switch', {name: 'Enabled, row 3', exact: true}).elements()
  ).toHaveLength(1);

  preview.focus();
  preview.value = 'Craft\n!';
  preview.dispatchEvent(new Event('input', {bubbles: true}));
  await vi.waitFor(() => {
    expect(document.activeElement?.closest('td > craft-field')).not.toBeNull();
  });
  const control = document.activeElement as HTMLTextAreaElement;
  expect(
    page.getByRole('textbox', {name: 'Title, row 3', exact: true}).element()
  ).toBe(control);
  expect(root.querySelectorAll('.cp-table-cell-preview')).toHaveLength(139);

  expect(control.value).toBe('Craft !');

  await userEvent.keyboard(' CMS');
  expect(control.value).toBe('Craft ! CMS');

  const numberPreview = page
    .getByRole('spinbutton', {name: 'Route To, row 4', exact: true})
    .element() as HTMLInputElement;
  expect(numberPreview.closest('td > craft-field')).toBeNull();
  expect(numberPreview.value).toBe('7');
  expect(numberPreview.name).toBe('sites[row3][destination]');

  numberPreview.focus();
  numberPreview.value = '12';
  numberPreview.dispatchEvent(new Event('input', {bubbles: true}));
  await vi.waitFor(() => {
    expect(document.activeElement?.closest('td > craft-field')).not.toBeNull();
  });
  const numberControl = document.activeElement as HTMLInputElement;
  expect(
    page
      .getByRole('spinbutton', {name: 'Route To, row 4', exact: true})
      .element()
  ).toBe(numberControl);
  expect(numberControl.value).toBe('12');

  await userEvent.keyboard('5');
  expect(numberControl.value).toBe('125');
});

it('keeps a big table’s focused cell control when its error clears', async () => {
  const keys = Array.from({length: 70}, (_, index) => `row${index}`);
  const errors = ref<UiPayload['errors']>([
    {path: ['sites', 'row2', 'title'], messages: ['Use a unique title.']},
  ]);
  await mount(
    {
      scope: [],
      refreshable: false,
      globalErrors: [],
      errors: [],
      values: {sites: Object.fromEntries(keys.map((key) => [key, row]))},
      nodes: [withPreviewedCells(table('sites', keys))],
    },
    errors
  );

  const control = page
    .getByRole('textbox', {name: 'Title, row 3', exact: true})
    .element() as HTMLTextAreaElement;
  expect(control.closest('td > craft-field')).not.toBeNull();
  control.focus();

  errors.value = [];
  await nextTick();
  await nextTick();
  expect(control.isConnected).toBe(true);
  expect(document.activeElement).toBe(control);
});

it('keeps focus on a big stacked table’s help buttons', async () => {
  const keys = Array.from({length: 70}, (_, index) => `row${index}`);
  const node = withPreviewedCells(table('sites', keys));
  node.control!.props.columns = {
    ...columns,
    title: {...columns.title, infoHtml: '<p>What it’s called.</p>'},
  };
  const root = await mount({
    scope: [],
    refreshable: false,
    globalErrors: [],
    errors: [],
    values: {sites: Object.fromEntries(keys.map((key) => [key, row]))},
    nodes: [node],
  });
  root.style.width = '20rem';

  const button = await vi.waitFor(() => {
    const button = page
      .getByRole('button', {name: 'More info about Title, row 3', exact: true})
      .element() as HTMLElement;
    expect(
      button.closest('td')?.querySelector('.cp-table-cell-preview')
    ).not.toBeNull();
    expect(button.checkVisibility()).toBe(true);
    return button;
  });
  button.focus();
  expect(button.matches(':focus')).toBe(true);
  await nextTick();
  await nextTick();
  expect(button.isConnected).toBe(true);
  expect(button.matches(':focus')).toBe(true);
});
