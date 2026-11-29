import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import {afterEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {askTabName} from './askTabName';

afterEach(() => {
  document.body.innerHTML = '';
});

it('resolves with the name typed, trimmed, and removes itself', async () => {
  const name = askTabName();

  const field = page.getByRole('textbox', {name: 'Name'});
  await expect.element(field).toHaveFocus();
  await userEvent.keyboard('  News  ');
  await page.getByRole('button', {name: 'Add', exact: true}).click();

  expect(await name).toBe('News');
  expect(document.querySelector('craft-dialog')).toBeNull();
});

it('resolves with nothing when it’s cancelled, even after the name changes', async () => {
  const name = askTabName('General');

  await expect
    .element(page.getByRole('dialog', {name: 'Rename tab'}))
    .toBeVisible();
  await expect
    .element(page.getByRole('textbox', {name: 'Name'}))
    .toHaveValue('General');
  await userEvent.keyboard('Overview');
  await page.getByRole('button', {name: 'Cancel', exact: true}).click();

  expect(await name).toBeNull();
});
