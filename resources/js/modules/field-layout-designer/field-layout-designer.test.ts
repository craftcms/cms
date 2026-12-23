import {afterAll, afterEach, beforeAll, expect, it, vi} from 'vite-plus/test';
import {setImmediate as flushPromises} from 'node:timers/promises';
import {Base} from '@craftcms/garnish';
import {CardViewDesigner} from './card-view-designer';
import {FieldLayoutDesigner} from './field-layout-designer';

const promptInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/prompt-dialog', () => ({promptInDialog}));

const {openSlideout} = vi.hoisted(() => ({openSlideout: vi.fn()}));

vi.mock('@/common/slideouts', () => ({openSlideout}));

// `craft-select-color` is a form-associated `craft-select-rich`, which
// calls attachInternals(), which happy-dom doesn't implement. Same stub
// UiRenderer.test.ts uses, kept for the whole file because the element
// renders after the test that creates it returns.
const attachInternals = Object.getOwnPropertyDescriptor(
  HTMLElement.prototype,
  'attachInternals'
);

beforeAll(() => {
  Object.defineProperty(HTMLElement.prototype, 'attachInternals', {
    configurable: true,
    value: () => ({setFormValue: vi.fn()}),
  });
});

afterAll(() => {
  if (attachInternals) {
    Object.defineProperty(
      HTMLElement.prototype,
      'attachInternals',
      attachInternals
    );
  } else {
    delete (HTMLElement.prototype as Partial<HTMLElement>).attachInternals;
  }
});

afterEach(() => {
  delete window.Craft;
  vi.clearAllMocks();
  vi.restoreAllMocks();
  vi.useRealTimers();
});

function designerFixture(): HTMLDivElement {
  const container = document.createElement('div');
  container.innerHTML = `
    <input data-config-input value='{"tabs":[]}'>
    <div class="fld-container">
      <div class="fld-workspace">
        <div class="fld-tabs"></div>
        <craft-button command="--add-tab"></craft-button>
      </div>
      <div class="fld-library">
        <div class="fld-field-library">
          <div class="fld-field-group"></div>
        </div>
        <div class="fld-ui-library"></div>
      </div>
    </div>
  `;

  return container;
}

/** Adds the field search, as `craft-input-search` does when it connects. */
function addFieldSearch(container: HTMLElement): HTMLInputElement {
  const field = document.createElement('craft-input-search');
  const search = document.createElement('input');
  field.append(search);
  const library = container.querySelector('.fld-field-library');
  if (!library) throw new Error('Expected the field library fixture.');
  library.prepend(field);

  return search;
}

it('waits for the field search, not jQuery, before initializing', async () => {
  vi.useFakeTimers();

  const deferredInit = vi
    .spyOn(FieldLayoutDesigner.prototype, 'deferredInit')
    .mockImplementation(() => {});
  const container = designerFixture();

  const designer = new FieldLayoutDesigner(container);
  await vi.advanceTimersByTimeAsync(100);

  expect(deferredInit).not.toHaveBeenCalled();

  const search = addFieldSearch(container);

  await vi.advanceTimersByTimeAsync(100);

  expect(deferredInit).toHaveBeenCalledOnce();
  expect(designer.$fieldSearch).toBe(search);
});

// The field search connects right after the designer boots from its host's
// connected callback. Waiting on a timer for it leaves the tabs' buttons
// clickable but inert in the meantime.
it('initializes without a timer once the field search connects', async () => {
  vi.useFakeTimers();

  const deferredInit = vi
    .spyOn(FieldLayoutDesigner.prototype, 'deferredInit')
    .mockImplementation(() => {});
  const container = designerFixture();

  const designer = new FieldLayoutDesigner(container);
  const search = addFieldSearch(container);
  await flushPromises();

  expect(vi.getTimerCount()).toBe(0);
  expect(deferredInit).toHaveBeenCalledOnce();
  expect(designer.$fieldSearch).toBe(search);
});

it.each([
  [285.5, '288px'],
  [288.004, '288px'],
  [288.5, '304px'],
])(
  'snaps a %spx sidebar tab to a whole number of grid cells tall',
  (height, expected) => {
    let resized: ResizeObserverCallback | undefined;
    vi.stubGlobal(
      'ResizeObserver',
      class {
        constructor(callback: ResizeObserverCallback) {
          resized = callback;
        }
        observe() {}
        disconnect() {}
      }
    );
    const designer = Object.create(
      FieldLayoutDesigner.prototype
    ) as FieldLayoutDesigner;
    designer.snapSidebarTabHeights(16);

    const tab = document.createElement('div');
    tab.className = 'fld-tab fld-tab--sidebar';
    const content = document.createElement('div');
    content.className = 'fld-tabcontent';
    tab.append(content);
    document.body.append(tab);
    vi.spyOn(tab, 'getBoundingClientRect').mockReturnValue({
      height,
    } as DOMRect);

    resized!([{target: content} as unknown as ResizeObserverEntry], {} as any);

    expect(tab.style.blockSize).toBe(expected);

    tab.remove();
    vi.unstubAllGlobals();
  }
);

it('announces config changes so wrappers can read the new layout', () => {
  const designer = Object.create(
    FieldLayoutDesigner.prototype
  ) as FieldLayoutDesigner;
  const host = document.createElement('div');
  const input = document.createElement('input');
  input.dataset.configInput = '';
  input.value = '{"tabs":[]}';
  host.append(input);
  designer.$configInput = input;

  const changes: Event[] = [];
  host.addEventListener('change', (event) => changes.push(event));

  designer.config = {tabs: [{name: 'Content', elements: []}]} as never;

  expect(input.value).toBe('{"tabs":[{"name":"Content","elements":[]}]}');
  // Must bubble: wrappers listen on an ancestor.
  expect(changes).toHaveLength(1);
  expect(changes[0]!.bubbles).toBe(true);
});

it('adds a field returned by the field editor slideout', () => {
  // SAFETY: This test deliberately creates a FieldLayoutDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    FieldLayoutDesigner.prototype
  ) as FieldLayoutDesigner;
  const group = document.createElement('div');
  const addLibraryElementToActiveTab = vi.fn();
  group.classList.add('hidden');
  designer.$createFieldBtn = document.createElement('button');
  designer.$fieldGroups = [group];
  designer.refreshLibraryFields = vi.fn();
  designer.initLibraryElements = vi.fn();
  designer.addLibraryElementToActiveTab = addLibraryElementToActiveTab;
  designer.getActiveHud = vi.fn(() => undefined);
  window.Craft = Object.assign(Object.create(null), {baseCpUrl: '/admin'});

  designer.createField();

  const call = openSlideout.mock.calls[0];
  if (!call) throw new Error('Expected createField to open a slideout.');
  const options = call[1];
  const selectorHtml = '<div class="fld-element">New field</div>';
  options.onSaved({data: {selectorHtml}});

  expect(openSlideout).toHaveBeenCalledWith(
    '/admin/settings/fields/edit',
    expect.objectContaining({opener: designer.$createFieldBtn})
  );
  expect(group.textContent).toBe('New field');
  expect(group.classList.contains('hidden')).toBe(false);
  expect(addLibraryElementToActiveTab).toHaveBeenCalledWith(
    group.firstElementChild
  );
});

it('opens the field editor from the library HUD trigger and closes the HUD', () => {
  // `HUD.show()` re-parents the HUD to <body>, so the “New field” button is no
  // longer inside the slideout panel. Opening from it makes the slideout store
  // read the click as base-page chrome and close the panel the designer is in,
  // prompting about unsaved changes on the way out. The HUD's trigger is the
  // button in the tab, which stays inside the panel — and stays visible once
  // the HUD closes, so focus has somewhere to return to.
  // SAFETY: This test deliberately creates a FieldLayoutDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    FieldLayoutDesigner.prototype
  ) as FieldLayoutDesigner;
  const panel = document.createElement('div');
  panel.dataset.slideoutId = 'slideout-1';
  const $trigger = document.createElement('button');
  panel.appendChild($trigger);
  document.body.appendChild(panel);

  const hide = vi.fn();
  designer.$createFieldBtn = document.createElement('button');
  designer.$fieldGroups = [document.createElement('div')];
  designer.refreshLibraryFields = vi.fn();
  designer.initLibraryElements = vi.fn();
  designer.addLibraryElementToActiveTab = vi.fn();
  designer.getActiveHud = vi.fn(() => ({$trigger, hide}));
  window.Craft = Object.assign(Object.create(null), {baseCpUrl: '/admin'});

  designer.createField();

  expect(openSlideout).toHaveBeenCalledWith(
    '/admin/settings/fields/edit',
    expect.objectContaining({opener: $trigger})
  );
  // The trigger resolves to the panel; the “New field” button would not.
  expect($trigger.closest('[data-slideout-id]')).toBe(panel);
  expect(designer.$createFieldBtn.closest('[data-slideout-id]')).toBeNull();
  expect(hide).toHaveBeenCalledOnce();

  panel.remove();
});

it('gives the card preview the owner’s color', async () => {
  document.body.innerHTML = `
    <form>
      <craft-input data-ui-control-path='["name"]'></craft-input>
      <craft-select-color data-ui-control-path='["color"]'></craft-select-color>
      <craft-input data-ui-control-path='["icon"]'></craft-input>
      <div class="cvd">
        <div class="cvd-preview">
          <craft-chip class="cvd-chip"><div>Title</div></craft-chip>
          <craft-card><div slot="header-content"></div></craft-card>
        </div>
      </div>
    </form>`;
  const control = (key: string) =>
    document.querySelector<HTMLElement & {value: string}>(
      `[data-ui-control-path='["${key}"]']`
    )!;
  control('name').value = 'Article';
  control('color').value = 'rose';
  control('icon').value = 'newspaper';

  // SAFETY: This test deliberately creates a CardViewDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    CardViewDesigner.prototype
  ) as CardViewDesigner;
  designer.$container = document.querySelector('.cvd')!;
  designer.$previewContainer = document.querySelector('.cvd-preview');
  designer.syncPreviewAppearance();

  const card = document.querySelector('craft-card')!;
  const header = card.querySelector('[slot="header-content"]')!;
  expect(card.getAttribute('data-color')).toBe('rose');
  // The server renders the header.
  expect(header.childElementCount).toBe(0);
  // The sample chip takes the color, but not the icon or name.
  const chip = document.querySelector('craft-chip')!;
  expect(chip.getAttribute('data-color')).toBe('rose');
  expect(chip.querySelector('craft-icon')).toBeNull();
  expect(chip.textContent).toBe('Title');

  control('color').value = '';
  control('icon').value = '';
  designer.syncPreviewAppearance();

  expect(card.hasAttribute('data-color')).toBe(false);
  expect(chip.hasAttribute('data-color')).toBe(false);

  control('color').value = '__blank__';
  designer.syncPreviewAppearance();

  expect(card.hasAttribute('data-color')).toBe(false);
  expect(chip.hasAttribute('data-color')).toBe(false);

  document.body.innerHTML = '';
});

it('re-renders the preview once the owner’s name or icon settle', () => {
  vi.useFakeTimers();
  document.body.innerHTML = `
    <form>
      <craft-input data-ui-control-path='["name"]'></craft-input>
      <craft-input data-ui-control-path='["icon"]'></craft-input>
      <div class="cvd">
        <div class="cvd-preview">
          <craft-card><div slot="header-content"><div>
            <craft-icon name="newspaper"></craft-icon>
            <div data-card-label>Article</div>
          </div></div></craft-card>
        </div>
      </div>
    </form>`;
  const control = (key: string) =>
    document.querySelector<HTMLElement & {value: string}>(
      `[data-ui-control-path='["${key}"]']`
    )!;
  control('name').value = 'Article';
  control('icon').value = 'newspaper';

  // SAFETY: This test deliberately creates a CardViewDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    CardViewDesigner.prototype
  ) as CardViewDesigner;
  designer.$container = document.querySelector('.cvd')!;
  designer.$previewContainer = document.querySelector('.cvd-preview');
  designer.headerTimeout = null;
  const updatePreview = vi.fn(async () => {});
  designer.updatePreview = updatePreview;

  designer.scheduleHeaderUpdate();
  vi.runAllTimers();
  expect(updatePreview).not.toHaveBeenCalled();

  control('name').value = 'Articl';
  designer.scheduleHeaderUpdate();
  control('name').value = 'Article!';
  designer.scheduleHeaderUpdate();
  vi.advanceTimersByTime(249);
  expect(updatePreview).not.toHaveBeenCalled();
  vi.advanceTimersByTime(1);
  expect(updatePreview).toHaveBeenCalledOnce();

  // Reverting while that request is in flight matches the header still shown,
  // but its response would show the discarded name.
  designer.abortController = new AbortController();
  control('name').value = 'Article';
  designer.scheduleHeaderUpdate();
  vi.runAllTimers();
  expect(updatePreview).toHaveBeenCalledTimes(2);

  vi.useRealTimers();
  document.body.innerHTML = '';
});

it('shows only the newest preview, however its earlier requests end', async () => {
  document.body.innerHTML = `<div class="cvd"><div class="cvd-preview"></div></div>`;
  const {actionClient} =
    await import('@craftcms/ui/utilities/api/actionClient');
  const responses: Array<(html: string) => void> = [];
  const post = vi.spyOn(actionClient, 'post').mockImplementation(
    (_url, _data, config) =>
      new Promise((resolve, reject) => {
        responses.push((previewHtml) => resolve({data: {previewHtml}} as any));
        config?.signal?.addEventListener('abort', () =>
          reject({isHttpError: true, code: 'ERR_CANCELED'})
        );
      })
  );

  // SAFETY: This test deliberately creates a CardViewDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    CardViewDesigner.prototype
  ) as CardViewDesigner;
  designer.$container = document.querySelector('.cvd')!;
  designer.$previewContainer = document.querySelector('.cvd-preview');
  designer.abortController = null;
  (designer as any).designer = {config: {}, settings: {elementType: 'Entry'}};
  designer.observePreviewCard = () => {};
  const preview = designer.$previewContainer!;

  const first = designer.updatePreview();
  const second = designer.updatePreview();
  await first;

  // The first request's end doesn't end the second's.
  expect(preview.classList.contains('loading')).toBe(true);
  expect(designer.abortController).not.toBeNull();

  responses[1]!('<p>Newest</p>');
  await second;
  expect(preview.textContent).toBe('Newest');
  expect(preview.classList.contains('loading')).toBe(false);

  post.mockRestore();
  document.body.innerHTML = '';
});

it('shows the preview’s status only while the owner shows the Status field', () => {
  document.body.innerHTML = `
    <form>
      <craft-switch data-ui-control-path='["showStatusField"]'></craft-switch>
      <div class="cvd">
        <div class="cvd-preview">
          <craft-chip class="cvd-chip" show-status>
            <div slot="status" data-cvd-status></div>
            <div>Title</div>
          </craft-chip>
          <craft-card><ul data-cvd-status><li>Live</li></ul></craft-card>
        </div>
      </div>
    </form>`;
  const control = document.querySelector<HTMLElement & {checked: boolean}>(
    'craft-switch'
  )!;
  control.checked = false;

  // SAFETY: This test deliberately creates a CardViewDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    CardViewDesigner.prototype
  ) as CardViewDesigner;
  designer.$container = document.querySelector('.cvd')!;
  designer.$previewContainer = document.querySelector('.cvd-preview');
  designer.syncPreviewAppearance();

  const chip = document.querySelector('craft-chip')!;
  const badges = document.querySelector<HTMLElement>('craft-card ul')!;
  const indicator = chip.querySelector<HTMLElement>('[slot="status"]')!;
  expect(badges.hidden).toBe(true);
  expect(indicator.hidden).toBe(true);
  expect(chip.hasAttribute('show-status')).toBe(false);

  control.checked = true;
  designer.syncPreviewAppearance();

  expect(badges.hidden).toBe(false);
  expect(indicator.hidden).toBe(false);
  expect(chip.hasAttribute('show-status')).toBe(true);

  document.body.innerHTML = '';
});

it('keeps the icon thumb source until the Icon control renders without an icon', async () => {
  document.body.innerHTML = '<form><div class="cvd"></div></form>';
  const iconOption = {label: 'Entry type icon', value: 'entryTypeIcon'};
  const thumbSources = {
    options: [iconOption],
    value: ['entryTypeIcon'],
    addOption: vi.fn(),
    removeOption: vi.fn((value: string) => {
      thumbSources.options = thumbSources.options.filter(
        (option) => option.value !== value
      );
      thumbSources.value = thumbSources.value.filter((v) => v !== value);
    }),
  };
  // SAFETY: This test deliberately creates a CardViewDesigner without running its DOM-heavy constructor.
  const designer = Object.create(
    CardViewDesigner.prototype
  ) as CardViewDesigner;
  Object.assign(designer, {
    $container: document.querySelector('.cvd')!,
    $previewContainer: null,
    $thumbSources: thumbSources,
    iconThumbOption: iconOption,
  });
  const manageThumbnails = vi.fn();
  designer.manageThumbnails = manageThumbnails;

  designer.syncIconThumbOption();
  designer.observeAppearanceControls();

  expect(thumbSources.value).toEqual(['entryTypeIcon']);
  expect(manageThumbnails).not.toHaveBeenCalled();

  document.querySelector('form')!.insertAdjacentHTML(
    'beforeend',
    `<craft-input data-ui-control-path='["name"]'></craft-input>
      <craft-select-color data-ui-control-path='["color"]'></craft-select-color>
      <craft-input data-ui-control-path='["icon"]'></craft-input>`
  );
  await Promise.resolve();

  expect(thumbSources.value).toEqual([]);
  expect(manageThumbnails).toHaveBeenCalledOnce();
  expect(designer.appearanceControlObserver).toBeNull();

  document.body.innerHTML = '';
});

it('adds no tab when the name prompt is canceled', async () => {
  const designer = Object.create(
    FieldLayoutDesigner.prototype
  ) as FieldLayoutDesigner;
  const container = document.createElement('div');
  const content = document.createElement('div');
  content.className = 'fld-tabs__content';
  container.append(content);
  document.body.append(container);

  Object.assign(designer, {
    settings: {customizableTabs: true},
    $tabContainer: container,
    $contentTabContainer: content,
  });

  promptInDialog.mockResolvedValue(null);
  await designer.addTab('content');

  expect(designer.tabElements()).toEqual([]);
  container.remove();
});
