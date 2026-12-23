import {property, state} from 'lit/decorators.js';
import type {CSSResultGroup, PropertyValues} from 'lit';
import {html, LitElement, nothing, unsafeCSS} from 'lit';
import {live} from 'lit/directives/live.js';
import {html as staticHtml, unsafeStatic} from 'lit/static-html.js';
import {styleMap} from 'lit/directives/style-map.js';
import choiceInputStyles from '@src/styles/shared/choice-inputs.css?inline';
import {t} from '@src/utilities/translate';
import {Paddable} from '@src/mixins/Paddable.js';
import frameStyles from '@src/styles/frame.styles.js';
import styles from './card.styles.js';
import '../icon/icon.js';
import {classMap} from 'lit/directives/class-map.js';
import {
  hasSlotted,
  hasVisibleSlotted,
  LightDomController,
  showsContent,
} from '@src/controllers/LightDomController';
import {
  coverAppearance,
  COVER_BACKING_HOVER,
  COVER_INK_OPACITY,
  type CoverAppearance,
  type CoverTheme,
  type Luminance,
} from './cover.js';

/** Parses luminance set as a JSON string; anything unreadable is unknown. */
const parseLuminance = (value: Luminance | string | null): Luminance | null => {
  if (typeof value !== 'string') {
    return value;
  }

  try {
    const parsed: unknown = JSON.parse(value);
    return Array.isArray(parsed) ? (parsed as Luminance) : null;
  } catch {
    return null;
  }
};

const ink = (theme: CoverTheme) =>
  theme === 'dark'
    ? `rgb(255 255 255 / ${COVER_INK_OPACITY.dark})`
    : `rgb(0 0 0 / ${COVER_INK_OPACITY.light})`;

const solid = (theme: CoverTheme) => (theme === 'dark' ? '#000' : '#fff');

const inkSolid = (theme: CoverTheme) => (theme === 'dark' ? '#fff' : '#000');

const surface = (theme: CoverTheme, opacity: number) =>
  theme === 'dark'
    ? `rgb(0 0 0 / ${opacity})`
    : `rgb(255 255 255 / ${opacity})`;

const rule = (theme: CoverTheme) =>
  theme === 'dark' ? 'rgb(255 255 255 / 20%)' : 'rgb(0 0 0 / 15%)';

/**
 * @summary A surface that groups related content into a bordered, rounded
 * container with optional header and footer regions. Used for element cards in
 * index views and other standalone content blocks.
 *
 * The header region is only rendered when the `label` attribute is set or the
 * `header-content`, `label`, `badge`, or `actions` slot has something to show,
 * rather than only empty `div`s and `span`s, so the body is flush with the
 * card's top otherwise. When no `header-content` slot is provided, the header
 * falls back to showing the `label`, `badge`, and `actions` slots (with the
 * `label` attribute as the default label content). The footer region is only
 * rendered when the `footer-content` slot is filled.
 *
 * The card renders its own chrome, so attributes set on the host are left
 * alone — an `id`, `style` custom properties, and `data-*` metadata can all be
 * spread onto it without the component interfering.
 *
 * @slot - The card's body content.
 * @slot header-content - The contents of the header region. Replaces the
 *   default `label`/`badge`/`actions` content while keeping the header bar,
 *   and the checkbox of a `selectable` card, as `craft-pane`'s does.
 * @slot header - Deprecated: use `header-content`, which takes precedence
 *   over it.
 * @slot label - Label content shown in the header; defaults to the `label`
 *   attribute, as a heading when `heading-level` is set.
 * @slot subtitle - Secondary text after the label, on the same line, such as
 *   a date or a preview of a collapsed card's content. Cut off with an
 *   ellipsis when there isn't room. Outside a `collapsible` card's toggle.
 * @slot badge - Content that can be displayed before the actions at the end of
 *   the header, e.g. a status badge.
 * @slot actions - Action content shown at the end of the header, e.g. buttons.
 * @slot footer-content - Footer content. The footer is only rendered when
 *   this slot is filled. The same name as `craft-pane`'s.
 * @slot footer - The same as `footer-content`, which takes precedence over it.
 * @slot thumbnail - Artwork shown in a fixed column beside the body. Rendered
 *   only while `show-thumb` is set; `thumb-alignment` puts the column at the
 *   start or the end of the body. Not shown on a cover card.
 *
 * @csspart base - The card's outermost element, which carries the surface and
 *   the border.
 * @csspart header - The default header region.
 * @csspart label - The label slot within the header.
 * @csspart title - The same as `label`, by `craft-pane`'s name for it.
 * @csspart badge - The wrapper around the `badge` slot.
 * @csspart actions - The wrapper around the `actions` slot.
 * @csspart body - The region holding the thumbnail column and the content.
 * @csspart thumbnail - The fixed column the `thumbnail` slot renders into.
 * @csspart footer - The default footer region.
 * @csspart cover - A cover card's image.
 * @csspart select - The `selectable` checkbox.
 * @csspart toggle - A `collapsible` card's toggle, around its label.
 * @csspart subtitle - The wrapper around the `subtitle` slot.
 *
 * @event craft-selection-change - The `selectable` checkbox was toggled. Its
 *   `detail` holds `selected` and the click's `shiftKey`, for range selection.
 * @event craft-show - A `collapsible` card was expanded from its toggle.
 * @event craft-hide - A `collapsible` card was collapsed from its toggle.
 *
 * @attr collapsed - Collapses the card to its header.
 * @attr collapsible - Makes the label a toggle that collapses and expands the
 *   card. `header-content` replaces the toggle along with the rest of the
 *   header.
 * @attr cover-src - Makes this a cover card: the image fills the card, and the
 *   header and body are laid over it. See `luminance`.
 * @attr modified - Marks the card as modified, with a bar down its
 *   inline-start edge, as a modified field has.
 *
 * @cssproperty --c-card-border-width - Border width. Defaults to `1px`.
 * @cssproperty --c-card-radius - Corner radius. Defaults to `--c-radius-md`.
 * @cssproperty --c-card-shadow - Box shadow. Defaults to the theme's
 *   `--c-shadow-sm`, or `--c-shadow-xs` for a white card.
 * @cssproperty --c-card-fill-selected - Header and footer fill of a selected
 *   white card or one without a color. Defaults to the neutral loud fill.
 * @cssproperty --c-card-border-selected - Border color of a selected white
 *   card or one without a color. Defaults to the neutral loud border.
 * @cssproperty --c-card-text-selected - Header and footer text color of a
 *   selected white card or one without a color. Defaults to the neutral loud text color.
 * @cssproperty --c-card-padding-inline - Inline (horizontal) padding of the
 *   header, body, and footer. Defaults to `--c-spacing-md` for the
 *   header/footer, and for the body 16px, growing to 24px as the card widens
 *   from 400px to 800px.
 * @cssproperty --c-card-padding-block - Block (vertical) padding of the header,
 *   body, and footer. Defaults to `--c-spacing-sm` for the
 *   header/footer, and the same as the inline padding for the body.
 *
 * @property padding - Spacing for every padded region, from the shared spacing
 *   scale. Supplied by the `Paddable` mixin, the same as `craft-pane` and
 *   `craft-callout`. Leave it unset to keep the per-region defaults above; set
 *   the custom properties for anything the scale cannot express.
 */
export default class CraftCard extends Paddable(LitElement, {
  // The public properties, so an unset `padding` leaves the stylesheet's
  // per-region defaults alone and only an explicit value overrides them.
  customProperty: ['--c-card-padding-block', '--c-card-padding-inline'],
}) {
  // In the CP, an element's server-rendered card attributes are spread onto
  // the host with `attrs(element.cardAttributes)`, excluding `class` — the
  // component draws its own chrome rather than the server's `.card` classes.
  static override styles: CSSResultGroup = [
    unsafeCSS(choiceInputStyles),
    frameStyles,
    styles,
  ];

  /** Label shown in the header when the `label` slot is not filled. */
  @property() label = '';

  /**
   * Renders the `label` attribute as a heading at this level, the same as
   * `craft-pane`'s. It keeps the label's look. Unset, the label isn't a
   * heading, as most cards are items in a list.
   */
  @property({type: Number, attribute: 'heading-level'}) headingLevel?:
    | 1
    | 2
    | 3
    | 4
    | 5
    | 6;

  /**
   * Whether the card is in an active/selected state. Reflected to the host as
   * an `active` attribute (e.g. ElementCards binds this to row selection).
   */
  @property({type: Boolean, reflect: true})
  active = false;

  /**
   * Whether the card is collapsed to just its header. The body and footer are
   * hidden rather than unrendered, so slotted content — hidden inputs among it —
   * stays in the document and keeps posting.
   */
  @property({type: Boolean, reflect: true})
  collapsed = false;

  /**
   * Turns the label into a button that collapses and expands the card, with a
   * chevron before it. Each toggle sets `collapsed` and fires `craft-show` or
   * `craft-hide`, as `craft-disclosure` does.
   */
  @property({type: Boolean, reflect: true}) collapsible = false;

  /**
   * `small` is for cards in tight spots, such as a sidebar or under a timeline
   * event: a shorter header with smaller text, and `md` body padding.
   */
  @property({reflect: true}) size: 'small' | 'medium' = 'medium';

  /**
   * Renders a checkbox at the start of the header, for cards in a list whose
   * items can be selected. It's checked while the card is `active`; toggling it
   * sets `active` and fires `craft-selection-change`. The list keeps track of
   * what's selected.
   */
  @property({type: Boolean, reflect: true}) selectable = false;

  /**
   * Accessible name for the `selectable` checkbox. Name the item the card
   * stands for, so a list of cards doesn't read as a run of identically
   * labeled checkboxes. Falls back to "Select".
   */
  @property({attribute: 'select-label'}) selectLabel: string | null = null;

  /** Disables the `selectable` checkbox, e.g. while the list is busy. */
  @property({attribute: 'select-disabled', type: Boolean})
  selectDisabled = false;

  /** The preceding click's shift key, since `change` doesn't carry it. */
  #selectShiftKey = false;

  /** Whether the card is marked as modified, as a modified field is. */
  @property({type: Boolean, reflect: true})
  modified = false;

  /** Whether the thumbnail region renders at all, even with slotted content. */
  @property({attribute: 'show-thumb', type: Boolean}) showThumb: boolean = true;

  /**
   * Which side of the body the thumbnail column sits on. Has no effect unless
   * the `thumbnail` slot is filled and `show-thumb` is set.
   */
  @property({attribute: 'thumb-alignment'}) thumbAlignment: 'start' | 'end' =
    'start';

  /**
   * URL of an image that covers the whole card, with the header and body laid
   * over it, in place of a thumbnail. The image is decorative: the card's
   * content should say what it shows. If it fails to load, the card falls back
   * to a normal one, with its thumbnail.
   */
  @property({attribute: 'cover-src'}) coverSrc = '';

  /** Whether the cover image failed to load. */
  @state() private _coverFailed = false;

  /**
   * A cover image's luminance, as rows of regions from top to bottom, each a
   * `[P10, P90]` pair of relative luminances, or `null` for a transparent
   * region (an asset's `analysis.colors.luminance`). The card picks white or
   * black text and controls for its header and body from it. The black or
   * white behind them is fixed, and meets contrast over any image, so the
   * luminance only decides which looks better. Without it, both are white.
   *
   * The card sets `data-theme` on the children it lays over the image, so
   * their controls take the matching theme, and `data-cover`: `body` on the
   * body's and footer's, and the header's treatment on the header's: `bar`
   * when it has text, or `backed` when it has only controls.
   */
  @property({type: Array}) luminance: Luminance | string | null = null;

  /**
   * `luminance`, parsed if it was set as a JSON string, as a framework that
   * sets a custom element's attributes as its properties (Vue) would do.
   */
  private _luminance: Luminance | null = null;

  /** Children whose `data-theme` the card has set for its cover. */
  private _themed = new Set<Element>();

  /**
   * The header, footer, and thumbnail regions only render when they have
   * something in them, so their slots can't report their own changes — an
   * unrendered slot never fires `slotchange`. The controller re-renders the
   * card whenever its light DOM moves, which is how a thumbnail swapped in
   * by the element index shows up.
   */
  private _lightDom = new LightDomController(this, {characterData: true});

  /**
   * Whether the header has a label: the `label` attribute or slot, or a
   * `[data-card-label]` element in the `header` slot.
   */
  private _hasLabel(): boolean {
    return (
      !!this.label ||
      Array.from(this.children).some(
        (child) =>
          (child.slot === 'label' && showsContent(child)) ||
          (['header', 'header-content'].includes(child.slot) &&
            !!child.querySelector('[data-card-label]'))
      )
    );
  }

  /** Whether the header needs a cover bar behind its label, subtitle or badge. */
  private _hasHeaderText(): boolean {
    return (
      this._hasLabel() ||
      hasSlotted(this, 'badge') ||
      hasVisibleSlotted(this, 'subtitle')
    );
  }

  /**
   * Whether anything shows in the header: the `label` attribute, or slotted
   * content with text or anything other than empty wrappers, such as a
   * checkbox, button, or icon.
   */
  private _hasHeaderContent(): boolean {
    if (this.selectable || this.collapsible) {
      return true;
    }

    return (
      !!this.label ||
      hasVisibleSlotted(
        this,
        'header',
        'header-content',
        'label',
        'subtitle',
        'badge',
        'actions'
      )
    );
  }

  private _cover(): CoverAppearance | null {
    return this.coverSrc && !this._coverFailed
      ? coverAppearance(this._luminance, this._hasHeaderText())
      : null;
  }

  private _onCoverError = () => {
    this._coverFailed = true;
  };

  override willUpdate(changed: PropertyValues<this>) {
    super.willUpdate(changed);

    if (changed.has('luminance')) {
      this._luminance = parseLuminance(this.luminance);
    }

    if (changed.has('coverSrc')) {
      this._coverFailed = false;
    }
  }

  private _coverStyles(cover: CoverAppearance | null) {
    if (!cover) {
      return {};
    }

    const {header, body} = cover;

    return {
      '--_header-ink': ink(header.theme),
      '--_header-ink-solid': inkSolid(header.theme),
      '--_header-solid': solid(header.theme),
      '--_header-fill': surface(header.theme, header.opacity),
      '--_header-backing':
        header.treatment === 'backed'
          ? surface(header.theme, header.opacity)
          : undefined,
      '--_header-backing-hover':
        header.treatment === 'backed'
          ? surface(header.theme, COVER_BACKING_HOVER)
          : undefined,
      '--_header-rule': rule(header.theme),
      '--_body-ink': ink(body.theme),
      '--_body-ink-solid': inkSolid(body.theme),
      '--_body-solid': solid(body.theme),
      '--_body-scrim': String(body.opacity),
      '--_body-rule': rule(body.theme),
    };
  }

  override updated() {
    const cover = this._cover();
    const themed = new Set<Element>();

    if (cover) {
      for (const child of Array.from(this.children)) {
        if (child.slot === 'thumbnail') {
          continue;
        }

        const inBody =
          child.slot === '' ||
          child.slot === 'footer' ||
          child.slot === 'footer-content';
        child.setAttribute(
          'data-theme',
          inBody ? cover.body.theme : cover.header.theme
        );
        child.setAttribute(
          'data-cover',
          inBody ? 'body' : cover.header.treatment
        );

        themed.add(child);
      }
    }

    for (const child of this._themed) {
      if (!themed.has(child)) {
        child.removeAttribute('data-theme');
        child.removeAttribute('data-cover');
      }
    }

    this._themed = themed;
  }

  /** Focuses a `collapsible` card's toggle, which is what the card offers. */
  override focus(options?: FocusOptions): void {
    const toggle = this.collapsible
      ? this.renderRoot?.querySelector<HTMLElement>('.card__toggle')
      : null;

    if (toggle) {
      toggle.focus(options);
    } else {
      super.focus(options);
    }
  }

  #onToggleClick(): void {
    this.collapsed = !this.collapsed;
    this.dispatchEvent(
      new CustomEvent(this.collapsed ? 'craft-hide' : 'craft-show')
    );
  }

  #onSelectClick(event: MouseEvent): void {
    this.#selectShiftKey = event.shiftKey;
    // Ticking the box is the checkbox's business, not a click on the card.
    event.stopPropagation();
  }

  /**
   * Presses stay with the checkbox too: a list that selects on mousedown
   * would toggle the card, then the checkbox's own click would toggle it back.
   * A double-click is two toggles, not a request to open the card.
   */
  #onSelectPress(event: MouseEvent): void {
    event.stopPropagation();
  }

  /**
   * Space ticks the checkbox. A list listening for Space on the card, as
   * Garnish's does, would cancel that and might select nothing in its place.
   */
  #onSelectKeydown(event: KeyboardEvent): void {
    if (event.key === ' ') {
      event.stopPropagation();
    }
  }

  #onSelectChange(event: Event): void {
    const {checked} = event.target as HTMLInputElement;

    this.active = checked;
    this.dispatchEvent(
      new CustomEvent('craft-selection-change', {
        detail: {selected: checked, shiftKey: this.#selectShiftKey},
        bubbles: true,
        composed: true,
      })
    );
    this.#selectShiftKey = false;
  }

  private _renderSelect() {
    return html`<span class="card__select"
      ><input
        type="checkbox"
        class="cp-checkbox card__select-input"
        part="select"
        .checked=${live(this.active)}
        ?disabled=${this.selectDisabled}
        aria-label=${this.selectLabel ?? t('Select')}
        @click=${this.#onSelectClick}
        @mousedown=${this.#onSelectPress}
        @mouseup=${this.#onSelectPress}
        @dblclick=${this.#onSelectPress}
        @keydown=${this.#onSelectKeydown}
        @change=${this.#onSelectChange}
    /></span>`;
  }

  private _renderHeaderContent() {
    return html`<slot name="header-content"
      ><slot name="header">
        ${this.collapsible ? this._renderToggle() : this._renderLabelSlot()}
        <slot name="subtitle" class="card__subtitle" part="subtitle"></slot>
        <div class="card__header__suffix">
          <slot name="badge" class="card__badge" part="badge"></slot>
          <slot name="actions" class="card__actions" part="actions"></slot>
        </div> </slot
    ></slot>`;
  }

  private _renderLabelSlot(asHeading = true) {
    return html`<slot name="label" class="card__label" part="label title"
      >${
        this.label
          ? asHeading
            ? this._renderLabel()
            : html`<span class="card__label-text">${this.label}</span>`
          : nothing
      }</slot
    >`;
  }

  /**
   * A `collapsible` card's label, inside the button that toggles it. With
   * `heading-level`, the heading holds the button rather than the reverse.
   */
  private _renderToggle() {
    const toggle = html`<button
      type="button"
      class="card__toggle"
      part="toggle"
      aria-expanded=${String(!this.collapsed)}
      aria-controls="body"
      @click=${this.#onToggleClick}
    >
      <span class="card__chevron"
        ><craft-icon name="chevron-right"></craft-icon></span
      >${this._renderLabelSlot(false)}
    </button>`;

    if (!this.headingLevel) {
      return toggle;
    }

    const level = Math.min(6, Math.max(1, Number(this.headingLevel) || 2));
    const tag = unsafeStatic(`h${level}`);

    return staticHtml`<${tag} class="card__toggle-heading">${toggle}</${tag}>`;
  }

  /**
   * The `label` attribute, as a heading when `heading-level` is set. The
   * level is clamped to the six real heading elements.
   */
  private _renderLabel() {
    if (!this.headingLevel) {
      return html`<span class="card__label-text">${this.label}</span>`;
    }

    const level = Math.min(6, Math.max(1, Number(this.headingLevel) || 2));
    const tag = unsafeStatic(`h${level}`);

    return staticHtml`<${tag} class="card__label-text">${this.label}</${tag}>`;
  }

  override render() {
    const hasSlottedHeader = this._hasHeaderContent();
    const hasSlottedFooter = hasVisibleSlotted(
      this,
      'footer',
      'footer-content'
    );
    const cover = this._cover();
    const showThumbnail =
      !cover && this.showThumb && hasSlotted(this, 'thumbnail');

    return html`
      <div
        part="base"
        class="${classMap({
          card: true,
          frame: true,
          'card--has-thumbnail': showThumbnail,
          'card--cover': !!cover,
          'card--cover-bar': cover?.header.treatment === 'bar',
        })}"
        style="${styleMap({
          ...this.paddingStyles,
          ...this._coverStyles(cover),
        })}"
      >
        ${
          cover
            ? html`<img
                class="card__cover"
                part="cover"
                src="${this.coverSrc}"
                alt=""
                loading="lazy"
                decoding="async"
                @error="${this._onCoverError}"
              />`
            : nothing
        }
        ${
          hasSlottedHeader
            ? html`<div
                class="${classMap({
                  card__header: true,
                  frame__header: true,
                  'card__header--selectable': this.selectable,
                  'card__header--collapsible':
                    this.collapsible && !this.selectable,
                })}"
                part="header"
              >
                <div class="card__header-row">
                  ${
                    this.selectable
                      ? this._renderSelect()
                      : html`<span class="card__header-strut"></span>`
                  }${this._renderHeaderContent()}
                </div>
              </div>`
            : nothing
        }

        <div
          id="body"
          part="body"
          class="${classMap({
            'card-body': true,
            frame__body: true,
            'card-body--thumb-start':
              showThumbnail && this.thumbAlignment === 'start',
            'card-body--thumb-end':
              showThumbnail && this.thumbAlignment === 'end',
          })}"
        >
          <div
            class="card-body__thumb"
            part="thumbnail"
            ?hidden="${!showThumbnail}"
          >
            <slot name="thumbnail"></slot>
          </div>

          <div class="card-body__main">
            <slot></slot>
          </div>
        </div>

        ${
          hasSlottedFooter
            ? html`<div class="card__footer frame__footer" part="footer">
                <slot name="footer-content"><slot name="footer"></slot></slot>
              </div>`
            : nothing
        }
      </div>
    `;
  }
}

if (!customElements.get('craft-card')) {
  customElements.define('craft-card', CraftCard);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-card': CraftCard;
  }
}
