import OverType, {
  type Options,
  type OverType as OverTypeInstance,
} from 'overtype';
import {formatNumber, t} from '@craftcms/ui';
import {LitElement} from 'lit';
import {customElement, property} from 'lit/decorators.js';
import {
  createAssetController,
  type AssetController,
  type AssetReferenceElement,
} from './behaviors/assets';
import {
  createLinkPopoverController,
  type LinkPopoverController,
} from './behaviors/link-popover';
import {
  createPreviewController,
  type PreviewController,
} from './behaviors/preview';
import {registerShortcutBehavior} from './behaviors/shortcuts';
import {themeOptions} from './behaviors/theme';
import {replaceMarkdownGuideButton, toolbarItems} from './behaviors/toolbar';
import {fileUploadOptions} from './behaviors/uploads';
import './markdown-field.css';

type RenderOptions = Options & {
  onRender?: (
    preview: HTMLElement,
    mode: 'normal' | 'preview',
    editor: OverTypeInstance
  ) => void;
};

interface TextareaAttributes {
  class: string;
  rows: number;
  id?: string;
  name?: string;
  'aria-describedby'?: string;
  maxlength?: number;
  disabled?: string;
  readonly?: string;
  required?: string;
  'aria-invalid'?: string;
}

@customElement('craft-markdown-field')
class MarkdownField extends LitElement {
  private assetController: AssetController | null = null;
  private cleanups: Array<() => void> = [];
  private editor: OverTypeInstance | null = null;
  private linkPopoverController: LinkPopoverController | null = null;
  private previewController: PreviewController | null = null;
  private resolvedInputId: string | null = null;
  private formValue: string | null = null;
  private updateCharCounter: (() => void) | null = null;

  @property({attribute: 'asset-any-uploader', type: Boolean})
  assetAnyUploader = false;

  @property({attribute: 'asset-condition', type: Object})
  assetCondition: Record<string, unknown> | null = null;

  @property({attribute: 'asset-reference-element', type: Object})
  assetReferenceElement: AssetReferenceElement | null = null;

  @property({attribute: 'asset-sources', type: Array})
  assetSources: string[] = [];

  @property()
  label: string | null = null;

  @property({attribute: 'described-by'})
  describedBy: string | null = null;

  @property({type: Boolean})
  disabled = false;

  /**
   * Shows the value without letting it be changed, while it can still be
   * focused, selected, and scrolled, unlike a disabled field.
   */
  @property({type: Boolean})
  readonly = false;

  @property({type: Boolean})
  required = false;

  @property({attribute: 'aria-invalid', type: Boolean})
  invalid = false;

  @property()
  flavor = 'gfm';

  @property({type: Boolean})
  encode = false;

  @property({attribute: 'inline-only', type: Boolean})
  inlineOnly = false;

  @property({attribute: 'sanitize-html', type: Boolean})
  sanitizeHtml = false;

  @property({attribute: 'html-sanitizer'})
  htmlSanitizer: string | null = null;

  /** The Markdown field whose settings the preview renders with. */
  @property({attribute: 'field-id', type: Number})
  fieldId: number | null = null;

  @property({attribute: 'link-advanced-fields', type: Array})
  linkAdvancedFields: string[] = [];

  @property({attribute: 'link-types', type: Array})
  linkTypes: unknown[] = [];

  /** How tall, in pixels, the editor grows before it scrolls instead. */
  @property({attribute: 'max-height', type: Number})
  maxHeight: number | null = null;

  @property({attribute: 'max-length', type: Number})
  maxLength: number | null = null;

  @property()
  name: string | null = null;

  @property()
  placeholder: string | null = null;

  @property({attribute: 'preview-delay', type: Number})
  previewDelay = 250;

  @property({type: Number})
  rows = 8;

  @property({attribute: 'show-stats', type: Boolean})
  showStats = false;

  @property({attribute: 'show-link-label-field', type: Boolean})
  showLinkLabelField = false;

  @property({attribute: 'toolbar-buttons', type: Array})
  toolbarButtons: string[] = [];

  /** Reflected, so the stylesheet can space the text without a toolbar above it. */
  @property({attribute: 'show-toolbar', type: Boolean})
  showToolbar = false;

  /**
   * Shows the text in the body font rather than monospace, without the
   * Markdown badge, for short text such as comments. Bold text is drawn with
   * a stroke and italic text stays upright, so the text keeps its width and
   * the caret stays in line with it.
   */
  @property({type: Boolean})
  proportional = false;

  @property({attribute: 'upload-folder-id', type: Number})
  uploadFolderId: number | null = null;

  @property({attribute: 'upload-site-id'})
  uploadSiteId: number | string = '';

  get value(): string {
    return this.editor?.getValue() ?? this.formValue ?? this.textContent ?? '';
  }

  set value(value: string) {
    this.formValue = value;

    // A host bound to the value hands back each edit it's told about; setting
    // what the editor already holds would only redraw its preview.
    if (this.editor && this.editor.getValue() !== value) {
      this.editor.setValue(value);
    }

    this.updateCharCounter?.();
  }

  override connectedCallback(): void {
    super.connectedCallback();

    this.initializeEditor();
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();

    this.destroy();
  }

  private initializeEditor(): void {
    if (this.editor) {
      return;
    }

    const inputId = this.releaseInputIdToTextarea();

    const toolbarButtons = toolbarItems(
      {
        assetSources: this.assetSources,
        toolbarButtons: this.toolbarButtons,
        uploadFolderId: this.uploadFolderId,
      },
      {
        openLinkPopover: (event) => this.linkPopoverController?.open(event),
        openAssetSelector: () => this.assetController?.open(),
        togglePreview: () => this.previewController?.toggle(),
      }
    );
    const [editor] = new OverType(
      this,
      this.editorOptions(inputId, toolbarButtons)
    );

    if (!editor) {
      return;
    }

    this.editor = editor;
    this.formValue = editor.getValue();
    this.editor.preview.classList.add('markdown-field-preview');

    const charCounterCleanup = this.addCharCounter(editor);
    this.addTypeIndicator(editor);

    const previewController = createPreviewController(
      editor,
      this.flavor,
      this.encode,
      this.inlineOnly,
      this.sanitizeHtml,
      this.htmlSanitizer,
      this.fieldId,
      this.previewDelay
    );
    this.previewController = previewController;
    this.linkPopoverController = createLinkPopoverController(
      editor,
      previewController,
      {
        advancedFields: this.linkAdvancedFields,
        showLabelField: this.showLinkLabelField,
        types: this.linkTypes,
      }
    );
    this.assetController = createAssetController(
      editor,
      this.assetAnyUploader ? {uploaderId: null} : {},
      this.assetCondition,
      this.assetSources,
      previewController,
      () => this.assetReferenceElement
    );
    this.cleanups = [
      () => previewController.destroy(),
      () => this.linkPopoverController?.destroy(),
      ...(charCounterCleanup ? [charCounterCleanup] : []),
      replaceMarkdownGuideButton(editor),
      registerShortcutBehavior(editor, previewController),
      skipSelectionRedraws(editor),
      renderInPlace(editor.preview),
      ...(editor.statsBar ? [renderInPlace(editor.statsBar)] : []),
    ];

    this.syncEditorState();
    this.syncInitialFormValue(editor.textarea.name);
  }

  private releaseInputIdToTextarea(): string {
    if (this.resolvedInputId !== null) {
      return this.resolvedInputId;
    }

    this.resolvedInputId = this.id;

    // The host starts with the field id so first paint still has a targetable
    // element. Once OverType creates the real textarea, move the host id aside.
    if (this.resolvedInputId) {
      this.id = `${this.resolvedInputId}-editor`;
    }

    return this.resolvedInputId;
  }

  private editorOptions(
    inputId: string,
    toolbarButtons: Options['toolbarButtons']
  ): Options {
    const options: RenderOptions = {
      // Sized by the stylesheet instead: OverType's auto-resize collapses the
      // editor and measures it on every keystroke, which lays out the whole
      // page twice per character.
      autoResize: false,
      // Follows the control panel's writing direction, as it did before
      // OverType had its own `dir` option, which defaults to left to right.
      dir: 'auto',
      fontFamily: 'var(--markdown-field-font-family)',
      // Set on the editor's layers, so `--markdown-field-font-size` on an ancestor can change it.
      fontSize: 'var(--markdown-field-font-size, var(--c-text-base))',
      lineHeight: 'var(--c-leading-normal)',
      padding: 'var(--c-spacing-md) var(--c-input-spacing-inline)',
      labels: {toolbar: t('Formatting toolbar')},
      placeholder: this.placeholder ?? '',
      proportional: this.proportional,
      showStats: this.showStats,
      statsFormatter: this.statsFormatter,
      smartLists: true,
      spellcheck: false,
      textareaProps: this.textareaProps(inputId),
      theme: themeOptions(),
      toolbar: this.showToolbar && (toolbarButtons?.length ?? 0) > 0,
      toolbarButtons,
      value: this.value,
    };

    const uploadOptions =
      this.disabled || this.readonly
        ? undefined
        : fileUploadOptions(this.uploadFolderId, this.uploadSiteId);

    if (uploadOptions) {
      options.fileUpload = uploadOptions;
    }

    return options;
  }

  private statsFormatter: NonNullable<Options['statsFormatter']> = (stats) => {
    return `
      <div class="overtype-stat">
        <span>${t('{num, number} {num, plural, =1{char} other{chars}}', {num: stats.chars})}, ${t('{num, number} {num, plural, =1{word} other{words}}', {num: stats.words})}, ${t('{num, number} {num, plural, =1{line} other{lines}}', {num: stats.lines})}</span>
      </div>
      <div class="overtype-stat">${t('Line')} ${stats.line}, ${t('Col')} ${stats.column}</div>
    `;
  };

  private addTypeIndicator(editor: OverTypeInstance): void {
    if (this.showToolbar || this.proportional) {
      return;
    }

    const indicator = document.createElement('div');
    indicator.className = 'markdown-field-type-indicator';
    indicator.setAttribute('aria-label', t('Markdown'));
    indicator.setAttribute('role', 'img');
    const icon = document.createElement('craft-icon');
    icon.setAttribute('name', 'markdown');
    icon.setAttribute('family', 'brands');
    icon.setAttribute('aria-hidden', 'true');
    indicator.append(icon);

    this.footerControls(editor).appendChild(indicator);
  }

  private addCharCounter(editor: OverTypeInstance): (() => void) | null {
    if (!this.maxLength) {
      return null;
    }

    const maxLength = this.maxLength;
    const counter = document.createElement('div');
    counter.className = 'markdown-field-char-counter';
    counter.setAttribute('role', 'status');
    const label = document.createElement('span');
    label.className = 'sr-only';
    const number = document.createElement('span');
    number.setAttribute('aria-hidden', 'true');
    counter.append(label, number);

    const updateCounter = () => {
      const charsLeft = maxLength - editor.textarea.value.length;

      label.textContent = t('Characters left: {chars, number}', {
        chars: charsLeft,
      });
      number.textContent = formatNumber(charsLeft);
      counter.classList.toggle('negative-chars-left', charsLeft < 0);
    };

    updateCounter();
    this.updateCharCounter = updateCounter;
    editor.textarea.addEventListener('input', updateCounter);
    this.footerControls(editor).appendChild(counter);

    return () => {
      editor.textarea.removeEventListener('input', updateCounter);
      this.updateCharCounter = null;
    };
  }

  private footerControls(editor: OverTypeInstance): HTMLElement {
    let controls = editor.wrapper.querySelector<HTMLElement>(
      '.markdown-field-footer-controls'
    );

    if (!controls) {
      controls = document.createElement('div');
      controls.className = 'markdown-field-footer-controls';
      editor.wrapper.appendChild(controls);
    }

    return controls;
  }

  private textareaProps(inputId: string): TextareaAttributes {
    const props: TextareaAttributes = {
      class: 'nicetext code',
      rows: this.rows,
    };

    if (inputId) {
      props.id = inputId;
    }

    if (this.name) {
      props.name = this.name;
    }

    if (this.describedBy) {
      props['aria-describedby'] = this.describedBy;
    }

    if (this.maxLength) {
      props.maxlength = this.maxLength;
    }

    if (this.disabled) {
      props.disabled = 'disabled';
    }

    if (this.readonly) {
      props.readonly = 'readonly';
    }

    if (this.required) {
      props.required = 'required';
    }

    if (this.invalid) {
      props['aria-invalid'] = 'true';
    }

    return props;
  }

  // Craft records a form's initial serialized value before this dynamically
  // imported component creates its textarea, so the form can look dirty on
  // load. If the only serialization difference is this new input, refresh the
  // baseline to include it.
  private syncInitialFormValue(inputName: string): void {
    if (!inputName) {
      return;
    }

    const form = this.closest('form');
    const jquery = window.jQuery ?? window.$;

    if (!form || !jquery) {
      return;
    }

    const $form = jquery(form);
    const initialValue = $form.data('initialSerializedValue');

    if (Object(initialValue).constructor !== String) {
      return;
    }

    const serializer = $form.data('serializer');
    const serialized =
      serializer instanceof Function ? serializer() : $form.serialize();

    if (this.serializedWithoutInput(serialized, inputName) !== initialValue) {
      return;
    }

    $form.data('initialSerializedValue', serialized);
  }

  private serializedWithoutInput(
    serialized: string,
    inputName: string
  ): string {
    return serialized
      .split('&')
      .filter((param) => this.serializedParamName(param) !== inputName)
      .join('&');
  }

  private serializedParamName(param: string): string {
    const [name = ''] = param.split('=');

    return decodeURIComponent(name.replace(/\+/g, '%20'));
  }

  private destroy(): void {
    this.formValue = this.editor?.getValue() ?? this.formValue;

    for (const cleanup of this.cleanups) {
      cleanup();
    }

    this.editor?.destroy();
    this.assetController = null;
    this.cleanups = [];
    this.editor = null;
    this.linkPopoverController = null;
    this.previewController = null;
  }

  private syncEditorState(): void {
    if (!this.editor) {
      return;
    }

    if (this.label) {
      this.editor.textarea.setAttribute('aria-label', this.label);
    } else {
      this.editor.textarea.removeAttribute('aria-label');
    }

    this.editor.textarea.name = this.name ?? '';
    this.editor.textarea.placeholder = this.placeholder ?? '';
    const placeholder = this.editor.wrapper.querySelector(
      '.overtype-placeholder'
    );
    if (placeholder) {
      placeholder.textContent = this.placeholder ?? '';
    }
    this.editor.textarea.disabled = this.disabled;
    this.editor.textarea.readOnly = this.readonly;
    this.editor.textarea.required = this.required;
    if (this.invalid) {
      this.editor.textarea.setAttribute('aria-invalid', 'true');
    } else {
      this.editor.textarea.removeAttribute('aria-invalid');
    }
    this.editor.wrapper
      .querySelectorAll<HTMLButtonElement>('button')
      .forEach((button) => (button.disabled = this.disabled || this.readonly));

    if (this.disabled || this.readonly || !this.showToolbar) {
      this.editor.toolbar?.hide();
    } else {
      this.editor.toolbar?.show();
    }
  }

  protected override createRenderRoot(): HTMLElement | DocumentFragment {
    return this;
  }

  protected override shouldUpdate(): boolean {
    this.toggleAttribute('show-toolbar', this.showToolbar);
    this.toggleAttribute('proportional', this.proportional);
    this.toggleAttribute('capped', Boolean(this.maxHeight));
    if (this.maxHeight) {
      this.style.setProperty(
        '--markdown-field-max-height',
        `${this.maxHeight}px`
      );
    } else {
      this.style.removeProperty('--markdown-field-max-height');
    }
    this.syncEditorState();

    return false;
  }
}

/**
 * Calls off the preview redraw OverType schedules after every selection
 * change, including the one each keystroke makes.
 *
 * It's there to show the cursor's line as raw Markdown, which only happens
 * with `showActiveLineRaw`. Without it, the redraw renders the preview that's
 * already showing and lays the page out again. Registered after OverType's own
 * listener, so it runs right after that one sets its timer.
 */
function skipSelectionRedraws(editor: OverTypeInstance): () => void {
  const pending = editor as unknown as {_selectionTimeout?: number};
  const listener = () => {
    if (
      document.activeElement === editor.textarea &&
      !editor.options.showActiveLineRaw
    ) {
      clearTimeout(pending._selectionTimeout);
    }
  };

  document.addEventListener('selectionchange', listener);

  return () => document.removeEventListener('selectionchange', listener);
}

/**
 * Renders HTML written to an element's `innerHTML` into the nodes it already
 * has, replacing only those that differ, rather than all of them.
 *
 * OverType redraws the whole preview and stats bar on every keystroke. Each
 * new node made the browser check the page's `:has()` rules and restyle much
 * of it, while a keystroke usually changes just one line's text.
 */
function renderInPlace(element: HTMLElement): () => void {
  const innerHTML = Object.getOwnPropertyDescriptor(
    Element.prototype,
    'innerHTML'
  )!;

  Object.defineProperty(element, 'innerHTML', {
    configurable: true,
    get: () => innerHTML.get!.call(element),
    set: (html: string) => {
      const template = document.createElement('template');
      template.innerHTML = html;
      patchChildren(element, template.content);
    },
  });

  return () => {
    delete (element as {innerHTML?: string}).innerHTML;
  };
}

/** Makes `target`'s children match `source`'s, keeping nodes of the same kind. */
function patchChildren(target: Node, source: Node): void {
  const current = [...target.childNodes];
  // Taken first, since nodes that aren't reused move out of `source`.
  const next = [...source.childNodes];

  next.forEach((node, index) => {
    const existing = current[index];

    if (!existing) {
      target.appendChild(node);
    } else if (
      existing.nodeType !== node.nodeType ||
      existing.nodeName !== node.nodeName
    ) {
      target.replaceChild(node, existing);
    } else if (existing instanceof Element) {
      const element = node as Element;

      for (const name of existing.getAttributeNames()) {
        if (!element.hasAttribute(name)) {
          existing.removeAttribute(name);
        }
      }

      for (const {name, value} of element.attributes) {
        if (existing.getAttribute(name) !== value) {
          existing.setAttribute(name, value);
        }
      }

      patchChildren(existing, element);
    } else if (existing.nodeValue !== node.nodeValue) {
      existing.nodeValue = node.nodeValue;
    }
  });

  current.slice(next.length).forEach((node) => node.remove());
}

export default MarkdownField;
