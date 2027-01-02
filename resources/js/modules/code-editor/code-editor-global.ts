import type {CodeEditorLanguage} from './code-editor-view';
import type {CodeEditorPasteDetail, CraftCodeEditor} from './code-editor';
import './code-editor';

export interface CodeEditorSettings {
  language?: CodeEditorLanguage;
  schema?: object | null;
  value?: string | null;
  readOnly?: boolean;
  label?: string | null;
  maxHeight?: string | null;
  tabSize?: number;
}

type Handler = (event: CodeEditorPasteDetail | Record<string, never>) => void;

/**
 * Turns a textarea, or a container for one, into a `<craft-code-editor>`,
 * with the same API as Craft 5’s `Craft.CodeEditor`:
 *
 * ```js
 * const editor = new Craft.CodeEditor(textarea, {language: 'json'});
 * editor.on('change', () => console.log(editor.getValue()));
 * ```
 */
export class CodeEditor {
  readonly element: CraftCodeEditor;
  readonly textarea: HTMLTextAreaElement;

  /** Whether the editor was given a textarea, rather than a container for one. */
  private readonly wrapsTextarea: boolean;

  constructor(
    container: string | HTMLElement | ArrayLike<HTMLElement>,
    settings: CodeEditorSettings = {}
  ) {
    const target =
      typeof container === 'string'
        ? document.querySelector<HTMLElement>(container)
        : container instanceof HTMLElement
          ? container
          : container[0];
    if (!target) {
      throw new Error('Code editor container not found.');
    }
    this.wrapsTextarea = target instanceof HTMLTextAreaElement;
    const textarea = this.wrapsTextarea
      ? (target as HTMLTextAreaElement)
      : document.createElement('textarea');
    this.textarea = textarea;

    const element = document.createElement('craft-code-editor');
    if (settings.language) {
      element.setAttribute('language', settings.language);
    }
    if (settings.readOnly) {
      element.setAttribute('readonly', '');
    }
    if (settings.label) {
      element.setAttribute('label', settings.label);
    }
    if (settings.maxHeight) {
      element.setAttribute('max-height', settings.maxHeight);
    }
    if (settings.tabSize) {
      element.setAttribute('tab-size', String(settings.tabSize));
    }
    if (settings.schema) {
      element.schema = settings.schema;
    }
    if (settings.value != null) {
      textarea.value = settings.value;
    }
    if (this.wrapsTextarea) {
      // Move the textarea in before the element connects, so it starts with it
      const parent = textarea.parentNode;
      const next = textarea.nextSibling;
      element.append(textarea);
      parent?.insertBefore(element, next);
    } else {
      element.append(textarea);
      target.append(element);
    }
    this.element = element;
  }

  get view() {
    return this.element.view;
  }

  get language(): CodeEditorLanguage {
    return this.element.language;
  }

  get schema(): object | null {
    return this.element.schema;
  }

  /** Resolves once CodeMirror has loaded and the editor is shown. */
  get ready(): Promise<void> {
    return this.element.ready;
  }

  /**
   * Listens for `change`, after the value changes, or `paste`, after text is
   * pasted, with its `from`, `to`, and `text`.
   */
  on(event: 'change' | 'paste', handler: Handler): void {
    if (event === 'change') {
      this.textarea.addEventListener('input', () => handler({}));
    } else if (event === 'paste') {
      this.element.addEventListener('code-editor-paste', (e) =>
        handler((e as CustomEvent<CodeEditorPasteDetail>).detail)
      );
    }
  }

  getValue(): string {
    return this.element.value;
  }

  setValue(value: string): void {
    this.element.value = value;
  }

  replaceRange(from: number, to: number, text: string): void {
    this.element.replaceRange(from, to, text);
  }

  setLanguage(
    language: CodeEditorLanguage,
    schema: object | null = null
  ): void {
    this.element.schema = schema;
    this.element.language = language;
  }

  setReadOnly(readOnly: boolean): void {
    this.element.readOnly = readOnly;
  }

  focus(): void {
    this.element.focus();
  }

  destroy(): void {
    if (this.wrapsTextarea) {
      this.element.before(this.textarea);
    }
    this.element.remove();
  }
}
