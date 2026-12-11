/**
 * Runs a callback once the browser is idle, with the deadline for that idle
 * period. Without `requestIdleCallback`, the next task stands in for idle
 * time, and there's no deadline.
 *
 * Pass a `timeout` for work that must happen even on a page that never goes
 * idle. A callback run by it gets `didTimeout` and no time remaining.
 *
 * @returns A handle for {@link cancelIdle}.
 */
export function whenIdle(
  callback: (deadline?: IdleDeadline) => void,
  options?: IdleRequestOptions
): number {
  return typeof requestIdleCallback === 'function'
    ? requestIdleCallback(callback, options)
    : window.setTimeout(callback);
}

/** Cancels a callback {@link whenIdle} hasn't run yet. */
export function cancelIdle(handle: number): void {
  if (typeof cancelIdleCallback === 'function') {
    cancelIdleCallback(handle);
  } else {
    window.clearTimeout(handle);
  }
}
