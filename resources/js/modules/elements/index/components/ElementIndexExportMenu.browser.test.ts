import '../../../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/icon/icon';
import '@craftcms/ui/components/popover/popover';
import {createApp, h, nextTick} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import type {ElementIndexExporter} from '@/modules/elements/index/types/exporters';
import ElementIndexExportMenu from './ElementIndexExportMenu.vue';

vi.mock('@craftcms/ui', async () => ({
  ...(await vi.importActual('@craftcms/ui')),
  t: (message: string) => message,
}));

let teardown: (() => void) | undefined;

afterEach(() => {
  teardown?.();
  teardown = undefined;
});

const allFormats = [
  {extension: 'csv', name: 'CSV'},
  {extension: 'xlsx', name: 'XLSX'},
  {extension: 'ods', name: 'ODS'},
];

const exporters: ElementIndexExporter[] = [
  {
    type: 'visible',
    name: 'Visible columns',
    formattable: true,
    formats: allFormats,
    canIncludeSensitiveData: true,
  },
  {type: 'all', name: 'All columns', formattable: true, formats: allFormats},
  {
    type: 'Expanded',
    name: 'Expanded',
    formattable: true,
    formats: allFormats.slice(0, 2),
  },
  {type: 'Archive', name: 'Archive', formattable: false, formats: []},
];

function mount(menuExporters = exporters, canSavePlan = false) {
  const container = document.createElement('div');
  container.style.padding = '2rem';
  document.body.append(container);
  const onExport = vi.fn();
  const onSavePlan = vi.fn();
  const app = createApp({
    render: () =>
      h(ElementIndexExportMenu, {
        exporters: menuExporters,
        maxLimit: 40,
        canSavePlan,
        onExport,
        onSavePlan,
      }),
  });
  app.mount(container);
  teardown = () => {
    app.unmount();
    container.remove();
  };
  const popover = container.querySelector<
    HTMLElement & {open: boolean; updateComplete: Promise<boolean>}
  >('craft-popover')!;
  const invoker = popover.querySelector<HTMLElement>('[slot="invoker"]')!;

  return {container, popover, invoker, onExport, onSavePlan};
}

function button(container: HTMLElement, label: string): HTMLElement {
  return [...container.querySelectorAll<HTMLElement>('craft-button')].find(
    (item) => item.textContent?.trim() === label
  )!;
}

function labels(container: HTMLElement): string[] {
  return [
    ...container.querySelectorAll('[slot="content-body"] craft-button'),
  ].map((item) => item.textContent?.trim() ?? '');
}

async function open(
  popover: HTMLElement & {updateComplete: Promise<boolean>}
): Promise<void> {
  await popover.updateComplete;
  await userEvent.click(popover.querySelector('[slot="invoker"]')!);
  await popover.updateComplete;
}

it('lists each export type, and only the formats once one is chosen', async () => {
  const {container, popover} = mount();
  await open(popover);

  expect(labels(container)).toEqual([
    'Visible columns',
    'All columns',
    'Expanded',
    'Archive',
  ]);

  button(container, 'Expanded').click();
  await nextTick();

  expect(container.querySelector('h2')?.textContent?.trim()).toBe('Expanded');
  expect(labels(container)).toEqual(['Back', 'CSV', 'XLSX']);
  expect(container.querySelector('ul')?.getAttribute('aria-labelledby')).toBe(
    container.querySelector('h2')?.id
  );
});

it('moves focus to the format step’s heading, and Escape steps back to the chosen type before closing', async () => {
  const {container, popover, invoker} = mount();
  await popover.updateComplete;
  invoker.focus();
  await userEvent.keyboard('{Enter}');
  await popover.updateComplete;
  expect(popover.open).toBe(true);

  await userEvent.tab();
  await userEvent.tab();
  await userEvent.tab();
  expect(document.activeElement?.textContent?.trim()).toBe('All columns');
  await userEvent.keyboard('{Enter}');
  await nextTick();

  expect(document.activeElement?.tagName).toBe('H2');
  expect(document.activeElement?.textContent?.trim()).toBe('All columns');

  await userEvent.keyboard('{Escape}');
  await popover.updateComplete;

  expect(popover.open).toBe(true);
  expect(container.querySelector('h2')).toBeNull();
  expect(document.activeElement).toBe(button(container, 'All columns'));

  await userEvent.keyboard('{Escape}');
  await popover.updateComplete;

  expect(popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);
});

it('returns focus to the chosen type from the Back button', async () => {
  const {container, popover} = mount();
  await open(popover);
  button(container, 'Visible columns').click();
  await nextTick();

  button(container, 'Back').focus();
  await userEvent.keyboard('{Enter}');
  await nextTick();

  expect(popover.open).toBe(true);
  expect(document.activeElement).toBe(button(container, 'Visible columns'));
});

it('emits the chosen type, format and limit, then closes and starts over on the types', async () => {
  const {container, popover, invoker, onExport} = mount();
  await open(popover);
  const input = container.querySelector<HTMLInputElement>('input')!;
  expect(container.querySelector<HTMLLabelElement>('label')!.htmlFor).toBe(
    input.id
  );
  expect(input.max).toBe('40');
  await userEvent.fill(input, '25');

  button(container, 'Visible columns').click();
  await nextTick();
  button(container, 'ODS').focus();
  await userEvent.keyboard('{Enter}');
  await popover.updateComplete;

  expect(onExport).toHaveBeenCalledExactlyOnceWith('ods', 'visible', 25, false);
  expect(popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);

  await open(popover);
  expect(labels(container)[0]).toBe('Visible columns');
});

it('exports straight away with an exporter that writes its own file', async () => {
  const {container, popover, onExport} = mount();
  await open(popover);

  button(container, 'Archive').click();
  await popover.updateComplete;

  expect(onExport).toHaveBeenCalledExactlyOnceWith(
    'csv',
    'Archive',
    undefined,
    false
  );
  expect(popover.open).toBe(false);
});

it('offers saving the index as an export plan only to those who can', async () => {
  const first = mount();
  await open(first.popover);
  expect(button(first.container, 'Save as export plan')).toBeUndefined();
  teardown?.();

  const {container, popover, onSavePlan, onExport} = mount(exporters, true);
  await open(popover);
  button(container, 'Save as export plan').click();

  expect(onSavePlan).toHaveBeenCalledOnce();
  expect(onExport).not.toHaveBeenCalled();
});

it('offers to include sensitive data only where the user can, and forgets it once closed', async () => {
  const {container, popover, onExport} = mount();
  await open(popover);
  button(container, 'All columns').click();
  await nextTick();
  expect(container.querySelector('input[type="checkbox"]')).toBeNull();

  button(container, 'Back').click();
  await nextTick();
  button(container, 'Visible columns').click();
  await nextTick();
  const checkbox = container.querySelector<HTMLInputElement>(
    'input[type="checkbox"]'
  )!;
  expect(checkbox.labels?.[0]?.textContent?.trim()).toBe(
    'Include sensitive data'
  );
  await userEvent.click(checkbox);
  button(container, 'CSV').click();
  await popover.updateComplete;

  expect(onExport).toHaveBeenLastCalledWith('csv', 'visible', undefined, true);

  await open(popover);
  button(container, 'Visible columns').click();
  await nextTick();
  expect(
    container.querySelector<HTMLInputElement>('input[type="checkbox"]')!.checked
  ).toBe(false);
});

it('opens a step with the sensitive data checkbox for an exporter that writes its own file, when the user can include sensitive data', async () => {
  const {container, popover, onExport} = mount([
    {
      type: 'Archive',
      name: 'Archive',
      formattable: false,
      formats: [],
      canIncludeSensitiveData: true,
    },
  ]);
  await open(popover);
  button(container, 'Archive').click();
  await nextTick();

  expect(document.activeElement?.textContent?.trim()).toBe('Archive');
  expect(onExport).not.toHaveBeenCalled();
  await userEvent.click(container.querySelector('input[type="checkbox"]')!);
  [
    ...container.querySelectorAll<HTMLElement>(
      '[slot="content-body"] craft-button'
    ),
  ]
    .find((item) => item.textContent?.trim() === 'Export')!
    .click();
  await popover.updateComplete;

  expect(onExport).toHaveBeenCalledExactlyOnceWith(
    'csv',
    'Archive',
    undefined,
    true
  );
  expect(popover.open).toBe(false);
});
