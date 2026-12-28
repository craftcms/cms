import {Base} from '@craftcms/garnish';
import jquery from 'jquery';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {registerPreview} from '@/modules/elements/live-preview/previews';
import type {LivePreviewController} from '@/modules/elements/live-preview/useLivePreview';
import {NestedElementManager} from './nested-element-manager';

class Emitter extends Base {}

afterEach(() => {
  document.body.replaceChildren();
  vi.unstubAllGlobals();
});

/**
 * Runs `createElement()` against a cards-mode stand-in for the manager, with
 * `Craft.createElementEditor()` capturing the slideout it opens.
 */
async function createInCards(deleteDraft: () => Promise<unknown>) {
  const elements = jquery('<ul class="elements"/>').appendTo(document.body);
  const slideout = Object.assign(new Emitter(), {elementEditor: new Emitter()});
  let settings: any;
  const sendActionRequest = vi.fn(async (_method: string, action: string) => {
    if (action === 'elements/create') {
      return {data: {element: {id: 12, draftId: 34, siteId: 1}}};
    }
    return deleteDraft();
  });
  const displayError = vi.fn();

  vi.stubGlobal('$', jquery);
  vi.stubGlobal('Craft', {
    sendActionRequest,
    createElementEditor: (_type: string, s: unknown) => {
      settings = s;
      return slideout;
    },
    cp: {announce() {}, displayError},
  });

  const manager = Object.assign(Object.create(NestedElementManager.prototype), {
    settings: {mode: 'cards', ownerId: 5, fieldId: 6, ownerSiteId: 1},
    elementType: 'craft\\elements\\Entry',
    $elements: elements,
    $createBtn: null,
    elementEditor: null,
    creatingElement: false,
    markAsDirty: async () => true,
    updateCreateBtn() {},
    deinitCards() {},
    addElementCard: async () =>
      jquery('<div class="card"/>').appendTo(
        jquery('<li/>').appendTo(elements)
      ),
  }) as NestedElementManager;

  await manager.createElement();

  // the first autosave shows the card
  slideout.trigger('load');
  slideout.elementEditor.trigger('update');
  await vi.waitFor(() => expect(elements.children()).toHaveLength(1));

  const close = async () => {
    if ((await settings.beforeClose()) === false) {
      return false;
    }
    slideout.trigger('close');
    return true;
  };

  return {elements, slideout, settings, sendActionRequest, displayError, close};
}

it('deletes a new element when its slideout closes without creating it', async () => {
  const {elements, settings, sendActionRequest, close} = await createInCards(
    async () => ({data: {}})
  );
  const preview = {refresh: vi.fn(async () => {})};
  const unregister = registerPreview(
    preview as unknown as LivePreviewController
  );

  expect(settings.confirmClose()).toBe(true);
  expect(await close()).toBe(true);
  expect(sendActionRequest).toHaveBeenLastCalledWith(
    'POST',
    'elements/delete-draft',
    {data: {elementId: 12, draftId: 34, siteId: 1}}
  );
  await vi.waitFor(() => expect(elements.children()).toHaveLength(0));
  // Live Preview may have shown the draft
  expect(preview.refresh).toHaveBeenCalled();
  unregister();
});

it('keeps a new element once it was created', async () => {
  const {elements, slideout, settings, sendActionRequest, close} =
    await createInCards(async () => ({data: {}}));

  slideout.trigger('submit');

  expect(settings.confirmClose()).toBe(false);
  expect(await close()).toBe(true);
  expect(sendActionRequest).not.toHaveBeenCalledWith(
    'POST',
    'elements/delete-draft',
    expect.anything()
  );
  expect(elements.children()).toHaveLength(1);
});

it('stays open with its card when the delete fails', async () => {
  const {elements, displayError, close} = await createInCards(async () => {
    throw {response: {data: {message: 'Nope'}}};
  });

  expect(await close()).toBe(false);
  expect(displayError).toHaveBeenCalledWith('Nope');
  expect(elements.children()).toHaveLength(1);
});
