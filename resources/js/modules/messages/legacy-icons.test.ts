import {expect, it, vi} from 'vite-plus/test';

type Extendable = {
  (): void;
  prototype: object;
  extend: typeof extend;
};

function extend(this: Extendable | void, proto: object, statics?: object) {
  const Class = function () {} as unknown as Extendable;
  // copied as descriptors, since running the script's getters would throw
  Class.prototype = Object.create(
    this?.prototype ?? {},
    Object.getOwnPropertyDescriptors(proto)
  );
  Object.defineProperties(
    Class,
    Object.getOwnPropertyDescriptors(statics ?? {})
  );
  return Object.assign(Class, {extend});
}

it('shows legacy success notifications with the circled check', async () => {
  vi.stubGlobal('Garnish', {Base: {extend}});
  vi.stubGlobal('$', () => ({}));
  vi.stubGlobal('Craft', {t: (_category: string, message: string) => message});
  await import('../../../../packages/craftcms-legacy/cpcompat/src/craft-cp.js');

  const displayNotification = vi.fn();
  const CP = (window as unknown as {Craft: {CP: Extendable}}).Craft.CP;
  (
    CP.prototype as {displaySuccess: (message: string) => void}
  ).displaySuccess.call({displayNotification}, 'Saved.');

  expect(displayNotification).toHaveBeenCalledWith(
    'success',
    'Saved.',
    expect.objectContaining({icon: 'circle-check'})
  );
  vi.unstubAllGlobals();
});
