import {
  BACKSPACE_KEY,
  Base,
  bod,
  CustomSelect,
  DELETE_KEY,
  DOWN_KEY,
  DragSort,
  firstFocusableElement,
  hasAttr,
  isCtrlKeyPressed,
  RETURN_KEY,
  Select,
  UP_KEY,
  type GarnishBaseSettings,
} from '@craftcms/garnish';
import {
  animate,
  animateAll,
  getElementInfo,
  setElementSize,
} from './element-markup';
import {announce} from '@/common/announcer';
import {loadElementThumbs} from '@/modules/element-thumb-loader/globals';
import {iconSvg} from '@/common/craft/icon-svg';
import {elementTypeName} from '@/common/craft/element-types';
import {isRtl} from '@/common/craft/direction';
import {getActionUrl} from '@/common/craft/url';
import '@/modules/element-select-input/element-select-input.css';
import {t} from '@craftcms/ui/utilities/translate';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {appendBodyHtml, appendHeadHtml} from '@craftcms/ui/utilities/dom';
import {addActionsToChip} from '@/common/craft/chip-actions';
import {hasMousePointerEvents} from '@/common/craft/pointer';
import {showError} from '@/modules/messages/messages';

declare const Craft: any;
declare const $: any;

const noop = () => {};

type CriteriaValue =
  | string
  | number
  | boolean
  | null
  | CriteriaValue[]
  | ElementCriteria;

interface ElementCriteria {
  [key: string]: CriteriaValue;
}

interface ElementSelectModalSettings {
  matchSiteBeforeDisablingElement?: boolean;
  siteId?: number;
}

type ElementSelectViewMode =
  | 'list'
  | 'list-inline'
  | 'thumbs'
  | 'large'
  | 'cards'
  | 'cards-grid';

export interface BaseElementSelectInputSettings extends GarnishBaseSettings {
  id: string | null;
  name: string | null;
  fieldId: number | null;
  elementType: string | null;
  sources: string[] | null;
  condition: ElementCriteria | null;
  referenceElementId: number | null;
  referenceElementOwnerId: number | null;
  referenceElementSiteId: number | null;
  criteria: ElementCriteria;
  searchCriteria: ElementCriteria | null;
  allowAdd: boolean;
  allowRemove: boolean;
  allowSelfRelations: boolean;
  sourceElementId: number | null;
  disabledElementIds: number[] | null;
  viewMode: ElementSelectViewMode;
  single: boolean;
  maintainHierarchy: boolean;
  branchLimit: number | null;
  limit: number | null;
  defaultPlacement: 'beginning' | 'end';
  showSiteMenu: boolean;
  siteIds: number[] | null;
  modalStorageKey: string | null;
  modalSettings: ElementSelectModalSettings;
  onAddElements(): void;
  onSelectElements(elements: Array<{id: number}>): void;
  onRemoveElements(): void;
  sortable: boolean;
  selectable: boolean;
  showActionMenu: boolean;
  editable: boolean;
  prevalidate: boolean;
  editorSettings: Record<string, never>;
  canUpload?: boolean;
  describedBy?: string;
  sectionId?: number;
  tagGroupId?: number | null;
  targetSiteId?: number;
  selectionLabel?: string;
}

interface ActionMenuElement extends HTMLElement {
  open: boolean;
}

/**
 * Settings defaults that don't rely on runtime globals.
 * Craft.t() labels are resolved lazily in init() so Craft is available.
 */
const DEFAULTS: BaseElementSelectInputSettings = {
  id: null,
  name: null,
  fieldId: null,
  elementType: null,
  sources: null,
  condition: null,
  referenceElementId: null,
  referenceElementOwnerId: null,
  referenceElementSiteId: null,
  criteria: {},
  searchCriteria: null,
  allowAdd: true,
  allowRemove: true,
  allowSelfRelations: false,
  sourceElementId: null,
  disabledElementIds: null,
  viewMode: 'list',
  single: false,
  maintainHierarchy: false,
  branchLimit: null,
  limit: null,
  defaultPlacement: 'end',
  showSiteMenu: false,
  siteIds: null,
  modalStorageKey: null,
  modalSettings: {},
  onAddElements: noop,
  onSelectElements: noop,
  onRemoveElements: noop,
  sortable: true,
  selectable: true,
  // Whether chips get an action menu at all: it's forwarded to
  // `app/render-elements` for the chips fetched after a selection, and gates
  // the client-side `addActionsToChip()` injection in `addElements()`.
  // Set it to `false` when the host renders the chips' menus itself (e.g.
  // `ElementSelectControl.vue`).
  showActionMenu: true,
  editable: true,
  prevalidate: false,
  editorSettings: {},
};

/**
 * BaseElementSelectInput — a port of `Craft.BaseElementSelectInput` onto the
 * modern `@craftcms/garnish` `Base`. Manages a relational field's element list:
 * drag-sort, element selection, search-as-you-type, and modal element picker.
 *
 * Seam notes:
 * - The "Add" button uses `$(btn).on('activate', ...)` because `activate` is a
 *   jQuery synthetic event; `addListener` (native addEventListener) would miss
 *   jQuery-triggered activation.
 * - `taphold` on element items likewise uses `$(el).on('taphold', ...)`.
 * - `keydown` on element items uses `addListener` (native event).
 * - `Garnish.Select` / `DragSort` / `CustomSelect` are imported from the
 *   modern @craftcms/garnish package.
 * - Booted via `new Craft.BaseElementSelectInput({id, …})` from PHP templates,
 *   so there is no custom element — the class is registered on `window.Craft`
 *   via `registerCraftGlobals`.
 */
export class BaseElementSelectInput extends Base<BaseElementSelectInputSettings> {
  declare settings: BaseElementSelectInputSettings;

  static readonly ADD_FX_DURATION = 200;
  static readonly REMOVE_FX_DURATION = 200;
  static defaults = DEFAULTS;

  elementSelect: any = null;
  elementSort: any = null;
  modal: any = null;
  elementEditor: any = null;
  modalFirstOpen = true;
  openingModal = false;

  $container: any = null;
  $form: any = null;
  $elementsContainer: any = null;
  $elements: any = null;
  $addElementBtn: any = null;
  $spinner: any = null;

  searchTimeout: ReturnType<typeof setTimeout> | null = null;
  searchMenu: any = null;
  $searchContainer: any = null;
  $searchInput: any = null;
  $searchSpinner: any = null;

  modalStorageKey: string | null = null;

  _$replaceElement: any = null;
  _ignoreSearchBlur = false;
  _initialized = false;

  #handleShowElementEditor: ((ev: any) => void) | null = null;

  constructor(settings?: any) {
    super();
    if (new.target === BaseElementSelectInput) {
      this.init(settings);
    }
  }

  get thumbLoader(): any {
    console.warn(
      'Craft.BaseElementSelectInput::thumbLoader is deprecated. Craft.cp.elementThumbLoader should be used instead.'
    );
    return Craft.cp.elementThumbLoader;
  }

  init(...initArgs: any[]): void {
    // Legacy compat: positional arguments were once accepted.
    let settings = initArgs[0];
    if (!$.isPlainObject(settings)) {
      const argNames = [
        'id',
        'name',
        'elementType',
        'sources',
        'criteria',
        'sourceElementId',
        'limit',
        'modalStorageKey',
        'fieldId',
      ];
      const normalized: Partial<BaseElementSelectInputSettings> = {};
      for (let i = 0; i < argNames.length; i++) {
        if (initArgs[i] !== undefined) {
          Object.assign(normalized, {[argNames[i]!]: initArgs[i]});
        } else {
          break;
        }
      }
      settings = normalized;
    }

    this.settings = Object.assign(
      {},
      BaseElementSelectInput.defaults,
      settings
    );

    if (this.settings.modalStorageKey) {
      this.modalStorageKey =
        'BaseElementSelectInput.' + this.settings.modalStorageKey;
    }

    if (this.settings.limit == 1 || this.settings.maintainHierarchy) {
      this.settings.sortable = false;
    }

    this.$container = this.getContainer();
    this.$form = this.$container.closest('form');
    this.$container.data('elementSelect', this);

    this.$elementsContainer = this.getElementsContainer();
    this.$addElementBtn = this.getAddElementsBtn();
    this.$spinner = this.getSpinner();
    this.$searchContainer = this.getSearchContainer();
    this.$searchInput = this.getSearchInput();
    this.$searchSpinner = this.getSearchSpinner();

    this.initElementSelect();
    this.initElementSort();
    this.initReorderButtons();
    this.initSearch();
    this.resetElements();

    if (this.$addElementBtn.length) {
      // activate is a jQuery synthetic event — must use jQuery .on(), not addListener.
      $(this.$addElementBtn).on('activate.elementSelectInput', () => {
        // Adding, not replacing a chip whose Replace was abandoned.
        this._$replaceElement = null;
        void this.showModal();
      });
    }

    requestAnimationFrame(() => {
      this._initialized = true;
    });

    if (this.elementSelect) {
      this.addListener(window, 'mousedown', (ev) => {
        if (!(ev instanceof MouseEvent) || !(ev.target instanceof Element)) {
          return;
        }
        const target = ev.target;
        if (
          !this.$container.is(target) &&
          !this.$container.find(target).length &&
          !$(target).closest('.menu').length
        ) {
          this.elementSelect.deselectAll();
        }
      });
    }

    setTimeout(() => {
      this.elementEditor = this.$container
        .closest('form')
        .data('elementEditor');
    }, 100);
  }

  override destroy(): void {
    if (this.searchTimeout) {
      clearTimeout(this.searchTimeout);
      this.searchTimeout = null;
    }

    if (this.searchMenu) {
      this.killSearchMenu();
    }

    this.$addElementBtn?.off('.elementSelectInput');
    this.$elementsContainer?.off('.elementSelectInput');
    if (this.#handleShowElementEditor) {
      this.$elements?.off('taphold', this.#handleShowElementEditor);
      this.#handleShowElementEditor = null;
    }

    this.elementSort?.destroy?.();
    this.elementSort = null;
    this.elementSelect?.destroy?.();
    this.elementSelect = null;
    this.modal?.destroy?.();
    this.modal = null;

    super.destroy();
  }

  get totalSelected(): number {
    return this.$elements.length;
  }

  getContainer(): any {
    return $('#' + this.settings.id);
  }

  getElementsContainer(): any {
    return this.$container.children('.elements');
  }

  getElements(): any {
    if (this.$elementsContainer.hasClass('structure')) {
      return this.$elementsContainer.find('> li .row .element');
    } else {
      return this.$elementsContainer.find('> li > .element');
    }
  }

  getSearchContainer(): any {
    return this.$container.find('.elementselect__search-input-wrapper');
  }

  getSearchInput(): any {
    return this.$searchContainer.find('input');
  }

  getSearchSpinner(): any {
    return this.$searchContainer.find('.spinner');
  }

  getAddElementsBtn(): any {
    return this.$container.find('[command="--add-element"], .btn.add');
  }

  getSpinner(): any {
    return this.$container.find('.spinner');
  }

  initElementSelect(): void {
    if (this.settings.selectable) {
      this.elementSelect = new Select(this.elementSelectSettings());
    }
  }

  elementSelectSettings(): any {
    return {
      multi: this.settings.sortable,
      filter: (target: Element) => {
        return !$(target).closest('a[href],button,[role=button]').length;
      },
      makeFocusable: false,
    };
  }

  /**
   * Moves elements when their `<craft-reorder-button>`'s Move up/down menu
   * items are chosen, whether the server or `createNewElement()` added it.
   */
  initReorderButtons(): void {
    this.$elementsContainer.on(
      'craft-reorder.elementSelectInput',
      'craft-reorder-button',
      (event: JQuery.TriggeredEvent) => {
        const {direction} = (
          event.originalEvent as CustomEvent<{direction: 'up' | 'down'}>
        ).detail;
        const $button = $(event.currentTarget);
        if (direction === 'up') {
          this.moveElementForward($button);
        } else {
          this.moveElementBackward($button);
        }
      }
    );
  }

  initElementSort(): void {
    if (this.settings.sortable && hasMousePointerEvents()) {
      this.elementSort = new DragSort({
        container: this.$elementsContainer,
        filter: this.settings.selectable
          ? () => {
              if (
                this.elementSort.$targetItem
                  .children('.element')
                  .hasClass('sel')
              ) {
                return this.elementSelect.getSelectedItems().parent('li');
              } else {
                return this.elementSort.$targetItem;
              }
            }
          : null,
        ignoreHandleSelector: '.delete',
        handle: (() => {
          switch (this.settings.viewMode) {
            case 'list':
            case 'list-inline':
            case 'thumbs':
            case 'large':
              return '> .element > .chip-content > .chip-actions > .move-btn';
            case 'cards':
              return '> .element > .card-titlebar > .card-actions-container > .card-actions > .move-btn';
            default:
              return null;
          }
        })(),
        axis: this.getElementSortAxis(),
        collapseDraggees: true,
        magnetStrength: 4,
        helperLagBase: 1.5,
        onBeforeDragStart: () => {
          this.elementEditor?.pause();
          // Disable the labels' overflow tooltips while dragging so they
          // don't recompute/pop up during the drag.
          this.$elementsContainer.find('craft-truncate').attr('disabled', true);
        },
        onDragStop: () => {
          this.elementEditor?.resume();
          this.$elementsContainer.find('craft-truncate').removeAttr('disabled');
        },
        onSortChange: () => {
          this.onSortChange();
        },
      });
    }
  }

  getElementSortAxis(): 'x' | 'y' | null {
    if (
      this.settings.viewMode === 'list' &&
      !this.getElementsContainer().hasClass('inline-chips')
    ) {
      return 'y';
    }
    return null;
  }

  canAddMoreElements(): boolean {
    return (
      this.settings.allowAdd &&
      (!this.settings.limit || this.$elements.length < this.settings.limit)
    );
  }

  updateAddElementsBtn(): void {
    if (this.canAddMoreElements()) {
      this.enableAddElementsBtn();
    } else {
      this.disableAddElementsBtn();
    }
  }

  enableAddElementsBtn(): void {
    if (this.settings.allowAdd && this.$addElementBtn.length) {
      this.$addElementBtn.removeClass('hidden');
      this.$searchContainer.removeClass('hidden');
    }
    this.updateButtonContainer();
  }

  disableAddElementsBtn(): void {
    if (this.$addElementBtn.length) {
      this.$addElementBtn.addClass('hidden');
      this.$searchContainer.addClass('hidden');
    }
    this.updateButtonContainer();
  }

  showSpinner(): void {
    this.$spinner?.removeClass('hidden');
    this.updateButtonContainer();
  }

  hideSpinner(): void {
    this.$spinner?.addClass('hidden');
    this.updateButtonContainer();
  }

  updateButtonContainer(): void {
    const $container =
      this.$addElementBtn.length && this.$addElementBtn.parent('.flex');
    if ($container?.length) {
      if ($container.children(':not(.hidden)').length) {
        $container.removeClass('hidden');
      } else {
        $container.addClass('hidden');
      }
    }
  }

  getNextLogicalFocusElement(): any {
    if (!this.canAddMoreElements()) {
      return this.getLastActionBtn();
    }

    if (
      this.$searchContainer.length &&
      !this.$searchContainer.hasClass('hidden')
    ) {
      return this.$searchInput;
    }

    if (this.$addElementBtn.length && !this.$addElementBtn.hasClass('hidden')) {
      return this.$addElementBtn;
    }

    return this.$container.attr('tabindex', '-1');
  }

  focusNextLogicalElement(): void {
    const $focusTarget = this.getNextLogicalFocusElement();
    if ($focusTarget?.length) {
      $focusTarget.focus();
    }
  }

  /** @deprecated */
  focusLastRemoveBtn(): void {
    this.focusLastActionBtn();
  }

  getLastActionBtn(): any {
    // A chip's `craft-action-menu` invoker, or an old disclosure menu trigger
    return this.$container
      .find('craft-action-menu > [slot="invoker"], .action-btn')
      .last();
  }

  focusLastActionBtn(): void {
    this.getLastActionBtn().focus();
  }

  resetElements(): void {
    if (this.$elements !== null) {
      this.removeElements(this.$elements);
    } else {
      this.$elements = $();
    }
    this.addElements(this.getElements());
  }

  addElements($elements: any): void {
    for (let i = 0; i < $elements.length; i++) {
      const $element = $elements.eq(i);
      const actions = this.settings.showActionMenu
        ? this.defineElementActions($element)
        : [];

      if (actions.length) {
        addActionsToChip($element, actions);

        const updateMoveButtons = () => {
          const $li = $element.parent();
          const $prev = $li.prev();
          const $next = $li.next();

          return {showForward: !!$prev.length, showBackward: !!$next.length};
        };

        // The common case (`ElementHtml::componentActionMenu()`): a modern
        // `<craft-action-menu>`, whose `craft-action-item`s aren't jQuery
        // disclosure-menu items, so there's no `disclosureMenu` data to read.
        const element = $element[0];
        const actionMenu =
          element instanceof Element
            ? element.querySelector<ActionMenuElement>('craft-action-menu')
            : null;

        if (actionMenu) {
          const moveForwardItem = actionMenu.querySelector(
            '[data-move-forward]'
          );
          const moveBackwardItem = actionMenu.querySelector(
            '[data-move-backward]'
          );

          // No public "opening" event on `<craft-action-menu>` to defer to
          // (mirroring the disclosure-menu `show` handler below), so watch
          // its reflected `opened` attribute instead.
          const observer = new MutationObserver(() => {
            if (!actionMenu.open) {
              return;
            }

            const {showForward, showBackward} = updateMoveButtons();
            moveForwardItem?.toggleAttribute('hidden', !showForward);
            moveBackwardItem?.toggleAttribute('hidden', !showBackward);
          });
          observer.observe(actionMenu, {
            attributes: true,
            attributeFilter: ['open'],
          });
        } else {
          // An old-markup, or modern-chip-with-legacy-trigger, disclosure menu.
          const disclosureMenu =
            $element
              .find(
                '> .chip-content > .chip-actions .action-btn, > .card-titlebar > .card-actions-container > .card-actions .action-btn'
              )
              .data('disclosureMenu') ||
            $element
              .children('[slot="suffix"]')
              .find('[data-disclosure-trigger]')
              .first()
              .data('disclosureMenu');

          if (disclosureMenu) {
            const moveForwardBtn = disclosureMenu.$container.find(
              '[data-move-forward]'
            )[0];
            const moveBackwardBtn = disclosureMenu.$container.find(
              '[data-move-backward]'
            )[0];

            disclosureMenu.on('show', () => {
              const {showForward, showBackward} = updateMoveButtons();

              if (moveForwardBtn) {
                disclosureMenu.toggleItem(moveForwardBtn, showForward);
              }
              if (moveBackwardBtn) {
                disclosureMenu.toggleItem(moveBackwardBtn, showBackward);
              }
            });
          }
        }
      }

      // Route the Edit actions through createElementEditor()
      $element
        .find('[id*="action-edit"]')
        .each((_: number, btn: HTMLElement) => {
          const $btn = $(btn);
          // Remove the existing handler, and change the ID in case it hasn't been registered yet
          $btn
            .off('activate')
            .attr('id', `${btn.id}-${Math.floor(Math.random() * 1000000)}`);
          $btn.on('activate', (ev: any) => {
            const cpEditUrl = $element.data('cp-url');
            if (
              cpEditUrl &&
              ev.originalEvent &&
              isCtrlKeyPressed(ev.originalEvent)
            ) {
              window.open(cpEditUrl);
              return;
            }
            // focus on the button so that when the slideout is closed, it's returned to the button
            $btn.focus();
            this.createElementEditor($element);
          });
        });

      if (this.settings.sortable) {
        // Its menu reorders without a mouse, so it's shown on touch devices too.
        const reorderButton = document.createElement('craft-reorder-button');
        reorderButton.classList.add('move-btn');
        if (this.getElementSortAxis() !== 'y') {
          reorderButton.setAttribute('orientation', 'horizontal');
        }
        $(reorderButton).appendTo(
          $element.find(
            '> .chip-content > .chip-actions, > .card-titlebar > .card-actions-container > .card-actions'
          )
        );
      }
    }

    loadElementThumbs($elements);

    // `?.` rather than a bare call, matching `elementSort` below: `destroy()`
    // nulls both, and a host that re-renders this input mid-selection can
    // destroy the controller between the modal resolving and the chips landing.
    // `onModalSelect()` keeps the non-structured path clear of that window, but
    // `selectStructuredElements()` still awaits after the replaced chip is
    // dropped, so the window survives there. Skipping is the right outcome
    // anyway — the replacement element is on its way out.
    if (this.settings.selectable) {
      this.elementSelect?.addItems($elements);
    }

    if (this.settings.sortable) {
      this.elementSort?.addItems($elements.parent('li'));
    }

    if (this.settings.editable) {
      this.#handleShowElementEditor = (ev: any) => {
        if (ev.type === 'taphold' && ev.target.nodeName === 'BUTTON') {
          return;
        }
        const $element = $(ev.currentTarget);
        if (
          hasAttr($element[0], 'data-editable') &&
          !$element.hasClass('disabled') &&
          !$element.hasClass('loading')
        ) {
          this.createElementEditor($element);
        }
      };

      // dblclick is a native event — addListener works.
      this.addListener(
        $elements.toArray(),
        'dblclick',
        this.#handleShowElementEditor
      );

      // taphold is a jQuery synthetic event — must use jQuery .on().
      if ($.isTouchCapable()) {
        $elements.on('taphold', this.#handleShowElementEditor);
      }
    }

    // keydown is native — addListener works.
    $elements.each((_: number, el: Element) => {
      this.addListener(el, 'keydown', (ev) => {
        if (!(ev instanceof KeyboardEvent)) {
          return;
        }
        if ([BACKSPACE_KEY, DELETE_KEY].includes(ev.keyCode)) {
          ev.stopPropagation();
          ev.preventDefault();
          const $selected = this.elementSelect?.getSelectedItems() ?? $();
          for (let i = 0; i < $selected.length; i++) {
            this.removeElement($selected.eq(i));
          }
        }
      });
    });

    this.$elements = this.$elements.add($elements);
    this.updateAddElementsBtn();
    this.onAddElements();
    this.onSortChange();
  }

  defineElementActions($element: any): any[] {
    const actions: any[] = [];

    if (this.settings.sortable) {
      const axis = this.getElementSortAxis();
      actions.push({
        icon: async () =>
          await iconSvg(
            axis === 'y' ? 'arrow-up' : isRtl() ? 'arrow-right' : 'arrow-left'
          ),
        label: axis === 'y' ? t('Move up') : t('Move forward'),
        callback: () => {
          this.moveElementForward($element);
        },
        attributes: {'data-move-forward': true},
      });
      actions.push({
        icon: async () =>
          await iconSvg(
            axis === 'y' ? 'arrow-down' : isRtl() ? 'arrow-left' : 'arrow-right'
          ),
        label: axis === 'y' ? t('Move down') : t('Move backward'),
        callback: () => {
          this.moveElementBackward($element);
        },
        attributes: {'data-move-backward': true},
      });
    }

    if (this.settings.allowRemove) {
      if (this.settings.elementType) {
        actions.push({
          icon: async () => await iconSvg('arrow-right-arrow-left'),
          label: t('Replace'),
          callback: () => {
            this.showReplaceModal($element);
          },
        });
      }

      actions.push({
        icon: async () => await iconSvg('remove'),
        label: t('Remove'),
        callback: () => {
          this.removeElementOrSelection($element);
        },
      });
    }

    return actions;
  }

  /**
   * Opens the element selector modal with `$element` staged as the chip the
   * next selection should replace.
   *
   * The Replace behavior lives here rather than inline in
   * {@link defineElementActions} so consumers that render the chip's action
   * menu themselves — `ElementSelectControl.vue` via
   * `<craft-element-select-input>.replaceElement()` — trigger the same flow as the
   * client-injected menu the Twig stack still gets.
   */
  showReplaceModal($element: any): void {
    this._$replaceElement = $element;
    this.showModal();
  }

  /**
   * Removes `$element`, or — when it's part of the current multi-selection —
   * the whole selection, matching the Remove action's long-standing behavior.
   * Shared with consumers that render the menu themselves; see
   * {@link showReplaceModal}.
   */
  removeElementOrSelection($element: any): void {
    if (this.elementSelect?.isSelected($element)) {
      this.removeElement(this.elementSelect.getSelectedItems());
    } else {
      this.removeElement($element);
    }
  }

  /** Opens an element's editor slideout. */
  createElementEditor($element: any, settings?: Record<string, unknown>): void {
    const params = Object.fromEntries(
      Object.entries({
        elementType: this.settings.elementType,
        elementId: $element.data('id'),
        draftId: $element.data('draft-id'),
        siteId: $element.data('site-id'),
        prevalidate: this.settings.prevalidate ? 1 : null,
        ...settings,
      }).filter(([, value]) => value !== null && value !== undefined)
    );

    void Craft.openSlideout(getActionUrl('elements/edit', params), {
      opener: $element[0],
      onSaved: ({data}: {data?: Record<string, any>}) => {
        // An image saved as a new asset takes the edited asset's place.
        if (data?.replacedAssetId && data.newAssetId) {
          void this.replaceElement(data.replacedAssetId, data.newAssetId);
        }
      },
    });
  }

  replaceElement(elementId: number, replacementId: number): Promise<void> {
    return new Promise((resolve, reject) => {
      if (!this.settings.allowRemove) {
        reject('Elements cannot be removed from this input.');
        return;
      }

      const $existing = this.$elements.filter(`[data-id="${elementId}"]`);

      if (!$existing.length) {
        reject(`No element selected with an ID of ${elementId}.`);
        return;
      }

      this.showSpinner();

      actionClient
        .post('app/render-elements', {
          elements: [
            {
              type: this.settings.elementType,
              id: replacementId,
              siteId: this.settings.criteria.siteId,
              instances: [
                {
                  context: 'field',
                  ui: ['list', 'list-inline', 'thumbs', 'large'].includes(
                    this.settings.viewMode
                  )
                    ? 'chip'
                    : 'card',
                  size: ['thumbs', 'large'].includes(this.settings.viewMode)
                    ? 'large'
                    : 'small',
                  showActionMenu: this.settings.showActionMenu,
                },
              ],
            },
          ],
        })
        .then(async ({data}: any) => {
          this.removeElement($existing);
          const elementInfo = getElementInfo(data.elements[replacementId][0]);
          this.selectElements([elementInfo]).then(resolve);
          await appendHeadHtml(data.headHtml);
          await appendBodyHtml(data.bodyHtml);
        })
        .catch((e: any) => {
          showError(e?.response?.data?.message);
          reject(e?.response?.data?.message);
        })
        .finally(() => {
          this.hideSpinner();
        });
    });
  }

  onSortChange(): void {
    this.elementSelect?.resetItemOrder();
    this.$elements = $().add(this.$elements);
  }

  moveElementForward($element: any): void {
    const $li = $element.closest('li');
    const $prev = $li.prev();
    if ($prev.length) {
      $li.insertBefore($prev);
      this.onSortChange();
    }
  }

  moveElementBackward($element: any): void {
    const $li = $element.closest('li');
    const $next = $li.next();
    if ($next.length) {
      $li.insertAfter($next);
      this.onSortChange();
    }
  }

  /**
   * Removes elements from the field value without removing their DOM nodes.
   */
  removeElements($elements: any): void {
    if (this.settings.selectable) {
      this.elementSelect.removeItems($elements);
    }

    // Removing a relation makes it selectable again, so the modal's disabled
    // set has to shrink to match.
    this.updateDisabledElementsInModal();

    $elements.children('input').prop('disabled', true);

    let $nextElement: any, $prevElement: any;
    if (this.settings.selectable) {
      const lastIdx = this.$elements.index($elements.last());
      $nextElement = this.$elements.eq(lastIdx + 1);
      $prevElement = lastIdx - 1 >= 0 ? this.$elements.eq(lastIdx - 1) : null;
    }

    if ($nextElement?.length || $prevElement?.length) {
      const $target = $nextElement?.length
        ? this.getElementFocusTarget($nextElement)
        : this.getElementFocusTarget($prevElement);
      $target?.focus();
    } else {
      setTimeout(() => {
        this.focusNextLogicalElement();
      }, 200);
    }

    this.$elements = this.$elements.not($elements);
    this.updateAddElementsBtn();
    this.onSortChange();
    this.onRemoveElements();
  }

  getElementFocusTarget($element: any): any {
    if ($element.is(':focusable')) {
      return $element;
    }
    const $first = firstFocusableElement($element[0]);
    return $first ?? null;
  }

  /**
   * Completely removes element(s) from the UI and field value.
   */
  removeElement($elements: any): void {
    if (this.settings.maintainHierarchy) {
      let $descendants = $();
      for (let i = 0; i < $elements.length; i++) {
        $descendants = $descendants.add(
          $elements.eq(i).parent().siblings('ul').find('.element')
        );
      }
      $elements = $elements.add($descendants);
    }

    $('[name]', $elements).removeAttr('name');
    this.removeElements($elements);

    if (this.settings.maintainHierarchy) {
      for (let i = 0; i < $elements.length; i++) {
        this._animateStructureElementAway($elements, i);
      }
    } else {
      for (let i = 0; i < $elements.length; i++) {
        const $element = $elements.eq(i);
        const $li = $element.parent('li');
        this.animateElementAway($element);
        $li.remove();
      }
    }
  }

  async animateElementAway(
    $element: any,
    callback?: () => void
  ): Promise<void> {
    const offset = $element.offset();
    const width = $element.width();

    $element.appendTo($(bod)).css({
      'z-index': 0,
      position: 'absolute',
      top: offset.top,
      left: offset.left,
      maxWidth: width + 'px',
    });

    await animate($element, {
      opacity: -1,
      left: offset.left + 100 * (isRtl() ? 1 : -1),
    });

    $element.remove();
    callback?.();
  }

  async showModal(): Promise<void> {
    if (!this._$replaceElement && !this.canAddMoreElements()) {
      return;
    }

    if (this.modal) {
      void this.modal.show();

      return;
    }

    // Guards the await below: without it a double click opens two modals.
    if (this.openingModal) {
      return;
    }

    this.openingModal = true;

    try {
      this.modal = await this.createModal();
      this.modalFirstOpen = false;
    } finally {
      this.openingModal = false;
    }
  }

  /**
   * The modal stack — Lit, Vue and the element index — is imported here rather
   * than at module scope, so a page carrying a relation field doesn't load it
   * unless a modal is actually opened.
   */
  async createModal(): Promise<any> {
    const {elementType} = this.settings;

    if (!elementType) {
      throw new Error(
        'An element select input needs an element type to open its selector.'
      );
    }

    const {createElementSelectorModal} =
      await import('@/modules/element-selector-modal/create-element-selector-modal');

    return createElementSelectorModal(elementType, this.getModalSettings());
  }

  getModalSettings(): any {
    const settings = Object.assign(
      {
        closeOtherModals: false,
        storageKey: this.modalStorageKey,
        sources: this.settings.sources,
        condition: this.settings.condition,
        referenceElementId: this.settings.referenceElementId
          ? this.elementEditor?.getDraftElementId(
              this.settings.referenceElementId
            ) || this.settings.referenceElementId
          : null,
        referenceElementOwnerId: this.settings.referenceElementOwnerId
          ? this.elementEditor?.getDraftElementId(
              this.settings.referenceElementOwnerId
            ) || this.settings.referenceElementOwnerId
          : null,
        referenceElementSiteId: this.settings.referenceElementSiteId,
        criteria: Object.assign({}, this.settings.criteria),
        multiSelect: this.settings.limit != 1,
        branchLimit: this.settings.maintainHierarchy
          ? this.settings.branchLimit
          : null,
        // Read each time the modal opens, as it's reused. A branch limit of one
        // replaces what's related, so it doesn't count; neither does a
        // replacement, whose outgoing element the server drops first.
        branchElementIds: () =>
          this.settings.maintainHierarchy &&
          this.settings.branchLimit != 1 &&
          !this._$replaceElement
            ? this.getSelectedElementIds()
            : [],
        // The field relates a selection's ancestors too, so the modal selects
        // them as well, unless it's picking a single element.
        selectAncestors: () =>
          Boolean(this.settings.maintainHierarchy) &&
          this.settings.limit != 1 &&
          !this._$replaceElement,
        hideOnSelect: false,
        showSiteMenu: this.settings.showSiteMenu,
        siteIds: this.settings.siteIds,
        disabledElementIds: this.getDisabledElementIds(),
        onSelect: this.onModalSelect.bind(this),
        // Was `onHide`; the controller calls this one whenever it closes,
        // whether that came from Cancel, Escape or a completed selection.
        onClose: this.onModalHide.bind(this),
        // A full field's chips may have no `.action-btn` to return to; the
        // container keeps a connected target, so a slideout opened from the
        // modal nests in the field's panel.
        triggerElement: () => {
          const $target = this.getNextLogicalFocusElement();
          return $target?.length
            ? $target
            : this.$container.attr('tabindex', '-1');
        },
        modalTitle: t('Choose'),
      },
      this.settings.modalSettings
    );

    if (!this.modalFirstOpen) {
      settings.preferStoredSource = true;
    }

    return settings;
  }

  getSelectedElementIds(): number[] {
    const ids: number[] = [];
    for (let i = 0; i < this.$elements.length; i++) {
      if (
        this.settings.modalSettings.matchSiteBeforeDisablingElement &&
        this.settings.modalSettings.siteId
      ) {
        if (
          this.$elements.eq(i).data('siteId') ==
          this.settings.modalSettings.siteId
        ) {
          ids.push(this.$elements.eq(i).data('id'));
        }
      } else {
        ids.push(this.$elements.eq(i).data('id'));
      }
    }
    return ids;
  }

  getDisabledElementIds(): number[] {
    const ids = this.getSelectedElementIds();

    if (!this.settings.allowSelfRelations && this.settings.sourceElementId) {
      ids.push(this.settings.sourceElementId);
    }

    if (this.settings.disabledElementIds) {
      ids.push(...this.settings.disabledElementIds);
    }

    return ids;
  }

  async onModalSelect(elements: any[]): Promise<void> {
    this.elementEditor?.pause();

    const [inputUiType, inputUiSize] = (() => {
      switch (this.settings.viewMode) {
        case 'thumbs':
        case 'large':
          return ['chip', 'large'] as const;
        case 'cards':
        case 'cards-grid':
          return ['card', null] as const;
        default:
          return ['chip', 'small'] as const;
      }
    })();

    const {data} = await actionClient.post('app/render-elements', {
      elements: [
        {
          type: this.settings.elementType,
          id: elements.map((e) => e.id),
          siteId: elements[0].siteId,
          instances: [
            {
              context: 'field',
              ui: inputUiType,
              size: inputUiSize,
              showActionMenu: this.settings.showActionMenu,
            },
          ],
        },
      ],
    });

    for (let i = 0; i < elements.length; i++) {
      if (data.elements[elements[i].id] !== undefined) {
        elements[i].$modalElement = elements[i].$element;
        elements[i].$element = $(data.elements[elements[i].id][0]);
      }
    }

    // Drop the chip being replaced only now that the replacement markup is in
    // hand, and never before an await.
    //
    // Removing it earlier publishes an intermediate value — one element short
    // and with no replacement yet — to hosts that re-render this input from
    // it. `ElementSelectControl.vue` keys `<craft-element-select-input>` on its
    // value, so that intermediate state tore the custom element down mid-flight
    // and left the rest of this method, including the `selectElements()` that
    // actually inserts the replacement, writing into a detached DOM. Replace
    // could open its modal but never complete.
    //
    // Removing here keeps the removal and the insertion in the same
    // synchronous stretch, so such hosts observe a single combined change and
    // re-render once, with the replacement already in place. It still lands
    // ahead of the limit math below, which needs the outgoing chip gone to
    // free up its slot.
    if (this._$replaceElement) {
      this.removeElement(this._$replaceElement);
      this._$replaceElement = null;
    }

    if (this.settings.maintainHierarchy) {
      await this.selectStructuredElements(elements);
    } else {
      if (this.settings.limit) {
        const slotsLeft = this.settings.limit - this.$elements.length;
        if (elements.length > slotsLeft) {
          elements = elements.slice(0, slotsLeft);
        }
      }

      await this.selectElements(elements);
      this.updateDisabledElementsInModal();
    }

    // `busy` is the controller's, held across this method because it is the
    // awaited `onSelect`. Only the close is ours to ask for.
    this.modal?.hide();

    await appendHeadHtml(data.headHtml);
    await appendBodyHtml(data.bodyHtml);

    this.elementEditor?.resume();
  }

  onModalHide(): void {
    if (
      this.modal &&
      this.settings.condition &&
      this.settings.referenceElementId
    ) {
      this.modal.destroy();
      this.modal = null;
    }
    // `_$replaceElement` outlives the modal: its New entry button closes it
    // before the new entry is saved, and the selection that follows still
    // replaces.
  }

  async selectElements(elements: any[]): Promise<void> {
    const animateElements: any[] = [];

    for (const elementInfo of elements) {
      const $inputElement = this.createNewElement(elementInfo);
      this.appendElement($inputElement);
      this.addElements($inputElement);
      elementInfo.$element = $inputElement;

      const $modalElement = elementInfo.$modalElement || elementInfo.$element;
      if ($modalElement?.parent().length) {
        animateElements.push({$modalElement, $inputElement});
      }
    }

    this.animateElementsIntoPlace(animateElements);
    this.onSelectElements(elements);
  }

  async selectStructuredElements(elements: any[]): Promise<void> {
    const selectedElementIds =
      this.settings.branchLimit == 1 ? [] : this.getSelectedElementIds();

    for (const el of elements) {
      selectedElementIds.push(el.id);
    }

    const data = {
      elementIds: selectedElementIds,
      siteId: elements[0].siteId,
      containerId: this.settings.id,
      name: this.settings.name,
      branchLimit: this.settings.branchLimit,
      selectionLabel: this.settings.selectionLabel,
      elementType: this.settings.elementType,
    };

    const response = await actionClient.post(
      'relational-fields/structured-input-html',
      data
    );

    const $newInput = $(response.data.html);
    const $newElementsContainer = $newInput.children('.elements');

    this.$elementsContainer.replaceWith($newElementsContainer);
    this.$elementsContainer = $newElementsContainer;

    await appendHeadHtml(response.data.headHtml);
    await appendBodyHtml(response.data.bodyHtml);

    this.resetElements();

    const filteredElements: any[] = [];
    const animateElements: any[] = [];

    for (const element of elements) {
      const $inputElement = this.getElementById(element.id);
      if ($inputElement) {
        filteredElements.push(element);
        animateElements.push({
          $modalElement: element.$element,
          $inputElement,
        });
      }
    }

    this.animateElementsIntoPlace(animateElements);
    this.updateDisabledElementsInModal();
    this.onSelectElements(filteredElements);
  }

  createNewElement(elementInfo: any): any {
    const $element = elementInfo.$element.clone();
    setElementSize(
      $element,
      ['thumbs', 'large'].includes(this.settings.viewMode) ? 'large' : 'small'
    );
    $element.addClass('removable').append(
      $('<input/>', {
        type: 'hidden',
        name: this.settings.name + (this.settings.single ? '' : '[]'),
        value: elementInfo.id,
      })
    );
    return $element;
  }

  appendElement($element: any): void {
    const $li = $('<li/>').append($element);
    if (this.settings.defaultPlacement === 'beginning') {
      $li.prependTo(this.$elementsContainer);
    } else {
      $li.appendTo(this.$elementsContainer);
    }
  }

  async animateElementIntoPlace(
    $modalElement: any,
    $inputElement: any
  ): Promise<void> {
    await this.animateElementsIntoPlace([{$modalElement, $inputElement}]);
  }

  async animateElementsIntoPlace(
    elements: Array<{$modalElement: any; $inputElement: any}>
  ): Promise<void> {
    const animations: any[] = [];

    for (const {$modalElement, $inputElement} of elements) {
      const oldOffset = $modalElement.offset();
      const newOffset = $inputElement.offset();

      const $helper = $inputElement
        .clone()
        .appendTo($(bod))
        .width($inputElement.width());

      $inputElement.css('visibility', 'hidden');

      $helper.css({
        position: 'absolute',
        zIndex: 'var(--c-layer-drag)',
        top: oldOffset.top,
        left: oldOffset.left,
      });

      animations.push([$helper, {top: newOffset.top, left: newOffset.left}]);
    }

    await animateAll(animations);

    for (const [$helper] of animations) {
      $helper.remove();
    }

    for (const {$inputElement} of elements) {
      $inputElement.css('visibility', '');
    }
  }

  /**
   * Republishes which elements the modal may not select.
   *
   * The modal's index reads this as a whole set rather than being told to
   * enable or disable individual ids, so both directions are one assignment.
   */
  updateDisabledElementsInModal(): void {
    this.modal?.setDisabledElementIds(this.getDisabledElementIds());
  }

  getElementById(id: number): any {
    for (let i = 0; i < this.$elements.length; i++) {
      const $element = this.$elements.eq(i);
      if ($element.data('id') == id) {
        return $element;
      }
    }
  }

  onSelectElements(elements: any[]): void {
    this.trigger('selectElements', {elements});
    this.settings.onSelectElements(elements);
    this.$container.trigger('change');
  }

  onAddElements(): void {
    this.trigger('addElements');
    this.settings.onAddElements();
    this.$container.trigger('change');
  }

  onRemoveElements(): void {
    this.trigger('removeElements');
    this.settings.onRemoveElements();
    this.$container.trigger('change');
  }

  _animateStructureElementAway($allElements: any, i: number): void {
    let callback: (() => void) | undefined;

    if (i === $allElements.length - 1) {
      const $li = $allElements.first().parent().parent();
      const $ul = $li.parent();
      callback = () => {
        if ($ul[0] === this.$elementsContainer[0] || $li.siblings().length) {
          $li.remove();
        } else {
          $ul.remove();
        }
      };
    }

    const func = () => {
      this.animateElementAway($allElements.eq(i), callback);
    };

    if (i === 0) {
      func();
    } else {
      setTimeout(func, 100 * i);
    }
  }

  canCreateElements(): boolean {
    return false;
  }

  async createElement(title: string): Promise<number | null> {
    void title;
    return null;
  }

  initSearch(): void {
    if (!this.$searchInput.length) {
      return;
    }

    this.addListener(this.$searchInput[0], 'input', () => {
      if (this.searchTimeout) {
        clearTimeout(this.searchTimeout);
      }
      this.searchTimeout = setTimeout(() => {
        this.searchForTags();
      }, 500);
    });

    this.addListener(this.$searchInput[0], 'keydown', (ev) => {
      if (!(ev instanceof KeyboardEvent)) {
        return;
      }
      if (ev.keyCode === RETURN_KEY) {
        ev.preventDefault();
      }

      switch (ev.keyCode) {
        case RETURN_KEY: {
          ev.preventDefault();
          if (this.searchMenu) {
            this.selectSearchResult(this.searchMenu.$options.filter('.hover'));
          }
          return;
        }
        case DOWN_KEY: {
          ev.preventDefault();
          if (this.searchMenu) {
            const $hoverOption = this.searchMenu.$options.filter('.hover');
            if ($hoverOption.length) {
              const $nextOption = $hoverOption
                .parent()
                .nextAll()
                .find('.menu-item:not(.disabled)')
                .first();
              if ($nextOption.length) {
                this.focusOption($nextOption);
              }
            } else {
              this.focusOption(this.searchMenu.$options.eq(0));
            }
          }
          return;
        }
        case UP_KEY: {
          ev.preventDefault();
          if (this.searchMenu) {
            const $hoverOption = this.searchMenu.$options.filter('.hover');
            if ($hoverOption.length) {
              const $prevOption = $hoverOption
                .parent()
                .prevAll()
                .find('.menu-item:not(.disabled)')
                .last();
              if ($prevOption.length) {
                this.focusOption($prevOption);
              }
            } else {
              this.focusOption(
                this.searchMenu.$options.eq(this.searchMenu.$options.length - 1)
              );
            }
          }
          return;
        }
      }
    });

    this.addListener(this.$searchInput[0], 'focus', () => {
      if (this.searchMenu) {
        this.searchMenu.show();
      }
    });

    this.addListener(this.$searchInput[0], 'blur', () => {
      if (this._ignoreSearchBlur) {
        this._ignoreSearchBlur = false;
        return;
      }
      setTimeout(() => {
        if (this.searchMenu) {
          this.searchMenu.hide();
        }
      }, 1);
    });
  }

  async searchForTags(): Promise<void> {
    if (this.searchMenu) {
      this.killSearchMenu();
    }

    const val = this.$searchInput.val();

    if (val) {
      this.$searchSpinner.removeClass('hidden');
      announce(t('Loading'));

      const excludeIds: number[] = [];
      for (let i = 0; i < this.$elements.length; i++) {
        const id = $(this.$elements[i]).data('id');
        if (id) excludeIds.push(id);
      }

      if (this.settings.sourceElementId && !this.settings.allowSelfRelations) {
        excludeIds.push(this.settings.sourceElementId);
      }

      let response: any;

      try {
        response = await actionClient.post('element-search/search', {
          elementType: this.settings.elementType,
          siteId: this.settings.criteria.siteId,
          search: val,
          criteria: this.settings.searchCriteria,
          condition: this.settings.condition,
          referenceElementId: this.settings.referenceElementId
            ? this.elementEditor?.getDraftElementId(
                this.settings.referenceElementId
              ) || this.settings.referenceElementId
            : null,
          referenceElementOwnerId: this.settings.referenceElementOwnerId
            ? this.elementEditor?.getDraftElementId(
                this.settings.referenceElementOwnerId
              ) || this.settings.referenceElementOwnerId
            : null,
          referenceElementSiteId: this.settings.referenceElementSiteId,
          excludeIds,
        });
      } finally {
        if (this.searchMenu) {
          this.killSearchMenu();
        }
        this.$searchSpinner.addClass('hidden');
        announce(t('Loading complete'));
      }

      const $menu = $('<div class="menu tagmenu"/>').appendTo($(bod));
      const $ul = $('<ul/>').appendTo($menu);

      for (const element of response.data.elements) {
        const $li = $('<li/>').appendTo($ul);
        const optionLabel = `${t('Existing {type}', {
          type:
            (this.settings.elementType
              ? elementTypeName(this.settings.elementType)
              : null) ?? t('element'),
        })}: ${element.title}`;
        $li.attr('aria-label', optionLabel);

        const $item = $('<div class="menu-item"/>')
          .appendTo($li)
          .html(element.html)
          .data('id', element.id);

        if (element.exclude) {
          $item.addClass('disabled');
        }
      }

      if (!response.data.exactMatch && this.canCreateElements()) {
        const $li = $('<li/>').appendTo($ul);
        const optionLabel = `${t('Create {type}', {
          type:
            (this.settings.elementType
              ? elementTypeName(this.settings.elementType)
              : null) ?? t('element'),
        })}: ${val}`;
        $li.attr('aria-label', optionLabel);

        $('<div class="menu-item"/>')
          .appendTo($li)
          .text(val)
          .prepend('<craft-icon name="plus"></craft-icon>');
      }

      $ul.find('.menu-item:not(.disabled):first').addClass('hover');

      this.searchMenu = new CustomSelect($menu[0], {
        anchor: this.$searchInput[0],
        onOptionSelect: (option: Element) => {
          this.selectSearchResult(option);
        },
      });

      this.$searchInput.attr('aria-controls', this.searchMenu.menuId);

      this.searchMenu.on('show', () => {
        this.$searchInput.attr('aria-expanded', 'true');
        this.focusSelectedOption();
        loadElementThumbs($menu);
      });

      this.searchMenu.on('hide', () => {
        this.$searchInput.attr('aria-expanded', 'false');
        this.$searchInput.removeAttr('aria-activedescendant');
      });

      // mousedown on menu → keep focus on search input (ignore next blur).
      this.addListener($menu[0], 'mousedown', () => {
        this._ignoreSearchBlur = true;
      });

      this.searchMenu.show();
    } else {
      this.$searchSpinner.addClass('hidden');
    }
  }

  focusOption($option: any): void {
    this.searchMenu.$options.removeClass('hover');
    this.searchMenu.$ariaOptions.attr('aria-selected', 'false');
    $option.addClass('hover');
    this.$searchInput.attr(
      'aria-activedescendant',
      $option.parent('li').attr('id')
    );
  }

  focusSelectedOption(): void {
    const $option = this.searchMenu.$options.filter('.hover:first');
    if ($option.length) {
      this.focusOption($option);
    } else {
      this.focusFirstOption();
    }
  }

  focusFirstOption(): void {
    const $option = this.searchMenu.$options.first();
    this.focusOption($option);
  }

  async selectSearchResult(option: any): Promise<void> {
    const $option = $(option);

    if ($option.hasClass('disabled')) {
      return;
    }

    // Search results add, even after an abandoned Replace.
    this._$replaceElement = null;

    let id = $option.data('id');

    if (!id && this.canCreateElements()) {
      id = await this.createElement($option.text());
    }

    if (id) {
      await this.onModalSelect([
        {
          id,
          siteId: this.settings.criteria.siteId,
        },
      ]);
    }

    this.killSearchMenu();
    this.$searchInput.val('');
    setTimeout(() => {
      this.focusNextLogicalElement();
    }, 200);
  }

  killSearchMenu(): void {
    this.searchMenu.hide();
    this.searchMenu.destroy();
    this.searchMenu = null;
  }
}
