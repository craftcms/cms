import {createApp, h, nextTick} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';

vi.mock('@craftcms/ui', () => ({
  t: (message: string) => message,
  ButtonVariant: {Fill: 'fill', Plain: 'plain'},
}));

const ElementIndexExportMenu = (await import('./ElementIndexExportMenu.vue'))
  .default;

let teardown: (() => void) | undefined;

afterEach(() => {
  teardown?.();
  teardown = undefined;
});

type Exporter = {type: string; name: string; formattable: boolean};

function mount(
  exporters: Exporter[] = [
    {type: 'Expanded', name: 'Expanded', formattable: true},
    {type: 'Raw', name: 'Raw', formattable: false},
  ],
  canSavePlan = false
) {
  const container = document.createElement('div');
  document.body.append(container);
  const onExport = vi.fn();
  const onSavePlan = vi.fn();
  const app = createApp({
    render: () =>
      h(ElementIndexExportMenu, {
        exporters,
        maxLimit: 40,
        canSavePlan,
        onExport,
        onSavePlan,
      }),
  });
  app.config.compilerOptions.isCustomElement = (tag) => tag.includes('-');
  app.mount(container);
  teardown = () => {
    app.unmount();
    container.remove();
  };

  return {container, onExport, onSavePlan};
}

it('labels the limit and offers each supported exporter format', () => {
  const {container} = mount();
  const input = container.querySelector<HTMLInputElement>('input')!;
  const label = container.querySelector<HTMLLabelElement>('label')!;
  const choices = [...container.querySelectorAll('craft-button')]
    .map((button) => button.textContent?.replace(/\s+/g, ' ').trim())
    .filter((label) => label !== 'Export');

  expect(label.htmlFor).toBe(input.id);
  expect(input.max).toBe('40');
  expect(choices).toEqual([
    'Expanded (CSV)',
    'Expanded (XLSX)',
    'Expanded (JSON)',
    'Expanded (XML)',
    'Expanded (YAML)',
    'Raw',
  ]);
});

it('emits the chosen exporter, format, and limit', async () => {
  const {container, onExport} = mount();
  const input = container.querySelector<HTMLInputElement>('input')!;
  input.value = '25';
  input.dispatchEvent(new Event('input', {bubbles: true}));
  await nextTick();

  [...container.querySelectorAll<HTMLElement>('craft-button')]
    .find((button) => button.textContent?.includes('JSON'))!
    .click();

  expect(onExport).toHaveBeenCalledWith('json', 'Expanded', 25);
});

it('separates the column choices from the exporters below them', () => {
  const {container} = mount([
    {type: 'visible', name: 'Visible columns', formattable: true},
    {type: 'all', name: 'All columns', formattable: true},
    {type: 'Raw', name: 'Raw', formattable: false},
  ]);
  const items = [...container.querySelectorAll('craft-button, hr')]
    .map((item) =>
      item.tagName === 'HR'
        ? '---'
        : item.textContent?.replace(/\s+/g, ' ').trim()
    )
    .filter((label) => label !== 'Export');

  expect(items.slice(4, 12)).toEqual([
    'Visible columns (YAML)',
    'All columns (CSV)',
    'All columns (XLSX)',
    'All columns (JSON)',
    'All columns (XML)',
    'All columns (YAML)',
    '---',
    'Raw',
  ]);
  expect(items.filter((item) => item === '---')).toHaveLength(1);
});

it('offers saving the index as an export plan only to those who can', () => {
  const savePlanButton = (container: HTMLElement) =>
    [...container.querySelectorAll<HTMLElement>('craft-button')].find(
      (button) => button.textContent?.trim() === 'Save as export plan'
    );

  expect(savePlanButton(mount().container)).toBeUndefined();
  teardown?.();

  const {container, onSavePlan, onExport} = mount(undefined, true);
  savePlanButton(container)!.click();

  expect(onSavePlan).toHaveBeenCalledOnce();
  expect(onExport).not.toHaveBeenCalled();
});
