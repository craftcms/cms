import {html, LitElement, nothing, type PropertyValues} from 'lit';
import {property} from 'lit/decorators.js';
import {classMap} from 'lit/directives/class-map.js';
import {ifDefined} from 'lit/directives/if-defined.js';
import {live} from 'lit/directives/live.js';
import {FormAssociated, type FormValue} from '@src/mixins/FormAssociated';
import visuallyHiddenStyles from '@src/styles/visually-hidden.styles';
import {emitChange, emitInput} from '@src/utilities/form-events';
import type CraftButton from '../button/button.js';
import type CraftRadioGroup from '../radio-group/radio-group.js';
import type CraftSlidePicker from '../slide-picker/slide-picker.js';
import styles from './slide-picker-button.styles.js';
import '../button/button.js';
import '../popover/popover.js';
import '../radio/radio.js';
import '../radio-group/radio-group.js';
import '../slide-picker/slide-picker.js';
import '../tooltip/tooltip.js';

/** One of the values a `craft-slide-picker-button` offers as a picture. */
export interface SlidePickerChoice {
  value: number;
  /** Shown below the picture: "1/3". */
  label: string;
  /** How many segments the picture has. */
  segments: number;
  /** How many of them are filled. */
  filled: number;
}

/**
 * @summary A small button that shows a value as a static copy of a slide
 * picker's segments, and opens a full-size `craft-slide-picker` in a popover
 * to change it.
 *
 * For a slide picker that sits in a dense row, such as a widget's column
 * count or a field layout element's width, where full-size segments don't
 * fit. The button is the target, so the segments drawn in it can stay small.
 *
 * The button shows no text, so its tooltip, the value, is its visible label
 * and its name: "3 columns". `item-label`, the name of the item it sizes,
 * describes it, so buttons on several items are told apart. `slider-label` is
 * shown only in the popover, below its slide picker, and names that slide
 * picker.
 *
 * Values that don't make one even scale, such as quarters and thirds, can be
 * offered as `choices` instead: pictures of each, one of which is picked.
 *
 * @attr name - Field name. The button posts its value under it, like any
 * other input.
 * @attr disabled - Stops the button opening the popover, and leaves the value
 * out of form submission.
 *
 * @fires input - Emitted when the value is changed in the popover.
 * @fires change - Emitted when the value is changed in the popover. Every
 * change is a commit, so it follows each `input`.
 *
 * @cssproperty --c-slide-picker-segment-fill - Fill of the segments past the
 * value, in the button and the popover. Defaults to
 * `--c-color-neutral-fill-quiet` in the button and `transparent` in the
 * popover.
 * @cssproperty --c-slide-picker-segment-active-fill - Fill of the segments up
 * to the value, in the button and the popover. Defaults to a dark neutral in
 * the button and `--c-color-accent-fill-loud` in the popover. Set it only
 * with a fill that holds 3:1 against the surface.
 */
export default class CraftSlidePickerButton extends FormAssociated(LitElement) {
  static override styles = [visuallyHiddenStyles, styles];

  /**
   * The label of the slide picker in the popover, shown below it and naming
   * it. It isn't shown on the button, whose tooltip shows the value, and it
   * isn't part of the button's name.
   */
  @property({attribute: 'slider-label'}) sliderLabel = '';
  /**
   * The name of the item the button sizes, such as a widget's title. It
   * describes the button, so the buttons on several items are told apart:
   * "3 columns", described by "Recent Entries". Keep it in step with the
   * item's name.
   */
  @property({attribute: 'item-label'}) itemLabel = '';
  /** The selected value. */
  @property({type: Number}) value = 0;
  /** Lowest selectable value. */
  @property({type: Number}) min = 0;
  /** Highest selectable value. */
  @property({type: Number}) max = 100;
  /** Spacing between selectable values. */
  @property({type: Number}) step = 10;
  /**
   * Unit shown and announced after the value, as `craft-slide-picker` takes
   * it: a word gets a space ("3 columns"), a symbol doesn't ("100%"). The
   * value starts the button's name, so set this or `valueLabel` whenever the
   * number alone doesn't say what it counts: "50% width", not "50".
   */
  @property({attribute: 'value-unit'}) valueUnit = '';
  /**
   * Formats the value, for when a number and a unit are not enough. A
   * property rather than an attribute, so bind it with `.valueLabel`.
   */
  @property({attribute: false}) valueLabel?: (value: number) => string;
  /**
   * The values to offer, lowest first, for when they don't make one even
   * scale: quarters and thirds. The popover shows them as a group of radios,
   * each with a picture of its segments, instead of a slide picker, and `min`,
   * `max` and `step` aren't used. The button shows the current choice's
   * segments, or those of the closest one below a value that isn't offered.
   */
  @property({attribute: false}) choices?: SlidePickerChoice[];
  /** Opens the popover with a slide picker that can't be changed. */
  @property({type: Boolean, reflect: true}) readonly = false;
  /** Passed to the button; see `craft-button`'s `flush`. */
  @property() flush?: string;

  override _formValue(): FormValue {
    return String(this.value);
  }

  override _restoreFormValue(value: FormValue): void {
    this.value = Number(value ?? this.min);
  }

  #valueText(value: number): string {
    if (this.valueLabel) {
      return this.valueLabel(value);
    }
    const unit = this.valueUnit.trim();
    const separator = /^\p{L}/u.test(unit) ? ' ' : '';
    return unit ? `${value}${separator}${unit}` : `${value}`;
  }

  #onLabelClick = (): void => {
    this.renderRoot
      .querySelector<HTMLElement>(
        'craft-slide-picker, craft-radio[checked] input'
      )
      ?.focus();
  };

  #onPickerInput = (event: Event): void => {
    event.stopPropagation();
  };

  #onPickerChange = (event: Event): void => {
    event.stopPropagation();
    this.value = (event.target as CraftSlidePicker).value;
    emitInput(this);
    emitChange(this);
  };

  #onChoiceInput = (event: Event): void => {
    event.stopPropagation();
  };

  #onChoiceChange = (event: Event): void => {
    event.stopPropagation();
    this.value = Number((event.currentTarget as CraftRadioGroup).value);
    emitInput(this);
    emitChange(this);
  };

  get #currentChoice(): SlidePickerChoice | undefined {
    return (
      this.choices?.filter(({value}) => value <= this.value).at(-1) ??
      this.choices?.[0]
    );
  }

  #renderSegments(segments: number, filled: number) {
    return html`
      <span
        class="segments"
        style="--_filled: ${filled}; --_count: ${segments}"
        aria-hidden="true"
      >
        ${Array.from(
          {length: segments},
          (_, index) =>
            html`<span
              class=${classMap({
                segment: true,
                'is-active': index < filled,
                'is-last-active': index === filled - 1,
              })}
            ></span>`
        )}
      </span>
    `;
  }

  #renderChoices(choices: SlidePickerChoice[]) {
    return html`
      <craft-radio-group
        appearance="card-group"
        name="choice"
        labelled-by="slider-label"
        ?disabled=${this.readonly}
        .value=${live(String(this.value))}
        @input=${this.#onChoiceInput}
        @change=${this.#onChoiceChange}
      >
        ${choices.map(
          ({value, label, segments, filled}) => html`
            <craft-radio>
              <input slot="input" type="radio" value=${value} />
              <span slot="icon">${this.#renderSegments(segments, filled)}</span>
              <label slot="label"
                >${label}
                <span class="cp-visually-hidden"
                  >(${this.#valueText(value)})</span
                ></label
              >
            </craft-radio>
          `
        )}
      </craft-radio-group>
    `;
  }

  #renderSlidePicker() {
    return html`
      <craft-slide-picker
        labelled-by="slider-label"
        value-unit=${this.valueUnit}
        .valueLabel=${this.valueLabel}
        .min=${this.min}
        .max=${this.max}
        .step=${this.step}
        .value=${this.value}
        ?readonly=${this.readonly}
        @input=${this.#onPickerInput}
        @change=${this.#onPickerChange}
      ></craft-slide-picker>
    `;
  }

  override updated(changed: PropertyValues<this>) {
    super.updated(changed);

    // `_formDisabled` changes while `disabled` is reflected, after `render()`.
    const invoker = this.renderRoot.querySelector<CraftButton>('craft-button');
    if (invoker) {
      invoker.disabled = this.disabled || this._formDisabled;
    }
  }

  override render() {
    const valueText = this.#valueText(this.value);
    const choices = this.choices?.length ? this.choices : undefined;
    const choice = this.#currentChoice;
    const steps: number[] = [];
    if (!choice) {
      for (let value = this.min; value <= this.max; value += this.step) {
        steps.push(value);
      }
    }

    return html`
      <craft-popover
        placement="bottom"
        class=${classMap({'has-choices': Boolean(choices)})}
      >
        <craft-button
          id="invoker"
          slot="invoker"
          type="button"
          variant="plain"
          size="small"
          flush=${ifDefined(this.flush)}
          aria-describedby=${this.itemLabel ? 'item-label' : nothing}
        >
          ${
            choice
              ? this.#renderSegments(choice.segments, choice.filled)
              : this.#renderSegments(
                  steps.length,
                  steps.filter((value) => value <= this.value).length
                )
          }
        </craft-button>
        <div
          class="content"
          slot="content-body"
          style=${choices ? `--_choices: ${choices.length}` : nothing}
        >
          ${choices ? this.#renderChoices(choices) : this.#renderSlidePicker()}
          <span id="slider-label" class="label" @click=${this.#onLabelClick}
            >${this.sliderLabel}</span
          >
        </div>
      </craft-popover>
      <span id="item-label" hidden>${this.itemLabel}</span>
      <craft-tooltip for="invoker" invoker-relation="label"
        >${valueText}</craft-tooltip
      >
    `;
  }
}

if (!customElements.get('craft-slide-picker-button')) {
  customElements.define('craft-slide-picker-button', CraftSlidePickerButton);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-slide-picker-button': CraftSlidePickerButton;
  }
}
