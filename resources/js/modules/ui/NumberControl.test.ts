import {createApp, h, nextTick} from 'vue';
import {afterEach, describe, expect, it} from 'vite-plus/test';
import type CraftInput from '@craftcms/ui/components/input/input';
import NumberControl from './NumberControl.vue';
import type {TextControlProps, UiControlPayload, UiValue} from './types';

describe('NumberControl', () => {
  let app: ReturnType<typeof createApp> | undefined;
  let container: HTMLElement | undefined;

  afterEach(() => {
    app?.unmount();
    container?.remove();
  });

  type NumberProps = TextControlProps & {
    units?: {label: string; value: string}[];
    unitLabel?: string;
  };

  async function mountNumber(props: NumberProps, value: UiValue) {
    const updates: unknown[] = [];
    const control: UiControlPayload<NumberProps> = {
      type: 'CraftCms\\Cms\\Ui\\Controls\\Number',
      component: 'craft:number',
      props,
      path: ['fields', 'weight'],
      mode: 'editable',
      deltaGroup: ['fields', 'weight'],
    };
    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(NumberControl, {
          control,
          value,
          editable: true,
          invalid: false,
          required: false,
          'onUpdate:value': (update: unknown) => updates.push(update),
        }),
    });
    app.mount(container);
    await nextTick();

    const input = container.querySelector<CraftInput>('craft-input')!;
    await input.updateComplete;

    return {
      input: input.querySelector<HTMLInputElement>('input')!,
      locale: container.querySelector<HTMLInputElement>('input[type="hidden"]'),
      container,
      updates,
    };
  }

  it('shows a number formatted for its locale, and posts and reports it with the locale', async () => {
    const {input, locale, updates} = await mountNumber(
      {inputType: 'text', locale: 'de-DE'},
      {value: '1.234,5', locale: 'de-DE'}
    );

    expect(input.type).toBe('text');
    expect(input.name).toBe('fields[weight][value]');
    expect(input.value).toBe('1.234,5');
    expect(locale?.name).toBe('fields[weight][locale]');
    expect(locale?.value).toBe('de-DE');

    // Letters are dropped as they're typed, keeping the caret where it was.
    input.focus();
    input.value = '1.2x34,5';
    input.setSelectionRange(4, 4);
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(input.value).toBe('1.234,5');
    expect(input.selectionStart).toBe(3);

    // Each dropped character before the caret moves it back once.
    input.value = '1ab23';
    input.setSelectionRange(3, 3);
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(input.value).toBe('123');
    expect(input.selectionStart).toBe(1);

    input.value = '';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(updates).toEqual([
      {value: '1.234,5', locale: 'de-DE'},
      {value: '123', locale: 'de-DE'},
      {value: null, locale: 'de-DE'},
    ]);
  });

  it('treats a bare number as raw, even with a locale', async () => {
    const {input, locale, updates} = await mountNumber(
      {inputType: 'text', locale: 'de-DE'},
      '1234.5'
    );

    expect(input.name).toBe('fields[weight]');
    expect(input.value).toBe('1234.5');
    expect(locale).toBeNull();

    input.value = '1234.56';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(updates).toEqual(['1234.56']);
  });

  it('keeps a raw number held with a unit raw, even with a locale', async () => {
    const {input, locale, updates} = await mountNumber(
      {
        inputType: 'text',
        locale: 'de-DE',
        units: [
          {label: 'mi', value: 'mile'},
          {label: 'km', value: 'kilometer'},
        ],
      },
      {value: '1234.5', unit: 'mile'}
    );

    expect(locale).toBeNull();

    input.value = '1234.56';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(updates).toEqual([{value: '1234.56', unit: 'mile'}]);
  });

  it('keeps a raw number without a unit raw where the control shows units', async () => {
    const {input, locale, updates} = await mountNumber(
      {
        inputType: 'text',
        locale: 'de-DE',
        units: [
          {label: 'mi', value: 'mile'},
          {label: 'km', value: 'kilometer'},
        ],
      },
      {value: '1234.5'}
    );

    expect(locale).toBeNull();

    input.value = '1234.56';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    // Takes the first unit, and no locale that would read it as 123456
    expect(updates).toEqual([{value: '1234.56', unit: 'mile'}]);
  });

  it('holds a raw number in a native number input without a locale', async () => {
    const {input, locale, updates} = await mountNumber(
      {inputType: 'number', step: 0.5},
      '1234.5'
    );

    expect(input.type).toBe('number');
    expect(input.name).toBe('fields[weight]');
    expect(input.value).toBe('1234.5');
    expect(locale).toBeNull();

    input.value = '12';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(updates).toEqual(['12']);
  });

  it('lists several units beside the number, and reports the chosen one with it', async () => {
    const {input, container, updates} = await mountNumber(
      {
        inputType: 'text',
        locale: 'en-US',
        units: [
          {label: 'mi', value: 'mile'},
          {label: 'km', value: 'kilometer'},
        ],
        unitLabel: 'Distance unit',
      },
      {value: '3', locale: 'en-US', unit: 'kilometer'}
    );
    const select = container.querySelector<HTMLSelectElement>(
      'craft-select select'
    )!;

    // Named after its field, so several unit menus in one form are told apart
    expect(
      (container.querySelector('craft-select') as HTMLElement & {label: string})
        .label
    ).toBe('Distance unit');

    expect(input.name).toBe('fields[weight][value]');
    expect(select.name).toBe('fields[weight][unit]');
    expect(select.value).toBe('kilometer');
    expect([...select.options].map((option) => option.text)).toEqual([
      'mi',
      'km',
    ]);

    input.value = '4';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));
    select.value = 'mile';
    select.dispatchEvent(new Event('change', {bubbles: true}));

    expect(updates).toEqual([
      {value: '4', locale: 'en-US', unit: 'kilometer'},
      {value: '3', locale: 'en-US', unit: 'mile'},
    ]);
  });

  it('selects the first unit for a number without one', async () => {
    const {container} = await mountNumber(
      {
        inputType: 'number',
        step: 0.5,
        units: [
          {label: 'mi', value: 'mile'},
          {label: 'km', value: 'kilometer'},
        ],
      },
      '2.5'
    );

    expect(
      container.querySelector<HTMLInputElement>('input[type="number"]')?.name
    ).toBe('fields[weight][value]');
    expect(
      container.querySelector<HTMLSelectElement>('craft-select select')?.value
    ).toBe('mile');
  });

  it('posts a single unit beside the number without a select', async () => {
    const {container, updates, input} = await mountNumber(
      {
        inputType: 'number',
        suffix: 'kg',
        units: [{label: 'kg', value: 'kilogram'}],
      },
      {value: '3', unit: 'kilogram'}
    );

    expect(container.querySelector('craft-select')).toBeNull();
    expect(
      container.querySelector<HTMLInputElement>(
        'input[name="fields[weight][unit]"]'
      )?.value
    ).toBe('kilogram');

    input.value = '5';
    input.dispatchEvent(new InputEvent('input', {bubbles: true}));

    expect(updates).toEqual([{value: '5', unit: 'kilogram'}]);
  });
});
