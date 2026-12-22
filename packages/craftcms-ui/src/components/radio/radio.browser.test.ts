import type {LitElement} from 'lit';
import {beforeEach, describe, expect, it} from 'vite-plus/test';
import '../../styles/cp.css';
import '../checkbox/checkbox.js';
import '../info-icon/info-icon.js';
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

  document.body.insertAdjacentHTML(
    'beforeend',
    '<craft-checkbox label="List"></craft-checkbox>'
  );
  const checkbox = document.querySelector('craft-checkbox')!;
  await checkbox.updateComplete;
  const gap = (choice: Element) =>
    choice.querySelector('label')!.getBoundingClientRect().left -
    choice.querySelector('input')!.getBoundingClientRect().right;

  expect(gap(radio)).toBeCloseTo(gap(checkbox), 0);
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

describe.each(['radio', 'checkbox'])('a craft-%s with an info icon', (type) => {
  const text = 'A long label that wraps onto a few lines';

  async function create() {
    document.body.innerHTML = `<div style="font: 14px/21px sans-serif"><craft-${type}>
      <input slot="input" type="${type}" id="choice" />
      <label slot="label" for="choice">${text}</label><craft-info-icon slot="label" label="More info">Why</craft-info-icon>
      <div slot="help-text">Help text</div>
    </craft-${type}></div>`;
    const choice = document.querySelector<LitElement>(`craft-${type}`)!;
    const icon = choice.querySelector('craft-info-icon')!;
    await choice.updateComplete;
    await icon.updateComplete;
    return {choice, icon, label: choice.querySelector('label')!};
  }

  it('keeps the icon on the label’s last line, without making it taller', async () => {
    const {choice, icon, label} = await create();

    for (let width = 120; width <= 400; width += 1) {
      choice.style.width = `${width}px`;
      const lastLine = [...label.getClientRects()].at(-1)!;
      const words = document.createRange();
      words.selectNodeContents(label.firstChild!);
      const lastWord = [...words.getClientRects()].at(-1)!;
      const box = icon.getBoundingClientRect();
      const middle = (box.top + box.bottom) / 2;

      expect(middle, `at ${width}px`).toBeGreaterThan(lastLine.top);
      expect(middle, `at ${width}px`).toBeLessThan(lastLine.bottom);
      expect(box.left).toBeGreaterThanOrEqual(lastWord.right - 0.5);
      expect(box.right).toBeLessThanOrEqual(
        choice.getBoundingClientRect().right + 0.5
      );
    }

    choice.style.width = '600px';
    const height = choice.getBoundingClientRect().height;
    icon.remove();
    expect(choice.getBoundingClientRect().height).toBeCloseTo(height, 1);
  });

  it('starts every line of the label and help text beside the input', async () => {
    const {choice, label} = await create();
    choice.style.width = '160px';
    const input = choice.querySelector('input')!.getBoundingClientRect();
    const [first, ...rest] = [
      ...label.getClientRects(),
      choice.querySelector('[slot="help-text"]')!.getBoundingClientRect(),
    ].map((rect) => rect.left);

    expect(rest.length).toBeGreaterThan(1);
    expect(first).toBeGreaterThan(input.right);
    rest.forEach((left) => expect(left).toBeCloseTo(first!, 0));
  });

  it('centers the input on the label’s first line', async () => {
    const {choice, label} = await create();
    const input = choice.querySelector('input')!;

    for (const width of ['600px', '160px']) {
      choice.style.width = width;
      const line = label.getClientRects()[0]!;
      const box = input.getBoundingClientRect();

      expect(
        Math.abs((box.top + box.bottom) / 2 - (line.top + line.bottom) / 2),
        `at ${width}`
      ).toBeLessThanOrEqual(1);
    }
  });

  it('leaves the icon out of the input’s name', async () => {
    const {page} = await import('vite-plus/test/browser');
    await create();

    await expect
      .element(page.getByRole(type as 'radio', {name: text, exact: true}))
      .toBeInTheDocument();
  });
});
