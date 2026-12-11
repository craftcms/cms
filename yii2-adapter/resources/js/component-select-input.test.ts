import $ from 'jquery';
import {buildGarnishCompat} from '@craftcms/garnish/compat';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';

const legacyWindow = window as any;
const find = ($.fn as any).find as (this: any, selector: string) => any;

/** A stand-in for the add button's `Garnish.DisclosureMenu`. */
class FakeMenu {
  $container: any;
  $alignmentElement: any = null;
  #listeners: Record<string, Array<() => void>> = {};

  constructor($container: any) {
    this.$container = $container;
  }

  on(event: string, handler: () => void): void {
    (this.#listeners[event] ??= []).push(handler);
  }

  off(event: string, handler: () => void): void {
    this.#listeners[event] = (this.#listeners[event] ?? []).filter(
      (listener) => listener !== handler
    );
  }

  show(): void {}

  hide(): void {
    this.#listeners.hide?.forEach((handler) => handler());
  }
}

function chipHtml(id: number): string {
  return `<div class="chip" data-type="group" data-id="${id}"><span class="label">Group ${id}</span></div>`;
}

beforeEach(async () => {
  legacyWindow.jQuery = legacyWindow.$ = $;
  legacyWindow.Garnish = buildGarnishCompat();
  legacyWindow.Craft = {
    t: (_category: string, message: string) => message,
    ui: {icon: async () => ''},
    hasMousePointerEvents: () => false,
    appendHeadHtml: async () => {},
    appendBodyHtml: async () => {},
    initUiElements: () => {},
    sendActionRequest: vi.fn(
      async (_method: string, _action: string, {data}: any) => {
        const {type, id} = data.components[0];
        return {
          data: {components: {[type]: {[id]: [chipHtml(id)]}}},
        };
      }
    ),
  };

  // happy-dom’s querySelectorAll() returns nothing for jQuery’s `:first`
  // instead of rejecting it, so jQuery never falls back to its own engine
  ($.fn as any).find = function (this: any, selector: unknown) {
    return typeof selector === 'string' && selector.endsWith(':first')
      ? find.call(this, selector.slice(0, -':first'.length)).first()
      : find.call(this, selector as string);
  };

  ($.fn as any).disclosureMenu = function (this: any) {
    if (!this.data('disclosureMenu')) {
      this.data('disclosureMenu', new FakeMenu($('#menu')));
    }
    return this;
  };

  vi.resetModules();
  await import('../../../packages/craftcms-legacy/cpcompat/src/component-select-input.js');
});

afterEach(() => {
  document.body.innerHTML = '';
  delete ($.fn as any).disclosureMenu;
  ($.fn as any).find = find;
  delete legacyWindow.Craft;
  delete legacyWindow.Garnish;
  delete legacyWindow.jQuery;
  delete legacyWindow.$;
});

function createInput(chipIds: number[], optionIds: number[]) {
  document.body.innerHTML = `
    <div id="groups" class="componentselect">
      <ul>${chipIds.map((id) => `<li>${chipHtml(id)}</li>`).join('')}</ul>
      <button type="button" class="add-btn">Choose</button>
    </div>
    <div id="menu"><ul>${optionIds
      .map(
        (id) =>
          `<li><button type="button" data-type="group" data-id="${id}">Group ${id}</button></li>`
      )
      .join('')}</ul></div>`;

  const input = new legacyWindow.Craft.ComponentSelectInput({
    id: 'groups',
    name: 'groups',
    selectable: true,
    sortable: false,
    addItemsToActionMenus: false,
  });
  const menu = input.$addBtn.data('disclosureMenu') as FakeMenu;

  /** Activates a chip's Replace action, then the given option. */
  const replace = async (chipId: number, optionId: number) => {
    const $chip = input.getComponents().filter(`[data-id="${chipId}"]`);
    const action = input
      .defineComponentActions($chip)
      .find((action: any) => action.label === 'Replace');
    action.callback();
    const $option = input.getOption(optionId);
    // An option's `activate` handler runs before the menu hides
    $option.trigger('activate');
    menu.hide();
    await vi.waitFor(() => {
      expect(input.getSelectedComponentIds()).toContain(optionId);
    });
  };

  const ids = () =>
    input
      .getComponents()
      .toArray()
      .map((chip: HTMLElement) => Number(chip.dataset.id));

  return {input, menu, replace, ids};
}

// https://github.com/craftcms/cms/issues/21116
it('replaces a chip in place when the input has no limit', async () => {
  const {replace, ids} = createInput([1, 2, 3], [4]);

  await replace(2, 4);

  expect(ids()).toEqual([1, 4, 3]);
});

it('adds options after the others once a replace is abandoned', async () => {
  const {input, menu, ids} = createInput([1, 2], [3]);
  const $chip = input.getComponents().filter('[data-id="1"]');
  input
    .defineComponentActions($chip)
    .find((action: any) => action.label === 'Replace')
    .callback();
  // The menu closes without a pick
  menu.hide();

  input.getOption(3).trigger('activate');
  await vi.waitFor(() => {
    expect(ids()).toEqual([1, 2, 3]);
  });
});
