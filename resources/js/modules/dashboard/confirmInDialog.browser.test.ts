import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import {afterEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {confirmTabRemoval} from './confirmInDialog';

afterEach(() => {
  document.body.innerHTML = '';
});

it('resolves with true when Remove is pressed, and removes itself', async () => {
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
  expect(document.querySelector('craft-dialog')).toBeNull();
});

it('focuses Cancel first, so Enter keeps the tab', async () => {
  const confirmed = confirmTabRemoval('News', 1);

  await expect
    .element(page.getByRole('button', {name: 'Cancel', exact: true}))
    .toHaveFocus();
  await userEvent.keyboard('{Enter}');

  expect(await confirmed).toBe(false);
});

it('resolves with false when it’s dismissed with Escape', async () => {
  const confirmed = confirmTabRemoval('News', 1);

  await expect
    .element(page.getByRole('dialog', {name: 'Remove tab'}))
    .toBeVisible();
  await userEvent.keyboard('{Escape}');

  expect(await confirmed).toBe(false);
});
