import {beforeEach, expect, it} from 'vite-plus/test';
import '../../styles/cp.css';
import '../checkbox/checkbox.js';
import './radio.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

function drawn(input: HTMLInputElement): Record<string, string> {
  const style = getComputedStyle(input);

  return {
    appearance: style.appearance,
    width: style.width,
    borderRadius: style.borderRadius,
    borderColor: style.borderColor,
    backgroundColor: style.backgroundColor,
  };
}

it.each([
  ['radio', 'craft-radio', 'cp-radio'],
  ['checkbox', 'craft-checkbox', 'cp-checkbox'],
])(
  'draws a native %s with the opt-in class as its component draws one',
  async (type, component, className) => {
    document.body.innerHTML = `
      <${component}><input slot="input" type="${type}" id="in-component" /></${component}>
      <input type="${type}" class="${className}" id="native" />
    `;
    await customElements.whenDefined(component);
    const inComponent =
      document.querySelector<HTMLInputElement>('#in-component')!;
    const native = document.querySelector<HTMLInputElement>('#native')!;

    expect(drawn(native).appearance).toBe('none');
    expect(drawn(native)).toEqual(drawn(inComponent));

    inComponent.checked = true;
    native.checked = true;

    expect(drawn(native)).toEqual(drawn(inComponent));
  }
);

it('shows its icon between the input and the label, sized to the text', async () => {
  document.body.innerHTML = `
    <craft-radio>
      <input slot="input" type="radio" id="cards" />
      <span slot="icon" aria-hidden="true"
        ><svg viewBox="0 0 80 60"><rect width="80" height="60" /></svg
      ></span>
      <label slot="label" for="cards">Cards</label>
    </craft-radio>`;
  const radio = document.querySelector('craft-radio')!;
  await radio.updateComplete;

  const [input, icon, label] = ['input', '[slot="icon"]', 'label'].map(
    (selector) => radio.querySelector(selector)!.getBoundingClientRect()
  );

  expect(icon!.left).toBeGreaterThanOrEqual(input!.right);
  expect(label!.left).toBeGreaterThanOrEqual(icon!.right);
  expect(icon!.height).toBeLessThan(label!.height * 1.5);
});

it('lines its help text up with the label, not the input', async () => {
  document.body.innerHTML = `
    <craft-radio>
      <input slot="input" type="radio" id="remove" />
      <label slot="label" for="remove">Remove</label>
      <span slot="help-text">Remove the value.</span>
    </craft-radio>`;
  const radio = document.querySelector('craft-radio')!;
  await radio.updateComplete;

  const [input, label, helpText] = ['input', 'label', '[slot="help-text"]'].map(
    (selector) => radio.querySelector(selector)!.getBoundingClientRect()
  );

  expect(label!.left).toBeGreaterThan(input!.right);
  expect(helpText!.left).toBeCloseTo(label!.left, 0);
  expect(helpText!.top).toBeGreaterThanOrEqual(label!.bottom);
});

it('takes no space without an icon', async () => {
  document.body.innerHTML = `
    <craft-radio>
      <input slot="input" type="radio" id="list" />
      <label slot="label" for="list">List</label>
    </craft-radio>`;
  const radio = document.querySelector('craft-radio')!;
  await radio.updateComplete;

  const input = radio.querySelector('input')!.getBoundingClientRect();
  const label = radio.querySelector('label')!.getBoundingClientRect();
  const gap = parseFloat(getComputedStyle(radio).columnGap);

  expect(label.left - input.right).toBeCloseTo(gap, 0);
});

it('stays hidden while it has the hidden attribute', async () => {
  document.body.innerHTML = `
    <craft-radio hidden>
      <input slot="input" type="radio" id="hidden-radio" />
      <label slot="label" for="hidden-radio">Redact</label>
    </craft-radio>`;
  const radio = document.querySelector('craft-radio')!;
  await radio.updateComplete;

  expect(getComputedStyle(radio).display).toBe('none');

  radio.hidden = false;

  expect(getComputedStyle(radio).display).toBe('grid');
});
