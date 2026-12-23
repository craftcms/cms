import {setImmediate as flushPromises} from 'node:timers/promises';
import {
  createApp,
  defineComponent,
  h,
  nextTick,
  reactive,
  ref,
  shallowReactive,
  shallowRef,
  type Ref,
} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';

// `ElementSelectControl` opens the selector itself, through this factory. The
// real one mounts a second Vue app and pulls in the element index, so tests
// drive it through the seam instead.
const selectorModal = vi.hoisted(() => ({
  createElementSelectorModal: vi.fn(
    async (_elementType: string, _settings: Record<string, any>) => ({
      show: vi.fn(async () => {}),
      destroy: vi.fn(),
      on: vi.fn(),
    })
  ),
}));

vi.mock(
  '@/modules/element-selector-modal/create-element-selector-modal',
  () => ({
    createElementSelectorModal: selectorModal.createElementSelectorModal,
  })
);
import payload from '../../../../tests/Fixtures/Ui/plain-text-settings.json';
import {registerTestPluginUiComponents} from '../../../../tests/TestClasses/TestPlugin/resources/js/register-ui-components';
import {
  createCpComponentRegistry,
  type CpComponentRegistration,
} from '@/bootstrap/components';
import {actionClient} from '@craftcms/ui';
import type {TextExpanderTriggers} from '@craftcms/ui/components/text-expander/text-expander';
import Cp from '@/bootstrap/cp';
import UiRenderer from './UiRenderer.vue';
import {registerUiComponents} from './register';
import {UiActiveTab, valueAt} from './runtime';
import {
  nestedBlockHeading,
  nestedBlocksPayload,
} from './nested-blocks.test-support';
import type {UiValueChangeDetail} from './ui-values';
import type {UiValueSnapshot} from './valueAccess';
import type {
  UiChange,
  UiControlPayload,
  UiControlOverrideProps,
  UiNodePayload,
  UiPayload,
  UiProperties,
  UiValue,
  UiValues,
} from './types';

function tableCellUis(
  control: UiControlPayload,
  tablePath: string[],
  rowKeys: string[],
  cells: Array<{
    key: string;
    type: string;
    component: string;
    props?: UiProperties;
  }>
): void {
  function rowUi(scope: string[]) {
    return {
      scope,
      refreshable: false,
      nodes: cells.map((cell) => ({
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: cell.key, labelSrOnly: true},
        control: {
          type: cell.type,
          component: cell.component,
          props: cell.props ?? {},
          path: [...scope, cell.key],
          mode: 'editable' as const,
          deltaGroup: scope.length ? tablePath : [cell.key],
        },
      })),
    };
  }

  control.uis = rowKeys.map((key) => rowUi([...tablePath, key]));
  control.props.rowTemplate = rowUi([]);
}

interface ElementSelectSettings {
  id: string;
  elementType: string;
  modalSettings: UiProperties;
  criteria: UiProperties;
  showSiteMenu: boolean;
  sources: string[] | null;
}

interface SelectedElement {
  id: string | number;
  label?: string;
  siteId?: number;
}

/** Sets a checkbox or switch the way a user would, ending with its `change`. */
function toggleChoice(
  choice: Element & {checked: boolean},
  checked: boolean
): void {
  choice.checked = checked;
  required(
    choice.querySelector('[slot="input"]'),
    'Expected the choice control.'
  ).dispatchEvent(new Event('change', {bubbles: true}));
}

function required<T>(value: T | null | undefined, message: string): T {
  if (value === null || value === undefined) {
    throw new Error(message);
  }

  return value;
}

function isUiPayload(value: UiValue): value is UiPayload {
  if (!(value instanceof Object)) {
    return false;
  }

  return (
    'scope' in value &&
    Array.isArray(value.scope) &&
    'refreshable' in value &&
    Boolean(value.refreshable) === value.refreshable &&
    'nodes' in value &&
    Array.isArray(value.nodes) &&
    'values' in value &&
    value.values instanceof Object &&
    'errors' in value &&
    Array.isArray(value.errors) &&
    'globalErrors' in value &&
    Array.isArray(value.globalErrors)
  );
}

function stringUiValue(value: UiValue): string {
  const encoded = JSON.stringify(value);
  if (Object(value).constructor !== String || !encoded) {
    throw new Error('Expected a string UI value.');
  }

  return encoded.slice(1, -1);
}

const elementSelectMocks = vi.hoisted(() => {
  const base = vi.fn();
  const entry = vi.fn();
  const asset = vi.fn();
  let removeSelectedElement: ((id: number) => void) | null = null;

  class BaseElementSelectInputMock {
    protected readonly settings: ElementSelectSettings;
    protected readonly container: HTMLElement;
    private selectedIds: number[];

    constructor(settings: ElementSelectSettings) {
      base(settings);
      this.settings = settings;
      this.container = required(
        document.getElementById(settings.id),
        `Expected element select fixture #${settings.id}.`
      );
      this.selectedIds = [
        ...this.container.querySelectorAll<HTMLElement>('craft-chip.element'),
      ].map((chip) => Number(chip.dataset.id));
      removeSelectedElement = (id) => this.removeElement(id);
      this.container
        .querySelector<HTMLButtonElement>('.btn.add')
        ?.addEventListener('click', () => this.showModal());
    }

    getSelectedElementIds(): number[] {
      return [...this.selectedIds];
    }

    destroy(): void {
      removeSelectedElement = null;
    }

    removeElement(id: number): void {
      this.selectedIds = this.selectedIds.filter(
        (selectedId) => selectedId !== id
      );
      this.container.dispatchEvent(
        new CustomEvent('removeElements', {bubbles: true})
      );
    }

    protected showModal(): void {
      Craft.createElementSelectorModal(this.settings.elementType, {
        ...this.settings.modalSettings,
        criteria: this.settings.criteria,
        disabledElementIds: this.getSelectedElementIds(),
        showSiteMenu: this.settings.showSiteMenu,
        sources: this.settings.sources,
        onSelect: (elements: SelectedElement[]) => {
          this.selectedIds.push(
            ...elements.map((element) => Number(element.id))
          );
          this.container.dispatchEvent(
            new CustomEvent('selectElements', {
              bubbles: true,
              detail: {elements},
            })
          );
        },
      });
    }
  }

  class EntrySelectInputMock extends BaseElementSelectInputMock {
    constructor(settings: ElementSelectSettings) {
      super(settings);
      entry(settings);
    }
  }

  class AssetSelectInputMock extends BaseElementSelectInputMock {
    constructor(settings: ElementSelectSettings) {
      super(settings);
      asset(settings);
    }
  }

  return {
    asset,
    AssetSelectInputMock,
    base,
    BaseElementSelectInputMock,
    entry,
    EntrySelectInputMock,
    removeElement(id: number) {
      removeSelectedElement?.(id);
    },
  };
});

vi.mock('@/modules/element-select-input/base-element-select-input', () => ({
  BaseElementSelectInput: elementSelectMocks.BaseElementSelectInputMock,
}));

vi.mock('@/modules/element-select-input/entry-select-input', () => ({
  EntrySelectInput: elementSelectMocks.EntrySelectInputMock,
}));

vi.mock('@/modules/asset-select-input/asset-select-input', () => ({
  AssetSelectInput: elementSelectMocks.AssetSelectInputMock,
}));

vi.mock('../markdown-field/markdown-field', () => {
  if (!customElements.get('craft-markdown-field')) {
    customElements.define(
      'craft-markdown-field',
      class extends HTMLElement {
        private currentValue: string | null = null;

        static get observedAttributes(): string[] {
          return ['disabled', 'name'];
        }

        get value(): string {
          return (
            this.querySelector('textarea')?.value ??
            this.currentValue ??
            this.textContent ??
            ''
          );
        }

        set value(value: string) {
          this.currentValue = value;

          const textarea = this.querySelector('textarea');
          if (textarea) {
            textarea.value = value;
          }
        }

        connectedCallback() {
          const textarea = document.createElement('textarea');
          textarea.value = this.value;
          this.replaceChildren(textarea);
          this.syncTextarea();
        }

        attributeChangedCallback() {
          this.syncTextarea();
        }

        private syncTextarea() {
          const textarea = this.querySelector('textarea');
          if (textarea) {
            textarea.name = this.getAttribute('name') ?? '';
            textarea.disabled = this.hasAttribute('disabled');
          }
        }
      }
    );
  }

  return {};
});

vi.mock('../editable-table', () => ({
  EditableTable: class EditableTableMock {
    constructor(
      id: string,
      baseName: string,
      columns: Record<
        string,
        {type: string; textExpanderTriggers?: TextExpanderTriggers}
      >,
      settings: {
        defaultValues?: UiValues;
        minRows?: number | null;
      } = {}
    ) {
      const body = required(
        document.querySelector<HTMLTableSectionElement>(`#${id} tbody`),
        `Expected editable table fixture #${id}.`
      );

      while (body.children.length < (settings.minRows ?? 0)) {
        EditableTableMock.createRow(
          String(body.children.length),
          columns,
          baseName,
          settings.defaultValues ?? {}
        ).appendTo(body);
      }
    }

    static createRow(
      rowId: string,
      columns: Record<
        string,
        {type: string; textExpanderTriggers?: TextExpanderTriggers}
      >,
      baseName: string,
      values: UiValues
    ) {
      const row = document.createElement('tr');
      row.dataset.id = rowId;

      for (const [key, column] of Object.entries(columns)) {
        const cell = row.insertCell();
        const value = values[key];
        const stringValue =
          value === null || value === undefined || value instanceof Object
            ? ''
            : String(value);
        if (['autosuggest', 'template'].includes(column.type)) {
          if (column.textExpanderTriggers) {
            const input = document.createElement('input');
            input.name = `${baseName}[${rowId}][${key}]`;
            input.value = stringValue;
            cell.append(input);
            continue;
          }

          const combobox = document.createElement('craft-combobox');
          combobox.name = `${baseName}[${rowId}][${key}]`;
          combobox.value = stringValue;
          cell.append(combobox);
          continue;
        }

        const input = document.createElement(
          column.type === 'checkbox' ? 'input' : 'textarea'
        );
        input.name = `${baseName}[${rowId}][${key}]`;
        if (input instanceof HTMLInputElement) {
          input.type = 'checkbox';
          input.checked = Boolean(value);
        } else {
          input.value = stringValue;
        }
        cell.append(input);
      }

      return {appendTo: (parent: HTMLElement) => parent.append(row)};
    }

    destroy() {}
  },
}));

if (!isUiPayload(payload)) {
  throw new Error('Expected the server fixture to contain a UI payload.');
}
const basePayload = payload;

function clonePayload(): UiPayload {
  return structuredClone(basePayload);
}

const attachInternals = Object.getOwnPropertyDescriptor(
  HTMLElement.prototype,
  'attachInternals'
);

describe('UiRenderer', () => {
  let app: ReturnType<typeof createApp>;
  let container: HTMLElement;
  let form: HTMLFormElement;
  let eventController: AbortController;
  let currentPayload: Ref<UiPayload>;
  let renderer: {
    advanceBaseline: () => void;
    setSubmitting: (submitting: boolean) => void;
    currentValues: () => UiPayload['values'];
    resetValues: (payload?: UiPayload) => void;
    setValue: (path: string[], value: UiValue, kind?: UiChange['kind']) => void;
    setValues: (
      changes: {path: string[]; value: UiValue; refreshable?: boolean}[]
    ) => void;
    readValue: (path: string[]) => UiValueSnapshot | null;
    writeValue: (path: string[], snapshot: UiValueSnapshot) => boolean;
  };

  beforeEach(async () => {
    eventController = new AbortController();
    Object.defineProperty(HTMLElement.prototype, 'attachInternals', {
      configurable: true,
      value: () => ({setFormValue: vi.fn()}),
    });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok: false}));
    form = document.createElement('form');
    container = document.createElement('div');
    form.append(container);
    document.body.append(form);
    await mount(clonePayload());
  });

  afterEach(() => {
    eventController.abort();
    vi.unstubAllGlobals();
    app.unmount();
    form.remove();
    if (attachInternals) {
      Object.defineProperty(
        HTMLElement.prototype,
        'attachInternals',
        attachInternals
      );
    } else {
      Reflect.deleteProperty(HTMLElement.prototype, 'attachInternals');
    }
  });

  function observeUiChanges(): UiValueChangeDetail[] {
    const changes: UiValueChangeDetail[] = [];
    document.addEventListener(
      'craft:ui-value-change',
      (event) => changes.push(event.detail),
      {signal: eventController.signal}
    );

    return changes;
  }

  it('exposes mounted values and publishes only changed editable values', async () => {
    const changes = observeUiChanges();
    const ui = required(
      Cp.$ui.active().find(({root}) => container.contains(root)),
      'Expected the mounted UI.'
    );
    const path = ['settings', 'placeholder'];
    const original = ui.getValue(path);

    expect(ui.root.isConnected).toBe(true);
    expect(changes).toEqual([]);

    renderer.setValue(path, original);
    expect(changes).toEqual([]);

    const snapshots: UiValue[] = [];
    document.addEventListener(
      'craft:ui-value-change',
      ({detail}) => snapshots.push(detail.ui.getValue(['settings', 'uiMode'])),
      {signal: eventController.signal}
    );
    renderer.setValues([
      {path, value: 'New placeholder'},
      {path: ['settings', 'uiMode'], value: 'other'},
    ]);

    expect(
      changes.map(({path, scope, value, kind}) => ({
        path,
        scope,
        value,
        kind,
      }))
    ).toEqual([
      {path, scope: ['settings'], value: 'New placeholder', kind: 'discrete'},
      {
        path: ['settings', 'uiMode'],
        scope: ['settings'],
        value: 'other',
        kind: 'discrete',
      },
    ]);
    expect(snapshots).toEqual(['other', 'other']);
    expect(changes.every(({ui: source}) => source === ui)).toBe(true);

    const previous = changes.length;
    renderer.resetValues();
    expect(changes).toHaveLength(previous);
    expect(ui.getValue(path)).toEqual(original);

    currentPayload.value = clonePayload();
    await nextTick();
    expect(changes).toHaveLength(previous);

    app.unmount();
    expect(Cp.$ui.active()).not.toContain(ui);
  });

  it('renders custom help beside a field label', async () => {
    const payload = clonePayload();
    required(
      payload.nodes[0],
      'Expected a field in the UI fixture.'
    ).props.headingSuffix =
      '<craft-info-icon label="More info about UI Mode">Choose how the input is displayed.</craft-info-icon>';
    app.unmount();
    await mount(payload);

    const icon = container.querySelector('craft-info-icon');
    expect(icon?.getAttribute('label')).toBe('More info about UI Mode');
    expect(icon?.textContent).toBe('Choose how the input is displayed.');
    expect(icon?.closest('[slot="heading-suffix"]')).not.toBeNull();

    currentPayload.value = clonePayload();
    await nextTick();

    expect(container.querySelector('craft-info-icon')).toBeNull();
  });

  it.each(['field', 'group'])(
    'renders %s presentation settings and clears them when the payload changes',
    async (appearance) => {
      const payload = clonePayload();
      const nodeIndex = appearance === 'group' ? 2 : 0;
      const defaultLabel = payload.nodes[nodeIndex]!.props.label;
      Object.assign(
        required(payload.nodes[nodeIndex], 'Expected a node in the UI fixture.')
          .props,
        {
          label: 'UI Mode',
          labelHtml: '<strong>UI Mode</strong>',
          labelSrOnly: true,
          headingPrefix: '<span>Before</span>',
          headingSuffix: '<span>After</span>',
          status: 'modified',
          statusLabel: 'Settings changed',
          translatable: true,
          translationDescription: 'Translated for each site.',
          orientation: 'rtl',
          width: 50,
          inputWidth: 'full',
          fieldset: true,
        }
      );
      app.unmount();
      await mount(payload);

      const field = required(
        container.querySelector(
          appearance === 'group'
            ? '[data-ui-node="plain-text-field-limit"]'
            : 'craft-field'
        ),
        'Expected a rendered field.'
      );
      expect(field.querySelector('[slot="label"] strong')?.textContent).toBe(
        'UI Mode'
      );
      expect(field.querySelector('[slot="heading-prefix"]')?.textContent).toBe(
        'Before'
      );
      expect(field.hasAttribute('label-sr-only')).toBe(true);
      expect(field.getAttribute('status')).toBe('modified');
      expect(field.getAttribute('status-label')).toBe('Settings changed');
      expect(field.querySelector('[slot="heading-suffix"]')?.textContent).toBe(
        'After'
      );
      expect(field.hasAttribute('translatable')).toBe(true);
      expect(field.getAttribute('translation-description')).toBe(
        'Translated for each site.'
      );
      expect(field.getAttribute('orientation')).toBe('rtl');
      expect(field.getAttribute('width')).toBe('full');
      expect(field.classList.contains('width-50')).toBe(true);
      expect(field.getAttribute('role')).toBe('group');

      const suppressed = structuredClone(payload);
      suppressed.nodes[nodeIndex]!.props.showStatus = false;
      currentPayload.value = suppressed;
      await nextTick();
      await vi.waitFor(() => expect(field.hasAttribute('status')).toBe(false));
      expect(field.hasAttribute('status-label')).toBe(false);

      currentPayload.value = clonePayload();
      await nextTick();
      await vi.waitFor(() => {
        expect(field.hasAttribute('label-sr-only')).toBe(false);
        expect(field.hasAttribute('translatable')).toBe(false);
        expect(field.querySelector('[slot="label"] strong')).toBeNull();
        expect(field.querySelector('[slot="label"]')?.textContent).toBe(
          defaultLabel
        );
        expect(field.querySelector('[slot="heading-prefix"]')).toBeNull();
        expect(field.querySelector('[slot="heading-suffix"]')).toBeNull();
        expect(field.hasAttribute('orientation')).toBe(false);
        expect(field.hasAttribute('width')).toBe(false);
        expect(field.hasAttribute('fieldset')).toBe(appearance === 'group');
      });
    }
  );

  it.each([
    {
      name: 'shows status by default',
      showStatus: undefined,
      status: 'modified',
      statusLabel: 'This field has been modified.',
    },
    {
      name: 'suppresses status when disabled',
      showStatus: false,
      status: null,
      statusLabel: null,
    },
  ])(
    '$name when the server reports a modified field',
    async ({showStatus, status, statusLabel}) => {
      const payload = clonePayload();
      const placeholder = required(
        payload.nodes.find(
          (node) => node.control?.path.at(-1) === 'placeholder'
        ),
        'Expected the placeholder field.'
      );
      if (showStatus !== undefined) {
        placeholder.props.showStatus = showStatus;
      }
      app.unmount();
      await mount(payload, {
        modified: ['settings.placeholder'],
      });

      const field = (name: string) =>
        container
          .querySelector<HTMLInputElement>(`[name="settings[${name}]"]`)!
          .closest('craft-field')!;

      expect(field('placeholder').getAttribute('status')).toBe(status);
      expect(field('placeholder').getAttribute('status-label')).toBe(
        statusLabel
      );
      // Matched on the delta group, so a field the server didn't report stays clean.
      expect(field('uiMode').getAttribute('status')).toBeNull();
    }
  );

  /**
   * A control inside a nested UI belongs to a different element, and inherits
   * its owner's delta group. Badging on that would mean adding one Matrix block
   * lit up every field in every block, since all of them answer to the field
   * that holds them.
   */
  it('leaves a nested UI’s fields clean when their owner’s field is modified', async () => {
    const nested = clonePayload();
    const group = ['settings', 'matrix'];
    const blockScope = [...group, 'entries', 'block-a'];
    nested.values = {
      settings: {
        matrix: {
          entries: {'block-a': {type: 'text', heading: 'First'}},
          sortOrder: ['block-a'],
        },
      },
    };
    nested.nodes = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Content', instructions: null, required: false},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
          component: 'craft:nested-element-blocks',
          props: {
            entryTypes: [{value: 'text', label: 'Text'}],
            addLabel: 'Add an entry',
            minEntries: null,
            maxEntries: null,
          },
          path: group,
          mode: 'editable',
          deltaGroup: group,
          uis: [
            {
              scope: blockScope,
              refreshable: true,
              nodes: [
                {
                  type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
                  component: 'craft:field',
                  props: {
                    label: 'Heading',
                    instructions: null,
                    required: false,
                  },
                  control: {
                    type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                    component: 'craft:text',
                    props: {inputType: 'text'},
                    path: [...blockScope, 'heading'],
                    mode: 'editable',
                    // The owner's group, inherited — which is the whole point.
                    deltaGroup: group,
                  },
                },
              ],
            },
          ],
        },
      },
    ] as unknown as UiPayload['nodes'];

    app.unmount();
    await mount(nested, {modified: ['settings.matrix']});

    const fieldFor = (name: string) =>
      container
        .querySelector<HTMLInputElement>(`[name="${name}"]`)!
        .closest('craft-field')!;

    expect(fieldFor('settings[matrix]').getAttribute('status')).toBe(
      'modified'
    );
    expect(
      fieldFor('settings[matrix][entries][block-a][heading]').getAttribute(
        'status'
      )
    ).toBeNull();
  });

  /**
   * Craft 5 marks a changed input's field and every enclosing field. That's
   * how an edit inside a block created in this draft — which the server has no
   * change record for — still shows on the Matrix field holding it. The field
   * inside the block doesn't badge on its own.
   */
  it('badges a field holding nested uis when something inside it changes', async () => {
    const nested = clonePayload();
    const group = ['settings', 'matrix'];
    const blockScope = [...group, 'entries', 'block-a'];
    nested.values = {
      settings: {
        matrix: {
          entries: {'block-a': {type: 'text', heading: 'First'}},
          sortOrder: ['block-a'],
        },
      },
    };
    nested.nodes = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Content', instructions: null, required: false},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
          component: 'craft:nested-element-blocks',
          props: {
            entryTypes: [{value: 'text', label: 'Text'}],
            addLabel: 'Add an entry',
            minEntries: null,
            maxEntries: null,
          },
          path: group,
          mode: 'editable',
          deltaGroup: group,
          nestsUis: true,
          uis: [
            {
              scope: blockScope,
              refreshable: true,
              nodes: [
                {
                  type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
                  component: 'craft:field',
                  props: {
                    label: 'Heading',
                    instructions: null,
                    required: false,
                  },
                  control: {
                    type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                    component: 'craft:text',
                    props: {inputType: 'text'},
                    path: [...blockScope, 'heading'],
                    mode: 'editable',
                    deltaGroup: group,
                  },
                },
              ],
            },
          ],
        },
      },
    ] as unknown as UiPayload['nodes'];

    app.unmount();
    await mount(nested);
    const changes = observeUiChanges();
    const ui = required(
      Cp.$ui.active().find(({root}) => container.contains(root)),
      'Expected the mounted UI.'
    );

    const fieldFor = (name: string) =>
      container
        .querySelector<HTMLInputElement>(`[name="${name}"]`)!
        .closest('craft-field')!;
    const matrix = () => fieldFor('settings[matrix]');
    const heading = () =>
      fieldFor('settings[matrix][entries][block-a][heading]');

    // Nothing has changed yet, and the server reported nothing.
    expect(matrix().getAttribute('status')).toBeNull();

    const input = container.querySelector<HTMLInputElement>(
      'input[name="settings[matrix][entries][block-a][heading]"]'
    )!;
    input.value = 'Changed';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(matrix().getAttribute('status')).toBe('modified');
    expect(heading().getAttribute('status')).toBeNull();
    expect(changes).toHaveLength(1);
    expect(changes[0]).toMatchObject({
      path: [...blockScope, 'heading'],
      scope: blockScope,
      value: 'Changed',
      kind: 'typing',
    });
    expect(changes[0]!.ui).toBe(ui);
    expect(ui.getValue([...blockScope, 'heading'])).toBe('Changed');

    renderer.advanceBaseline();
    await nextTick();

    expect(input.value).toBe('Changed');
    expect(matrix().getAttribute('status')).toBeNull();

    input.value = 'Changed again';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
    expect(matrix().getAttribute('status')).toBe('modified');

    // Throwing the values away clears it — even though rewriting the input
    // makes its control report a change that leaves the value where it started.
    renderer.resetValues();
    await nextTick();

    expect(matrix().getAttribute('status')).toBeNull();
  });

  it('submits only the nested blocks that changed, at every level', async () => {
    const onMutation = vi.fn();
    const group = ['fields', 'outer'];
    const text = (path: string[]): UiPayload['nodes'][number] => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: path.at(-1) ?? ''},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
        component: 'craft:text',
        props: {inputType: 'text'},
        path,
        mode: 'editable',
        deltaGroup: group,
      },
    });
    const blocks = (
      path: string[],
      uids: string[],
      nodes: (scope: string[]) => UiPayload['nodes']
    ): UiPayload['nodes'][number] => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: path.at(-1) ?? ''},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
        component: 'craft:nested-element-blocks',
        props: {
          entryTypes: [{value: 'block', label: 'Block'}],
          addLabel: 'Add an entry',
          minEntries: null,
          maxEntries: null,
        },
        path,
        mode: 'editable',
        deltaGroup: group,
        uis: uids.map((uid) => ({
          scope: [...path, 'entries', uid],
          refreshable: true,
          nodes: nodes([...path, 'entries', uid]),
        })),
      },
    });
    const inner = (uids: string[]) => ({
      entries: Object.fromEntries(
        uids.map((uid) => [
          uid,
          {type: 'block', enabled: true, fields: {heading: `Heading ${uid}`}},
        ])
      ),
      sortOrder: uids,
    });

    app.unmount();
    await mount(
      {
        scope: [],
        refreshable: false,
        nodes: [
          blocks(group, ['a', 'b'], (scope) => [
            text([...scope, 'fields', 'heading']),
            blocks([...scope, 'fields', 'inner'], ['x', 'y'], (innerScope) => [
              text([...innerScope, 'fields', 'heading']),
            ]),
          ]),
        ],
        values: {
          fields: {
            outer: {
              entries: {
                a: {
                  type: 'block',
                  enabled: true,
                  fields: {heading: 'Heading a', inner: inner(['x', 'y'])},
                },
                b: {
                  type: 'block',
                  enabled: true,
                  fields: {heading: 'Heading b', inner: inner(['x', 'y'])},
                },
              },
              sortOrder: ['a', 'b'],
            },
          },
        },
        errors: [],
        globalErrors: [],
      },
      {onMutation}
    );

    const input = required(
      container.querySelector<HTMLInputElement>(
        'input[name="fields[outer][entries][b][fields][inner][entries][y][fields][heading]"]'
      ),
      'Expected the inner block’s heading input.'
    );
    input.value = 'Changed';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    // The server keeps the blocks left out and saves only the ones posted, so
    // the renderer must post both sort orders but not block a or inner block x.
    expect(onMutation).toHaveBeenLastCalledWith(
      {
        fields: {
          outer: {
            entries: {
              b: {
                fields: {
                  inner: {
                    entries: {y: {fields: {heading: 'Changed'}}},
                    sortOrder: ['x', 'y'],
                  },
                },
              },
            },
            sortOrder: ['a', 'b'],
          },
        },
      },
      'typing'
    );
  });

  it.each([
    ['a block field', ['fields', 'rows']],
    ['a control outside the block’s fields', ['rows']],
  ])(
    'submits a block whose keyed table rows were reordered, in %s',
    async (_, rowsPath) => {
      const onMutation = vi.fn();
      const blocks = nestedBlocksPayload({a: 'Heading a', b: 'Heading b'});
      const tablePath = ['fields', 'blocks', 'entries', 'a', ...rowsPath];
      const control = required(blocks.nodes[0]?.control, 'Expected blocks.');
      control.uis![0]!.nodes = [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Rows'},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
            component: 'craft:table',
            props: {columns: {label: {type: 'singleline'}}, keyed: true},
            path: tablePath,
            mode: 'editable',
            deltaGroup: ['fields', 'blocks'],
          },
        },
      ];
      Object.assign(valueAt(blocks.values, tablePath.slice(0, -1)) as object, {
        rows: {first: {label: 'First'}, second: {label: 'Second'}},
      });
      app.unmount();
      await mount(blocks, {onMutation});

      renderer.setValue(tablePath, {
        second: {label: 'Second'},
        first: {label: 'First'},
      });
      await nextTick();

      expect(
        Object.keys(
          onMutation.mock.lastCall?.[0]?.fields?.blocks?.entries ?? {}
        )
      ).toEqual(['a']);
    }
  );

  it('asks for the whole UI when a new payload reuses nested UIs it shows another way', async () => {
    const readOnly = (payload: UiPayload): UiPayload => {
      visitControls(payload.nodes, (control) =>
        Object.assign(control, {mode: 'readOnly'})
      );

      return payload;
    };
    const refresh = vi.fn(async (_values: UiValues, _scope?: string[]) =>
      readOnly(nestedBlocksPayload({a: 'A', b: 'B'}))
    );
    app.unmount();
    await mount(nestedBlocksPayload({a: 'A', b: 'B'}), {refresh});

    // The field has just become read-only, so the blocks it shows are editable.
    currentPayload.value = readOnly(
      nestedBlocksPayload({a: 'A', b: 'B'}, ['a', 'b'])
    );
    const heading = (uid: string) =>
      container.querySelector<HTMLInputElement>(
        `#ui-fields-blocks-entries-${uid}-fields-heading input`
      );
    await vi.waitFor(() => expect(heading('b')?.readOnly).toBe(true));

    expect(refresh.mock.calls.map(([, scope]) => scope)).toEqual([[]]);
    expect(heading('a')?.readOnly).toBe(true);
  });

  it('asks for the whole UI when it mounts with reused nested UIs', async () => {
    const refresh = vi.fn(async (_values: UiValues, _scope?: string[]) =>
      nestedBlocksPayload({a: 'A'})
    );
    const onMutation = vi.fn();
    app.unmount();
    await mount(nestedBlocksPayload({a: 'A'}, ['a']), {refresh, onMutation});

    await vi.waitFor(() =>
      expect(nestedBlockHeading(container, 'a')?.value).toBe('A')
    );
    expect(refresh).toHaveBeenCalledOnce();
    // The filled block's values are what the server holds, not an edit.
    expect(onMutation.mock.lastCall?.[0]).toEqual({});
  });

  it('keeps the nested UIs a new payload sends as reused', async () => {
    const path = ['fields', 'blocks'];

    app.unmount();
    await mount(nestedBlocksPayload({a: 'Heading a', b: 'Heading b'}));

    // What a server returns once block b is saved, leaving block a out.
    currentPayload.value = nestedBlocksPayload({a: 'Heading a', b: 'Saved b'}, [
      'a',
    ]);
    await nextTick();

    expect(nestedBlockHeading(container, 'a')?.value).toBe('Heading a');
    expect(
      valueAt(renderer.currentValues(), [
        ...path,
        'entries',
        'a',
        'fields',
        'heading',
      ])
    ).toBe('Heading a');
  });

  it('submits all scoped settings when one setting in a shared delta group changes', async () => {
    const onMutation = vi.fn();
    const settingsField = (name: string): UiPayload['nodes'][number] => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: name},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
        component: 'craft:text',
        props: {},
        path: ['providerSettings', name],
        mode: 'editable',
        deltaGroup: ['providerSettings'],
      },
    });
    app.unmount();
    await mount(
      {
        scope: [],
        refreshable: false,
        nodes: [
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Scope',
            component: 'craft:scope',
            uid: 'provider-settings',
            props: {},
            children: [settingsField('apiKey'), settingsField('endpoint')],
          },
        ],
        values: {
          providerSettings: {apiKey: 'old', endpoint: 'https://example.com'},
        },
        errors: [],
        globalErrors: [],
      },
      {onMutation}
    );

    const input = required(
      container.querySelector<HTMLInputElement>(
        'input[name="providerSettings[apiKey]"]'
      ),
      'Expected the scoped API key input.'
    );
    input.value = 'new';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(onMutation).toHaveBeenLastCalledWith(
      {providerSettings: {apiKey: 'new', endpoint: 'https://example.com'}},
      'typing'
    );
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="providerSettings[endpoint]"]'
      )?.value
    ).toBe('https://example.com');
  });

  it('renders the shared payload with equivalent names, values, and errors', () => {
    const placeholder = container.querySelector<HTMLInputElement>(
      'input[name="settings[placeholder]"]'
    )!;
    const mode = container.querySelector<HTMLSelectElement>(
      'select[name="settings[uiMode]"]'
    )!;

    expect(placeholder.value).toBe('Submitted placeholder');
    expect(placeholder.getAttribute('aria-invalid')).toBe('true');
    const placeholderField = placeholder.closest('craft-field')!;
    const placeholderLabel = placeholderField.querySelector<HTMLElement>(
      ':scope > [slot="label"]'
    )!;
    expect(placeholder.getAttribute('aria-labelledby')?.split(/\s+/)).toContain(
      placeholderLabel.id
    );
    expect(placeholderLabel.textContent).toContain('Placeholder Text');
    expect(
      placeholderField.querySelector(':scope > [slot="help-text"]')?.textContent
    ).toBe('The text that will be shown if the field doesn’t have a value.');
    expect(
      placeholderField.querySelector(':scope > [slot="feedback"]')?.textContent
    ).toContain('Placeholder is invalid.');
    expect(mode.value).toBe('enlarged');
    expect(container.querySelector('craft-field craft-input')).not.toBeNull();
    expect(container.querySelector('craft-field craft-select')).not.toBeNull();
    expect(container.querySelector('craft-field craft-switch')).not.toBeNull();
    expect(container.querySelector('craft-field-group')).not.toBeNull();
    expect(container.querySelector('[role="alert"]')?.textContent).toContain(
      'The settings could not be saved.'
    );
  });

  it('visually hides field labels the server marks screen-reader-only', async () => {
    const field = (
      name: string,
      props: UiPayload['nodes'][number]['props']
    ): UiPayload['nodes'][number] => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: name, ...props},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\Choice',
        component: 'craft:choice',
        props: {
          options: [{label: 'is one of', value: 'in'}],
          multiple: false,
          presentation: 'select',
        },
        path: ['settings', name],
        mode: 'editable',
        deltaGroup: ['settings', name],
      },
    });
    app.unmount();
    await mount({
      scope: ['settings'],
      refreshable: false,
      nodes: [field('hidden', {labelSrOnly: true}), field('visible', {})],
      values: {settings: {hidden: 'in', visible: 'in'}},
      errors: [],
      globalErrors: [],
    });

    // The select's own label chrome follows the field's.
    const labelSrOnly = (name: string, selector: string) =>
      container
        .querySelector(`select[name="settings[${name}]"]`)!
        .closest(selector)!
        .hasAttribute('label-sr-only');
    expect(labelSrOnly('hidden', 'craft-field')).toBe(true);
    expect(labelSrOnly('hidden', 'craft-select')).toBe(true);
    expect(labelSrOnly('visible', 'craft-field')).toBe(false);
    expect(labelSrOnly('visible', 'craft-select')).toBe(false);
  });

  it('marks only the tabs holding a field with errors', async () => {
    const tab = (uid: string, field: string): UiPayload['nodes'][number] => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
      component: 'craft:tab',
      uid,
      props: {label: uid},
      children: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: field},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
            component: 'craft:text',
            props: {},
            path: [field],
            mode: 'editable',
            deltaGroup: [field],
          },
        },
      ],
    });
    app.unmount();
    await mount({
      scope: [],
      refreshable: false,
      nodes: [tab('content', 'title'), tab('seo', 'summary')],
      values: {title: '', summary: ''},
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
      globalErrors: [],
    });

    const hasErrors = (label: string) =>
      [...container.querySelectorAll('craft-tab')]
        .find((element) => element.textContent?.trim() === label)!
        .hasAttribute('has-errors');
    expect(hasErrors('content')).toBe(true);
    expect(hasErrors('seo')).toBe(false);
  });

  it('renders a field in its outlet, where it still edits the form’s value', async () => {
    const outlet = document.createElement('div');
    document.body.append(outlet);
    app.unmount();
    await mount(choiceFieldsPayload(), {
      fieldOutlets: (layoutUid) => (layoutUid === 'moved' ? outlet : undefined),
    });

    const moved = outlet.querySelector<HTMLSelectElement>(
      'select[name="settings[moved]"]'
    );
    expect(moved).not.toBeNull();
    expect(
      container.querySelector('select[name="settings[stays]"]')
    ).not.toBeNull();
    expect(
      container.querySelector('select[name="settings[moved]"]')
    ).toBeNull();

    moved!.value = 'notIn';
    moved!.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();

    expect(renderer.currentValues()).toMatchObject({
      settings: {moved: 'notIn'},
    });
    outlet.remove();
  });

  it('keeps a nested UI’s fields in its control, even when they share an outlet’s layout UID', async () => {
    const outlet = document.createElement('div');
    document.body.append(outlet);
    const payload = choiceFieldsPayload();
    const [, moved] = payload.nodes;
    payload.nodes.push({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: 'Block', layoutUid: 'block'},
      control: {
        type: 'CraftCms\\Cms\\Ui\\Controls\\ContentBlock',
        component: 'craft:content-block',
        props: {addLabel: 'Add content'},
        path: ['settings', 'block'],
        mode: 'editable',
        deltaGroup: ['settings', 'block'],
        uis: [
          {
            scope: ['settings', 'block'],
            refreshable: false,
            nodes: [
              {
                ...moved!,
                control: {
                  ...moved!.control!,
                  path: ['settings', 'block', 'moved'],
                },
              },
            ],
          },
        ],
      },
    });
    payload.values = {
      settings: {stays: 'in', moved: 'in', block: {moved: 'in'}},
    };
    app.unmount();
    await mount(payload, {
      fieldOutlets: (layoutUid) => (layoutUid === 'moved' ? outlet : undefined),
    });

    expect(outlet.querySelectorAll('select')).toHaveLength(1);
    expect(
      outlet.querySelector('select[name="settings[moved]"]')
    ).not.toBeNull();
    expect(
      container.querySelector(
        '[data-content-block] select[name="settings[block][moved]"]'
      )
    ).not.toBeNull();
    outlet.remove();
  });

  it('badges a field’s label row', async () => {
    app.unmount();
    await mount(choiceFieldsPayload({moved: {labelBadge: 'Changed'}}));

    const badge = (name: string) =>
      container
        .querySelector(`select[name="settings[${name}]"]`)!
        .closest('craft-field')!
        .querySelector(':scope > [slot="label-badge"]');
    expect(badge('moved')?.textContent?.trim()).toBe('Changed');
    expect(badge('stays')).toBeNull();
  });

  it('displays a combobox option label for its initial value', async () => {
    const status: UiPayload = {
      scope: ['settings'],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'System Status', required: true},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Combobox',
            component: 'craft:combobox',
            props: {
              options: [
                {label: 'Online', value: '1'},
                {label: 'Offline', value: '0'},
              ],
            },
            path: ['settings', 'live'],
            mode: 'editable',
            deltaGroup: ['settings', 'live'],
          },
        },
      ],
      values: {settings: {live: '1'}},
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    await mount(status);

    const combobox = container.querySelector<HTMLElement & {value: string}>(
      'craft-combobox'
    )!;
    await vi.waitFor(() => {
      expect(combobox.value).toBe('1');
      expect(combobox.querySelector('input')?.value).toBe('Online');
    });
  });

  it.each([
    [false, ['news', 'events'], 'news'],
    [true, 'news', ['news']],
  ])(
    'shows a combobox’s value in the form it takes (multiple: %s)',
    async (multiple, value, expected) => {
      app.unmount();
      await mount({
        scope: [],
        refreshable: false,
        nodes: [
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
            component: 'craft:field',
            props: {label: 'Values'},
            control: {
              type: 'CraftCms\\Cms\\Ui\\Controls\\Combobox',
              component: 'craft:combobox',
              props: {options: [], multiple},
              path: ['values'],
              mode: 'editable',
              deltaGroup: ['values'],
            },
          },
        ],
        values: {values: value},
        errors: [],
        globalErrors: [],
      });

      expect(
        container.querySelector<HTMLElement & {value: unknown}>(
          'craft-combobox'
        )!.value
      ).toEqual(expected);
    }
  );

  it('includes editable table text-expander input changes in current values', async () => {
    const table: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
            component: 'craft:table',
            props: {
              columns: {
                fromEmail: {
                  type: 'autosuggest',
                  textExpanderTriggers: [
                    {
                      trigger: '$',
                      boundary: 'start',
                      options: [{label: '$SITE_EMAIL', value: '$SITE_EMAIL'}],
                    },
                  ],
                },
              },
              keyed: true,
            },
            path: ['siteOverrides'],
            mode: 'editable',
            deltaGroup: ['siteOverrides'],
          },
        },
      ],
      values: {
        siteOverrides: {
          'site-uid': {fromEmail: ''},
        },
      },
      errors: [],
      globalErrors: [],
    };
    tableCellUis(
      table.nodes[0]!.control!,
      ['siteOverrides'],
      ['site-uid'],
      [
        {
          key: 'fromEmail',
          type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
          component: 'craft:text',
          props: {
            textExpanderTriggers: [
              {
                trigger: '$',
                boundary: 'start',
                options: [{label: '$SITE_EMAIL', value: '$SITE_EMAIL'}],
              },
            ],
          },
        },
      ]
    );
    app.unmount();
    await mount(table);

    const input = container.querySelector<HTMLInputElement>(
      'input[name="siteOverrides[site-uid][fromEmail]"]'
    )!;
    input.value = '$SITE_EMAIL';
    input.dispatchEvent(
      new InputEvent('input', {bubbles: true, composed: true})
    );

    await vi.waitFor(() =>
      expect(renderer.currentValues()).toEqual({
        siteOverrides: {
          'site-uid': {fromEmail: '$SITE_EMAIL'},
        },
      })
    );
  });

  it('renders a table whose field value is null', async () => {
    const table: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
            component: 'craft:table',
            props: {columns: {label: {type: 'singleline'}}},
            path: ['details'],
            mode: 'editable',
            deltaGroup: ['details'],
          },
        },
      ],
      values: {details: null},
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    await mount(table);

    expect(container.textContent).not.toContain('Failed to render');
    expect(container.querySelectorAll('tbody > tr')).toHaveLength(0);
    expect(renderer.currentValues()).toEqual({details: null});
  });

  it('renders table columns in the order a new payload gives them', async () => {
    const table = (columns: string[]): UiPayload => ({
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
            component: 'craft:table',
            props: {
              columns: Object.fromEntries(
                columns.map((key) => [
                  key,
                  {type: 'singleline', heading: `Column ${key}`},
                ])
              ),
            },
            path: ['details'],
            mode: 'editable',
            deltaGroup: ['details'],
          },
        },
      ],
      values: {details: null},
      errors: [],
      globalErrors: [],
    });
    const headings = () =>
      [...container.querySelectorAll('thead th')]
        .map((th) => th.textContent?.trim())
        .filter((text) => text?.startsWith('Column'));
    app.unmount();
    await mount(table(['a', 'b']));

    currentPayload.value = table(['b', 'a']);
    await nextTick();

    expect(headings()).toEqual(['Column b', 'Column a']);
  });

  it('renders table cell errors beside scalar values', async () => {
    const table: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
            component: 'craft:table',
            props: {
              columns: {
                handle: {type: 'singleline'},
              },
              keyed: true,
              errors: {
                first: {handle: true},
                third: {handle: true},
              },
            },
            path: ['columns'],
            mode: 'editable',
            deltaGroup: ['columns'],
          },
        },
      ],
      values: {
        columns: {
          first: {handle: 'invalid-handle'},
          second: {handle: 'validHandle'},
          third: {handle: 'col3'},
        },
      },
      errors: [],
      globalErrors: [],
    };
    tableCellUis(
      table.nodes[0]!.control!,
      ['columns'],
      ['first', 'second', 'third'],
      [
        {
          key: 'handle',
          type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
          component: 'craft:text',
        },
      ]
    );
    app.unmount();
    await mount(table);

    const inputs = [
      ...container.querySelectorAll<HTMLInputElement>(
        'tbody input[type="text"]'
      ),
    ];

    expect(inputs.map((input) => input.value)).toEqual([
      'invalid-handle',
      'validHandle',
      'col3',
    ]);
    expect(
      inputs.map((input) => input.closest('td')?.classList.contains('error'))
    ).toEqual([true, false, true]);
    expect(renderer.currentValues()).toEqual(table.values);

    const successful = structuredClone(table);
    successful.nodes[0]!.control!.props.errors = {};
    currentPayload.value = successful;
    await nextTick();

    expect(container.querySelector('td.error')).toBeNull();
    expect(renderer.currentValues()).toEqual(table.values);
  });

  it('reports control changes and applies external value updates', async () => {
    const derived: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: ['name', 'summary'].map((path) => ({
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: path},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Combobox',
          component: 'craft:combobox',
          props: {options: []},
          path: [path],
          mode: 'editable',
          deltaGroup: [path],
        },
      })),
      values: {name: '', summary: ''},
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    let mutation: UiPayload['values'] = {};
    const onChange = vi.fn((change: UiChange, values: UiPayload['values']) => {
      renderer.setValue(
        ['summary'],
        `Derived from ${stringUiValue(values.name)}`,
        change.kind
      );
    });
    await mount(derived, {
      onChange,
      onMutation: (current) => (mutation = current),
    });
    const observed = observeUiChanges();
    const ui = required(
      Cp.$ui.active().find(({root}) => container.contains(root)),
      'Expected the mounted UI.'
    );
    expect(ui.getValue(['name'])).toBe('');
    expect(observed).toEqual([]);

    const name = required(
      container.querySelector<HTMLElement & {updateComplete: Promise<void>}>(
        'craft-combobox'
      ),
      'Expected the name combobox.'
    );
    await name.updateComplete;
    await flushPromises();
    const input = required(
      name.querySelector<HTMLInputElement>('input'),
      'Expected the combobox input.'
    );
    input.value = 'My Site';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await name.updateComplete;
    await flushPromises();
    await nextTick();

    expect(onChange).toHaveBeenCalledOnce();
    expect(onChange).toHaveBeenCalledWith(
      {
        kind: 'typing',
        path: ['name'],
        scope: [],
        refreshable: false,
      },
      {name: 'My Site', summary: ''}
    );
    expect(renderer.currentValues()).toEqual({
      name: 'My Site',
      summary: 'Derived from My Site',
    });
    expect(mutation).toEqual({
      name: 'My Site',
      summary: 'Derived from My Site',
    });
    expect(
      observed.map(({path, scope, value, kind}) => ({
        path,
        scope,
        value,
        kind,
      }))
    ).toEqual([
      {path: ['name'], scope: [], value: 'My Site', kind: 'typing'},
      {
        path: ['summary'],
        scope: [],
        value: 'Derived from My Site',
        kind: 'typing',
      },
    ]);
    expect(observed.every(({ui: source}) => source === ui)).toBe(true);
    expect(ui.getValue(['summary'])).toBe('Derived from My Site');
  });

  it('shows field and global errors without their emphasis markers', async () => {
    const invalid: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Date'},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
            component: 'craft:text',
            props: {},
            path: ['date'],
            mode: 'editable',
            deltaGroup: ['date'],
          },
        },
      ],
      values: {date: ''},
      errors: [{path: ['date'], messages: ['The *Date* field is required.']}],
      globalErrors: ['*Blocks* has an invalid entry.'],
    };
    app.unmount();
    await mount(invalid);

    expect(
      container.querySelector('[slot="feedback"] li')?.textContent?.trim()
    ).toBe('The Date field is required.');
    expect(
      container.querySelector('ul[role="alert"] li')?.textContent?.trim()
    ).toBe('Blocks has an invalid entry.');
  });

  it('uses a path slot to override a control without replacing UI behavior', async () => {
    const overridden: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Mode', required: true},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Choice',
            component: 'craft:choice',
            props: {options: []},
            path: ['mode'],
            mode: 'editable',
            deltaGroup: ['mode'],
          },
        },
      ],
      values: {mode: 'crop'},
      errors: [{path: ['mode'], messages: ['Choose a mode.']}],
      globalErrors: [],
    };
    const onChange = vi.fn();
    app.unmount();
    await mount(overridden, {
      onChange,
      slots: {
        mode: (slot) =>
          h(
            'button',
            {
              'data-mode-override': '',
              'data-invalid': String(slot.invalid),
              onClick: () => slot.setValue('fit'),
            },
            stringUiValue(slot.value)
          ),
      },
    });

    const button = container.querySelector<HTMLButtonElement>(
      '[data-mode-override]'
    )!;

    expect(button.textContent).toBe('crop');
    expect(button.dataset.invalid).toBe('true');
    expect(container.querySelector('craft-select')).toBeNull();
    expect(container.querySelector('[slot="feedback"]')?.textContent).toContain(
      'Choose a mode.'
    );

    button.click();
    await nextTick();

    expect(renderer.currentValues()).toEqual({mode: 'fit'});
    expect(onChange).toHaveBeenCalledWith(
      {
        kind: 'discrete',
        path: ['mode'],
        scope: [],
        refreshable: false,
      },
      {mode: 'fit'}
    );
  });

  it('fills a Slot node from the renderer’s slot of the same name', async () => {
    const withSlots: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Slot',
          component: 'craft:slot',
          uid: 'filled',
          props: {name: 'filled'},
        },
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Slot',
          component: 'craft:slot',
          uid: 'unfilled',
          props: {name: 'unfilled'},
        },
      ],
      values: {},
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    await mount(withSlots, {
      slots: {filled: () => h('button', {'data-filled': ''}, 'Edit')},
    });

    expect(
      container.querySelector('[data-ui-node="filled"] [data-filled]')
        ?.textContent
    ).toBe('Edit');
    expect(container.querySelector('[data-ui-node="unfilled"]')).toBeNull();
  });

  it('renders a flat Group’s children with no fieldset of its own', async () => {
    const flat: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
          component: 'craft:group',
          uid: 'flat',
          props: {flat: true},
          children: [
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
              component: 'craft:field',
              props: {label: 'Name'},
              control: {
                type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                component: 'craft:text',
                props: {},
                path: ['name'],
                mode: 'editable',
                deltaGroup: ['name'],
              },
            },
          ],
        },
      ],
      values: {name: 'Ada'},
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    await mount(flat);

    const group = container.querySelector('[data-ui-node="flat"]')!;

    expect(group.classList.contains('group-flat')).toBe(true);
    expect(group.querySelector('craft-field')).not.toBeNull();
    expect(container.querySelector('fieldset')).toBeNull();
  });

  it('accepts override values derived from reactive arrays', async () => {
    const overridden: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Preview Targets'},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Table',
            component: 'craft:table',
            props: {columns: {}},
            path: ['previewTargets'],
            mode: 'editable',
            deltaGroup: ['previewTargets'],
          },
        },
      ],
      values: {
        previewTargets: [{label: 'Primary', urlFormat: '{url}', refresh: true}],
      },
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    await mount(overridden, {
      slots: {
        previewTargets: (slot) =>
          h(
            'button',
            {
              'data-add-target': '',
              onClick: () => {
                if (!Array.isArray(slot.value)) {
                  throw new Error('Expected previewTargets to be an array.');
                }

                slot.setValue([
                  ...slot.value,
                  {label: '', urlFormat: '', refresh: true},
                ]);
              },
            },
            'Add a target'
          ),
      },
    });

    required(
      container.querySelector<HTMLButtonElement>('[data-add-target]'),
      'Expected the add target button.'
    ).click();
    await nextTick();

    expect(renderer.currentValues()).toEqual({
      previewTargets: [
        {label: 'Primary', urlFormat: '{url}', refresh: true},
        {label: '', urlFormat: '', refresh: true},
      ],
    });
  });

  it('does not report native control events as UI changes', async () => {
    const onChange = vi.fn();
    app.unmount();
    await mount(clonePayload(), {onChange});

    required(
      container.querySelector('craft-input'),
      'Expected the text input component.'
    ).dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();

    expect(onChange).not.toHaveBeenCalled();
  });

  it('includes hidden controls but not unowned values in complete form values', async () => {
    const hidden: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\HiddenField',
          component: 'craft:hidden-field',
          props: {},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Hidden',
            component: 'craft:hidden',
            props: {},
            path: ['siteId'],
            mode: 'editable',
            deltaGroup: ['siteId'],
          },
        },
      ],
      values: {siteId: 42, stale: 'not owned by a control'},
      errors: [],
      globalErrors: [],
    };
    app.unmount();
    await mount(hidden);

    expect(new FormData(form).get('siteId')).toBe('42');
    expect(renderer.currentValues()).toEqual({siteId: 42});
  });

  it('renders collapsible groups with the shared disclosure component', async () => {
    const collapsible = clonePayload();
    const group = required(
      collapsible.nodes[2],
      'Expected the field group node.'
    );
    delete group.props.asField;
    group.props.collapsible = true;
    group.props.width = 25;
    app.unmount();
    await mount(collapsible);

    const disclosure = container.querySelector<HTMLElement & {label: string}>(
      'craft-disclosure[data-ui-node="plain-text-field-limit"]'
    );

    expect(disclosure?.label).toBe('Field Limit');
    expect(disclosure?.classList).toContain('width-25');
    expect(
      disclosure?.querySelector(':scope > [slot="content"] > craft-field-group')
    ).not.toBeNull();
  });

  it('keeps a collapsible group open when a refresh would close it', async () => {
    const collapsible = (expanded: boolean) => {
      const payload = clonePayload();
      const group = required(payload.nodes[2], 'Expected the field group.');
      delete group.props.asField;
      Object.assign(group.props, {collapsible: true, expanded});
      return payload;
    };
    const open = () =>
      container.querySelector<HTMLElement & {open: boolean}>(
        'craft-disclosure[data-ui-node="plain-text-field-limit"]'
      )?.open;
    const refresh = vi.fn();
    app.unmount();
    await mount(collapsible(false), {refresh});
    expect(open()).toBe(false);

    for (const [count, expanded] of [true, false].entries()) {
      refresh.mockResolvedValueOnce(collapsible(expanded));
      renderer.setValues([
        {
          path: ['settings', 'placeholder'],
          value: `${count}`,
          refreshable: true,
        },
      ]);
      await vi.waitFor(() => expect(refresh).toHaveBeenCalledTimes(count + 1));
      await vi.waitFor(() => expect(open()).toBe(true));
      await nextTick();
      await nextTick();
      expect(open()).toBe(true);
    }
  });

  it('keeps nested condition changes in the surrounding UI values', async () => {
    const condition = clonePayload();
    condition.nodes = [required(condition.nodes[0], 'Expected a field.')];
    const value = {
      class: 'EntryCondition',
      conditionRules: {operator: 'and', rules: []},
    };
    condition.nodes[0]!.control = {
      type: 'CraftCms\\Cms\\Ui\\Controls\\ConditionBuilder',
      component: 'craft:condition-builder',
      props: {
        builder: {
          config: {class: 'EntryCondition'},
          value,
          rules: {},
          ruleTypes: [],
          addRuleLabel: 'Add a rule',
        },
      },
      path: ['settings', 'selectionCondition'],
      mode: 'editable',
      deltaGroup: ['settings', 'selectionCondition'],
    };
    condition.values = {settings: {selectionCondition: value}};
    app.unmount();
    await mount(condition);

    const operator = container.querySelector<HTMLSelectElement>(
      '.condition-group__operator select'
    )!;
    operator.value = 'or';
    operator.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();

    expect(renderer.currentValues()).toMatchObject({
      settings: {
        selectionCondition: {conditionRules: {operator: 'or', rules: []}},
      },
    });
  });

  it('renders a reactive payload', async () => {
    app.unmount();
    await mount(reactive(clonePayload()));

    expect(
      container.querySelector('input[name="settings[placeholder]"]')
    ).not.toBeNull();
  });

  it('gives every field an id matching its path', async () => {
    const fields = [...container.querySelectorAll<HTMLElement>('craft-field')];

    expect(fields.length).toBeGreaterThan(0);
    expect(fields.map((field) => field.id)).toContain(
      'ui-settings-placeholder'
    );
  });

  function sidebarTabsPayload(): UiPayload {
    const tab = (
      uid: string,
      label: string,
      path: string,
      sidebar = false
    ) => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
      component: 'craft:tab',
      props: sidebar ? {label, sidebar: true} : {label},
      uid,
      children: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label, width: 50},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
            component: 'craft:text',
            props: {},
            path: [path],
            mode: 'editable',
            deltaGroup: [path],
          },
        },
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: `${label} Date`},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\DateTime',
            component: 'craft:date-time',
            props: {
              showDate: true,
              showTime: false,
              showTimeZone: false,
              locale: 'en-US',
              minuteIncrement: 30,
            },
            path: [`${path}Date`],
            mode: 'editable',
            deltaGroup: [`${path}Date`],
          },
        },
      ],
    });

    return {
      scope: [],
      refreshable: false,
      nodes: [
        tab('tab-content', 'Content', 'title'),
        tab('tab-meta', 'Meta', 'slug', true),
      ],
      values: {
        title: 'Hello',
        slug: 'hello',
        titleDate: {date: '2026-01-01'},
        slugDate: {date: '2026-01-01'},
      },
      errors: [],
      globalErrors: [],
    } as unknown as UiPayload;
  }

  it('moves sidebar tabs into their outlets', async () => {
    app.unmount();
    const outlets = shallowReactive(new Map<string, HTMLElement>());
    const outlet = document.createElement('div');
    document.body.append(outlet);
    await mount(sidebarTabsPayload(), {sidebarTabOutlets: outlets});

    // With one content tab left, there's no tab strip.
    expect(container.querySelector('craft-tab')).toBeNull();
    expect(
      container.querySelector('[data-ui-tab="tab-meta"]')?.closest('[hidden]')
    ).not.toBeNull();

    outlets.set('tab-meta', outlet);
    await nextTick();

    expect(container.querySelector('[data-ui-tab="tab-meta"]')).toBeNull();
    expect(
      outlet.querySelector('[data-ui-tab="tab-meta"]')?.closest('[hidden]')
    ).toBeNull();
    // Fields span the sidebar, whatever their configured widths, and date
    // inputs fill it.
    expect(outlet.querySelector('.width-50')).toBeNull();
    expect(container.querySelector('.width-50')).not.toBeNull();
    expect(
      outlet.querySelector('craft-input-date-time')?.getAttribute('width')
    ).toBe('full');
    expect(
      container.querySelector('craft-input-date-time')?.getAttribute('width')
    ).toBe('auto');
    outlet.remove();
  });

  it('shows sidebar tabs as ordinary tabs without outlets', async () => {
    app.unmount();
    await mount(sidebarTabsPayload());

    expect(
      [...container.querySelectorAll('craft-tab')].map((tab) =>
        tab.textContent?.trim()
      )
    ).toEqual(['Content', 'Meta']);

    container.querySelectorAll<HTMLElement>('craft-tab')[1]!.click();
    await selectionSettled();

    expect(container.querySelectorAll('.width-50')).toHaveLength(2);
  });

  it('renders a tab’s fields once it’s first selected, and keeps them', async () => {
    vi.stubGlobal('requestIdleCallback', vi.fn());
    history.replaceState(null, '', location.pathname);
    app.unmount();
    await mount(sidebarTabsPayload());

    const panel = (uid: string) =>
      container.querySelector(`section[data-ui-tab="${uid}"]`);
    const tabButtons = container.querySelectorAll<HTMLElement>('craft-tab');

    expect(panel('tab-content')?.querySelector('craft-field')).not.toBeNull();
    expect(panel('tab-meta')).not.toBeNull();
    expect(panel('tab-meta')?.querySelector('craft-field')).toBeNull();

    tabButtons[1]!.click();
    await selectionSettled();

    expect(panel('tab-meta')?.querySelector('craft-field')).not.toBeNull();

    const metaInput = panel('tab-meta')?.querySelector('craft-input');
    tabButtons[0]!.click();
    await selectionSettled();

    expect(panel('tab-meta')?.classList).toContain('hidden');
    expect(panel('tab-meta')?.querySelector('craft-input')).toBe(metaInput);
  });

  it('reports its selected tab, starting from the one the hash names', async () => {
    vi.stubGlobal('requestIdleCallback', vi.fn());
    history.replaceState(null, '', `${location.pathname}#ui-tab-tab-meta-tab`);
    app.unmount();
    const activeTab = ref<string | null>(null);
    await mount(sidebarTabsPayload(), {activeTab});

    expect(activeTab.value).toBe('tab-meta');
    expect(
      container
        .querySelector('section[data-ui-tab="tab-meta"]')
        ?.querySelector('craft-field')
    ).not.toBeNull();

    container.querySelectorAll<HTMLElement>('craft-tab')[0]!.click();
    await selectionSettled();

    expect(activeTab.value).toBe('tab-content');
    history.replaceState(null, '', location.pathname);
  });

  it('reports its tab when it has only one', async () => {
    app.unmount();
    const activeTab = ref<string | null>(null);
    const payload = sidebarTabsPayload();
    await mount({...payload, nodes: payload.nodes.slice(0, 1)}, {activeTab});

    expect(activeTab.value).toBe('tab-content');
  });

  it('renders the other tabs’ fields when the browser is idle', async () => {
    const idle: Array<() => void> = [];
    vi.stubGlobal(
      'requestIdleCallback',
      vi.fn((callback: () => void) => idle.push(callback))
    );
    history.replaceState(null, '', location.pathname);
    app.unmount();
    await mount(sidebarTabsPayload());

    const meta = container.querySelector('section[data-ui-tab="tab-meta"]');
    expect(meta?.querySelector('craft-field')).toBeNull();

    idle.splice(0).forEach((callback) => callback());
    await nextTick();

    expect(meta?.querySelector('craft-field')).not.toBeNull();
    expect(meta?.classList).toContain('hidden');
  });

  it('renders its tab strip in a tabs outlet', async () => {
    app.unmount();
    const outlet = document.createElement('div');
    document.body.append(outlet);
    await mount(sidebarTabsPayload(), {tabsOutlet: outlet});

    expect(container.querySelector('craft-tabs')).toBeNull();
    expect(
      [...outlet.querySelectorAll('craft-tab')].map((tab) =>
        tab.textContent?.trim()
      )
    ).toEqual(['Content', 'Meta']);
    expect(container.querySelector('[data-ui-tab="tab-meta"]')).not.toBeNull();
    outlet.remove();
  });

  it('keeps each form’s nodes in its own outlets when two share a name', async () => {
    app.unmount();
    const formPayload = (uid: string): UiPayload => ({
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Outlet',
          component: 'craft:outlet',
          props: {name: 'cards'},
          uid: `${uid}-outlet`,
        },
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
          component: 'craft:group',
          props: {outlet: 'cards'},
          uid: `${uid}-group`,
          children: [],
        },
      ],
      values: {},
      errors: [],
      globalErrors: [],
    });
    app = createApp({
      render: () =>
        ['page', 'slideout'].map((uid) =>
          h('div', {id: uid}, [h(UiRenderer, {payload: formPayload(uid)})])
        ),
    });
    const components = createCpComponentRegistry();
    registerUiComponents(components);
    components.install(app);
    app.mount(container);
    await nextTick();
    await nextTick();

    for (const uid of ['page', 'slideout']) {
      expect(
        container.querySelector(
          `[data-ui-node="${uid}-outlet"] [data-ui-node="${uid}-group"]`
        )
      ).not.toBeNull();
    }
  });

  it('renders a labelled group under a heading, or as a fieldset when asked', async () => {
    app.unmount();
    const group = (
      uid: string,
      props: Record<string, unknown>,
      children: UiNodePayload[] = []
    ): UiNodePayload => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Group',
      component: 'craft:group',
      props: {label: uid, ...props},
      uid,
      children,
    });
    app = createApp({
      render: () =>
        h(UiRenderer, {
          payload: {
            scope: [],
            refreshable: false,
            nodes: [
              group('section', {}, [group('nested', {})]),
              group('inputs', {fieldset: true}),
            ],
            values: {},
            errors: [],
            globalErrors: [],
          },
        }),
    });
    const components = createCpComponentRegistry();
    registerUiComponents(components);
    components.install(app);
    app.mount(container);
    await nextTick();

    const heading = (uid: string, tag: string) =>
      container
        .querySelector(`[data-ui-node="${uid}"] > ${tag}`)
        ?.textContent?.trim();
    expect(container.querySelector('[data-ui-node="section"]')!.tagName).toBe(
      'DIV'
    );
    expect(heading('section', 'h2')).toBe('section');
    expect(heading('nested', 'h3')).toBe('nested');
    expect(container.querySelector('[data-ui-node="inputs"]')!.tagName).toBe(
      'FIELDSET'
    );
    expect(heading('inputs', 'legend')).toBe('inputs');
  });

  const resolvedCardError = {
    path: ['layout'],
    messages: ['Invalid card attribute.'],
    source: ['layout', 'cardView', '0'],
  };
  const savedCardError = {
    path: ['layout', 'cardView', '0'],
    messages: ['Invalid card attribute.'],
  };

  const savedGeneratedFieldError = {
    path: ['layout', 'generatedFields', 'uid-1', 'handle'],
    messages: ['Handle is already in use.'],
  };

  it.each([
    {withOutlet: true, error: resolvedCardError, flagged: ['Appearance']},
    {withOutlet: true, error: savedCardError, flagged: ['Appearance']},
    {withOutlet: true, error: savedGeneratedFieldError, flagged: ['Content']},
    {withOutlet: false, error: resolvedCardError, flagged: ['Content']},
  ])(
    'flags the tab of the outlet a control shows an error in (outlet: $withOutlet, path: $error.path)',
    async ({withOutlet, error, flagged}) => {
      app.unmount();
      await mount({
        scope: [],
        refreshable: false,
        nodes: [
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
            component: 'craft:tab',
            props: {label: 'Content'},
            uid: 'content',
            children: [
              {
                type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
                component: 'craft:field',
                props: {label: 'Layout'},
                control: {
                  type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                  component: 'craft:text',
                  props: {errorOutlets: {cards: ['cardView']}},
                  path: ['layout'],
                  mode: 'editable',
                  deltaGroup: ['layout'],
                },
              },
            ],
          },
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
            component: 'craft:tab',
            props: {label: 'Appearance'},
            uid: 'appearance',
            children: withOutlet
              ? [
                  {
                    type: 'CraftCms\\Cms\\Ui\\Nodes\\Outlet',
                    component: 'craft:outlet',
                    props: {name: 'cards'},
                    uid: 'cards',
                  },
                ]
              : [],
          },
        ],
        values: {layout: ''},
        errors: [error],
        globalErrors: [],
      });

      expect(
        [...container.querySelectorAll('craft-tab')]
          .filter((tab) => tab.hasAttribute('has-errors'))
          .map((tab) => tab.textContent?.trim())
      ).toEqual(flagged);
    }
  );

  it('renders FieldLayout tabs and semantic content', async () => {
    vi.stubGlobal('requestIdleCallback', vi.fn());
    app.unmount();
    await mount({
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
          component: 'craft:tab',
          props: {label: 'Content', icon: 'newspaper'},
          uid: 'tab-content',
          children: [
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
              component: 'craft:field',
              props: {
                label: 'Headline',
                instructions: 'Keep it short.',
                instructionsPosition: 'after',
                tip: 'Use *sentence* case.',
                tipHtml: 'Use <em>sentence</em> case.',
                warning: 'This appears **publicly**.',
                warningHtml: 'This appears <strong>publicly</strong>.',
                required: true,
                layoutUid: 'field-title',
                width: 50,
                status: 'modified',
                statusLabel: 'This field has been modified.',
              },
              control: {
                type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                component: 'craft:text',
                props: {},
                path: ['title'],
                mode: 'readOnly',
                deltaGroup: ['title'],
              },
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\MarkdownContent',
              component: 'craft:markdown-content',
              props: {
                html: '<p><strong>Editorial note</strong></p>',
                displayInPane: true,
                width: 50,
              },
              uid: 'content-note',
              children: [],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\TemplateContent',
              component: 'craft:template-content',
              props: {
                html: '<p><strong>Template note</strong></p>',
                width: 50,
              },
              uid: 'template-content',
              children: [],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Heading',
              component: 'craft:heading',
              props: {
                content: 'Details',
                description: 'Supporting copy.',
                level: 3,
                width: 100,
              },
              uid: 'heading',
              children: [],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Separator',
              component: 'craft:separator',
              props: {},
              uid: 'separator',
              children: [],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\LineBreak',
              component: 'craft:line-break',
              props: {},
              uid: 'line-break',
              children: [],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Callout',
              component: 'craft:callout',
              props: {
                html: '<p><strong>Careful</strong></p>',
                variant: 'warning',
                appearance: 'plain',
                icon: 'circle-info',
                dismissible: false,
                width: 50,
              },
              uid: 'callout',
              children: [],
            },
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Callout',
              component: 'craft:callout',
              props: {
                html: '<p>Default appearance</p>',
                variant: 'success',
                dismissible: false,
                width: 100,
              },
              uid: 'callout-default-appearance',
              children: [],
            },
          ],
        },
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
          component: 'craft:tab',
          props: {label: 'SEO'},
          uid: 'tab-seo',
          children: [
            {
              type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
              component: 'craft:field',
              props: {label: 'Slug'},
              control: {
                type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                component: 'craft:text',
                props: {},
                path: ['slug'],
                mode: 'editable',
                deltaGroup: ['slug'],
              },
            },
          ],
        },
      ],
      values: {title: 'Persisted title', slug: 'persisted-title'},
      errors: [{path: ['slug'], messages: ['Slug is already taken.']}],
      globalErrors: [],
    });

    const tab = container.querySelector<HTMLElement>(
      'section[data-ui-tab="tab-content"]'
    );
    const seoTab = container.querySelector<HTMLElement>(
      'section[data-ui-tab="tab-seo"]'
    );
    const tabButtons = [
      ...container.querySelectorAll<HTMLElement>('[role="tab"]'),
    ];
    const content = tab?.querySelector<HTMLElement>(
      '[data-ui-node="content-note"]'
    );
    const templateContent = tab?.querySelector<HTMLElement>(
      '[data-ui-node="template-content"]'
    );

    expect(tabButtons).toHaveLength(2);
    expect(
      container
        .querySelector('craft-tabs')
        ?.shadowRoot?.querySelector('[role="tablist"]')
        ?.getAttribute('aria-label')
    ).toBe('Primary fields');
    expect(container.querySelector('craft-tabs')?.nextElementSibling).toBe(tab);
    expect(tab?.nextElementSibling).toBe(seoTab);
    expect(tabButtons[0]?.getAttribute('aria-selected')).toBe('true');
    expect(tabButtons[1]?.getAttribute('aria-selected')).toBe('false');
    // the tab draws its own error icon
    expect(tabButtons[1]?.hasAttribute('has-errors')).toBe(true);
    expect(tabButtons[0]?.hasAttribute('has-errors')).toBe(false);
    // A tab's icon comes before its label; tabs without one get none.
    expect(
      tabButtons[0]
        ?.querySelector('craft-icon[slot="prefix"]')
        ?.getAttribute('name')
    ).toBe('newspaper');
    expect(tabButtons[1]?.querySelector('[slot="prefix"]')).toBeNull();
    // `craft-tabs` pairs the two in external-panel mode: the tab points at the
    // panel id this component assigned, and the panel back at the tab's own id
    // — which the strip generates, so it's matched rather than spelled out.
    expect(tabButtons[0]?.getAttribute('aria-controls')).toBe(
      'ui-tab-tab-content-tab'
    );
    expect(tab?.getAttribute('aria-labelledby')).toBe(tabButtons[0]?.id);
    expect(tabButtons[0]?.id).toBeTruthy();
    expect(tab?.classList).not.toContain('hidden');
    expect(seoTab?.classList).toContain('hidden');
    expect(seoTab?.querySelector('craft-field')).not.toBeNull();

    tabButtons[1]!.click();
    await nextTick();

    expect(tab?.classList).toContain('hidden');
    expect(seoTab?.classList).not.toContain('hidden');
    expect(tabButtons[1]?.getAttribute('aria-selected')).toBe('true');

    // `craft-tabs` claims the navigation keys on keydown but moves the
    // selection on keyup, so a realistic press is both.
    tabButtons[1]!.dispatchEvent(
      new KeyboardEvent('keydown', {key: 'Home', bubbles: true})
    );
    tabButtons[1]!.dispatchEvent(
      new KeyboardEvent('keyup', {key: 'Home', bubbles: true})
    );
    await nextTick();

    expect(tab?.classList).not.toContain('hidden');
    expect(seoTab?.classList).toContain('hidden');
    expect(document.activeElement).toBe(tabButtons[0]);
    expect(
      tab?.querySelector('craft-field')?.classList.contains('width-50')
    ).toBe(true);
    expect(tab?.querySelector('craft-field')?.dataset.layoutElement).toBe(
      'field-title'
    );
    const statusField = tab?.querySelector('craft-field') as
      | (HTMLElement & {status?: string; statusLabel?: string})
      | null;
    await (statusField as unknown as {updateComplete?: Promise<unknown>})
      ?.updateComplete;
    expect(statusField?.status).toBe('modified');
    expect(statusField?.statusLabel).toBe('This field has been modified.');
    // The status name rides on the host (reflected, and on the wrapper's
    // `form-field--*` class); the indicator itself just marks the spot.
    expect(
      statusField?.shadowRoot?.querySelector('.form-field__status-indicator')
    ).not.toBeNull();
    expect(tab?.querySelector('[slot="tip"] em')?.textContent).toBe('sentence');
    expect(tab?.querySelector('[slot="warning"] strong')?.textContent).toBe(
      'publicly'
    );
    expect(content?.localName).toBe('craft-pane');
    expect(content?.getAttribute('appearance')).toBe('outline-fill');
    expect(content?.classList.contains('prose')).toBe(true);
    expect(content?.classList.contains('width-50')).toBe(true);
    expect(content?.querySelector('strong')?.textContent).toBe(
      'Editorial note'
    );
    expect(templateContent?.inert).toBe(true);
    expect(templateContent?.classList.contains('width-50')).toBe(true);
    expect(templateContent?.querySelector('strong')?.textContent).toBe(
      'Template note'
    );
    const heading = tab?.querySelector('[data-ui-node="heading"]');
    expect(heading?.querySelector('h3')?.textContent).toBe('Details');
    expect(heading?.querySelector('h3')?.classList).toContain('cp-h3');
    expect(heading?.querySelector('p')?.textContent).toBe('Supporting copy.');
    expect(heading?.querySelector('p')?.classList).toContain('my-0');
    expect(heading?.classList).toContain('gap-1');
    expect(tab?.querySelector('hr[data-ui-node="separator"]')).not.toBeNull();
    expect(
      tab?.querySelector('[data-ui-node="line-break"]')?.classList
    ).toContain('line-break');
    const callout = tab?.querySelector<
      HTMLElement & {
        updateComplete: Promise<void>;
        appearance: string;
        icon: string;
      }
    >('craft-callout[data-ui-node="callout"]');
    await callout?.updateComplete;

    expect(callout?.textContent).toContain('Careful');
    expect(callout?.appearance).toBe('plain');
    expect(callout?.icon).toBe('circle-info');
    expect(
      callout?.shadowRoot?.querySelector('craft-icon')?.getAttribute('name')
    ).toBe('circle-info');
    const defaultAppearanceCallout = tab?.querySelector<
      HTMLElement & {appearance: string}
    >('craft-callout[data-ui-node="callout-default-appearance"]');

    expect(defaultAppearanceCallout?.appearance).toBe('outline-fill');
  });

  it('renders server-localized copy unchanged', async () => {
    const localized = clonePayload();
    required(localized.nodes[0], 'Expected the first field node.').props.label =
      'UI-Modus';
    app.unmount();
    await mount(localized);

    expect(
      container.querySelector('craft-field > [slot="label"]')?.textContent
    ).toBe('UI-Modus');
  });

  it('invalidates the complete UI when a payload component is not registered', async () => {
    const invalid = clonePayload();
    Object.assign(
      required(invalid.nodes[0], 'Expected the first field node.'),
      {component: 'craft:missing'}
    );
    app.unmount();
    await mount(invalid);

    const submission = new Event('submit', {cancelable: true});

    expect(container.querySelector('[role="alert"]')?.textContent).toContain(
      'craft:missing'
    );
    expect(container.querySelector('[role="alert"]')?.textContent).toContain(
      required(invalid.nodes[0], 'Expected the invalid field node.').type
    );
    expect(container.querySelector('input')).toBeNull();
    expect(form.dispatchEvent(submission)).toBe(false);
  });

  it('renders missing persisted providers without submitting their values', async () => {
    const missing = clonePayload();
    missing.nodes = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Missing',
        component: 'craft:missing-node',
        props: {
          provider: 'Acme\\UI definitions\\MissingLayoutElement',
          error:
            'UI Node provider [Acme\\UI definitions\\MissingLayoutElement] is unavailable.',
          pluginName: 'Missing Node Plugin',
          action: {
            label: 'Enable',
            url: '/settings/plugins/missing-node-plugin/enable',
            method: 'post',
          },
        },
        uid: 'missing-node',
        children: [],
      },
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Unavailable field'},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Missing',
          component: 'craft:missing-control',
          props: {
            provider: 'Acme\\UI definitions\\MissingField',
            error:
              'UI Control provider [Acme\\UI definitions\\MissingField] is unavailable.',
            pluginName: 'Missing Control Plugin',
            action: {
              label: 'Install',
              url: '/settings/plugins/missing-control-plugin/install',
              method: 'post',
            },
          },
          path: ['settings', 'missing'],
          mode: 'disabled',
          deltaGroup: ['settings', 'missing'],
        },
      },
    ];
    missing.values = {settings: {missing: 'Original content'}};
    app.unmount();
    await mount(missing);

    const placeholders = container.querySelectorAll('craft-missing-component');

    expect(placeholders[0]?.error).toContain(
      'Acme\\UI definitions\\MissingLayoutElement'
    );
    expect(placeholders[1]?.error).toContain(
      'Acme\\UI definitions\\MissingField'
    );
    expect(placeholders[0]?.pluginName).toBe('Missing Node Plugin');
    expect(placeholders[1]?.pluginName).toBe('Missing Control Plugin');
    expect(placeholders[1]?.slot).toBe('input');
    expect(
      placeholders[0]?.querySelector<HTMLButtonElement>('[slot="action"]')
        ?.formAction
    ).toContain('/settings/plugins/missing-node-plugin/enable');
    expect(
      placeholders[1]?.querySelector<HTMLButtonElement>('[slot="action"]')
        ?.formAction
    ).toContain('/settings/plugins/missing-control-plugin/install');
    expect(
      placeholders[0]?.querySelector<HTMLButtonElement>('[slot="action"]')?.form
    ).toBe(form);
    expect(container.querySelector('input, select, textarea')).toBeNull();
    expect(Object.fromEntries(new FormData(form))).not.toHaveProperty(
      'settings[missing]'
    );
  });

  it('renders and submits test plugin Node and Control types', async () => {
    const pluginPayload = clonePayload();
    pluginPayload.nodes[0] = {
      type: 'CraftCms\\Cms\\Tests\\TestClasses\\TestPlugin\\src\\UI\\Nodes\\Notice',
      component: 'test-plugin:notice',
      props: {message: 'Provided by the test plugin'},
      uid: 'plugin-notice',
      children: [],
    };
    const pluginControl = required(
      required(pluginPayload.nodes[1], 'Expected the plugin field node.')
        .control,
      'Expected the plugin field control.'
    );
    Object.assign(pluginControl, {
      type: 'CraftCms\\Cms\\Tests\\TestClasses\\TestPlugin\\src\\Ui\\Controls\\Slug',
      component: 'test-plugin:slug',
    });
    pluginControl.props = {placeholder: 'plugin-slug'};
    app.unmount();
    await mount(pluginPayload, {
      registerComponents: registerTestPluginUiComponents,
    });
    const observed = observeUiChanges();

    const input = required(
      container.querySelector<HTMLInputElement>('[data-test-plugin-control]'),
      'Expected the test plugin control.'
    );

    expect(
      container.querySelector('[data-test-plugin-notice]')?.textContent
    ).toContain('Provided by the test plugin');
    expect(input.name).toBe('settings[placeholder]');
    expect(input.placeholder).toBe('plugin-slug');
    input.value = 'plugin-submitted';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
    expect(Object.fromEntries(new FormData(form))).toMatchObject({
      'settings[placeholder]': 'plugin-submitted',
    });
    expect(
      observed.map(({path, value, kind}) => ({path, value, kind}))
    ).toEqual([
      {
        path: ['settings', 'placeholder'],
        value: 'plugin-submitted',
        kind: 'typing',
      },
    ]);
  });

  it.each([
    [
      'loader failures',
      () => Promise.reject(new Error('Test plugin loader failed.')),
      'Test plugin loader failed.',
    ],
    [
      'renderer exceptions',
      defineComponent({
        setup() {
          throw new Error('Test plugin renderer failed.');
        },
      }),
      'Test plugin renderer failed.',
    ],
  ] satisfies Array<[string, CpComponentRegistration, string]>)(
    'invalidates the complete UI on %s',
    async (_, component, message) => {
      const invalid = clonePayload();
      Object.assign(
        required(invalid.nodes[0], 'Expected the first field node.'),
        {component: 'test-plugin:broken'}
      );
      app.unmount();
      await mount(invalid, {
        components: {'test-plugin:broken': component},
      });

      await vi.waitFor(() => {
        expect(
          container.querySelector('[role="alert"]')?.textContent
        ).toContain(message);
      });

      const submission = new Event('submit', {cancelable: true});

      expect(container.querySelector('input')).toBeNull();
      expect(form.dispatchEvent(submission)).toBe(false);
    }
  );

  it('keeps the ordinary nested submission shape after edits', async () => {
    const placeholder = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      ),
      'Expected the placeholder input.'
    );
    placeholder.value = 'Changed in Vue';
    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(Object.fromEntries(new FormData(form))).toMatchObject({
      'settings[placeholder]': 'Changed in Vue',
      'settings[uiMode]': 'enlarged',
      'settings[code]': '1',
    });
  });

  it('only refreshes when a reactive control changes', async () => {
    vi.useFakeTimers();
    const refresh = vi.fn(
      async (values: UiPayload['values']): Promise<UiPayload> => ({
        ...basePayload,
        values: {settings: values},
      })
    );
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      refreshable.nodes[1],
      'Expected the placeholder field node.'
    ).control!.reactive = true;
    await mount(refreshable, {refresh});

    const mode = required(
      container.querySelector<HTMLSelectElement>(
        'select[name="settings[uiMode]"]'
      ),
      'Expected the UI mode input.'
    );
    mode.value = 'normal';
    mode.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();
    await vi.advanceTimersByTimeAsync(1000);

    expect(refresh).not.toHaveBeenCalled();

    const placeholder = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      ),
      'Expected the placeholder input.'
    );
    placeholder.value = 'Changed in Vue';
    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    await vi.advanceTimersByTimeAsync(999);
    expect(refresh).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(1);

    expect(refresh).toHaveBeenCalledOnce();
    expect(refresh).toHaveBeenCalledWith(
      expect.objectContaining({placeholder: 'Changed in Vue'}),
      ['settings']
    );

    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
    await vi.advanceTimersByTimeAsync(1000);
    expect(refresh).toHaveBeenCalledOnce();
    vi.useRealTimers();
  });

  it('refreshes once after setting several refreshable values', async () => {
    const refresh = vi.fn(() => new Promise<UiPayload>(() => {}));
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    await mount(refreshable, {refresh});

    renderer.setValues([
      {path: ['settings', 'placeholder'], value: 'First', refreshable: true},
      {path: ['settings', 'summary'], value: 'Second', refreshable: true},
    ]);
    await flushPromises();

    expect(refresh).toHaveBeenCalledTimes(1);
    expect(refresh).toHaveBeenCalledWith(
      expect.objectContaining({placeholder: 'First', summary: 'Second'}),
      expect.anything()
    );
  });

  it('refreshes immediately when a reactive combobox option is selected', async () => {
    const refresh = vi.fn(() => new Promise<UiPayload>(() => {}));
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    const mode = required(
      refreshable.nodes[0],
      'Expected the UI mode field node.'
    );
    mode.control!.reactive = true;
    Object.assign(mode.control!, {
      component: 'craft:combobox',
      props: {
        options: [
          {label: 'Normal', value: 'normal'},
          {label: 'Enlarged', value: 'enlarged'},
        ],
      },
    });
    await mount(refreshable, {refresh});

    const combobox = required(
      container.querySelector<HTMLElement & {value: string}>('craft-combobox'),
      'Expected the UI mode combobox.'
    );
    await vi.waitFor(() => {
      expect(combobox.value).toBe('enlarged');
      expect(container.querySelectorAll('craft-option')).toHaveLength(2);
    });
    await flushPromises();
    const normal = required(
      [...container.querySelectorAll<HTMLElement>('craft-option')].find(
        (option) => option.textContent?.trim() === 'Normal'
      ),
      'Expected the Normal option.'
    );
    normal.click();
    await flushPromises();
    await nextTick();

    expect(refresh.mock.calls).toEqual([
      [expect.objectContaining({uiMode: 'normal'}), ['settings']],
    ]);
  });

  it('reports input on the combobox as typing', async () => {
    const onChange = vi.fn();
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    const mode = required(
      refreshable.nodes[0],
      'Expected the UI mode field node.'
    );
    mode.control!.reactive = true;
    Object.assign(mode.control!, {
      component: 'craft:combobox',
      props: {options: []},
    });
    await mount(refreshable, {onChange});

    const combobox = required(
      container.querySelector<HTMLElement & {value: string}>('craft-combobox'),
      'Expected the UI mode combobox.'
    );
    onChange.mockClear();
    combobox.value = 'custom';
    await Promise.resolve();
    combobox.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(onChange).toHaveBeenCalledWith(
      {
        kind: 'typing',
        path: ['settings', 'uiMode'],
        scope: ['settings'],
        refreshable: true,
      },
      expect.objectContaining({
        settings: expect.objectContaining({uiMode: 'custom'}),
      })
    );
  });

  it.each([
    ['reactive action under a non-reactive field', false, true, 1],
    ['non-reactive action under a reactive field', true, false, 0],
  ] as const)(
    'uses the action control reactivity for a %s',
    async (_, fieldReactive, actionReactive, expectedRefreshes) => {
      const refresh = vi.fn(() => new Promise<UiPayload>(() => {}));
      app.unmount();
      const refreshable = clonePayload();
      Object.assign(refreshable, {refreshable: true});
      const field = required(
        refreshable.nodes[0],
        'Expected the UI mode field node.'
      );
      field.control!.reactive = fieldReactive;
      field.children = [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Action',
          component: 'craft:action',
          props: {},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Lightswitch',
            component: 'craft:lightswitch',
            props: {},
            path: ['settings', 'hidden'],
            mode: 'editable',
            deltaGroup: ['settings', 'hidden'],
            reactive: actionReactive,
          },
        },
      ];
      Object.assign(refreshable.values.settings as UiValues, {
        hidden: false,
      });
      await mount(refreshable, {refresh});
      refresh.mockClear();

      const lightswitch = required(
        container.querySelector<HTMLElement & {checked: boolean}>(
          'craft-switch[name="settings[hidden]"]'
        ),
        'Expected the action lightswitch.'
      );
      toggleChoice(lightswitch, true);
      await nextTick();

      expect(refresh).toHaveBeenCalledTimes(expectedRefreshes);
    }
  );

  it('renders a Hidden control nested in an Action node', async () => {
    app.unmount();
    const withHiddenAction = clonePayload();
    const field = required(
      withHiddenAction.nodes[0],
      'Expected the UI mode field node.'
    );
    field.children = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Action',
        component: 'craft:action',
        props: {},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Hidden',
          component: 'craft:hidden',
          props: {},
          path: ['settings', 'operator'],
          mode: 'editable',
          deltaGroup: ['settings', 'operator'],
        },
      },
    ];
    Object.assign(withHiddenAction.values.settings as UiValues, {
      operator: 'in',
    });
    await mount(withHiddenAction);

    expect(
      container.querySelector('input[type="hidden"][name="settings[operator]"]')
    ).toHaveProperty('value', 'in');
  });

  it('shows a loading state on the group linked to the refreshing field', async () => {
    vi.useFakeTimers();
    let completeRefresh: (payload: UiPayload) => void = () => {};
    const refresh = vi.fn(
      () =>
        new Promise<UiPayload>((resolve) => {
          completeRefresh = resolve;
        })
    );
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      refreshable.nodes[1],
      'Expected the placeholder field node.'
    ).control!.reactive = true;
    required(
      refreshable.nodes[2],
      'Expected the field limit group.'
    ).props.dependsOn = ['settings', 'placeholder'];
    required(
      refreshable.nodes[3],
      'Expected the behavior group.'
    ).props.dependsOn = ['settings', 'uiMode'];
    await mount(refreshable, {refresh});

    const placeholder = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      ),
      'Expected the placeholder input.'
    );
    placeholder.value = 'Changed in Vue';
    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    const linkedGroup = required(
      container.querySelector<HTMLElement>(
        '[data-ui-node="plain-text-field-limit"]'
      ),
      'Expected the linked group.'
    );
    const otherGroup = required(
      container.querySelector<HTMLElement>(
        '[data-ui-node="plain-text-behavior"]'
      ),
      'Expected the other group.'
    );

    expect(linkedGroup.hasAttribute('aria-busy')).toBe(false);
    expect(linkedGroup.querySelector('craft-spinner')).toBeNull();
    expect(otherGroup.querySelector('craft-spinner')).toBeNull();
    expect(refresh).not.toHaveBeenCalled();

    await vi.advanceTimersByTimeAsync(1000);
    expect(refresh).toHaveBeenCalledOnce();
    await vi.advanceTimersByTimeAsync(199);
    expect(linkedGroup.hasAttribute('aria-busy')).toBe(false);
    expect(linkedGroup.querySelector('craft-spinner')).toBeNull();

    completeRefresh(structuredClone(refreshable));
    await Promise.resolve();
    await nextTick();
    await vi.advanceTimersByTimeAsync(1);

    expect(linkedGroup.hasAttribute('aria-busy')).toBe(false);
    expect(linkedGroup.querySelector('craft-spinner')).toBeNull();

    placeholder.value = 'Changed again';
    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await vi.advanceTimersByTimeAsync(1000);
    expect(refresh).toHaveBeenCalledTimes(2);
    expect(linkedGroup.hasAttribute('aria-busy')).toBe(false);
    expect(linkedGroup.querySelector('craft-spinner')).toBeNull();

    await vi.advanceTimersByTimeAsync(200);
    expect(linkedGroup.getAttribute('aria-busy')).toBe('true');
    expect(linkedGroup.querySelector('craft-spinner')).not.toBeNull();

    completeRefresh(structuredClone(refreshable));
    await Promise.resolve();
    await nextTick();

    expect(linkedGroup.hasAttribute('aria-busy')).toBe(false);
    expect(linkedGroup.querySelector('craft-spinner')).toBeNull();
    vi.useRealTimers();
  });

  it('keeps the active text expander suggestion across a form refresh', async () => {
    vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(1);
    vi.useFakeTimers();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      refreshable.nodes[1],
      'Expected the placeholder field node.'
    ).control!.reactive = true;
    refreshable.nodes[1]!.control!.props.textExpanderTriggers = [
      {
        trigger: '@',
        boundary: 'anywhere',
        options: [
          {label: 'Brad', value: '@brad'},
          {label: 'Brandon', value: '@brandon'},
        ],
      },
    ];
    const refresh = vi.fn(async (values: UiPayload['values']) => ({
      ...structuredClone(refreshable),
      values: {settings: values},
    })) as unknown as (values: UiPayload['values']) => Promise<UiPayload>;
    app.unmount();
    await mount(refreshable, {refresh});

    const target = container.querySelector<HTMLInputElement>(
      'input[name="settings[placeholder]"]'
    )!;
    const expander = container.querySelector<
      HTMLElement & {
        updateComplete: Promise<unknown>;
      }
    >('craft-text-expander')!;
    await expander.updateComplete;
    target.focus();
    target.value = '@b';
    target.setSelectionRange(2, 2);
    target.dispatchEvent(new InputEvent('input', {bubbles: true}));
    await nextTick();

    const initialOptions = expander.querySelectorAll('craft-option');
    expect(initialOptions).toHaveLength(2);
    await vi.waitFor(() =>
      expect(initialOptions[0]!.getAttribute('aria-selected')).toBe('true')
    );
    target.dispatchEvent(
      new KeyboardEvent('keydown', {key: 'ArrowDown', bubbles: true})
    );
    expect(initialOptions[1]!.getAttribute('aria-selected')).toBe('true');

    await vi.advanceTimersByTimeAsync(1000);
    await nextTick();
    await expander.updateComplete;

    expect(refresh).toHaveBeenCalledOnce();
    const refreshedOptions = expander.querySelectorAll('craft-option');
    await vi.waitFor(() =>
      expect(
        Array.from(refreshedOptions).some(
          (option) => option.getAttribute('aria-selected') === 'true'
        )
      ).toBe(true)
    );
    expect(refreshedOptions[1]!.getAttribute('aria-selected')).toBe('true');
    vi.useRealTimers();
  });

  it('refreshes discrete changes immediately', async () => {
    vi.useFakeTimers();
    const refresh = vi.fn(
      async (values: UiPayload['values']): Promise<UiPayload> => ({
        ...basePayload,
        values,
      })
    );
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      required(refreshable.nodes[3], 'Expected the behavior field group.')
        .children?.[0],
      'Expected the code field node.'
    ).control!.reactive = true;
    await mount(refreshable, {refresh});

    const lightswitch = required(
      container.querySelector('craft-switch'),
      'Expected the lightswitch control.'
    );
    toggleChoice(lightswitch, false);
    await nextTick();

    expect(refresh).toHaveBeenCalledOnce();
    vi.useRealTimers();
  });

  it('applies an in-flight refresh when its value is reported again before it answers', async () => {
    let completeRefresh: (payload: UiPayload) => void = () => {};
    const refresh = vi.fn(
      () =>
        new Promise<UiPayload>((resolve) => {
          completeRefresh = resolve;
        })
    );
    app.unmount();
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      required(refreshable.nodes[3], 'Expected the behavior field group.')
        .children?.[0],
      'Expected the code field node.'
    ).control!.reactive = true;
    await mount(refreshable, {refresh});

    const lightswitch = required(
      container.querySelector('craft-switch'),
      'Expected the lightswitch control.'
    );
    toggleChoice(lightswitch, false);
    await nextTick();
    toggleChoice(lightswitch, false);
    await nextTick();

    const refreshed = clonePayload();
    required(
      refreshed.nodes[1],
      'Expected the placeholder field node.'
    ).props.label = 'Updated presentation';
    completeRefresh(refreshed);
    await Promise.resolve();
    await nextTick();

    expect(refresh).toHaveBeenCalledOnce();
    expect(container.textContent).toContain('Updated presentation');
  });

  it('ignores stale refreshes and retains the last valid presentation on failure', async () => {
    vi.useFakeTimers();
    const requests: Array<{
      resolve: (payload: UiPayload) => void;
      reject: () => void;
    }> = [];
    const refresh = vi.fn(
      () =>
        new Promise<UiPayload>((resolve, reject) => {
          requests.push({resolve, reject});
        })
    );
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      refreshable.nodes[1],
      'Expected the placeholder field node.'
    ).control!.reactive = true;
    app.unmount();
    await mount(refreshable, {refresh});

    async function changePlaceholder(value: string, settle = true) {
      const input = required(
        container.querySelector<HTMLInputElement>(
          'input[name="settings[placeholder]"]'
        ),
        'Expected the placeholder input.'
      );
      input.value = value;
      input.dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();

      if (settle) {
        await vi.advanceTimersByTimeAsync(1000);
      }
    }
    await changePlaceholder('First');
    await changePlaceholder('Second', false);

    const stale = clonePayload();
    required(
      stale.nodes[1],
      'Expected the placeholder field node.'
    ).props.label = 'Stale presentation';
    required(requests[0], 'Expected the stale refresh request.').resolve(stale);
    await Promise.resolve();
    await nextTick();
    expect(container.textContent).not.toContain('Stale presentation');

    await vi.advanceTimersByTimeAsync(1000);

    const newest = clonePayload();
    Object.assign(newest, {refreshable: true});
    required(
      newest.nodes[1],
      'Expected the placeholder field node.'
    ).control!.reactive = true;
    required(
      newest.nodes[1],
      'Expected the placeholder field node.'
    ).props.label = 'Newest presentation';
    required(requests[1], 'Expected the newest refresh request.').resolve(
      newest
    );
    await Promise.resolve();
    await nextTick();

    expect(container.textContent).toContain('Newest presentation');
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      )?.value
    ).toBe('Second');

    await changePlaceholder('Third');
    required(requests[2], 'Expected the failed refresh request.').reject();
    await Promise.resolve();
    await nextTick();
    expect(container.textContent).toContain('Newest presentation');
    vi.useRealTimers();
  });

  it('applies an active reactive refresh after a non-reactive edit', async () => {
    vi.useFakeTimers();
    let completeRefresh: (payload: UiPayload) => void = () => {};
    const refresh = vi.fn(
      () =>
        new Promise<UiPayload>((resolve) => {
          completeRefresh = resolve;
        })
    );
    const refreshable = clonePayload();
    Object.assign(refreshable, {refreshable: true});
    required(
      refreshable.nodes[1],
      'Expected the placeholder field node.'
    ).control!.reactive = true;
    app.unmount();
    await mount(refreshable, {refresh});

    const placeholder = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      ),
      'Expected the placeholder input.'
    );
    placeholder.value = 'Changed';
    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await vi.advanceTimersByTimeAsync(1000);

    const mode = required(
      container.querySelector<HTMLSelectElement>(
        'select[name="settings[uiMode]"]'
      ),
      'Expected the UI mode input.'
    );
    mode.value = 'normal';
    mode.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();

    const refreshed = clonePayload();
    required(
      refreshed.nodes[1],
      'Expected the placeholder field node.'
    ).props.label = 'Updated presentation';
    completeRefresh(refreshed);
    await Promise.resolve();
    await nextTick();

    expect(container.textContent).toContain('Updated presentation');
    expect(renderer.currentValues()).toMatchObject({
      settings: {placeholder: 'Changed', uiMode: 'normal'},
    });
    vi.useRealTimers();
  });

  it('retains removed values without including them in submissions', async () => {
    let mutation: UiPayload['values'] = {};
    app.unmount();
    await mount(clonePayload(), {
      onMutation: (value) => (mutation = value),
    });

    const placeholder = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      ),
      'Expected the placeholder input.'
    );
    placeholder.value = 'Unsaved';
    placeholder.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    const refreshed = clonePayload();
    refreshed.nodes = refreshed.nodes.filter(
      (node) => node.control?.path.at(-1) !== 'placeholder'
    );
    const refreshedSettings = refreshed.values.settings;
    if (
      !(refreshedSettings instanceof Object) ||
      Array.isArray(refreshedSettings)
    ) {
      throw new Error('Expected settings values to be an object.');
    }
    Object.assign(refreshedSettings, {uiMode: 'normal'});
    currentPayload.value = refreshed;
    await nextTick();

    expect(mutation).not.toHaveProperty('settings.placeholder');
    expect(renderer.currentValues()).not.toHaveProperty('settings.placeholder');

    currentPayload.value = clonePayload();
    await nextTick();
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      )?.value
    ).toBe('Unsaved');
    expect(renderer.currentValues()).toHaveProperty(
      'settings.placeholder',
      'Unsaved'
    );
    expect(
      container
        .querySelector('input[name="settings[placeholder]"]')
        ?.closest('[data-ui-touched]')
        ?.getAttribute('data-ui-touched')
    ).toBe('true');

    renderer.advanceBaseline();
    expect(mutation).toEqual({});
  });

  /**
   * A refresh keeps unsaved values because the client owns them. Discarding is
   * the one case where it doesn't — the user has thrown them away — so the host
   * says so explicitly rather than a payload arriving meaning it implicitly.
   */
  it('drops unsaved values when the host resets the UI', async () => {
    let mutation: UiPayload['values'] = {};
    app.unmount();
    await mount(clonePayload(), {
      onMutation: (value) => (mutation = value),
    });

    const placeholder = () =>
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      )!;
    placeholder().value = 'Unsaved';
    placeholder().dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(mutation).toHaveProperty('settings.placeholder', 'Unsaved');

    // The canonical payload arriving on its own leaves the edit alone.
    currentPayload.value = clonePayload();
    await nextTick();

    expect(placeholder().value).toBe('Unsaved');

    renderer.resetValues();
    await nextTick();

    expect(placeholder().value).toBe('Submitted placeholder');
    expect(renderer.currentValues()).toHaveProperty(
      'settings.placeholder',
      'Submitted placeholder'
    );
    // Nothing left to submit, and nothing left touched.
    expect(mutation).toEqual({});
    expect(
      placeholder()
        .closest('[data-ui-touched]')
        ?.getAttribute('data-ui-touched')
    ).not.toBe('true');
  });

  /**
   * What a save wrote can differ from what was sent, as when applying a draft
   * replaces the nested entries created in it, and the payload its response
   * renders is the record of it. Edits made while it was out are still unsaved.
   */
  it('takes the values a successful submission’s response rendered', async () => {
    let mutation: UiPayload['values'] = {};
    app.unmount();
    await mount(clonePayload(), {
      onMutation: (value) => (mutation = value),
    });

    const placeholder = () =>
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      )!;
    placeholder().value = 'Sent';
    placeholder().dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    renderer.setSubmitting(true);
    const mode = container.querySelector<HTMLSelectElement>(
      'select[name="settings[uiMode]"]'
    )!;
    mode.value = 'normal';
    mode.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();

    const response = clonePayload();
    Object.assign(response.values.settings as UiValues, {
      placeholder: 'Saved',
    });
    currentPayload.value = response;
    await nextTick();
    renderer.advanceBaseline();
    renderer.setSubmitting(false);
    await nextTick();

    expect(placeholder().value).toBe('Saved');
    expect(renderer.currentValues()).toMatchObject({
      settings: {placeholder: 'Saved', uiMode: 'normal'},
    });
    expect(mutation).toHaveProperty('settings.uiMode', 'normal');

    // What the server saved is the baseline now.
    mode.value = 'enlarged';
    mode.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();

    expect(mutation).toEqual({});
  });

  /**
   * Applying a draft replaces the nested entries created in it, so the blocks
   * the save sent come back under new UIDs, in the order they were sent.
   */
  it('keeps edits made during a save on the blocks that replaced theirs', async () => {
    let mutation: UiPayload['values'] = {};
    app.unmount();
    await mount(matrixPayload(['draft-a', 'draft-b'], ['A', 'B']), {
      onMutation: (value) => (mutation = value),
    });

    renderer.setSubmitting(true);
    // Moved and edited while the save is out.
    renderer.setValue(['settings', 'matrix'], {
      entries: {
        'draft-a': {type: 'text', heading: 'A, edited'},
        'draft-b': {type: 'text', heading: 'B'},
      },
      sortOrder: ['draft-b', 'draft-a'],
    });
    await nextTick();

    const response = matrixPayload(['saved-a', 'saved-b'], ['A', 'B']);
    // What the server added to a block saved, which the client never held.
    Object.assign(
      (
        ((response.values.settings as UiValues).matrix as UiValues)
          .entries as UiValues
      )['saved-a'] as UiValues,
      {body: 'Server default'}
    );
    currentPayload.value = response;
    await nextTick();
    renderer.advanceBaseline();
    renderer.setSubmitting(false);
    await nextTick();

    expect(renderer.currentValues()).toMatchObject({
      settings: {
        matrix: {
          entries: {
            'saved-a': {heading: 'A, edited', body: 'Server default'},
            'saved-b': {heading: 'B'},
          },
          sortOrder: ['saved-b', 'saved-a'],
        },
      },
    });
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[matrix][entries][saved-a][heading]"]'
      )?.value
    ).toBe('A, edited');
    expect(mutation).toHaveProperty('settings.matrix.sortOrder', [
      'saved-b',
      'saved-a',
    ]);
  });

  it('still marks an edit made in a replaced block during a save as unsaved', async () => {
    app.unmount();
    await mount(matrixPayload(['draft-a'], ['A']));

    renderer.setSubmitting(true);
    renderer.setValue(
      ['settings', 'matrix', 'entries', 'draft-a', 'heading'],
      'A, edited'
    );
    await nextTick();

    currentPayload.value = matrixPayload(['saved-a'], ['A']);
    await nextTick();
    renderer.advanceBaseline();
    renderer.setSubmitting(false);
    await nextTick();

    expect(
      container
        .querySelector('[name="settings[matrix]"]')
        ?.closest('craft-field')
        ?.getAttribute('status')
    ).toBe('modified');
  });

  /**
   * A save's response holds back the tabs that don't show as the page loads,
   * so a Matrix field on one of them is settled once the tab arrives.
   */
  it('settles a deferred tab’s fields once the tab arrives after a save', async () => {
    const tabbed = (uids: string[], deferred: boolean): UiPayload => {
      const matrix = matrixPayload(
        uids,
        uids.map(() => 'Heading')
      );

      return {
        ...matrix,
        values: deferred ? {} : matrix.values,
        nodes: [
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
            component: 'craft:tab',
            uid: 'first-tab',
            props: {label: 'First'},
            children: [],
          },
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
            component: 'craft:tab',
            uid: 'matrix-tab',
            props: deferred
              ? {label: 'Blocks', deferred: true}
              : {label: 'Blocks'},
            children: deferred ? [] : matrix.nodes,
          },
        ] as UiPayload['nodes'],
      };
    };
    const mutations: UiPayload['values'][] = [];
    app.unmount();
    await mount(tabbed(['draft-a'], false), {
      onMutation: (value) => mutations.push(value),
    });

    renderer.setSubmitting(true);
    currentPayload.value = tabbed(['saved-a'], true);
    await nextTick();
    renderer.advanceBaseline();
    renderer.setSubmitting(false);
    await nextTick();

    // Another save goes out before the tab arrives, and fails.
    renderer.setSubmitting(true);
    renderer.setSubmitting(false);

    mutations.length = 0;
    currentPayload.value = tabbed(['saved-a'], false);
    await nextTick();
    await nextTick();

    expect(renderer.currentValues()).toMatchObject({
      settings: {matrix: {sortOrder: ['saved-a']}},
    });
    expect(
      Object.keys(
        ((renderer.currentValues().settings as UiValues).matrix as UiValues)
          .entries as UiValues
      )
    ).toEqual(['saved-a']);
    // Not even for a moment, as any change would arm autosave.
    expect(mutations.length).toBeGreaterThan(0);
    expect(mutations.every((value) => Object.keys(value).length === 0)).toBe(
      true
    );
  });

  it('renders an updated control definition without changing the host’s payload', async () => {
    const probe = defineComponent({
      props: {
        control: {type: Object, required: true},
        value: {type: null, default: undefined},
      },
      emits: ['update:value'],
      setup(props, {emit}) {
        return () =>
          h(
            'button',
            {
              type: 'button',
              'data-probe': '',
              onClick: () =>
                emit('update:value', props.value, 'discrete', {
                  ...props.control,
                  props: {label: 'Redefined'},
                }),
            },
            props.control.props.label
          );
      },
    });
    const probePayload = clonePayload();
    Object.assign(
      required(probePayload.nodes[1]?.control, 'Expected a field control.'),
      {component: 'test:probe', props: {label: 'Original'}}
    );
    app.unmount();
    await mount(probePayload, {components: {'test:probe': probe}});

    container.querySelector<HTMLElement>('[data-probe]')!.click();
    await nextTick();

    expect(container.querySelector('[data-probe]')?.textContent).toBe(
      'Redefined'
    );
    expect(probePayload.nodes[1]?.control?.props).toEqual({label: 'Original'});
  });

  it('re-renders only the controls a new payload changes', async () => {
    const renders: string[] = [];
    const probe = defineComponent({
      props: {
        control: {type: Object, required: true},
        value: {type: null, default: undefined},
      },
      setup(props) {
        return () => {
          renders.push(props.control.props.label);

          return h('span', {'data-probe': ''}, props.control.props.label);
        };
      },
    });
    const probed = (labels: string[]): UiPayload => {
      const probePayload = clonePayload();
      labels.forEach((label, index) =>
        Object.assign(
          required(
            probePayload.nodes[index]?.control,
            'Expected a field control.'
          ),
          {component: 'test:probe', props: {label}}
        )
      );

      return probePayload;
    };
    app.unmount();
    await mount(probed(['First', 'Second']), {
      components: {'test:probe': probe},
    });
    renders.length = 0;

    // A fresh copy from the server, the way an autosave returns the layout.
    currentPayload.value = probed(['First', 'Second, renamed']);
    await nextTick();

    expect(renders).toEqual(['Second, renamed']);
    expect(
      [...container.querySelectorAll('[data-probe]')].map(
        (probe) => probe.textContent
      )
    ).toEqual(['First', 'Second, renamed']);
  });

  it('drops unsaved values inside nested UI definitions when the host resets', async () => {
    let mutation: UiPayload['values'] = {};
    const nested = clonePayload();
    const blockScope = ['settings', 'matrix', 'entries', 'block-a'];
    Object.assign(nested, {
      refreshable: false,
      values: {
        settings: {
          matrix: {
            entries: {'block-a': {type: 'text', heading: 'Canonical heading'}},
            sortOrder: ['block-a'],
          },
        },
      },
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Content', instructions: null, required: false},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
            component: 'craft:nested-element-blocks',
            props: {
              entryTypes: [{value: 'text', label: 'Text'}],
              addLabel: 'Add an entry',
              minEntries: null,
              maxEntries: null,
            },
            path: ['settings', 'matrix'],
            mode: 'editable',
            deltaGroup: ['settings', 'matrix'],
            uis: [
              {
                scope: blockScope,
                refreshable: false,
                nodes: [
                  {
                    type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
                    component: 'craft:field',
                    props: {
                      label: 'Heading',
                      instructions: null,
                      required: false,
                    },
                    control: {
                      type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                      component: 'craft:text',
                      props: {inputType: 'text'},
                      path: [...blockScope, 'heading'],
                      mode: 'editable',
                      deltaGroup: ['settings', 'matrix'],
                      uis: [],
                    },
                  },
                ],
              },
            ],
          },
        },
      ],
      errors: [],
    } satisfies Partial<UiPayload>);
    app.unmount();
    await mount(nested, {
      onMutation: (value) => (mutation = value),
    });

    const heading = () =>
      container.querySelector<HTMLInputElement>(
        'input[name="settings[matrix][entries][block-a][heading]"]'
      )!;
    heading().value = 'Unsaved heading';
    heading().dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(mutation).not.toEqual({});

    renderer.resetValues();
    await nextTick();

    expect(heading().value).toBe('Canonical heading');
    expect(mutation).toEqual({});
  });

  it('omits an untouched nested manager when a sibling inside an inline block changes', async () => {
    const nested = clonePayload();
    const block = ['settings', 'matrix', 'entries', 'block-a'];
    const sibling = [...block, 'heading'];
    const manager = [...block, 'cards'];
    const nullable = [...block, 'note'];
    const node = (control: UiControlPayload): UiPayload['nodes'][number] => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label: control.path.at(-1) ?? ''},
      control,
    });
    Object.assign(nested, {
      refreshable: false,
      values: {
        settings: {
          matrix: {
            entries: {
              'block-a': {
                type: 'text',
                heading: 'Before',
                cards: null,
                note: null,
              },
            },
            sortOrder: ['block-a'],
          },
        },
      },
      nodes: [
        node({
          type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
          component: 'craft:nested-element-blocks',
          props: {
            entryTypes: [{value: 'text', label: 'Text'}],
            addLabel: 'Add an entry',
          },
          path: ['settings', 'matrix'],
          mode: 'editable',
          deltaGroup: ['settings', 'matrix'],
          uis: [
            {
              scope: block,
              refreshable: false,
              nodes: [
                node({
                  type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                  component: 'craft:text',
                  props: {inputType: 'text'},
                  path: sibling,
                  mode: 'editable',
                  deltaGroup: ['settings', 'matrix'],
                }),
                node({
                  type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                  component: 'craft:text',
                  props: {inputType: 'text'},
                  path: nullable,
                  mode: 'editable',
                  deltaGroup: ['settings', 'matrix'],
                }),
                node({
                  type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElements',
                  component: 'craft:nested-elements',
                  props: {
                    viewMode: 'cards',
                    cards: [],
                    manager: null,
                    index: null,
                  },
                  path: manager,
                  mode: 'editable',
                  deltaGroup: ['settings', 'matrix'],
                  omitNullValue: true,
                }),
              ],
            },
          ],
        }),
      ],
      errors: [],
    });
    let mutation: UiPayload['values'] = {};
    app.unmount();
    await mount(nested, {onMutation: (value) => (mutation = value)});

    renderer.setValue(sibling, 'After');
    await nextTick();
    // The renderer posts only the block's changed values, and the server
    // keeps the rest.
    expect(mutation).toEqual({
      settings: {
        matrix: {
          entries: {'block-a': {heading: 'After'}},
          sortOrder: ['block-a'],
        },
      },
    });

    renderer.setValue(manager, '*');
    await nextTick();
    expect(mutation).toMatchObject({
      settings: {matrix: {entries: {'block-a': {cards: '*'}}}},
    });
  });

  it('submits complete atomic groups when one member changes', async () => {
    let mutation: UiPayload['values'] = {};
    const atomic = clonePayload();
    const atomicSettings = atomic.values.settings;
    if (!(atomicSettings instanceof Object) || Array.isArray(atomicSettings)) {
      throw new Error('Expected settings values to be an object.');
    }
    Object.assign(atomicSettings, {canonical: {serverOwned: true}});
    app.unmount();
    await mount(atomic, {
      onMutation: (value) => (mutation = value),
    });

    const maximum = container.querySelector<HTMLInputElement>(
      'input[name="settings[fieldLimit]"]'
    )!;
    maximum.value = '240';
    maximum.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(mutation.settings).toMatchObject({
      fieldLimit: '240',
      limitUnit: 'chars',
      canonical: {serverOwned: true},
    });
  });

  it('selects and removes ordered element relationships as changed-only values', async () => {
    let mutation: UiPayload['values'] = {};
    selectorModal.createElementSelectorModal.mockClear();
    const selectElements = async (
      elements: SelectedElement[]
    ): Promise<void> => {
      // `openSelector` reaches the factory through a dynamic `import()`, so the
      // call lands a few microtasks after the click.
      await vi.dynamicImportSettled();
      expect(selectorModal.createElementSelectorModal).toHaveBeenCalled();

      const [, settings] =
        selectorModal.createElementSelectorModal.mock.calls[0]!;
      settings.onSelect(elements);
    };
    vi.stubGlobal('Craft', {initUiElements: vi.fn()});
    const relational = clonePayload();
    relational.nodes = [
      required(relational.nodes[0], 'Expected the first field node.'),
    ];
    relational.values = {settings: {related: [2, 1]}};
    Object.assign(relational, {
      errors: [
        {path: ['settings', 'related'], messages: ['Choose valid entries.']},
      ],
    });
    relational.nodes[0]!.control = {
      type: 'CraftCms\\Cms\\Ui\\Controls\\ElementSelect',
      component: 'craft:element-select',
      props: {
        elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
        customElement: 'craft-entry-select-input',
        elements: [
          {id: 2, label: 'Second entry'},
          {id: 1, label: 'First entry'},
        ],
        sources: null,
        criteria: {},
        selectionLabel: 'Add an entry',
        limit: null,
        showSiteMenu: true,
      },
      path: ['settings', 'related'],
      mode: 'editable',
      deltaGroup: ['settings', 'related'],
    };
    app.unmount();
    await mount(relational, {
      onMutation: (value) => (mutation = value),
    });
    const observed = observeUiChanges();

    // The chip's own text nodes only — its `[slot="suffix"]` action menu
    // contributes the items' labels to `textContent`.
    expect(
      [...container.querySelectorAll('craft-chip')].map((chip) =>
        [...chip.childNodes]
          .filter((node) => node.nodeType === Node.TEXT_NODE)
          .map((node) => node.textContent)
          .join('')
          .trim()
      )
    ).toEqual(['Second entry', 'First entry']);
    expect(container.textContent).toContain('Choose valid entries.');
    container.querySelector<HTMLElement>('[data-element-select-add]')!.click();
    await selectElements([{id: 3, label: 'Third entry', siteId: 1}]);
    await nextTick();

    expect(selectorModal.createElementSelectorModal).toHaveBeenCalledWith(
      'CraftCms\\Cms\\Entry\\Elements\\Entry',
      expect.objectContaining({disabledElementIds: [2, 1]})
    );
    expect(mutation).toEqual({settings: {related: [2, 1, 3]}});
    expect(observed.map(({value}) => value)).toEqual([[2, 1, 3]]);

    // Removal goes through the chip's own action menu now, rather than the
    // legacy controller.
    const menuItem = (id: number, label: string) =>
      required(
        [
          ...required(
            container.querySelector<HTMLElement>(
              `craft-chip[data-id="${id}"] [slot="suffix"] craft-action-menu`
            ),
            `Expected an action menu on chip ${id}.`
          ).querySelectorAll<HTMLElement>('craft-action-item'),
        ].find((item) => item.textContent?.trim() === label),
        `Expected a ${label} item on chip ${id}.`
      );

    menuItem(2, 'Remove').click();
    await nextTick();

    expect(renderer.currentValues()).toEqual({settings: {related: [1, 3]}});
    expect(mutation).toEqual({settings: {related: [1, 3]}});
    expect([...new FormData(form).getAll('settings[related][]')]).toEqual([
      '1',
      '3',
    ]);
    expect(observed.map(({value}) => value)).toEqual([
      [2, 1, 3],
      [1, 3],
    ]);
  });

  it('preserves focus and keyed component state during reconciliation', async () => {
    const tabs = defineComponent({
      setup() {
        const selected = ref('First tab');

        return () =>
          h(
            'button',
            {onClick: () => (selected.value = 'Second tab')},
            selected.value
          );
      },
    });
    const withTabs = clonePayload();
    withTabs.nodes.unshift({
      type: 'TestTabs',
      component: 'test:tabs',
      props: {},
      uid: 'settings-tabs',
    });
    app.unmount();
    await mount(withTabs, {components: {'test:tabs': tabs}});

    required(
      container.querySelector<HTMLButtonElement>('button'),
      'Expected the tab button.'
    ).click();
    const input = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      ),
      'Expected the placeholder input.'
    );
    input.focus();
    currentPayload.value = structuredClone(withTabs);
    await nextTick();

    expect(container.querySelector('button')?.textContent).toBe('Second tab');
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[placeholder]"]'
      )
    ).toBe(input);
    expect(document.activeElement).toBe(input);
  });

  it('preserves the focused descendant of an overridden control during reconciliation', async () => {
    const overridden = clonePayload();
    app.unmount();
    await mount(overridden, {
      slots: {
        'settings.placeholder': () =>
          h('div', [
            h('button', {type: 'button'}, 'Actions'),
            h('input', {'data-override-input': ''}),
          ]),
      },
    });

    const input = required(
      container.querySelector<HTMLInputElement>('[data-override-input]'),
      'Expected the override input.'
    );
    input.focus();
    currentPayload.value = structuredClone(overridden);
    await nextTick();
    await nextTick();

    expect(document.activeElement).toBe(input);
  });

  it('passes switch configuration to craft-switch', async () => {
    const configured = clonePayload();

    visitControls(configured.nodes, (control) => {
      if (control.component === 'craft:lightswitch') {
        Object.assign(control.props, {
          indeterminate: true,
          size: 'small',
          checkedValue: 'yes',
          indeterminateValue: 'maybe',
          onLabel: 'On',
          offLabel: 'Off',
        });
      }
    });
    const configuredSettings = configured.values.settings;
    if (
      !(configuredSettings instanceof Object) ||
      Array.isArray(configuredSettings)
    ) {
      throw new Error('Expected settings values to be an object.');
    }
    Object.assign(configuredSettings, {code: false});
    app.unmount();
    await mount(configured);

    const switchElement = required(
      container.querySelector('craft-switch'),
      'Expected the lightswitch control.'
    );
    await switchElement.updateComplete;

    expect(switchElement.indeterminate).toBe(true);
    expect(switchElement.size).toBe('small');
    expect(switchElement.value).toBe('yes');
    expect(switchElement.indeterminateValue).toBe('maybe');
    expect(switchElement.onLabel).toBe('On');
    expect(switchElement.offLabel).toBe('Off');
    expect(
      switchElement.querySelector<HTMLInputElement>(
        'input[name="settings[code]"]'
      )?.value
    ).toBe('maybe');
  });

  it('renders and submits scalar and choice Controls', async () => {
    const controlsPayload = clonePayload();
    const controls: Array<[string, string, string, UiProperties, UiValue]> = [
      [
        'craft:text',
        'Text',
        'retryDuration',
        {maxLength: 4, inputMode: 'numeric'},
        '60',
      ],
      [
        'craft:textarea',
        'Textarea',
        'summary',
        {rows: 4, maxLength: 120, placeholder: '<write>'},
        '<summary>',
      ],
      [
        'craft:combobox',
        'Combobox',
        'timezone',
        {
          options: [{label: 'UTC', value: 'UTC'}],
          limit: 10,
          clearable: true,
          requireOptionMatch: true,
          showAllOnEmpty: true,
          dir: 'rtl',
        },
        'UTC',
      ],
      [
        'craft:choice',
        'Choice',
        'choice',
        {
          options: [
            {label: '<None>', value: ''},
            {label: 'One', value: 'one'},
            {label: 'Enabled', value: true},
          ],
          multiple: false,
          presentation: 'select',
        },
        true,
      ],
      [
        'craft:choice',
        'Choice',
        'tags',
        {
          options: [
            {label: 'Alpha', value: 'a'},
            {label: 'Beta', value: 'b'},
          ],
          multiple: true,
          presentation: 'checkboxes',
        },
        [],
      ],
      [
        'craft:choice',
        'Choice',
        'radio',
        {
          options: [
            {label: 'First', value: 'first'},
            {label: 'Second', value: 'second'},
          ],
          multiple: false,
          presentation: 'radios',
        },
        'first',
      ],
      [
        'craft:number',
        'Number',
        'number',
        {inputType: 'number', min: 0, max: 10, step: 0.5, size: 5},
        '',
      ],
      [
        'craft:range',
        'Range',
        'range',
        {inputType: 'range', min: 1, max: 5, step: 1, suffix: 'pts'},
        3,
      ],
      [
        'craft:date',
        'Date',
        'date',
        {inputType: 'date', min: '2026-01-01', max: '2026-12-31'},
        '2026-08-04',
      ],
      [
        'craft:date-time',
        'DateTime',
        'datetime',
        {
          showDate: true,
          showTime: true,
          showTimeZone: true,
          locale: 'en-US',
          minuteIncrement: 15,
        },
        {
          date: '2026-08-07',
          time: '14:30',
          timezone: 'Europe/Brussels',
        },
      ],
      ['craft:time', 'Time', 'time', {inputType: 'time', step: 60}, '14:30'],
      ['craft:color', 'Color', 'color', {presets: []}, 'ff0000'],
      [
        'craft:money',
        'Money',
        'price',
        {currency: 'EUR', locale: 'nl_BE', showCurrency: true},
        {value: '12,50', locale: 'nl_BE'},
      ],
    ];
    controlsPayload.nodes = controls.map<UiPayload['nodes'][number]>(
      ([component, type, path, props]) => ({
        type,
        component: 'craft:field',
        props: {label: path, instructions: null, required: false},
        control: {
          type,
          component,
          props,
          path: ['settings', path],
          mode: 'editable',
          deltaGroup: ['settings', path],
        },
      })
    );
    controlsPayload.values = {
      settings: Object.fromEntries(
        controls.map(([, , path, , value]) => [path, value])
      ),
    };
    Object.assign(controlsPayload, {
      errors: [{path: ['settings', 'number'], messages: ['Enter a number.']}],
      globalErrors: [],
    });
    app.unmount();
    await mount(controlsPayload);

    const textarea = required(
      container.querySelector<HTMLTextAreaElement>(
        'textarea[name="settings[summary]"]'
      ),
      'Expected the summary textarea.'
    );
    expect(textarea.value).toBe('<summary>');
    expect(textarea.getAttribute('rows')).toBe('4');
    expect(textarea.maxLength).toBe(120);
    expect(textarea.getAttribute('placeholder')).toBe('<write>');
    const retryDuration = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[retryDuration]"]'
      ),
      'Expected the retry duration input.'
    );
    expect(retryDuration.inputMode).toBe('numeric');
    expect(retryDuration.maxLength).toBe(4);
    const combobox = required(
      container.querySelector('craft-combobox'),
      'Expected the combobox control.'
    );
    expect(combobox.limit).toBe(10);
    expect(combobox.clearable).toBe(true);
    expect(combobox.requireOptionMatch).toBe(true);
    expect(combobox.showAllOnEmpty).toBe(true);
    expect(combobox.dir).toBe('rtl');
    expect(
      container.querySelector<HTMLSelectElement>(
        'select[name="settings[choice]"]'
      )?.value
    ).toBe('1');
    const choiceSelect = container
      .querySelector('select[name="settings[choice]"]')
      ?.closest('craft-select');
    expect(choiceSelect).not.toBeNull();
    expect(choiceSelect!.hasAttribute('label-sr-only')).toBe(false);
    expect(
      container.querySelectorAll(
        'input[type="checkbox"][name="settings[tags][]"]'
      )
    ).toHaveLength(2);
    expect(container.querySelectorAll('craft-checkbox')).toHaveLength(2);
    expect(container.querySelector('craft-checkbox-group')).not.toBeNull();
    expect(container.querySelectorAll('craft-radio')).toHaveLength(2);
    expect(container.querySelector('craft-radio-group')).not.toBeNull();
    await vi.waitFor(() => {
      expect(
        container
          .querySelector<HTMLInputElement>('input[name="settings[number]"]')
          ?.getAttribute('aria-invalid')
      ).toBe('true');
    });
    const number = container.querySelector<HTMLInputElement>(
      'input[name="settings[number]"]'
    )!;
    expect(number.closest('craft-input')).not.toBeNull();
    expect(number.min).toBe('0');
    expect(number.max).toBe('10');
    expect(number.step).toBe('0.5');
    expect(number.size).toBe(5);
    expect(
      container.querySelector<HTMLInputElement>('input[name="settings[date]"]')
        ?.value
    ).toBe('2026-08-04');
    const clearDateTime = container.querySelector<HTMLElement>(
      'craft-input-date-time > craft-button[aria-label="Clear"]'
    );
    expect(clearDateTime).not.toBeNull();
    clearDateTime!.click();
    await nextTick();
    expect(renderer.currentValues()).toMatchObject({
      settings: {datetime: {date: '', time: '', timezone: ''}},
    });
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[price][value]"]'
      )?.value
    ).toBe('12,50');
    expect(
      container
        .querySelector('input[name="settings[price][value]"]')
        ?.closest('craft-input-money')
    ).not.toBeNull();
    const beta = container.querySelector<HTMLInputElement>(
      'input[name="settings[tags][]"][value="b"]'
    )!;
    beta.checked = true;
    beta.dispatchEvent(new Event('change', {bubbles: true}));

    for (const [name, value] of [
      ['number', '2.5'],
      ['range', '4'],
      ['date', '2026-08-05'],
      ['time', '15:00'],
    ] as const) {
      const input = container.querySelector<HTMLInputElement>(
        `input[name="settings[${name}]"]`
      )!;
      input.value = value;
      input.dispatchEvent(new Event('input', {bubbles: true}));
    }

    await nextTick();
    const rangeGroup = container.querySelector('.range-group')!;
    expect(
      rangeGroup.querySelector<HTMLInputElement>('input[type="number"]')?.value
    ).toBe('4');
    expect(rangeGroup.textContent).toContain('pts');

    const money = container.querySelector<HTMLInputElement>(
      'input[name="settings[price][value]"]'
    )!;
    money.value = '13,75';
    money.dispatchEvent(new Event('input', {bubbles: true}));

    const color = container.querySelector('craft-input-color')!;
    color.value = '00ff00';
    color
      .querySelector('input, textarea, select')!
      .dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
    expect(new FormData(form).getAll('settings[tags][]')).toEqual(['b']);
    expect(Object.fromEntries(new FormData(form))).toMatchObject({
      'settings[summary]': '<summary>',
      'settings[choice]': '1',
      'settings[tags]': '',
      'settings[radio]': 'first',
      'settings[number]': '2.5',
      'settings[range]': '4',
      'settings[date]': '2026-08-05',
      'settings[time]': '15:00',
      'settings[color]': '00ff00',
      'settings[price][value]': '13,75',
      'settings[price][locale]': 'nl_BE',
    });

    for (const mode of ['readOnly', 'disabled'] as const) {
      visitControls(controlsPayload.nodes, (control) =>
        Object.assign(control, {mode})
      );
      app.unmount();
      await mount(controlsPayload);

      expect(Array.from(new FormData(form))).toEqual([]);
      expect(
        container.querySelector<HTMLTextAreaElement>('textarea')?.value
      ).toBe('<summary>');
      expect(
        container.querySelector<HTMLInputElement>(
          'craft-input-money input[inputmode="decimal"]'
        )?.value
      ).toBe('12,50');
      expect(container.querySelector<HTMLSelectElement>('select')?.value).toBe(
        '1'
      );
      expect(
        container.querySelector<HTMLInputElement>('input[type="range"]')?.value
      ).toBe('3');
      expect(
        container.querySelector<HTMLInputElement>('input[type="date"]')?.value
      ).toBe('2026-08-04');
      expect(
        container.querySelector<HTMLInputElement>('input[type="time"]')?.value
      ).toBe('14:30');
      expect(container.querySelector('craft-input-color')?.value).toBe(
        'ff0000'
      );
    }
  });

  it('renders and submits composite and rich Controls', async () => {
    const controlsPayload = clonePayload();
    const controls: Array<[string, string, string, UiProperties, UiValue]> = [
      [
        'craft:markdown',
        'Markdown',
        'body',
        {
          rows: 6,
          placeholder: 'Write <Markdown>',
          toolbarButtons: ['bold', 'link'],
          showToolbar: true,
          types: [
            {
              id: 'asset',
              label: 'Asset',
              kind: 'element',
              elementSelectConfig: {
                sources: ['volume:documents'],
                criteria: {kind: ['pdf']},
              },
            },
          ],
          showLabelField: true,
          advancedFields: ['title'],
          assetSources: ['volume:images'],
          assetCondition: {class: 'AssetCondition'},
          assetReferenceElement: {
            referenceElementId: 12,
            referenceElementOwnerId: null,
            referenceElementSiteId: 2,
          },
          assetAnyUploader: true,
          uploadFolderId: 7,
          uploadSiteId: 2,
        },
        '<script>alert(1)</script> **Safe**',
      ],
      [
        'craft:table',
        'Table',
        'rows',
        {
          columns: {
            name: {heading: 'Name', type: 'singleline'},
            enabled: {heading: 'Enabled', type: 'checkbox'},
          },
          allowAdd: true,
          allowDelete: true,
          allowReorder: true,
          minRows: 2,
          defaultValues: {name: '<New row>', enabled: false},
        },
        [{name: '<Row>', enabled: true}],
      ],
      [
        'craft:link',
        'Link',
        'link',
        {
          types: [{id: 'url', label: 'URL', kind: 'text'}],
          showLabelField: true,
          advancedFields: ['urlSuffix', 'title'],
        },
        {type: 'url', value: 'https://craftcms.com', label: '<Craft>'},
      ],
      [
        'craft:choice',
        'Choice',
        'advancedFields',
        {
          options: [
            {
              label: 'Relation (rel)',
              labelHtml: 'Relation (<code>rel</code>)',
              value: 'rel',
            },
          ],
          multiple: true,
          presentation: 'checkboxes',
        },
        ['rel'],
      ],
      [
        'craft:address',
        'Address',
        'address',
        {
          countryCode: 'BE',
          fields: [
            {
              name: 'addressLine1',
              label: 'Address Line 1',
              type: 'text',
              visible: true,
              required: true,
            },
            {
              name: 'administrativeArea',
              label: 'Province',
              type: 'select',
              visible: true,
              required: false,
              spinner: true,
              options: {'BE-VAN': 'Antwerp', 'BE-WBR': 'Walloon Brabant'},
            },
            {
              name: 'locality',
              label: 'City',
              type: 'text',
              visible: true,
              required: true,
            },
          ],
        },
        {
          addressLine1: 'Museumstraat 1',
          administrativeArea: 'BE-VAN',
          locality: 'Antwerp',
        },
      ],
      ['craft:icon-picker', 'Icon', 'icon', {freeOnly: true}, 'star'],
    ];
    controlsPayload.nodes = controls.map<UiPayload['nodes'][number]>(
      ([component, type, path, props]) => ({
        type,
        component: 'craft:field',
        props: {label: path, instructions: null, required: false},
        control: {
          type,
          component,
          props,
          path: ['settings', path],
          mode: 'editable',
          deltaGroup: ['settings', path],
        },
      })
    );
    tableCellUis(
      controlsPayload.nodes.find(
        (node) => node.control?.component === 'craft:table'
      )!.control!,
      ['settings', 'rows'],
      ['0'],
      [
        {
          key: 'name',
          type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
          component: 'craft:text',
        },
        {
          key: 'enabled',
          type: 'CraftCms\\Cms\\Ui\\Controls\\Checkbox',
          component: 'craft:checkbox',
        },
      ]
    );
    controlsPayload.values = {
      settings: Object.fromEntries(
        controls.map(([, , path, , value]) => [path, value])
      ),
    };
    Object.assign(controlsPayload, {
      errors: [
        {
          path: ['settings', 'link'],
          messages: ['Enter a valid link.'],
        },
      ],
      globalErrors: [],
    });
    app.unmount();
    await mount(controlsPayload);
    await vi.waitFor(() => {
      expect(
        container.querySelector<HTMLTextAreaElement>(
          'craft-markdown-field textarea'
        )?.value
      ).toBe('<script>alert(1)</script> **Safe**');
    });
    expect(
      container.querySelector<HTMLTextAreaElement>(
        'craft-markdown-field textarea'
      )?.name
    ).toBe('settings[body]');
    expect(
      container
        .querySelector('craft-markdown-field')
        ?.hasAttribute('sanitize-html')
    ).toBe(true);
    expect(
      container.querySelector<
        HTMLElement & {
          linkTypes: unknown[];
          showLinkLabelField: boolean;
          linkAdvancedFields: string[];
          assetSources: string[];
          assetCondition: Record<string, unknown> | null;
          assetReferenceElement: Record<string, unknown> | null;
          assetAnyUploader: boolean;
          uploadFolderId: number | null;
          uploadSiteId: number | string;
        }
      >('craft-markdown-field')
    ).toMatchObject({
      linkTypes: [
        {
          id: 'asset',
          elementSelectConfig: {
            sources: ['volume:documents'],
            criteria: {kind: ['pdf']},
          },
        },
      ],
      showLinkLabelField: true,
      linkAdvancedFields: ['title'],
      assetSources: ['volume:images'],
      assetCondition: {class: 'AssetCondition'},
      assetReferenceElement: {
        referenceElementId: 12,
        referenceElementOwnerId: null,
        referenceElementSiteId: 2,
      },
      assetAnyUploader: true,
      uploadFolderId: 7,
      uploadSiteId: 2,
    });
    expect(container.innerHTML).not.toContain('<script>alert(1)</script>');
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[rows][0][name]"]'
      )?.value
    ).toBe('<Row>');
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[rows][0][enabled]"][type="checkbox"]'
      )?.checked
    ).toBe(true);
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[rows][1][name]"]'
      )?.value
    ).toBe('<New row>');
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[rows][1][enabled]"][type="checkbox"]'
      )?.checked
    ).toBe(false);
    await vi.waitFor(() =>
      expect(
        container.querySelector<HTMLInputElement>(
          'input[name="settings[link][value]"]'
        )?.value
      ).toBe('https://craftcms.com')
    );
    expect(
      container.querySelector<HTMLElement & {live: boolean}>('craft-link-field')
        ?.live
    ).toBe(true);
    expect(
      container.querySelector(
        'craft-link-field craft-pane craft-disclosure craft-field-group[slot="content"]'
      )
    ).not.toBeNull();
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[address][addressLine1]"]'
      )?.value
    ).toBe('Museumstraat 1');
    expect(
      container.querySelector<HTMLInputElement>('input[name="settings[icon]"]')
        ?.value
    ).toBe('star');
    expect(container.textContent).toContain('Enter a valid link.');
    expect(
      container.querySelector('craft-checkbox label code')?.textContent
    ).toBe('rel');
    await vi.waitFor(() =>
      expect(
        Object.getOwnPropertyDescriptor(
          required(
            renderer.currentValues().settings,
            'Expected settings values.'
          ),
          'rows'
        )?.value
      ).toEqual([
        {name: '<Row>', enabled: true},
        {name: '<New row>', enabled: false},
      ])
    );

    const tableInput = required(
      container.querySelector<HTMLTextAreaElement>(
        'input[name="settings[rows][0][name]"]'
      ),
      'Expected the first table input.'
    );
    tableInput.value = '<Changed row>';
    tableInput.dispatchEvent(new Event('input', {bubbles: true}));

    required(
      container.querySelector('craft-link-field'),
      'Expected the link field control.'
    ).dispatchEvent(
      new CustomEvent('link-change', {
        bubbles: true,
        detail: {
          kind: 'discrete',
          value: {
            defaultLabel: 'example.com',
            href: 'https://example.com',
            label: 'Example',
            title: '',
            type: 'url',
            urlSuffix: '',
            value: 'https://example.com',
          },
        },
      })
    );
    await nextTick();

    expect(renderer.currentValues()).toMatchObject({
      settings: {
        rows: [
          {name: '<Changed row>', enabled: true},
          {name: '<New row>', enabled: false},
        ],
      },
    });
    const addressLine = required(
      container.querySelector<HTMLElement & {value: string}>(
        'craft-input[name="settings[address][addressLine1]"]'
      ),
      'Expected the address line input.'
    );
    addressLine.value = 'Changed address';
    addressLine
      .querySelector('input, textarea, select')!
      .dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
    expect(renderer.currentValues()).toMatchObject({
      settings: {address: {addressLine1: 'Changed address'}},
    });

    const addressControl = required(
      required(
        controlsPayload.nodes.find(
          (node) => node.control?.component === 'craft:address'
        ),
        'Expected the address field node.'
      ).control,
      'Expected the address control.'
    );
    const originalAddressFields = addressControl.props.fields;
    if (!Array.isArray(originalAddressFields)) {
      throw new Error('Expected the address fields definition array.');
    }
    const selectLocalityFields = structuredClone(originalAddressFields);
    const locality = required(
      selectLocalityFields.find(
        (field) =>
          field instanceof Object &&
          Object.getOwnPropertyDescriptor(field, 'name')?.value === 'locality'
      ),
      'Expected the locality field definition.'
    );
    Object.assign(locality, {
      type: 'select',
      options: {Brussels: 'Brussels'},
      spinner: true,
    });
    const request = vi
      .spyOn(actionClient, 'post')
      .mockResolvedValueOnce({
        data: {fieldDefinitions: originalAddressFields},
      })
      .mockResolvedValueOnce({
        data: {fieldDefinitions: selectLocalityFields},
      });
    const administrativeArea = container.querySelector<
      HTMLElement & {value: string}
    >('craft-select[name="settings[address][administrativeArea]"]')!;
    administrativeArea.value = 'BE-WBR';
    administrativeArea
      .querySelector('input, textarea, select')!
      .dispatchEvent(new Event('input', {bubbles: true}));
    await vi.waitFor(() => expect(request).toHaveBeenCalledOnce());
    expect(request).toHaveBeenCalledWith('addresses/fields', {
      namespace: 'settings[address]',
      countryCode: 'BE',
      administrativeArea: 'BE-WBR',
    });
    expect(renderer.currentValues()).toMatchObject({
      settings: {address: {locality: 'Antwerp'}},
    });

    administrativeArea.value = 'BE-VAN';
    administrativeArea
      .querySelector('input, textarea, select')!
      .dispatchEvent(new Event('input', {bubbles: true}));
    await vi.waitFor(() => expect(request).toHaveBeenCalledTimes(2));
    await vi.waitFor(() =>
      expect(renderer.currentValues()).toMatchObject({
        settings: {
          address: {administrativeArea: 'BE-VAN', locality: null},
        },
      })
    );
    expect(container.querySelectorAll('tbody tr')).toHaveLength(2);
    expect(Object.fromEntries(new FormData(form))).toMatchObject({
      'settings[link][value]': 'https://example.com',
      'settings[address][addressLine1]': 'Changed address',
      'settings[icon]': 'star',
    });

    for (const mode of ['readOnly', 'disabled'] as const) {
      const nonEditable = structuredClone(controlsPayload);
      visitControls(nonEditable.nodes, (control) =>
        Object.assign(control, {mode})
      );
      currentPayload.value = nonEditable;
      await vi.waitFor(() =>
        expect(Array.from(new FormData(form))).toEqual([])
      );
      const linkField = required(
        container.querySelector<HTMLElement & {disabled: boolean}>(
          'craft-link-field'
        ),
        'Expected the link field control.'
      );
      expect(linkField.disabled).toBe(true);
      await vi.waitFor(() =>
        expect(
          linkField.querySelector<HTMLElement & {disabled: boolean}>(
            'craft-input'
          )?.disabled
        ).toBe(true)
      );
      expect(
        container.querySelector<HTMLElement & {value: unknown}>(
          '.address-fields craft-input'
        )?.value
      ).toBe('Museumstraat 1');

      const refreshed = structuredClone(nonEditable);
      const refreshedSettings = refreshed.values.settings;
      if (
        !(refreshedSettings instanceof Object) ||
        Array.isArray(refreshedSettings)
      ) {
        throw new Error('Expected settings values to be an object.');
      }
      Object.assign(refreshedSettings, {
        body: 'Refreshed **Markdown**',
        rows: [{name: 'Refreshed row', enabled: false}],
      });
      currentPayload.value = refreshed;
      await vi.waitFor(() => {
        expect(
          container.querySelector<HTMLTextAreaElement>(
            'craft-markdown-field textarea'
          )?.value
        ).toBe('Refreshed **Markdown**');
        expect(
          container.querySelector<HTMLInputElement>('tbody input[type="text"]')
            ?.value
        ).toBe('Refreshed row');
      });
    }
  });

  it('edits nested Controls as one ordered atomic mutation', async () => {
    vi.useFakeTimers();
    let mutation: UiPayload['values'] = {};
    const nested = clonePayload();
    const textControl = (uid: string, path: string) => ({
      type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
      component: 'craft:text',
      props: {inputType: 'text'},
      path: ['settings', 'matrix', 'entries', uid, path],
      mode: 'editable' as const,
      deltaGroup: ['settings', 'matrix'],
      uis: [],
    });
    const fieldNode = (label: string, control: UiControlPayload) => ({
      type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
      component: 'craft:field',
      props: {label, instructions: null, required: false},
      control,
    });
    const firstScope = ['settings', 'matrix', 'entries', 'block-a'];
    const secondScope = ['settings', 'matrix', 'entries', 'block-b'];
    const contentScope = [...firstScope, 'content'];
    Object.assign(nested, {refreshable: false});
    nested.values = {
      settings: {
        matrix: {
          entries: {
            'block-a': {
              type: 'text',
              heading: 'First',
              content: {body: 'Nested body'},
            },
            'block-b': {type: 'text', heading: 'Second'},
          },
          sortOrder: ['block-a', 'block-b'],
        },
      },
    };
    nested.nodes = [
      fieldNode('Content', {
        type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
        component: 'craft:nested-element-blocks',
        props: {
          entryTypes: [{value: 'text', label: 'Text'}],
          addLabel: 'Add an entry',
          minEntries: null,
          maxEntries: null,
        },
        path: ['settings', 'matrix'],
        mode: 'editable',
        deltaGroup: ['settings', 'matrix'],
        uis: [
          {
            scope: firstScope,
            refreshable: true,
            nodes: [
              fieldNode('Heading', textControl('block-a', 'heading')),
              fieldNode('Content block', {
                type: 'CraftCms\\Cms\\Ui\\Controls\\ContentBlock',
                component: 'craft:content-block',
                props: {
                  addLabel: 'Add content',
                  clearLabel: 'Clear content',
                  emptyLabel: 'No content.',
                },
                path: [...firstScope, 'content'],
                mode: 'editable',
                deltaGroup: ['settings', 'matrix'],
                uis: [
                  {
                    scope: contentScope,
                    refreshable: true,
                    nodes: [
                      fieldNode('Body', {
                        ...textControl('block-a', 'body'),
                        path: [...contentScope, 'body'],
                      }),
                    ],
                  },
                ],
              }),
            ],
          },
          {
            scope: secondScope,
            refreshable: true,
            nodes: [fieldNode('Heading', textControl('block-b', 'heading'))],
          },
        ],
      }),
    ];
    Object.assign(nested, {
      errors: [
        {path: [...contentScope, 'body'], messages: ['Body is invalid.']},
      ],
    });
    const firstUi = required(
      required(
        required(nested.nodes[0], 'Expected the Matrix field node.').control,
        'Expected the Matrix control.'
      ).uis?.[0],
      'Expected the first nested UI.'
    );
    required(
      firstUi.nodes[0],
      'Expected the first nested field.'
    ).control!.reactive = true;
    const refresh = vi.fn(
      async (_values: UiPayload['values'], scope?: string[]) => {
        if (!scope) throw new Error('Expected the nested refresh scope.');

        return {
          ...nested,
          scope,
          refreshable: firstUi.refreshable,
          nodes: firstUi.nodes,
        };
      }
    );
    app.unmount();
    await mount(nested, {
      refresh,
      onMutation: (value) => (mutation = value),
    });

    expect(container.querySelectorAll('[data-matrix-block]')).toHaveLength(2);
    expect(container.querySelectorAll('[data-content-block]')).toHaveLength(1);
    expect(container.textContent).toContain('Body is invalid.');
    const heading = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[matrix][entries][block-a][heading]"]'
      ),
      'Expected the first Matrix heading input.'
    );
    heading.value = 'Changed';
    heading.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    expect(mutation).toEqual({
      settings: {
        matrix: {
          entries: {'block-a': {heading: 'Changed'}},
          sortOrder: ['block-a', 'block-b'],
        },
      },
    });
    await vi.advanceTimersByTimeAsync(1000);
    expect(refresh).toHaveBeenCalledWith(expect.any(Object), firstScope);

    const reorder = required(
      container.querySelectorAll('craft-reorder-button')[1],
      'Expected the second Matrix reorder button.'
    );
    reorder.dispatchEvent(
      new CustomEvent('craft-reorder', {
        bubbles: true,
        composed: true,
        detail: {direction: 'up'},
      })
    );
    await nextTick();
    expect(renderer.currentValues()).toMatchObject({
      settings: {matrix: {sortOrder: ['block-b', 'block-a']}},
    });

    required(
      container.querySelector<HTMLElement>('[data-ui-matrix-add="text"]'),
      'Expected the add Matrix entry button.'
    ).click();
    await nextTick();
    const addedSettings = renderer.currentValues().settings;
    expect(addedSettings).toMatchObject({
      matrix: {sortOrder: expect.arrayContaining(['block-a', 'block-b'])},
    });
    expect(mutation.settings).toMatchObject({
      matrix: {sortOrder: expect.any(Array)},
    });

    const clearContent = required(
      [...container.querySelectorAll('craft-button')].find((button) =>
        button.textContent?.includes('Clear content')
      ),
      'Expected the clear content button.'
    );
    clearContent.click();
    await nextTick();
    expect(renderer.currentValues()).toMatchObject({
      settings: {
        matrix: {entries: {'block-a': {content: null}}},
      },
    });

    // Delete lives in the block's "⋮" menu, which dispatches on window and is
    // scoped by the invoking element.
    for (let guard = 0; guard < 10; guard++) {
      const block = container.querySelector<HTMLElement>('[data-matrix-block]');

      if (!block) {
        break;
      }

      window.dispatchEvent(
        new CustomEvent('craft:matrix-block-action', {
          detail: {action: 'delete', uid: block.dataset.id, trigger: block},
        })
      );
      await nextTick();
    }

    expect(container.querySelector('[data-matrix-block]')).toBeNull();

    expect(mutation).toEqual({
      settings: {matrix: {entries: {}, sortOrder: []}},
    });
    expect(new FormData(form).get('settings[matrix]')).toBe('');
    vi.useRealTimers();
  });

  it('renders a just-added entry against the UI the server scoped to its UUID', async () => {
    const uid = '369f71c3-873f-4842-8fe9-90641773b62b';
    app.unmount();
    const justAdded: UiPayload = {
      scope: ['settings'],
      refreshable: false,
      // The block is still keyed the way it was added — with the `uid:` prefix
      // the server strips before saving — so its UI comes back scoped to the
      // bare UUID. Failing to match the two leaves the block on its spinner.
      values: {
        settings: {
          matrix: {
            entries: {[`uid:${uid}`]: {type: 'text'}},
            sortOrder: [`uid:${uid}`],
          },
        },
      },
      errors: [],
      globalErrors: [],
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Content'},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
            component: 'craft:nested-element-blocks',
            props: {
              entryTypes: [{value: 'text', label: 'Text'}],
              addLabel: 'Add an entry',
              minEntries: null,
              maxEntries: null,
            },
            path: ['settings', 'matrix'],
            mode: 'editable',
            deltaGroup: ['settings', 'matrix'],
            uis: [
              {
                scope: ['settings', 'matrix', 'entries', uid],
                refreshable: false,
                nodes: [
                  {
                    type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
                    component: 'craft:field',
                    props: {label: 'Heading'},
                    control: {
                      type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
                      component: 'craft:text',
                      props: {inputType: 'text'},
                      path: ['settings', 'matrix', 'entries', uid, 'heading'],
                      mode: 'editable',
                      deltaGroup: ['settings', 'matrix'],
                      uis: [],
                    },
                  },
                ],
              },
            ],
          },
        },
      ],
    };
    await mount(justAdded);

    expect(
      container.querySelector('[data-matrix-block] craft-spinner')
    ).toBeNull();
    expect(
      container.querySelector(
        `input[name="settings[matrix][entries][${uid}][heading]"]`
      )
    ).not.toBeNull();
  });

  it('reports no change when a Money field is populated with the server’s empty value', async () => {
    let mutation: UiPayload['values'] | undefined;
    const emptyMoney = clonePayload();
    emptyMoney.values = {settings: {price: {value: null, locale: 'en-US'}}};
    Object.assign(emptyMoney, {errors: [], globalErrors: []});
    emptyMoney.nodes = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Price', instructions: null, required: false},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Money',
          component: 'craft:money',
          props: {currency: 'USD', locale: 'en-US', showCurrency: true},
          path: ['settings', 'price'],
          mode: 'editable',
          deltaGroup: ['settings', 'price'],
        },
      },
    ];
    app.unmount();
    await mount(emptyMoney, {onMutation: (value) => (mutation = value)});
    await nextTick();

    required(
      container.querySelector('craft-input-money'),
      'Expected the money control.'
    );
    await nextTick();

    // Binding the server's own value back onto the control is not an edit. If
    // the control reshapes empty into `''`, this is `{settings: {price: …}}` —
    // a difference the editor would autosave before anyone touched the page.
    expect(mutation ?? {}).toEqual({});

    const input = required(
      container.querySelector<HTMLInputElement>(
        'input[name="settings[price][value]"]'
      ),
      'Expected the money value input.'
    );
    input.value = '12.50';
    input.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();

    // A real edit still comes through.
    expect(mutation).toEqual({
      settings: {price: {value: '12.50', locale: 'en-US'}},
    });
  });

  it('treats an absent value and an empty one as the same, for any control', async () => {
    let mutation: UiPayload['values'] | undefined;
    const emptyText = clonePayload();
    emptyText.values = {settings: {summary: null}};
    Object.assign(emptyText, {errors: [], globalErrors: []});
    emptyText.nodes = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Summary', instructions: null, required: false},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
          component: 'craft:text',
          props: {inputType: 'text'},
          path: ['settings', 'summary'],
          mode: 'editable',
          deltaGroup: ['settings', 'summary'],
        },
      },
    ];
    app.unmount();
    await mount(emptyText, {onMutation: (value) => (mutation = value)});
    const changes = observeUiChanges();

    // Report an empty string where the server sent nothing. Driving the value
    // directly rather than through the DOM is deliberate: a text input already
    // showing "" won't re-announce itself, but controls layered on a form
    // library do exactly this as they're populated on load.
    renderer.setValue(['settings', 'summary'], '');
    await nextTick();

    // The same value said two ways, not an edit — so no control has to know how
    // the server happens to spell "empty".
    expect(mutation ?? {}).toEqual({});
    expect(changes).toEqual([]);

    renderer.setValue(['settings', 'summary'], 'real');
    await nextTick();

    expect(mutation).toEqual({settings: {summary: 'real'}});
    expect(changes.map(({path, value}) => ({path, value}))).toEqual([
      {path: ['settings', 'summary'], value: 'real'},
    ]);
  });

  it('renders and updates permission trees', async () => {
    let mutation: UiPayload['values'] = {};
    app.unmount();
    await mount(
      {
        scope: ['settings'],
        refreshable: false,
        nodes: [
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
            component: 'craft:field',
            props: {label: 'Permissions'},
            control: {
              type: 'CraftCms\\Cms\\Ui\\Controls\\PermissionTree',
              component: 'craft:permission-tree',
              props: {
                groups: [
                  {
                    handle: 'content',
                    heading: 'Content',
                    keys: ['viewEntries', 'editEntries', 'deleteEntries'],
                    permissions: {
                      viewEntries: {
                        key: 'viewEntries',
                        label: 'View entries',
                        info: null,
                        warning: null,
                        nested: {
                          editEntries: {
                            key: 'editEntries',
                            label: 'Edit entries',
                            info: null,
                            warning: null,
                            nested: {},
                          },
                          deleteEntries: {
                            key: 'deleteEntries',
                            label: 'Delete entries',
                            info: null,
                            warning: null,
                            nested: {},
                          },
                        },
                      },
                    },
                  },
                ],
                lockedPermissions: ['deleteEntries'],
              },
              path: ['settings', 'permissions'],
              mode: 'editable',
              deltaGroup: ['settings', 'permissions'],
            },
          },
        ],
        values: {settings: {permissions: ['viewEntries']}},
        errors: [],
        globalErrors: [],
      },
      {onMutation: (value) => (mutation = value)}
    );

    const permissionTree = required(
      container.querySelector('craft-permission-tree'),
      'Expected the permission tree.'
    );
    await permissionTree.updateComplete;
    const checkboxes = [
      ...required(
        permissionTree.shadowRoot,
        'Expected the permission tree shadow root.'
      ).querySelectorAll<
        HTMLElement & {
          checked: boolean;
          value: string;
          disabled: boolean;
        }
      >('craft-checkbox'),
    ];
    expect(checkboxes.map((checkbox) => checkbox.value)).toEqual([
      'viewEntries',
      'editEntries',
      'deleteEntries',
    ]);
    const edit = required(
      checkboxes.find((checkbox) => checkbox.value === 'editEntries'),
      'Expected the edit entries permission.'
    );
    const inherited = required(
      checkboxes.find((checkbox) => checkbox.value === 'deleteEntries'),
      'Expected the delete entries permission.'
    );

    expect(inherited.checked).toBe(true);
    expect(inherited.disabled).toBe(true);
    expect(new FormData(form).getAll('settings[permissions][]')).toEqual([
      'viewEntries',
    ]);

    toggleChoice(edit, true);
    await nextTick();

    expect(renderer.currentValues()).toEqual({
      settings: {permissions: ['viewEntries', 'editEntries']},
    });
    expect(mutation).toEqual({
      settings: {permissions: ['viewEntries', 'editEntries']},
    });
  });

  it('disables controls and preserves edits when re-enabled', async () => {
    const disabled = ref(false);
    app.unmount();
    await mount(clonePayload(), {disabled});
    const changes = observeUiChanges();
    renderer.setValue(['settings', 'placeholder'], 'Unsaved edit');
    const input = container.querySelector<HTMLInputElement>(
      'input[name="settings[placeholder]"]'
    )!;

    disabled.value = true;
    await nextTick();
    expect(input.disabled).toBe(true);
    expect(Array.from(new FormData(form))).toEqual([]);
    const notified = changes.length;
    renderer.setValue(['settings', 'placeholder'], 'Disabled edit');
    expect(changes).toHaveLength(notified);

    disabled.value = false;
    await nextTick();
    expect(input.disabled).toBe(false);
    expect(new FormData(form).get('settings[placeholder]')).toBe(
      'Disabled edit'
    );
  });

  it.each(['readOnly', 'disabled'] as const)(
    'displays values without names in %s mode',
    async (mode) => {
      const nonEditable = clonePayload();
      visitControls(nonEditable.nodes, (control) =>
        Object.assign(control, {mode})
      );
      app.unmount();
      await mount(nonEditable);
      const changes = observeUiChanges();

      expect(container.querySelector<HTMLInputElement>('input')?.value).toBe(
        'Submitted placeholder'
      );
      expect(Array.from(new FormData(form))).toEqual([]);
      renderer.setValue(['settings', 'placeholder'], 'Changed without editing');
      expect(changes).toEqual([]);
    }
  );

  /**
   * The guarantee that replaced every control guarding itself: a control whose
   * path isn't in the values tree is handed the empty value its Control
   * declared, so it renders empty instead of reaching into nothing.
   *
   * A throw during render is what "Failed to render UI Control" is — the
   * renderer swaps the control for the error and the field is gone until the
   * page is reloaded.
   */
  it('hands a control its empty value when the values have no path for it', async () => {
    const missing = clonePayload();
    missing.values = {};
    missing.nodes = [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'When', instructions: null, required: false},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\DateTime',
          component: 'craft:date-time',
          props: {
            showDate: true,
            showTime: true,
            showTimeZone: true,
            locale: 'en-US',
            minuteIncrement: 15,
          },
          path: ['settings', 'when'],
          mode: 'editable',
          deltaGroup: ['settings', 'when'],
          // What `Control::emptyValue()` ships for a control whose value is a
          // shape. Every part of a date is dereferenced on the way to the input.
          emptyValue: {},
        },
      },
    ] as unknown as UiPayload['nodes'];

    app.unmount();
    await mount(missing);

    expect(container.textContent).not.toContain('Failed to render');
    expect(container.querySelector('craft-input-date-time')).not.toBeNull();
  });

  async function selectionSettled(): Promise<void> {
    await (
      container.querySelector('craft-tabs') as unknown as {
        updateComplete: Promise<unknown>;
      }
    ).updateComplete;
    await nextTick();
  }

  describe('reading and writing a value from outside', () => {
    const control = (extra: object = {}) => ({
      type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
      component: 'craft:text',
      props: {placeholder: 'Before', maxLength: 20},
      path: ['title'],
      mode: 'editable' as const,
      deltaGroup: ['title'],
      ...extra,
    });

    async function mountTitle(extra: object = {}, title = 'Original') {
      app.unmount();
      await mount({
        scope: [],
        refreshable: false,
        nodes: [
          {
            type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
            component: 'craft:field',
            props: {label: 'Title'},
            control: control(extra),
          },
        ],
        values: {title},
        errors: [],
        globalErrors: [],
      });
    }

    it('writes a value back as it was read, with the props it draws it with', async () => {
      await mountTitle({
        readable: true,
        writable: true,
        valueProps: ['placeholder'],
      });
      const original = renderer.readValue(['title']);

      expect(original).toEqual({
        value: 'Original',
        props: {placeholder: 'Before'},
      });

      expect(
        renderer.writeValue(['title'], {
          value: 'Copied',
          props: {placeholder: 'After'},
        })
      ).toBe(true);
      await nextTick();

      const input = container.querySelector<HTMLInputElement>('input')!;
      expect(input.value).toBe('Copied');
      expect(input.placeholder).toBe('After');
      expect(input.maxLength).toBe(20);
      expect(renderer.readValue(['title'])).toEqual({
        value: 'Copied',
        props: {placeholder: 'After'},
      });

      renderer.writeValue(['title'], original!);
      await nextTick();

      expect(input.value).toBe('Original');
      expect(input.placeholder).toBe('Before');
    });

    it('refreshes the layout after writing a reactive control’s value, as an edit does', async () => {
      const refresh = vi.fn(
        async (values: UiPayload['values']): Promise<UiPayload> => ({
          ...choiceFieldsPayload(),
          refreshable: true,
          values: {settings: values},
        })
      );
      const payload = {...choiceFieldsPayload(), refreshable: true};
      Object.assign(payload.nodes[1]!.control!, {
        writable: true,
        reactive: true,
      });
      app.unmount();
      await mount(payload, {refresh});

      expect(renderer.writeValue(['settings', 'moved'], {value: 'notIn'})).toBe(
        true
      );
      await nextTick();

      expect(refresh).toHaveBeenCalledOnce();
      expect(refresh.mock.calls[0]![0]).toMatchObject({moved: 'notIn'});
    });

    it('neither reads nor writes a control that doesn’t say it can', async () => {
      await mountTitle();

      expect(renderer.readValue(['title'])).toBeNull();
      expect(renderer.writeValue(['title'], {value: 'Copied'})).toBe(false);
      await nextTick();

      expect(container.querySelector<HTMLInputElement>('input')!.value).toBe(
        'Original'
      );
    });
  });

  async function mount(
    uiPayload: UiPayload,
    options: {
      refresh?: (
        values: UiPayload['values'],
        scope?: string[]
      ) => Promise<UiPayload>;
      onMutation?: (mutation: UiPayload['values']) => void;
      onChange?: (change: UiChange, values: UiPayload['values']) => void;
      modified?: string[];
      disabled?: Ref<boolean>;
      components?: Record<string, CpComponentRegistration>;
      registerComponents?: (
        components: Pick<
          ReturnType<typeof createCpComponentRegistry>,
          'register'
        >
      ) => void;
      slots?: Record<
        string,
        (props: UiControlOverrideProps) => ReturnType<typeof h>
      >;
      sidebarTabOutlets?: Map<string, HTMLElement>;
      tabsOutlet?: HTMLElement;
      fieldOutlets?: (layoutUid: string) => HTMLElement | undefined;
      activeTab?: Ref<string | null>;
    } = {}
  ): Promise<void> {
    currentPayload = shallowRef(uiPayload);
    const rendererRef = ref();
    app = createApp({
      setup: () => () =>
        h(
          UiRenderer,
          {
            ref: rendererRef,
            payload: currentPayload.value,
            modified: options.modified,
            disabled: options.disabled?.value,
            refresh: options.refresh,
            'onUpdate:mutation': options.onMutation,
            onChange: options.onChange,
            sidebarTabOutlets: options.sidebarTabOutlets,
            tabsOutlet: options.tabsOutlet,
            fieldOutlets: options.fieldOutlets,
          },
          options.slots
        ),
    });
    if (options.activeTab) {
      app.provide(UiActiveTab, options.activeTab);
    }
    const components = createCpComponentRegistry();
    registerUiComponents(components);
    options.registerComponents?.(components);
    Object.entries(options.components ?? {}).forEach(([name, component]) =>
      components.register(name, component)
    );
    components.install(app);
    app.mount(container);
    // The lazily registered controls render once their chunks load.
    await vi.dynamicImportSettled();
    await nextTick();
    renderer = rendererRef.value;
  }
});

/**
 * A form with one Matrix field showing its blocks, whose UIDs are `uids`, each
 * with a Heading field.
 */
function matrixPayload(uids: string[], headings: string[]): UiPayload {
  const field = (uid: string): UiPayload['nodes'][number] => ({
    type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
    component: 'craft:field',
    props: {label: 'Heading', instructions: null, required: false},
    control: {
      type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
      component: 'craft:text',
      props: {inputType: 'text'},
      path: ['settings', 'matrix', 'entries', uid, 'heading'],
      mode: 'editable',
      deltaGroup: ['settings', 'matrix'],
      uis: [],
    } as UiControlPayload,
  });

  return {
    ...clonePayload(),
    refreshable: false,
    values: {
      settings: {
        matrix: {
          entries: Object.fromEntries(
            uids.map((uid, index) => [
              uid,
              {type: 'text', heading: headings[index]!},
            ])
          ),
          sortOrder: uids,
        },
      },
    },
    nodes: [
      {
        type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
        component: 'craft:field',
        props: {label: 'Content', instructions: null, required: false},
        control: {
          type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElementBlocks',
          component: 'craft:nested-element-blocks',
          props: {
            entryTypes: [{value: 'text', label: 'Text'}],
            addLabel: 'Add an entry',
            minEntries: null,
            maxEntries: null,
          },
          path: ['settings', 'matrix'],
          mode: 'editable',
          deltaGroup: ['settings', 'matrix'],
          nestsUis: true,
          uis: uids.map((uid) => ({
            scope: ['settings', 'matrix', 'entries', uid],
            refreshable: false,
            nodes: [field(uid)],
          })),
        } as UiControlPayload,
      },
    ],
    errors: [],
  };
}

function choiceFieldsPayload(
  props: Record<string, UiPayload['nodes'][number]['props']> = {}
): UiPayload {
  const field = (name: string): UiPayload['nodes'][number] => ({
    type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
    component: 'craft:field',
    props: {label: name, layoutUid: name, ...props[name]},
    control: {
      type: 'CraftCms\\Cms\\Ui\\Controls\\Choice',
      component: 'craft:choice',
      props: {
        options: [
          {label: 'is one of', value: 'in'},
          {label: 'is not one of', value: 'notIn'},
        ],
        multiple: false,
        presentation: 'select',
      },
      path: ['settings', name],
      mode: 'editable',
      deltaGroup: ['settings', name],
    },
  });

  return {
    scope: ['settings'],
    refreshable: false,
    nodes: [field('stays'), field('moved')],
    values: {settings: {stays: 'in', moved: 'in'}},
    errors: [],
    globalErrors: [],
  };
}

function visitControls(
  nodes: UiPayload['nodes'],
  visit: (control: UiControlPayload) => void
) {
  for (const node of nodes) {
    if (node.control) {
      visit(node.control);
      node.control.uis?.forEach((form) => visitControls(form.nodes, visit));
    }

    if (node.children) {
      visitControls(node.children, visit);
    }
  }
}
