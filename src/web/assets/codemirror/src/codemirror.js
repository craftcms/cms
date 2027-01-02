/** global: Craft, Garnish */
import {basicSetup} from 'codemirror';
import {autocompletion} from '@codemirror/autocomplete';
import {indentUnit, syntaxTree} from '@codemirror/language';
import {css} from '@codemirror/lang-css';
import {javascript, javascriptLanguage} from '@codemirror/lang-javascript';
import {json, jsonParseLinter} from '@codemirror/lang-json';
import {linter, lintGutter} from '@codemirror/lint';
import {Compartment, EditorState} from '@codemirror/state';
import {EditorView, hoverTooltip} from '@codemirror/view';
import {getLanguageService, TextDocument} from 'vscode-json-languageservice';

const theme = EditorView.theme({
  '&': {
    borderRadius: 'var(--input-border-radius)',
    border: 'var(--input-border)',
    background: 'var(--input-bg)',
    backgroundClip: 'padding-box',
    fontSize: '13px',
  },
  '&.cm-focused': {
    // Forced colors drop the focus ring’s box shadow but draw this outline
    outline: '2px solid transparent',
    boxShadow: 'var(--focus-ring)',
  },
  '.cm-scroller': {
    fontFamily:
      "SFMono-Regular, Consolas, 'Liberation Mono', Menlo, Courier, monospace",
    lineHeight: '1.5',
    minHeight: '70px',
  },
  '.cm-gutters': {
    borderStartStartRadius: 'var(--input-border-radius)',
    borderEndStartRadius: 'var(--input-border-radius)',
  },
  '.cm-tooltip': {
    maxWidth: '500px',
  },
  '.cm-tooltip-hover .cm-code-editor-docs': {
    padding: '4px 8px',
    whiteSpace: 'pre-wrap',
  },
  '.cm-completionInfo': {
    whiteSpace: 'pre-wrap',
  },
});

const readOnlyTheme = EditorView.theme({
  '&': {
    background: 'var(--gray-050)',
  },
});

/**
 * Returns the range that a paste inserted, in the updated document. With
 * several cursors, it’s the insertion at the main cursor.
 * @param {ViewUpdate} update
 * @returns {{from: number, to: number, text: string}|null}
 */
function pastedRange(update) {
  if (!update.transactions.some((tr) => tr.isUserEvent('input.paste'))) {
    return null;
  }
  const head = update.state.selection.main.head;
  let range = null;
  update.changes.iterChangedRanges((_fromA, _toA, fromB, toB) => {
    if (!range || toB === head) {
      range = {from: fromB, to: toB};
    }
  });
  return range && {...range, text: update.state.sliceDoc(range.from, range.to)};
}

/**
 * Renders the Markdown that the JSON language service returns for docs,
 * which is escaped text with links.
 */
function docsToDom(markdown) {
  const el = document.createElement('div');
  el.className = 'cm-code-editor-docs';
  const pattern = /\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)|(https?:\/\/[^\s)]+)/g;
  const text = markdown.replace(/\\([\\`*_{}[\]()#+\-.!|<>])/g, '$1');
  let last = 0;
  for (const match of text.matchAll(pattern)) {
    el.append(text.slice(last, match.index));
    const a = document.createElement('a');
    a.href = match[2] || match[3];
    a.textContent = match[1] || match[3];
    a.target = '_blank';
    a.rel = 'noopener';
    el.append(a);
    last = match.index + match[0].length;
  }
  el.append(text.slice(last));
  return el;
}

function docsText(docs) {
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
function prepareInsert(state, pos, text, snippet) {
  const mark = '\u0000';
  if (snippet) {
    let marked = false;
    text = text
      .replace(/(?<!\\)\$(?:\{\d+:([^}]*)\}|\d+)/g, (m, value = '') => {
        if (marked) {
          return value;
        }
        marked = true;
        return mark + value;
      })
      .replace(/\\([$}\\])/g, '$1');
  }
  const lineIndent = /^\s*/.exec(state.doc.lineAt(pos).text)[0];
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
function jsonSchemaExtensions(schema) {
  const service = getLanguageService({});
  service.configure({
    validate: true,
    allowComments: false,
    schemas: [
      {uri: 'craft://code-editor/schema.json', fileMatch: ['*'], schema},
    ],
  });

  const parse = (state) => {
    const doc = TextDocument.create(
      'craft://code-editor/value.json',
      'json',
      1,
      state.doc.toString()
    );
    return {doc, json: service.parseJSONDocument(doc)};
  };

  const complete = async (context) => {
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
      quoted && !list.items[0].label.startsWith('"') ? start + 1 : start;

    const options = list.items.map((item) => {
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
        apply: (view, completion, matchFrom, matchTo) => {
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

  const lint = async (view) => {
    const {doc, json} = parse(view.state);
    const diagnostics = await service.doValidation(doc, json);
    return diagnostics.map((d) => ({
      from: doc.offsetAt(d.range.start),
      to: doc.offsetAt(d.range.end),
      severity: d.severity === 1 ? 'error' : 'warning',
      message: d.message,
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

/**
 * Returns the schemas a schema stands for: itself, and whatever its `$ref`,
 * `allOf`, `anyOf`, and `oneOf` point to.
 */
function schemaBranches(root, schema, seen = new Set()) {
  if (!schema || typeof schema !== 'object') {
    return [];
  }
  const {$ref, allOf, anyOf, oneOf, ...own} = schema;
  const branches = [own];
  if ($ref && $ref.startsWith('#') && !seen.has($ref)) {
    const target = $ref
      .slice(1)
      .split('/')
      .filter(Boolean)
      .reduce(
        (node, part) => node?.[part.replace(/~1/g, '/').replace(/~0/g, '~')],
        root
      );
    branches.push(...schemaBranches(root, target, new Set([...seen, $ref])));
  }
  for (const list of [allOf, anyOf, oneOf]) {
    for (const item of list ?? []) {
      branches.push(...schemaBranches(root, item, seen));
    }
  }
  return branches;
}

/**
 * Returns the properties a schema allows at a path of property names, where
 * `[]` stands for an array’s items.
 */
function schemaProperties(root, path) {
  let schemas = schemaBranches(root, root);
  for (const part of path) {
    schemas = schemas.flatMap((schema) =>
      part === '[]'
        ? schemaBranches(root, schema.items)
        : schemaBranches(root, schema.properties?.[part])
    );
  }
  const properties = new Map();
  for (const schema of schemas) {
    for (const [name, property] of Object.entries(schema.properties ?? {})) {
      if (!properties.has(name)) {
        properties.set(name, schemaBranches(root, property));
      }
    }
  }
  return properties;
}

/**
 * Writes a value as a JavaScript literal, indented with tabs for
 * `prepareInsert()`.
 */
function jsLiteral(value, indent = '') {
  const inner = indent + '\t';
  if (Array.isArray(value)) {
    return value.length
      ? `[\n${value.map((v) => inner + jsLiteral(v, inner)).join(',\n')},\n${indent}]`
      : '[]';
  }
  if (value && typeof value === 'object') {
    const entries = Object.entries(value);
    return entries.length
      ? `{\n${entries
          .map(([k, v]) => `${inner}${jsKey(k)}: ${jsLiteral(v, inner)}`)
          .join(',\n')},\n${indent}}`
      : '{}';
  }
  if (typeof value === 'string') {
    return `'${value.replace(/[\\']/g, '\\$&').replace(/\n/g, '\\n')}'`;
  }
  return JSON.stringify(value);
}

function jsKey(name) {
  return /^[A-Za-z_$][\w$]*$/.test(name) ? name : jsLiteral(name);
}

/** Returns a property key node’s name, or null for computed keys. */
function jsKeyName(state, node) {
  if (node.name === 'PropertyDefinition' || node.name === 'PropertyName') {
    return state.sliceDoc(node.from, node.to);
  }
  if (node.name === 'String') {
    return state.sliceDoc(node.from + 1, node.to - 1);
  }
  return null;
}

/**
 * Returns the property names leading to an object literal from the outermost
 * one, such as the object a config function returns, or null when one can’t
 * be followed.
 */
function jsObjectPath(state, object) {
  const path = [];
  for (let node = object; node.parent; ) {
    const parent = node.parent;
    if (parent.name === 'ArrayExpression') {
      path.unshift('[]');
      node = parent;
    } else if (parent.name === 'Property') {
      const key = parent.firstChild;
      const name = key && key.from !== node.from ? jsKeyName(state, key) : null;
      if (name === null || parent.parent?.name !== 'ObjectExpression') {
        return null;
      }
      path.unshift(name);
      node = parent.parent;
    } else {
      break;
    }
  }
  return path;
}

/**
 * Returns the extensions that suggest and describe the properties of the
 * object literals in a JavaScript config, from a JSON schema.
 */
function jsSchemaExtensions(schema) {
  const docsFor = (branches) =>
    branches.map((b) => b.markdownDescription ?? b.description).find(Boolean) ??
    null;

  const complete = (context) => {
    const word = context.matchBefore(/['"]?[\w$]*/);
    if (!word || (word.from === word.to && !context.explicit)) {
      return null;
    }
    // Find the object literal the cursor is in, as long as it’s at a key
    let object = null;
    for (
      let node = syntaxTree(context.state).resolveInner(context.pos, -1),
        child = null;
      node;
      child = node, node = node.parent
    ) {
      if (node.name === 'ObjectExpression') {
        const key = child?.name === 'Property' ? child.firstChild : null;
        if (key && context.pos > key.to) {
          return null;
        }
        object = node;
        break;
      }
    }
    const path = object && jsObjectPath(context.state, object);
    if (!path) {
      return null;
    }

    const existing = new Set();
    for (let child = object.firstChild; child; child = child.nextSibling) {
      const key = child.name === 'Property' ? child.firstChild : null;
      if (key && !(key.from <= context.pos && context.pos <= key.to)) {
        existing.add(jsKeyName(context.state, key));
      }
    }

    const quoted = /^['"]/.test(word.text);
    const options = [...schemaProperties(schema, path)]
      .filter(([name]) => !existing.has(name))
      .map(([name, branches]) => {
        const info = docsFor(branches);
        const withDefault = branches.find((b) => 'default' in b);
        return {
          label: name,
          type: 'property',
          boost: 1,
          info: info ? () => docsToDom(info) : undefined,
          apply: (view, completion, matchFrom, matchTo) => {
            const {state} = view;
            const from = quoted ? matchFrom - 1 : matchFrom;
            // Replace the rest of the key too, such as when completing mid-word
            const rest = /^[\w$]*/.exec(state.sliceDoc(matchTo, matchTo + 200));
            let to = matchTo + rest[0].length;
            if (quoted && /['"]/.test(state.sliceDoc(to, to + 1))) {
              to++;
            }
            const after = state.sliceDoc(to, to + 200);
            let text = jsKey(name);
            if (!/^\s*:/.test(after)) {
              text += withDefault
                ? `: ${jsLiteral(withDefault.default)}`
                : ': ';
              if (withDefault && /^\s*['"\w$\[]/.test(after)) {
                text += ',';
              }
            }
            const {insert, cursor} = prepareInsert(state, from, text, false);
            view.dispatch({
              changes: {from, to, insert},
              selection: {anchor: from + cursor},
              userEvent: 'input.complete',
            });
          },
        };
      });
    return options.length
      ? {
          from: quoted ? word.from + 1 : word.from,
          options,
          validFor: /^[\w$]*$/,
        }
      : null;
  };

  const hover = hoverTooltip((view, pos, side) => {
    const node = syntaxTree(view.state).resolveInner(pos, side);
    const property = node.parent;
    if (
      property?.name !== 'Property' ||
      property.firstChild?.from !== node.from ||
      property.parent?.name !== 'ObjectExpression'
    ) {
      return null;
    }
    const name = jsKeyName(view.state, node);
    const path = name !== null && jsObjectPath(view.state, property.parent);
    const branches = path && schemaProperties(schema, path).get(name);
    const text = branches && docsFor(branches);
    return text
      ? {pos: node.from, end: node.to, create: () => ({dom: docsToDom(text)})}
      : null;
  });

  return [javascriptLanguage.data.of({autocomplete: complete}), hover];
}

function languageExtensions(language, schema) {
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
      return [javascript(), schema ? jsSchemaExtensions(schema) : []];
    case 'css':
      return [css()];
    default:
      return [];
  }
}

/**
 * Code editor, built on CodeMirror 6.
 *
 * ```js
 * const editor = new Craft.CodeEditor(textarea, {
 *   language: 'json',
 *   schema: {type: 'object'},
 * });
 * ```
 *
 * When the container is a `<textarea>`, the editor replaces it visually and
 * keeps its value up to date, so it submits with its form.
 *
 * The Tab key moves focus out of the editor, rather than indenting, so
 * keyboard users can always leave it.
 */
Craft.CodeEditor = Garnish.Base.extend(
  {
    $textarea: null,
    view: null,
    language: null,
    schema: null,
    _language: null,
    _readOnly: null,

    init: function (container, settings) {
      this.setSettings(settings, Craft.CodeEditor.defaults);
      container = $(container)[0];
      this.language = this.settings.language;
      this.schema = this.settings.schema;
      this._language = new Compartment();
      this._readOnly = new Compartment();

      let parent = container;
      let doc = this.settings.value ?? '';
      if (container.nodeName === 'TEXTAREA') {
        this.$textarea = $(container);
        doc = this.settings.value ?? container.value;
        // Submit what the editor shows, even if it’s never edited
        container.value = doc;
        parent = document.createElement('div');
        container.after(parent);
        // Replace the loading skeleton that `codeEditor` textareas render
        if (
          parent.nextElementSibling?.classList.contains('code-editor-skeleton')
        ) {
          parent.nextElementSibling.remove();
        }
        // Classes such as .fullwidth can override the hidden attribute
        container.hidden = true;
        container.style.display = 'none';
      }

      const labelledBy = this._labelledBy(container);
      // The label’s `for` points at the hidden textarea, so focus the editor instead
      this._label = container.id
        ? document.querySelector(`label[for="${CSS.escape(container.id)}"]`)
        : null;
      this._focusFromLabel = (event) => {
        event.preventDefault();
        this.focus();
      };
      this._label?.addEventListener('click', this._focusFromLabel);
      const contentAttributes = {};
      if (this.settings.label) {
        contentAttributes['aria-label'] = this.settings.label;
      } else if (labelledBy) {
        contentAttributes['aria-labelledby'] = labelledBy;
      }
      const describedBy = container.getAttribute('aria-describedby');
      if (describedBy) {
        contentAttributes['aria-describedby'] = describedBy;
      }

      this.view = new EditorView({
        parent,
        doc,
        extensions: [
          basicSetup,
          theme,
          EditorState.tabSize.of(this.settings.tabSize),
          indentUnit.of(' '.repeat(this.settings.tabSize)),
          EditorView.contentAttributes.of(contentAttributes),
          this._language.of(languageExtensions(this.language, this.schema)),
          this._readOnly.of(this._readOnlyExtensions(this.settings.readOnly)),
          this.settings.maxHeight
            ? EditorView.theme({
                '.cm-scroller': {maxHeight: this.settings.maxHeight},
              })
            : [],
          EditorView.updateListener.of((update) => {
            if (update.docChanged) {
              this._handleChange();
              const paste = pastedRange(update);
              if (paste) {
                this.trigger('paste', paste);
              }
            }
          }),
        ],
      });

      if (this.$textarea) {
        this.$textarea.data('codeEditor', this);
        // A form reset changes the textarea’s value without any events
        this._form = container.form;
        this._syncAfterReset = (event) => {
          // The form resets its fields after the event, unless it’s canceled
          setTimeout(() => {
            if (!event.defaultPrevented && this.view) {
              const value = this.$textarea.val();
              if (value !== this.getValue()) {
                this.setValue(value);
              }
            }
          });
        };
        this._form?.addEventListener('reset', this._syncAfterReset);
      }
    },

    _labelledBy: function (container) {
      const labelledBy = container.getAttribute('aria-labelledby');
      if (labelledBy) {
        return labelledBy;
      }
      if (!container.id) {
        return null;
      }
      const label = document.querySelector(
        `label[for="${CSS.escape(container.id)}"]`
      );
      if (!label) {
        return null;
      }
      if (!label.id) {
        label.id = `${container.id}-label`;
      }
      return label.id;
    },

    _readOnlyExtensions: function (readOnly) {
      return readOnly ? [EditorState.readOnly.of(true), readOnlyTheme] : [];
    },

    _handleChange: function () {
      if (this.$textarea) {
        this.$textarea.val(this.getValue());
        this.$textarea[0].dispatchEvent(new Event('input', {bubbles: true}));
        this.$textarea[0].dispatchEvent(new Event('change', {bubbles: true}));
      }
      this.trigger('change');
    },

    /**
     * Returns the editor’s value.
     * @returns {string}
     */
    getValue: function () {
      return this.view.state.doc.toString();
    },

    /**
     * Replaces the editor’s value.
     * @param {string} value
     */
    setValue: function (value) {
      this.replaceRange(0, this.view.state.doc.length, value);
    },

    /**
     * Replaces part of the editor’s value.
     * @param {number} from
     * @param {number} to
     * @param {string} text
     */
    replaceRange: function (from, to, text) {
      this.view.dispatch({changes: {from, to, insert: text}});
    },

    /**
     * Changes the editor’s language, and the JSON schema for the `json` language.
     * @param {string|null} language `json`, `javascript`, `css`, or `null`
     * @param {Object|null} [schema]
     */
    setLanguage: function (language, schema = null) {
      this.language = language;
      this.schema = schema;
      this.view.dispatch({
        effects: this._language.reconfigure(
          languageExtensions(language, schema)
        ),
      });
    },

    /**
     * Sets whether the editor is read-only.
     * @param {boolean} readOnly
     */
    setReadOnly: function (readOnly) {
      this.view.dispatch({
        effects: this._readOnly.reconfigure(this._readOnlyExtensions(readOnly)),
      });
    },

    focus: function () {
      this.view.focus();
    },

    destroy: function () {
      const parent = this.view.dom.parentNode;
      this._label?.removeEventListener('click', this._focusFromLabel);
      this._form?.removeEventListener('reset', this._syncAfterReset);
      this.view.destroy();
      if (this.$textarea) {
        this.$textarea.removeData('codeEditor');
        this.$textarea[0].hidden = false;
        this.$textarea[0].style.display = '';
        parent.remove();
      }
      this.base();
    },
  },
  {
    defaults: {
      language: null,
      schema: null,
      value: null,
      readOnly: false,
      label: null,
      tabSize: 2,
      maxHeight: null,
    },
  }
);
