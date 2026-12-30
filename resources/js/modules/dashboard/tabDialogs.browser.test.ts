import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/dialog/dialog';
import '@craftcms/ui/components/input/input';
import {afterEach, expect, it} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import {askTabName, confirmTabRemoval} from './tabDialogs';

afterEach(() => {
  document.body.innerHTML = '';
});

it('asks to remove a tab along with its widgets', async () => {
  const confirmed = confirmTabRemoval('News', 2);

  await expect
    .element(page.getByRole('dialog', {name: 'Remove tab'}))
    .toBeVisible();
  await expect
    .element(
      page.getByText('Remove “News”? Its 2 widgets will be removed with it.')
    )
    .toBeVisible();
  await page.getByRole('button', {name: 'Remove', exact: true}).click();

  expect(await confirmed).toBe(true);
});

it('asks for a new name when renaming a tab', async () => {
  const name = askTabName('General');

  await expect
    .element(page.getByRole('dialog', {name: 'Rename tab'}))
    .toBeVisible();
  await expect
    .element(page.getByRole('textbox', {name: 'Name'}))
    .toHaveValue('General');
  await page.getByRole('textbox', {name: 'Name'}).fill('Overview');
  await page.getByRole('button', {name: 'Save', exact: true}).click();

  expect(await name).toBe('Overview');
});
