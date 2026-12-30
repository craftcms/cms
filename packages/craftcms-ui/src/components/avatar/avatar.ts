import {property, state} from 'lit/decorators.js';
import type {CSSResultGroup, PropertyValues} from 'lit';
import {html, LitElement, nothing} from 'lit';
import {ifDefined} from 'lit/directives/if-defined.js';
import {styleMap} from 'lit/directives/style-map.js';
import '../thumbnail/thumbnail.js';
import styles from './avatar.styles.js';

/**
 * @summary Shows a user or object as a picture cropped to a circle, or as
 * their initials on a gradient disc when there's no picture.
 *
 * With a `src`, the image fills the disc, cropped around its center. Without
 * one, or when it fails to load, the initials are drawn instead. An animated
 * image shows only its first frame, as `craft-thumbnail` does.
 *
 * Without a `label` there are no initials to draw and nothing to announce, so
 * the disc falls back to a question mark and is hidden from assistive
 * technology rather than exposed as an unnamed image. A `decorative` avatar is
 * hidden the same way, but still draws the label's initials.
 *
 * @csspart image - The rendered `<img>` element (only when `src` is set).
 *
 * @cssproperty [--c-avatar-color-start=red] - The gradient's start color.
 * @cssproperty [--c-avatar-color-end=blue] - The gradient's end color.
 * @cssproperty [--c-avatar-color-text=var(--c-text-default)] - The initials' color.
 * @cssproperty [--size=calc(30rem / 16)] - The avatar's overall size, 30px by
 * default. Shared with the other square components — spinner, status, indicator —
 * so one declaration can size a row of them together. `size` takes precedence.
 */
export default class CraftAvatar extends LitElement {
  static override styles: CSSResultGroup = [styles];

  /** Accessible label for the avatar, and the name its initials come from. */
  @property() label: string | null = null;

  /**
   * Whether to hide the avatar from assistive technology, for an avatar next
   * to the name it shows. The initials still come from `label`.
   */
  @property({type: Boolean}) decorative = false;

  /**
   * The avatar's size in CSS pixels. It sets `--size`, and the image's
   * `sizes` when that isn't set, so a `srcset` with width descriptors loads
   * the candidate that fits.
   */
  @property({type: Number}) size: number | null = null;

  /** Image source URL. When omitted, the initials are drawn instead. */
  @property() src: string | null = null;

  /**
   * Candidate image sources: by pixel density, such as `photo-40.jpg 1x,
   * photo-80.jpg 2x`, or by width, such as `photo-40.jpg 40w, photo-80.jpg 80w`,
   * which also needs `size` or `sizes`.
   */
  @property() srcset: string | null = null;

  /**
   * Source sizes for a `srcset` with width descriptors. Defaults to `size`.
   * Set it only when the avatar's size isn't fixed.
   */
  @property() sizes: string | null = null;

  /**
   * Whether the image may be animated, so only its first frame is shown. A
   * `.gif` or `.webp` `src` or `srcset` is treated as animated too.
   */
  @property({type: Boolean}) animated = false;

  /** Native browser loading strategy for the image. Defaults to `lazy`. */
  @property() loading: 'lazy' | 'eager' = 'lazy';

  /** Whether the image failed to load, so the initials are drawn instead. */
  @state() private failed = false;

  /** Unique ID for the svg gradient */
  @state()
  private _gradientId: string | null = null;

  override connectedCallback() {
    super.connectedCallback();

    this._gradientId = `avatar-gradient-${Math.random()
      .toString(36)
      .slice(2, 8)}`;
  }

  override willUpdate(changedProperties: PropertyValues<this>) {
    if (changedProperties.has('src') || changedProperties.has('srcset')) {
      this.failed = false;
    }
  }

  private text() {
    if (!this.label) {
      return '?';
    }

    const words = this.label.split(/\s+/).filter(Boolean);
    const initialWords = words.length > 1 ? [words[0]!, words.at(-1)!] : words;
    return initialWords
      .map((word) => (Array.from(word)[0] ?? '').toUpperCase())
      .join('');
  }

  /** `size` as a CSS length, or `null` if it isn't set. */
  private get sizeLength(): string | null {
    return this.size ? `${this.size / 16}rem` : null;
  }

  private get named(): boolean {
    return Boolean(this.label) && !this.decorative;
  }

  private renderImage() {
    return html`
      <craft-thumbnail
        class="avatar__image"
        exportparts="image"
        mode="crop"
        src="${this.src!}"
        srcset="${ifDefined(this.srcset ?? undefined)}"
        sizes="${ifDefined(
          this.srcset ? (this.sizes ?? this.sizeLength ?? undefined) : undefined
        )}"
        alt="${this.named ? this.label! : ''}"
        loading="${this.loading}"
        ?animated=${this.animated}
        @error=${() => (this.failed = true)}
      ></craft-thumbnail>
    `;
  }

  private renderInitials() {
    return html`
      <svg
        viewBox="0 0 100 100"
        xmlns="http://www.w3.org/2000/svg"
        role="${this.named ? 'img' : nothing}"
        aria-hidden="${this.named ? nothing : 'true'}"
      >
        ${this.named ? html`<title>${this.label}</title>` : nothing}
        <defs>
          <linearGradient id="${this._gradientId}" x1="0" y1="1" x2="1" y2="0">
            <stop
              offset="0%"
              style="stop-color:var(--c-avatar-color-start)"
            ></stop>
            <stop
              offset="100%"
              style="stop-color:var(--c-avatar-color-end)"
            ></stop>
          </linearGradient>
        </defs>
        <circle
          cx="50"
          cy="50"
          r="50"
          fill="url(#${this._gradientId})"
          opacity="0.25"
        ></circle>
        <text class="avatar__text" x="50" y="64" font-size="44">
          ${this.text()}
        </text>
      </svg>
    `;
  }

  override render() {
    return html`
      <span
        class="avatar"
        style="${styleMap(this.sizeLength ? {'--size': this.sizeLength} : {})}"
      >
        ${this.src && !this.failed ? this.renderImage() : this.renderInitials()}
      </span>
    `;
  }
}

if (!customElements.get('craft-avatar')) {
  customElements.define('craft-avatar', CraftAvatar);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-avatar': CraftAvatar;
  }
}
