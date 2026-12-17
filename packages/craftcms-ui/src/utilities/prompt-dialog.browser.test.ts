import {beforeEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser';
import '../styles/cp.css';
import '../components/button/button.js';
import '../components/dialog/dialog.js';
import '../components/input/input.js';
import {promptInDialog} from './prompt-dialog.js';
import {deepActiveElement} from '../../test/deep-active';

beforeEach(() => {
  document.body.innerHTML = '';
});

function ask(value?: string, autofocus = true): Promise<string | null> {
  return promptInDialog({
    label: 'Rename group',
    inputLabel: 'Group name',
    value,
    submitLabel: 'Save',
    autofocus,
  });
}

it('focuses its title on open unless autofocus is asked for', async () => {
  void ask('General', false);

  await expect
    .element(page.getByRole('dialog', {name: 'Rename group'}))
    .toBeVisible();
  await expect
    .poll(() => {
      const active = deepActiveElement();
      return `${active?.localName} ${active?.textContent?.trim()}`;
    })
    .toBe('h2 Rename group');
  await userEvent.tab();
  await userEvent.tab();
  await expect
    .element(page.getByRole('textbox', {name: 'Group name'}))
    .toHaveFocus();
});

it('resolves with the text typed, trimmed, and removes itself', async () => {
  const name = ask();

  await expect
    .element(page.getByRole('dialog', {name: 'Rename group'}))
    .toBeVisible();
  await expect
    .element(page.getByRole('textbox', {name: 'Group name'}))
    .toHaveFocus();
  await userEvent.keyboard('  News  ');
  await page.getByRole('button', {name: 'Save', exact: true}).click();

  expect(await name).toBe('News');
  expect(document.querySelector('craft-dialog')).toBeNull();
});

it('starts with the value given, and submits on Enter', async () => {
  const name = ask('General');

  const field = page.getByRole('textbox', {name: 'Group name'});
  await expect.element(field).toHaveValue('General');
  await field.fill('Overview');
  await userEvent.keyboard('{Enter}');

  expect(await name).toBe('Overview');
});

/** What the prompt's own status region says, not its buttons'. */
const statusText = () =>
  document.querySelector('craft-dialog form > [role="status"]')?.textContent;

it('announces the blank error when Enter is pressed in the field', async () => {
  void ask('General');
  const field = page.getByRole('textbox', {name: 'Group name'});

  await field.fill('');
  await userEvent.keyboard('{Enter}');

  // Focus was already on the field, so moving it there again reads nothing.
  await expect.poll(statusText).toBe('Group name cannot be blank.');
  await expect.element(field).toHaveFocus();
  // It's for screen readers only: nothing shows on screen.
  const box = document
    .querySelector('craft-dialog form > [role="status"]')!
    .getBoundingClientRect();
  expect(box.width * box.height).toBeLessThanOrEqual(1);

  await field.fill('Overview');
  await expect.poll(statusText).toBe('');
});

it('clears the announcement after a few seconds, keeping the field’s error', async () => {
  void ask('General');
  const field = page.getByRole('textbox', {name: 'Group name'});

  await field.fill('');
  await userEvent.keyboard('{Enter}');
  await expect.poll(statusText).toBe('Group name cannot be blank.');

  await expect.poll(statusText, {timeout: 7000}).toBe('');
  await expect
    .element(field)
    .toHaveAccessibleDescription('Group name cannot be blank.');
  await expect.element(field).toHaveAttribute('aria-invalid', 'true');
});

it('leaves the blank error to the field’s description when focus moves there', async () => {
  void ask('General');
  const field = page.getByRole('textbox', {name: 'Group name'});

  await field.fill('');
  await page.getByRole('button', {name: 'Save', exact: true}).click();

  await expect.element(field).toHaveFocus();
  await expect
    .element(field)
    .toHaveAccessibleDescription('Group name cannot be blank.');
  await expect.poll(statusText).toBe('');
});

it('resolves with null when it’s canceled, even after the text changes', async () => {
  const name = ask('General');

  await page.getByRole('textbox', {name: 'Group name'}).fill('Overview');
  await page.getByRole('button', {name: 'Cancel', exact: true}).click();

  expect(await name).toBeNull();
});

it('stays open with an error on the field when it’s submitted blank', async () => {
  const name = ask('General');
  let settled = false;
  void name.then(() => (settled = true));
  const field = page.getByRole('textbox', {name: 'Group name'});

  await field.fill('   ');
  await page.getByRole('button', {name: 'Save', exact: true}).click();

  await expect
    .element(page.getByRole('dialog', {name: 'Rename group'}))
    .toBeVisible();
  await expect.element(field).toHaveFocus();
  await expect.element(field).toHaveAttribute('aria-invalid', 'true');
  await expect
    .element(field)
    .toHaveAccessibleDescription('Group name cannot be blank.');
  expect(settled).toBe(false);

  await field.fill('Overview');
  await expect.element(field).not.toHaveAttribute('aria-invalid');
  await expect
    .element(field)
    .not.toHaveAccessibleDescription('Group name cannot be blank.');
  await userEvent.keyboard('{Enter}');
  expect(await name).toBe('Overview');
});
