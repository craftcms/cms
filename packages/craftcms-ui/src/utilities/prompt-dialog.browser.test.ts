import {beforeEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser';
import '../styles/cp.css';
import '../components/button/button.js';
import '../components/dialog/dialog.js';
import '../components/input/input.js';
import {promptInDialog} from './prompt-dialog.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

function ask(value?: string): Promise<string | null> {
  return promptInDialog({
    label: 'Rename group',
    inputLabel: 'Group name',
    value,
    submitLabel: 'Save',
  });
}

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

it('resolves with null when it’s canceled, even after the text changes', async () => {
  const name = ask('General');

  await page.getByRole('textbox', {name: 'Group name'}).fill('Overview');
  await page.getByRole('button', {name: 'Cancel', exact: true}).click();

  expect(await name).toBeNull();
});

it('resolves with null when it’s submitted blank', async () => {
  const name = ask('General');

  await page.getByRole('textbox', {name: 'Group name'}).fill('   ');
  await page.getByRole('button', {name: 'Save', exact: true}).click();

  expect(await name).toBeNull();
});
