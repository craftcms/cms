/** global: Craft */
/** global: Garnish */
/**
 * Element Editor Slideout
 */
Craft.ElementEditorSlideout = Craft.CpScreenSlideout.extend(
  {
    $element: null,
    elementEditor: null,
    _updating: false,
    _submitting: false,

    init: function (element, settings) {
      this.$element = $(element);

      settings = Object.assign(
        {},
        Craft.ElementEditorSlideout.defaults,
        settings,
        {
          showHeader: true,
          prevalidate: this.$element.parents('.prevalidate').length > 0,
        }
      );
      this.base('elements/edit', settings);

      this.on('load', () => {
        this.elementEditor = new Craft.ElementEditor(
          this.$container,
          Object.assign(
            {
              namespace: this.namespace,
              $contentContainer: this.$content,
              $sidebar: this.$sidebar,
              $actionBtn: this.$actionBtn,
              $spinnerContainer: this.$toolbar,
              updateTabs: (tabs) => {
                this.updateTabs(tabs);
              },
              getTabManager: () => this.tabManager,
              handleSubmitResponse: (response) => {
                this.handleSubmitResponse(response);
              },
              handleSubmitError: (error) => {
                this.handleSubmitError(error);
              },
            },
            this.$container.data('elementEditorSettings')
          )
        );

        // if it's supposed to be static, e.g. it's a revision,
        // don't show the save button and change wording on the cancel one
        if (this.elementEditor.settings.isStatic) {
          this.$saveBtn.remove();
          this.$cancelBtn[0].innerText = Craft.t('app', 'Close');
        }

        this.elementEditor.on('beforeSubmit', () => {
          if (this.settings.saveParams) {
            Object.keys(this.settings.saveParams).forEach((name) => {
              $('<input/>', {
                class: 'hidden',
                name: this.elementEditor.namespaceInputName(name),
                value: this.settings.saveParams[name],
              }).appendTo(this.$container);
            });
          }
          this.showSubmitSpinner();
        });
        this.elementEditor.on('afterSubmit', () => {
          this.hideSubmitSpinner();
        });
      });

      // Closed slideouts aren't reopened, so destroy them, or they'll keep
      // polling for activity and reloading on broadcast messages
      this.on('close', () => {
        // Let other close handlers run first
        setTimeout(() => {
          this._destroyIfClosed();
        });
      });

      this.on('submit', (ev) => {
        if (Craft.broadcaster) {
          Craft.broadcaster.postMessage({
            event: 'saveElement',
            id: ev.response.data.element.id,
          });
        }

        // Pass the response data off to onSaveElement() for backwards compatibility
        if (this.settings.onSaveElement) {
          const data = Object.assign(
            {},
            ev.response.data,
            ev.response.data.element
          );
          delete data.element;
          delete data.modelName;
          delete data.message;
          this.settings.onSaveElement(data);
        }

        // Refresh Live Preview
        Craft.Preview.refresh();
      });
    },

    getParams: function () {
      const params = {};

      if (this.settings.elementType) {
        params.elementType = this.settings.elementType;
      }

      if (this.settings.elementId) {
        params.elementId = this.settings.elementId;
      } else if (this.$element?.data('id')) {
        params.elementId = this.$element.data('id');
      }

      if (this.settings.draftId !== null) {
        params.draftId = this.settings.draftId || null; // could be false
      } else if (this.$element?.data('draft-id')) {
        params.draftId = this.$element.data('draft-id');
      } else if (this.settings.revisionId !== null) {
        params.revisionId = this.settings.revisionId || null; // could be false
      } else if (this.$element?.data('revision-id')) {
        params.revisionId = this.$element.data('revision-id');
      }

      if (this.settings.fieldId !== null) {
        params.fieldId = this.settings.fieldId || null; // could be false
      } else if (this.$element?.data('field-id')) {
        params.fieldId = this.$element.data('field-id');
      }

      if (this.settings.ownerId !== null) {
        params.ownerId = this.settings.ownerId || null; // could be false
      } else if (this.$element?.data('owner-id')) {
        params.ownerId = this.$element.data('owner-id');
      }

      if (this.settings.siteId) {
        params.siteId = this.settings.siteId;
      } else if (this.$element?.data('site-id')) {
        params.siteId = this.$element.data('site-id');
      }

      if (this.settings.prevalidate) {
        params.prevalidate = 1;
      }

      return params;
    },

    reload: function () {
      this.elementEditor?.destroy();
      delete this.elementEditor;
      this.base();
    },

    /**
     * Reloads the slideout for the element in a different site.
     *
     * @param {number} siteId
     * @returns {Promise}
     */
    switchSite: async function (siteId) {
      if (siteId == this.settings.siteId) {
        return;
      }

      if (this.elementEditor) {
        if (
          this.elementEditor.settings.canCreateDrafts &&
          this.elementEditor.enableAutosave
        ) {
          // Make sure any pending changes have been saved to the draft
          await this.elementEditor.checkForm();
        } else if (
          this.isDirty() &&
          !confirm(
            Craft.t(
              'app',
              'Are you sure you want to switch sites? Any changes will be lost.'
            )
          )
        ) {
          return;
        }
      }

      // Keep the sidebar open, so the site change is visible
      if (this.showingSidebar) {
        this.once('load', () => {
          this.showSidebar(false);
        });
      }

      this.settings.siteId = siteId;
      this.reload();
    },

    update: function (data) {
      this._updating = true;
      return this.base(data).finally(() => {
        this._updating = false;
        this._destroyIfClosed();
      });
    },

    handleSubmit: async function (ev) {
      this._submitting = true;
      try {
        if (
          ev.type !== 'submit' &&
          this.elementEditor.settings.canCreateDrafts
        ) {
          // first, we have to save the draft and then fully save;
          // otherwise we'll have tab error indicator issues;
          await this.elementEditor.saveDraft();
        }

        ev.preventDefault();
        ev.stopPropagation();
        ev.stopImmediatePropagation();

        this.showSubmitSpinner();
        await this.settings.onBeforeSubmit();
        this.elementEditor.handleSubmit(ev);
        this.hideSubmitSpinner();
      } finally {
        this._submitting = false;
        this._destroyIfClosed();
      }
    },

    handleSubmitError: function (e) {
      this.base(e);

      // update the `error` class in nested cards
      if (e?.response?.data?.invalidNestedElementIds) {
        const $cardsAndChips = this.$content
          .find('.element.card, .element.chip')
          .removeClass('error');
        $cardsAndChips
          .find('craft-element-label > span[data-icon="triangle-exclamation"]')
          .remove();
        if (e.response.data.invalidNestedElementIds.length) {
          const $errorCardsAndChips = $cardsAndChips
            .filter(
              e.response.data.invalidNestedElementIds
                .map((id) => `[data-id=${id}]`)
                .join(',')
            )
            .addClass('error');
          for (let i = 0; i < $errorCardsAndChips.length; i++) {
            const $label = $errorCardsAndChips
              .eq(i)
              .find('craft-element-label');
            $('<span/>', {
              'data-icon': 'triangle-exclamation',
              'aria-label': Craft.t('app', 'Error'),
              role: 'img',
            }).appendTo($label);
          }
        }
      }
    },

    _destroyIfClosed: function () {
      // Loads and submissions call this again once they finish
      if (
        this.isOpen ||
        !this.$container ||
        this._updating ||
        this._submitting
      ) {
        return;
      }

      const queue = this.elementEditor?.queue;
      if (queue?.running) {
        queue.once('afterRun', () => {
          this._destroyIfClosed();
        });
        return;
      }

      this.destroy();
    },

    destroy: function () {
      this.elementEditor?.destroy();
      delete this.elementEditor;
      this.base();
    },
  },
  {
    defaults: {
      elementId: null,
      draftId: null,
      revisionId: null,
      fieldId: null,
      ownerId: null,
      elementType: null,
      siteId: null,
      prevalidate: false,
      saveParams: null,
      onSaveElement: null,
      validators: [],
      expandData: [],
      isStatic: false,
      onBeforeSubmit: async () => {},
    },
  }
);
