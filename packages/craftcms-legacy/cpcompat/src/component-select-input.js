/**
 * Backwards-compatibility implementation of the legacy `Craft.ComponentSelectInput`
 * jQuery/Garnish class.
 *
 * Core no longer instantiates this class — every core CP surface renders the
 * self-booting `<craft-component-select>` web component instead. It survives
 * only for the `_includes/forms/componentSelect.twig` `jsClass` escape hatch:
 * third-party plugins that render a component select with an explicit
 * `jsClass` (typically a `Craft.ComponentSelectInput` subclass) still boot the
 * old disclosure-menu markup through this constructor.
 *
 * It used to live in the craftcms-legacy CP bundle
 * (`cp/src/js/ComponentSelectInput.js`). It was relocated here, unchanged, so
 * the core bundle can drop it while plugin subclasses keep a working base
 * class. Unlike cp-compat.js this is the real implementation, not a warn stub,
 * and it is intentionally silent (no deprecation warning) — a straight BC
 * relocation.
 *
 * The class is assigned at top-level eval (NOT on DOMContentLoaded like
 * cp-compat.js): a plugin's `Craft.Foo = Craft.ComponentSelectInput.extend(...)`
 * can run as soon as the plugin's own bundle loads, so the base must already
 * exist by then. The core CP bundle (which defines `Craft`, `Garnish`, and
 * jQuery via blocking scripts) is registered ahead of this file, so those
 * globals are present when this evaluates.
 *
 * Compiled into the legacy asset package and loaded CP-wide via
 * CraftCms\Yii2Adapter\View\LegacyAssets\CpCompatAsset.
 */
(function () {
  'use strict';

  var Craft = window.Craft;
  var Garnish = window.Garnish;
  var $ = window.jQuery;

  if (!Craft || !Garnish || !$) {
    return;
  }

  /**
   * Base component select input
   */
  Craft.ComponentSelectInput = Garnish.Base.extend(
    {
      componentSelect: null,
      componentSort: null,

      $container: null,
      $form: null,
      $list: null,
      $components: null,
      $addBtn: null,
      $createBtn: null,
      $replacedComponent: null,

      _initialized: false,

      init: function (settings) {
        this.setSettings(settings, Craft.ComponentSelectInput.defaults);

        // No reason for this to be sortable if we're only allowing one selection
        if (this.settings.limit === 1) {
          this.settings.sortable = false;
        }

        this.$container = $(`#${this.settings.id}`);
        this.$form = this.$container.closest('form');

        // Store a reference to this class
        this.$container.data('componentSelect', this);

        this.$list = this.$container.children('ul');
        this.$addBtn = this.$container.find('.add-btn:first');
        this.$createBtn = this.$container.find('.create-btn:first');

        this.initComponentSelect();
        this.initComponentSort();
        this.resetComponents();

        if (this.$addBtn.length) {
          this.getOptions().on('activate', (ev) => {
            const $button = $(ev.currentTarget);
            this.addComponent($button.data('type'), $button.data('id'));
          });

          // Options hide the menu after they're activated, so the replaced chip
          // has already been captured by then
          this._handleMenuHide = () => {
            this.$replacedComponent = null;
          };
          this.$addBtn
            .disclosureMenu()
            .data('disclosureMenu')
            .on('hide', this._handleMenuHide);
        }

        if (this.$createBtn.length && this.settings.createAction) {
          this.$createBtn.on('activate', () => {
            const slideout = new Craft.CpScreenSlideout(
              this.settings.createAction
            );
            slideout.on('submit', (ev) => {
              const data = ev.response.data;
              this.addComponent(data.modelClass, data.modelId, true);
            });
            slideout.on('close', () => {
              this.$createBtn.focus();
            });
          });
        }

        if (this.componentSelect) {
          this.addListener(Garnish.$win, 'mousedown', (ev) => {
            if (
              !this.$container.is(ev.target) &&
              !this.$container.find(ev.target).length
            ) {
              this.componentSelect?.deselectAll();
            }
          });
        }

        this._initialized = true;
      },

      get totalSelected() {
        return this.$components.length;
      },

      getComponents() {
        return this.$list.find('.chip');
      },

      getOptions() {
        if (!this.$addBtn.length) {
          return $();
        }

        return this.$addBtn
          .disclosureMenu()
          .data('disclosureMenu')
          .$container.find('button');
      },

      getOption(id) {
        return this.getOptions().filter(`[data-id="${id}"]`);
      },

      showOption: function (id) {
        this.getOption(id).parent('li').removeClass('hidden');
      },

      hideOption: function (id) {
        this.getOption(id).parent('li').addClass('hidden');
      },

      initComponentSelect: function () {
        if (this.settings.selectable) {
          this.componentSelect = new Garnish.Select({
            multi: this.settings.sortable,
            filter: (target) => {
              return !$(target).closest('a[href],button,[role=button]').length;
            },
            // prevent keyboard focus since component selection is only needed for drag-n-drop
            makeFocusable: false,
          });
        }
      },

      initComponentSort: function () {
        if (this.settings.sortable && Craft.hasMousePointerEvents()) {
          this.componentSort = new Garnish.DragSort({
            container: this.$list,
            filter: this.settings.selectable
              ? () => {
                  // Only return all the selected items if the target item is selected
                  if (
                    this.componentSort.$targetItem
                      .children('.chip')
                      .hasClass('sel')
                  ) {
                    return this.componentSelect.getSelectedItems().parent('li');
                  } else {
                    return this.componentSort.$targetItem;
                  }
                }
              : null,
            ignoreHandleSelector: null,
            handle: '> .chip > .chip-content > .chip-actions > .move',
            axis: this.getComponentSortAxis(),
            collapseDraggees: true,
            magnetStrength: 4,
            helperLagBase: 1.5,
            onSortChange: () => {
              this.onChange();
            },
          });
        }
      },

      getComponentSortAxis: function () {
        if (!this.$list.hasClass('inline-chips')) {
          return 'y';
        }
        return null;
      },

      canAddMoreComponents: function () {
        return (
          !this.settings.limit || this.$components.length < this.settings.limit
        );
      },

      updateButtons() {
        if (this.canAddMoreComponents()) {
          if (this.$addBtn.length) {
            if (this.getOptions().parent(':not(.hidden)').length) {
              this.$addBtn.removeClass('hidden');
            } else {
              this.$addBtn.addClass('hidden');
            }
          }

          if (this.$createBtn.length) {
            this.$createBtn.removeClass('hidden');
          }
        } else {
          if (this.$addBtn.length) {
            this.$addBtn.addClass('hidden');
          }
          if (this.$createBtn.length) {
            this.$createBtn.addClass('hidden');
          }
        }

        const $container = this.$addBtn.length && this.$addBtn.parent('.flex');
        if ($container && $container.length) {
          if ($container.children(':not(.hidden)').length) {
            $container.removeClass('hidden');
          } else {
            $container.addClass('hidden');
          }
        }
      },

      focusNextLogicalElement: function () {
        if (this.canAddMoreComponents()) {
          // If can add more components, focus ADD button
          if (this.$addBtn.length) {
            this.$addBtn.get(0).focus();
          }
        } else {
          // If can't add more components, focus on the final remove
          this.focusLastRemoveBtn();
        }
      },

      focusLastRemoveBtn: function () {
        const $removeBtns = this.$container.find('.delete');

        if (!$removeBtns.length) return;

        $removeBtns.last()[0].focus();
      },

      resetComponents: function () {
        if (this.$components !== null) {
          this.removeComponents(this.$components);
        } else {
          this.$components = $();
        }

        this.addComponents(this.getComponents());
      },

      addComponents: function ($components) {
        // add the action triggers
        for (let i = 0; i < $components.length; i++) {
          this.addComponentInternal($components.eq(i));
        }

        if (this.settings.selectable) {
          this.componentSelect.addItems($components);
        }

        if (this.settings.sortable) {
          this.componentSort?.addItems($components.parent('li'));
        }

        $components.on('keydown', (ev) => {
          if (
            [Garnish.BACKSPACE_KEY, Garnish.DELETE_KEY].includes(ev.keyCode)
          ) {
            ev.stopPropagation();
            ev.preventDefault();
            const $selected = this.componentSelect.getSelectedItems();
            for (let i = 0; i < $selected.length; i++) {
              this.removeComponent($selected.eq(i));
            }
          }
        });

        this.$components = this.$components.add($components);

        this.onChange();
      },

      addComponentInternal: function ($component) {
        if (this.settings.addItemsToActionMenus) {
          const actions = this.defineComponentActions($component);
          Craft.addActionsToChip($component, actions);

          const disclosureMenu = this.getDisclosureMenu($component);

          if (disclosureMenu) {
            const moveForwardBtn = disclosureMenu.$container.find(
              '[data-move-forward]'
            )[0];
            const moveBackwardBtn = disclosureMenu.$container.find(
              '[data-move-backward]'
            )[0];

            // On the modern craft-action-menu shape, `on()`/`toggleItem()` are
            // no-ops (see `getDisclosureMenu()`) — there's no real
            // `Garnish.DisclosureMenu` "show" event to hook, so the move
            // items just stay visible rather than toggling based on
            // position. Move actions aren't part of the new self-booting
            // `<craft-component-select>` at all; this only matters for
            // legacy-path (`jsClass`) selects.
            disclosureMenu.on('show', () => {
              const $li = $component.parent();
              const $prev = $li.prev('li:has(.chip)');
              const $next = $li.next('li:has(.chip)');

              if (moveForwardBtn) {
                disclosureMenu.toggleItem(moveForwardBtn, $prev.length);
              }
              if (moveBackwardBtn) {
                disclosureMenu.toggleItem(moveBackwardBtn, $next.length);
              }
            });

            this.addListener($component, 'dblclick,taphold', (ev) => {
              // don't open the edit slideout if we are tapholding to drag
              if (ev.type === 'taphold' && ev.target.nodeName === 'BUTTON') {
                return;
              }
              disclosureMenu.$container.find('[data-edit-action]').click();
            });
          }
        }

        if (this.settings.sortable && Craft.hasMousePointerEvents()) {
          const $chipActions = $component.find('.chip-actions');
          if (!$chipActions.has('.move').length) {
            $('<button/>', {
              type: 'button',
              class: 'move icon',
              title: Craft.t('app', 'Reorder'),
              'aria-label': Craft.t('app', 'Reorder'),
              'aria-describedby': $component.find('.label').attr('id'),
            }).appendTo($chipActions);
          }
        }

        this.hideOption($component.data('id'));
      },

      defineComponentActions: function ($component) {
        const actions = [];

        if (this.settings.sortable) {
          const axis = this.getComponentSortAxis();
          actions.push({
            icon: async () =>
              await Craft.ui.icon(
                axis === 'y'
                  ? 'arrow-up'
                  : Craft.orientation === 'ltr'
                    ? 'arrow-left'
                    : 'arrow-right'
              ),
            label:
              axis === 'y'
                ? Craft.t('app', 'Move up')
                : Craft.t('app', 'Move forward'),
            onActivate: () => {
              // Resolve from `$component` (the chip), not `this` — in case the
              // chip ends up getting assigned to a different component select.
              // `$component` stays put in the DOM even when the menu it's
              // opened from gets relocated (the legacy `Garnish.DisclosureMenu`
              // moves its open content elsewhere in the document), so
              // traversing from it — rather than from the clicked item —
              // works for either action-menu shape.
              $component
                .closest('.componentselect')
                .data('componentSelect')
                .moveComponentForward($component);
            },
            attributes: {
              'data-move-forward': true,
            },
          });
          actions.push({
            icon: async () =>
              await Craft.ui.icon(
                axis === 'y'
                  ? 'arrow-down'
                  : Craft.orientation === 'ltr'
                    ? 'arrow-right'
                    : 'arrow-left'
              ),
            label:
              axis === 'y'
                ? Craft.t('app', 'Move down')
                : Craft.t('app', 'Move backward'),
            onActivate: () => {
              // See the Move-forward comment above.
              $component
                .closest('.componentselect')
                .data('componentSelect')
                .moveComponentBackward($component);
            },
            attributes: {
              'data-move-backward': true,
            },
          });
        }

        actions.push({
          icon: async () => await Craft.ui.icon('remove'),
          label: Craft.t('app', 'Remove'),
          onActivate: () => {
            // See the Move-forward comment above.
            $component
              .closest('.componentselect')
              .data('componentSelect')
              .removeComponent($component);
          },
          destructive: true,
        });

        if (this.$addBtn.length) {
          actions.push({
            icon: async () => await Craft.ui.icon('arrow-right-arrow-left'),
            label: Craft.t('app', 'Replace'),
            callback: () => {
              // See the Move-forward comment above.
              const componentSelect = $component
                .closest('.componentselect')
                .data('componentSelect');
              const menu = componentSelect.$addBtn
                .disclosureMenu()
                .data('disclosureMenu');
              menu.$alignmentElement = $component;
              componentSelect.$replacedComponent = $component;
              menu.show();
            },
          });
        }

        return actions;
      },

      /**
       * Resolves the chip's action menu, in whichever shape it's in.
       *
       * For the legacy disclosure-menu shape (old `div.chip`, or a
       * `[data-disclosure-trigger]` a plugin still renders into the suffix
       * slot), this returns the real `Garnish.DisclosureMenu` instance.
       *
       * For the modern self-booting `<craft-action-menu>` (what
       * `ElementHtml::componentActionMenu()` renders now), there's no
       * `Garnish.DisclosureMenu` to return — this returns a minimal shim
       * instead, covering what this class actually relies on:
       *
       * - `$container`: the `[slot="content"]` node, for
       *   `[data-edit-action]`/`[data-move-forward]`/`[data-move-backward]`
       *   lookups.
       * - `hideItem(el)`: functional — sets the modern `hidden` attribute
       *   (the same consumer-owned-visibility channel used elsewhere), since
       *   `EntryTypeSelectInput` calls it synchronously to hide the edit
       *   action.
       * - `on()`/`off()`/`toggleItem()`: no-ops. There's no real "show" event
       *   to hook (`craft-action-menu` doesn't fire a Garnish-style `show`),
       *   so the move-item visibility toggling in `addComponentInternal()`
       *   simply never runs — the move items just stay visible. Move actions
       *   aren't part of the new `<craft-component-select>` at all; this only
       *   affects legacy-path (`jsClass`) selects using the modern chip
       *   markup.
       */
      getDisclosureMenu: function ($component) {
        const $trigger = $component
          .find(
            '> .chip-content > .chip-actions .action-btn, [slot="suffix"] [data-disclosure-trigger]'
          )
          .first();

        if ($trigger.length) {
          return $trigger.disclosureMenu().data('disclosureMenu');
        }

        const actionMenu = $component
          .find('[slot="suffix"] craft-action-menu')
          .get(0);
        if (!actionMenu) {
          return null;
        }

        let $content = $(actionMenu).children('[slot="content"]').first();
        if (!$content.length) {
          $content = $(actionMenu);
        }

        return {
          $container: $content,
          on: () => {},
          off: () => {},
          toggleItem: () => {},
          hideItem: (el) => {
            $(el).attr('hidden', '');
          },
        };
      },

      onChange() {
        this.componentSelect?.resetItemOrder();
        this.$components = $().add(this.$components);

        this.updateButtons();

        if (this._initialized) {
          this.trigger('change');
        }
      },

      moveComponentForward($element) {
        const $li = $element.closest('li');
        const $prev = $li.prev();
        if ($prev.length) {
          $li.insertBefore($prev);
          this.onChange();
        }
      },

      moveComponentBackward($element) {
        const $li = $element.closest('li');
        const $next = $li.next();
        if ($next.length) {
          $li.insertAfter($next);
          this.onChange();
        }
      },

      removeComponents: function ($components) {
        if (this.settings.selectable) {
          this.componentSelect.removeItems($components);
        }

        // Disable the hidden input in case the form is submitted before this component gets removed from the DOM
        $components.children('input').prop('disabled', true);

        for (let i = 0; i < $components.length; i++) {
          this.showOption($components.eq(i).data('id'));
        }

        // Move the focus to the next component in the list, if there is one
        let $nextComponent;
        if (this.settings.selectable) {
          const lastComponentIndex = this.$components.index($components.last());
          $nextComponent = this.$components.eq(lastComponentIndex + 1);
        }
        if ($nextComponent.length) {
          $nextComponent.focus();
        } else {
          this.focusNextLogicalElement();
        }

        this.$components = this.$components.not($components);
        this.onChange();
      },

      removeComponent: function ($component, animate = true, callback = null) {
        if (typeof animate == 'function') {
          callback = animate;
          animate = true;
        }

        // Remove any inputs from the form data
        $('[name]', $component).removeAttr('name');
        this.removeComponents($component);

        const afterRemove = () => {
          $component.parent('li').remove();
          if (callback) {
            callback();
          }
        };

        if (animate) {
          this.animateComponentAway($component, afterRemove);
        } else {
          afterRemove();
        }
      },

      animateComponentAway: function ($component, callback) {
        $component.css('z-index', 0);

        var animateCss = {
          opacity: -1,
        };
        animateCss['margin-' + Craft.left] = -(
          $component.outerWidth() +
          parseInt($component.css('margin-' + Craft.right))
        );

        animateCss['margin-bottom'] = -(
          $component.outerHeight() + parseInt($component.css('margin-bottom'))
        );

        $component.velocity(
          animateCss,
          Craft.ComponentSelectInput.REMOVE_FX_DURATION,
          () => {
            if (callback) {
              callback();
            }
          }
        );
      },

      getSelectedComponentIds() {
        const ids = [];
        for (let i = 0; i < this.$components.length; i++) {
          ids.push(this.$components.eq(i).data('id'));
        }
        return ids;
      },

      async addComponent(type, id, addToMenu = false) {
        const $replacedComponent = this.$replacedComponent;
        const disclosureMenu = this.$addBtn.length
          ? this.$addBtn.disclosureMenu().data('disclosureMenu')
          : null;

        const {data} = await Craft.sendActionRequest(
          'POST',
          'app/render-components',
          {
            data: {
              components: [
                {
                  type,
                  id,
                  instances: [this.renderSettings(id)],
                },
              ],
              withMenuItems: addToMenu,
              menuId: disclosureMenu?.$container.attr('id'),
            },
          }
        );

        const $component = $(data.components[type][id][0]);

        if ($replacedComponent && this.$components.is($replacedComponent)) {
          // Put the new chip in the replaced chip's place
          this.insertComponent($component);
          $component
            .closest('li')
            .insertAfter($replacedComponent.closest('li'));
          this.removeComponent($replacedComponent, false);
        } else {
          if (!this.canAddMoreComponents()) {
            this.removeComponent(this.getComponents().last(), false);
          }
          this.insertComponent($component);
        }

        this.addComponents($component);
        let $item = $component;

        if (addToMenu && disclosureMenu) {
          const $menuItem = $(data.menuItems[type][id]);
          disclosureMenu.addItem($menuItem);
          disclosureMenu.hideItem($menuItem.children()[0]);
          $item = $menuItem;
          $menuItem.find('button').on('activate', () => {
            this.addComponent(type, id);
          });
        }

        await Craft.appendHeadHtml(data.headHtml);
        await Craft.appendBodyHtml(data.bodyHtml);

        if ($item) {
          // Initialize the chip's UI elements (its action menu's
          // disclosure trigger, info icons, …). Chips rendered with the
          // page get this from the global boot pass; fetched chips don't.
          Craft.initUiElements($item);
        }
      },

      insertComponent: function ($component) {
        $('<li/>').append($component).appendTo(this.$list);
      },

      renderSettings: function (id) {
        return {
          showActionMenu: this.settings.showActionMenus,
          showHandle: this.settings.showHandles,
          showDescription: this.settings.showDescription,
          inputName: this.settings.name,
          hyperlink: this.settings.hyperlinks,
        };
      },

      destroy: function () {
        this.componentSelect?.destroy();
        this.componentSort?.destroy();
        delete this.componentSelect;
        delete this.componentSort;
        this.getOptions().off('activate');
        if (this._handleMenuHide) {
          this.$addBtn.data('disclosureMenu').off('hide', this._handleMenuHide);
        }
        this.$createBtn.off('activate');
        this.base();
      },
    },
    {
      REMOVE_FX_DURATION: 200,
      defaults: {
        id: null,
        name: null,
        limit: null,
        showHandles: false,
        showDescription: false,
        sortable: true,
        selectable: true,
        showActionMenus: true,
        hyperlinks: false,
        createAction: null,
        addItemsToActionMenus: true,
      },
    }
  );
})();
