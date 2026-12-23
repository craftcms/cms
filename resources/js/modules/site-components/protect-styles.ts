import type {CSSResultOrNative, LitElement} from 'lit';

const BOX = /^(margin|padding|border|box-sizing|outline)/;

const CONTROL =
  /^(margin|padding|border|box-sizing|outline|appearance|background-color|box-shadow|color|font|line-height)/;

/** Shorthands whose longhands read as empty when the value has a `var()` in it. */
const SHORTHANDS = [
  'margin',
  'margin-block',
  'margin-inline',
  'padding',
  'padding-block',
  'padding-inline',
  'border',
  'border-block',
  'border-inline',
  'border-block-start',
  'border-block-end',
  'border-inline-start',
  'border-inline-end',
  'border-width',
  'border-style',
  'border-color',
  'border-radius',
  'outline',
  'font',
];

const protectedSheets = new WeakSet<CSSStyleSheet>();

function protectedProperties(selector: string): RegExp | null {
  if (
    /::slotted\([^)]*(\[slot=["']?input["']?\]|\.form-control)/.test(selector)
  ) {
    return CONTROL;
  }

  return selector.includes(':host') || selector.includes('::slotted')
    ? BOX
    : null;
}

function protectRules(rules: CSSRuleList) {
  for (const rule of rules) {
    if (rule instanceof CSSStyleRule) {
      const properties = protectedProperties(rule.selectorText);

      if (properties) {
        for (const name of new Set([...SHORTHANDS, ...rule.style])) {
          const value = rule.style.getPropertyValue(name);

          if (value && properties.test(name)) {
            rule.style.setProperty(name, value, 'important');
          }
        }
      }

      protectRules(rule.cssRules);
    } else if (rule instanceof CSSGroupingRule) {
      protectRules(rule.cssRules);
    }
  }
}

function styleSheet(style: CSSResultOrNative): CSSStyleSheet | undefined {
  return style instanceof CSSStyleSheet ? style : style.styleSheet;
}

/**
 * Keeps a page's resets, such as `* {padding: 0}`, from undoing a component's
 * own box. Any page rule beats a component's `:host` and `::slotted()` rules,
 * unless they're `!important`.
 *
 * Instances share these stylesheets, so this restyles the ones already on the
 * page as well.
 */
export function protectStyles(element: CustomElementConstructor) {
  const styles = (element as unknown as typeof LitElement).elementStyles ?? [];

  for (const style of styles) {
    const sheet = styleSheet(style);

    if (sheet && !protectedSheets.has(sheet)) {
      protectedSheets.add(sheet);
      protectRules(sheet.cssRules);
    }
  }
}
