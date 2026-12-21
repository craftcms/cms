import type {HUD} from '@craftcms/garnish';

/**
 * Keeps the field library HUD's top edge in place while it resizes to fit its
 * contents.
 *
 * The HUD follows its contents' size (`listenToMainResize`), and Garnish
 * centers a left- or right-hand HUD on its trigger each time it resizes. As
 * the list is filtered, that would move the search input with every
 * keystroke. Instead the HUD keeps the top edge it opened with, and only moves
 * up when its bottom would leave the window. When the trigger ends up outside
 * the HUD's reach, the tip is hidden rather than left pointing at nothing.
 */
export function keepLibraryHudTopEdge(hud: HUD): void {
  let top: number | null = null;

  hud.on('show', () => {
    top = null;
    // Garnish only repositions a HUD that opens at a new size, in the next
    // frame, and this handler then records the top edge. Otherwise it opens
    // where it was last, so keep that.
    requestAnimationFrame(() =>
      requestAnimationFrame(() => {
        if (top === null && hud.showing) {
          top = parseFloat(hud.$hud!.style.top) || null;
        }
      })
    );
  });

  hud.on('updateSizeAndPosition', () => {
    const $hud = hud.$hud!;
    const $tip = hud.$tip!;

    if (
      !hud.showing ||
      !hud.$trigger ||
      (hud.orientation !== 'left' && hud.orientation !== 'right')
    ) {
      top = null;
      $tip.style.visibility = '';
      return;
    }

    const height = $hud.offsetHeight;
    const garnishTop = parseFloat($hud.style.top) || 0;
    // The difference between the HUD's `top` and its position in the
    // viewport, whatever Garnish positions it against.
    const offset = garnishTop - $hud.getBoundingClientRect().top;
    const triggerRect = hud.$trigger.getBoundingClientRect();
    const triggerCenter = triggerRect.top + triggerRect.height / 2 + offset;
    const {windowSpacing, tipWidth} = hud.settings!;
    // How far in from the HUD's top and bottom edges the tip can point,
    // clear of the rounded corners.
    const reach =
      tipWidth / 2 + (parseFloat(getComputedStyle($hud).borderRadius) || 0);

    top = Math.max(
      Math.min(
        top ?? garnishTop,
        offset + window.innerHeight - height - windowSpacing
      ),
      offset + windowSpacing
    );

    const tipCenter = triggerCenter - top;
    $tip.style.visibility =
      tipCenter < reach || tipCenter > height - reach ? 'hidden' : '';

    if (Math.abs(top - garnishTop) < 0.5) {
      return;
    }

    $hud.style.top = `${top}px`;
    $tip.style.top = `${Math.min(
      Math.max(tipCenter - tipWidth / 2, 0),
      height - tipWidth
    )}px`;
    // Garnish squares off a corner the tip sits on, for where it pointed
    // from before. The tip is kept clear of the corners here.
    $hud.style.borderTopLeftRadius = '';
    $hud.style.borderTopRightRadius = '';
    $hud.style.borderBottomRightRadius = '';
    $hud.style.borderBottomLeftRadius = '';
  });
}
