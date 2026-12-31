import {beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser';
import {
  computeAccessibleDescription,
  computeAccessibleName,
} from 'dom-accessibility-api';
import type CraftField from './field.js';
import {LitElement} from 'lit';
import {FormControl} from '@src/mixins/FormControl';
import './field.js';
import '../textarea/textarea.js';
import '../input/input.js';
import '../select/select.js';
import '../combobox/combobox.js';
import '../../styles/cp.css';
import {backdropOf, contrast, isPainted} from '../../../test/contrast';

beforeEach(() => {
  document.body.innerHTML = '';
});

it('labels nested native controls', async () => {
  document.body.innerHTML =
    '<craft-field label="Operator"><craft-select slot="input"><select id="form-operator" slot="input"><option>equals</option></select></craft-select></craft-field><craft-field label="Title"><craft-input slot="input"><input id="form-value" slot="input" name="value"></craft-input></craft-field>';
  await vi.waitFor(() =>
    expect(computeAccessibleName(document.querySelector('input')!)).toBe(
      'Title'
    )
  );
  expect(computeAccessibleName(document.querySelector('select')!)).toBe(
    'Operator'
  );
});

class TestSlider extends FormControl(LitElement) {
  override get slots() {
    return {
      ...super.slots,
      input: () => {
        const slider = document.createElement('div');
        slider.setAttribute('role', 'slider');
        slider.setAttribute('aria-valuenow', '1');
        slider.tabIndex = 0;
        return slider;
      },
    };
  }
}
customElements.define('test-slider', TestSlider);

it('hands its label and descriptions to a custom control built on FormControl', async () => {
  document.body.innerHTML =
    '<craft-field label="Card width" help-text="How many columns the card spans."><test-slider slot="input"></test-slider><ul slot="feedback"><li>Card width must be at least 2 columns.</li></ul></craft-field>';
  const field = document.querySelector('craft-field')!;
  const control = page.getByRole('slider');

  await expect.element(control).toHaveAccessibleName('Card width');
  await expect
    .element(control)
    .toHaveAccessibleDescription(
      'How many columns the card spans. Card width must be at least 2 columns.'
    );
  expect(field.getAttribute('role')).toBeNull();
});

it('describes a control after the main one by its instructions and errors, keeping its own label', async () => {
  document.body.innerHTML =
    '<craft-field label="Color" help-text="The card’s accent."><craft-input slot="input"><input slot="input"></craft-input><craft-input slot="after" label="Custom color:"><input slot="input"></craft-input><ul slot="feedback"><li>Color is invalid.</li></ul></craft-field>';
  const [main, after] = document.querySelectorAll('input');

  await expect.element(main!).toHaveAccessibleName('Color');
  await expect.element(after!).toHaveAccessibleName('Custom color:');
  await expect
    .element(after!)
    .toHaveAccessibleDescription('The card’s accent. Color is invalid.');
});

it('describes a nested control by its instructions only while there are some', async () => {
  document.body.innerHTML =
    '<craft-field label="Title"><craft-input slot="input"><input slot="input"></craft-input></craft-field>';
  const field = document.querySelector<CraftField>('craft-field')!;
  const input = document.querySelector('input')!;

  await expect.element(input).toHaveAccessibleName('Title');
  // A reference to empty instructions computes to the same empty description
  // as no reference at all, so these checks read the reference itself.
  expect(input.getAttribute('aria-describedby') ?? '').toBe('');

  field.helpText = 'Some instructions';
  await expect.element(input).toHaveAccessibleDescription('Some instructions');

  field.helpText = '';
  await vi.waitFor(() =>
    expect(input.getAttribute('aria-describedby') ?? '').toBe('')
  );
});

it.each([false, true])(
  'labels a nested combobox and its listbox once (multiple: %s)',
  async (multiple) => {
    document.body.innerHTML = `<craft-field label="Entry Type" label-sr-only><craft-combobox slot="input" ${multiple ? 'multiple' : ''} options='[{"label":"Alpha","value":"a"}]'></craft-combobox></craft-field>`;
    const field = document.querySelector('craft-field')!;
    const combobox = document.querySelector('craft-combobox')!;
    await field.updateComplete;
    await combobox.updateComplete;
    // Picking up the field's label queues another update, which names the listbox.
    await combobox.updateComplete;
    expect(
      computeAccessibleName(combobox.querySelector('input:not([type=hidden])')!)
    ).toBe('Entry Type');
    expect(
      computeAccessibleName(combobox.querySelector('[role=listbox]')!)
    ).toBe('Entry Type');
  }
);

describe('spacing', () => {
  async function renderField(attrs: string): Promise<CraftField> {
    document.body.innerHTML = `<craft-field ${attrs}><input slot="input"></craft-field>`;
    const field = document.querySelector('craft-field')!;
    await field.updateComplete;
    return field;
  }

  /** Distance from the top of the field to the top of the input group. */
  function inputOffset(field: CraftField): number {
    const inputGroup = field.shadowRoot!.querySelector(
      '.form-field__group-two'
    )!;
    return (
      inputGroup.getBoundingClientRect().top - field.getBoundingClientRect().top
    );
  }

  it('leaves no space above the input without a label', async () => {
    expect(inputOffset(await renderField(''))).toBe(0);
  });

  it('leaves no space above the input for a visually hidden label', async () => {
    const field = await renderField('label="Title" label-sr-only');

    expect(inputOffset(field)).toBe(0);
    expect(computeAccessibleName(field.querySelector('input')!)).toBe('Title');
  });

  it('spaces instructions from the input when the label is visually hidden', async () => {
    const field = await renderField(
      'label="Title" label-sr-only help-text="Some instructions"'
    );
    const helpText = field.shadowRoot!.querySelector('.form-field__help-text')!;

    expect(
      helpText.getBoundingClientRect().top - field.getBoundingClientRect().top
    ).toBe(0);
    expect(inputOffset(field)).toBeGreaterThan(
      helpText.getBoundingClientRect().height
    );
  });
});

it.each([
  [
    'a nested craft control',
    '<craft-field label="Width"><craft-input slot="input"><input slot="input"></craft-input></craft-field>',
    'input',
  ],
  [
    'a group',
    '<craft-field label="Width" fieldset><input slot="input" type="checkbox"></craft-field>',
    'craft-field',
  ],
])(
  'drops replaced and cleared labelled-by and described-by references from %s',
  async (_case, markup, target) => {
    document.body.innerHTML = `<span id="name-a">Alpha</span><span id="name-b">Beta</span><span id="desc-a">First</span><span id="desc-b">Second</span>${markup}`;
    const field = document.querySelector<CraftField>('craft-field')!;
    const element = document.querySelector<HTMLElement>(target)!;
    await field.updateComplete;
    const reference = async (
      labelledBy: string | null,
      describedBy: string | null
    ) => {
      field.labelledBy = labelledBy;
      field.describedBy = describedBy;
      await field.updateComplete;
      return {
        name: computeAccessibleName(element).trim(),
        description: computeAccessibleDescription(element).trim(),
      };
    };

    const first = await reference('name-a', 'desc-a');
    expect(first.name).toContain('Alpha');
    expect(first.description).toBe('First');

    const replaced = await reference('name-b', 'desc-b');
    expect(replaced.name).toContain('Beta');
    expect(replaced.name).not.toContain('Alpha');
    expect(replaced.description).toBe('Second');

    expect(await reference(null, null)).toEqual({
      name: 'Width',
      description: '',
    });
  }
);

function translationButton(field: CraftField): HTMLElement {
  return field
    .querySelector('craft-info-icon')!
    .shadowRoot!.querySelector('craft-button')!;
}

it('explains a translatable field in an info icon, opened and closed from the keyboard', async () => {
  const field = document.createElement('craft-field');
  field.label = 'Title';
  field.translatable = true;
  field.translationDescription = 'Translated per site.';
  field.innerHTML = '<input slot="input" type="text">';
  document.body.append(field);
  await field.updateComplete;

  const infoIcon = field.querySelector('craft-info-icon')!;
  await infoIcon.updateComplete;
  const button = translationButton(field);
  const tooltip = infoIcon.shadowRoot!.querySelector('craft-tooltip')!;

  await expect.element(button).toBeVisible();
  await expect
    .element(button)
    .toHaveAccessibleName('More info about Title translation');
  await userEvent.tab();
  expect(infoIcon.shadowRoot!.activeElement).toBe(button);
  expect(tooltip.open).toBe(false);

  await userEvent.keyboard('{Enter}');
  await expect.poll(() => tooltip.open).toBe(true);
  expect(infoIcon).toHaveTextContent('Translated per site.');

  await userEvent.keyboard('{Escape}');
  await expect.poll(() => tooltip.open).toBe(false);
  expect(infoIcon.shadowRoot!.activeElement).toBe(button);

  await userEvent.tab();
  expect(document.activeElement).toBe(field.querySelector('input'));
});

it.each([
  ['an input', '<input slot="input" type="text">'],
  [
    'a craft-input',
    '<craft-input slot="input"><input slot="input"></craft-input>',
  ],
])(
  'keeps the translation help out of the name of %s, and names it by the field',
  async (_case, control) => {
    document.body.innerHTML = `<craft-field label="Title" translatable required>${control}</craft-field>`;
    const field = document.querySelector<CraftField>('craft-field')!;
    field.translationDescription = 'This field is translated for each site.';
    await field.updateComplete;
    const infoIcon = field.querySelector('craft-info-icon')!;
    await infoIcon.updateComplete;

    await expect
      .element(page.getByRole('textbox'))
      .toHaveAccessibleName('Title Required');
    await expect
      .element(page.getByRole('button'))
      .toHaveAccessibleName('More info about Title translation');
    expect(infoIcon.closest('label')).toBeNull();

    await userEvent.click(translationButton(field));
    await expect
      .poll(
        () => infoIcon.shadowRoot!.querySelector('[role="status"]')?.textContent
      )
      .toBe('This field is translated for each site.');
  }
);

it('settles once its translation help is in place, and updates it rather than replacing it', async () => {
  document.body.innerHTML = `<craft-field label="Title" translatable required><input slot="input" type="text"></craft-field>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  const infoIcon = field.querySelector('craft-info-icon')!;
  let changes = 0;
  const observer = new MutationObserver((records) => {
    changes += records.length;
  });
  observer.observe(field, {childList: true});

  await new Promise((resolve) => setTimeout(resolve, 300));
  expect(changes).toBe(0);

  field.translationDescription = 'This field is translated for each language.';
  field.label = 'Headline';
  await field.updateComplete;
  await new Promise((resolve) => setTimeout(resolve, 300));
  observer.disconnect();

  expect(field.querySelector('craft-info-icon')).toBe(infoIcon);
  expect(infoIcon.textContent).toBe(
    'This field is translated for each language.'
  );
  expect(infoIcon.label).toBe('More info about Headline translation');
  expect(changes).toBe(0);

  field.translatable = false;
  await field.updateComplete;
  expect(field.querySelector('craft-info-icon')).toBeNull();
});

it('names the translation help by a slotted label’s own text, as the control panel renders it', async () => {
  document.body.innerHTML = `<craft-field translatable required><label slot="label">Summary</label><input slot="input" type="text"></craft-field>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  const infoIcon = field.querySelector('craft-info-icon')!;
  await infoIcon.updateComplete;

  field.requestUpdate('translationDescription');
  await field.updateComplete;

  await expect
    .element(page.getByRole('textbox'))
    .toHaveAccessibleName('Summary Required');
  await expect
    .element(page.getByRole('button'))
    .toHaveAccessibleName('More info about Summary translation');
});

it('renames the translation help when a slotted label’s text changes, keeping the same icon', async () => {
  document.body.innerHTML = `<craft-field translatable required><label slot="label">Summary</label><input slot="input" type="text"></craft-field>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  const infoIcon = field.querySelector('craft-info-icon')!;
  const label = field.querySelector('label')!;

  label.firstChild!.textContent = 'Headline';

  await expect
    .element(page.getByRole('textbox'))
    .toHaveAccessibleName('Headline Required');
  await expect
    .element(page.getByRole('button'))
    .toHaveAccessibleName('More info about Headline translation');
  expect(field.querySelector('craft-info-icon')).toBe(infoIcon);
});

it('gives the translation help a target of at least 24×24 CSS px beside its label', async () => {
  await import('../../styles/cp.css');
  document.body.innerHTML = `<craft-field label="Title" translatable required><input slot="input" type="text"></craft-field>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  await field.querySelector('craft-info-icon')!.updateComplete;
  const box = translationButton(field).getBoundingClientRect();

  expect(box.width).toBeGreaterThanOrEqual(24);
  expect(box.height).toBeGreaterThanOrEqual(24);
});

it('keeps the translation help out of a fieldset’s name', async () => {
  document.body.innerHTML = `<craft-field label="Width" fieldset translatable><input slot="input" type="checkbox"></craft-field>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  await field.querySelector('craft-info-icon')!.updateComplete;

  await expect.element(page.getByRole('group')).toHaveAccessibleName('Width');
  await expect
    .element(page.getByRole('button'))
    .toHaveAccessibleName('More info about Width translation');
});

it.each([
  ['an input', '<input slot="input" type="text">'],
  [
    'a craft-input',
    '<craft-input slot="input"><input slot="input"></craft-input>',
  ],
])(
  'keeps focus on the translation help when it is pressed, for %s',
  async (_case, control) => {
    const field = document.createElement('craft-field');
    field.label = 'Title';
    field.translatable = true;
    field.innerHTML = control;
    document.body.append(field);
    await field.updateComplete;
    await field.querySelector('craft-info-icon')!.updateComplete;
    const button = translationButton(field);

    await userEvent.click(button);
    expect(document.activeElement).toBe(field.querySelector('craft-info-icon'));

    await userEvent.keyboard('{Enter}');
    await userEvent.keyboard(' ');
    expect(document.activeElement).toBe(field.querySelector('craft-info-icon'));

    const label = field._labelNode!;
    await userEvent.click(label, {
      position: {x: 1, y: label.getBoundingClientRect().height / 2},
    });
    await expect.element(field.querySelector('input')!).toHaveFocus();
  }
);

it.each([
  ['a textarea', '<textarea slot="input" maxlength="100"></textarea>'],
  [
    'a craft-textarea',
    '<craft-textarea slot="input" maxlength="100"><textarea slot="input" maxlength="100"></textarea></craft-textarea>',
  ],
])('keeps %s with a maxlength spanning the column', async (_case, control) => {
  document.body.innerHTML = `<div style="width: 400px"><craft-field label="Notes">${control}</craft-field></div>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;

  expect(
    field
      .shadowRoot!.querySelector('.input-group__container')!
      .getBoundingClientRect().width
  ).toBe(400);
});

it.each([
  ['width="auto"', '<craft-field label="Date" width="auto">'],
  ['a maxlength', '<craft-field label="Code">'],
])(
  'shrinks only the input of a field with %s, keeping its heading spanning the column',
  async (_case, open) => {
    const input = open.includes('auto')
      ? '<input slot="input" size="8">'
      : '<input slot="input" size="8" maxlength="8">';
    document.body.innerHTML = `<div style="width: 400px">${open}${input}<button slot="actions">Actions</button></craft-field></div>`;
    const field = document.querySelector<CraftField>('craft-field')!;
    await field.updateComplete;
    const width = (element: Element) => element.getBoundingClientRect().width;
    const container = field.shadowRoot!.querySelector(
      '.input-group__container'
    )!;

    expect(width(field)).toBe(400);
    expect(width(field.shadowRoot!.querySelector('.form-field__label')!)).toBe(
      400
    );
    expect(width(container)).toBeLessThan(400);
  }
);

it('keeps a maxlength wider than the column within the column', async () => {
  // A Title's 255-character maxlength sizes its input far wider than a form.
  document.body.innerHTML =
    '<div style="width: 400px"><craft-field label="Title"><craft-input slot="input" maxlength="255"><input slot="input" maxlength="255" size="255"></craft-input></craft-field></div>';
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  await vi.waitFor(() =>
    expect(field.hasAttribute('has-maxlength')).toBe(true)
  );

  expect(
    field
      .shadowRoot!.querySelector('.input-group__input')!
      .getBoundingClientRect().width
  ).toBeLessThanOrEqual(400);
  expect(
    field.querySelector('craft-input')!.getBoundingClientRect().width
  ).toBeLessThanOrEqual(400);
});

it.each(['light', 'dark'])(
  'draws the read-only badge as a quiet chip with 4.5:1 text in the %s theme',
  async (theme) => {
    document.body.innerHTML = `
      <div data-theme="${theme}" style="background-color: var(--c-surface-default)">
        <craft-field label="Title" readonly></craft-field>
      </div>`;
    const field = document.querySelector<CraftField>('craft-field')!;
    await field.updateComplete;
    const surface = getComputedStyle(
      document.querySelector('[data-theme]')!
    ).backgroundColor;
    const badge = getComputedStyle(
      field.shadowRoot!.querySelector('.read-only-badge')!
    );

    expect(contrast(badge.color, badge.backgroundColor)).toBeGreaterThanOrEqual(
      4.5
    );
    expect(contrast(badge.backgroundColor, surface)).toBeLessThan(
      contrast(badge.color, surface)
    );
  }
);

describe.each(['light', 'dark'])('in the %s theme', (theme) => {
  it.each([
    '--c-surface-default',
    '--c-surface-sunken',
    '--c-surface-page',
    '--c-surface-details',
  ])('draws the outdated-field bar at 3:1 on %s', async (surface) => {
    document.body.innerHTML = `
      <div data-theme="${theme}" style="background: var(${surface}); padding: 8px">
        <craft-field label="Title" status="outdated" status-label="Updated by someone else"></craft-field>
      </div>`;
    const field = document.querySelector<CraftField>('craft-field')!;
    await field.updateComplete;
    const bar = field.shadowRoot!.querySelector(
      '.form-field__status-indicator'
    )!;
    const {backgroundColor} = getComputedStyle(bar);

    expect(isPainted(backgroundColor)).toBe(true);
    expect(contrast(backgroundColor, backdropOf(bar))).toBeGreaterThanOrEqual(
      3
    );
  });
});

it('draws a label badge right after the read-only badge, at its size and weight', async () => {
  document.body.innerHTML = `
    <craft-field label="Title" readonly>
      <span slot="label-badge">Changed</span>
    </craft-field>`;
  const field = document.querySelector<CraftField>('craft-field')!;
  await field.updateComplete;
  const readOnly = field.shadowRoot!.querySelector('.read-only-badge')!;
  const badge = field.querySelector('[slot="label-badge"]')!;
  const readOnlyBox = readOnly.getBoundingClientRect();
  const badgeBox = badge.getBoundingClientRect();

  expect(badgeBox.height).toBe(readOnlyBox.height);
  expect(badgeBox.top).toBe(readOnlyBox.top);
  expect(badgeBox.left).toBeGreaterThan(readOnlyBox.right);
  expect(getComputedStyle(badge).fontWeight).toBe(
    getComputedStyle(readOnly).fontWeight
  );
});
