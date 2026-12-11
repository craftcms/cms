import {colors, type ColorValue} from './colors';
import {Variant, type VariantValue} from './variants';

/**
 * The known element statuses.
 *
 * Mirrors the statuses Craft's elements report (entries, users, etc.).
 */
export const Status = {
  Enabled: 'enabled',
  Disabled: 'disabled',
  Live: 'live',
  Pending: 'pending',
  Expired: 'expired',
  Active: 'active',
  Suspended: 'suspended',
  Inactive: 'inactive',
} as const;

export const statuses = Object.values(Status);

export type StatusKey = (typeof Status)[keyof typeof Status];

/**
 * The states with their own status colors (the `--c-status-*` tokens), which
 * `craft-status` and `craft-indicator`'s `fill` both take.
 */
export const StatusFill = {
  Live: 'live',
  Enabled: 'enabled',
  Pending: 'pending',
  Expired: 'expired',
  Disabled: 'disabled',
} as const;

export const statusFills = Object.values(StatusFill);

export type StatusFillValue = (typeof StatusFill)[keyof typeof StatusFill];

/**
 * Maps a status name to the fill its dot takes: its status colors, or the
 * warning variant for `warning`. Returns `null` for any other status. This is
 * the only place a status name becomes a color; `craft-indicator`,
 * `craft-status` and `craft-badge` all take what it returns as their `fill`.
 *
 * Mirrors `\CraftCms\Cms\Cp\Html\StatusHtml::statusFill()`.
 */
export function statusFill(
  status: string | null | undefined
): StatusFillValue | typeof Variant.Warning | null {
  switch (status) {
    case 'warning':
      return Variant.Warning;
    case 'live':
      return StatusFill.Live;
    case 'on':
    case 'active':
    case 'enabled':
      return StatusFill.Enabled;
    case 'pending':
      return StatusFill.Pending;
    case 'off':
    case 'suspended':
    case 'expired':
      return StatusFill.Expired;
    case 'disabled':
    case 'inactive':
      return StatusFill.Disabled;
    default:
      return null;
  }
}

const statusColors: Record<string, ColorValue> = {
  on: 'teal',
  live: 'teal',
  active: 'teal',
  enabled: 'teal',
  turquoise: 'teal',
  off: 'red',
  suspended: 'red',
  expired: 'red',
  warning: 'amber',
  pending: 'sky',
  grey: 'gray',
};

/**
 * Maps a status name to a palette color, or gray.
 *
 * @deprecated Use `statusFill()`, whose status colors `craft-indicator` and
 *   `craft-badge` take as their `fill`.
 */
export function statusColor(status: string | null | undefined): ColorValue {
  if (!status) {
    return 'gray';
  }

  return (
    statusColors[status] ??
    ((colors as string[]).includes(status) ? (status as ColorValue) : 'gray')
  );
}

/**
 * The variant that shares a status's colors, for what a status tints beyond
 * its dot, such as a badge's pill. Returns `null` for a fill that isn't a
 * status.
 */
export function statusVariant(fill: string): VariantValue | null {
  switch (fill) {
    case StatusFill.Live:
    case StatusFill.Enabled:
      return Variant.Success;
    case StatusFill.Pending:
      return Variant.Info;
    case StatusFill.Expired:
      return Variant.Danger;
    case StatusFill.Disabled:
      return Variant.Neutral;
    default:
      return null;
  }
}

/**
 * The status whose colors a variant's dot takes, so a success dot matches an
 * enabled one, an info dot a pending one, and a danger dot an expired one.
 */
export function variantStatus(variant: string): StatusFillValue | null {
  switch (variant) {
    case Variant.Success:
      return StatusFill.Enabled;
    case Variant.Info:
      return StatusFill.Pending;
    case Variant.Danger:
      return StatusFill.Expired;
    default:
      return null;
  }
}

/**
 * A status dot's shape, which it takes on when the user's "Use shapes to
 * represent statuses" preference is on.
 */
export type StatusShape = 'circle' | 'square' | 'triangle' | 'diamond';

/**
 * Maps a status name to the shape its dot takes with that preference on:
 * a triangle for pending, a square for expired, suspended and off, a
 * diamond for “all” (an empty status), and a circle for everything else.
 *
 * Mirrors `\CraftCms\Cms\Cp\Html\StatusHtml::statusShape()`.
 */
export function statusShape(status: string | null | undefined): StatusShape {
  switch (status) {
    case '':
    case 'all':
      return 'diamond';
    case 'pending':
      return 'triangle';
    case 'off':
    case 'suspended':
    case 'expired':
      return 'square';
    default:
      return 'circle';
  }
}
