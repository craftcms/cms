import {
  focusReturnFor,
  type FocusReturnResolver,
} from '@craftcms/ui/utilities/focus-return';
import {announce} from '@/common/announcer';
import {hasAttr} from '@craftcms/garnish';
import {submitNativeForm} from '@/common/utils/forms';
import {
  bootFocalPoint,
  destroyFocalPoint,
  renderFocalPoint,
} from '@/modules/focal-point/focal-point';
import {t} from '@craftcms/ui/utilities/translate';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {
  appendBodyHtml,
  appendElementHtml,
  appendHeadHtml,
} from '@craftcms/ui/utilities/dom';
import {isPlainObject} from '@craftcms/garnish';
import {resolveElement} from '@/common/utils/dom';
import {jq} from '@/common/utils/jquery';
import {showError, showNotice} from '@/modules/messages/messages';

declare const Craft: any;

/** A `craft-dialog`. */
interface PreviewDialog extends HTMLElement {
  open: boolean;
  hideHeader: boolean;
  closeOnOutsideClick: boolean;
  label: string;
  updateComplete?: Promise<boolean>;
}

interface PreviewFileModalSettings {
  minGutter: number;
  startingWidth: number | null;
  startingHeight: number | null;
  [key: string]: unknown;
}

const DEFAULTS: PreviewFileModalSettings = {
  minGutter: 50,
  startingWidth: null,
  startingHeight: null,
};

/** Centers the "No preview available" message in an otherwise empty preview. */
const EMPTY_CLASSES = 'zilch flex items-center justify-center';

/**
 * PreviewFileModal — `Craft.PreviewFileModal`, on a `craft-dialog`. Opens an
 * asset preview via the `assets/preview-file` action, sized to the image when
 * there is one, and supports arrow-key navigation between sibling assets in an
 * element select.
 *
 * Preview templates reach the open preview through
 * `Craft.PreviewFileModal.openInstance`: `container` is the element holding
 * the preview HTML, and `resizePreviewImage()` fits an image preview to the
 * viewport once it has loaded. Top-level
 * `slot="footer"` elements in a preview's HTML move to the start of the
 * dialog's footer, ahead of its Download and Close buttons.
 */
export class PreviewFileModal {
  static openInstance: PreviewFileModal | null = null;

  settings: PreviewFileModalSettings;
  assetId: number | null = null;
  elementSelect: any = null;
  $triggerElement: HTMLElement | null = null;
  $bumperButtonStart: HTMLButtonElement;
  $bumperButtonEnd: HTMLButtonElement;
  dialog: PreviewDialog;
  container: HTMLElement;
  visible = false;
  requestId = 0;
  #downloadButton: HTMLElement;
  /** Footer controls that belong to the current preview. */
  #previewFooterItems: HTMLElement[] = [];
  /** The size last given to the preview, before the footer's height. */
  #previewSize: [number, number] = [0, 0];

  /** Finds the opener again, or its menu's button once the menu has closed. */
  #returnFocus: FocusReturnResolver = () => null;
  /** Keeps the content's tab stop in step with whether it overflows. */
  #overflowObserver = new ResizeObserver(() => {
    this.container.tabIndex = this.#overflows() ? 0 : -1;
  });
  /** Keeps the dialog tall enough for both the preview and the footer. */
  #footerObserver = new ResizeObserver(() => {
    if (this.container.querySelector('img[data-maxwidth]')) {
      PreviewFileModal.resizePreviewImage();
    } else {
      this._resizeContainer(...this.#previewSize);
    }
  });
  #destroyed = false;
  #settleClosed: () => void = () => {};

  /** Settles once the preview has closed, however it closes. */
  readonly closed = new Promise<void>((resolve) => {
    this.#settleClosed = resolve;
  });

  constructor(
    assetId: number,
    elementSelectOrSettings?: any,
    settings?: Partial<PreviewFileModalSettings>
  ) {
    // (assetId, settings) overload
    if (settings === undefined && isPlainObject(elementSelectOrSettings)) {
      settings = elementSelectOrSettings;
      elementSelectOrSettings = null;
    }

    this.settings = {...DEFAULTS, ...settings};
    this.elementSelect = elementSelectOrSettings ?? null;

    const focused = document.activeElement;
    this.$triggerElement = focused instanceof HTMLElement ? focused : null;
    this.#returnFocus = focusReturnFor(this.$triggerElement);

    PreviewFileModal.openInstance?.quickHide();
    PreviewFileModal.openInstance = this;

    this.dialog = document.createElement('craft-dialog') as PreviewDialog;
    this.dialog.classList.add('previewmodal');
    this.dialog.hideHeader = true;
    this.dialog.closeOnOutsideClick = true;
    this.dialog.label = t('Preview file');

    this.container = document.createElement('div');
    this.container.className = 'previewmodal-content size-full overflow-auto';
    this.container.tabIndex = -1;
    this.container.setAttribute('role', 'region');
    this.container.setAttribute('aria-label', this.dialog.label);
    this.dialog.append(this.container);

    const bumperButton = () => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'skip-link top-0 start-0';
      button.textContent = t('Close Preview');
      button.addEventListener('click', () => this.hide());
      return button;
    };
    this.$bumperButtonStart = bumperButton();
    this.$bumperButtonEnd = bumperButton();

    this.#downloadButton = this.#footerButton(t('Download'), 'download', () => {
      // A real form post: the response is the file.
      submitNativeForm(Craft.getActionUrl('assets/download-asset'), {
        assetId: this.assetId,
      });
    });
    const closeButton = this.#footerButton(t('Close'), null, () => this.hide());
    this.dialog.append(this.#downloadButton, closeButton);

    this.dialog.addEventListener('keydown', this.#onKeydown);
    this.dialog.addEventListener('craft-after-hide', this.#onAfterHide);
    window.addEventListener('resize', this.#onWindowResize);

    document.body.append(this.dialog);
    this.dialog.open = true;
    void this.dialog.updateComplete?.then(() => {
      const footer = this.dialog.shadowRoot?.querySelector('[part="footer"]');
      if (footer && !this.#destroyed) {
        this.#footerObserver.observe(footer);
      }
    });
    this.visible = true;
    announce(t('Loading'));

    this.loadAsset(
      assetId,
      this.settings.startingWidth,
      this.settings.startingHeight
    );
  }

  /** The select's items, from a native select or a legacy jQuery one. */
  #selectItems(): HTMLElement[] {
    return Array.from(this.elementSelect?.$items ?? []);
  }

  getSelectItem(): HTMLElement | null {
    return (
      this.#selectItems().find(
        (item) => item.dataset.id == String(this.assetId)
      ) ?? null
    );
  }

  previewPreviousAsset(): void {
    this.#previewSibling(-1);
  }

  previewNextAsset(): void {
    this.#previewSibling(1);
  }

  #previewSibling(step: 1 | -1): void {
    const items = this.#selectItems();
    const item = this.getSelectItem();
    if (!item) return;

    const sibling = items[items.indexOf(item) + step];
    if (sibling && PreviewFileModal.showForAsset(sibling, this.elementSelect)) {
      this.elementSelect.deselectAll();
      this.elementSelect.selectItem(this.#forSelect(sibling), false, false);
    }
  }

  /** An item as the select takes it: legacy selects take jQuery collections. */
  #forSelect(item: HTMLElement): any {
    return Array.isArray(this.elementSelect.$items) ? item : jq()?.(item);
  }

  /** Closes the preview, returning focus to the asset or whatever opened it. */
  hide(): void {
    if (!this.visible) return;
    this.visible = false;
    this.dialog.open = false;
  }

  /** Closes the preview immediately, without returning focus. */
  quickHide(): void {
    this.visible = false;
    this.destroy();
  }

  /** @deprecated */
  selfDestruct(): boolean {
    this.quickHide();
    return true;
  }

  destroy(): void {
    if (this.#destroyed) return;
    this.#destroyed = true;
    this.visible = false;

    this.dialog.removeEventListener('keydown', this.#onKeydown);
    this.dialog.removeEventListener('craft-after-hide', this.#onAfterHide);
    window.removeEventListener('resize', this.#onWindowResize);
    this.#overflowObserver.disconnect();
    this.#footerObserver.disconnect();
    this.dialog.remove();

    if (PreviewFileModal.openInstance === this) {
      PreviewFileModal.openInstance = null;
      destroyFocalPoint();
    }

    this.#settleClosed();
  }

  loadAsset(
    assetId: number,
    startingWidth?: number | null,
    startingHeight?: number | null
  ): void {
    this.assetId = assetId;
    this.container.replaceChildren();
    this.container.classList.remove(...EMPTY_CLASSES.split(' '));
    this.#removePreviewFooterItems();

    const [width, height] =
      startingWidth && startingHeight
        ? this.#fit(startingWidth, startingHeight)
        : this.#defaultSize();
    this._resizeContainer(width, height);

    const spinner = document.createElement('craft-spinner');
    spinner.className = 'absolute inset-0 m-auto size-fit';
    this.container.append(spinner);

    this.requestId++;
    const requestId = this.requestId;

    const onResponse = () => {
      spinner.remove();
    };

    actionClient
      .post('assets/preview-file', {assetId, requestId})
      .then(async (response: any) => {
        if (response.data.requestId !== this.requestId) return;
        onResponse();

        if (!response.data.previewHtml) {
          const message = document.createElement('p');
          message.textContent = t('No preview available.');
          this.container.classList.add(...EMPTY_CLASSES.split(' '));
          this.container.append(message);
          this._addBumperButtons();
          return;
        }

        this.container.dataset.assetId = String(assetId);
        await appendElementHtml(response.data.previewHtml, this.container);
        bootFocalPoint(this.container);
        const text = this.container.querySelector('pre > code')?.textContent;
        if (
          this.container.querySelector(
            'code[data-language], pre > code[class*="language-"]'
          )
        ) {
          // Only text previews have code to highlight, so the highlighter's
          // languages load with the first one.
          const {highlightCodeBlocks} =
            await import('@/common/utils/highlight-code');
          if (response.data.requestId !== this.requestId) return;
          highlightCodeBlocks(this.container);
        }
        this.#addPreviewFooterItems(text);
        this._addBumperButtons();
        this.#focusContent();
        await appendHeadHtml(response.data.headHtml);
        await appendBodyHtml(response.data.bodyHtml);
      })
      .catch(({response}: any) => {
        if (requestId !== this.requestId) return;
        onResponse();
        showError(response?.data?.message);
        this.hide();
      });
  }

  #footerButton(
    label: string,
    icon: string | null,
    onClick: () => void
  ): HTMLElement {
    const button = document.createElement('craft-button');
    button.setAttribute('type', 'button');
    if (icon) {
      button.setAttribute('icon', icon);
    }
    button.slot = 'footer';
    button.textContent = label;
    button.addEventListener('click', onClick);
    return button;
  }

  /**
   * Moves the preview's own footer controls ahead of the Download button, and
   * offers to copy a text preview after it.
   */
  #addPreviewFooterItems(text: string | undefined): void {
    const items = [
      ...this.container.querySelectorAll<HTMLElement>(
        ':scope > [slot="footer"]'
      ),
    ];
    this.#downloadButton.before(...items);
    this.#previewFooterItems = items;

    if (text === undefined) return;

    const copyButton = this.#footerButton(
      t('Copy'),
      'custom-icons/clone-dashed',
      async () => {
        try {
          await navigator.clipboard.writeText(text);
          showNotice(t('Copied to clipboard.'));
        } catch {
          showError(t('Couldn’t copy to the clipboard.'));
        }
      }
    );
    this.#downloadButton.after(copyButton);
    this.#previewFooterItems.push(copyButton);
  }

  #removePreviewFooterItems(): void {
    for (const item of this.#previewFooterItems) {
      item.remove();
    }
    this.#previewFooterItems = [];
  }

  _addBumperButtons(): void {
    this.container.prepend(this.$bumperButtonStart);
    this.container.append(this.$bumperButtonEnd);
  }

  /** Sizes the dialog to fit a `width` × `height` preview above its footer. */
  _resizeContainer(width: number, height: number): void {
    this.#previewSize = [width, height];
    const blockSize = height + this.#footerHeight();
    for (const prop of ['inline-size', 'min-inline-size', 'max-inline-size']) {
      this.dialog.style.setProperty(`--c-dialog-${prop}`, `${width}px`);
    }
    for (const prop of ['block-size', 'max-block-size']) {
      this.dialog.style.setProperty(`--c-dialog-${prop}`, `${blockSize}px`);
    }
  }

  #footerHeight(): number {
    return (
      this.dialog.shadowRoot?.querySelector<HTMLElement>('[part="footer"]')
        ?.offsetHeight ?? 0
    );
  }

  /** A 4:3 box two thirds the viewport's height, within the gutters. */
  #defaultSize(): [number, number] {
    const width = Math.min(
      ((window.innerHeight * 0.66) / 3) * 4,
      window.innerWidth - this.settings.minGutter * 2
    );
    return [Math.round(width), Math.round((width / 4) * 3)];
  }

  /**
   * Scales `width` × `height` down, never up, to fit within the gutters
   * above the footer.
   */
  #fit(width: number, height: number): [number, number] {
    const gutter = this.settings.minGutter * 2;
    const scale = Math.min(
      1,
      (window.innerWidth - gutter) / width,
      (window.innerHeight - gutter - this.#footerHeight()) / height
    );
    return [Math.round(width * scale), Math.round(height * scale)];
  }

  #onKeydown = (ev: KeyboardEvent): void => {
    switch (ev.key) {
      case 'ArrowLeft':
      case 'ArrowUp':
        if (
          this.getSelectItem() &&
          !(ev.key === 'ArrowUp' && this.#scrollsVertically())
        ) {
          ev.preventDefault();
          this.previewPreviousAsset();
        }
        break;
      case 'ArrowRight':
      case 'ArrowDown':
        if (
          this.getSelectItem() &&
          !(ev.key === 'ArrowDown' && this.#scrollsVertically())
        ) {
          ev.preventDefault();
          this.previewNextAsset();
        }
        break;
      case ' ':
        if (ev.shiftKey) {
          ev.preventDefault();
          this.hide();
        }
        break;
    }
  };

  #onAfterHide = (ev: Event): void => {
    if (ev.target !== this.dialog) return;

    const item = this.getSelectItem();
    this.destroy();

    if (item) {
      this.elementSelect.focusItem(this.#forSelect(item));
    } else {
      this.#returnFocus()?.focus();
    }
  };

  #onWindowResize = (): void => {
    if (this.container.querySelector('img[data-maxwidth]')) {
      PreviewFileModal.resizePreviewImage();
    }
  };

  #overflows(): boolean {
    const {scrollWidth, clientWidth} = this.container;
    return this.#scrollsVertically() || scrollWidth > clientWidth;
  }

  #scrollsVertically(): boolean {
    return this.container.scrollHeight > this.container.clientHeight;
  }

  /**
   * Lets the keyboard reach and scroll the loaded preview. It joins the tab
   * order when it overflows the dialog, and takes focus unless something
   * else in the dialog already has it, since the dialog's own focus is on an
   * element the scroll keys can't move.
   */
  #focusContent(): void {
    this.#overflowObserver.disconnect();
    for (const element of [this.container, ...this.container.children]) {
      this.#overflowObserver.observe(element);
    }
    this.container.tabIndex = this.#overflows() ? 0 : -1;
    const active = document.activeElement;
    if (
      active === this.dialog ||
      active === document.body ||
      active === this.container
    ) {
      this.container.focus({preventScroll: true});
    }
  }

  /** Fits the open image preview, and the dialog around it, to the viewport. */
  static resizePreviewImage(): void {
    const instance = PreviewFileModal.openInstance;
    const img =
      instance?.container.querySelector<HTMLImageElement>('img[data-maxwidth]');
    if (!instance || !img) return;

    const [width, height] = instance.#fit(
      Number(img.dataset.maxwidth),
      Number(img.dataset.maxheight)
    );
    img.style.width = `${width}px`;
    img.style.height = `${height}px`;
    instance._resizeContainer(width, height);

    renderFocalPoint();
  }

  /** Previews the asset `element` is, or contains. Takes jQuery collections too. */
  static showForAsset(element: any, elementSelect?: any): boolean {
    const root = resolveElement(element);
    const asset = root?.classList.contains('element')
      ? root
      : root?.querySelector<HTMLElement>('.element');

    if (!asset || hasAttr(asset, 'data-folder-id')) {
      return false;
    }

    const settings: Partial<PreviewFileModalSettings> = {};
    if (asset.dataset.imageWidth) {
      settings.startingWidth = Number(asset.dataset.imageWidth);
      settings.startingHeight = Number(asset.dataset.imageHeight);
    }

    const assetId = Number(asset.dataset.id);
    const instance = PreviewFileModal.openInstance;
    if (
      instance?.visible &&
      instance.elementSelect === (elementSelect ?? null)
    ) {
      instance.loadAsset(
        assetId,
        settings.startingWidth,
        settings.startingHeight
      );
      return true;
    }

    new PreviewFileModal(assetId, elementSelect, settings);
    return true;
  }
}
