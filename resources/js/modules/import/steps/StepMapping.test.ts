import {createApp, nextTick} from 'vue';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {applySuggestions, cloneValues} from '@/modules/import/mapping/paths';
import {
  type MappingColumn,
  type MappingColumnEntry,
  type MappingValues,
  type ImportStep,
  type SuggestedMap,
  TEMPLATE_RULE,
} from '@/modules/import/mapping/types';
import StepMapping from './StepMapping.vue';

const state = vi.hoisted(() => ({
  layout: vi.fn(),
  openNested: vi.fn(),
  validateStep: vi.fn(),
  context: null as any,
}));

vi.mock('@/common/composables/useAppLayout', () => ({
  useAppLayout: (options: unknown) => {
    state.layout(options instanceof Function ? options() : options);
  },
}));

vi.mock('@/common/slideouts', () => ({
  useSlideout: () => null,
}));

vi.mock('@/modules/import/mapping/nested-mapping', () => ({
  openNestedMapping: state.openNested,
}));

vi.mock('./step-slideout', () => ({
  validateStep: state.validateStep,
}));

vi.mock('@/modules/ui/ElementSelectControl.vue', async () => {
  const {defineComponent, h} = await import('vue');

  return {
    default: defineComponent({
      emits: ['update:value'],
      setup(_, {emit}) {
        return () =>
          h('div', {
            class: 'element-select-stub',
            onPick: (event: CustomEvent<number[]>) =>
              emit('update:value', event.detail),
          });
      },
    }),
  };
});

vi.mock('@/modules/elements/element-presentations', () => ({
  useElementPresentations: () => ({
    get: (id: number) => (id === 7 ? {id, label: 'Ada Lovelace'} : undefined),
    seed: () => {},
    load: () => Promise.resolve(),
  }),
}));

vi.mock('./step-mapping', () => ({
  takeStepMappingContext: () => state.context,
}));

// The real element binds to its input once it's rendered, which happy-dom can't resolve, and
// it fails when a search removes its row before then, so a bare element stands in for it.
vi.mock('@craftcms/ui/components/text-expander/text-expander', async () => {
  const {LitElement} = await import('lit');
  class CraftTextExpander extends LitElement {
    triggers: unknown[] = [];
  }
  if (!customElements.get('craft-text-expander')) {
    customElements.define('craft-text-expander', CraftTextExpander);
  }

  return {default: CraftTextExpander};
});

// happy-dom has no `attachInternals()`, which the real element needs for form participation.
vi.mock('@craftcms/ui/components/button-group/button-group', async () => {
  const {LitElement} = await import('lit');
  class CraftButtonGroup extends LitElement {}
  if (!customElements.get('craft-button-group')) {
    customElements.define('craft-button-group', CraftButtonGroup);
  }

  return {default: CraftButtonGroup};
});

function col(
  overrides: Partial<MappingColumn> & {prefixedHandle: string}
): MappingColumn {
  return {
    handle: overrides.prefixedHandle,
    label: overrides.prefixedHandle,
    prefixedHandleAsArray: [overrides.prefixedHandle],
    prefixedHandleForMap: `map[${overrides.prefixedHandle}]`,
    prefixedHandleForMatchCriteria: `matchCriteria[${overrides.prefixedHandle}]`,
    prefixedHandleForClear: `clearableItems[${overrides.prefixedHandle}]`,
    isContainer: false,
    canBeMatchCriteria: false,
    canBeCleared: false,
    // as the server sends for a text field
    defaultValueInput: {type: 'text'},
    ...overrides,
  };
}

const title = col({prefixedHandle: 'title', canBeMatchCriteria: true});
const body = col({
  prefixedHandle: 'body',
  canBeMatchCriteria: true,
  canBeCleared: true,
});
const relation = col({prefixedHandle: 'author'});
// Mirrors the server, which flags a container as both matchable and clearable.
const outerMatrix = col({
  prefixedHandle: 'outerMatrix',
  isContainer: true,
  fieldUid: 'field-uid',
  canKeepMissingNestedElements: true,
  canBeMatchCriteria: true,
  canBeCleared: true,
});

const step: ImportStep = {
  uid: 'step-uid',
  type: 'CraftCms\\Cms\\Entry\\Import\\EntryImporter',
  source: 'people.csv',
  transformer: null,
  batchSize: null,
  enabled: true,
  settings: {},
};

function emptyValues(): MappingValues {
  return {
    map: {},
    matchCriteria: {},
    clearableItems: {},
    defaultValues: {},
    keepMissingNestedElements: {},
    fieldSettings: {},
    templates: {},
    matchMode: 'createAndUpdate',
  };
}

let applied: MappingValues | null;

const templateTextExpanderTriggers = [
  {
    trigger: '{',
    boundary: 'anywhere',
    label: 'Object Template Variables',
    options: [{label: 'Name', value: '{name}'}],
  },
];

function mount(
  destinationCols: MappingColumnEntry[],
  values: MappingValues = emptyValues(),
  suggestedMap: SuggestedMap = {},
  editable = true
) {
  state.context = {
    destinationCols,
    sourceDataCols: [
      {label: 'Please select', value: ''},
      {label: 'Use template', value: TEMPLATE_RULE},
      {label: 'Name', value: 'name', hint: 'Ada Lovelace'},
      {label: 'Email', value: 'email'},
      {label: 'Active', value: 'active', hint: 'false'},
      {label: 'Archived', value: 'archived', hint: '0'},
    ],
    templateTextExpanderTriggers,
    values,
    suggestedMap,
    editable,
    step,
    apply: (next: MappingValues) => (applied = next),
  };

  app = createApp(StepMapping, {contextId: 'ctx', title: 'Edit mapping'});
  app.config.compilerOptions.isCustomElement = (tag) => tag.includes('-');
  app.mount(container);
}

async function applyAsync(): Promise<MappingValues | null> {
  await state.layout.mock.calls.at(-1)![0].onSave();

  return applied;
}

function templateInput(): HTMLElement & {value?: string} {
  return cell('preview').querySelector(
    'craft-input'
  ) as unknown as HTMLElement & {
    value?: string;
  };
}

function typeTemplate(value: string): void {
  const host = templateInput();
  host.value = value;

  host.dispatchEvent(new Event('input', {bubbles: true}));
}

function apply(): MappingValues {
  state.layout.mock.calls.at(-1)![0].onSave();

  return applied!;
}

type ColumnId = 'incoming' | 'preview' | 'whenEmpty';

/** The first row's cell in a column. */
function cell(column: ColumnId): HTMLTableCellElement {
  return container.querySelector<HTMLTableCellElement>(
    `tbody .mapping-table__cell--${column}`
  )!;
}

function headers(): string[] {
  return [...container.querySelectorAll('thead th')].map((th) =>
    th.textContent!.trim()
  );
}

function modeRadios(): HTMLInputElement[] {
  return [
    ...container.querySelectorAll<HTMLInputElement>(
      '.matching-section input[type="radio"]'
    ),
  ];
}

function chooseMode(mode: string): void {
  const radio = modeRadios().find((input) => input.value === mode)!;
  radio.checked = true;
  radio.dispatchEvent(new Event('change', {bubbles: true}));
}

/** The When empty popover's choices, in the row's pill. */
function emptyValueSelect(): (HTMLElement & {value?: string}) | null {
  return cell('whenEmpty').querySelector('craft-radio-group');
}

function chooseEmptyValueMode(mode: string): void {
  const host = emptyValueSelect()!;
  host.value = mode;

  host.dispatchEvent(new Event('change', {bubbles: true}));
}

type SourceCombobox = HTMLElement & {
  value?: string;
  options: Array<{value: string; data?: {hint?: string} | null}>;
};

function sourceSelect(): SourceCombobox {
  return cell('incoming').querySelector(
    'craft-combobox'
  ) as unknown as SourceCombobox;
}

/** Chooses a source column as a person does, which commits it with `change`. */
function chooseSource(value: string): void {
  const host = sourceSelect();
  host.value = value;

  host.dispatchEvent(new Event('change', {bubbles: true}));
}

let app: ReturnType<typeof createApp>;
let container: HTMLElement;

beforeEach(() => {
  state.layout.mockClear();
  state.openNested.mockReset();
  state.validateStep.mockReset().mockResolvedValue(undefined);
  applied = null;
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok: false}));
  container = document.createElement('div');
  document.body.append(container);
});

afterEach(() => {
  app.unmount();
  container.remove();
  vi.unstubAllGlobals();
});

it('puts the mapping table edge to edge on one tab, and what to match on, contained, on another', () => {
  mount([title]);

  const [mapping, matching] = [
    ...container.querySelectorAll(':scope > section'),
  ] as [Element, Element];

  expect(mapping.querySelector('craft-field-group table')).not.toBeNull();
  expect(mapping.querySelector('.cp-container')).toBeNull();
  expect(matching.classList.contains('hidden')).toBe(true);
  expect(matching.querySelector('.cp-container .match-fields')).not.toBeNull();
  expect(
    matching.querySelector('.cp-container .matching-section')
  ).not.toBeNull();
});

it('writes a chosen source column to the destination column’s path', async () => {
  mount([title]);

  chooseSource('name');
  await nextTick();

  expect(apply().map).toEqual({title: 'name'});
});

it('drops a row’s When empty rule, and the column for it, once rows are matched on it', async () => {
  mount([body]);

  chooseSource('name');
  await nextTick();
  chooseEmptyValueMode('erase');
  await nextTick();
  tickMatch(true);
  await nextTick();

  expect(apply().matchCriteria).toEqual({body: '1'});
  expect(apply().clearableItems).toEqual({body: ''});
  expect(emptyValueSelect()).toBeNull();

  tickMatch(false);
  await nextTick();

  expect(emptyValueSelect()).not.toBeNull();
});

it('only lets a mapped row be matched on or given a When empty rule', async () => {
  mount([body]);

  expect(matchBox()).toBeNull();
  expect(emptyValueSelect()).toBeNull();

  chooseSource('name');
  await nextTick();

  expect(matchBox()).not.toBeNull();
  expect(emptyValueSelect()!.value).toBe('skip');
});

it('drops a row’s match criterion and When empty rule when it’s unmapped', async () => {
  mount([body]);

  chooseSource('name');
  await nextTick();
  chooseEmptyValueMode('erase');
  chooseSource('');
  await nextTick();

  expect(apply().clearableItems).toEqual({body: ''});

  chooseSource('name');
  await nextTick();
  tickMatch(true);
  chooseSource('');
  await nextTick();

  expect(matchBox()).toBeNull();
  expect(apply().matchCriteria).toEqual({body: ''});
});

it('offers no Match or When empty on a container row', () => {
  mount([outerMatrix], {...emptyValues(), map: {outerMatrix: {x: 'name'}}});

  expect(cell('incoming').querySelector('craft-button')).not.toBeNull();
  expect(matchBox()).toBeNull();
  expect(cell('whenEmpty').querySelector('craft-select')).toBeNull();
});

it('leaves the When empty cell empty when there’s nothing to choose', () => {
  mount([relation]);

  expect(cell('whenEmpty').textContent!.trim()).toBe('');
});

it('only lets the step update matched elements once it has something to match against', async () => {
  mount([title], {...emptyValues(), map: {title: 'name'}});

  expect(modeRadios().map((radio) => radio.disabled)).toEqual([
    true,
    true,
    true,
  ]);
  expect(modeRadios().find((radio) => radio.checked)!.value).toBe('createOnly');

  tickMatch(true);
  await nextTick();

  expect(modeRadios().some((radio) => radio.disabled)).toBe(false);
  expect(modeRadios().find((radio) => radio.checked)!.value).toBe(
    'createAndUpdate'
  );

  chooseMode('updateOnly');

  expect(apply().matchMode).toBe('updateOnly');
});

it('falls back to only creating once nothing is matched against', async () => {
  mount([title], {
    ...emptyValues(),
    map: {title: 'name'},
    matchCriteria: {title: '1'},
    matchMode: 'updateOnly',
  });

  tickMatch(false);
  await nextTick();

  expect(apply().matchMode).toBe('createOnly');
});

it('leaves out what to do when matched for an importer that doesn’t match', () => {
  mount([title], {...emptyValues(), map: {title: 'name'}, matchMode: null});

  expect(modeRadios()).toHaveLength(0);
});

it('only offers erasing to a column that can be cleared', async () => {
  mount([title, body]);

  chooseSource('name');
  await nextTick();

  const options = (group: Element) =>
    [...group.querySelectorAll('craft-radio')].map(
      (radio) => (radio as HTMLElement & {value?: string}).value
    );
  const [titleSelect, bodySelect] = container.querySelectorAll(
    '.mapping-table__cell--whenEmpty craft-radio-group'
  );

  expect(options(titleSelect!)).toEqual(['skip', 'default']);
  expect(bodySelect).toBeUndefined();
});

it('offers no default for a column without an input for one', async () => {
  mount([col({prefixedHandle: 'author', defaultValueInput: undefined})]);

  chooseSource('name');
  await nextTick();

  expect(cell('whenEmpty').textContent!.trim()).toBe('');
});

it('enters a multi-choice default as its options, kept as a JSON list', async () => {
  mount([
    col({
      prefixedHandle: 'tags',
      defaultValueInput: {
        type: 'multiselect',
        options: [
          {value: 'news', label: 'News'},
          {value: 'craft', label: 'Craft'},
        ],
      },
    }),
  ]);

  chooseSource('name');
  await nextTick();
  chooseEmptyValueMode('default');
  await nextTick();

  const group = cell('whenEmpty').querySelector<
    HTMLElement & {value?: string[]}
  >('craft-checkbox-group')!;
  expect(
    [...group.querySelectorAll('craft-checkbox')].map((box) =>
      box.textContent!.trim()
    )
  ).toEqual(['News', 'Craft']);

  group.value = ['news', 'craft'];
  group.dispatchEvent(new Event('change', {bubbles: true}));
  await nextTick();

  expect(apply().defaultValues).toEqual({tags: '["news","craft"]'});
  expect(
    cell('whenEmpty').querySelector('.setting-popover__summary')!.textContent
  ).toContain('Default · News, Craft');
});

it('shows a saved multi-choice default, which the server sends back as a list', async () => {
  mount(
    [
      col({
        prefixedHandle: 'tags',
        defaultValueInput: {
          type: 'multiselect',
          options: [
            {value: 'news', label: 'News'},
            {value: 'craft', label: 'Craft'},
          ],
        },
      }),
    ],
    cloneValues({
      ...emptyValues(),
      map: {tags: 'name'},
      defaultValues: {tags: ['news', 'craft']},
    } as unknown as MappingValues)
  );

  expect(
    cell('whenEmpty').querySelector('.setting-popover__summary')!.textContent
  ).toContain('Default · News, Craft');
  expect(
    cell('whenEmpty').querySelector<HTMLElement & {value?: string[]}>(
      'craft-checkbox-group'
    )!.value
  ).toEqual(['news', 'craft']);
});

it.each([
  ['as it’s entered', '1'],
  ['as the server sends it back', 1],
  ['as a plan registered in code sets it', true],
])(
  'sums up a lightswitch default with the field’s own labels, %s',
  async (_, value) => {
    mount(
      [
        col({
          prefixedHandle: 'featured',
          defaultValueInput: {
            type: 'lightswitch',
            onLabel: 'Yes',
            offLabel: 'No',
          },
        }),
      ],
      {
        ...emptyValues(),
        map: {featured: 'name'},
        defaultValues: {featured: value},
      }
    );

    expect(
      cell('whenEmpty').querySelector('.setting-popover__summary')!.textContent
    ).toContain('Default · Yes');
  }
);

it('previews the first value of the chosen source column', async () => {
  mount([title]);

  expect(cell('preview').textContent!.trim()).toBe('');

  chooseSource('name');
  await nextTick();

  expect(cell('preview').textContent!.trim()).toBe('Ada Lovelace');

  chooseSource('email');
  await nextTick();

  expect(cell('preview').textContent!.trim()).toBe('No value');
});

it('previews a lightswitch as the switch its value turns into, beside the value', async () => {
  mount([
    col({
      prefixedHandle: 'enabled',
      defaultValueInput: {type: 'lightswitch'},
    }),
  ]);

  // cast as the import casts it, so only empty and "0" are off
  chooseSource('active');
  await nextTick();

  const preview = cell('preview');
  const toggle = preview.querySelector('craft-switch') as HTMLElement & {
    checked?: boolean;
  };
  expect(toggle.checked).toBe(true);
  expect(toggle.hasAttribute('inert')).toBe(true);
  expect(preview.textContent).toContain('false');

  chooseSource('archived');
  await nextTick();

  expect(
    (preview.querySelector('craft-switch') as {checked?: boolean}).checked
  ).toBe(false);
  expect(preview.textContent).toContain('0');
});

it('previews a match-only column like any other', async () => {
  mount([col({prefixedHandle: 'id', canBeSet: false})]);

  expect(cell('preview').textContent!.trim()).toBe('');

  chooseSource('name');
  await nextTick();

  expect(cell('preview').textContent!.trim()).toBe('Ada Lovelace');
});

it('sets a default in the When empty popover, with a pill that sums the rule up, and no Default value column', async () => {
  mount([title]);

  const pill = () =>
    cell('whenEmpty')
      .querySelector('.setting-popover__summary')
      ?.textContent!.trim();

  expect(headers()).not.toContain('Default value');
  expect(pill()).toBeUndefined();

  chooseSource('name');
  await nextTick();

  expect(pill()).toBe('Skip');
  expect(cell('whenEmpty').querySelector('craft-input')).toBeNull();

  chooseEmptyValueMode('default');
  await nextTick();

  const input = cell('whenEmpty').querySelector<HTMLElement & {value?: string}>(
    '.setting-popover__body craft-input'
  )!;
  input.value = 'Untitled';
  input.dispatchEvent(new Event('input', {bubbles: true}));
  await nextTick();

  expect(apply().defaultValues).toEqual({title: 'Untitled'});
  expect(pill()).toBe('Default · Untitled');

  chooseEmptyValueMode('skip');
  await nextTick();

  expect(pill()).toBe('Skip');
  expect(cell('whenEmpty').querySelector('craft-input')).toBeNull();
  expect(apply().defaultValues).toEqual({});
});

it('gives a required attribute a default of chosen elements without mapping it, named in its pill', async () => {
  const authors = col({
    prefixedHandle: 'authorIds',
    required: true,
    isProperty: true,
    defaultValueInput: {
      type: 'elements',
      control: {props: {elementType: 'craft\\elements\\User'}},
    },
  });
  mount([authors]);

  const pill = () =>
    cell('whenEmpty')
      .querySelector('.setting-popover__summary')
      ?.textContent!.trim();

  // unmapped, and still offered a default
  expect(pill()).toBe('Skip');

  chooseEmptyValueMode('default');
  await nextTick();
  cell('whenEmpty')
    .querySelector<HTMLElement>('.element-select-stub')!
    .dispatchEvent(new CustomEvent('pick', {detail: [7]}));
  await nextTick();

  expect(pill()).toBe('Default · Ada Lovelace');
  expect((await applyAsync())!.defaultValues).toEqual({authorIds: '[7]'});
});

/** Each shown row's handle, or a heading row's text. */
function rowLabels(): string[] {
  return [...container.querySelectorAll('tbody tr:has(th)')].map((tr) =>
    (tr.querySelector('th pre') ?? tr.querySelector('th'))!.textContent!.trim()
  );
}

function searchFields(term: string): void {
  const input = container.querySelector<HTMLElement & {value?: string}>(
    'craft-input-search'
  )!;
  input.value = term;
  input.dispatchEvent(new Event('input', {bubbles: true}));
}

it('searches the fields by name or handle', async () => {
  mount([title, col({prefixedHandle: 'summary', label: 'Excerpt'})]);

  searchFields('excerpt');
  await nextTick();

  expect(rowLabels()).toEqual(['summary']);

  searchFields('summ');
  await nextTick();

  expect(rowLabels()).toEqual(['summary']);

  searchFields('nothing like it');
  await nextTick();

  expect(container.querySelector('tbody')!.textContent).toContain(
    'No fields match.'
  );
});

it('keeps a compound column’s heading only while one of its subfields is shown', async () => {
  mount([
    {
      heading: 'Location',
      subfields: [
        col({prefixedHandle: 'lat', label: 'Latitude'}),
        col({prefixedHandle: 'lng', label: 'Longitude'}),
      ],
    } as MappingColumnEntry,
    title,
  ]);

  searchFields('latitude');
  await nextTick();

  expect(rowLabels()).toEqual(['Location', 'lat']);

  searchFields('title');
  await nextTick();

  expect(rowLabels()).toEqual(['title']);
});

/** The first field's checkbox on the Matching tab. */
function matchBox(): (HTMLElement & {checked?: boolean}) | null {
  return container.querySelector('.match-fields craft-checkbox');
}

function tickMatch(checked: boolean): void {
  const box = matchBox()!;
  box.checked = checked;
  box.dispatchEvent(new Event('change', {bubbles: true}));
}

it('lists a field on the Matching tab once it’s mapped, to be ticked to match rows on it', async () => {
  mount([title]);

  expect(headers().some((header) => header.startsWith('Match'))).toBe(false);
  expect(matchBox()).toBeNull();

  chooseSource('name');
  await nextTick();

  expect((matchBox() as {label?: string}).label).toBe('title');
  expect(matchBox()!.checked).toBe(false);

  tickMatch(true);
  await nextTick();

  expect(apply().matchCriteria).toEqual({title: '1'});
  expect(matchBox()!.checked).toBe(true);

  tickMatch(false);
  await nextTick();

  expect(apply().matchCriteria).toEqual({title: ''});
});

function destinationBadges(): string[] {
  return [...container.querySelectorAll('tbody th craft-badge')].map((badge) =>
    badge.textContent!.trim()
  );
}

it('badges a column rows are matched on as a Match key, in place of Match only', async () => {
  mount([
    col({prefixedHandle: 'id', canBeSet: false, canBeMatchCriteria: true}),
  ]);

  expect(destinationBadges()).toEqual(['Match only']);

  chooseSource('name');
  await nextTick();
  tickMatch(true);
  await nextTick();

  expect(destinationBadges()).toEqual(['Match key']);
  expect(
    container.querySelector('tbody th craft-badge')!.getAttribute('fill')
  ).toBe('blue');

  tickMatch(false);
  await nextTick();

  expect(destinationBadges()).toEqual(['Match only']);
});

it('marks the destinations whose fields are required, after their label', () => {
  mount([
    col({prefixedHandle: 'title', label: 'Title', required: true}),
    col({prefixedHandle: 'summary', label: 'Summary'}),
  ]);

  const [title, summary] = [
    ...container.querySelectorAll('tbody th .destination-cell__label > div'),
  ];

  expect(title!.textContent!.replace(/\s+/g, ' ').trim()).toBe(
    'Title Required'
  );
  expect(title!.lastElementChild!.localName).toBe('craft-icon');
  expect(title!.lastElementChild!.getAttribute('data-color')).toBe('danger');
  expect(summary!.querySelector('craft-icon')).toBeNull();
});

it('lists no field to match on that can’t be matched on, or isn’t mapped', () => {
  mount([relation, outerMatrix], {
    ...emptyValues(),
    map: {outerMatrix: {outerEt: {title: 'name'}}},
  });

  expect(matchBox()).toBeNull();
});

it('offers a mapped column’s import settings and keeps them on their own tree', async () => {
  const assets = col({
    prefixedHandle: 'photos',
    importSettings: [
      {
        name: 'fileConflict',
        label:
          'What should happen when an incoming file matches an existing one?',
        options: [
          {value: 'useExisting', label: 'Use the existing asset'},
          {
            value: 'replace',
            label: 'Replace the existing file with the incoming one',
          },
        ],
        default: 'useExisting',
      },
    ],
  });

  mount([assets]);

  expect(cell('incoming').querySelector('craft-select')).toBeNull();

  chooseSource('name');
  await nextTick();

  const select = cell('incoming').querySelector<HTMLElement & {value?: string}>(
    'craft-select'
  )!;

  expect(select.value).toBe('useExisting');

  select.value = 'replace';
  select.dispatchEvent(new Event('change', {bubbles: true}));

  expect(apply().fieldSettings).toEqual({photos: {fileConflict: 'replace'}});
});

it('shows an import setting’s instructions in an info icon beside its label', async () => {
  const assets = col({
    prefixedHandle: 'photos',
    importSettings: [
      {
        name: 'fileConflict',
        label:
          'What should happen when an incoming file matches an existing one?',
        instructions: 'Incoming files are matched by filename.',
        options: [{value: 'useExisting', label: 'Use the existing asset'}],
        default: 'useExisting',
      },
      {
        name: 'other',
        label: 'Another setting',
        options: [{value: 'a', label: 'A'}],
        default: 'a',
      },
    ],
  });

  mount([assets]);
  chooseSource('name');
  await nextTick();

  const [withInstructions, withoutInstructions] = Array.from(
    cell('incoming').querySelectorAll('.import-settings')
  ).map((field) => field.querySelector('[slot="label"]')!);

  expect(withInstructions!.textContent).toContain(
    'What should happen when an incoming file matches an existing one?'
  );
  expect(
    withInstructions!.querySelector('craft-info-icon')!.textContent!.trim()
  ).toBe('Incoming files are matched by filename.');
  expect(withoutInstructions!.textContent!.trim()).toBe('Another setting');
  expect(withoutInstructions!.querySelector('craft-info-icon')).toBeNull();
});

it('hands the step’s mapping trees back on apply', () => {
  mount([title], {...emptyValues(), map: {title: 'name'}});

  expect(apply()).toEqual({
    map: {title: 'name'},
    matchCriteria: {},
    clearableItems: {},
    defaultValues: {},
    keepMissingNestedElements: {},
    fieldSettings: {},
    templates: {},
    matchMode: 'createAndUpdate',
  });
});

it('opens a container column’s nested mapping against the draft step', () => {
  mount([outerMatrix]);

  expect(container.querySelector('craft-combobox')).toBeNull();

  container
    .querySelector('tbody craft-button')!
    .dispatchEvent(new Event('click'));

  expect(state.openNested).toHaveBeenCalledOnce();
  expect(state.openNested.mock.calls[0]![0]).toMatchObject({
    col: outerMatrix,
    step,
    editable: true,
  });
});

it('lets a read-only mapping open a container’s nested mapping to look at, but not one with nothing mapped', () => {
  mount(
    [
      outerMatrix,
      {
        ...outerMatrix,
        prefixedHandle: 'otherMatrix',
        prefixedHandleAsArray: ['otherMatrix'],
      },
    ],
    {...emptyValues(), map: {outerMatrix: {outerEt: {title: 'name'}}}},
    {},
    false
  );

  const [mapped, unmapped] = [
    ...container.querySelectorAll<HTMLElement & {disabled?: boolean}>(
      'tbody craft-button'
    ),
  ];

  expect(mapped!.textContent!.trim()).toBe('View mapping');
  expect(mapped!.disabled).toBe(false);
  expect(unmapped!.disabled).toBe(true);

  mapped!.dispatchEvent(new Event('click'));

  expect(state.openNested.mock.calls[0]![0]).toMatchObject({
    col: outerMatrix,
    editable: false,
  });
});

it('names each container’s mapping button after its field, so they can be told apart', () => {
  mount(
    [
      {...outerMatrix, label: 'Content'},
      {
        ...outerMatrix,
        label: 'Gallery',
        prefixedHandle: 'otherMatrix',
        prefixedHandleAsArray: ['otherMatrix'],
      },
    ],
    {...emptyValues(), map: {outerMatrix: {outerEt: {title: 'name'}}}}
  );

  expect(
    [...container.querySelectorAll('tbody craft-button')].map((button) => [
      button.textContent!.trim(),
      button.getAttribute('aria-label'),
    ])
  ).toEqual([
    ['Edit mapping', 'Edit mapping for Content'],
    ['Map field', 'Map field for Gallery'],
  ]);
});

/** The source columns whose options say they're the suggested one. */
function suggestedOptions(): string[] {
  return sourceSelect()
    .options.filter((option) => option.data?.hint?.startsWith('Suggested'))
    .map((option) => option.value);
}

/** The Suggested badge in the field, while the guess is what's chosen. */
function suggestedBadge(): Element | null {
  return cell('incoming').querySelector(
    'craft-combobox [slot="suffix"] craft-badge'
  );
}

it('marks the suggested source column’s option, and goes on marking it once another is chosen', async () => {
  mount([title], {...emptyValues(), map: {title: 'name'}}, {title: true});

  expect(sourceSelect().value).toBe('name');
  expect(suggestedOptions()).toEqual(['name']);
  expect(suggestedBadge()?.textContent).toContain('Suggested');
  // the column's sample stays in the hint after it
  expect(
    sourceSelect().options.find((option) => option.value === 'name')?.data?.hint
  ).toBe('Suggested · Ada Lovelace');

  chooseSource('email');
  await nextTick();

  expect(suggestedOptions()).toEqual(['name']);
  expect(suggestedBadge()).toBeNull();
});

it('marks no option for a column the user mapped themselves', () => {
  mount([title], {...emptyValues(), map: {title: 'name'}});

  expect(suggestedOptions()).toEqual([]);
  expect(suggestedBadge()).toBeNull();
});

it('keeps a freshly guessed column selected and marked once the select renders', async () => {
  const values = cloneValues(emptyValues());
  const suggestedMap: SuggestedMap = {};
  applySuggestions(values.map, {title: 'name'}, suggestedMap);

  mount([title], values, suggestedMap);

  expect(sourceSelect().value).toBe('name');
  expect(suggestedOptions()).toEqual(['name']);
  expect(apply().map).toEqual({title: 'name'});
});

it('merges a nested panel’s result back into the trees', async () => {
  mount([outerMatrix]);

  container
    .querySelector('tbody craft-button')!
    .dispatchEvent(new Event('click'));

  const next: MappingValues = {
    ...emptyValues(),
    map: {outerMatrix: {outerEt: {title: 'name'}}},
    // A container's own keep decision lives under a reserved `__keep__` leaf.
    keepMissingNestedElements: {outerMatrix: {__keep__: '1'}},
  };
  state.openNested.mock.calls[0]![0].apply(next);
  await nextTick();

  expect(apply().map).toEqual(next.map);
  expect(apply().keepMissingNestedElements).toEqual(
    next.keepMissingNestedElements
  );
});

it('isn’t dirty when a row is switched to Match and back again', async () => {
  mount([title], {...emptyValues(), map: {title: 'name'}});

  tickMatch(true);
  tickMatch(false);
  await nextTick();

  expect(state.layout.mock.calls.at(-1)![0].form.isDirty).toBe(false);
});

it('is dirty once a column is mapped', async () => {
  mount([title]);

  chooseSource('name');
  await nextTick();

  expect(state.layout.mock.calls.at(-1)![0].form.isDirty).toBe(true);
});

it('shows a template input only once “Use template” is chosen', async () => {
  mount([title]);

  expect(templateInput()).toBeNull();

  chooseSource(TEMPLATE_RULE);
  await nextTick();

  expect(templateInput()).not.toBeNull();
  expect(
    cell('preview').querySelector<HTMLElement & {triggers?: unknown}>(
      'craft-text-expander'
    )!.triggers
  ).toEqual(templateTextExpanderTriggers);
});

it('explains how to insert a variable in a tip below the template', async () => {
  mount([title]);

  chooseSource(TEMPLATE_RULE);
  await nextTick();

  const field = cell('preview').querySelector('craft-field')!;

  expect(
    field
      .querySelector('[slot="tip"]')!
      .textContent!.replace(/\s+/g, ' ')
      .trim()
  ).toBe(
    'Type { to choose an object template variable. A template can’t be just a number, true, false or null.'
  );
  expect(field.querySelector('craft-info-icon')).toBeNull();
});

it('writes a column’s template to the templates tree, validated before it’s handed back', async () => {
  mount([title]);

  chooseSource(TEMPLATE_RULE);
  await nextTick();
  typeTemplate('{name} <{email}>');

  const values = await applyAsync();

  expect(values!.map).toEqual({title: TEMPLATE_RULE});
  expect(values!.templates).toEqual({title: '{name} <{email}>'});
  expect(state.validateStep).toHaveBeenCalledWith(
    expect.objectContaining({
      uid: 'step-uid',
      settings: expect.objectContaining({
        map: {title: TEMPLATE_RULE},
        templates: {title: '{name} <{email}>'},
      }),
    })
  );
});

it('keeps the panel open and shows the server’s template errors on the column', async () => {
  state.validateStep.mockRejectedValue({
    response: {
      data: {
        errors: {
          'settings.templates.title': ['The template couldn’t be parsed.'],
          source: ['Not about templates.'],
        },
      },
    },
  });
  mount([title], {
    ...emptyValues(),
    map: {title: TEMPLATE_RULE},
    templates: {title: '{{ name'},
  });

  expect(await applyAsync()).toBeNull();
  await nextTick();

  expect(
    [...cell('preview').querySelectorAll('.error-list li')].map((li) =>
      li.textContent!.trim()
    )
  ).toEqual(['The template couldn’t be parsed.']);
  expect(templateInput().getAttribute('aria-invalid')).toBe('true');
  expect(document.activeElement).toBe(
    cell('preview').querySelector('craft-input input')
  );
});

it('doesn’t mark a template with no errors as having them', async () => {
  mount([title], {
    ...emptyValues(),
    map: {title: TEMPLATE_RULE},
    templates: {title: '{name}'},
  });

  const field = cell('preview').querySelector<
    HTMLElement & {hasErrors?: boolean}
  >('craft-field')!;

  expect(field.hasErrors).toBe(false);
  expect(field.hasAttribute('has-errors')).toBe(false);
});

it('clears a search that hides a column with a template error, so the error can be seen and focused', async () => {
  state.validateStep.mockRejectedValue({
    response: {
      data: {
        errors: {
          'settings.templates.body': ['The template couldn’t be parsed.'],
        },
      },
    },
  });
  mount([title, body], {
    ...emptyValues(),
    map: {title: 'name', body: TEMPLATE_RULE},
    templates: {body: '{{ name'},
  });

  searchFields('title');
  await nextTick();
  expect(rowLabels()).toEqual(['title']);

  expect(await applyAsync()).toBeNull();
  await nextTick();

  expect(rowLabels()).toEqual(['title', 'body']);
  expect(
    (document.activeElement as HTMLElement | null)?.closest('tr')?.textContent
  ).toContain('The template couldn’t be parsed.');
});

it('keeps the panel open with the server’s error on a required attribute left unmapped', async () => {
  state.validateStep.mockRejectedValue({
    response: {
      data: {
        errors: {
          'settings.map.authorIds': ['Map Author IDs or give it a default.'],
        },
      },
    },
  });
  mount([col({prefixedHandle: 'authorIds', required: true, isProperty: true})]);

  expect(await applyAsync()).toBeNull();
  await nextTick();

  expect(
    [...cell('incoming').querySelectorAll('.error-list li')].map((li) =>
      li.textContent!.trim()
    )
  ).toEqual(['Map Author IDs or give it a default.']);
});

it('doesn’t validate a mapping that uses no templates before handing it back', async () => {
  mount([title], {...emptyValues(), map: {title: 'name'}});

  await applyAsync();

  expect(state.validateStep).not.toHaveBeenCalled();
});

it('hangs each destination’s field type icon off to the left of its label and handle', () => {
  mount([
    col({prefixedHandle: 'title', label: 'Title', icon: 'i-cursor'}),
    col({prefixedHandle: 'other'}),
  ]);

  const cells = [...container.querySelectorAll('tbody th .destination-cell')];
  const icon = (cell: Element) =>
    cell.querySelector('.destination-cell__icon craft-icon') as
      | (HTMLElement & {name?: string})
      | null;

  // the slot is there either way, so every label and handle start at the same place
  expect(
    cells.map((cell) =>
      cell.firstElementChild!.classList.contains('destination-cell__icon')
    )
  ).toEqual([true, true]);
  expect(icon(cells[0]!)!.name ?? icon(cells[0]!)!.getAttribute('name')).toBe(
    'i-cursor'
  );
  expect(icon(cells[1]!)).toBeNull();
});
