import {
  computed,
  nextTick,
  onScopeDispose,
  ref,
  shallowRef,
  toValue,
  watch,
} from 'vue';
import type {ComputedRef, MaybeRefOrGetter, Ref} from 'vue';
import {useElementSize, useEventListener} from '@vueuse/core';
import {BaseDrag, X_AXIS, Y_AXIS} from '@craftcms/garnish';
import type {ResizeHandleControls} from '@/common/composables/resizeHandle';
import {useLocalStorage} from '@/common/composables/useStorage';

/**
 * Resizing along one axis from a handle on one edge: a CP layout column, such
 * as the details sidebar or a slideout, by its width, or a box such as a chat
 * popover by its height.
 *
 * The drag itself is Garnish's `BaseDrag` (the same primitive `Modal` uses for
 * its resize handle), locked to the edge's axis and driven by a handle element
 * the consumer positions on that edge. This composable owns the arithmetic —
 * measuring, clamping, direction, keyboard steps — and hands back a size plus
 * the bookkeeping needed to render an accessible handle.
 *
 * The size lives in one place: {@link UseResizableReturn.size}, in px, or
 * `null` meaning "no explicit size, let CSS decide". Pass `cssVariable` and
 * bind {@link UseResizableReturn.style} to whichever element owns it; `null`
 * yields an empty style object, so the stylesheet's default survives.
 */

/**
 * Which edge of the resized element the handle sits on. An inline edge resizes
 * its width, and a block edge its height.
 */
export type ResizeEdge =
  | 'inline-start'
  | 'inline-end'
  | 'block-start'
  | 'block-end';

/** The axis an edge resizes along. */
export type ResizeAxis = 'inline' | 'block';

/** What drove a size change. */
export type ResizeSource = 'pointer' | 'keyboard' | 'reset' | 'programmatic';

/** Payload handed to every {@link UseResizableOptions} callback. */
export interface ResizeDetail {
  /** The clamped size now in effect, in px. */
  size: number;
  /** The size the interaction asked for, before clamping, in px. */
  requestedSize: number;
  /**
   * `requestedSize - size` — how far past a bound the interaction pushed.
   * Negative past the min, positive past the max, `0` within range. Watch this
   * from `onResize` to implement "drag far enough past the min and collapse".
   */
  overshoot: number;
  atMin: boolean;
  atMax: boolean;
  source: ResizeSource;
}

export interface UseResizableOptions {
  /** The element being resized. Measured on drag start and for `aria-valuenow`. */
  target: MaybeRefOrGetter<HTMLElement | null | undefined>;
  /**
   * Which edge the handle sits on, which decides both the axis and the drag
   * direction: with `inline-start` the column grows as the pointer moves
   * toward the start of the line, with `inline-end` as it moves toward the
   * end. Inline edges are writing-mode aware — the physical direction flips
   * under RTL. With `block-start` the box grows as the pointer moves up, and
   * with `block-end` as it moves down. Default `inline-start`.
   */
  edge?: MaybeRefOrGetter<ResizeEdge>;
  /** Smallest allowed size, in px. */
  minSize: MaybeRefOrGetter<number>;
  /** Largest allowed size, in px. */
  maxSize: MaybeRefOrGetter<number>;
  /**
   * Size that {@link UseResizableReturn.reset} returns to, in px. `null` (the
   * default) clears the explicit size and hands it back to CSS.
   */
  defaultSize?: MaybeRefOrGetter<number | null>;
  /** Arrow-key increment, in px. Default `16`. */
  step?: MaybeRefOrGetter<number>;
  /** Shift + arrow-key increment, in px. Default `64`. */
  largeStep?: MaybeRefOrGetter<number>;
  /** Persist the size under this `useLocalStorage` key. Omit to keep it per-page. */
  storageKey?: string;
  /** Custom property {@link UseResizableReturn.style} writes the size into. */
  cssVariable?: string;

  onResizeStart?: (detail: ResizeDetail) => void;
  /** Fires on every size change, including keyboard steps and resets. */
  onResize?: (detail: ResizeDetail) => void;
  onResizeEnd?: (detail: ResizeDetail) => void;
  /** Fires when the size first pins to the min — not repeatedly while it stays there. */
  onMinReached?: (detail: ResizeDetail) => void;
  /** Fires when the size first pins to the max. */
  onMaxReached?: (detail: ResizeDetail) => void;
  onReset?: (detail: ResizeDetail) => void;
}

export interface UseResizableReturn extends ResizeHandleControls {
  /** Explicit size in px, or `null` when CSS is in charge. */
  size: Ref<number | null>;
  /** The edge the handle sits on. */
  edge: ComputedRef<ResizeEdge>;
  /** The axis it resizes along. */
  axis: ComputedRef<ResizeAxis>;
  /** The size to report to assistive tech: the explicit size, else the measured one. */
  valueNow: ComputedRef<number>;
  minSize: ComputedRef<number>;
  maxSize: ComputedRef<number>;
  /** Whether a pointer drag is in progress. */
  isResizing: Ref<boolean>;
  atMin: ComputedRef<boolean>;
  atMax: ComputedRef<boolean>;
  /** `{[cssVariable]: '<size>px'}`, or `{}` when the size is CSS-driven. */
  style: ComputedRef<Record<string, string>>;
  /** Set the size directly. `null` hands it back to CSS. */
  setSize: (
    size: number | null,
    options?: {source?: ResizeSource; clamp?: boolean}
  ) => void;
  /**
   * Move the handle by `delta` px along the edge's physical axis: X for an
   * inline edge (RTL-aware), Y for a block edge.
   */
  nudge: (delta: number) => void;
}

/** Classes put on `<html>` for the duration of a drag; see `cp.css`. */
const RESIZING_CLASSES: Record<ResizeAxis, string> = {
  inline: 'is-resizing-inline',
  block: 'is-resizing-block',
};

export function useResizable(options: UseResizableOptions): UseResizableReturn {
  // Persisted sizes survive Inertia visits; unpersisted ones live and die with
  // the layout. The cast reconciles `RemovableRef` with the plain `Ref` we hand
  // back — both accept `null`, and we never write `undefined`.
  const size = (
    options.storageKey
      ? useLocalStorage<number | null>(options.storageKey, null)
      : ref<number | null>(null)
  ) as Ref<number | null>;

  const isResizing = ref(false);
  const handle = shallowRef<HTMLElement | null>(null);

  const edge = computed(() => toValue(options.edge) ?? 'inline-start');
  const axis = computed<ResizeAxis>(() =>
    edge.value.startsWith('block') ? 'block' : 'inline'
  );
  const minSize = computed(() => toValue(options.minSize));
  const maxSize = computed(() => toValue(options.maxSize));

  // Keeps `aria-valuenow` honest while the size is CSS-driven, and after a
  // viewport change moves a percentage-based default track.
  const measuredBox = useElementSize(() => toValue(options.target));
  const measuredSize = computed(() =>
    axis.value === 'block' ? measuredBox.height.value : measuredBox.width.value
  );

  // What's on screen wins over what's stored. A stylesheet is free to cap the
  // track below the requested size — a `min()` guarding against overflow, say
  // — and reporting the request instead of the result would lie to assistive
  // tech and make the first arrow key jump.
  const valueNow = computed(() =>
    Math.round(measuredSize.value || (size.value ?? 0))
  );
  const atMin = computed(() => valueNow.value <= minSize.value);
  const atMax = computed(() => valueNow.value >= maxSize.value);

  const style = computed<Record<string, string>>(() => {
    if (!options.cssVariable || size.value === null) {
      return {};
    }
    return {[options.cssVariable]: `${size.value}px`};
  });

  // Edge-trigger state for onMinReached/onMaxReached, so a drag that sits
  // pinned at a bound reports once rather than every frame.
  let wasAtMin = false;
  let wasAtMax = false;
  let lastDetail: ResizeDetail | null = null;

  function measure(): number {
    const el = toValue(options.target);
    if (!el) {
      return 0;
    }
    const rect = el.getBoundingClientRect();
    return Math.round(axis.value === 'block' ? rect.height : rect.width);
  }

  /** The rendered size, falling back to the stored one when unmeasurable. */
  function currentSize(): number {
    return measure() || (size.value ?? 0);
  }

  /**
   * How a positive physical delta (rightward or downward) maps onto size. A
   * handle on the column's inline-start edge grows it as the pointer moves
   * left in LTR, and RTL mirrors that. A handle on a box's block-start edge
   * grows it as the pointer moves up.
   */
  function growSign(): number {
    if (axis.value === 'block') {
      return edge.value === 'block-end' ? 1 : -1;
    }
    const el = toValue(options.target);
    const rtl = el ? getComputedStyle(el).direction === 'rtl' : false;
    return (edge.value === 'inline-end' ? 1 : -1) * (rtl ? -1 : 1);
  }

  function buildDetail(
    requestedSize: number,
    clamped: number,
    source: ResizeSource
  ): ResizeDetail {
    return {
      size: clamped,
      requestedSize,
      overshoot: requestedSize - clamped,
      atMin: clamped <= minSize.value,
      atMax: clamped >= maxSize.value,
      source,
    };
  }

  function applySize(requested: number, source: ResizeSource): ResizeDetail {
    const clamped = Math.min(
      Math.max(Math.round(requested), minSize.value),
      maxSize.value
    );
    size.value = clamped;

    const detail = buildDetail(Math.round(requested), clamped, source);
    lastDetail = detail;

    if (detail.atMin && !wasAtMin) {
      options.onMinReached?.(detail);
    }
    if (detail.atMax && !wasAtMax) {
      options.onMaxReached?.(detail);
    }
    wasAtMin = detail.atMin;
    wasAtMax = detail.atMax;

    options.onResize?.(detail);

    return detail;
  }

  function setSize(
    next: number | null,
    {
      source = 'programmatic',
      clamp = true,
    }: {
      source?: ResizeSource;
      clamp?: boolean;
    } = {}
  ): void {
    if (next === null) {
      size.value = null;
      wasAtMin = false;
      wasAtMax = false;
      return;
    }

    if (!clamp) {
      // Escape hatch for consumers driving their own state off the bound
      // callbacks — collapsing to 0, say, which the min would otherwise block.
      size.value = Math.round(next);
      lastDetail = buildDetail(Math.round(next), Math.round(next), source);
      options.onResize?.(lastDetail);
      return;
    }

    applySize(next, source);
  }

  function nudge(delta: number): void {
    applySize(currentSize() + growSign() * delta, 'keyboard');
  }

  function reset(): void {
    const defaultSize = toValue(options.defaultSize) ?? null;

    if (defaultSize === null) {
      size.value = null;
      wasAtMin = false;
      wasAtMax = false;
      // The measurement is only meaningful once CSS has retaken the track.
      void nextTick(() => {
        const measured = measure();
        lastDetail = buildDetail(measured, measured, 'reset');
        options.onReset?.(lastDetail);
      });
      return;
    }

    const detail = applySize(defaultSize, 'reset');
    options.onReset?.(detail);
  }

  function onKeydown(ev: KeyboardEvent): void {
    const step = ev.shiftKey
      ? (toValue(options.largeStep) ?? 64)
      : (toValue(options.step) ?? 16);

    const [back, forward] =
      axis.value === 'block'
        ? ['ArrowUp', 'ArrowDown']
        : ['ArrowLeft', 'ArrowRight'];

    switch (ev.key) {
      case back:
        nudge(-step);
        break;
      case forward:
        nudge(step);
        break;
      case 'Home':
        applySize(minSize.value, 'keyboard');
        break;
      case 'End':
        applySize(maxSize.value, 'keyboard');
        break;
      case 'Enter':
        // The keyboard counterpart to double-clicking the handle.
        reset();
        break;
      default:
        return;
    }

    ev.preventDefault();
  }

  // --- Pointer dragging -----------------------------------------------------

  let dragger: BaseDrag | null = null;
  let startSize = 0;
  let startDist = 0;
  let sign = -1;

  function setHandle(el: HTMLElement | null): void {
    handle.value = el;
  }

  function endResize(): void {
    isResizing.value = false;
    document.documentElement.classList.remove(
      ...Object.values(RESIZING_CLASSES)
    );
  }

  /** How far the pointer has traveled along the drag's axis, in px. */
  function distance(): number {
    return (
      (axis.value === 'block' ? dragger?.mouseDistY : dragger?.mouseDistX) ?? 0
    );
  }

  watch([handle, axis], ([el, currentAxis]) => {
    dragger?.destroy();
    dragger = null;

    if (!el) {
      return;
    }

    dragger = new BaseDrag(el, {
      axis: currentAxis === 'block' ? Y_AXIS : X_AXIS,
      // The default selector list would swallow pointer-downs on the handle's
      // own children; the handle *is* the control here.
      ignoreHandleSelector: null,
      onBeforeDragStart: () => {
        // Sync, unlike onDragStart, so the size we measure is the one that
        // was on screen when the drag threshold was crossed. Remembering the
        // distance already traveled keeps the column from jumping by it.
        startSize = measure();
        startDist = distance();
        sign = growSign();
        wasAtMin = false;
        wasAtMax = false;

        isResizing.value = true;
        document.documentElement.classList.add(RESIZING_CLASSES[currentAxis]);

        options.onResizeStart?.(buildDetail(startSize, startSize, 'pointer'));
      },
      onDrag: () => {
        applySize(startSize + sign * (distance() - startDist), 'pointer');
      },
      onDragStop: () => {
        endResize();
        options.onResizeEnd?.(
          lastDetail ?? buildDetail(currentSize(), currentSize(), 'pointer')
        );
      },
    });
  });

  /**
   * A press on the handle isn't a click on the page. Its `click` is held back
   * from everything else, so something that closes on a click elsewhere, such
   * as a details panel overlaying the content, stays open while it's resized.
   * That includes the click a drag ends with, which the browser fires on
   * whatever the handle and the release point have in common.
   */
  let pressedHandle = false;

  useEventListener(handle, 'pointerdown', () => {
    pressedHandle = true;
  });

  useEventListener(
    window,
    ['pointerup', 'pointercancel'],
    () => {
      if (pressedHandle) {
        // The click follows the pointerup in the same task, when there is one.
        setTimeout(() => {
          pressedHandle = false;
        });
      }
    },
    {capture: true}
  );

  useEventListener(
    window,
    'click',
    (event: MouseEvent) => {
      if (pressedHandle) {
        pressedHandle = false;
        event.stopPropagation();
      }
    },
    {capture: true}
  );

  onScopeDispose(() => {
    dragger?.destroy();
    dragger = null;
    endResize();
  });

  return {
    size,
    edge,
    axis,
    valueNow,
    minSize,
    maxSize,
    isResizing,
    atMin,
    atMax,
    style,
    setHandle,
    setSize,
    nudge,
    reset,
    onKeydown,
  };
}
