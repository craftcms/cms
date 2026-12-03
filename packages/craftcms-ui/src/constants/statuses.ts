import {colors, type ColorValue} from './colors';
import {Variant} from './variants';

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
 * Maps a status name to a known color.
 *
 * Mirrors `\CraftCms\Cms\Shared\Enums\Color::tryFromStatus()` so the front-end
 * resolves the same color as server-rendered status indicators. Unknown
 * statuses fall back to `gray`.
 */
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

export function statusColor(status: string | null | undefined): ColorValue {
  if (!status) {
    return 'gray';
  }

  const mapped = statusColors[status];
  if (mapped) {
    return mapped;
  }

  // The status may itself be a known color name (mirrors `Color::tryFrom()`).
  if ((colors as string[]).includes(status)) {
    return status as ColorValue;
  }

  return 'gray';
}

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
 * Maps a status name to the `craft-indicator` fill its dot takes: its status
 * colors, or the warning variant for `warning`. Returns `null` for any other
 * status, which falls back to `statusColor()`.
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
