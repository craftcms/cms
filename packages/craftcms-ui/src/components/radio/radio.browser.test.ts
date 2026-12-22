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

it.each([
  [null, true],
  ['button-group', false],
  ['card-group', false],
])(
  'describes the input with its help text only where it shows (%s)',
  async (appearance, described) => {
    document.body.innerHTML = `
      <craft-radio-group label="Mode" name="mode" ${appearance ? `appearance="${appearance}"` : ''}>
        <craft-radio value="fit" label="Fit"><span slot="help-text" id="fit-help">Shrinks to fit</span></craft-radio>
        <craft-radio value="crop" label="Crop"></craft-radio>
      </craft-radio-group>
    `;
    await import('../radio-group/radio-group.js');
    const radio = document.querySelector('craft-radio')!;
    await radio.updateComplete;
    await new Promise(requestAnimationFrame);
    const input = radio.querySelector('input')!;
    const help = document.getElementById('fit-help')!;

    expect(help.getBoundingClientRect().height > 0).toBe(described);
    expect((input.getAttribute('aria-describedby') ?? '').split(' ')).toEqual(
      described
        ? expect.arrayContaining(['fit-help'])
        : expect.not.arrayContaining(['fit-help'])
    );
  }
);

it('describes the input with its help text again once the group stops drawing it as a button', async () => {
  document.body.innerHTML = `
    <craft-radio-group label="Mode" name="mode" appearance="button-group">
      <craft-radio value="fit" label="Fit"><span slot="help-text" id="fit-help">Shrinks to fit</span></craft-radio>
    </craft-radio-group>
  `;
  await import('../radio-group/radio-group.js');
  const group = document.querySelector('craft-radio-group')!;
  const radio = document.querySelector('craft-radio')!;
  await radio.updateComplete;

  group.removeAttribute('appearance');
  await group.updateComplete;
  await radio.updateComplete;

  expect(
    radio.querySelector('input')!.getAttribute('aria-describedby')
  ).toContain('fit-help');
});

it('describes the input with help text that arrives after it connects', async () => {
  document.body.innerHTML = `<craft-radio-group label="Mode" name="mode"><craft-radio value="fit" label="Fit"></craft-radio></craft-radio-group>`;
  await import('../radio-group/radio-group.js');
  const radio = document.querySelector('craft-radio')!;
  await radio.updateComplete;
  const help = radio.querySelector<HTMLElement>(':scope > [slot="help-text"]')!;

  help.textContent = 'Shrinks to fit';

  await expect
    .poll(() => radio.querySelector('input')!.getAttribute('aria-describedby'))
    .toContain(help.id);
});
