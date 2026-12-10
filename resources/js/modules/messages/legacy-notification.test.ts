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
    t: (_category: string, message: string) => message,
    sendActionRequest: async () => ({data: {iconSvg: ''}}),
    initUiElements: vi.fn(),
  });
  const extend = (members: object, statics: object = {}): any => {
    class LegacyClass {
      addListener = vi.fn();
      on = vi.fn();
      trigger = vi.fn();

      constructor(...args: unknown[]) {
        (this as any).init?.(...args);
      }

      setSettings(settings: object, defaults: object): void {
        (this as any).settings = {...defaults, ...settings};
      }
    }
    Object.defineProperties(
      LegacyClass.prototype,
      Object.getOwnPropertyDescriptors(members)
    );
    return Object.assign(LegacyClass, statics, {extend});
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

const announced = () =>
  [
    ...document.querySelectorAll(
      'cp-messages [data-messages-announcements] > *'
    ),
  ].map((line) => line.textContent);

it.each([
  ['error', 'Plugin settings couldn’t be saved.', 'Error'],
  ['notice', 'Plugin settings saved.', 'Notice'],
])(
  'shows a legacy %s notification with the others, and announces it',
  async (type, message, label) => {
    await import('../../../../packages/craftcms-legacy/cpcompat/src/craft-cp.js');
    const Craft = (window as any).Craft;
    Craft.cp = {
      $notificationContainer: $('cp-messages'),
      updateNotificationStack: vi.fn(),
      elementThumbLoader: {load: vi.fn()},
    };

    await new Craft.CP.Notification(type, message, {animate: false}).show();

    expect(
      document.querySelector('cp-messages .message-region > .notification')
        ?.textContent
    ).toContain(message);
    await vi.waitFor(() =>
      expect(announced()).toEqual([`${label}: ${message}`])
    );
  }
);
