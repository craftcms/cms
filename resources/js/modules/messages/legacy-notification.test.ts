import $ from 'jquery';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import './components/cp-messages';

vi.mock('@/common/craft/icon-svg', () => ({iconSvg: async () => null}));

beforeEach(() => {
  vi.resetModules();
  vi.stubGlobal('$', Object.assign($, {isTouchCapable: () => false}));
  vi.stubGlobal('Craft', {
    AnimationBlocker: class {},
    getLocalStorage: () => undefined,
  });
  // Just enough of Garnish for `craft-cp.js` to define its classes
  const extend = (members: object): any => {
    class LegacyClass {
      addListener = vi.fn();
      on = vi.fn();
    }
    Object.defineProperties(
      LegacyClass.prototype,
      Object.getOwnPropertyDescriptors(members)
    );
    return Object.assign(LegacyClass, {extend});
  };
  vi.stubGlobal('Garnish', {
    Base: {extend},
    $doc: {ready: vi.fn()},
    isMobileBrowser: () => false,
    uiLayerManager: {on: vi.fn()},
  });
  document.body.innerHTML = '<cp-messages></cp-messages>';
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete ($ as any).isTouchCapable;
  document.body.replaceChildren();
});

/** The lines the notifications area has announced and not yet removed. */
const announced = () =>
  [
    ...document.querySelectorAll(
      'cp-messages [data-messages-announcements] > *'
    ),
  ].map((line) => line.textContent);

it.each([
  ['error', 'Error: Plugin settings couldn’t be saved.'],
  ['notice', 'Notice: Plugin settings saved.'],
])(
  'puts a legacy %s notification in its messages region, where it’s announced',
  async (type, expected) => {
    await import('../../../../packages/craftcms-legacy/cpcompat/src/craft-cp.js');
    const Craft = (window as any).Craft;
    Craft.cp = {$notificationContainer: $('cp-messages')};
    const notification = Object.assign(
      Object.create(Craft.CP.Notification.prototype),
      {type}
    );

    // As `show()` adds its element
    $(`<div class="notification" data-type="${type}"/>`)
      .text(expected.replace(/^\w+: /, ''))
      .appendTo(notification._region());

    await vi.waitFor(() => expect(announced()).toEqual([expected]));
  }
);
