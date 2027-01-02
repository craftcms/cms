import {t} from '@craftcms/ui';
import type {
  CodeEditorLanguage,
  CodeEditorViewHandle,
} from './code-editor-view';
import './code-editor.css';

export interface CodeEditorPasteDetail {
  from: number;
  to: number;
  text: string;
}

const languages = ['json', 'javascript', 'css'];

/**
 * A CodeMirror 6 code editor for JSON, JavaScript, or CSS, which edits the
 * `<textarea>` it wraps, so the value submits with the form:
 *
 * ```html
 * <craft-code-editor language="json" schema='{"type": "object"}'>
 *   <textarea name="settings" aria-labelledby="settings-label">{}</textarea>
 * </craft-code-editor>
 * ```
 *
 * The textarea gets `input` and `change` events as the value changes. JSON
 * is validated, and validated and autocompleted against `schema` when it’s
 * set. CodeMirror loads the first time an editor is shown.
 *
 * The Tab key moves focus out of the editor, rather than indenting, so
 * keyboard users can always leave it.
 *
 * @fires code-editor-paste - After text is pasted, with its range in `detail`
 */
export class CraftCodeEditor extends HTMLElement {
  static observedAttributes = ['language', 'schema', 'readonly'];

  private handle: CodeEditorViewHandle | null = null;
  private starting: Promise<void> | null = null;
  private container: HTMLElement | null = null;
  private textareaElement: HTMLTextAreaElement | null = null;
  private schemaValue: object | null = null;
  private labelledBy = new Set<HTMLElement>();
  private describedBy = new Set<HTMLElement>();
  private observer: MutationObserver | null = null;
  private label: HTMLLabelElement | null = null;
  private form: HTMLFormElement | null = null;

  /** The CodeMirror `EditorView`, once the editor has started. */
  get view() {
    return this.handle?.view ?? null;
  }

  get textarea(): HTMLTextAreaElement {
    if (!this.textareaElement) {
      this.textareaElement =
        this.querySelector<HTMLTextAreaElement>(':scope > textarea') ??
        this.appendChild(document.createElement('textarea'));
    }
    return this.textareaElement;
  }

  get language(): CodeEditorLanguage {
    const language = this.getAttribute('language');
    return language && languages.includes(language)
      ? (language as CodeEditorLanguage)
      : null;
  }

  set language(language: CodeEditorLanguage) {
    if (language) {
      this.setAttribute('language', language);
    } else {
      this.removeAttribute('language');
    }
  }

  /** The JSON schema that JSON values are validated and autocompleted with. */
  get schema(): object | null {
    if (this.schemaValue === null && this.hasAttribute('schema')) {
      try {
        this.schemaValue = JSON.parse(this.getAttribute('schema')!);
      } catch {
        this.schemaValue = null;
      }
    }
    return this.schemaValue;
  }

  set schema(schema: object | null) {
    if (schema === null) {
      // Otherwise the getter would parse the attribute again
      this.removeAttribute('schema');
    }
    this.schemaValue = schema;
    this.handle?.setLanguage(this.language, schema);
  }

  get readOnly(): boolean {
    return (
      this.hasAttribute('readonly') ||
      this.textarea.readOnly ||
      this.textarea.disabled
    );
  }

  set readOnly(readOnly: boolean) {
    this.toggleAttribute('readonly', readOnly);
  }

  get value(): string {
    return this.view?.state.doc.toString() ?? this.textarea.value;
  }

  set value(value: string) {
    if (!this.view) {
      this.textarea.value = value;
      return;
    }
    // A host bound to the value hands back each edit it’s told about
    if (value !== this.value) {
      this.replaceRange(0, this.view.state.doc.length, value);
    }
  }

  /** Resolves once CodeMirror has loaded and the editor is shown. */
  get ready(): Promise<void> {
    return this.starting ?? Promise.resolve();
  }

  replaceRange(from: number, to: number, text: string): void {
    if (!this.view) {
      const value = this.textarea.value;
      this.textarea.value = value.slice(0, from) + text + value.slice(to);
      return;
    }
    this.view.dispatch({changes: {from, to, insert: text}});
  }

  override focus(options?: FocusOptions): void {
    if (this.view) {
      this.view.focus();
    } else {
      this.textarea.focus(options);
    }
  }

  /**
   * Adds an element to the editor’s accessible name. `<craft-field>` calls this
   * with its label.
   */
  addToAriaLabelledBy(
    element: HTMLElement,
    config?: {idPrefix?: string}
  ): void {
    this.addReference(this.labelledBy, element, config?.idPrefix ?? 'label');
  }

  removeFromAriaLabelledBy(element: HTMLElement): void {
    this.labelledBy.delete(element);
    this.syncContentAttributes();
  }

  /**
   * Adds an element to the editor’s accessible description. `<craft-field>`
   * calls this with its instructions and errors.
   */
  addToAriaDescribedBy(
    element: HTMLElement,
    config?: {idPrefix?: string}
  ): void {
    this.addReference(this.describedBy, element, config?.idPrefix ?? 'desc');
  }

  removeFromAriaDescribedBy(element: HTMLElement): void {
    this.describedBy.delete(element);
    this.syncContentAttributes();
  }

  private addReference(
    set: Set<HTMLElement>,
    element: HTMLElement,
    idPrefix: string
  ): void {
    element.id ||= `${idPrefix}-${Math.random().toString(36).slice(2, 10)}`;
    set.add(element);
    this.syncContentAttributes();
  }

  private syncContentAttributes(): void {
    this.handle?.setContentAttributes(this.contentAttributes(this.textarea));
  }

  connectedCallback(): void {
    this.starting ??= this.start();
  }

  disconnectedCallback(): void {
    // Moving the element disconnects and reconnects it, so wait a tick
    queueMicrotask(() => {
      if (!this.isConnected) {
        this.stop();
      }
    });
  }

  attributeChangedCallback(name: string): void {
    if (name === 'schema') {
      this.schemaValue = null;
    }
    if (name === 'readonly') {
      this.handle?.setReadOnly(this.readOnly);
    } else {
      this.handle?.setLanguage(this.language, this.schema);
    }
  }

  private async start(): Promise<void> {
    const textarea = this.textarea;
    const skeleton = this.showSkeleton(textarea);
    let createCodeEditorView: typeof import('./code-editor-view').createCodeEditorView;
    try {
      ({createCodeEditorView} = await import('./code-editor-view'));
    } catch (error) {
      // Fall back to the textarea, and try again the next time it connects
      skeleton.remove();
      textarea.hidden = false;
      textarea.style.display = '';
      this.starting = null;
      throw error;
    }
    if (!this.isConnected || this.handle) {
      skeleton.remove();
      return;
    }

    this.container = document.createElement('div');
    skeleton.replaceWith(this.container);

    this.handle = createCodeEditorView({
      parent: this.container,
      // CodeMirror would follow the slot into `craft-field`’s shadow root and
      // put its styles there, where they don’t reach slotted content
      root: this.getRootNode() as Document | ShadowRoot,
      doc: textarea.value,
      language: this.language,
      schema: this.schema,
      readOnly: this.readOnly,
      maxHeight: this.getAttribute('max-height'),
      tabSize: Number(this.getAttribute('tab-size')) || undefined,
      rows: textarea.rows,
      contentAttributes: this.contentAttributes(textarea),
      onChange: (value) => {
        textarea.value = value;
        textarea.dispatchEvent(new Event('input', {bubbles: true}));
        textarea.dispatchEvent(new Event('change', {bubbles: true}));
      },
      onPaste: (detail) => {
        this.dispatchEvent(
          new CustomEvent<CodeEditorPasteDetail>('code-editor-paste', {
            detail,
            bubbles: true,
          })
        );
      },
    });

    // Keep the editor in step with the textarea’s state and validation
    this.observer = new MutationObserver(() => {
      this.handle?.setReadOnly(this.readOnly);
      this.syncContentAttributes();
    });
    this.observer.observe(textarea, {
      attributeFilter: [
        'readonly',
        'disabled',
        'required',
        'aria-label',
        'aria-labelledby',
        'aria-describedby',
        'aria-invalid',
        'aria-required',
      ],
    });

    // The label points at the hidden textarea, so focus the editor instead
    this.label = textarea.id
      ? document.querySelector<HTMLLabelElement>(
          `label[for="${CSS.escape(textarea.id)}"]`
        )
      : null;
    this.label?.addEventListener('click', this.focusFromLabel);

    // A form reset changes the textarea's value without any events
    this.form = textarea.form;
    this.form?.addEventListener('reset', this.syncAfterReset);
  }

  /**
   * Hides the textarea behind a placeholder with a bar for each line of code,
   * sized like the editor, until CodeMirror loads.
   */
  private showSkeleton(textarea: HTMLTextAreaElement): HTMLElement {
    const lines = textarea.value.split('\n');
    const skeleton = document.createElement('div');
    skeleton.className = 'code-editor-skeleton';
    skeleton.classList.toggle('readonly', this.readOnly);
    skeleton.classList.toggle('with-lint-gutter', this.language === 'json');
    skeleton.style.setProperty('--lines', String(lines.length));
    skeleton.style.setProperty('--rows', String(textarea.rows));
    skeleton.style.setProperty('--digits', String(String(lines.length).length));
    const maxHeight = this.getAttribute('max-height');
    if (maxHeight) {
      skeleton.style.setProperty('--max-height', maxHeight);
    }
    const label = document.createElement('span');
    label.className = 'sr-only';
    label.textContent = t('Loading');

    const gutter = document.createElement('div');
    gutter.className = 'code-editor-skeleton-gutter';
    const content = document.createElement('div');
    content.className = 'code-editor-skeleton-content';
    for (const line of lines.slice(0, 100)) {
      const bar = document.createElement('span');
      bar.className = 'code-editor-skeleton-line';
      const code = line.trimStart();
      if (code) {
        bar.style.setProperty('--indent', String(line.length - code.length));
        bar.style.setProperty(
          '--length',
          String(Math.min(code.trimEnd().length, 100))
        );
      } else {
        bar.classList.add('empty');
      }
      content.append(bar);
    }
    gutter.setAttribute('aria-hidden', 'true');
    content.setAttribute('aria-hidden', 'true');
    skeleton.append(label, gutter, content);

    textarea.after(skeleton);
    textarea.hidden = true;
    textarea.style.display = 'none';
    return skeleton;
  }

  private focusFromLabel = (event: MouseEvent): void => {
    event.preventDefault();
    this.focus();
  };

  private syncAfterReset = (event: Event): void => {
    // The form resets its fields after the event, unless it's canceled
    setTimeout(() => {
      if (!event.defaultPrevented && this.view) {
        this.value = this.textarea.value;
      }
    });
  };

  private stop(): void {
    this.observer?.disconnect();
    this.observer = null;
    this.label?.removeEventListener('click', this.focusFromLabel);
    this.label = null;
    this.form?.removeEventListener('reset', this.syncAfterReset);
    this.form = null;
    this.handle?.view.destroy();
    this.handle = null;
    this.starting = null;
    this.container?.remove();
    this.container = null;
    if (this.textareaElement) {
      this.textareaElement.hidden = false;
      this.textareaElement.style.display = '';
    }
  }

  /** Gives the editor the textarea’s accessible name and description. */
  private contentAttributes(
    textarea: HTMLTextAreaElement
  ): Record<string, string> {
    const attributes: Record<string, string> = {};
    const ids = (attribute: string, set: Set<HTMLElement>) =>
      [
        ...(textarea.getAttribute(attribute)?.split(/\s+/) ?? []),
        ...[...set].filter((el) => el.isConnected).map((el) => el.id),
      ]
        .filter((id, i, all) => id && all.indexOf(id) === i)
        .join(' ');

    const label =
      this.getAttribute('label') ?? textarea.getAttribute('aria-label');
    const labelledBy =
      ids('aria-labelledby', this.labelledBy) || this.labelId(textarea);
    if (label) {
      attributes['aria-label'] = label;
    } else if (labelledBy) {
      attributes['aria-labelledby'] = labelledBy;
    }
    const describedBy = ids('aria-describedby', this.describedBy);
    if (describedBy) {
      attributes['aria-describedby'] = describedBy;
    }
    const invalid = textarea.getAttribute('aria-invalid');
    if (invalid) {
      attributes['aria-invalid'] = invalid;
    }
    if (
      textarea.required ||
      textarea.getAttribute('aria-required') === 'true'
    ) {
      attributes['aria-required'] = 'true';
    }
    return attributes;
  }

  private labelId(textarea: HTMLTextAreaElement): string | null {
    const ids = [textarea.id, this.id].filter(Boolean);
    for (const id of ids) {
      const label = document.querySelector<HTMLLabelElement>(
        `label[for="${CSS.escape(id)}"]`
      );
      if (label) {
        label.id ||= `${id}-label`;
        return label.id;
      }
    }
    return null;
  }
}

if (!customElements.get('craft-code-editor')) {
  customElements.define('craft-code-editor', CraftCodeEditor);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-code-editor': CraftCodeEditor;
  }
}
