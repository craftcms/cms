import $ from 'jquery';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {PromiseQueue} from '@/common/utils/promise-queue';

/**
 * Element editor slideouts and saves broadcast from other tabs (#21610).
 *
 * Runs the legacy `Craft.ElementEditor` against a stand-in for the slideout
 * it was loaded into, which is all of `Craft.ElementEditorSlideout` the
 * editor's broadcast handling touches.
 */

const ELEMENT_ID = 12;

interface FakeSlideout {
  isOpen: boolean;
  elementEditor: unknown;
  settings: Record<string, unknown>;
  reload: ReturnType<typeof vi.fn>;
}

let broadcaster: EventTarget;
let visibility: DocumentVisibilityState;
let editors: Array<{destroy(): void}>;

beforeEach(async () => {
  vi.resetModules();
  editors = [];
  visibility = 'visible';
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(
    () => visibility
  );

  broadcaster = new EventTarget();
  vi.stubGlobal('$', $);
  vi.stubGlobal('jQuery', $);
  vi.stubGlobal('Craft', {
    systemUid: 'test',
    t: (_category: string, message: string) => message,
    cp: {$primaryForm: $(), $main: $()},
    Queue: PromiseQueue,
    FormObserver: class {
      destroy(): void {}
    },
    broadcaster,
    messageReceiver: new EventTarget(),
    namespaceInputName: (name: string) => name,
    namespaceId: (id: string) => id,
    escapeRegex: (str: string) => str,
    getLocalStorage: () => [],
  });
  await import('../../../../packages/craftcms-legacy/garnish/src/Garnish.js');
  await import('../../../../packages/craftcms-legacy/cpcompat/src/element-editor.js');
  // Skip re-recording the form's initial values, which would outlast the test.
  vi.spyOn((window as any).Garnish, 'requestAnimationFrame').mockReturnValue(0);
});

afterEach(() => {
  editors.forEach((editor) => editor.destroy());
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  document.body.innerHTML = '';
});

/** An element editor loaded into a slideout, as `ElementEditorSlideout` creates it. */
function openSlideout(): FakeSlideout {
  const $form = $('<form/>').appendTo(document.body);
  const slideout: FakeSlideout = {
    isOpen: true,
    elementEditor: null,
    settings: {},
    reload: vi.fn(),
  };
  $form.data('slideout', slideout);

  const editor = new (window as any).Craft.ElementEditor($form, {
    canSave: true,
    canonicalId: ELEMENT_ID,
    elementId: ELEMENT_ID,
  });
  slideout.elementEditor = editor;
  editors.push(editor);

  return slideout;
}

/** Saves the element in another tab, as many times as given. */
function broadcastSaves(count: number): void {
  for (let i = 0; i < count; i++) {
    broadcaster.dispatchEvent(
      new MessageEvent('message', {
        data: {event: 'saveElement', id: ELEMENT_ID},
      })
    );
  }
}

/** Lets the editor's queue work through what it has. */
async function settle(): Promise<void> {
  for (let i = 0; i < 20; i++) {
    await Promise.resolve();
  }
}

it('reloads an open element editor slideout when its element is saved in another tab', async () => {
  const slideout = openSlideout();

  broadcastSaves(1);
  await settle();

  expect(slideout.reload).toHaveBeenCalledOnce();
});

it('ignores broadcasts once an element editor slideout closes', async () => {
  const slideout = openSlideout();
  slideout.isOpen = false;

  broadcastSaves(3);
  await settle();

  expect(slideout.reload).not.toHaveBeenCalled();
});

it('reloads an open element editor slideout once for broadcasts queued while the tab was hidden', async () => {
  const slideout = openSlideout();
  // Reloading replaces the slideout's element editor with a new one.
  slideout.reload.mockImplementation(() => {
    slideout.elementEditor = null;
  });

  visibility = 'hidden';
  broadcastSaves(5);
  await settle();
  expect(slideout.reload).not.toHaveBeenCalled();

  visibility = 'visible';
  document.dispatchEvent(new Event('visibilitychange'));
  await settle();

  expect(slideout.reload).toHaveBeenCalledOnce();
});
