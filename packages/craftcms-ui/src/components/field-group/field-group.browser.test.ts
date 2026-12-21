import {beforeEach, expect, it} from 'vite-plus/test';
import './field-group.js';
import '../select/select.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

it('uses intrinsic widths when space allows and stacks them when it does not', async () => {
  const fieldGroup = document.createElement('craft-field-group');
  fieldGroup.classList.add('auto-widths');
  fieldGroup.style.width = '720px';
  fieldGroup.style.setProperty('--c-spacing-lg', '24px');
  fieldGroup.style.setProperty('--c-spacing-sm', '8px');
  fieldGroup.innerHTML = `
    <div>Minimum</div>
    <div class="width-25">Mode</div>
  `;
  document.body.append(fieldGroup);
  await fieldGroup.updateComplete;

  const minimum = fieldGroup.querySelector<HTMLElement>('div:not([class])')!;
  const mode = fieldGroup.querySelector<HTMLElement>('.width-25')!;
  expect(minimum.getBoundingClientRect().width).toBeLessThan(
    mode.getBoundingClientRect().width
  );
  expect(minimum.getBoundingClientRect().top).toBe(
    mode.getBoundingClientRect().top
  );
  expect(
    mode.getBoundingClientRect().left - minimum.getBoundingClientRect().right
  ).toBeGreaterThanOrEqual(8);

  fieldGroup.style.width = '390px';
  await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));

  expect(mode.getBoundingClientRect().top).toBeGreaterThan(
    minimum.getBoundingClientRect().top
  );
});

it('sizes an intrinsic select for its longest option', async () => {
  const fieldGroup = document.createElement('craft-field-group');
  fieldGroup.classList.add('auto-widths');
  fieldGroup.style.width = '900px';
  fieldGroup.style.setProperty('--c-spacing-sm', '8px');
  fieldGroup.innerHTML = `
    <div>Minimum</div>
    <div>
      <craft-select>
        <select slot="input">
          <option selected>Total</option>
          <option>Per group</option>
        </select>
      </craft-select>
    </div>
  `;
  document.body.append(fieldGroup);
  await fieldGroup.updateComplete;

  const [minimum, mode] = fieldGroup.children as unknown as [
    HTMLElement,
    HTMLElement,
  ];
  const select = mode.querySelector('craft-select')!;
  const selectedOptionWidth = document.createElement('craft-select');
  selectedOptionWidth.style.width = 'max-content';
  selectedOptionWidth.innerHTML = `
    <select slot="input">
      <option selected>Total</option>
    </select>
  `;
  document.body.append(selectedOptionWidth);
  await Promise.all([
    select.updateComplete,
    selectedOptionWidth.updateComplete,
  ]);

  expect(select.getBoundingClientRect().width).toBeGreaterThan(
    selectedOptionWidth.getBoundingClientRect().width
  );
  expect(mode.getBoundingClientRect().top).toBe(
    minimum.getBoundingClientRect().top
  );
});

it('renders grouped inputs’ sub-labels smaller, lighter, and semibold', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  document.body.innerHTML = `
    <craft-field fieldset label="Field Limit">
      <craft-field-group slot="input" class="auto-widths">
        <craft-field><span slot="label">Maximum</span><input slot="input"></craft-field>
      </craft-field-group>
    </craft-field>
  `;
  const outer = document.querySelector('craft-field')!;
  const inner = outer.querySelector<typeof outer>(
    'craft-field-group craft-field'
  )!;
  await outer.updateComplete;
  await inner.updateComplete;

  const label = (field: Element) =>
    getComputedStyle(field.shadowRoot!.querySelector('.form-field__label')!);

  expect(label(inner).fontWeight).toBe('600');
  expect(parseFloat(label(inner).fontSize)).toBeLessThan(
    parseFloat(label(outer).fontSize)
  );
  expect(label(inner).color).not.toBe(label(outer).color);
  expect(label(outer).fontWeight).toBe('600');
  // A <span> label sits as tightly as a <label> one.
  const subLabel = inner.querySelector('[slot="label"]');
  expect(subLabel).toBeInstanceOf(HTMLSpanElement);
  expect(getComputedStyle(subLabel!).lineHeight).toBe(
    getComputedStyle(subLabel!).fontSize
  );
});

it('draws a hairline between separated fields that share a row, and only there', async () => {
  const fieldGroup = document.createElement('craft-field-group');
  fieldGroup.separated = true;
  fieldGroup.style.width = '900px';
  fieldGroup.style.setProperty('--c-field-group-separator-spacing', '16px');
  fieldGroup.innerHTML = `
    <div class="width-50">Start</div>
    <div class="width-50">End</div>
    <div>Below</div>
  `;
  document.body.append(fieldGroup);
  await fieldGroup.updateComplete;
  const [start, end, below] = fieldGroup.querySelectorAll<HTMLElement>('div');
  const frames = () =>
    new Promise((resolve) =>
      requestAnimationFrame(() => requestAnimationFrame(resolve))
    );
  const follows = () =>
    [start, end, below].map((child) =>
      child!.hasAttribute('data-follows-column')
    );
  await frames();

  expect(follows()).toEqual([false, true, false]);
  expect(
    end!.getBoundingClientRect().left - start!.getBoundingClientRect().right
  ).toBe(32);
  const hairline = getComputedStyle(end!, '::before');
  expect(hairline.borderInlineStartWidth).toBe('1px');
  const gapMiddle =
    (start!.getBoundingClientRect().right + end!.getBoundingClientRect().left) /
    2;
  expect(
    end!.getBoundingClientRect().left + parseFloat(hairline.left)
  ).toBeCloseTo(gapMiddle, 0);

  fieldGroup.style.width = '390px';
  await frames();
  expect(follows()).toEqual([false, false, false]);

  fieldGroup.style.width = '900px';
  start!.hidden = true;
  await frames();
  expect(follows()).toEqual([false, false, false]);
});

it('centers the hairline in the gap before a narrow field', async () => {
  const fieldGroup = document.createElement('craft-field-group');
  fieldGroup.separated = true;
  fieldGroup.style.width = '900px';
  fieldGroup.style.setProperty('--c-field-group-separator-spacing', '16px');
  fieldGroup.innerHTML = `
    <div class="width-25">Artist</div>
    <div class="width-25">Year</div>
    <div class="width-50">Medium</div>
  `;
  document.body.append(fieldGroup);
  await fieldGroup.updateComplete;
  await new Promise((resolve) =>
    requestAnimationFrame(() => requestAnimationFrame(resolve))
  );
  const [artist, year] = fieldGroup.querySelectorAll<HTMLElement>('div');
  const hairline = getComputedStyle(year!, '::before');
  const gapMiddle =
    (artist!.getBoundingClientRect().right +
      year!.getBoundingClientRect().left) /
    2;

  expect(
    year!.getBoundingClientRect().left + parseFloat(hairline.left)
  ).toBeCloseTo(gapMiddle, 0);
});

it('keeps separated fields within a group too narrow for its full column gap', async () => {
  const fieldGroup = document.createElement('craft-field-group');
  fieldGroup.separated = true;
  fieldGroup.style.width = '300px';
  fieldGroup.style.setProperty('--c-field-group-separator-spacing', '16px');
  fieldGroup.innerHTML = '<div>Gallery Location</div>';
  document.body.append(fieldGroup);
  await fieldGroup.updateComplete;

  const field = fieldGroup.querySelector('div')!;
  expect(field.getBoundingClientRect().width).toBe(300);
});

it('drops a required sub-field’s asterisk in a required fieldset, leaving no gap for it', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  document.body.innerHTML = `
    <craft-field fieldset required label="Field Limit">
      <craft-field-group slot="input">
        <craft-field required label="Minimum"><input slot="input"><button slot="actions">A</button></craft-field>
        <craft-field label="Maximum"><input slot="input"><button slot="actions">A</button></craft-field>
      </craft-field-group>
    </craft-field>
  `;
  const [outer, required, optional] = [
    ...document.querySelectorAll('craft-field'),
  ];
  for (const field of [outer!, required!, optional!]) {
    await field.updateComplete;
  }

  const actionsOffset = (field: Element) => {
    const label = field.querySelector(':scope > [slot="label"]')!;
    const range = document.createRange();
    range.selectNodeContents(label.firstChild!);

    return (
      field.querySelector('button')!.getBoundingClientRect().left -
      range.getBoundingClientRect().right
    );
  };

  const asterisk = required!.querySelector('craft-icon[name="asterisk"]')!;
  expect(getComputedStyle(asterisk).display).toBe('none');
  expect(actionsOffset(required!)).toBeCloseTo(actionsOffset(optional!), 0);
});

it('draws a modified indicator on the hairline before a field that follows another in its row', async () => {
  await import('../field/field.js');
  const container = document.createElement('div');
  // As a page's main column does: the indicator runs along its padding.
  container.style.setProperty('--c-field-indicator-inset', '32px');
  container.style.paddingInline = '32px';
  container.innerHTML = `
    <craft-field-group separated style="width: 900px; --c-field-group-separator-spacing: 16px">
      <craft-field class="width-50" status="modified" label="Start"><input slot="input"></craft-field>
      <craft-field class="width-50" status="modified" label="End"><input slot="input"></craft-field>
    </craft-field-group>
  `;
  document.body.append(container);
  const [start, end] = container.querySelectorAll('craft-field');
  await Promise.all([start!.updateComplete, end!.updateComplete]);
  await new Promise((resolve) =>
    requestAnimationFrame(() => requestAnimationFrame(resolve))
  );
  const indicatorLeft = (field: Element) =>
    field
      .shadowRoot!.querySelector('.form-field__status-indicator')!
      .getBoundingClientRect().left;

  expect(end!.hasAttribute('data-follows-column')).toBe(true);
  const hairlineLeft =
    end!.getBoundingClientRect().left +
    parseFloat(getComputedStyle(end!, '::before').left);
  expect(indicatorLeft(end!)).toBeCloseTo(hairlineLeft, 0);
  expect(indicatorLeft(start!)).toBeCloseTo(
    container.getBoundingClientRect().left,
    0
  );
});

it('lines up the inputs of fields that share a row when only one has instructions', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  const instructed = `
    <span slot="label">Hot Take</span>
    <span slot="help-text">A quick grade before the discussion starts.</span>
    <input slot="input">
  `;
  document.body.innerHTML = `
    <craft-field-group style="width: 900px; --c-spacing-lg: 24px">
      <craft-field class="width-75" id="qualifier">
        <span slot="label">Hot Take Qualifier</span><input slot="input">
      </craft-field>
      <craft-field class="width-25" id="grade">${instructed}</craft-field>
      <craft-field id="next"><span slot="label">Notes</span><input slot="input"></craft-field>
    </craft-field-group>
    <craft-field id="alone" style="width: 200px">${instructed}</craft-field>
  `;
  const fields = [...document.querySelectorAll('craft-field')];
  await Promise.all(fields.map((field) => field.updateComplete));
  const rect = (selector: string) =>
    document.querySelector(selector)!.getBoundingClientRect();
  const inputOffset = (id: string) =>
    rect(`#${id} input`).top - rect(`#${id}`).top;

  // The narrow column wraps the instructions onto a second line.
  const helpText = document.querySelector('#grade [slot="help-text"]')!;
  expect(helpText.getBoundingClientRect().height).toBeGreaterThan(
    parseFloat(getComputedStyle(helpText).lineHeight) * 1.5
  );
  expect(rect('#qualifier input').top).toBe(rect('#grade input').top);
  expect(inputOffset('grade')).toBe(inputOffset('alone'));
  expect(rect('#next').top - rect('#grade').bottom).toBe(24);
});

it('puts the input of a field with a visually hidden label at the top of its row', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  document.body.innerHTML = `
    <craft-field-group style="width: 900px">
      <craft-field label-sr-only><span slot="label">Search</span><input slot="input"></craft-field>
    </craft-field-group>
  `;
  const field = document.querySelector('craft-field')!;
  await field.updateComplete;
  const fieldRect = field.getBoundingClientRect();
  const inputRect = field.querySelector('input')!.getBoundingClientRect();

  expect(inputRect.top).toBe(fieldRect.top);
  expect(inputRect.left).toBe(fieldRect.left);
  expect(inputRect.width).toBe(fieldRect.width);
});

it('lines up a visually hidden label field’s input with a taller input beside it', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  document.body.innerHTML = `
    <craft-field-group style="width: 900px">
      <craft-field class="width-50" label-sr-only><span slot="label">Search</span><input slot="input"></craft-field>
      <craft-field class="width-50">
        <span slot="label">Notes</span>
        <span slot="help-text">Instructions</span>
        <textarea slot="input" rows="6"></textarea>
      </craft-field>
    </craft-field-group>
  `;
  const fields = [...document.querySelectorAll('craft-field')];
  await Promise.all(fields.map((field) => field.updateComplete));

  expect(document.querySelector('input')!.getBoundingClientRect().top).toBe(
    document.querySelector('textarea')!.getBoundingClientRect().top
  );
});

it('lines up a visually hidden label field’s input with its neighbor’s in an auto-widths row', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  document.body.innerHTML = `
    <craft-field-group class="auto-widths" style="width: 1000px">
      <craft-field label-sr-only><span slot="label">Minimum</span><input slot="input"></craft-field>
      <craft-field>
        <span slot="label">Maximum</span>
        <span slot="help-text">Instructions</span>
        <input slot="input">
        <span slot="feedback">Must be at least the minimum.</span>
      </craft-field>
    </craft-field-group>
  `;
  const fields = [...document.querySelectorAll('craft-field')];
  await Promise.all(fields.map((field) => field.updateComplete));
  const [hidden, labelled] = fields.map((field) =>
    field.querySelector('input')!.getBoundingClientRect()
  );

  expect(fields[0]!.getBoundingClientRect().top).toBe(
    fields[1]!.getBoundingClientRect().top
  );
  expect(hidden!.top).toBe(labelled!.top);
});

it('keeps grouped inputs in line beside a sub-field with feedback in a fieldset', async () => {
  await import('../../styles/cp.css');
  await import('../field/field.js');
  document.body.innerHTML = `
    <craft-field fieldset label="Link" style="width: 900px">
      <craft-field-group slot="input" class="auto-widths">
        <craft-field><span slot="label">Type</span><input slot="input"></craft-field>
        <craft-field>
          <span slot="label">URL</span>
          <input slot="input">
          <span slot="feedback">Enter a valid URL.</span>
        </craft-field>
      </craft-field-group>
    </craft-field>
  `;
  const fields = [...document.querySelectorAll('craft-field')];
  await Promise.all(fields.map((field) => field.updateComplete));
  const [type, url] = [...document.querySelectorAll('input')].map((input) =>
    input.getBoundingClientRect()
  );

  expect(
    getComputedStyle(document.querySelector('craft-field-group')!).display
  ).toBe('flex');
  expect(type!.top).toBe(url!.top);
});

it('leaves fields hidden with the layered hidden utility out of the layout', async () => {
  await import('../field/field.js');
  document.body.innerHTML = `
    <style>@layer utilities { .hidden { display: none; } }</style>
    <craft-field-group>
      <craft-field class="hidden"><span slot="label">Hidden</span><input slot="input"></craft-field>
    </craft-field-group>
  `;
  const field = document.querySelector('craft-field')!;
  await field.updateComplete;

  expect(field.getClientRects()).toHaveLength(0);
});

it('starts a new row after a line break, with one row gap above it', async () => {
  const fieldGroup = document.createElement('craft-field-group');
  fieldGroup.style.width = '900px';
  fieldGroup.style.setProperty('--c-spacing-lg', '24px');
  fieldGroup.innerHTML = `
    <div id="title">Title</div>
    <div class="line-break"></div>
    <div id="summary">Summary</div>
    <div id="start" class="width-50">Start</div>
    <div class="line-break"></div>
    <div id="end" class="width-50">End</div>
    <div id="beside" class="width-50">Beside</div>
  `;
  document.body.append(fieldGroup);
  await fieldGroup.updateComplete;
  const rect = (id: string) =>
    fieldGroup.querySelector(`#${id}`)!.getBoundingClientRect();

  expect(rect('summary').top - rect('title').bottom).toBe(24);
  expect(rect('start').top - rect('summary').bottom).toBe(24);
  expect(rect('end').top - rect('start').bottom).toBe(24);
  expect(rect('end').left).toBe(rect('start').left);
  expect(rect('end').width).toBe(rect('start').width);
  expect(rect('beside').top).toBe(rect('end').top);
});
