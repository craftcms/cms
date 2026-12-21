import type {StoryContext} from '@storybook/web-components-vite';
import {render} from 'lit';

const VOID_ELEMENTS = new Set([
  'area',
  'base',
  'br',
  'col',
  'embed',
  'hr',
  'img',
  'input',
  'link',
  'meta',
  'source',
  'track',
  'wbr',
]);

/** Elements whose whitespace is part of their content. */
const PREFORMATTED = new Set(['pre', 'textarea', 'style', 'script']);

const INDENT = '  ';
const LINE_LENGTH = 80;

/** Past this, such as in a permutation grid, the story's own code says more. */
const MAX_LINES = 150;

const escapeAttribute = (value: string) =>
  value.replace(/&/g, '&amp;').replace(/"/g, '&quot;');

const escapeText = (value: string) =>
  value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** Attributes whose empty value means something, so it stays written out. */
const VALUED_ATTRIBUTES = new Set(['value', 'alt', 'label', 'placeholder']);

/** Long inline data, such as a generated SVG, shortened to its type. */
const shorten = (value: string) =>
  value.startsWith('data:') && value.length > LINE_LENGTH
    ? `${value.slice(0, value.indexOf(',') + 1)}…`
    : value;

function openTag(element: Element): string {
  const tag = element.localName;
  const attributes = Array.from(element.attributes, ({name, value}) =>
    value === '' && !VALUED_ATTRIBUTES.has(name)
      ? name
      : `${name}="${escapeAttribute(shorten(value))}"`
  );
  return attributes.length ? `<${tag} ${attributes.join(' ')}>` : `<${tag}>`;
}

/** Wraps words to the line length, each line starting with `pad`. */
function wrap(text: string, pad: string): string[] {
  const lines: string[] = [];
  let line = '';
  for (const word of text.split(' ')) {
    if (line && pad.length + line.length + 1 + word.length > LINE_LENGTH) {
      lines.push(pad + line);
      line = word;
    } else {
      line = line ? `${line} ${word}` : word;
    }
  }
  return line ? [...lines, pad + line] : lines;
}

/** The node on one line, or `null` if it needs more than one. */
function formatInline(node: Node): string | null {
  if (node.nodeType === Node.COMMENT_NODE) {
    return '';
  }
  if (node.nodeType === Node.TEXT_NODE) {
    return escapeText(node.textContent?.replace(/\s+/g, ' ') ?? '');
  }
  if (!(node instanceof Element) || PREFORMATTED.has(node.localName)) {
    return null;
  }
  const open = openTag(node);
  if (VOID_ELEMENTS.has(node.localName)) {
    return open;
  }
  let inner = '';
  for (const child of node.childNodes) {
    const part = formatInline(child);
    if (part === null) {
      return null;
    }
    inner += part;
  }
  return `${open}${inner.trim()}</${node.localName}>`;
}

const hasText = (node: Node) =>
  Array.from(node.childNodes).some(
    (child) => child.nodeType === Node.TEXT_NODE && !!child.textContent?.trim()
  );

function formatNode(node: Node, depth: number): string[] {
  const pad = INDENT.repeat(depth);

  if (node.nodeType === Node.TEXT_NODE) {
    const text = node.textContent?.replace(/\s+/g, ' ').trim();
    return text ? wrap(escapeText(text), pad) : [];
  }

  if (!(node instanceof Element)) {
    return [];
  }

  const tag = node.localName;
  const open = openTag(node);

  if (VOID_ELEMENTS.has(tag)) {
    return [pad + open];
  }

  if (PREFORMATTED.has(tag)) {
    return [pad + open + node.innerHTML + `</${tag}>`];
  }

  const inline = formatInline(node);
  if (inline !== null && pad.length + inline.length <= LINE_LENGTH) {
    return [pad + inline];
  }

  // Text mixed with inline elements reads as one run of words.
  const inner =
    hasText(node) &&
    Array.from(node.childNodes)
      .map(formatInline)
      .reduce<string | null>(
        (run, part) => (run === null || part === null ? null : run + part),
        ''
      );

  return [
    pad + open,
    ...(typeof inner === 'string'
      ? wrap(inner.replace(/\s+/g, ' ').trim(), pad + INDENT)
      : Array.from(node.childNodes).flatMap((child) =>
          formatNode(child, depth + 1)
        )),
    `${pad}</${tag}>`,
  ];
}

type LitConstructor = CustomElementConstructor & {
  elementProperties?: Map<string, {attribute?: boolean | string}>;
};

/**
 * Writes the properties a story's args set back to their attributes. Args are
 * assigned as properties, so they wouldn't show in the markup otherwise.
 */
function reflectArgs(root: Node, tag: string, args: Record<string, unknown>) {
  const ctor = customElements.get(tag) as LitConstructor | undefined;
  if (!ctor?.elementProperties) {
    return;
  }
  const elements = [
    ...(root instanceof Element && root.localName === tag ? [root] : []),
    ...(root instanceof Element || root instanceof DocumentFragment
      ? root.querySelectorAll(tag)
      : []),
  ];
  for (const element of elements) {
    for (const [name, value] of Object.entries(args)) {
      const options = ctor.elementProperties.get(name);
      if (!options || options.attribute === false) {
        continue;
      }
      const attribute = options.attribute ?? true;
      const attributeName =
        typeof attribute === 'string' ? attribute : name.toLowerCase();
      if (element.hasAttribute(attributeName)) {
        continue;
      }
      if (value === true) {
        element.setAttribute(attributeName, '');
      } else if (
        (typeof value === 'string' && value !== '') ||
        typeof value === 'number'
      ) {
        element.setAttribute(attributeName, String(value));
      }
    }
  }
}

/**
 * Shows a component story's source as the markup it renders, so stories built
 * by a helper or with interpolated content still show plain HTML. Stories with
 * no `component`, such as the token pages, keep their own code.
 */
export function renderedMarkup(code: string, context: StoryContext): string {
  if (!context.component) {
    return code;
  }

  try {
    const result: unknown = context.originalStoryFn(context.args, context);
    const container = document.createElement('div');

    if (result instanceof Node) {
      // Cloning copies attributes, not properties, so reflect them first.
      reflectArgs(result, context.component, context.args);
      container.append(result.cloneNode(true));
    } else if (typeof result === 'string') {
      container.innerHTML = result;
    } else {
      render(result, container);
    }

    const markup = Array.from(container.childNodes)
      .flatMap((child) => formatNode(child, 0))
      .join('\n');

    return markup && markup.split('\n').length <= MAX_LINES ? markup : code;
  } catch {
    return code;
  }
}
