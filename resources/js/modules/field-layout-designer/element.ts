import {Base, hasAttr} from '@craftcms/garnish';
import {openLayoutComponentSettings} from './settings-slideout';
import {
  firstFocusableInSiblings,
  fldElementData,
  htmlToElement,
} from './support';
import type {Tab} from './tab';
import {type ActionMenuItem, t} from '@craftcms/ui';
import type {UiValues} from '@/modules/ui/types';
import {uuid} from '@/common/craft/strings';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {showError} from '@/modules/messages/messages';
import '@craftcms/ui/components/slide-picker-button/slide-picker-button';

/**
 * A single layout element (field or UI element) within a {@link Tab}. Native DOM
 * port of the legacy `Craft.FieldLayoutDesigner.Element`. The action menu uses the
 * `craft-action-menu` web component.
 */
export class Element extends Base {
  tab: Tab;
  $container: any = null;
  $actionBtn: any = null;

  uid: any = null;
  isMandatory = false;
  isMultiInstance: any = null;
  isField = false;
  attribute: any = null;
  requirable = false;
  sensitive = false;
  thumbable = false;
  hasCustomWidth = false;
  hasSettings = false;
  defaultHandle: any = null;
  fieldId: any = null;

  constructor(tab: Tab, $container: any) {
    super();
    this.tab = tab;
    this.$container = $container;
    this.uid = $container.dataset.uid;
    this.fieldId = $container.dataset.id;

    // New element?
    const isNew = !this.uid;
    if (isNew) {
      this.uid = uuid();
      this.config = Object.assign(JSON.parse($container.dataset.config), {
        uid: this.uid,
      });
    }

    this.initUi();

    if (isNew && this.isField) {
      // Find a unique handle
      let handle = this.defaultHandle;
      let i = 1;
      while (this.tab.designer.hasHandle(handle)) {
        i++;
        handle = this.defaultHandle + i;
      }
      if (handle !== this.defaultHandle) {
        this.config = Object.assign({}, this.config, {handle: handle});
        const $label = $container.querySelector('.fld-attribute-label');
        if ($label) {
          $label.textContent = handle;
        }
      }
      this.tab.designer.refreshSelectedFields();
    }

    // cleanup
    $container.removeAttribute('data-keywords');
  }

  initUi(): void {
    fldElementData.set(this.$container, this);

    this.isMandatory = hasAttr(this.$container, 'data-mandatory');
    this.isField = this.$container.classList.contains('fld-field');
    this.isMultiInstance = hasAttr(this.$container, 'data-is-multi-instance');

    if (this.isField) {
      this.requirable = hasAttr(this.$container, 'data-requirable');
      this.sensitive = hasAttr(this.$container, 'data-sensitive');
      this.thumbable = hasAttr(this.$container, 'data-thumbable');
      this.attribute = this.$container.dataset.attribute;
      this.defaultHandle = this.$container.dataset.defaultHandle;
    }

    this.hasCustomWidth =
      this.tab.designer.settings!.customizableUi &&
      hasAttr(this.$container, 'data-has-custom-width');

    if (this.hasCustomWidth) {
      const widthSlider = document.createElement('craft-slide-picker-button');
      widthSlider.sliderLabel = t('Width');
      // Describes the width button by its field, "Body", to tell the width
      // buttons apart. Settings that rename the field rebuild the element,
      // which runs this again.
      widthSlider.itemLabel = this.getLabel() ?? '';
      widthSlider.valueLabel = (num) => t('{num}% width', {num});
      widthSlider.setAttribute('min', '25');
      widthSlider.setAttribute('max', '100');
      widthSlider.setAttribute('step', '25');
      widthSlider.setAttribute('value', `${this.config.width || 100}`);
      widthSlider.setAttribute('flush', 'inline-end');

      if (this.tab.designer.settings!.readOnly) {
        widthSlider.setAttribute('readonly', '');
      }

      widthSlider.addEventListener('change', () => {
        const width = widthSlider.value;
        this.updateConfig((config: any) => {
          config.width = width;
          return config;
        });
      });

      this.$container.appendChild(widthSlider);
    }

    // create the action menu
    const readOnly = !!this.tab.designer.settings!.readOnly;
    this.hasSettings = hasAttr(this.$container, 'data-has-settings');

    const menu = document.createElement('craft-action-menu');
    menu.label = t('Actions');
    // Disable the generated (default ellipsis) invoker when read-only.
    menu.disabled = readOnly;
    // Anchor the settings slideout (focus return) to the menu element, since the
    // default invoker lives inside the web component's light DOM.
    this.$actionBtn = menu;

    if (this.hasSettings && !readOnly) {
      this.addListener(this.$container, 'dblclick', () => {
        this.createSettings();
      });
    }

    // Provider function — re-evaluated each time the menu opens, so items
    // reflect the element's current state (required/optional, sibling
    // presence). Replaces the legacy `on('show')` + `toggleItem` logic.
    menu.actions = (): ActionMenuItem[] => {
      const items: ActionMenuItem[] = [];

      if (this.hasSettings && !readOnly) {
        items.push({
          label: t('Settings'),
          icon: 'gear',
          onClick: () => {
            this.createSettings();
          },
        });
      }

      // Required / optional toggle (provider recomputes on each open, so we
      // simply branch on the current `config.required`).
      if (this.requirable) {
        if (items.length) {
          items.push({type: 'hr'});
        }
        if (!this.config.required) {
          items.push({
            label: t('Make required'),
            icon: 'asterisk',
            iconColor: 'rose',
            onClick: () => {
              this.makeRequired();
            },
          });
        } else {
          items.push({
            label: t('Make optional'),
            icon: 'custom-icons/asterisk-slash',
            iconColor: 'gray',
            onClick: () => {
              this.dropRequired();
            },
          });
        }
      }

      // craft:db:scrub removes the values of fields marked sensitive, and
      // exports mask them. The mark applies to this layout only.
      if (this.isField) {
        if (items.length) {
          items.push({type: 'hr'});
        }
        items.push(
          this.sensitive
            ? {
                label: t('Unmark as sensitive data'),
                icon: 'user',
                iconColor: 'gray',
                onClick: () => {
                  void this.setSensitive(false);
                },
              }
            : {
                label: t('Mark as sensitive data'),
                icon: 'user-shield',
                iconColor: 'violet',
                onClick: () => {
                  void this.setSensitive(true);
                },
              }
        );
      }

      const prev = this.$container.previousElementSibling;
      const next = this.$container.nextElementSibling;
      const hasPrev = !!(prev && prev.matches('.fld-element'));
      const hasNext = !!(next && next.matches('.fld-element'));

      if (hasPrev || hasNext) {
        if (items.length) {
          items.push({type: 'hr'});
        }
        if (hasPrev) {
          items.push({
            label: t('Move up'),
            icon: 'arrow-up',
            onClick: () => {
              this.moveUp();
            },
          });
        }
        if (hasNext) {
          items.push({
            label: t('Move down'),
            icon: 'arrow-down',
            onClick: () => {
              this.moveDown();
            },
          });
        }
      }

      if (!this.isMandatory) {
        if (items.length) {
          items.push({type: 'hr'});
        }
        items.push({
          label: t('Remove'),
          icon: 'xmark',
          variant: 'danger',
          onClick: () => {
            this.destroy();
          },
        });
      }

      return items;
    };

    this.$container.appendChild(menu);

    // Pull the actions button's icon up against the width picker, which is
    // flush on that side too.
    if (this.hasCustomWidth) {
      void menu.updateComplete.then(() => {
        menu
          .querySelector(':scope > craft-button[slot="invoker"]')
          ?.setAttribute('flush', 'inline-start');
      });
    }
  }

  onSelect(): void {
    this.$container.setAttribute('data-uid', this.uid);

    const previewOptions = this.$container.dataset.previewOptions
      ? JSON.parse(this.$container.dataset.previewOptions)
      : null;
    if (previewOptions) {
      const cvd = this.tab.designer.cvd;
      if (cvd) {
        previewOptions.forEach((option: any) => {
          cvd.addCheckbox({
            value: option.value.replace(/\{uid}/g, this.uid),
            label: option.label,
          });
        });
        cvd.updateThumbnailsDropdown(this, 'add');
      }
    }
  }

  getLabel(): string {
    const label =
      this.$container.querySelector('.fld-element-label')?.textContent ?? '';
    return label !== '' ? label : this.$container.dataset.attribute;
  }

  private settingsRequestData() {
    return {
      uid: this.uid,
      layoutConfig: this.tab.designer.config,
      elementType: this.tab.designer.settings!.elementType,
    };
  }

  async createSettings(): Promise<void> {
    let data;
    try {
      const response = await actionClient.post(
        'fields/render-layout-component-settings',
        {
          ...this.settingsRequestData(),
          config: this.config,
        }
      );
      data = response.data;
    } catch (e: any) {
      showError(e?.response?.data?.message);
      throw e;
    }

    const requestData = () => ({
      ...this.settingsRequestData(),
      config: this.config,
    });

    await openLayoutComponentSettings(data, {
      title: this.settingsTitle(),
      triggerElement: this.$actionBtn,
      requestData,
      // The panel owns Save/Cancel and reports errors from the rejection.
      apply: (settings) => this.applyConfig(() => this.config, settings),
    });

    this.trigger('createSettings');
  }

  /** The label shown in the settings panel's title bar. */
  private settingsTitle(): string {
    return this.getLabel()
      ? t('{label} Settings', {
          label: this.getLabel(),
        })
      : t('Settings');
  }

  async makeRequired(): Promise<void> {
    await this.applyConfig((config: any) => {
      config.required = true;
      return config;
    });
  }

  async dropRequired(): Promise<void> {
    await this.applyConfig((config: any) => {
      config.required = false;
      return config;
    });
  }

  async setSensitive(sensitive: boolean): Promise<void> {
    await this.applyConfig((config: any) => {
      config.sensitive = sensitive;
      return config;
    });
  }

  moveUp(): void {
    const $prev = this.$container.previousElementSibling;
    if ($prev && $prev.matches('.fld-element')) {
      $prev.before(this.$container);
      this.updatePositionInConfig();
    }
  }

  moveDown(): void {
    const $next = this.$container.nextElementSibling;
    if ($next && $next.matches('.fld-element')) {
      $next.after(this.$container);
      this.updatePositionInConfig();
    }
  }

  async applyConfig(
    callback: (config: any) => any,
    settings: UiValues | null = null
  ): Promise<void> {
    const config = callback(this.config);
    if (config === false) {
      return;
    }

    let data;
    // The element is rebuilt, so focus within it moves to its new actions
    // button rather than falling to the page.
    const hadFocus = this.$container.contains(document.activeElement);

    try {
      const response = await actionClient.post(
        'fields/apply-layout-element-settings',
        {
          ...this.settingsRequestData(),
          config,
          settings,
        }
      );
      data = response.data;
    } catch (e: any) {
      // The settings panel renders field errors from the rejection.
      showError(e?.response?.data?.message);
      throw e;
    }

    this.config = data.config;
    const $oldContainer = this.$container;
    // Focus that moved elsewhere during the request stays where it went.
    const restoreFocus =
      hadFocus &&
      (!document.activeElement ||
        document.activeElement === document.body ||
        $oldContainer.contains(document.activeElement));
    const $newContainer = htmlToElement(data.selectorHtml);
    this.$container.replaceWith($newContainer);
    this.$container = $newContainer;
    this.initUi();

    if (restoreFocus) {
      void this.$actionBtn?.updateComplete.then(() => {
        this.$actionBtn
          .querySelector(':scope > craft-button[slot="invoker"]')
          ?.focus();
      });
    }

    if (this.tab.designer.settings!.withCardViewDesigner) {
      const cvd = this.tab.designer.cvd;
      if (cvd) {
        const previewOptions = $newContainer.dataset.previewOptions
          ? JSON.parse($newContainer.dataset.previewOptions)
          : null;
        if (previewOptions) {
          // update labels in cvd checkboxes
          previewOptions.forEach((option: any) => {
            cvd.updateCheckboxLabel(
              option.value.replace(/\{uid}/g, this.uid),
              option.label
            );
          });
        }

        // update label in the element thumbnails dropdown
        cvd.updateThumbnailsDropdownOptionLabel(this.$container);
      }
    }

    const designer = this.tab.designer;
    designer.refreshSelectedFields();
    designer.elementDrag!.removeItems($oldContainer);
    designer.elementDrag!.addItems($newContainer);

    if (this.config.providesThumbs) {
      // make sure this is the only one
      this.tab.designer.$tabContainer
        .querySelectorAll('.fld-field')
        .forEach(($field: HTMLElement) => {
          const element = fldElementData.get($field);
          if (element && element !== this && element.config.providesThumbs) {
            element.applyConfig((config: any) => {
              config.providesThumbs = false;
              return config;
            });
          }
        });
    }
  }

  async refresh(): Promise<void> {
    await this.applyConfig((config: any) => config);
  }

  get index(): number {
    const tabConfig = this.tab.config;
    if (tabConfig === undefined) {
      return -1;
    }
    return tabConfig.elements.findIndex((c: any) => c.uid === this.uid);
  }

  get config(): any {
    if (!this.uid) {
      throw 'Tab is missing its UID';
    }
    let config = this.tab.config.elements.find((c: any) => c.uid === this.uid);
    if (!config) {
      config = {
        uid: this.uid,
      };
      this.config = config;
    }
    return config;
  }

  set config(config: any) {
    const tabConfig = this.tab.config;
    const index = this.index;
    if (index !== -1) {
      tabConfig.elements[index] = config;
    } else {
      const siblings = Array.from(
        this.$container.parentElement.querySelectorAll(':scope > .fld-element')
      );
      const newIndex = siblings.indexOf(this.$container);
      tabConfig.elements.splice(newIndex, 0, config);
    }
    this.tab.config = tabConfig;
  }

  updateConfig(callback: (config: any) => any): void {
    const config = callback(this.config);
    if (config !== false) {
      this.config = config;
    }
  }

  updatePositionInConfig(): void {
    this.tab.updateConfig((config: any) => {
      const elementConfig = this.config;
      const oldIndex = this.index;
      const siblings = Array.from(
        this.$container.parentElement.querySelectorAll(':scope > .fld-element')
      );
      const newIndex = siblings.indexOf(this.$container);
      if (oldIndex !== -1) {
        config.elements.splice(oldIndex, 1);
      }
      config.elements.splice(newIndex, 0, elementConfig);
      return config;
    });
  }

  override destroy(): void {
    if (this.tab.designer.settings!.withCardViewDesigner) {
      const cvd = this.tab.designer.cvd;
      if (cvd) {
        // this needs to be called before removeCheckbox()
        cvd.updateThumbnailsDropdown(this, 'remove');

        const previewOptions = this.$container.dataset.previewOptions
          ? JSON.parse(this.$container.dataset.previewOptions)
          : null;
        if (previewOptions?.length) {
          previewOptions.forEach((option: any) => {
            cvd.removeCheckbox(option.value.replace(/\{uid}/g, this.uid));
          });
        }
      }
    }

    this.tab.updateConfig((config: any) => {
      const index = this.index;
      if (index === -1) {
        return false;
      }
      config.elements.splice(index, 1);
      return config;
    });

    // Set focus to the closest element's first focusable element
    const $focusElement = firstFocusableInSiblings(this.$container);
    if ($focusElement) {
      $focusElement.focus();
    } else {
      this.tab.$addBtn.focus();
    }

    this.tab.designer.elementDrag!.removeItems(this.$container);
    this.$container.remove();

    if (this.isField) {
      this.tab.designer.refreshSelectedFields();

      if (!this.isMultiInstance) {
        this.tab.designer.removeFieldByHandle(
          this.defaultHandle || this.attribute
        );
      }
    } else {
      // Non-field, non-multi-instance UI element — make it selectable again.
      if (!this.isMultiInstance) {
        const uiLibraryElement = this.tab.designer.$uiLibraryElements.find(
          (el: HTMLElement) =>
            el.matches(`[data-type="${this.$container.dataset.type}"]`)
        );
        if (uiLibraryElement) {
          uiLibraryElement.classList.remove('hidden');
        }
      }
    }

    super.destroy();
  }
}
