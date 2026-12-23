import {type InjectionKey, type Ref} from 'vue';
import type {ComboboxItem} from '@craftcms/ui/components/combobox/combobox';
import type {
  CanonicalUiValue,
  UiChange,
  UiControlPayload,
  UiNodePayload,
  UiPayload,
  UiValue,
  UiValues,
} from './types';
import type {ActionItems} from '@/common/types';

/**
 * Whether the page's table defaults to the `flush` appearance, spanning the
 * full container width.
 */
export const UiTableFlush: InjectionKey<Readonly<Ref<boolean>>> =
  Symbol('UiTableFlush');

export type UiControlBehavior = {
  comparisonValue: (value: UiValue) => UiValue;
};

/**
 * Lets a field's control rewrite the field's "⋮" menu with state only the
 * control has — a Matrix relabels "Copy all blocks" once blocks are selected.
 * Provided by each FieldNode, so a nested field's control reaches only its own
 * field's menu.
 */
export const FieldActionItems: InjectionKey<
  Ref<((items: ActionItems) => ActionItems) | undefined>
> = Symbol('FieldActionItems');

/**
 * Whether the surrounding field's label is visually hidden, so controls with
 * their own label chrome (e.g. `craft-select`) can hide theirs too.
 */
export const FieldLabelSrOnly: InjectionKey<Readonly<Ref<boolean>>> =
  Symbol('FieldLabelSrOnly');

/**
 * Reloads the UI an admin table belongs to after the table changes, when that
 * UI isn't the page's own — such as a form fetched for a modal.
 */
export const UiTableRefresh: InjectionKey<() => void> =
  Symbol('UiTableRefresh');

/**
 * Options the page has for the combobox at a path, in place of the ones the
 * server sent, such as suggestions that are only loaded once they're needed.
 */
export const UiComboboxOptions: InjectionKey<
  (path: string[]) => ComboboxItem[] | undefined
> = Symbol('UiComboboxOptions');

/**
 * A prefix for the ids of the fields and tab panels rendered within, for a form
 * shown beside another form with the same layout, such as the Compare screen's
 * two editors, so each id stays its own. See {@link scopedId}.
 */
export const UiFieldIdScope: InjectionKey<string> = Symbol('UiFieldIdScope');

/**
 * Where the outermost tab strip reports which of its tabs is selected, for the
 * page to follow, such as to hide its footer on a tab with nothing to save.
 */
export const UiActiveTab: InjectionKey<Ref<string | null> | null> =
  Symbol('UiActiveTab');

/**
 * Hears the outermost tab strip's `craft-before-tab-show` with the tab it
 * would show, for the page to cancel, such as to ask before leaving unsaved
 * changes for a tab with nothing to save.
 */
export const UiBeforeTabShow: InjectionKey<
  ((tab: UiNodePayload, event: Event) => void) | null
> = Symbol('UiBeforeTabShow');

/**
 * The value a control should render with.
 *
 * {@link valueAt} returns undefined when the path isn't in the tree, which
 * happens for a beat inside a nested UI: the payload describing a control can
 * arrive an emit ahead of the values filling it — a Matrix block the server has
 * just minted, a repeater whose identity the server has just rewritten. A
 * control whose value is a shape would reach into nothing and throw, and a
 * throw during render takes the whole field down with it.
 *
 * So the control's own declared empty value stands in until the real one lands.
 * `Control::emptyValue()` decides what empty means for each control, and ships
 * it in the payload; a control whose value is a scalar declares nothing and
 * still reads undefined, which is what those coerce anyway.
 *
 * Every path that hands a value to a control goes through here, so no control
 * has to remember to guard itself.
 */
export function controlValueAt(
  values: UiValue,
  // `emptyValue` is typed here and nowhere else: `UiControlPayload` omits it
  // on purpose — see the note there — and this is the only thing that reads it.
  control: {path: string[]; emptyValue?: unknown}
): UiValue {
  const value = valueAt(values, control.path);

  if (value !== undefined) {
    return value;
  }

  // SAFETY: what a Control ships as its empty value is a form value.
  return control.emptyValue as UiValue;
}

export function uiChangeFromEvent(change: UiChange | Event): UiChange | null {
  // A component that doesn't declare `change` lets the listener fall through
  // to its root, so a child component's own `change` payload — a condition
  // builder's config, say — can arrive here. Only a real UiChange counts.
  if (!(change instanceof Event)) {
    return isUiChange(change) ? change : null;
  }

  const detail = change instanceof CustomEvent ? change.detail : null;

  // Only a Control's own CustomEvent carries a UiChange. Plenty of other
  // CustomEvents bubble through a form — request lifecycle events put
  // `{elt, xhr, …}` in `detail` — and forwarding one as a change hands
  // listeners an object with no `path`.
  return isUiChange(detail) ? detail : null;
}

function isUiChange(value: unknown): value is UiChange {
  return (
    typeof value === 'object' &&
    value !== null &&
    Array.isArray((value as UiChange).path)
  );
}

/**
 * The id of the field wrapping a control, mirroring `UiHtmlRenderer::id()`
 * so both renderers agree on how a path becomes an id.
 *
 * PHP uses `rawurlencode`, which differs from `encodeURIComponent` on `!'()*` —
 * unreachable for ordinary field handles, but cheap to match exactly rather
 * than leave the two renderers free to disagree on an exotic path segment.
 */
export function fieldId(path: string[]): string {
  const encoded = path.map((segment) =>
    encodeURIComponent(segment).replace(
      /[!'()*]/g,
      (character) => `%${character.charCodeAt(0).toString(16).toUpperCase()}`
    )
  );

  return `ui-${encoded.join('-')}`;
}

/** An id within a {@link UiFieldIdScope}, when there is one. */
export function scopedId(scope: string | undefined, id: string): string {
  return scope ? `${scope}-${id}` : id;
}

/** The id of the control's own input, which sits inside that field. */
export function inputId(path: string[]): string {
  return `${fieldId(path)}-input`;
}

export function inputName(path: string[]): string {
  return `${path[0]}${path
    .slice(1)
    .map((segment) => `[${segment}]`)
    .join('')}`;
}

const ID_CHARACTERS =
  'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

function randomId(length = 10): string {
  let id = '';

  for (let index = 0; index < length; index++) {
    id += ID_CHARACTERS.charAt(
      Math.floor(Math.random() * ID_CHARACTERS.length)
    );
  }

  return id;
}

/**
 * Normalizes a string into an element id.
 *
 * A port of `CraftCms\Cms\Support\Html::id()`, which is what builds these ids
 * server-side — the markup a form renders carries ids the client then has to
 * address, so the two have to agree character for character.
 */
export function elementId(id = ''): string {
  // Placeholders pass through untouched, e.g. `__NAMESPACE__-fieldId`.
  if (/^__[A-Z_]+__/.test(id)) {
    return id;
  }

  const normalized = id
    // Drop invalid characters already sitting against a hyphen, so they don't
    // each become a hyphen of their own below.
    .replace(/(?<=-)[^A-Za-z0-9_.-]+|[^A-Za-z0-9_.-]+(?=-)/g, '')
    // Collapse whatever invalid characters are left into single hyphens.
    .replace(/[^A-Za-z0-9_.-]+/g, '-')
    .replace(/^-+|-+$/g, '');

  return normalized || randomId();
}

/**
 * Namespaces an element id.
 *
 * Mirrors `InputNamespace::namespaceId()`: the namespace and id are joined and
 * then normalized **once**, rather than normalized separately and joined. That
 * distinction matters, because the server builds the id the same way and the
 * two must match.
 *
 * Deliberately not `Craft.namespaceId()`. That lives only in the legacy CP
 * bundle, so borrowing it made rendering a form node fail outright wherever
 * that bundle isn't loaded — `Craft.namespaceId is not a function`. It also
 * normalizes each part separately, so it disagreed with the server for ids the
 * joining itself affects.
 */
export function namespaceId(id: string, namespace?: string | null): string {
  if (id === '') {
    return id;
  }

  return namespace ? elementId(`${namespace}-${id}`) : elementId(id);
}

export function uiTabPanelId(uid: string, scope: string[]): string {
  const id = `ui-tab-${uid}`;

  return scope.length ? namespaceId(id, inputName(scope)) : id;
}

export function valueAt(source: UiValue, path: string[]): UiValue {
  let value = source;

  for (const segment of path) {
    if (Array.isArray(value)) {
      if (!/^(0|[1-9][0-9]*)$/.test(segment)) return undefined;
      value = value[Number(segment)];
    } else if (isRecord(value)) {
      value = value[segment];
    } else {
      return undefined;
    }
  }

  return value;
}

export function setValue(
  source: UiValues,
  path: string[],
  value: UiValue
): void {
  let target: UiValues | UiValue[] = source;
  let parent: UiValues | UiValue[] | null = null;
  let parentKey: string | number = '';

  for (let index = 0; index < path.length; index++) {
    const segment = path[index]!;

    // PHP serializes an empty keyed map as `[]`, so key into it as a map.
    if (
      Array.isArray(target) &&
      target.length === 0 &&
      parent &&
      !/^(0|[1-9][0-9]*)$/.test(segment)
    ) {
      const map: UiValues = {};
      (parent as Record<string | number, UiValue>)[parentKey] = map;
      target = map;
    }

    if (Array.isArray(target)) {
      if (!/^(0|[1-9][0-9]*)$/.test(segment)) {
        throw new Error(`UI array path [${segment}] must be a row index.`);
      }
      const rowIndex = Number(segment);

      if (index === path.length - 1) {
        target[rowIndex] = value;
        return;
      }

      const child: UiValue = target[rowIndex];
      parent = target;
      parentKey = rowIndex;
      if (Array.isArray(child) || isRecord(child)) {
        target = child;
      } else {
        target[rowIndex] = {};
        target = target[rowIndex];
      }
      continue;
    }

    if (index === path.length - 1) {
      target[segment] = value;
      return;
    }

    const child: UiValue = target[segment];
    parent = target;
    parentKey = segment;
    if (Array.isArray(child) || isRecord(child)) {
      target = child;
    } else {
      target[segment] = {};
      target = target[segment];
    }
  }
}

export function unsetValue(source: UiValue, path: string[]): void {
  if (path.length === 0) return;
  const parent = valueAt(source, path.slice(0, -1));
  const segment = path.at(-1)!;

  if (Array.isArray(parent) && /^(0|[1-9][0-9]*)$/.test(segment)) {
    parent[Number(segment)] = undefined;
  } else if (isRecord(parent)) {
    delete parent[segment];
  }
}

export function visitControls(
  nodes: UiNodePayload[],
  visit: (control: UiControlPayload) => void
): void {
  for (const node of nodes) {
    if (node.control) {
      visit(node.control);
      node.control.uis?.forEach((ui) => visitControls(ui.nodes, visit));
    }

    if (node.children) {
      visitControls(node.children, visit);
    }
  }
}

export function pathsMatch(left: string[], right: string[]): boolean {
  return (
    left.length === right.length &&
    left.every((segment, index) => segment === right[index])
  );
}

/**
 * Whether any of a node's controls, including those nested in it, has an
 * error, or any of its outlets is among `outlets`, the outlets holding errors
 * (see {@link routeErrorsToOutlets}).
 */
export function nodeHasErrors(
  node: UiNodePayload,
  errors: UiPayload['errors'],
  outlets?: Set<string>
): boolean {
  const controlPath = node.control?.path;

  return Boolean(
    (controlPath &&
      errors.some((error) => pathsMatch(error.path, controlPath))) ||
    outlets?.has(outletName(node) ?? '') ||
    node.children?.some((child) => nodeHasErrors(child, errors, outlets)) ||
    node.control?.uis?.some((ui) =>
      ui.nodes.some((child) => nodeHasErrors(child, errors, outlets))
    )
  );
}

/** The name of an outlet node, or `undefined` for any other node. */
function outletName(node: UiNodePayload): string | undefined {
  const name = node.props.name;

  return node.component === 'craft:outlet' && typeof name === 'string'
    ? name
    : undefined;
}

/**
 * Places errors for flagging tabs. An error that no control owns exactly,
 * such as one a save raised within a control, moves onto the nearest control
 * whose path it's under, as the server places the errors it renders with.
 *
 * Errors a control shows in an outlet then move onto that outlet, so they
 * flag the outlet's tab rather than the control's. A control names them with
 * an `errorOutlets` prop, mapping each outlet's name to the settings within
 * the control whose errors it shows. An outlet missing from `nodes` leaves
 * its errors with the control.
 */
export function routeErrorsToOutlets(
  nodes: UiNodePayload[],
  errors: UiPayload['errors']
): {errors: UiPayload['errors']; outlets: Set<string>} {
  const controlPaths: string[][] = [];
  visitControls(nodes, (control) => controlPaths.push(control.path));
  const owned = errors.map((error) => {
    if (
      error.source ||
      controlPaths.some((path) => pathsMatch(path, error.path))
    ) {
      return error;
    }

    const owner = controlPaths
      .filter(
        (path) =>
          path.length < error.path.length &&
          pathsMatch(error.path.slice(0, path.length), path)
      )
      .sort((a, b) => b.length - a.length)[0];

    return owner ? {...error, path: owner, source: error.path} : error;
  });

  const present = new Set<string>();
  const routes: {path: string[]; outlet: string; keys: string[]}[] = [];

  const visit = (node: UiNodePayload): void => {
    const name = outletName(node);
    if (name) {
      present.add(name);
    }

    const errorOutlets = node.control?.props.errorOutlets as
      | Record<string, string[]>
      | undefined;
    for (const [outlet, keys] of Object.entries(errorOutlets ?? {})) {
      routes.push({path: node.control!.path, outlet, keys});
    }

    node.children?.forEach(visit);
  };
  nodes.forEach(visit);

  const outlets = new Set<string>();
  const remaining = owned.filter((error) => {
    const source = error.source ?? error.path;
    const route = routes.find(
      ({path, outlet, keys}) =>
        present.has(outlet) &&
        source.length > path.length &&
        pathsMatch(source.slice(0, path.length), path) &&
        keys.includes(source[path.length]!)
    );

    if (route) {
      outlets.add(route.outlet);
    }

    return !route;
  });

  return {errors: remaining, outlets};
}

/**
 * A stable string for a form value, for equality checks.
 *
 * `JSON.stringify` on its own is key-order sensitive, so two values a form
 * would treat as identical can serialize differently purely because a server
 * renderer emitted the keys in another order. Anything asking "did this
 * change?" wants this rather than raw `JSON.stringify`.
 */
export function canonical(value: UiValue): string {
  return JSON.stringify(canonicalValue(value));
}

export function canonicalValue(value: UiValue): CanonicalUiValue {
  // Nothing and empty mean the same thing to a form, so a control reporting
  // one where the server sent the other has not edited anything. Without
  // this, populating a field on load can read as a change purely because the
  // control's idea of empty differs from the server's.
  if (value === null || value === undefined || value === '') {
    return '';
  }

  if (Array.isArray(value)) {
    return value.map(canonicalValue);
  }

  if (value instanceof File) {
    return {
      name: value.name,
      size: value.size,
      type: value.type,
      lastModified: value.lastModified,
    };
  }

  if (!isRecord(value)) return value;

  return Object.fromEntries(
    Object.keys(value)
      .sort()
      .map((key) => [key, canonicalValue(value[key])])
  );
}

export function isRecord(value: UiValue): value is UiValues {
  return (
    value instanceof Object && !Array.isArray(value) && !(value instanceof File)
  );
}
