import {basicSetup} from 'codemirror';
import {
  autocompletion,
  type Completion,
  type CompletionContext,
  type CompletionResult,
} from '@codemirror/autocomplete';
import {indentUnit} from '@codemirror/language';
import {css} from '@codemirror/lang-css';
import {javascript} from '@codemirror/lang-javascript';
import {json, jsonParseLinter} from '@codemirror/lang-json';
import {linter, lintGutter, type Diagnostic} from '@codemirror/lint';
import {
  Compartment,
  EditorState,
  Prec,
  type Extension,
} from '@codemirror/state';
import {EditorView, hoverTooltip, type ViewUpdate} from '@codemirror/view';
import {
  getLanguageService,
  TextDocument,
  type MarkupContent,
  type MarkedString,
} from 'vscode-json-languageservice';

export type CodeEditorLanguage = 'json' | 'javascript' | 'css' | null;

export interface CodeEditorViewOptions {
  parent: HTMLElement;
  root?: Document | ShadowRoot;
  doc: string;
  language: CodeEditorLanguage;
  schema: object | null;
  readOnly: boolean;
  tabSize?: number;
  maxHeight?: string | null;
  /** Lines of space to show, like a textarea’s `rows`. */
  rows?: number;
  contentAttributes: Record<string, string>;
  onChange: (value: string) => void;
  onPaste: (range: {from: number; to: number; text: string}) => void;
}

export interface CodeEditorViewHandle {
  view: EditorView;
  setLanguage(language: CodeEditorLanguage, schema: object | null): void;
  setReadOnly(readOnly: boolean): void;
  setContentAttributes(attributes: Record<string, string>): void;
}

const theme = EditorView.theme({
  '&': {
    border:
      'var(--c-form-control-border-width) var(--c-form-control-border-style) var(--c-form-control-border-color)',
    borderRadius: 'var(--c-form-control-radius)',
    background: 'var(--c-form-control-fill)',
    color: 'var(--c-form-control-text)',
    fontSize: '13px',
  },
  '&.cm-focused': {
    outline:
      'var(--c-focus-outline-width) var(--c-focus-outline-style) var(--c-color-focus-outline)',
    outlineOffset: 'var(--c-focus-outline-offset)',
  },
  '.cm-scroller': {
    fontFamily: 'var(--c-font-mono, monospace)',
    lineHeight: '1.5',
    minHeight: '70px',
  },
  '.cm-gutters': {
    borderStartStartRadius: 'var(--c-form-control-radius)',
    borderEndStartRadius: 'var(--c-form-control-radius)',
  },
  '.cm-tooltip': {
    maxWidth: '500px',
  },
  '.cm-tooltip-hover .cm-code-editor-docs': {
    padding: '4px 8px',
    whiteSpace: 'pre-wrap',
    overflowWrap: 'anywhere',
  },
  '.cm-completionInfo': {
    whiteSpace: 'pre-wrap',
    overflowWrap: 'anywhere',
  },
});

const readOnlyTheme = EditorView.theme({
  '&': {
    background: 'var(--c-surface-sunken)',
  },
});

/**
 * Returns the range that a paste inserted, in the updated document. With
 * several cursors, it’s the insertion at the main cursor.
 */
function pastedRange(
  update: ViewUpdate
): {from: number; to: number; text: string} | null {
  if (!update.transactions.some((tr) => tr.isUserEvent('input.paste'))) {
    return null;
  }
  const head = update.state.selection.main.head;
  let range = null as {from: number; to: number} | null;
  update.changes.iterChangedRanges((_fromA, _toA, fromB, toB) => {
    if (!range || toB === head) {
      range = {from: fromB, to: toB};
    }
  });
  if (!range) {
    return null;
  }
  const {from, to} = range;
  return {from, to, text: update.state.sliceDoc(from, to)};
}

/**
 * Renders the Markdown that the JSON language service returns for docs,
 * which is escaped text with links.
 */
function docsToDom(markdown: string): HTMLElement {
  const el = document.createElement('div');
  el.className = 'cm-code-editor-docs';
  const pattern = /\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)|(https?:\/\/[^\s)]+)/g;
  const text = markdown.replace(/\\([\\`*_{}[\]()#+\-.!|<>])/g, '$1');
  let last = 0;
  for (const match of text.matchAll(pattern)) {
    el.append(text.slice(last, match.index));
    const a = document.createElement('a');
    a.href = match[2] ?? match[3] ?? '';
    a.textContent = match[1] ?? match[3] ?? '';
    a.target = '_blank';
    a.rel = 'noopener';
    el.append(a);
    last = match.index + match[0].length;
  }
  el.append(text.slice(last));
  return el;
}

function docsText(
  docs: string | MarkupContent | MarkedString | undefined
): string | null {
  if (!docs) {
    return null;
  }
  return typeof docs === 'string' ? docs : docs.value;
}

/**
 * Turns a language service insert text into plain text for the position it’s
 * inserted at: drops snippet placeholders such as `$1` and `${1:default}`,
 * indents it like the current line with the editor’s indent unit, and returns
 * where the cursor goes (the first placeholder, or the end).
 */
export function prepareInsert(
  state: EditorState,
  pos: number,
  text: string,
  snippet: boolean
): {insert: string; cursor: number} {
  const mark = '\u0000';
  if (snippet) {
    let marked = false;
    text = text
      .replace(
        /(?<!\\)\$(?:\{\d+:([^}]*)\}|\d+)/g,
        (_match, value: string = '') => {
          if (marked) {
            return value;
          }
          marked = true;
          return mark + value;
        }
      )
      .replace(/\\([$}\\])/g, '$1');
  }
  const lineIndent = /^\s*/.exec(state.doc.lineAt(pos).text)![0];
  const unit = state.facet(indentUnit);
  text = text
    .replace(/\t/g, unit)
    .split('\n')
    .map((line, i) => (i === 0 ? line : lineIndent + line))
    .join('\n');
  const cursor = text.indexOf(mark);
  return cursor === -1
    ? {insert: text, cursor: text.length}
    : {insert: text.replace(mark, ''), cursor};
}

/**
 * Returns the extensions that validate a JSON document against a schema, and
 * suggest and describe its properties and values.
 */
function jsonSchemaExtensions(schema: object): Extension {
  const service = getLanguageService({});
  service.configure({
    validate: true,
    allowComments: false,
    schemas: [
      {uri: 'craft://code-editor/schema.json', fileMatch: ['*'], schema},
    ],
  });

  const parse = (state: EditorState) => {
    const doc = TextDocument.create(
      'craft://code-editor/value.json',
      'json',
      1,
      state.doc.toString()
    );
    return {doc, json: service.parseJSONDocument(doc)};
  };

  const complete = async (
    context: CompletionContext
  ): Promise<CompletionResult | null> => {
    const {doc, json} = parse(context.state);
    const list = await service.doComplete(
      doc,
      doc.positionAt(context.pos),
      json
    );
    if (!list || !list.items.length) {
      return null;
    }
    let start = context.pos;
    for (const item of list.items) {
      const edit = item.textEdit;
      const range = edit && ('range' in edit ? edit.range : edit.replace);
      if (range) {
        start = Math.min(start, doc.offsetAt(range.start));
      }
    }
    // Property names are suggested without quotes, so match what’s typed
    // after an opening quote against them
    const quoted = context.state.sliceDoc(start, start + 1) === '"';
    const from =
      quoted && !list.items[0]!.label.startsWith('"') ? start + 1 : start;

    const options: Completion[] = list.items.map((item) => {
      const edit = item.textEdit;
      const raw = edit ? edit.newText : (item.insertText ?? item.label);
      const range = edit && ('range' in edit ? edit.range : edit.replace);
      // Where the edit ends, such as after the rest of a property name
      const editEnd = range ? doc.offsetAt(range.end) : null;
      const snippet = item.insertTextFormat === 2;
      const info = docsText(item.documentation);
      return {
        label: item.label,
        detail: item.detail,
        info: info ? () => docsToDom(info) : undefined,
        type: item.kind === 10 ? 'property' : 'constant',
        apply: (view, _completion, matchFrom, matchTo) => {
          const replaceFrom = matchFrom - (from - start);
          let replaceTo = matchTo;
          if (editEnd !== null) {
            // Shift the edit’s end by what’s been typed since the completions were listed
            replaceTo = Math.max(matchTo, editEnd + (matchTo - context.pos));
          } else if (
            quoted &&
            view.state.sliceDoc(replaceTo, replaceTo + 1) === '"'
          ) {
            // Replace the string’s closing quote too, such as one added by closeBrackets()
            replaceTo++;
          }
          const {insert, cursor} = prepareInsert(
            view.state,
            replaceFrom,
            raw,
            snippet
          );
          view.dispatch({
            changes: {from: replaceFrom, to: replaceTo, insert},
            selection: {anchor: replaceFrom + cursor},
            userEvent: 'input.complete',
          });
        },
      };
    });
    return {from, options, validFor: /^"?[\w$-]*$/};
  };

  const lint = async (view: EditorView): Promise<Diagnostic[]> => {
    const {doc, json} = parse(view.state);
    const diagnostics = await service.doValidation(doc, json);
    return diagnostics.map((d) => ({
      from: doc.offsetAt(d.range.start),
      to: doc.offsetAt(d.range.end),
      severity: d.severity === 1 ? ('error' as const) : ('warning' as const),
      message: typeof d.message === 'string' ? d.message : d.message.value,
    }));
  };

  const hover = hoverTooltip(async (view, pos) => {
    const {doc, json} = parse(view.state);
    const result = await service.doHover(doc, doc.positionAt(pos), json);
    if (!result) {
      return null;
    }
    const contents = Array.isArray(result.contents)
      ? result.contents
      : [result.contents];
    const text = contents.map(docsText).filter(Boolean).join('\n\n');
    if (!text) {
      return null;
    }
    return {
      pos: result.range ? doc.offsetAt(result.range.start) : pos,
      end: result.range ? doc.offsetAt(result.range.end) : pos,
      create: () => ({dom: docsToDom(text)}),
    };
  });

  return [
    linter(lint, {delay: 300}),
    autocompletion({override: [complete]}),
    hover,
  ];
}

function languageExtensions(
  language: CodeEditorLanguage,
  schema: object | null
): Extension {
  switch (language) {
    case 'json':
      return [
        json(),
        lintGutter(),
        schema
          ? jsonSchemaExtensions(schema)
          : linter(jsonParseLinter(), {delay: 300}),
      ];
    case 'javascript':
      return javascript();
    case 'css':
      return css();
    default:
      return [];
  }
}

function readOnlyExtensions(readOnly: boolean): Extension {
  return readOnly ? [EditorState.readOnly.of(true), readOnlyTheme] : [];
}

/**
 * Creates a CodeMirror 6 editor. The Tab key moves focus out of it, rather
 * than indenting, so keyboard users can always leave it.
 */
export function createCodeEditorView(
  options: CodeEditorViewOptions
): CodeEditorViewHandle {
  const languageCompartment = new Compartment();
  const readOnlyCompartment = new Compartment();
  const attributesCompartment = new Compartment();
  const tabSize = options.tabSize ?? 2;

  const view = new EditorView({
    parent: options.parent,
    root: options.root,
    doc: options.doc,
    extensions: [
      basicSetup,
      theme,
      EditorState.tabSize.of(tabSize),
      indentUnit.of(' '.repeat(tabSize)),
      attributesCompartment.of(
        EditorView.contentAttributes.of(options.contentAttributes)
      ),
      languageCompartment.of(
        languageExtensions(options.language, options.schema)
      ),
      readOnlyCompartment.of(readOnlyExtensions(options.readOnly)),
      options.rows
        ? // Outranks the base theme’s minimum height
          Prec.high(
            EditorView.theme({
              '.cm-scroller': {
                minHeight: `calc(${options.rows} * 1.5em + 8px)`,
              },
            })
          )
        : [],
      options.maxHeight
        ? EditorView.theme({'.cm-scroller': {maxHeight: options.maxHeight}})
        : [],
      EditorView.updateListener.of((update) => {
        if (update.docChanged) {
          options.onChange(update.state.doc.toString());
          const paste = pastedRange(update);
          if (paste) {
            options.onPaste(paste);
          }
        }
      }),
    ],
  });

  return {
    view,
    setLanguage: (language, schema) =>
      view.dispatch({
        effects: languageCompartment.reconfigure(
          languageExtensions(language, schema)
        ),
      }),
    setReadOnly: (readOnly) =>
      view.dispatch({
        effects: readOnlyCompartment.reconfigure(readOnlyExtensions(readOnly)),
      }),
    setContentAttributes: (attributes) =>
      view.dispatch({
        effects: attributesCompartment.reconfigure(
          EditorView.contentAttributes.of(attributes)
        ),
      }),
  };
}
