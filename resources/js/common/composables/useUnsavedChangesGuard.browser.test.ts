import {effectScope} from 'vue';
import {afterEach, beforeAll, beforeEach, expect, it, vi} from 'vite-plus/test';
import {
  installUnsavedChangesHistoryGuard,
  useUnsavedChangesGuard,
} from './useUnsavedChangesGuard';

let dirty = true;
let scope: ReturnType<typeof effectScope>;
const confirm = vi.fn(() => false);
/** Stands in for Inertia's own `popstate` listener, which renders the entry. */
const rendered = vi.fn();

beforeAll(() => {
  installUnsavedChangesHistoryGuard();
  window.addEventListener('popstate', rendered);
});

beforeEach(async () => {
  dirty = true;
  confirm.mockReset().mockReturnValue(false);
  rendered.mockReset();
  vi.stubGlobal('confirm', confirm);

  // Entries Inertia pushed: a page to go back to, the guarded page, and a
  // page to go forward to.
  window.history.pushState({page: {url: '/settings'}}, '', '?page=settings');
  window.history.pushState({page: {url: '/cp-nav'}}, '', '?page=cp-nav');
  window.history.pushState({page: {url: '/sites'}}, '', '?page=sites');
  await traverse(-1);
  rendered.mockReset();

  scope = effectScope();
  scope.run(() => useUnsavedChangesGuard(() => dirty));
});

afterEach(() => {
  scope.stop();
  vi.unstubAllGlobals();
});

/** Goes back or forward, and waits for the history to settle. */
async function traverse(delta: number): Promise<void> {
  window.history.go(delta);
  await new Promise((resolve) => setTimeout(resolve, 200));
}

function currentPage(): string | null {
  return new URLSearchParams(window.location.search).get('page');
}

it('keeps the page when the person stays instead of going back or forward', async () => {
  await traverse(-1);
  expect(confirm).toHaveBeenCalledOnce();
  expect(currentPage()).toBe('cp-nav');
  expect(rendered).not.toHaveBeenCalled();

  await traverse(1);
  expect(confirm).toHaveBeenCalledTimes(2);
  expect(currentPage()).toBe('cp-nav');
  expect(rendered).not.toHaveBeenCalled();
});

it('goes back once the person agrees, or when nothing would be lost', async () => {
  confirm.mockReturnValue(true);
  await traverse(-1);
  expect(currentPage()).toBe('settings');
  expect(rendered).toHaveBeenCalledOnce();

  dirty = false;
  await traverse(1);
  expect(confirm).toHaveBeenCalledOnce();
  expect(currentPage()).toBe('cp-nav');
  expect(rendered).toHaveBeenCalledTimes(2);
});

it('stops asking once its scope ends', async () => {
  scope.stop();
  await traverse(-1);

  expect(confirm).not.toHaveBeenCalled();
  expect(currentPage()).toBe('settings');
});
