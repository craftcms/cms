import {beforeEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser';
import '../styles/cp.css';
import '../components/button/button.js';
import '../components/dialog/dialog.js';
import {confirmInDialog} from './confirm-dialog.js';

beforeEach(() => {
  document.body.innerHTML = '';
});

function ask(variant?: 'danger' | 'primary'): Promise<boolean> {
  return confirmInDialog({
    label: 'Delete entry',
    message: 'Delete “News”?',
    confirmLabel: 'Delete',
    variant,
  });
}

it('resolves with true when the confirm button is pressed, and removes itself', async () => {
  const confirmed = ask();

  await expect
    .element(page.getByRole('dialog', {name: 'Delete entry'}))
    .toBeVisible();
  await expect.element(page.getByText('Delete “News”?')).toBeVisible();
  await page.getByRole('button', {name: 'Delete', exact: true}).click();

  expect(await confirmed).toBe(true);
  expect(document.querySelector('craft-dialog')).toBeNull();
});

it('focuses Cancel first, so Enter resolves with false', async () => {
  const confirmed = ask();

  await expect
    .element(page.getByRole('button', {name: 'Cancel', exact: true}))
    .toHaveFocus();
  await userEvent.keyboard('{Enter}');

  expect(await confirmed).toBe(false);
  expect(document.querySelector('craft-dialog')).toBeNull();
});

it('resolves with false when it’s dismissed with Escape', async () => {
  const confirmed = ask();

  await expect
    .element(page.getByRole('dialog', {name: 'Delete entry'}))
    .toBeVisible();
  await userEvent.keyboard('{Escape}');

  expect(await confirmed).toBe(false);
});

async function confirmVariant(): Promise<string | null> {
  const button = page.getByRole('button', {name: 'Delete', exact: true});
  await expect.element(button).toBeVisible();
  const element = button.element();
  const host =
    element.closest('craft-button') ??
    (element.getRootNode() as ShadowRoot).host;

  return host.getAttribute('variant');
}

it('draws the confirm button as danger unless asked for primary', async () => {
  void ask();
  expect(await confirmVariant()).toBe('danger');

  document.body.innerHTML = '';
  void ask('primary');
  expect(await confirmVariant()).toBe('primary');
});

it('keeps Mod+S from reaching the page’s save shortcut while it asks', async () => {
  const saves: KeyboardEvent[] = [];
  const save = (event: KeyboardEvent) => saves.push(event);
  document.addEventListener('keydown', save);

  try {
    const confirmed = ask();
    await expect
      .element(page.getByRole('button', {name: 'Cancel', exact: true}))
      .toHaveFocus();
    await userEvent.keyboard('{Control>}s{/Control}');
    await userEvent.keyboard('{Escape}');

    expect(await confirmed).toBe(false);
    expect(saves.filter((event) => event.key.toLowerCase() === 's')).toEqual(
      []
    );
  } finally {
    document.removeEventListener('keydown', save);
  }
});
