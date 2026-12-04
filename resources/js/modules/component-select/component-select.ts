import {
  Base,
  Select,
  closestRegistered,
  prefersReducedMotion,
  type GarnishBaseSettings,
} from '@craftcms/garnish';
import {initLegacyUi} from '@/common/craft/legacy-ui';
import type {CraftActionMenu, ReorderDirection} from '@craftcms/ui';
import {openSlideout, type SlideoutSaveResult} from '@/common/slideouts';
import {componentSelectData} from './support';
import {getActionUrl} from '@/common/craft/url';
import {t} from '@craftcms/ui/utilities/translate';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {appendBodyHtml, appendHeadHtml} from '@craftcms/ui/utilities/dom';
import {addActionsToChip} from '@/common/craft/chip-actions';
import {SortableList} from '@/common/utils/sortable-list';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {resolveElement} from '@/common/utils/dom';
import {jq} from '@/common/utils/jquery';
import {onLongPress} from '@vueuse/core';

// `Craft` and `$` (jQuery) remain page globals. The Choose menu and the
// *chip* action menus are both modern, self-booting `craft-action-menu`s
// now, but chips are still wired with jQuery events, and `addActionsToChip()`
// keeps a jQuery `disclosureMenu()` fallback for old/plugin-rendered chip
// markup.
declare const Craft: any;

/** Removal fade duration, ms (legacy `Craft.ComponentSelectInput.REMOVE_FX_DURATION`). */
const REMOVE_FX_DURATION = 200;

/**
 * Chips that already have their one-time wiring (hidden option, reorder
 * button, action-menu items). Keyed on the chip element itself, so it survives
 * moves within a list and a disconnect/reconnect of the select (the wiring
 * lives on the chip's DOM and stays valid). Module-scoped — not per-instance —
 * so a chip `li` adopted by a *different* select (see
 * {@link ComponentSelect.adoptChip}) keeps its wiring instead of being wired
 * twice; the chip's actions resolve their owning select at event time.
 */
const wiredChips = new WeakSet<HTMLElement>();

/**
 * Detail for the bubbling `define-chip-actions` `CustomEvent` dispatched while
 * a chip gets its one-time wiring. Listeners — `<craft-entry-type-manager>`
 * adds its "Move to previous/next group" items this way — may push
 * `addActionsToChip()` action descriptors into `actions`; contributed
 * actions land before the built-in Replace/Remove items.
 */
export interface DefineChipActionsEventDetail {
  /** The chip being wired. */
  chip: HTMLElement;
  /** `addActionsToChip()` action descriptors to add to the chip's menu. */
  actions: any[];
}

/**
 * Detail for the bubbling, cancelable `replace-component` `CustomEvent`
 * dispatched from a chip when its Replace action is activated. The owning
 * select's container listener provides the default behavior (opening the
 * Choose menu); consumers may take over the replace flow instead by calling
 * `preventDefault()` — from a listener between the chip and the select's
 * container, or from a capture-phase listener anywhere above it.
 */
export interface ReplaceComponentEventDetail {
  /** The chip whose Replace action was activated. */
  chip: HTMLElement;
}

/**
 * Attribute-driven configuration, replacing the legacy `{% js %}` settings boot.
 * Defaults match `Craft.ComponentSelectInput.defaults`, except
 * `addItemsToActionMenus` (folded into always-on for now). Fully resolved
 * (attributes + defaults) by `<craft-component-select>` before the controller
 * is constructed — see `component-select.ce.ts`'s `#parseSettings`.
 */
export interface ComponentSelectSettings extends GarnishBaseSettings {
  /** Base input name used when rendering newly-added chips' hidden inputs. */
  name: string | null;
  /** Max number of selected components; `null` → unlimited. */
  limit: number | null;
  /** Whether the chips can be reordered. Forced off when `limit` is 1. */
  sortable: boolean;
  /**
   * Whether chips can be selected (click / shift-click / ⌘-click), which enables
   * Backspace/Delete removal of the selection and dragging a multi-selection as
   * a group. Matches the legacy `Craft.ComponentSelectInput` default of `true`;
   * multi-selection itself follows {@link sortable} (legacy `multi: sortable`).
   */
  selectable: boolean;
  /** Whether newly-rendered chips should show component handles. */
  showHandles: boolean;
  /** Whether newly-rendered chips should show component descriptions. */
  showDescription: boolean;
  /** Whether newly-rendered chips should include an action menu. */
  showActionMenus: boolean;
  /** Whether chip labels should hyperlink to the component's edit page. */
  hyperlinks: boolean;
  /** CP screen action for the Create button's slideout, if there is one. */
  createAction: string | null;
  /**
   * Whether selected components stay listed in the Choose menu as checked
   * checkbox items (activating one removes its chip), instead of being hidden.
   */
  checkboxOptions: boolean;
  /** Whether the select is read-only (no behavior is wired at all). */
  disabled: boolean;
  /**
   * Lazy accessor for the per-instance {@link ComponentSelectSettings} input
   * hook: the ELEMENT owns the mutable `getInputValue` property (consumers —
   * `<craft-entry-type-manager>`'s `Group` — set it directly on
   * `<craft-component-select>`, possibly before this controller has booted),
   * so the controller can't just close over a snapshot. `component-select.ce.ts`
   * passes `() => this.#getInputValue`, and every read below goes through
   * `this.settings.getInputValue?.()?.(id)` to always see the current value.
   */
  getInputValue?: () => ((id: string | number) => string | null) | null;
}

/**
 * Component select controller — a `@craftcms/garnish` `Base` port of the
 * legacy jQuery `Craft.ComponentSelectInput`, orchestrating the server-rendered
 * markup from the `ComponentSelect` PHP component — a `ul.components` of
 * `li > craft-chip` (each chip carries `data-type`/`data-id` and a hidden
 * input with its value), a Choose `craft-action-menu` (its `[command="--choose-item"]` invoker
 * + `craft-action-item[data-id]` options), and an optional Create button
 * (`[command="--create-item"]`). Setup lives in {@link init}, invoked from the constructor
 * only for the leaf class (`new.target` guard), the same construction
 * contract as the other garnish ports.
 *
 * This is one half of `<craft-component-select>`'s split: the element
 * (`component-select.ce.ts`) is a `ControllerElement` facade — the public API
 * consumers see (`selectedIds`, {@link addComponent}, {@link removeComponent},
 * the seams `<craft-entry-type-manager>` drives: {@link showOption} /
 * {@link hideOption}, {@link adoptChip}, {@link moveComponent},
 * {@link openChooseMenu}, the `getInputValue` hook) — while this class does
 * the work. Nothing renders into a shadow root, so the server markup stays
 * the source of truth and works without JS.
 *
 * @fires change - Garnish `trigger('change')` whenever membership or order
 *   changes (add, remove, drag-sort, or a reorder-menu move); the
 *   `ControllerElement` bridge re-emits it as a bubbling DOM `CustomEvent` on
 *   `<craft-component-select>`. Suppressed during boot.
 */
export class ComponentSelect extends Base<ComponentSelectSettings> {
  container: HTMLElement;
  override settings: ComponentSelectSettings;

  #list: HTMLUListElement | null = null;
  #addBtn: HTMLElement | null = null;
  #createBtn: HTMLElement | null = null;

  /** The Choose `craft-action-menu` (the `--add-item` is its slotted invoker). */
  #menu: CraftActionMenu | null = null;

  #sortable: SortableList | null = null;
  #select: Select | null = null;
  #listObserver: MutationObserver | null = null;

  /**
   * When set, an outer coordinator owns chip drag-sorting (the grouped entry
   * type manager runs one sorter across every group), so this select never
   * builds its own — see {@link releaseSort}.
   */
  #sortManagedExternally = false;

  /**
   * The chip whose Replace action opened the Choose menu, which the option
   * picked next takes the place of. Cleared when the menu closes.
   */
  #replacing: HTMLElement | null = null;

  /** jQuery-wrapped Create button the activate handler is bound to. */

  #initialized = false;

  constructor(container: HTMLElement, settings: ComponentSelectSettings) {
    super();
    this.container = container;
    this.settings = settings;
    if (new.target === ComponentSelect) {
      this.init(container, settings);
    }
  }

  /**
   * Resolve the server-rendered children and wire behavior. The
   * `ControllerElement` base already retried until `:scope > ul` resolved
   * before constructing this controller, so — unlike the pre-split element —
   * there's no boot retry loop here.
   */
  init(container: HTMLElement, settings: ComponentSelectSettings): void {
    this.container = container;
    this.settings = settings;

    const list = this.container.querySelector<HTMLUListElement>(':scope > ul');
    if (!list) {
      return;
    }

    this.#list = list;
    this.#addBtn = this.container.querySelector<HTMLElement>(
      '[command="--choose-item"]'
    );
    this.#createBtn = this.container.querySelector<HTMLElement>(
      '[command="--create-item"]'
    );
    // The Choose menu hosts the add button as its slotted invoker. (Chips
    // never contain a light-DOM craft-action-menu, so resolving through the
    // invoker just guards against future markup around it.)
    this.#menu = this.#addBtn?.closest('craft-action-menu') ?? null;

    // Object back-reference for event-time resolution (the chip actions'
    // `owner()` lookups) and external consumers.
    componentSelectData.set(this.container, this);

    // Disabled selects render static markup; the legacy Twig never booted JS
    // for them either.
    if (this.settings.disabled) {
      this.#initialized = true;
      return;
    }

    this.#initSelect();
    this.#initDragSort();

    for (const chip of this.#chips()) {
      this.#initChip(chip);
      // Selection membership is (re-)added here rather than in #initChip so a
      // disconnect/reconnect — which builds a fresh sorter + Select but keeps
      // the chips' one-time wiring — still repopulates it.
      if (this.settings.selectable) {
        this.#select?.addItems(chip);
      }
    }

    // After the chips have their reorder buttons, which are the handles.
    this.#sortable?.refresh();
    this.#observeList();
    this.#updateButtons();
    this.#updateReorderPositions();

    // One delegated listener covers current options and any added later by the
    // create flow. Shadow retargeting makes `ev.target` the option host, and
    // the item's native <button> fires click on Enter/Space, so this is the
    // whole activation story.
    this.#menu?.addEventListener('click', this.#handleMenuClick);

    // Default handler for the chips' `replace-component` events — bound on
    // the container so a chip's event finds its owning select by bubbling,
    // with no instance lookup.
    this.container.addEventListener(
      'replace-component',
      this.#handleReplaceComponent
    );

    if (this.#createBtn && this.settings.createAction) {
      // A craft-button clicks on Enter and Space too
      this.#createBtn.addEventListener('click', this.#handleCreateActivate);
    }

    this.#initialized = true;
  }

  /**
   * Detach listeners, dispose the sorter/observer, and release the back-
   * reference so the controller can be re-booted (mirrors the pre-split
   * element's `disconnectedCallback`).
   */
  override destroy(): void {
    this.#listObserver?.disconnect();
    this.#listObserver = null;

    this.#sortable?.destroy();
    this.#sortable = null;

    this.#select?.destroy();
    this.#select = null;

    this.#menu?.removeEventListener('click', this.#handleMenuClick);
    this.#menu = null;

    this.container.removeEventListener(
      'replace-component',
      this.#handleReplaceComponent
    );

    this.#createBtn?.removeEventListener('click', this.#handleCreateActivate);

    this.#initialized = false;
    componentSelectData.delete(this.container);

    super.destroy();
  }

  // --- Public API -------------------------------------------------------------

  /** Whether boot has completed (markup resolved and behavior wired). */
  get initialized(): boolean {
    return this.#initialized;
  }

  /**
   * The ids of the currently selected components, in DOM order (legacy
   * `getSelectedComponentIds`). Numeric ids come back as numbers, matching the
   * legacy jQuery `.data('id')` coercion.
   */
  get selectedIds(): Array<string | number> {
    return this.chips.map((chip) => {
      const id = chip.dataset.id ?? '';
      const numeric = Number(id);
      return id !== '' && !Number.isNaN(numeric) ? numeric : id;
    });
  }

  /**
   * The selected component chips, in DOM order (legacy `getComponents`). Chips
   * mid removal-fade (`li[data-removing]`) are excluded. Public so wrapping
   * elements — `<craft-entry-type-manager>` — can enumerate chips without
   * re-querying the select's internal DOM structure.
   */
  get chips(): HTMLElement[] {
    return this.#chips();
  }

  /**
   * Show/hide the Choose-menu option for a component id (legacy
   * `showOption`/`hideOption`, minus the cross-select propagation — that is
   * `<craft-entry-type-manager>`'s job now). Refreshes the add/create button
   * visibility, which depends on the remaining visible options.
   */
  showOption(id: string | number): void {
    this.#showOption(id);
    this.#updateButtons();
  }

  hideOption(id: string | number): void {
    this.#hideOption(id);
    this.#updateButtons();
  }

  /** Open the Choose menu (the chip Replace action's path). */
  openChooseMenu(): void {
    const menu = this.#menu;

    if (!menu) {
      return;
    }

    // At the limit, #updateButtons() has hidden the menu (and possibly its
    // footer wrapper), leaving the popover nothing visible to anchor to — the
    // replace flow still needs it, so reveal it for the duration of the
    // choose and let #updateButtons() recompute the hidden state once the
    // menu closes. (The legacy jQuery menu re-anchored itself to the chip
    // instead; the action menu anchors to its invoker.)
    if (menu.classList.contains('hidden')) {
      menu.classList.remove('hidden');
      menu
        .closest('[data-id="component-select-footer"]')
        ?.classList.remove('hidden');

      const restoreOnClose = (): void => {
        if (!menu.open) {
          menu.removeEventListener('craft-hide', restoreOnClose);
          this.#updateButtons();
        }
      };
      menu.addEventListener('craft-hide', restoreOnClose);
    }

    // A replace that's abandoned — the menu closed without a pick — mustn't
    // carry over to the next time the menu opens. The menu closes itself on an
    // item's click before that click reaches #handleMenuClick, so forget it a
    // task later, once the pick has been read.
    const forgetReplacing = (): void => {
      if (!menu.open) {
        menu.removeEventListener('craft-hide', forgetReplacing);
        setTimeout(() => {
          this.#replacing = null;
        });
      }
    };
    menu.addEventListener('craft-hide', forgetReplacing);

    menu.open = true;
  }

  /**
   * Adopt a chip `li` that was rendered — and wired — by ANOTHER
   * `craft-component-select` (the `<craft-entry-type-manager>` "Move to
   * previous/next group" path), appending it to this select's list. Both
   * selects' list observers transfer sorter membership; the chip's one-time
   * wiring travels with it (see the module-scoped `wiredChips`), and its
   * actions resolve their owning select at event time, so nothing is re-wired.
   * The caller owns updating the chip's hidden-input value and any
   * cross-select option visibility.
   */
  adoptChip(li: HTMLElement): void {
    this.#list?.append(li);
  }

  /**
   * Hand chip drag-sorting to an outer coordinator (the
   * `<craft-entry-type-manager>` runs one `DragSort` across all groups so a
   * chip can be dragged *between* them — one sorter can't drop into a sibling
   * select's list). Destroys this select's own sorter and stops it from
   * being recreated; the legacy `GroupedEntryTypeSelectInput.initComponentSort`
   * no-op'd for the same reason. The chips' `<craft-reorder-button>`s stay —
   * they are the outer sorter's drag handles and still drive the touch move
   * menu — and the caller owns registering the chip `li`s with its sorter.
   * Idempotent, so the manager can call it again after any re-boot.
   */
  releaseSort(): void {
    this.#sortManagedExternally = true;
    this.#sortable?.destroy();
    this.#sortable = null;

    // Move needs this select's sorter.
    for (const btn of this.#list?.querySelectorAll<CraftReorderButton>(
      'craft-reorder-button'
    ) ?? []) {
      btn.moveMode = false;
    }
  }

  /**
   * Render + append a chip for the given component via the
   * `app/render-components` action (legacy `addComponent`). When the select is
   * at its `limit`, the last chip is replaced. Pass `replace` — a chip — to
   * put the new one in its place instead. The response's head/body HTML is
   * appended so any chip-level JS boots. Pass `addToMenu: true` (the create
   * flow) to also add a — hidden — Choose-menu option for the component; see
   * {@link #addMenuOption}.
   */
  async addComponent(
    type: string,
    id: string | number,
    addToMenu = false,
    replace: HTMLElement | null = null
  ): Promise<void> {
    const {data} = await actionClient.post('app/render-components', {
      components: [
        {
          type,
          id,
          instances: [this.#renderSettings(id)],
        },
      ],
    });

    const replacedLi = replace?.closest<HTMLElement>('li') ?? null;

    // At the limit, adding replaces the last chip (legacy behavior, sans fade)
    // — unless it's taking a particular chip's place, which frees one up.
    if (!replacedLi && !this.#canAddMore()) {
      const chips = this.#chips();
      const last = chips[chips.length - 1];
      if (last) {
        this.removeComponent(last, false);
      }
    }

    const li = document.createElement('li');
    li.innerHTML = data.components[type][id][0];

    // The list observer wires the chip + sorter either way.
    if (replacedLi?.isConnected) {
      replacedLi.before(li);
      this.removeComponent(replacedLi, false);
    } else {
      this.#list?.append(li);
    }

    if (addToMenu) {
      this.#addMenuOption(type, id, li.querySelector('craft-chip'));
    }

    await appendHeadHtml(data.headHtml);
    await appendBodyHtml(data.bodyHtml);

    if (this.settings.showDescription) {
      // Descriptions render an info icon that needs a UI-elements boot.
      initLegacyUi(li);
    }

    this.#onChange();
  }

  /**
   * Remove a chip — `el` may be the `craft-chip`, its `li`, or anything inside
   * either (legacy `removeComponent` + `removeComponents`). Hidden inputs are
   * disabled first so the value can't post if the form submits mid-removal,
   * the chip's Choose-menu option is restored, and focus moves to the next
   * chip or the add button.
   *
   * All state changes (inputs, option, `change`) land immediately, matching
   * the legacy order; only the DOM node lingers through the fade. The fading
   * `li` is flagged `data-removing` so counts, `selectedIds`, and reorder
   * positions already exclude it, and it leaves the sorter right away.
   */
  removeComponent(el: HTMLElement, animate = true): void {
    const chip =
      el.closest<HTMLElement>('craft-chip') ??
      el.querySelector<HTMLElement>('craft-chip');
    const li = chip?.closest('li') ?? null;
    if (!chip || !li) {
      return;
    }

    // Form-submit safety: neutralize the inputs before the node goes away.
    for (const input of Array.from(chip.querySelectorAll('input'))) {
      input.disabled = true;
      input.removeAttribute('name');
    }

    this.#markOptionDeselected(chip.dataset.id);
    wiredChips.delete(chip);
    this.#select?.removeItems(chip);

    li.dataset.removing = '';
    this.#sortable?.refresh();

    // The next still-selected chip, for the focus handoff.
    let nextLi =
      li.nextElementSibling instanceof HTMLElement
        ? li.nextElementSibling
        : null;
    while (nextLi && nextLi.dataset.removing !== undefined) {
      nextLi =
        nextLi.nextElementSibling instanceof HTMLElement
          ? nextLi.nextElementSibling
          : null;
    }

    const finish = (): void => {
      li.remove(); // the list observer re-confirms the sorter removal
    };

    if (animate) {
      this.#animateAway(li, finish);
    } else {
      finish();
    }

    this.#focusAfterRemoval(nextLi);
    this.#onChange();
  }

  /**
   * Move a chip's `li` one slot toward the start (`'up'` — Move forward on
   * horizontal lists) or the end (`'down'`) — the reorder button's menu path.
   * Public so the reorder handler can call it on the chip's *current* owner
   * after an {@link adoptChip} move.
   */
  moveComponent(li: HTMLElement, direction: ReorderDirection): void {
    const sibling =
      direction === 'up' ? li.previousElementSibling : li.nextElementSibling;
    if (!sibling) {
      return;
    }

    if (direction === 'up') {
      sibling.before(li);
    } else {
      sibling.after(li);
    }

    this.#onChange();
  }

  // --- Boot ---------------------------------------------------------------------

  /** Delegated Choose-menu option activation. */
  #handleMenuClick = (ev: Event): void => {
    const option =
      ev.target instanceof Element
        ? ev.target.closest<HTMLElement>('craft-action-item[data-id]')
        : null;
    if (!option || option.hasAttribute('hidden')) {
      return;
    }

    // Read here, since the menu forgets it once it has closed.
    const replacing = this.#replacing;

    // Checkbox options toggle in place, leaving the menu open so several can
    // be picked in one go.
    if (this.settings.checkboxOptions && !replacing) {
      if (option.hasAttribute('checked')) {
        // No chip yet means its add is still in flight; ignore the click.
        const chip = this.#chips().find(
          (chip) => chip.dataset.id === option.dataset.id
        );
        if (chip) {
          this.removeComponent(chip, false);
        }
        return;
      }

      // Check it right away so a quick second click can't add it twice.
      option.toggleAttribute('checked', true);
      this.addComponent(
        option.dataset.type ?? '',
        option.dataset.id ?? ''
      ).catch((e: unknown) => {
        option.removeAttribute('checked');
        throw e;
      });
      return;
    }

    // craft-action-menu only auto-closes for default-slot items; these live in
    // the content container, so close explicitly.
    if (this.#menu) {
      this.#menu.open = false;
    }

    void this.addComponent(
      option.dataset.type ?? '',
      option.dataset.id ?? '',
      false,
      replacing
    );
  };

  /**
   * Create button activation: open a CP screen slideout for `create-action`
   * (a URL, or a controller action path), add the newly-created component on
   * save (plus a Choose-menu option for it), and hand focus back to the Create
   * button when the slideout closes (legacy `ComponentSelectInput.init`).
   */
  #handleCreateActivate = (): void => {
    const action = this.settings.createAction ?? '';
    const url = /^((https?:)?\/\/|\/)/.test(action)
      ? action
      : getActionUrl(action);

    void openSlideout(url, {
      opener: this.#createBtn,
      onSaved: ({data, draft}: SlideoutSaveResult) => {
        const {modelClass, modelId} = data ?? {};
        if (
          draft ||
          typeof modelClass !== 'string' ||
          (typeof modelId !== 'string' && typeof modelId !== 'number')
        ) {
          return;
        }
        void this.addComponent(modelClass, modelId, true);
      },
    });
  };

  /**
   * Default behavior for a chip's `replace-component` event: open the Choose
   * menu, so the option picked next takes the chip's place. Skipped when a
   * consumer already took the flow over via `preventDefault()` — see
   * {@link ReplaceComponentEventDetail}.
   */
  #handleReplaceComponent = (ev: Event): void => {
    if (ev.defaultPrevented) {
      return;
    }

    ev.preventDefault();
    this.openChooseMenu();
    // After opening, which clears it whenever the menu closes.
    this.#replacing =
      (ev as CustomEvent<ReplaceComponentEventDetail>).detail?.chip ?? null;
  };

  // --- Chips ----------------------------------------------------------------------

  /**
   * The selected component chips, in DOM order (legacy `getComponents`).
   * Chips mid removal-fade (`li[data-removing]`) are already excluded.
   */
  #chips(): HTMLElement[] {
    if (!this.#list) {
      return [];
    }
    return Array.from(
      this.#list.querySelectorAll<HTMLElement>(
        ':scope > li:not([data-removing]) > craft-chip'
      )
    );
  }

  /**
   * One-time wiring for a chip: hide (or check) its Choose-menu option, give its `li` a
   * reorder button, and add its action-menu items. WeakSet-guarded so a `li`
   * moved within the list (which re-fires the observer as remove+add) isn't
   * wired twice.
   */
  #initChip(chip: HTMLElement): void {
    if (wiredChips.has(chip)) {
      return;
    }
    wiredChips.add(chip);

    this.#markOptionSelected(chip.dataset.id);

    const li = chip.closest('li');
    if (li && this.settings.sortable) {
      this.#initReorderButton(li);
    }

    this.#addChipActions(chip);
    this.#initChipEditShortcut(chip);

    if (this.settings.selectable) {
      this.#initChipRemovalShortcut(chip);
    }
  }

  /**
   * Backspace/Delete while a chip (or a focusable inside it) is focused removes
   * the whole current selection (legacy `addComponents` keydown handler). Like
   * the other chip handlers this lives on the chip and needs no teardown — it
   * goes away with the chip — and resolves the chip's owning select at event
   * time, since a chip can be adopted by a different select.
   */
  #initChipRemovalShortcut(chip: HTMLElement): void {
    chip.addEventListener('keydown', (ev) => {
      if (ev.key === 'Backspace' || ev.key === 'Delete') {
        ev.stopPropagation();
        ev.preventDefault();
        // oxfmt-ignore
        (closestRegistered(chip, componentSelectData) ?? this).#removeSelected();
      }
    });
  }

  /** Remove every currently-selected chip (the Backspace/Delete path). */
  #removeSelected(): void {
    // Snapshot: removeComponent mutates the selection as each chip leaves.
    const selected = this.#select?.getSelectedItems() ?? [];
    for (const chip of selected) {
      this.removeComponent(chip);
    }
  }

  /**
   * Add the chip's action-menu items through the `addActionsToChip()` seam
   * (it finds — or creates — the self-booting `craft-action-menu` inside the
   * `craft-chip`'s `[slot="suffix"]`, building `craft-action-item`s from these
   * descriptors). A bubbling `define-chip-actions` event — dispatched natively
   * on {@link container} (NOT via garnish `trigger`, since its `detail.actions`
   * array is synchronously mutated by ancestor listeners) — lets a wrapping
   * element contribute extra actions ahead of the built-in Replace/Remove —
   * see {@link DefineChipActionsEventDetail}. The legacy Move
   * forward/backward actions are intentionally not ported — the
   * `<craft-reorder-button>` owns reordering now.
   *
   * Like the legacy handlers, these avoid a hard `this`: a chip CAN end up
   * assigned to a different component select (see {@link adoptChip}), so each
   * handler resolves the chip's owning select — via the `support.ts` registry —
   * at event time.
   */
  #addChipActions(chip: HTMLElement): void {
    const owner = (): ComponentSelect =>
      closestRegistered(chip, componentSelectData) ?? this;

    const actions: any[] = [];

    this.container.dispatchEvent(
      new CustomEvent<DefineChipActionsEventDetail>('define-chip-actions', {
        bubbles: true,
        detail: {chip, actions},
      })
    );

    if (this.#menu) {
      actions.push({
        icon: 'arrows-rotate',
        label: t('Replace'),
        callback: () => {
          // Announce rather than act: the owning select's container listener
          // opens the Choose menu as the default (picking an option puts the
          // replacement in this chip's place), and wrappers can
          // take the flow over via `preventDefault()` — see
          // {@link ReplaceComponentEventDetail}. Dispatched from the chip so
          // bubbling finds whichever select currently owns it, with no
          // instance lookup.
          chip.dispatchEvent(
            new CustomEvent<ReplaceComponentEventDetail>('replace-component', {
              bubbles: true,
              cancelable: true,
              detail: {chip},
            })
          );
        },
      });
    }

    actions.push({
      icon: 'remove',
      label: t('Remove'),
      onActivate: () => owner().removeComponent(chip),
      destructive: true,
    });

    addActionsToChip(chip, actions);
  }

  /**
   * Double-clicking a chip, or long-pressing it on a touch screen, triggers
   * its action menu's `[data-edit-action]` item. The listeners live on the
   * chip itself, so they go away with it.
   */
  #initChipEditShortcut(chip: HTMLElement): void {
    const edit = () => {
      const menu = this.#chipDisclosureMenu(chip);
      const container = resolveElement(menu?.$container);
      container?.querySelector<HTMLElement>('[data-edit-action]')?.click();
    };

    chip.addEventListener('dblclick', edit);
    onLongPress(
      chip,
      (ev) => {
        // A long press on a button is a drag
        if (
          ev.pointerType === 'touch' &&
          (ev.target as Element | null)?.nodeName !== 'BUTTON'
        ) {
          edit();
        }
      },
      {delay: 750}
    );
  }

  /**
   * The chip's own action menu (legacy `getDisclosureMenu`), in whichever
   * shape it's in — mirroring `addActionsToChip()`'s own resolution:
   *
   * - Modern self-booting `craft-action-menu` (what
   *   `ElementHtml::componentActionMenu()` renders now): returns
   *   `{$container}` pointing at its `[slot="content"]` node — a plain
   *   object, not a real `Garnish.DisclosureMenu`, since there isn't one.
   * - Legacy shape (old markup, or a `[data-disclosure-trigger]` a plugin
   *   still renders into the suffix slot, or the old `.chip-actions
   *   .action-btn`): booted on demand through the jQuery
   *   `disclosureMenu()` plugin, returning the real instance.
   */
  #chipDisclosureMenu(chip: HTMLElement): any {
    const actionMenu = chip.querySelector<HTMLElement>(
      '[slot="suffix"] craft-action-menu'
    );
    if (actionMenu) {
      const container =
        actionMenu.querySelector<HTMLElement>('[slot="content"]') ?? actionMenu;
      return {$container: container};
    }

    const trigger = chip.querySelector(
      '[slot="suffix"] [data-disclosure-trigger], .chip-actions .action-btn'
    );

    // The legacy menu plugin comes with the Yii2 adapter
    const $ = jq();
    if (!trigger || !$ || !('disclosureMenu' in $.fn)) {
      return null;
    }

    // oxlint-disable-next-line typescript/no-explicit-any
    return ($(trigger) as any).disclosureMenu().data('disclosureMenu');
  }

  /**
   * Settings each rendered chip instance is requested with (legacy
   * `renderSettings`). Includes an `inputValue` when the
   * {@link ComponentSelectSettings.getInputValue} hook supplies one (legacy
   * `EntryTypeSelectInput.renderSettings`) — read lazily through
   * `this.settings.getInputValue?.()` so a hook set on the element after boot
   * is still honored.
   */
  #renderSettings(id: string | number) {
    return {
      showActionMenu: this.settings.showActionMenus,
      showHandle: this.settings.showHandles,
      showDescription: this.settings.showDescription,
      inputName: this.settings.name,
      hyperlink: this.settings.hyperlinks,
      inputValue: this.settings.getInputValue?.()?.(id),
    };
  }

  // --- Sorting ---------------------------------------------------------------------

  /**
   * Chip selection (legacy `initComponentSelect`): a `@craftcms/garnish`
   * `Select` over the chips, enabling click / shift-click / ⌘-click selection.
   * `multi` follows `sortable` (legacy `multi: this.settings.sortable`); the
   * filter keeps clicks on a chip's own links/buttons (its label link, action
   * menu, reorder button) from selecting it. `makeFocusable` is off — selection
   * exists for Backspace/Delete removal and group drag, not keyboard roving.
   *
   * A window `mousedown` outside the container clears the selection, mirroring
   * the legacy deselect-on-outside-click. Bound via garnish `addListener`, so
   * `Base.destroy` (via {@link destroy}'s `super.destroy()`) tears it down.
   */
  #initSelect(): void {
    if (!this.settings.selectable) {
      return;
    }

    this.#select = new Select({
      multi: this.settings.sortable,
      filter: (target: EventTarget | null) =>
        !(target instanceof Element
          ? target.closest('a[href],button,[role=button]')
          : null),
      makeFocusable: false,
    });

    this.addListener(window, 'mousedown', (ev: any) => {
      const target = ev.target instanceof Node ? ev.target : null;
      if (target !== this.container && !this.container.contains(target)) {
        this.#select?.deselectAll();
      }
    });
  }

  /**
   * Drag-to-sort on the chips list, with pragmatic drag-and-drop and the same
   * shadow placeholder as the Vue chip lists. The `<craft-reorder-button>` is
   * the handle, and the list observer keeps the sorter's items current.
   * `inline-chips` lists sort as a row. When `selectable`, dragging a chip
   * that's part of the selection drags the whole selection.
   */
  #initDragSort(): void {
    if (
      this.#sortable ||
      this.#sortManagedExternally ||
      !this.settings.sortable ||
      !this.#list
    ) {
      return;
    }

    this.#sortable = new SortableList({
      list: this.#list,
      getItems: () => this.#chipItems(),
      handle: 'craft-reorder-button',
      orientation: this.#list.classList.contains('inline-chips')
        ? 'horizontal'
        : 'vertical',
      getDraggees: this.settings.selectable
        ? (li) => this.#draggees(li)
        : undefined,
      getLabel: (li) =>
        li.querySelector<HTMLElement>(':scope > craft-chip')?.dataset.label ??
        li.innerText.trim(),
      onSort: () => this.#onChange(),
    });
  }

  /** The chips' `li`s, in order. */
  #chipItems(): HTMLElement[] {
    return this.#chips()
      .map((chip) => chip.closest<HTMLElement>('li'))
      .filter((li): li is HTMLElement => li !== null);
  }

  /**
   * The `li`s a drag of `li` should move: the whole selection, in list order,
   * when its chip is selected, otherwise just `li`.
   */
  #draggees(li: HTMLElement): HTMLElement[] {
    const chip = li.querySelector<HTMLElement>(':scope > craft-chip');
    if (!chip || !this.#select?.isSelected(chip)) {
      return [li];
    }

    return this.#chipItems().filter((item) => {
      const itemChip = item.querySelector<HTMLElement>(':scope > craft-chip');
      return !!itemChip && this.#select!.isSelected(itemChip);
    });
  }

  /**
   * Append the `<craft-reorder-button>` to the chip's suffix slot, beside the
   * action menu — it is both the drag handle and the move-action menu,
   * replacing the legacy `.move` handle button and the chip menu's Move
   * forward/backward actions. `inline-chips` lists get the button's
   * `horizontal` orientation (Move forward/backward labels with RTL-aware
   * arrows).
   */
  #initReorderButton(li: HTMLElement): void {
    const chip = li.querySelector('craft-chip');
    if (!chip || li.querySelector('craft-reorder-button')) {
      return;
    }

    // The server always renders the suffix container (it holds the action
    // menu), but be defensive for chips built elsewhere.
    let suffix = chip.querySelector(':scope > [slot="suffix"]');
    if (!suffix) {
      suffix = document.createElement('div');
      suffix.setAttribute('slot', 'suffix');
      chip.append(suffix);
    }

    const btn = document.createElement('craft-reorder-button');
    if (this.#list?.classList.contains('inline-chips')) {
      btn.setAttribute('orientation', 'horizontal');
    }
    // Move needs this select's sorter; an outer one (see releaseSort) has
    // its own way to move chips.
    (btn as CraftReorderButton).moveMode = !this.#sortManagedExternally;
    btn.addEventListener('craft-reorder-start', () => {
      // The owning select at event time, as below.
      const owner = closestRegistered(li, componentSelectData) ?? this;
      owner.#sortable?.startKeyboardMove(li, btn as CraftReorderButton);
    });
    btn.addEventListener('craft-reorder', (event: Event) => {
      if (!(event instanceof CustomEvent)) {
        return;
      }
      // SAFETY: craft-reorder-button emits this registered detail contract.
      const {direction} = event.detail as {direction: ReorderDirection};
      // Resolve the owning select at event time — the li may have been
      // adopted by a different select since this listener was bound.
      (closestRegistered(li, componentSelectData) ?? this).moveComponent(
        li,
        direction
      );
    });
    suffix.append(btn);
  }

  /**
   * Watch the list for `li`s added or removed after boot — an added chip gets
   * its one-time wiring and joins the sorter; a removed one leaves it. A move
   * within the list fires as remove+add for the same node, which is why sorter
   * membership is re-added here and chip wiring is WeakSet-guarded. Watches
   * direct children only (`childList`, no `subtree`), so appending the reorder
   * button inside an `li` can't re-trigger it.
   */
  #observeList(): void {
    if (!this.#list) {
      return;
    }

    this.#listObserver = new MutationObserver((mutations) => {
      let changed = false;

      for (const mutation of mutations) {
        for (const node of mutation.addedNodes) {
          if (node instanceof HTMLElement && node.matches('li')) {
            const chip = node.querySelector<HTMLElement>(':scope > craft-chip');
            if (chip) {
              this.#initChip(chip);
              if (this.settings.selectable) {
                this.#select?.addItems(chip); // no-op if already registered
              }
              changed = true;
            }
          }
        }

        for (const node of mutation.removedNodes) {
          // The drag shadow comes and goes as it follows the pointer.
          if (
            node instanceof HTMLElement &&
            node.matches('li:not(.cp-drag-shadow)')
          ) {
            if (this.settings.selectable) {
              const chip = node.querySelector<HTMLElement>(
                ':scope > craft-chip'
              );
              if (chip) {
                this.#select?.removeItems(chip);
              }
            }
            changed = true;
          }
        }
      }

      // Button visibility + reorder positions only; the `change` event stays
      // with the explicit mutation paths (add/remove/move/drag) so a drag
      // doesn't double-fire it.
      if (changed) {
        this.#sortable?.refresh();
        this.#updateButtons();
        this.#updateReorderPositions();
      }
    });

    this.#listObserver.observe(this.#list, {childList: true});
  }

  /**
   * Set each reorder button's `position` (`first`/`middle`/`last`) so Move up
   * is disabled on the first chip and Move down on the last, and hide the
   * buttons entirely when there's nothing to reorder against.
   */
  #updateReorderPositions(): void {
    if (!this.#list || !this.settings.sortable) {
      return;
    }

    // Chip `li`s only — a grouped select's list can also hold a manager-owned
    // `entry-type-group--caboose` sentinel `li` (no chip), which must not count
    // toward the reorder count or it'd wrongly enable a lone chip's button.
    const lis = this.#chips()
      .map((chip) => chip.closest<HTMLElement>('li'))
      .filter((li): li is HTMLElement => li !== null);

    lis.forEach((li, index) => {
      const btn = li.querySelector('craft-reorder-button');
      if (!btn) {
        return;
      }

      btn.toggleAttribute('disabled', lis.length < 2);
      btn.hidden = lis.length < 2;
      btn.setAttribute(
        'position',
        index === 0 ? 'first' : index === lis.length - 1 ? 'last' : 'middle'
      );
    });
  }

  // --- Choose menu (craft-action-menu) ----------------------------------------

  /**
   * The Choose menu's option elements, at whatever depth the menu's content
   * holds them.
   */
  #options(): HTMLElement[] {
    if (!this.#menu) {
      return [];
    }
    return Array.from(
      this.#menu.querySelectorAll<HTMLElement>('craft-action-item[data-id]')
    );
  }

  #getOption(id: string | number): HTMLElement | null {
    const key = String(id);
    return this.#options().find((option) => option.dataset.id === key) ?? null;
  }

  /**
   * Option visibility rides the consumer-owned `hidden` attribute; the menu's
   * `searchable` filter uses its own `data-search-hidden` channel, so the two
   * compose without clobbering each other.
   */
  #showOption(id: string | number | undefined): void {
    if (id !== undefined) {
      this.#getOption(id)?.removeAttribute('hidden');
    }
  }

  #hideOption(id: string | number | undefined): void {
    if (id !== undefined) {
      this.#getOption(id)?.setAttribute('hidden', '');
    }
  }

  /**
   * Reflect a component's selection onto its Choose-menu option: checked in
   * {@link ComponentSelectSettings.checkboxOptions} mode, hidden otherwise.
   */
  #markOptionSelected(id: string | number | undefined): void {
    if (!this.settings.checkboxOptions) {
      this.#hideOption(id);
    } else if (id !== undefined) {
      this.#getOption(id)?.toggleAttribute('checked', true);
    }
  }

  #markOptionDeselected(id: string | number | undefined): void {
    if (!this.settings.checkboxOptions) {
      this.#showOption(id);
    } else if (id !== undefined) {
      this.#getOption(id)?.removeAttribute('checked');
    }
  }

  /**
   * Add a Choose-menu option for a newly-created component (the create flow):
   * a `craft-action-item` built client-side from the rendered chip's
   * `data-label`/`data-handle`, replacing the legacy server round-trip
   * (`withMenuItems: true` + `menuId`). `data-keywords` carries the label +
   * handle for the menu's `searchable` filter, matching the server-rendered
   * options. Starts selected (hidden, or checked in checkbox mode) — the
   * component was just added. The icon and color are read off the chip's
   * `icon` attribute and `cp-color-*` class. Activation needs no wiring; the
   * boot-time delegated click listener covers it.
   */
  #addMenuOption(
    type: string,
    id: string | number,
    chip: HTMLElement | null
  ): void {
    // Append beside an existing option when there is one; otherwise fall back
    // to the content container.
    const container =
      this.#options().pop()?.parentElement ??
      this.#menu?.querySelector<HTMLElement>('[slot="content"]');
    if (!container) {
      return;
    }

    const label = chip?.dataset.label ?? String(id);
    const handle = chip?.dataset.handle;

    const option = document.createElement('craft-action-item');
    option.dataset.type = type;
    option.dataset.id = String(id);
    option.dataset.keywords = [label, handle].filter(Boolean).join(' ');

    if (this.settings.checkboxOptions) {
      option.setAttribute('type', 'checkbox');
      option.setAttribute('checked', '');
    } else {
      option.setAttribute('hidden', '');
    }

    const icon = chip?.getAttribute('icon');
    if (icon) {
      option.setAttribute('icon', icon);
    }

    const color = chip?.className.match(/(?:^|\s)cp-color-([\w-]+)/)?.[1];
    if (color && color !== 'white') {
      option.setAttribute('icon-color', color);
    }

    const labelWrap = document.createElement('span');
    labelWrap.className = 'inline-flex flex-col items-start gap-2xs';

    const labelEl = document.createElement('span');
    labelEl.textContent = label;
    labelWrap.append(labelEl);

    if (this.settings.showHandles && handle) {
      const handleEl = document.createElement('span');
      handleEl.className =
        'menu-item-description mt-2xs text-xs font-mono text-quiet';
      handleEl.textContent = handle;
      labelWrap.append(handleEl);
    }

    option.append(labelWrap);
    container.append(option);
  }

  // --- Limit / focus ------------------------------------------------------------

  /** Whether another component may be added under the `limit`. */
  #canAddMore(): boolean {
    return !this.settings.limit || this.#chips().length < this.settings.limit;
  }

  /**
   * Hide/show the add + create buttons per the `limit` and remaining options,
   * and collapse their flex wrapper when both are hidden (legacy
   * `updateButtons`). The add button is the menu's slotted invoker, so the
   * wrapper is resolved via `closest` and the check reads the buttons
   * directly rather than the wrapper's immediate children.
   */
  #updateButtons(): void {
    const canAdd = this.#canAddMore();

    if (this.#menu) {
      const hasVisibleOptions = this.#options().some(
        (option) => !option.hasAttribute('hidden')
      );
      // Checkbox menus also deselect, so they stay available at the limit
      // (picking another option there replaces the last chip).
      const menuUsable = canAdd || this.settings.checkboxOptions;
      this.#menu.classList.toggle('hidden', !menuUsable || !hasVisibleOptions);
    }

    if (this.#createBtn) {
      this.#createBtn.classList.toggle('hidden', !canAdd);
    }

    const isHidden = (btn: HTMLElement | null): boolean =>
      !btn || btn.classList.contains('hidden');

    const wrapper = (this.#menu ?? this.#createBtn)?.closest<HTMLElement>(
      '[data-id="component-select-footer"]'
    );
    wrapper?.classList.toggle(
      'hidden',
      isHidden(this.#menu) && isHidden(this.#createBtn)
    );
  }

  /**
   * After a removal, move focus to the following chip's action button, else to
   * the add button (when more can be added), else to the last remaining chip's
   * action button (legacy `focusNextLogicalElement`).
   */
  #focusAfterRemoval(nextLi: HTMLElement | null): void {
    // Removed from the Choose menu itself (unchecking a checkbox option):
    // leave focus there so the menu stays open.
    if (this.#menu?.contains(document.activeElement)) {
      return;
    }

    const target =
      this.#chipActionButton(nextLi) ??
      (this.#canAddMore() && this.#addBtn
        ? this.#addBtn
        : this.#chipActionButton(this.#chips().pop()?.closest('li') ?? null));

    target?.focus();
  }

  /** A focusable control within a chip's `li` — its action-menu trigger. */
  #chipActionButton(li: HTMLElement | null): HTMLElement | null {
    return (
      li?.querySelector<HTMLElement>(
        'craft-chip [data-disclosure-trigger], craft-chip button, craft-chip a[href]'
      ) ?? null
    );
  }

  /**
   * Fade + collapse a chip's `li` before removal — the legacy velocity
   * `animateComponentAway`, as a WAAPI animation with no velocity dependency.
   * Collapses the layout axis (width for `inline-chips`, height otherwise) and
   * runs immediately when the user prefers reduced motion or WAAPI is
   * unavailable.
   */
  #animateAway(li: HTMLElement, done: () => void): void {
    if (prefersReducedMotion() || !(li.animate instanceof Function)) {
      done();
      return;
    }

    const inline = this.#list?.classList.contains('inline-chips') ?? false;
    const property = inline ? 'width' : 'height';
    const size = inline ? li.offsetWidth : li.offsetHeight;

    li.style.overflow = 'hidden';
    // The chip is already removed state-wise; don't let the ghost take clicks.
    li.style.pointerEvents = 'none';

    const animation = li.animate(
      [
        {opacity: 1, [property]: `${size}px`},
        {opacity: 0, [property]: '0px'},
      ],
      {duration: REMOVE_FX_DURATION, easing: 'ease-out', fill: 'forwards'}
    );

    animation.addEventListener('finish', done);
    animation.addEventListener('cancel', done);
  }

  // --- Change -------------------------------------------------------------------

  /**
   * Membership or order changed: refresh button visibility + reorder positions
   * and emit `change` (suppressed during boot, legacy parity) via garnish
   * `trigger` — the `ControllerElement` bridge re-dispatches it as a bubbling
   * DOM `CustomEvent` on `<craft-component-select>`.
   */
  #onChange(): void {
    // Re-sync the selection's cached item order after add/remove/reorder/drag
    // (legacy `onChange`'s `componentSelect?.resetItemOrder()`).
    this.#select?.resetItemOrder();

    this.#updateButtons();
    this.#updateReorderPositions();

    if (this.#initialized) {
      this.trigger('change');
    }
  }
}
