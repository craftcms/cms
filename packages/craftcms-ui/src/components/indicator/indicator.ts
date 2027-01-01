import {css, html, LitElement, nothing} from 'lit';
import {property} from 'lit/decorators.js';
import {classMap} from 'lit/directives/class-map.js';
import variantsStyles from '@src/styles/variants.styles';
import {Color} from '@src/constants/colors';
import {Appearance} from '@src/constants/appearances';
import {
  statusFills,
  variantStatus,
  type StatusShape,
} from '@src/constants/statuses';
import {Variant} from '@src/constants/variants';
import {defaultMarkColor, markColor} from '@src/utilities/mark-color';

/**
 * @summary A small dot representing the status of an object.
 *
 * Most of the time you want `craft-status`, which covers the fixed vocabulary
 * of object states. Reach for this when the dot means something that
 * vocabulary does not cover, since it takes any palette color or CSS color.
 *
 * @cssproperty --c-indicator-ring - Ring color of a `solid` dot, for a surface
 *   the fill alone doesn't stand out on. Defaults to `transparent`, so no
 *   ring shows, or to the status's border for a status `fill`. A highlighted `craft-option` sets it to its text color, and a white `fill` or `outline-fill` chip resets it.
 *
 * @since 1.0
 */
export default class CraftIndicator extends LitElement {
  static override styles = [
    variantsStyles,
    css`
      :host {
        display: contents;
      }

      .indicator {
        --_fill: var(--fill, var(--c-color-border-normal));
        --_size: var(--size, 0.5em);
        --_ring: var(--_fill);
        position: relative;
        display: inline-flex;
        aspect-ratio: 1;
        width: var(--_size);
        border-radius: var(--c-radius-full);
        background: var(--_fill);
        /* Longhands, so a fill that isn't a color (a gradient, say) only
           drops the border's color rather than the whole border, and the dot
           keeps its size. */
        border-width: 1px;
        border-style: solid;
        border-color: var(--_ring);
      }

      /*
       * Appearances, each as the color of the dot's ring. Classes rather than
       * :host([appearance]) selectors, because the default depends on the fill
       * (see effectiveAppearance), and an unset appearance isn't reflected to
       * the attribute.
       */
      .indicator--outline-fill {
        --_ring: rgba(0, 0, 0, 0.5);
      }

      .indicator--outline-fill.indicator--white {
        --_ring: var(--c-indicator-white-ring);
      }

      /* A dark outline would vanish against a black dot. */
      .indicator--outline-fill.indicator--black {
        --_ring: var(--c-text-white);
      }

      .indicator--solid {
        --_ring: var(--c-indicator-ring, transparent);
      }

      /* A status fill draws its border, and takes the ring a selected card's
         header sets through --c-status-ring. */
      .indicator--solid.indicator--status {
        --_ring: var(
          --c-indicator-ring,
          var(--c-status-ring, var(--_status-border))
        );
      }

      .indicator--outline {
        --_ring: var(--_fill);
        background: transparent;
      }

      /* A pale status fill would make a faint ring, so it takes its border. */
      .indicator--outline.indicator--status {
        --_ring: var(--_status-border);
      }

      /* A clip cuts the border off a triangle's sloped sides and a diamond's
         every edge, so a layer above the shape paints the ring as a band
         along them. The band only exists with the use-shapes preference on. */
      .indicator--triangle::before,
      .indicator--diamond::before {
        content: '';
        position: absolute;
        inset: -1px;
        background-color: var(--_ring);
      }

      .indicator--triangle::before {
        clip-path: var(--c-status-triangle-ring-clip, inset(50%));
      }

      .indicator--diamond::before {
        clip-path: var(--c-status-diamond-ring-clip, inset(50%));
      }

      .indicator--square,
      .indicator--triangle,
      .indicator--diamond {
        border-radius: var(--c-status-shape-radius, var(--c-radius-full));
      }

      .indicator--triangle {
        clip-path: var(--c-status-triangle-clip, none);
      }

      .indicator--diamond {
        clip-path: var(--c-status-diamond-clip, none);
      }

      /* Forced colors would replace the fill and the band's background with
         the page's, so a clipped shape would lose its outline. Every dot draws
         as an outline instead; its name carries what it means. */
      @media (forced-colors: active) {
        .indicator {
          --_ring: CanvasText !important;
          forced-color-adjust: none;
          background: Canvas;
        }
      }
    `,
  ];

  /**
   * Dot size. Both are defined in `em`, so either scales with the surrounding
   * font size — set `font-size` on the host to fine-tune.
   */
  @property()
  size: 'md' | 'lg' = 'md';

  /**
   * The dot's color.
   *
   * - A status (`live`, `enabled`, `pending`, `expired`, `disabled`) draws its
   *   `--c-status-*` fill and border, as `craft-status` does.
   * - `success`, `info` and `danger` draw the `enabled`, `pending` and
   *   `expired` dots.
   * - `warning` draws the warning solid, ringed in its loud border.
   * - Any other variant or palette swatch resolves to its `--c-color-*` token.
   * - Anything else (a hex code, `rgb()`, a custom property) is used verbatim.
   *
   * @phpType {Color|string}
   */
  @property({reflect: true})
  fill: string = defaultMarkColor;

  /**
   * Accessible name, exposed as `aria-label`. Set it whenever the dot is not
   * purely decorative — a status conveyed by color alone is conveyed to
   * nobody who cannot see it.
   */
  @property()
  label: string | null = null;

  /**
   * How the dot is drawn: `solid` is filled with no outline, `outline-fill` is
   * filled with a subtle outline (white on a black dot), and `outline` is a
   * hollow ring over a transparent center.
   *
   * Defaults to `outline-fill` for white and black fills, which would
   * otherwise disappear against a light or dark surface, and `solid` for
   * everything else.
   */
  @property({reflect: true})
  appearance?: 'solid' | 'outline-fill' | 'outline';

  /**
   * The shape the dot takes when the user's "Use shapes to represent
   * statuses" preference is on (the `use-shapes` class on `<body>`), so a
   * status differs by more than color. It's a circle otherwise. `statusShape()`
   * gives the shape for a status.
   */
  @property({reflect: true})
  shape: StatusShape = 'circle';

  /** The appearance to draw: the one set, or the default for the fill. */
  private get effectiveAppearance(): 'solid' | 'outline-fill' | 'outline' {
    if (this.appearance) {
      return this.appearance;
    }

    return this.fill === Color.White || this.fill === Color.Black
      ? Appearance.OutlineFill
      : Appearance.Solid;
  }

  /**
   * The dot's fill, and its border when the fill draws one: a status, or a
   * variant that matches one.
   */
  private getColors(): {fill: string; border: string | null} {
    const status = variantStatus(this.fill) ?? this.fill;

    if ((statusFills as string[]).includes(status)) {
      return {
        fill: `var(--c-status-${status}-fill)`,
        border: `var(--c-status-${status}-border)`,
      };
    }

    // The warning solid is too pale to reach 3:1 by itself in the light
    // theme, so the dot takes the darker border as a ring.
    if (this.fill === Variant.Warning) {
      return {
        fill: 'var(--c-color-warning-fill-loud)',
        border: 'var(--c-color-warning-border-loud)',
      };
    }

    return {fill: markColor(this.fill), border: null};
  }

  /** The dot's fill color. Subclasses can override it to draw another fill. */
  protected getFill(): string {
    return this.getColors().fill;
  }

  /** The dot's accessible name, if it has one. */
  protected getLabel(): string | null {
    return this.label;
  }

  protected getSize(): string {
    switch (this.size) {
      case 'md':
        return '0.6em';
      case 'lg':
        return '1em';
      default:
        return this.size;
    }
  }

  protected override render(): unknown {
    const {border} = this.getColors();
    const fill = this.getFill();
    const label = this.getLabel();
    const style = [`--fill: ${fill}`, `--size: ${this.getSize()}`];
    if (border) {
      style.push(`--_status-border: ${border}`);
    }

    // Without a label the indicator is purely decorative, so omit the image role
    // and name rather than exposing an unnamed `role="img"`.
    return html`<span
      style="${style.join('; ')}"
      aria-label="${label ?? nothing}"
      role="${label ? 'img' : nothing}"
      class="${classMap({
        indicator: true,
        [`indicator--${this.effectiveAppearance}`]: true,
        [`indicator--${this.shape}`]: true,
        'indicator--status': border !== null,
        'indicator--white': this.fill === Color.White,
        'indicator--black': this.fill === Color.Black,
      })}"
    ></span>`;
  }
}

if (!customElements.get('craft-indicator')) {
  customElements.define('craft-indicator', CraftIndicator);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-indicator': CraftIndicator;
  }
}
