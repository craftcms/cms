import {isCancel} from '@craftcms/ui/utilities/api/http';
import type CraftCheckboxSelect from '@craftcms/ui/components/checkbox-select/checkbox-select';
import {Base} from '@craftcms/garnish';
import {cvdData} from './support';
import type {FieldLayoutDesigner} from './field-layout-designer';
import type {Element as FldElement} from './element';
import {t} from '@craftcms/ui/utilities/translate';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {showError} from '@/modules/messages/messages';
import {announce} from '@/common/announcer';

/** The owner's controls that the preview card reflects. */
const APPEARANCE_KEYS = ['name', 'color', 'icon', 'showStatusField'] as const;
type AppearanceKey = (typeof APPEARANCE_KEYS)[number];

/**
 * The card view designer (preview + thumbnail/attribute management). Native DOM
 * port of the legacy `Craft.FieldLayoutDesigner.CardViewDesigner`. jQuery
 * survives only at the `Craft.ui` seam. The attribute library is a
 * `<craft-checkbox-select>`, changed through its options API.
 */
export class CardViewDesigner extends Base {
  designer: FieldLayoutDesigner;
  $container: HTMLElement;
  $previewContainer: any = null;
  $libraryContainer: CraftCheckboxSelect;
  $thumbManagementContainer: any = null;
  $thumbSources: CraftCheckboxSelect | null = null;
  /** The thumb source for the owner's icon, offered while it has one. */
  iconThumbOption: {label: string; value: string} | null = null;
  /** The thumb sources that are Icon fields, whose thumbnails never cover the card. */
  iconSources = new Set<string>();
  alwaysShowThumbAlignmentBtns = false;
  hasThumbAlignment = false;
  abortController: AbortController | null = null;
  headerTimeout: ReturnType<typeof setTimeout> | null = null;
  attribute: any = null;
  previewCardObserver = new ResizeObserver(() => this.snapPreviewCard());
  /**
   * The preview's sample image depends on the theme, so it's rendered again
   * when the theme changes without a page load (System following the
   * operating system, say).
   */
  themeObserver = new MutationObserver(() => void this.updatePreview());
  /**
   * Watches for the owner's Name, Color, and Icon controls while some are
   * missing, as a form can render them after the card view designer, such as
   * in an Appearance tab whose fields render once it's first shown.
   */
  appearanceControlObserver: MutationObserver | null = null;

  constructor(designer: FieldLayoutDesigner, container: HTMLElement) {
    super();
    this.designer = designer;
    this.$container = container;
    cvdData.set(this.$container, this);

    this.$previewContainer = this.$container.querySelector('.cvd-preview');
    const libraryContainer = this.$container.querySelector<CraftCheckboxSelect>(
      '.cvd-library craft-checkbox-select'
    );
    if (!libraryContainer) {
      throw new Error('Card view designer requires a checkbox library.');
    }
    this.$libraryContainer = libraryContainer;

    this.$thumbManagementContainer =
      this.$container.querySelector('.thumb-management');
    this.alwaysShowThumbAlignmentBtns =
      designer.settings!.alwaysShowThumbAlignmentBtns;

    this.$thumbSources = this.$thumbManagementContainer.querySelector(
      'craft-checkbox-select[id$="thumb-sources"]'
    );
    const iconOption = this.$thumbManagementContainer.dataset.iconOption;
    this.iconThumbOption = iconOption ? JSON.parse(iconOption) : null;
    this.iconSources = new Set(
      JSON.parse(this.$thumbManagementContainer.dataset.iconSources ?? '[]')
    );
    if (this.$thumbSources) {
      this.addListener(this.$thumbSources, 'change', (ev: any) => {
        if (
          ev.target instanceof HTMLElement &&
          ev.target.matches('input[type=checkbox]')
        ) {
          this.manageThumbnails();
        }
      });
      this.addListener(this.$thumbSources, 'craft-order-change', () => {
        this.manageThumbnails();
      });
    }

    this.hasThumbAlignment =
      this.alwaysShowThumbAlignmentBtns || this.thumbSources().length > 0;
    this.toggleThumbFields();

    // The thumb-alignment options are radios, so whichever way the selection
    // changes (clicks or arrow keys), the checked one's value is applied.
    const $thumbAlignmentGroup = this.$thumbManagementContainer.querySelector(
      '[id$="thumb-alignment"].radio-group'
    );
    if ($thumbAlignmentGroup) {
      this.addListener($thumbAlignmentGroup, 'change', (ev: any) => {
        const $radio = ev.target;
        if ($radio instanceof HTMLInputElement && $radio.checked) {
          this.manageThumbnailAlignment($radio.value);
        }
      });
    }

    const $thumbStyleGroup = this.$thumbManagementContainer.querySelector(
      '[id$="thumb-style"].radio-group'
    );
    if ($thumbStyleGroup) {
      this.addListener($thumbStyleGroup, 'change', (ev: any) => {
        const $radio = ev.target;
        if ($radio instanceof HTMLInputElement && $radio.checked) {
          this.manageThumbnailStyle($radio.value);
        }
      });
    }

    this.listenToCheckboxEvents();
    this.listenToAppearanceControls();
    this.observeAppearanceControls();
    this.disablePreviewLinks();
    this.syncIconThumbOption();
    this.syncPreviewAppearance();
    // The first render can't know the owner's name and icon: they're in its form.
    if (!this.previewHeaderMatches()) {
      void this.updatePreview();
    }
    this.observePreviewCard();
    this.themeObserver.observe(document.documentElement, {
      attributeFilter: ['data-theme'],
    });
  }

  /**
   * Watches the preview card, and what's in it, for size changes, so it can
   * be snapped to the workspace grid.
   */
  observePreviewCard(): void {
    this.previewCardObserver.disconnect();
    const card = this.$previewContainer?.querySelector('craft-card');

    if (!card) {
      return;
    }

    this.previewCardObserver.observe(card);
    for (const child of Array.from(card.children) as Element[]) {
      this.previewCardObserver.observe(child);
    }
  }

  /**
   * Rounds the preview card's height up to a whole number of the workspace
   * grid's cells, plus its bottom border, so both of its outer edges land on a
   * row of dots, as the chip's do.
   */
  snapPreviewCard(): void {
    const card = this.$previewContainer?.querySelector('craft-card');

    if (!card) {
      return;
    }

    const cell = parseFloat(
      getComputedStyle(this.$previewContainer, '::before').backgroundSize
    );

    card.style.removeProperty('--cvd-card-min-block-size');

    if (!cell) {
      return;
    }

    const height = card.getBoundingClientRect().height;
    const snapped = Math.ceil((height - 1) / cell) * cell + 1;
    card.style.setProperty('--cvd-card-min-block-size', `${snapped}px`);
  }

  /**
   * The Name, Color, Icon, and Show the Status field controls of the
   * component that owns the layout (an entry type, say), when its edit form
   * has them.
   */
  appearanceControl(key: AppearanceKey): HTMLElement | null {
    return (this.$container.closest('form') ?? document).querySelector(
      `[data-ui-control-path='["${key}"]']`
    );
  }

  /** Reflects changes to the owner's appearance controls in the preview card. */
  listenToAppearanceControls(): void {
    // The container may not be in the form yet, so listen on the document.
    // Text controls report changes with `input`, switches with `change`.
    document.addEventListener('input', this.onAppearanceChange);
    document.addEventListener('change', this.onAppearanceChange);
  }

  /** The owner's appearance controls that haven't rendered yet. */
  missingAppearanceControls(): string[] {
    return (['name', 'color', 'icon'] as const).filter(
      (key) => !this.appearanceControl(key)
    );
  }

  /**
   * Syncs the icon thumb source and the preview as the owner's appearance
   * controls render, for owners with an icon, like entry types.
   */
  observeAppearanceControls(): void {
    let missing = this.missingAppearanceControls().length;
    if (!this.iconThumbOption || missing === 0) {
      return;
    }

    this.appearanceControlObserver = new MutationObserver(() => {
      const nowMissing = this.missingAppearanceControls().length;
      if (nowMissing < missing) {
        missing = nowMissing;
        this.syncIconThumbOption();
        this.syncPreviewAppearance();
        this.scheduleHeaderUpdate();
      }
      if (nowMissing === 0) {
        this.appearanceControlObserver?.disconnect();
        this.appearanceControlObserver = null;
      }
    });
    // The container may not be in the form yet, so watch the whole page.
    this.appearanceControlObserver.observe(document.body, {
      childList: true,
      subtree: true,
    });
  }

  // Typing reaches here from the native input inside the control.
  onAppearanceChange = (ev: Event): void => {
    const target = ev.target;
    if (
      target instanceof Node &&
      APPEARANCE_KEYS.some((key) => {
        const control = this.appearanceControl(key);
        return control !== null && control.contains(target);
      })
    ) {
      this.syncIconThumbOption();
      this.syncPreviewAppearance();
      this.scheduleHeaderUpdate();
    }
  };

  /**
   * Re-renders the preview once the owner's name or icon settle, so its header
   * comes from the server as its elements' cards do.
   */
  scheduleHeaderUpdate(): void {
    // A request in flight carries the values from when it was sent, so its
    // response could replace a header that matches now.
    if (!this.abortController && this.previewHeaderMatches()) {
      return;
    }

    if (this.headerTimeout) {
      clearTimeout(this.headerTimeout);
    }
    this.headerTimeout = setTimeout(() => {
      this.headerTimeout = null;
      void this.updatePreview();
    }, 250);
  }

  /** Whether the preview's header already shows the owner's name and icon. */
  previewHeaderMatches(): boolean {
    const header = this.$previewContainer?.querySelector(
      'craft-card > [slot="header-content"]'
    );
    if (!header || !this.appearanceControl('name')) {
      return true;
    }

    return (
      (header.querySelector('[data-card-label]')?.textContent ?? '') ===
        this.appearanceValue('name') &&
      (header.querySelector('craft-icon')?.getAttribute('name') ?? '') ===
        this.appearanceValue('icon')
    );
  }

  /** The value of the Name, Color, or Icon control, or `''` if there isn't one. */
  appearanceValue(key: 'name' | 'color' | 'icon'): string {
    return String(
      (this.appearanceControl(key) as {value?: unknown} | null)?.value ?? ''
    ).trim();
  }

  /**
   * Offers the owner's icon as a thumb source only while an icon is selected.
   * Until the Icon control renders, the thumb sources stay as they were saved.
   */
  syncIconThumbOption(): void {
    const option = this.iconThumbOption;
    if (!option || !this.$thumbSources || !this.appearanceControl('icon')) {
      return;
    }

    const offered = this.$thumbSources.options.some(
      ({value}) => value === option.value
    );
    if (this.appearanceValue('icon')) {
      if (!offered) {
        this.$thumbSources.addOption({checked: false, ...option});
      }
    } else if (offered) {
      const checked = this.thumbSources().includes(option.value);
      this.$thumbSources.removeOption(option.value);
      if (checked) {
        this.manageThumbnails();
      }
    }
  }

  /**
   * Gives the preview card the owner's color, as the cards of its elements get
   * it, falling back to a card with no color of its own. The server renders
   * its header, from the name and icon sent with each preview request.
   */
  syncPreviewAppearance(): void {
    const card = this.$previewContainer?.querySelector('craft-card');
    if (!card) {
      return;
    }

    this.syncPreviewStatus();

    // Only for owners with a color or icon, like entry types, whose elements'
    // cards show the owner in their headers.
    if (!this.appearanceControl('color') && !this.appearanceControl('icon')) {
      return;
    }

    // "No color" is the color select's `__blank__` option: no color of the
    // card's own, as the cards of elements without a color have.
    const color = this.appearanceValue('color').replace(/^__blank__$/, '');
    const icon = this.appearanceValue('icon');
    // The sample chip takes the color too, but not the icon: chips show a
    // thumbnail or status instead.
    const chip = this.$previewContainer?.querySelector('craft-chip.cvd-chip');
    for (const element of [card, chip]) {
      if (color) {
        element?.setAttribute('data-color', color);
      } else {
        element?.removeAttribute('data-color');
      }
    }

    this.syncPreviewIconThumb(card, chip, icon, color);
  }

  /**
   * Shows the preview card's status badge and the sample chip's status
   * indicator only while the owner's Show the Status field control is on, as
   * its elements' cards and chips show their status.
   */
  syncPreviewStatus(): void {
    const control = this.appearanceControl('showStatusField') as
      | (HTMLElement & {checked?: boolean})
      | null;
    if (!control) {
      return;
    }

    const show = Boolean(control.checked);
    this.$previewContainer
      .querySelectorAll('[data-cvd-status]')
      .forEach((element: HTMLElement) => {
        element.hidden = !show;
      });

    const chip = this.$previewContainer.querySelector('craft-chip.cvd-chip');
    if (chip?.querySelector(':scope > [data-cvd-status]')) {
      chip.toggleAttribute('show-status', show);
    }
  }

  /**
   * Shows the owner's icon as the preview's thumbnail when it's the first
   * thumb source, as it'll be for every element: faintly, in the owner's
   * color, beside the content rather than covering the card.
   */
  syncPreviewIconThumb(
    card: Element,
    chip: Element | null,
    icon: string,
    color: string
  ): void {
    const option = this.iconThumbOption;
    if (!icon || !option || this.thumbSources()[0] !== option.value) {
      return;
    }

    card.removeAttribute('cover-src');
    card.removeAttribute('luminance');
    chip?.setAttribute('show-thumb', '');

    for (const [element, slotClass] of [
      [card, 'card-thumb'],
      [chip, ''],
    ] as const) {
      if (!element) {
        continue;
      }

      let slot = element.querySelector(':scope > [slot="thumbnail"]');
      if (!slot) {
        slot = document.createElement('div');
        slot.setAttribute('slot', 'thumbnail');
        element.prepend(slot);
      }
      slot.className = slotClass;

      const thumb = document.createElement('div');
      // Sized as the server renders an element's icon thumbnail.
      thumb.className =
        'thumb icon-thumb w-[var(--c-thumb-icon-size,24px)] h-[var(--c-thumb-icon-size,24px)]';
      if (color) {
        thumb.setAttribute('data-color', color);
      }
      const iconElement = document.createElement('craft-icon');
      iconElement.setAttribute('name', icon);
      thumb.append(iconElement);
      slot.replaceChildren(thumb);
    }
  }

  listenToCheckboxEvents(): void {
    // trigger preview update when items are checked/unchecked
    this.addListener(this.$libraryContainer, 'change', (ev: any) => {
      if (
        ev.target instanceof HTMLElement &&
        ev.target.matches('input[type=checkbox]')
      ) {
        this.updateCardViewConfig();
        this.updatePreview();
      }
    });
    this.addListener(this.$libraryContainer, 'craft-order-change', () => {
      this.updateCardViewConfig();
      this.updatePreview();
    });
  }

  updateCardViewConfig(): void {
    this.designer.updateConfig((config: any) => {
      config.cardView = this.$libraryContainer.value;
      return config;
    });
  }

  async updatePreview(): Promise<void> {
    this.$previewContainer.classList.add('loading');
    announce(t('Loading'));

    if (this.abortController) {
      this.abortController.abort();
    }

    // Each request keeps its own controller: one a newer request superseded
    // leaves the loading state and the preview to that newer one.
    const controller = new AbortController();
    this.abortController = controller;

    let response;
    try {
      response = await actionClient.post(
        'fields/render-card-preview',
        {
          fieldLayoutConfig: {
            ...this.designer.config,
            // Not part of `this.designer.config` (that lives at
            // `designer.settings.elementType` instead), but `CardDesigner::previewHtml()`
            // needs a `type` on the layout config to instantiate a sample element.
            type: this.designer.settings!.elementType,
            generatedFields:
              document
                .querySelector('craft-generated-fields-table')
                ?.serialize() ?? [],
          },
          ...(this.appearanceControl('name')
            ? {
                appearance: {
                  name: this.appearanceValue('name'),
                  icon: this.appearanceValue('icon'),
                },
              }
            : {}),
        },
        {signal: controller.signal}
      );
    } catch (e: any) {
      if (!isCancel(e)) {
        showError(e?.response?.data?.message);
        throw e;
      }
      // otherwise the request was canceled by a newer preview — ignore.
    } finally {
      if (this.abortController === controller) {
        this.$previewContainer.classList.remove('loading');
        announce(t('Loading complete'));
        this.abortController = null;
      }
    }

    if (response && !controller.signal.aborted) {
      // The new card keeps the old one's snapped height until it's snapped
      // itself, so it doesn't show at its natural height for a frame first,
      // with a cover card's content a few pixels higher.
      const snapped = this.$previewContainer
        .querySelector('craft-card')
        ?.style.getPropertyValue('--cvd-card-min-block-size');
      this.$previewContainer.innerHTML = response.data.previewHtml;
      if (snapped) {
        this.$previewContainer
          .querySelector('craft-card')
          ?.style.setProperty('--cvd-card-min-block-size', snapped);
      }
      this.syncPreviewAppearance();
      this.disablePreviewLinks();
      this.observePreviewCard();
    }
  }

  disablePreviewLinks(): void {
    this.$previewContainer
      .querySelectorAll('a')
      .forEach((anchor: HTMLElement) => {
        // add aria-disabled to the preview links
        anchor.setAttribute('aria-disabled', 'true');
        // prevent the preview links from being clickable
        anchor.addEventListener('click', (ev) => {
          ev.preventDefault();
        });
      });
  }

  addCheckbox(config: {value: string; label: string; checked?: boolean}): void {
    this.$libraryContainer.addOption({checked: false, ...config});
  }

  hasCheckbox(value: string): boolean {
    return this.$libraryContainer.options.some(
      (option) => option.value === value
    );
  }

  updateCheckboxLabel(value: string, label: string): void {
    this.$libraryContainer.updateOption(value, {label});
  }

  removeCheckbox(value: string): void {
    const checked = this.$libraryContainer.options.find(
      (option) => option.value === value
    )?.checked;
    this.$libraryContainer.removeOption(value);

    // and now make a call to update the card preview
    if (checked) {
      this.updateCardViewConfig();
      this.updatePreview();
    }
  }

  /** THUMBNAILS **/
  manageThumbnailAlignment(alignment: string): void {
    if (alignment !== this.designer.config.cardThumbAlignment) {
      this.designer.updateConfig((config: any) => {
        config.cardThumbAlignment = alignment;
        return config;
      });
      this.updatePreview();
    }
  }

  manageThumbnailStyle(style: string): void {
    if (style !== this.designer.config.cardThumbStyle) {
      this.designer.updateConfig((config: any) => {
        config.cardThumbStyle = style;
        return config;
      });
      this.toggleThumbFields();
      this.updatePreview();
    }
  }

  thumbSources(): string[] {
    return this.$thumbSources?.value ?? [];
  }

  manageThumbnails(): void {
    const thumbSources = this.thumbSources();
    this.hasThumbAlignment =
      this.alwaysShowThumbAlignmentBtns || thumbSources.length > 0;

    const current = (this.designer.config.thumbSources ?? []) as string[];
    if (thumbSources.join() !== current.join()) {
      this.designer.updateConfig((config: any) => {
        config.thumbSources = thumbSources;
        return config;
      });
      this.updatePreview();
    }

    this.toggleThumbFields();
  }

  /** The thumb sources a layout element provides, with its UID filled in. */
  elementThumbOptions(
    $container: HTMLElement
  ): {value: string; label: string; icon?: boolean}[] {
    const thumbOptions = $container.dataset.thumbOptions
      ? JSON.parse($container.dataset.thumbOptions)
      : [];
    return thumbOptions.map((option: any) => ({
      ...option,
      value: option.value.replace(/\{uid}/g, $container.dataset.uid),
    }));
  }

  updateThumbnailsDropdown(element: FldElement, action: string): void {
    if (!this.$thumbSources) {
      return;
    }

    let checkedRemoved = false;
    for (const {icon, ...option} of this.elementThumbOptions(
      element.$container
    )) {
      switch (action) {
        case 'add':
          if (icon) {
            this.iconSources.add(option.value);
          }
          this.$thumbSources.addOption({checked: false, ...option});
          break;
        case 'remove':
          checkedRemoved ||= this.thumbSources().includes(option.value);
          this.$thumbSources.removeOption(option.value);
          break;
      }
    }

    if (checkedRemoved) {
      this.manageThumbnails();
    }
  }

  updateThumbnailsDropdownOptionLabel($container: any): void {
    for (const option of this.elementThumbOptions($container)) {
      this.$thumbSources?.updateOption(option.value, {label: option.label});
    }
  }

  /**
   * Hides Thumb Alignment when there's no thumbnail, or it covers the card.
   * Icon thumbnails never cover the card, so it stays while one is a source:
   * the owner's icon or an Icon field.
   */
  toggleThumbFields(): void {
    const cover =
      this.designer.config.cardThumbStyle === 'cover' &&
      !this.thumbSources().some(
        (source) =>
          source === this.iconThumbOption?.value || this.iconSources.has(source)
      );

    this.$thumbManagementContainer
      .querySelectorAll('[data-attribute="thumb-alignment"]')
      .forEach((el: HTMLElement) =>
        el.classList.toggle('hidden', !this.hasThumbAlignment || cover)
      );
  }

  /**
   * Tear down the CVD so the FLD can be re-booted (host innerHTML swap): cancel any
   * in-flight preview, clear the `cvdData` back-reference, then run the base
   * teardown.
   */
  override destroy(): void {
    this.abortController?.abort();
    if (this.headerTimeout) {
      clearTimeout(this.headerTimeout);
    }
    this.previewCardObserver.disconnect();
    this.themeObserver.disconnect();
    this.appearanceControlObserver?.disconnect();
    document.removeEventListener('input', this.onAppearanceChange);
    document.removeEventListener('change', this.onAppearanceChange);

    if (this.$container) {
      cvdData.delete(this.$container);
    }

    super.destroy();
  }
}
