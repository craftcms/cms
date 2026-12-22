import {effectScope} from 'vue';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {
  useUnsavedChangesGuard,
  withoutUnsavedChangesGuard,
} from './useUnsavedChangesGuard';

let dirty = true;
let scope: ReturnType<typeof effectScope>;
const confirm = vi.fn(() => false);

/** Dispatches the event Inertia fires before a visit, and reports whether the visit would go ahead. */
function visit(
  href: string,
  {method = 'get', preserveState = false, prefetch = false} = {}
): boolean {
  return document.dispatchEvent(
    new CustomEvent('inertia:before', {
      cancelable: true,
      detail: {
        visit: {
          url: new URL(href, window.location.origin),
          method,
          preserveState,
          prefetch,
        },
      },
    })
  );
}

beforeEach(() => {
  dirty = true;
  confirm.mockReset().mockReturnValue(false);
  vi.stubGlobal('confirm', confirm);
  window.history.replaceState(null, '', '/admin/settings/cp-nav');
  scope = effectScope();
  scope.run(() => useUnsavedChangesGuard(() => dirty));
});

afterEach(() => {
  scope.stop();
  vi.unstubAllGlobals();
});

it('asks before a visit to another page leaves unsaved changes behind', () => {
  expect(visit('/admin/settings/cp-nav/groups/2')).toBe(false);
  expect(confirm).toHaveBeenCalledOnce();

  confirm.mockReturnValue(true);
  expect(visit('/admin/settings/cp-nav/groups/2')).toBe(true);
});

it('lets visits go ahead when nothing would be lost', () => {
  expect(visit('/admin/settings/cp-nav', {preserveState: true})).toBe(true);
  expect(visit('/admin/settings/sites', {method: 'post'})).toBe(true);
  expect(visit('/admin/settings/sites', {prefetch: true})).toBe(true);
  expect(withoutUnsavedChangesGuard(() => visit('/admin/settings'))).toBe(true);

  dirty = false;
  expect(visit('/admin/settings/sites')).toBe(true);
  expect(confirm).not.toHaveBeenCalled();
});

it('asks before reloading the page without preserving its state', () => {
  expect(visit('/admin/settings/cp-nav')).toBe(false);
  expect(visit('/admin/settings/sites', {preserveState: true})).toBe(false);
});

it('stops asking once its scope ends', () => {
  scope.stop();

  expect(visit('/admin/settings/sites')).toBe(true);
  expect(confirm).not.toHaveBeenCalled();
});

it('asks the browser to confirm unloading the page with unsaved changes', () => {
  const unload = new Event('beforeunload', {cancelable: true});
  window.dispatchEvent(unload);
  expect(unload.defaultPrevented).toBe(true);

  dirty = false;
  const clean = new Event('beforeunload', {cancelable: true});
  window.dispatchEvent(clean);
  expect(clean.defaultPrevented).toBe(false);
});
