import {html, LitElement, type PropertyValues} from 'lit';
import {property} from 'lit/decorators.js';

/**
 * @summary Lays fields out on a twelve-column grid that collapses as its
 * container narrows. Children take a full row by default, and a `width-*`
 * class gives them a fraction of one.
 *
 * The breakpoints are container queries rather than media queries, so a group
 * inside a narrow pane stacks even on a wide screen — the layout follows the
 * space the fields actually have.
 *
 * @slot - The fields to lay out. Add `width-25`, `width-33`, `width-50`,
 *   `width-66`, or `width-75` to a child to give it a fraction of the row.
 *   An empty `.line-break` child starts a new row without adding a gap.
 *
 * @cssproperty [--c-field-group-gap=var(--c-spacing-lg)] - The space between
 *   rows of fields. The main content pane of a full-page form sets it wider.
 * @cssproperty [--c-field-group-separator-spacing=var(--c-spacing-lg)] - In a
 *   `separated` group, the space on each side of a column hairline.
 */
export default class CraftFieldGroup extends LitElement {
  /**
   * Widens the gap between columns and draws a hairline down the middle of
   * it, between fields that share a row.
   */
  @property({type: Boolean, reflect: true}) separated = false;

  private readonly resizeObserver = new ResizeObserver(() =>
    this.scheduleColumnUpdate()
  );

  private readonly childObserver = new MutationObserver(() => {
    this.observeChildren();
    this.scheduleColumnUpdate();
  });

  private columnUpdateFrame: number | null = null;

  override connectedCallback(): void {
    super.connectedCallback();
    this.toggleColumnTracking();
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();
    this.stopColumnTracking();
  }

  protected override updated(changedProperties: PropertyValues<this>): void {
    if (changedProperties.has('separated')) {
      this.toggleColumnTracking();
    }
  }

  private toggleColumnTracking(): void {
    this.stopColumnTracking();

    if (!this.separated || !this.isConnected) {
      return;
    }

    this.childObserver.observe(this, {childList: true});
    this.observeChildren();
    this.scheduleColumnUpdate();
  }

  private stopColumnTracking(): void {
    this.childObserver.disconnect();
    this.resizeObserver.disconnect();
    if (this.columnUpdateFrame !== null) {
      cancelAnimationFrame(this.columnUpdateFrame);
      this.columnUpdateFrame = null;
    }
    for (const child of this.children) {
      child.removeAttribute('data-follows-column');
    }
  }

  /**
   * Watches the group and each child, since showing or hiding a child can
   * reflow the rows without resizing the group.
   */
  private observeChildren(): void {
    this.resizeObserver.disconnect();
    this.resizeObserver.observe(this);
    for (const child of this.children) {
      this.resizeObserver.observe(child);
    }
  }

  private scheduleColumnUpdate(): void {
    if (this.columnUpdateFrame !== null) {
      return;
    }

    this.columnUpdateFrame = requestAnimationFrame(() => {
      this.columnUpdateFrame = null;
      this.updateColumns();
    });
  }

  /**
   * Marks each child that sits beside the one before it, so its hairline can
   * be drawn. Rows break at different points as the container narrows and as
   * children show or hide, so this follows the layout rather than the widths.
   */
  private updateColumns(): void {
    let previous: HTMLElement | null = null;

    for (const child of this.children) {
      if (
        !(child instanceof HTMLElement) ||
        child.localName === 'style' ||
        child.localName === 'slot'
      ) {
        continue;
      }

      const shown = child.getClientRects().length > 0;
      child.toggleAttribute(
        'data-follows-column',
        shown && previous !== null && previous.offsetTop === child.offsetTop
      );

      if (shown) {
        previous = child;
      }
    }
  }

  protected override render() {
    return html`
      <style>
        craft-field-group {
          display: grid;
          grid-template-columns: repeat(12, minmax(0, 1fr));
          gap: var(--gap, var(--c-field-group-gap, var(--c-spacing-lg)))
            var(--c-spacing-md);
          container-type: inline-size;
        }

        /* Each row takes two tracks, one for headings and instructions and
           one for inputs. Every child spans both, so a child that isn't a
           field can't leave a one-track hole for the next child to fill. */
        craft-field-group > * {
          grid-column: 1 / -1;
          grid-row: span 2;
          min-width: 0;
        }

        /* A field puts its heading and input in the row's two tracks, so the
           inputs in a row line up however long the headings beside them are.
           Without a row gap of its own, its input sits right below its
           heading instead of a whole gap below. */
        craft-field-group > craft-field:not([hidden], .hidden) {
          display: grid;
          grid-template-columns: minmax(0, 1fr);
          grid-template-rows: subgrid;
          row-gap: 0;
          /* In a flex group, such as a fieldset's auto-widths row, the field
             isn't a subgrid. Stretched to a taller neighbor, it keeps its rows
             at the top instead of growing them. */
          align-content: start;
          --c-field-headless-input-row: 2;
        }

        /* A field that has the row to itself has nothing to line up with, so
           it stays a block: a subgrid lays out its content more than once
           while the rows are sized, which adds up in a large Matrix field.
           A field with no visible heading spans its input over both tracks
           there, so the row gap leaves no space above it (see craft-field).
           Beside other fields, its input stays in line with theirs. The
           property is set on every field, so nested fields don't inherit it. */
        craft-field-group:not(.auto-widths)
          > craft-field:not(
            [hidden],
            .hidden,
            .width-25,
            .width-33,
            .width-50,
            .width-66,
            .width-75
          ) {
          display: block;
          --c-field-headless-input-row: 1 / span 2;
        }

        /* A line break gets no row of its own, since an empty row would still
           add a gap. The child after it starts a row instead, keeping its span:
           the width rules below give only spans, and :not() outweighs them. */
        craft-field-group > .line-break {
          display: none;
        }

        craft-field-group > .line-break + :not(.line-break) {
          grid-column-start: 1;
        }

        /* Capped so the eleven gaps never crowd out the columns in a narrow
           group, such as a details panel, where fields don't share rows. */
        craft-field-group[separated] {
          --_column-gap: min(
            calc(
              var(--c-field-group-separator-spacing, var(--c-spacing-lg)) * 2
            ),
            100% / 12
          );
          column-gap: var(--_column-gap);
        }

        /* Half the column gap, but in cqi: a percentage here would resolve
           against the field, not the group. The field's status indicator
           sits on the hairline rather than against the previous column. */
        craft-field-group[separated] > [data-follows-column] {
          position: relative;
          --_hairline-offset: calc(
            min(
                calc(
                  var(--c-field-group-separator-spacing, var(--c-spacing-lg)) *
                    2
                ),
                100cqi / 12
              ) /
              2
          );
          --c-field-indicator-inset: var(--_hairline-offset);
        }

        craft-field-group[separated] > [data-follows-column]::before {
          content: '';
          position: absolute;
          inset-block: 0;
          inset-inline-start: calc(var(--_hairline-offset) * -1);
          border-inline-start: 1px solid var(--c-color-neutral-border-quiet);
          pointer-events: none;
        }

        craft-field-group.auto-widths > :not([class*='width-']) {
          width: fit-content;
        }

        craft-field-group.auto-widths > :not([class*='width-']) craft-select {
          width: max-content;
          max-width: 100%;
        }

        /* The width classes are listed rather than matched with [class*=], which
           inside :has() makes Chromium restyle the whole document on every class
           change. They're the FieldWidth enum's values. */
        craft-field[fieldset]
          > craft-field-group.auto-widths:not(
            :has(
              > :is(
                .width-25,
                .width-33,
                .width-50,
                .width-66,
                .width-75,
                .width-100
              )
            )
          ) {
          display: flex;
          flex-wrap: wrap;
          gap: var(--c-spacing-sm) var(--c-spacing-md);
        }

        /* Sub-labels of grouped inputs. --c-text-quiet is the lightest text
           color that still meets WCAG AA contrast at this size. */
        craft-field[fieldset] > craft-field-group.auto-widths {
          --c-field-label-font-size: var(--c-text-sm);
          --c-field-label-font-weight: var(--font-weight-semibold, 600);
          --c-field-label-color: var(--c-text-quiet);
          --c-field-label-line-height: 1;
          --c-field-label-margin-block-end: var(--c-spacing-sm);
          margin-block-start: var(--c-spacing-sm);
        }

        craft-field[fieldset][required]
          > craft-field-group
          craft-field[required]
          > [slot='label']
          craft-icon[name='asterisk'][data-craft-field-decoration] {
          display: none;
        }

        craft-field[fieldset][required]
          > craft-field-group
          craft-field[required]
          > [slot='label']
          > [data-craft-field-decoration]:not(:has(craft-info-icon)) {
          display: contents !important;
        }

        craft-field[fieldset][required]
          > craft-field-group
          craft-field[required]:not([translatable])::part(actions) {
          margin-inline-start: var(--_label-text-bearing);
        }

        @container (min-width: 30rem) {
          craft-field-group.auto-widths > :not([class*='width-']) {
            grid-column: span 2;
          }

          craft-field-group > .width-25 {
            grid-column: auto / span 3;
          }

          craft-field-group > .width-33 {
            grid-column: auto / span 4;
          }

          craft-field-group > .width-50 {
            grid-column: auto / span 6;
          }

          craft-field-group > .width-66 {
            grid-column: auto / span 6;
          }

          craft-field-group > .width-75 {
            grid-column: auto / span 6;
          }
        }

        @container (min-width: 50rem) {
          craft-field-group.auto-widths > :not([class*='width-']) {
            grid-column: span 1;
          }

          craft-field-group.auto-widths
            > :not([class*='width-']):has(craft-select) {
            grid-column: span 2;
          }

          craft-field-group > .width-25 {
            grid-column: auto / span 3;
          }

          craft-field-group > .width-33 {
            grid-column: auto / span 4;
          }

          craft-field-group > .width-50 {
            grid-column: auto / span 6;
          }

          craft-field-group > .width-66 {
            grid-column: auto / span 8;
          }

          craft-field-group > .width-75 {
            grid-column: auto / span 9;
          }
        }

        @container (min-width: 25rem) and (max-width: calc(50rem - 1px)) {
          craft-field-group > .width-25 {
            grid-column: auto / span 6;
          }
        }
      </style>
      <slot></slot>
    `;
  }

  protected override createRenderRoot(): HTMLElement | DocumentFragment {
    return this;
  }
}

if (!customElements.get('craft-field-group')) {
  customElements.define('craft-field-group', CraftFieldGroup);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-field-group': CraftFieldGroup;
  }
}
