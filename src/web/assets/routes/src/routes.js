import './routes.scss';

(function ($) {
  /** global: Craft */
  /** global: Garnish */
  var Routes = Garnish.Base.extend({
    tokens: null,
    routes: null,
    $container: null,
    $addRouteBtn: null,
    sorter: null,

    init: function () {
      this.tokens = {};
      this.routes = [];
      this.$container = $('#routes');

      var $routes = this.getRoutes();

      for (var i = 0; i < $routes.length; i++) {
        var route = new Route($routes[i]);
        this.routes.push(route);
      }

      if (Craft.hasMousePointerEvents()) {
        this.sorter = new Garnish.DragSort($routes, {
          handle: '.move',
          axis: Garnish.Y_AXIS,
          onSortChange: this.updateRouteOrder.bind(this),
        });
      } else {
        $('#routes .move').hide();
      }

      this.$addRouteBtn = $('#add-route-btn');

      this.addListener(this.$addRouteBtn, 'click', 'addRoute');
      this.updateActionBtns();
    },

    getRoutes: function () {
      return this.$container.children('.route');
    },

    // The action menu only has move actions, so hide it when there's nothing to move
    updateActionBtns: function () {
      const $routes = this.getRoutes();
      $routes
        .find('> .actions > .action-btn')
        .toggleClass('hidden', $routes.length < 2);
    },

    updateRouteOrder: function () {
      const $routes = this.getRoutes();
      const data = {
        routeUids: [],
      };

      for (let i = 0; i < $routes.length; i++) {
        data.routeUids.push($($routes[i]).attr('data-uid'));
      }

      Craft.sendActionRequest('POST', 'routes/update-route-order', {data})
        .then(() => {
          Craft.cp.displaySuccess(Craft.t('app', 'New route order saved.'));
        })
        .catch(() => {
          Craft.cp.displayError(
            Craft.t('app', 'Couldn’t save new route order.')
          );
        });
    },

    addRoute: function () {
      new RouteSettingsModal(null, {
        triggerElement: this.$addRouteBtn,
      });
    },
  });

  var Route = Garnish.Base.extend({
    $container: null,
    uid: null,
    siteUid: null,
    $siteLabel: null,
    $uri: null,
    $template: null,
    modal: null,
    $actionMenu: null,
    actionDisclosure: null,
    $actionMenuOptions: null,

    init: function (container) {
      this.$container = $(container);
      this.uid = this.$container.data('uid');
      this.siteUid = this.$container.data('site-uid');
      this.$siteLabel = this.$container.find('.site:first');
      this.$uri = this.$container.find('.uri:first');
      this.$template = this.$container.find('.template:first');

      if (Craft.allowAdminChanges) {
        this.addListener(this.$container, 'click', 'edit');
      }

      const $actionMenuBtn = this.$container.find('> .actions > .action-btn');
      const actionDisclosure =
        $actionMenuBtn.data('disclosureMenu') ||
        new Garnish.DisclosureMenu($actionMenuBtn);

      this.$actionMenu = actionDisclosure.$container;
      this.actionDisclosure = actionDisclosure;

      actionDisclosure.on('show', () => {
        this.$container.addClass('active');
        const hideActions = [];

        if (!this.$container.prev('.route').length) {
          hideActions.push('moveUp');
        }

        if (!this.$container.next('.route').length) {
          hideActions.push('moveDown');
        }

        const $buttons = this.$actionMenu.find('button[data-action]');
        const $hideButtons = hideActions.length
          ? $buttons.filter(
              hideActions.map((a) => `[data-action=${a}]`).join(',')
            )
          : $();

        const disclosureMenu = this.$actionMenu.data('disclosureMenu');
        $hideButtons.each((i, button) => {
          disclosureMenu.hideItem(button);
        });
        $buttons.not($hideButtons).each((i, button) => {
          disclosureMenu.showItem(button);
        });
      });

      actionDisclosure.on('hide', () => {
        this.$container.removeClass('active');
      });

      this.$actionMenuOptions = this.$actionMenu.find('button[data-action]');

      this.addListener(
        this.$actionMenuOptions,
        'activate',
        this.handleActionClick
      );
    },

    edit: function () {
      if (!this.modal) {
        this.modal = new RouteSettingsModal(this, {
          triggerElement: this.$container.find('.edit-btn'),
        });
      } else {
        this.modal.show();
      }
    },

    moveUp: function () {
      let $prev = this.$container.prev('.route');
      if ($prev.length) {
        this.$container.insertBefore($prev);
        Craft.routes.updateRouteOrder();
      }
    },

    moveDown: function () {
      let $next = this.$container.next('.route');
      if ($next.length) {
        this.$container.insertAfter($next);
        Craft.routes.updateRouteOrder();
      }
    },

    updateHtmlFromModal: function () {
      var i;

      if (Craft.isMultiSite) {
        if (this.siteUid) {
          for (i = 0; i < Craft.sites.length; i++) {
            if (Craft.sites[i].uid == this.siteUid) {
              this.$siteLabel.text(Craft.sites[i].name);
              break;
            }
          }
        } else {
          this.$siteLabel.text(Craft.t('app', 'Global'));
        }
      }

      var uriHtml = '';

      for (i = 0; i < this.modal.uriInput.elements.length; i++) {
        var $elem = this.modal.uriInput.elements[i];

        if (this.modal.uriInput.isText($elem)) {
          uriHtml += Craft.escapeHtml($elem.val());
        } else {
          uriHtml += $elem.prop('outerHTML');
        }
      }

      this.$uri.html(uriHtml);
      this.$template.text(this.modal.$templateInput.val());
    },

    handleActionClick: function (event) {
      event.preventDefault();
      this.onActionSelect(event.target);
    },

    onActionSelect: function (option) {
      const $option = $(option);

      switch ($option.data('action')) {
        case 'moveUp': {
          this.moveUp();
          break;
        }

        case 'moveDown': {
          this.moveDown();
          break;
        }
      }

      this.actionDisclosure?.hide();
    },
  });

  var RouteSettingsModal = Garnish.Modal.extend({
    route: null,
    $heading: null,
    $uriInput: null,
    $uriErrors: null,
    uriElements: null,
    $templateInput: null,
    $saveBtn: null,
    $cancelBtn: null,
    $spinner: null,
    $deleteBtn: null,
    loading: false,

    init: function (route, settings) {
      this.route = route;

      var tokenHtml = '<h4>' + Craft.t('app', 'Add a token') + '</h4>';

      for (var name in Craft.routes.tokens) {
        if (!Craft.routes.tokens.hasOwnProperty(name)) {
          continue;
        }

        var pattern = Craft.routes.tokens[name];
        tokenHtml +=
          '<div class="token" data-name="' +
          name +
          '" data-value="' +
          pattern +
          '"><span>' +
          name +
          '</span></div>';
      }

      var containerHtml =
        '<form class="modal fitted route-settings" accept-charset="UTF-8">' +
        '<div class="header">' +
        '<h1></h1>' +
        '</div>' + // .header
        '<div class="body">' +
        '<div class="uri-field field">' +
        '<div class="heading">' +
        '<label for="uri">' +
        Craft.t('app', 'If the URI looks like this') +
        ':</label>' +
        '</div>' + // .heading
        '<div class="input">';

      if (Craft.isMultiSite) {
        containerHtml += '<div class="flex">' + '<div class="flex-grow">';
      }

      containerHtml += '<div id="uri" class="text uri ltr"></div>';

      var i;

      if (Craft.isMultiSite) {
        containerHtml +=
          '</div>' + // .flex-grow
          '<div class="select">' +
          '<select class="site">' +
          '<option value="">' +
          Craft.t('app', 'Global') +
          '</option>';

        for (i = 0; i < Craft.sites.length; i++) {
          var siteInfo = Craft.sites[i];
          containerHtml +=
            '<option value="' +
            siteInfo.uid +
            '">' +
            Craft.escapeHtml(siteInfo.name) +
            '</option>';
        }

        containerHtml +=
          '</select>' +
          '</div>' + // .select
          '</div>'; // .flex
      }

      containerHtml +=
        '</div>' + // .input
        '<div class="uri-tokens">' +
        tokenHtml +
        '</div>' + // .uri-tokens
        '</div>' + // .uri-field
        '<div class="template-field field">' +
        '<div class="heading">' +
        '<label for="template">' +
        Craft.t('app', 'Load this template') +
        ':</label>' +
        '</div>' + // .heading
        '<div class="input">' +
        '<input id="template" type="text" class="text fullwidth template ltr">' +
        '</div>' + // .input
        '</div>' + // .template-field
        '</div>' + // .body
        '<div class="footer">' +
        '<div class="buttons right last">' +
        '<button type="button" class="btn cancel">' +
        Craft.t('app', 'Cancel') +
        '</button>' +
        '<button type="submit" class="btn submit">' +
        Craft.t('app', 'Save') +
        '</button>' +
        '<div class="spinner" style="display: none;"></div>' +
        '</div>' +
        '<button type="button" class="delete btn chromeless">' +
        Craft.t('app', 'Delete') +
        '</button>' +
        '</div>' +
        '</form>';

      var $container = $(containerHtml).appendTo(Garnish.$bod);

      // Find the other elements
      this.$heading = $container.find('h1:first');
      this.$siteInput = $container.find('.site:first');
      this.$uriInput = $container.find('.uri:first');
      this.$templateInput = $container.find('.template:first');
      this.$saveBtn = $container.find('.submit:first');
      this.$cancelBtn = $container.find('.cancel:first');
      this.$spinner = $container.find('.spinner:first');
      this.$deleteBtn = $container.find('.delete:first');

      // Hide the Delete button for new routes
      if (!this.route) {
        this.$deleteBtn.hide();
      }

      // Initialize the uri input
      this.uriInput = new Garnish.MixedInput(this.$uriInput, {
        dir: 'ltr',
      });

      // Set the heading
      if (this.route) {
        this.$heading.html(Craft.t('app', 'Edit Route'));
      } else {
        this.$heading.html(Craft.t('app', 'Create a new route'));
      }

      if (this.route) {
        // Set the site
        this.$siteInput.val(this.route.siteUid);

        // Set the initial uri value
        var uriNodes = this.route.$uri.prop('childNodes');

        for (i = 0; i < uriNodes.length; i++) {
          var node = uriNodes[i];

          if (Garnish.isTextNode(node)) {
            var text = this.uriInput.addTextElement(undefined, false);
            text.setVal(node.nodeValue);
          } else {
            this.addUriVar(node);
          }
        }

        // Set the initial Template value
        var templateVal = this.route.$template.text();
        this.$templateInput.val(templateVal);
      }

      this.base($container, settings);

      // We must add vars on mousedown, so that text elements don't have a chance
      // to lose focus, thus losing the caret position.
      var $uriVars = this.$container.find('.uri-tokens').children('div');

      this.addListener($uriVars, 'mousedown', function (event) {
        this.addUriVar(event.currentTarget);
      });

      // Save/Cancel/Delete
      this.addListener(this.$container, 'submit', 'saveRoute');
      this.addListener(this.$cancelBtn, 'click', 'cancel');
      this.addListener(this.$deleteBtn, 'click', 'deleteRoute');
    },

    addUriVar: function (elem) {
      var $uriVar = $(elem).clone().attr('tabindex', '0');
      this.uriInput.addElement($uriVar);

      this.addListener($uriVar, 'keydown', function (event) {
        switch (event.keyCode) {
          case Garnish.LEFT_KEY: {
            event.preventDefault();
            // Select the first/previous element
            setTimeout(() => {
              if (Garnish.isCtrlKeyPressed(event)) {
                this.uriInput.focusStart();
              } else {
                this.uriInput.focusPreviousElement($uriVar);
              }
            }, 1);

            break;
          }
          case Garnish.RIGHT_KEY: {
            event.preventDefault();
            // Select the last/next element
            setTimeout(() => {
              if (Garnish.isCtrlKeyPressed(event)) {
                this.uriInput.focusEnd();
              } else {
                this.uriInput.focusNextElement($uriVar);
              }
            }, 1);

            break;
          }
          case Garnish.BACKSPACE_KEY:
          case Garnish.DELETE_KEY: {
            // Delete this element
            setTimeout(() => {
              this.uriInput.removeElement($uriVar);
            }, 1);

            event.preventDefault();
          }
        }
      });
    },

    show: function () {
      if (this.route) {
        this.$heading.html(Craft.t('app', 'Edit Route'));
        this.$deleteBtn.show();
      }

      this.base();
    },

    saveRoute: async function (event) {
      event.preventDefault();

      if (this.loading) {
        return;
      }

      this.$container.find('.uri-field .input').removeClass('errors');
      if (this.$uriErrors) {
        this.$uriErrors.remove();
        this.$uriErrors = null;
      }

      const data = {
        siteUid: this.$siteInput.val(),
        uriParts: [],
      };

      if (this.route) {
        data.routeUid = this.route.uid;
      }

      for (let i = 0; i < this.uriInput.elements.length; i++) {
        const $elem = this.uriInput.elements[i];

        if (this.uriInput.isText($elem)) {
          let val = $elem.val();

          if (i === 0) {
            // Remove any leading slashes
            val = Craft.ltrim(val, '/');

            // Make sure the first element isn’t using the action/control panel trigger
            if (val.startsWith(`${Craft.actionTrigger}/`)) {
              this.addUriError(
                Craft.t(
                  'app',
                  'The URI can’t begin with the {setting} config setting.',
                  {
                    setting: 'actionTrigger',
                  }
                )
              );
              return;
            } else if (
              Craft.cpTrigger &&
              val.startsWith(`${Craft.cpTrigger}/`)
            ) {
              this.addUriError(
                Craft.t(
                  'app',
                  'The URI can’t begin with the {setting} config setting.',
                  {
                    setting: 'cpTrigger',
                  }
                )
              );
              return;
            }
          }

          data.uriParts.push(val);
        } else {
          data.uriParts.push([
            $elem.attr('data-name'),
            $elem.attr('data-value'),
          ]);
        }
      }

      data.template = this.$templateInput.val();

      this.loading = true;
      this.$saveBtn.addClass('active');
      this.$spinner.show();

      let response;

      try {
        response = await Craft.sendActionRequest('POST', 'routes/save-route', {
          data,
        });
      } catch (e) {
        Craft.cp.displayError(Craft.t('app', 'Couldn’t save route.'));
      } finally {
        this.$saveBtn.removeClass('active');
        this.$spinner.hide();
        this.loading = false;
      }

      // Is this a new route?
      if (!this.route) {
        let routeHtml =
          '<div class="route" data-uid="' +
          response.data.routeUid +
          '"' +
          (response.data.siteUid
            ? ' data-site-uid="' + response.data.siteUid + '"'
            : '') +
          '>' +
          '<div class="uri-container">';

        if (Craft.isMultiSite) {
          routeHtml += '<span class="site"></span>';
        }

        const icon = await Craft.ui.icon('edit');
        routeHtml +=
          '<span class="uri" dir="ltr"></span>' +
          '</div>' +
          '<div class="template" dir="ltr"></div>' +
          '<div class="actions">' +
          `<button class="chromeless small edit-btn" title="${Craft.t(
            'app',
            'Edit'
          )}" aria-label="${Craft.t('app', 'Edit')}" role="none">` +
          '<div class="inline-flex">' +
          '<div class="cp-icon">' +
          $(icon).html() +
          '</div>' +
          '</div>' +
          '</button>' +
          '</div>' +
          '</div>';

        var $route = $(routeHtml);

        $route.appendTo('#routes');

        this.addNewRouteActions($route);

        this.route = new Route($route);
        this.route.modal = this;

        Craft.routes.sorter?.addItems($route);
        Craft.routes.updateActionBtns();

        // Was this the first one?
        if (Craft.routes.sorter?.$items.length === 1) {
          $('#noroutes').addClass('hidden');
        }
      }

      this.route.siteUid = response.data.siteUid;
      this.route.updateHtmlFromModal();
      this.hide();

      Craft.cp.displaySuccess(Craft.t('app', 'Route saved.'));
    },

    addNewRouteActions: function ($route) {
      let $actionsContainer = $route.find('.actions');

      Craft.ui
        .createButton({
          class: 'chromeless small edit-btn',
          icon: 'edit',
        })
        .attr({
          title: Craft.t('app', 'Edit'),
          'aria-label': Craft.t('app', 'Edit'),
          role: 'none',
        })
        .appendTo($actionsContainer);
      $(' ').appendTo($actionsContainer);

      const menuId = `menu-${Math.floor(Math.random() * 1000000)}`;
      const $menuButton = Craft.ui
        .createButton({
          class: 'menubtn action-btn small',
          controls: menuId,
          ariaLabel: Craft.t('app', 'Actions'),
        })
        .attr({
          'data-disclosure-trigger': 'true',
          title: Craft.t('app', 'Actions'),
        })
        .appendTo($actionsContainer);
      $('<div/>', {
        id: menuId,
        class: 'menu menu--disclosure',
      }).appendTo($actionsContainer);

      const disclosureMenu = $menuButton
        .disclosureMenu()
        .data('disclosureMenu');

      disclosureMenu.addItem({
        icon: async () => await Craft.ui.icon('arrow-up'),
        label: Craft.t('app', 'Move up'),
        onActivate: () => {
          this.route.moveUp();
        },
        attributes: {
          'data-action': 'moveUp',
        },
      });

      disclosureMenu.addItem({
        icon: async () => await Craft.ui.icon('arrow-down'),
        label: Craft.t('app', 'Move down'),
        onActivate: () => {
          this.route.moveDown();
        },
        attributes: {
          'data-action': 'moveDown',
        },
      });

      $('<a />', {
        class: 'move icon',
        title: Craft.t('app', 'Reorder'),
        'aria-label': Craft.t('app', 'Reorder'),
        tabindex: '-1',
      }).appendTo($actionsContainer);
    },

    addUriError: function (error) {
      this.$container.find('.uri-field .input').addClass('errors');
      if (this.$uriErrors) {
        Craft.ui.addErrorsToList(this.$uriErrors, [error]);
      } else {
        this.$uriErrors = Craft.ui.createErrorList([error]);
        this.$uriErrors.insertAfter(this.$container.find('.uri-field .input'));
      }
    },

    cancel: function () {
      this.hide();

      if (this.route) {
        this.route.modal = null;
      }
    },

    deleteRoute: async function () {
      const result = await Craft.DeletionBlockersModal.confirm(
        'route',
        this.route.uid
      );
      if (!result) {
        return;
      }

      if (
        result.confirmed ||
        confirm(Craft.t('app', 'Are you sure you want to delete this route?'))
      ) {
        Craft.sendActionRequest('POST', 'routes/delete-route', {
          data: {routeUid: this.route.uid},
        }).then((response) => {
          Craft.cp.displaySuccess(Craft.t('app', 'Route deleted.'));
        });

        Craft.routes.sorter?.removeItems(this.route.$container);
        this.route.$container.remove();
        Craft.routes.updateActionBtns();
        this.$triggerElement = Craft.routes.$addRouteBtn;
        this.hide();

        // Was this the last one?
        if (Craft.routes.sorter?.$items.length === 0) {
          $('#noroutes').removeClass('hidden');
        }
      }
    },
  });

  Craft.routes = new Routes();
})(jQuery);
