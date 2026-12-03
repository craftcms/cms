import {html, LitElement, nothing} from 'lit';
import {property, state} from 'lit/decorators.js';
import {t} from '@craftcms/ui';
import componentStyles from '../login/login-form.styles.js';
import {
  codeInput,
  focusField,
  inlineErrorField,
  loginNameInput,
} from '../code-fields.js';

/**
 * @summary Full-page verify-email form. Without a `uid`, it asks for the code and username or email from the
 * verification email.
 * @since 6.0
 */
export default class CraftVerifyEmailForm extends LitElement {
  static override styles = [componentStyles];

  @property() action = '';
  @property() uid = '';
  @property() code = '';

  /** Prefilled username or email, for typing in an emailed code */
  @property({attribute: 'login-name'}) loginName = '';

  /** Whether the site uses email-only login */
  @property({type: Boolean, attribute: 'use-email-as-username'})
  useEmailAsUsername = false;
  @property({attribute: 'initial-error'}) initialError = '';

  /** The field `initial-error` is about, such as `code`. It's marked invalid and focused. */
  @property({attribute: 'error-field'}) errorField = '';

  @state() private _busy = false;

  override async firstUpdated() {
    if (!this.#hasFieldError()) {
      return;
    }

    await focusField(this.renderRoot, this.errorField);
  }

  /** The field `initial-error` is shown on, if it’s about one this form shows. */
  #inlineErrorField() {
    return inlineErrorField(
      this.initialError,
      this.errorField,
      this.uid ? [] : ['loginName', 'code']
    );
  }

  #hasFieldError() {
    return this.#inlineErrorField() !== null;
  }

  #errorFor(field: string) {
    return this.#inlineErrorField() === field ? this.initialError : null;
  }

  #onSubmit() {
    this._busy = true;
  }

  override render() {
    return html`
      <craft-pane>
        <form
          class="auth-form"
          method="post"
          action="${this.action}"
          accept-charset="UTF-8"
          @submit="${this.#onSubmit}"
        >
          <h2 class="auth-form__heading">${t('Verify your email address')}</h2>

          ${this.uid
            ? html`
                <input type="hidden" name="uid" value="${this.uid}" />
                <input type="hidden" name="code" value="${this.code}" />
              `
            : html`
                <craft-field-group>
                  ${loginNameInput({
                    useEmailAsUsername: this.useEmailAsUsername,
                    value: this.loginName,
                    error: this.#errorFor('loginName'),
                  })}
                  ${codeInput({error: this.#errorFor('code')})}
                </craft-field-group>
              `}

          <div class="auth-form__actions">
            <craft-button
              type="submit"
              variant="primary"
              ?loading="${this._busy}"
              style="width: 100%"
            >
              ${t('Verify')}
            </craft-button>
          </div>
        </form>

        ${this.initialError && !this.#hasFieldError()
          ? html`<craft-callout class="auth-form__error" variant="danger"
              >${this.initialError}</craft-callout
            >`
          : nothing}
      </craft-pane>
    `;
  }
}

if (!customElements.get('craft-verify-email-form')) {
  customElements.define('craft-verify-email-form', CraftVerifyEmailForm);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-verify-email-form': CraftVerifyEmailForm;
  }
}
