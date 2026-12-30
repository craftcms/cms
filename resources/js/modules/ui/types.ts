import type {UiLayout} from './layout';
import type {TextExpanderTriggers} from '@craftcms/ui/components/text-expander/text-expander';

type GeneratedUiPayload = CraftCms.Cms.Ui.UiPayload;
type GeneratedUiNodePayload = GeneratedUiPayload['nodes'][number];
type GeneratedUiControlPayload = NonNullable<GeneratedUiNodePayload['control']>;

export type UiScalar = string | number | boolean | null | undefined | File;
export type UiValue = UiScalar | UiValues | UiValue[];

export interface UiValues {
  [key: string]: UiValue;
}

/** A {@link UiValue} reduced to its comparable form. See `canonical()`. */
export type CanonicalUiValue =
  | string
  | number
  | boolean
  | null
  | undefined
  | CanonicalUiValue[]
  | {[key: string]: CanonicalUiValue};

export type UiPropertyValue =
  | string
  | number
  | boolean
  | null
  | UiProperties
  | UiPropertyValue[];

export interface UiProperties {
  [key: string]: UiPropertyValue;
}

export type TextControlProps = {
  inputType?: string;
  min?: number | string;
  max?: number | string;
  step?: number | string;
  maxLength?: number;
  showCharsLeft?: boolean;
  placeholder?: string;
  inputMode?: string;
  autofocus?: boolean;
  selectOnFocus?: boolean;
  autocomplete?: boolean | string;
  autocorrect?: boolean;
  autocapitalize?: boolean;
  size?: number;
  dir?: string;
  monospace?: boolean;
  enlarged?: boolean;
  prefix?: string;
  suffix?: string;
  /** The locale a number control's value is formatted in, posted alongside it. */
  locale?: string;
  textExpanderTriggers?: TextExpanderTriggers;
};

/**
 * `emptyValue` and `initialValue` stay omitted rather than being retyped: `UiValue` is
 * recursive, and threading another branch of it through the payload puts
 * TypeScript over its instantiation depth wherever the payload is inferred.
 * `controlValueAt()` and `initialValueOf()` read them, and narrow them there.
 */
export type UiControlPayload<Props extends object = UiProperties> = Omit<
  GeneratedUiControlPayload,
  | 'props'
  | 'uis'
  | 'reactive'
  | 'reloadsScreen'
  | 'emptyValue'
  | 'nestsUis'
  | 'omitNullValue'
  | 'readable'
  | 'writable'
  | 'valueProps'
  | 'valueScope'
  | 'hasInitialValue'
  | 'initialValue'
> & {
  props: Props;
  uis?: NestedUiPayload[];
  reactive?: boolean;
  /** See `Control::reloadsScreen()`. Shipped only when true. */
  reloadsScreen?: boolean;
  /** Whether the control renders nested uis. Shipped only when true. */
  nestsUis?: boolean;
  /** Omit presentation-only null values from mutations. Shipped only when true. */
  omitNullValue?: boolean;
  /**
   * Whether the control's value, with its `valueProps`, is everything it
   * draws, so it can be read and shown elsewhere. Shipped only when true.
   */
  readable?: boolean;
  /**
   * Whether the control draws whatever value is set on it from outside.
   * Shipped only when true.
   */
  writable?: boolean;
  /** The props the control draws its value with, read along with it. Shipped only when there are any. */
  valueProps?: string[];
  /**
   * Values are only copied between controls with the same value scope.
   * Shipped only when the control has one.
   */
  valueScope?: string;
};

/**
 * How a node list lays its nodes out. `stack` puts each run of field-grid nodes
 * in a field group, with other nodes as full-width blocks between them. `grid`
 * puts every node in one field group. `none` adds no wrappers, for a host that
 * lays the nodes out itself.
 */
export type UiNodeListLayout = 'stack' | 'grid' | 'none';

export type UiNodePayload<
  Props extends object = UiProperties,
  ControlProps extends object = UiProperties,
> = Omit<GeneratedUiNodePayload, 'props' | 'control' | 'children'> & {
  props: Props;
  control?: UiControlPayload<ControlProps>;
  children?: UiNodePayload<Props, ControlProps>[];
};

export type UiPayload<
  ControlProps extends object = UiProperties,
  NodeProps extends object = UiProperties,
> = Omit<GeneratedUiPayload, 'nodes' | 'values' | 'gap' | 'alwaysShowTabs'> & {
  nodes: UiNodePayload<NodeProps, ControlProps>[];
  values: UiValues;
  /** The space between the top-level nodes. */
  gap?: UiLayout['gap'];
  /** Whether the tab strip shows even when there's only one tab. */
  alwaysShowTabs?: boolean;
};

/**
 * The value shape of a nested element repeater (Matrix, Addresses).
 *
 * Blocks are keyed by nested element identity. Identities the server rendered are bare
 * UUIDs; ones the browser minted itself carry a `uid:` prefix until the next save adopts
 * them. `NestedUiPayload.scope` always ends in the bare UUID, so a control holding a
 * freshly minted block has to look its UI up under both.
 *
 * @see CraftCms\Cms\Ui\Controls\NestedElementBlocks
 */
export type NestedElementValue = {
  entries: {[uid: string]: NestedElementEntryValue};
  sortOrder: string[];
};

export interface NestedElementEntryValue extends UiValues {
  type?: string;
}

/** The `uid:` prefix the browser puts on blocks it minted itself. */
export const NESTED_ELEMENT_UID_PREFIX = 'uid:';

export type NestedUiPayload = {
  scope: string[];
  refreshable: boolean;
  nodes: UiNodePayload[];
  /**
   * A placeholder for a nested UI the request didn't change. The server sends
   * one, with no nodes or values, only when the client asks for placeholders.
   *
   * @see withReusedUis
   */
  reused?: boolean;
};

export type UiChangeKind = 'discrete' | 'typing';

export type UiChange = {
  kind: UiChangeKind;
  path: string[];
  scope?: string[];
  refreshable?: boolean;
  /** Whether the change should fetch the screen again. See `Control::reloadsScreen()`. */
  reloadsScreen?: boolean;
  /** Updated UI definitions when a control creates nested fields. */
  control?: UiControlPayload<object>;
};

export type UiControlOverrideProps = {
  control: UiControlPayload;
  value: UiValue;
  values: UiPayload['values'];
  errors: UiPayload['errors'];
  label?: string;
  editable: boolean;
  invalid: boolean;
  required: boolean;
  setValue(value: UiValue, kind?: UiChangeKind): void;
};
