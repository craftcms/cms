import {
  LitElement,
  html,
  nothing,
  type PropertyValues,
  type TemplateResult,
} from 'lit';
import {property} from 'lit/decorators.js';
import {classMap} from 'lit/directives/class-map.js';
import {ifDefined} from 'lit/directives/if-defined.js';
import '../info-icon/info-icon.js';
import '../button/button.js';
import {baseFieldStyles} from '@src/styles/form.styles';
import {FormControl, type AriaReferenceConfig} from '@src/mixins/FormControl';
import visuallyHiddenStyles from '@src/styles/visually-hidden.styles.js';
import styles from './field.styles.js';
import {HasSlotController} from '@src/utilities/slot';
import {t} from '@src/utilities/translate';

type FormControlTarget = HTMLElement & {
  addToAriaLabelledBy(element: HTMLElement, config?: AriaReferenceConfig): void;
  removeFromAriaLabelledBy(element: HTMLElement): void;
  addToAriaDescribedBy(
    element: HTMLElement,
    config?: AriaReferenceConfig
  ): void;
  removeFromAriaDescribedBy(element: HTMLElement): void;
};

/**
 * @summary A generic form-field shell that renders the standard CP field chrome
 * (label, instructions, tip/warning notices, errors and status badge) around
 * any slotted control, mirroring the server-side field wrapper
 * (`FormFields::fieldHtml()` / `forms/field.blade.php`).
 *
 * The shell never touches the slotted input's value, validation or events —
 * it only provides the surrounding chrome and the label/description aria
 * wiring.
 *
 * @slot input - The wrapped control. Required.
 * @slot label - The field label. Alternative to the `label` attribute.
 * @slot help-text - The field instructions. Alternative to the `help-text`
 *   attribute.
 * @slot after - A control below the main one that the field's instructions
 *   and errors describe too, such as the input for a custom value.
 * @slot feedback - Validation errors (e.g. an error list).
 * @slot tip - Tip notice content, rendered inside an info callout.
 * @slot warning - Warning notice content, rendered inside a warning callout.
 * @slot label-badge - A short badge right after the label, styled like the
 *   read-only badge, such as one saying the field changed. Give it its colors.
 * @slot label-extra - Extra heading content, rendered after a flex-grow spacer.
 *   @deprecated Use `actions` or `end-actions` instead.
 * @slot actions - Field-level actions (copy-value buttons, field settings
 *   menus), rendered as a group right after a visible label,
 *   or at the end of the heading when the label is visually hidden.
 * @slot end-actions - Field-level controls that sit at the end of the
 *   heading, in the same group as `actions`, such as a “Hide” checkbox.
 *
 * @cssproperty [--c-field-label-line-height=1.2] - The label's line height.
 * @cssproperty --c-field-inline-label-size - The heading's width in the
 *   `inline` layout. Defaults to fitting its content, up to 40% of the field;
 *   set a fixed width to line up the controls of stacked fields.
 * @cssproperty --c-field-indicator-inset - How far the changed/outdated
 *   indicator sits before the field's leading edge. Set it to the padding of
 *   whatever holds the field, so the indicator runs along that edge. Defaults
 *   to `--c-spacing-lg`.
 */
export default class CraftField extends FormControl(LitElement) {
  static override styles = [visuallyHiddenStyles, baseFieldStyles, styles];

  /** Renders the required indicator inside the label. */
  @property({type: Boolean, reflect: true}) required = false;

  /** Renders the translation icon inside the label. */
  @property({type: Boolean, reflect: true}) translatable = false;

  /** Accessible description for the translation icon. */
  @property({attribute: 'translation-description'})
  translationDescription: string = t('This field is translatable.');

  /**
   * Group semantics: sets `role="group"` + `aria-labelledby` on the host
   * instead of a `label[for]` association, like the server-side `fieldset`
   * config option.
   */
  @property({type: Boolean, reflect: true}) fieldset = false;

  /** Status badge modifier (e.g. `modified`, `outdated`). */
  @property({reflect: true}) status?: string;

  /** Human-facing label for the status badge. */
  @property({attribute: 'status-label'}) statusLabel?: string;

  /**
   * Writing direction of the input container. Defaults to the closest `dir`
   * attribute, falling back to the document direction.
   */
  @property({reflect: true}) orientation?: 'ltr' | 'rtl';

  /**
   * Style hook mirroring the server-side `.field.has-errors` class. Kept in
   * sync automatically with the presence of `feedback` slot content; can
   * also be set manually when no feedback node is slotted.
   */
  @property({type: Boolean, reflect: true, attribute: 'has-errors'})
  hasErrors = false;

  /**
   * How the field is laid out. `block` stacks the heading above the control.
   * `inline` puts the heading beside the control, level with its first line,
   * with the instructions under the control wherever they're positioned, and
   * notices and errors under them.
   */
  @property({reflect: true}) layout: 'block' | 'inline' = 'block';

  /** Where the instructions render relative to the input. */
  @property({attribute: 'instructions-position'})
  instructionsPosition: 'before' | 'after' = 'before';

  /**
   * Visually hides the instructions, keeping them in the input's accessible
   * description, such as when a placeholder repeats them.
   */
  @property({type: Boolean, reflect: true, attribute: 'instructions-sr-only'})
  instructionsSrOnly = false;

  /**
   * Overrides the inferred width behavior. By default, the field spans its
   * column, unless the slotted single-line control declares a `maxlength`
   * (reflected onto the host as `has-maxlength`) — which shrinks the input
   * to the control's width, while the heading and feedback still span the
   * column.
   * `full` spans the column despite a `maxlength`; `auto` shrinks without
   * one.
   */
  @property({type: String, reflect: true}) width?: 'full' | 'auto';

  private readonly __hasSlot = new HasSlotController(
    this,
    'heading-prefix',
    'label-extra',
    'actions',
    'end-actions',
    'heading-suffix'
  );

  private __lightDomObserver = new MutationObserver(() =>
    this.__onLightDomChanged()
  );

  /**
   * A Lit control reflects a `width` property set by a framework such as
   * Vue after it's slotted, which the child list observer doesn't see.
   */
  private __controlWidthObserver = new MutationObserver(() =>
    this.__syncControlWidth()
  );

  /** The slotted control the field last wired up. */
  private __enhancedInput: HTMLElement | null = null;

  override connectedCallback(): void {
    super.connectedCallback();
    this.__enhancedInput = this._control ?? null;
    this.__lightDomObserver.observe(this, {childList: true});
    this.__controlWidthObserver.observe(this, {
      attributeFilter: ['width'],
      subtree: true,
    });
    this.__syncHasErrors();
    this.__syncHasMaxlength();
    this.__syncControlWidth();
    void this.updateComplete.then(() => {
      // Nested controls initialize their ARIA references after the field connects.
      if (this._labelNode) {
        this.addToAriaLabelledBy(this._labelNode);
      }
      this.__wireDescribedBy();
    });
  }

  /**
   * Reflects whether the slotted control declares a `maxlength` onto the
   * host, where the stylesheet can react to it — a shadow stylesheet can't
   * observe light-DOM children via `:host(:has(…))`. Multi-line controls
   * are left out: a character limit says nothing about how wide they are.
   */
  private __syncHasMaxlength(): void {
    const control = this.querySelector(':scope > [slot="input"]');
    this.toggleAttribute(
      'has-maxlength',
      Boolean(
        control?.hasAttribute('maxlength') &&
        !control.matches('textarea, craft-textarea')
      )
    );
  }

  /**
   * Mirrors the slotted control's `width` override onto the host when the
   * field doesn't declare one of its own, so the `has-maxlength` shrink
   * styles honor the control's opt-out (`width="full"` on a maxlength'd
   * control must keep the whole field spanning its column).
   */
  private __syncControlWidth(): void {
    if (this.width !== undefined) {
      return;
    }

    const width = this.querySelector(':scope > [slot="input"]')?.getAttribute(
      'width'
    );

    if (width === 'full' || width === 'auto') {
      this.width = width;
    }
  }

  override disconnectedCallback(): void {
    super.disconnectedCallback();
    this.__lightDomObserver.disconnect();
    this.__controlWidthObserver.disconnect();
  }

  override updated(changedProperties: PropertyValues): void {
    super.updated(changedProperties);

    // The light DOM observer catches help text nodes being added or swapped,
    // but not the help text property gaining or losing content.
    if (changedProperties.has('helpText')) {
      this.__wireDescribedBy();
    }

    if (changedProperties.has('fieldset')) {
      this.__syncFieldsetSemantics();
    }

    if (
      changedProperties.has('label') ||
      changedProperties.has('required') ||
      changedProperties.has('translatable') ||
      changedProperties.has('translationDescription')
    ) {
      // Setting `label` rewrites the label node's textContent, wiping any
      // decorations, so re-sync afterwards.
      this.__syncLabelDecorations();
    }
  }

  /**
   * The wrapped control. Exposed for consumers; the shell never mutates its
   * value or listens to its events.
   */
  get control(): HTMLElement | undefined {
    return this._control ?? undefined;
  }

  protected get _resolvedOrientation(): 'ltr' | 'rtl' {
    if (this.orientation) {
      return this.orientation;
    }
    const dir =
      (this.closest('[dir]') as HTMLElement | null)?.getAttribute('dir') ??
      document.documentElement.getAttribute('dir');
    return dir?.toLowerCase() === 'rtl' ? 'rtl' : 'ltr';
  }

  /**
   * Links tip/warning notices (and any late-registered instructions or
   * feedback nodes) into the input's `aria-describedby`, mirroring the
   * server-side `describedBy` computation.
   */
  protected override _enhanceLightDomA11y(): void {
    super._enhanceLightDomA11y();
    this.__wireDescribedBy();
    this.__syncFieldsetSemantics();
  }

  /**
   * Hands the label to the slotted control when it manages its own
   * references, and otherwise names the control, or the field as a group.
   */
  override addToAriaLabelledBy(
    element: HTMLElement,
    customConfig: AriaReferenceConfig = {}
  ): void {
    const control = this.__formControlTarget();
    if (control) {
      control.addToAriaLabelledBy(element, {
        ...customConfig,
        idPrefix: `field-${customConfig.idPrefix ?? 'label'}`,
      });
      return;
    }

    if (this.fieldset || !this.__hasNativeLabelTarget()) {
      this.__addGroupAriaReference('aria-labelledby', element, 'label');
      return;
    }

    super.addToAriaLabelledBy(element, customConfig);
  }

  /**
   * Adds an element to the field's `aria-describedby`, so a control outside
   * the field can still be described by it.
   */
  override addToAriaDescribedBy(
    element: HTMLElement,
    customConfig: AriaReferenceConfig = {}
  ): void {
    const control = this.__formControlTarget();
    if (control) {
      control.addToAriaDescribedBy(element, {
        ...customConfig,
        idPrefix: `field-${customConfig.idPrefix ?? 'description'}`,
      });
      return;
    }

    if (this.fieldset || !this.__hasNativeLabelTarget()) {
      this.__addGroupAriaReference(
        'aria-describedby',
        element,
        customConfig.idPrefix ?? 'description'
      );
      return;
    }

    super.addToAriaDescribedBy(element, customConfig);
  }

  /** Takes a label back from wherever `addToAriaLabelledBy()` gave it. */
  override removeFromAriaLabelledBy(element: HTMLElement): void {
    const control = this.__formControlTarget();
    if (control) {
      control.removeFromAriaLabelledBy(element);
      return;
    }

    if (this.fieldset || !this.__hasNativeLabelTarget()) {
      this.__removeGroupAriaReference('aria-labelledby', element);
      return;
    }

    super.removeFromAriaLabelledBy(element);
  }

  /** Takes a description back from wherever `addToAriaDescribedBy()` gave it. */
  override removeFromAriaDescribedBy(element: HTMLElement): void {
    const control = this.__formControlTarget();
    if (control) {
      control.removeFromAriaDescribedBy(element);
      return;
    }

    if (this.fieldset || !this.__hasNativeLabelTarget()) {
      this.__removeGroupAriaReference('aria-describedby', element);
      return;
    }

    super.removeFromAriaDescribedBy(element);
  }

  // `readOnly` (attribute: `readonly`) renders the read-only badge in the
  // heading.

  override render() {
    const classes = classMap({
      'form-field': true,
      [`form-field--${this.status}`]: !!this.status,
    });

    // the heading moves beside the control; everything else follows the control in its column
    if (this.layout === 'inline') {
      return html`
        <div class=${classes}>
          ${this._statusBadgeTemplate()}
          <div class="form-field__group-one">${this._labelTemplate()}</div>
          <div class="form-field__group-two">
            ${this._inputGroupTemplate()} ${this._helpTextTemplate()}
            ${this._feedbackTemplate()}
          </div>
        </div>
      `;
    }

    return html`
      <div class=${classes}>
        ${this._statusBadgeTemplate()}
        <div class="form-field__group-one">${this._groupOneTemplate()}</div>
        <div class="form-field__group-two">${this._groupTwoTemplate()}</div>
      </div>
    `;
  }

  protected override _groupOneTemplate() {
    return html`
      ${this._labelTemplate()}
      ${
        this.instructionsPosition === 'before'
          ? this._helpTextTemplate()
          : nothing
      }
    `;
  }

  protected override _groupTwoTemplate() {
    return html`
      ${this._inputGroupTemplate()}
      ${
        this.instructionsPosition === 'after'
          ? this._helpTextTemplate()
          : nothing
      }
      ${this._feedbackTemplate()}
    `;
  }

  /**
   * The field heading: label, read-only badge, flex-grow spacer, label extras
   * and actions, mirroring `.field > .heading` in the Blade wrapper. Skipped
   * entirely when there's nothing to put in it.
   *
   * Beside a visible label, the actions follow it and its indicators, so a
   * field's menu sits with the name it acts on. Otherwise they go at the end.
   * End actions, such as a “Hide” checkbox, always sit at the end.
   *
   * With `label-sr-only`, the label stays available to screen readers but is
   * visually hidden, along with the read-only badge that belongs to it. When
   * they're all the heading has, the whole heading is hidden rather than just
   * the label, so it leaves the flow and takes no gap; otherwise only the
   * label is, keeping the rest visible.
   */
  protected override _labelTemplate() {
    const hasLabel = this.__hasLabel;
    const hasLabelExtra = this.__hasSlot.test('label-extra');
    const hasEndActions = this.__hasSlot.test('end-actions');
    const hasActions = this.__hasSlot.test('actions') || hasEndActions;
    const hasOtherContent =
      hasLabelExtra ||
      hasActions ||
      (this.readOnly && !this.labelSrOnly) ||
      this.__hasSlot.test('label-badge') ||
      this.__hasSlot.test('heading-prefix') ||
      this.__hasSlot.test('heading-suffix');

    if (!hasLabel && !hasOtherContent && !this.readOnly) {
      return html``;
    }

    const actionsBesideLabel = hasActions && hasLabel && !this.labelSrOnly;
    const actions = hasActions
      ? html`
          <div
            class=${classMap({
              'field-actions': true,
              'field-actions--beside-label': actionsBesideLabel,
              'field-actions--fill': actionsBesideLabel && hasEndActions,
              'field-actions--after-text':
                actionsBesideLabel && !this.__hasLabelDecorations,
            })}
            part="actions"
            role="group"
            aria-label=${t('Field actions')}
          >
            <slot name="actions"></slot>
            <slot name="end-actions" class="field-actions__end"></slot>
          </div>
        `
      : html`<slot name="actions"></slot><slot name="end-actions"></slot>`;

    let label: TemplateResult | typeof nothing = nothing;
    if (hasLabel) {
      label =
        this.labelSrOnly && hasOtherContent
          ? html`<span class="cp-visually-hidden"
              ><slot name="label"></slot
            ></span>`
          : html`<slot name="label"></slot>`;
    }

    return html`
      <div
        class=${classMap({
          'form-field__label': true,
          'cp-visually-hidden': this.labelSrOnly && !hasOtherContent,
        })}
      >
        <slot name="heading-prefix"></slot>
        ${label}
        ${
          this.readOnly
            ? html`<span
                class=${classMap({
                  'read-only-badge': true,
                  'cp-visually-hidden': this.labelSrOnly && hasOtherContent,
                })}
                >${t('Read Only')}</span
              >`
            : nothing
        }
        <slot name="label-badge"></slot>
        ${actionsBesideLabel ? actions : nothing}
        ${
          hasLabelExtra || (hasActions && !actionsBesideLabel)
            ? html`<div class="flex-grow"></div>`
            : nothing
        }
        <slot name="label-extra"></slot>
        ${actionsBesideLabel ? nothing : actions}
        <slot name="heading-suffix"></slot>
      </div>
    `;
  }

  /** The instructions, skipped entirely when there are none. */
  protected override _helpTextTemplate() {
    if (!this.__hasHelpText) {
      return html``;
    }

    return this.instructionsSrOnly
      ? html`<div class="cp-visually-hidden">${super._helpTextTemplate()}</div>`
      : super._helpTextTemplate();
  }

  /**
   * The input container, mirroring the server-side
   * `.input.{orientation}.errors.disabled` classes around the `input-group`
   * structure. A slotted control brings its own prefix and suffix, so the
   * field only adds what follows the control.
   */
  protected override _inputGroupTemplate() {
    const classes = {
      'input-group': true,
      input: true,
      [this._resolvedOrientation]: true,
      errors: this.hasErrors,
      disabled: this.disabled,
    };
    return html`
      <div class=${classMap(classes)}>
        <div class="input-group__container">
          ${this._inputGroupInputTemplate()}
        </div>
        ${this._inputGroupAfterTemplate()}
      </div>
    `;
  }

  protected _statusBadgeTemplate() {
    if (!this.status) {
      return nothing;
    }
    return html`
      <div
        class="form-field__status-indicator"
        title=${ifDefined(this.statusLabel)}
        aria-hidden="true"
      >
        <craft-visually-hidden>${this.statusLabel}</craft-visually-hidden>
      </div>
    `;
  }

  /**
   * Whether there's a label to show. A light-DOM label node is always
   * generated (empty when there's no `label`), so the node's presence says
   * nothing — its text does. `label` reads that text back when a consumer
   * slots their own label instead of setting the attribute.
   */
  private get __hasLabel(): boolean {
    return this.label.trim() !== '';
  }

  /** Whether there are instructions to show. See `__hasLabel`. */
  private get __hasHelpText(): boolean {
    return this.helpText.trim() !== '';
  }

  private __lightChild(slotName: string): HTMLElement | undefined {
    return (Array.from(this.children) as HTMLElement[]).find(
      (el) => el.slot === slotName
    );
  }

  private __onLightDomChanged(): void {
    this.__enhanceSwappedInput();
    this.__wireDescribedBy();
    this.__syncFieldsetSemantics();
    this.__syncHasErrors();
    this.__syncLabelDecorations();
    this.__syncHasMaxlength();
    this.__syncControlWidth();
    // Conditional templates (label, instructions,
    // heading spacer, action group) depend on light DOM children.
    this.requestUpdate();
  }

  private __wireDescribedBy(): void {
    // Controls after the main one, such as a custom value's input, take their
    // own label, but the field's instructions and errors describe them too.
    const afterControls = (Array.from(this.children) as HTMLElement[]).filter(
      (el): el is HTMLElement & FormControlTarget =>
        el.slot === 'after' && 'addToAriaDescribedBy' in el
    );

    for (const slotName of ['help-text', 'feedback']) {
      const node = this.__lightChild(slotName);
      if (!node) {
        continue;
      }

      // Empty help text describes nothing, and a control given an empty
      // description reads to axe as having no visible label.
      if (
        slotName === 'help-text' &&
        node.textContent!.trim() === '' &&
        node.childElementCount === 0
      ) {
        this.removeFromAriaDescribedBy(node);
        for (const control of afterControls) {
          control.removeFromAriaDescribedBy(node);
        }
        continue;
      }

      // Already-registered nodes are ignored by addToAriaDescribedBy.
      this.addToAriaDescribedBy(node, {idPrefix: slotName});
      for (const control of afterControls) {
        control.addToAriaDescribedBy(node, {
          idPrefix: `field-${slotName}`,
        });
      }
    }
  }

  /**
   * FormControl wires up the slotted control once, when the field
   * connects. A control swapped in afterward, as when a server-driven UI
   * refresh replaces a hidden input with a textarea, gets the same treatment
   * here: the `form-control` class that sizes it, an id for the label, and the
   * label and descriptions it would otherwise go without.
   */
  private __enhanceSwappedInput(): void {
    const input = this._control;
    if (!input || input === this.__enhancedInput) {
      return;
    }

    this.__enhancedInput = input;
    input.classList.add('form-control');
    input.id ||= this._inputId;

    if (this.__formControlTarget()) {
      if (this._labelNode) {
        this.addToAriaLabelledBy(this._labelNode);
      }
      return;
    }

    this._reflectAriaReferences();
  }

  private __formControlTarget(): FormControlTarget | undefined {
    const input = this._control;

    return input &&
      'addToAriaLabelledBy' in input &&
      'addToAriaDescribedBy' in input
      ? (input as FormControlTarget)
      : undefined;
  }

  private __hasNativeLabelTarget(): boolean {
    return Boolean(
      this._control?.matches(
        'button, input, meter, output, progress, select, textarea'
      )
    );
  }

  private __addGroupAriaReference(
    attribute: 'aria-labelledby' | 'aria-describedby',
    element: HTMLElement,
    idPrefix: string
  ): void {
    element.id ||= `${idPrefix}-${this._inputId}`;
    const ids = new Set(
      (this.getAttribute(attribute) ?? '').split(/\s+/).filter(Boolean)
    );
    ids.add(element.id);
    this.setAttribute(attribute, [...ids].join(' '));
  }

  private __removeGroupAriaReference(
    attribute: 'aria-labelledby' | 'aria-describedby',
    element: HTMLElement
  ): void {
    const ids = (this.getAttribute(attribute) ?? '')
      .split(/\s+/)
      .filter((id) => id && id !== element.id);

    if (ids.length) {
      this.setAttribute(attribute, ids.join(' '));
    } else {
      this.removeAttribute(attribute);
    }
  }

  private __syncHasErrors(): void {
    const feedback = this.__lightChild('feedback');
    if (!feedback) {
      // No feedback node: leave manual control of `has-errors` alone.
      return;
    }
    this.hasErrors = Boolean(
      feedback.childElementCount || feedback.textContent?.trim()
    );
  }

  private __syncFieldsetSemantics(): void {
    const labelNode = this._labelNode;
    const control = this.__formControlTarget();
    if (this.fieldset || (!control && !this.__hasNativeLabelTarget())) {
      this.setAttribute('role', 'group');
      if (labelNode) {
        if (!labelNode.id) {
          labelNode.id = `label-${this._inputId}`;
        }
        this.setAttribute('aria-labelledby', labelNode.id);
        labelNode.removeAttribute('for');
      }
    } else {
      if (this.getAttribute('role') === 'group') {
        this.removeAttribute('role');
      }
      this.removeAttribute('aria-labelledby');
      if (labelNode && control) {
        labelNode.removeAttribute('for');
      } else if (labelNode && this._control) {
        labelNode.setAttribute('for', this._control.id || this._inputId);
      }
    }
  }

  /**
   * Renders the required indicator and translation icon inside the label
   * node, matching `FormFields::fieldHtml()`'s label internals. These live in
   * the light DOM (like the server-rendered markup), so they pick up the CP's
   * global `.visually-hidden`, `.required` and `.t9n-indicator` styles.
   */
  /** Whether the label gets a required indicator or translation icon. */
  private get __hasLabelDecorations(): boolean {
    return Boolean(this.label) && (this.required || this.translatable);
  }

  private __syncLabelDecorations(): void {
    const labelNode = this._labelNode;
    if (!labelNode) {
      return;
    }

    for (const el of labelNode.querySelectorAll(
      '[data-craft-field-decoration]'
    )) {
      el.remove();
    }

    if (!this.label || !this.__hasLabelDecorations) {
      return;
    }

    // One flex item, so only the gap after the label's text widens to make
    // up for the space beside each icon's glyph.
    const decorations = document.createElement('span');
    decorations.setAttribute('data-craft-field-decoration', '');
    Object.assign(decorations.style, {
      display: 'inline-flex',
      alignItems: 'center',
      gap: 'var(--_heading-gap)',
      marginInlineStart: 'var(--_label-text-bearing)',
    });
    labelNode.append(decorations);

    if (this.required) {
      const srLabel = document.createElement('craft-visually-hidden');
      srLabel.textContent = t('Required');
      srLabel.setAttribute('data-craft-field-decoration', '');

      // The asterisk is purely decorative — the visually hidden "Required"
      // above it is what assistive tech announces. craft-icon hides itself
      // when it has no `label`, but it only does so once it upgrades, so set
      // the attribute here too: the decoration is rendered into the light DOM
      // and may be read before then.
      const indicator = document.createElement('craft-icon');
      indicator.setAttribute('name', 'asterisk');
      indicator.setAttribute('data-craft-field-decoration', '');
      indicator.setAttribute('data-color', 'danger');
      indicator.setAttribute('aria-hidden', 'true');

      decorations.append(srLabel, indicator);
    }

    if (this.translatable) {
      const infoIcon = document.createElement('craft-info-icon');
      infoIcon.icon = 'language';
      infoIcon.label = this.translationDescription;
      infoIcon.textContent = this.translationDescription;
      infoIcon.className = 't9n-indicator prevent-autofocus';
      infoIcon.setAttribute('data-craft-field-decoration', '');
      // Keeps the label it sits in from moving focus to the control.
      infoIcon.addEventListener('click', (event) => event.preventDefault());

      decorations.append(infoIcon);
    }
  }
}

if (!customElements.get('craft-field')) {
  customElements.define('craft-field', CraftField);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-field': CraftField;
  }
}
