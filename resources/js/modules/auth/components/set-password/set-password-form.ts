import {html, LitElement, nothing} from 'lit';
import {property, state} from 'lit/decorators.js';
import {t} from '@craftcms/ui';
import componentStyles from '../login/login-form.styles.js';
import {
  codeInput,
  fieldFeedback,
  focusField,
  inlineErrorField,
  loginNameInput,
} from '../code-fields.js';

/**
 * @summary Full-page set-password form. Without a `uid`, it asks for the code and username or email from the
 * password reset email.
 * @since 6.0
 */
export default class CraftSetPasswordForm extends LitElement {
  static override styles = [componentStyles];

  @property() action = '';
  @property() uid = '';
  @property() code = '';

  /** Prefilled username or email, for typing in an emailed code */
  @property({attribute: 'login-name'}) loginName = '';

  /** Whether the site uses email-only login */
  @property({type: Boolean, attribute: 'use-email-as-username'})
  useEmailAsUsername = false;
  @property({attribute: 'password-rules'}) passwordRules = '';
  @property({attribute: 'initial-error'}) initialError = '';

  /** The field `initial-error` is about, such as `code`. It's marked invalid and focused. */
  @property({attribute: 'error-field'}) errorField = '';
  @property({type: Boolean, attribute: 'new-user'}) newUser = false;

  @state() private _busy = false;

  #passwordLabel() {
    return this.newUser ? t('Choose a password') : t('Choose a new password');
  }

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
      this.uid ? ['newPassword'] : ['loginName', 'code', 'newPassword']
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
          ${this.uid
            ? html`
                <input type="hidden" name="uid" value="${this.uid}" />
                <input type="hidden" name="code" value="${this.code}" />
              `
            : nothing}

          <craft-field-group>
            ${this.uid
              ? nothing
              : html`
                  ${loginNameInput({
                    useEmailAsUsername: this.useEmailAsUsername,
                    value: this.loginName,
                    error: this.#errorFor('loginName'),
                  })}
                  ${codeInput({error: this.#errorFor('code')})}
                `}
            <craft-input-password
              label="${this.#passwordLabel()}"
              id="newPassword"
              name="newPassword"
              autocomplete="new-password"
              passwordrules="${this.passwordRules}"
              required
              ?autofocus="${!!this.uid}"
              ?invalid="${!!this.#errorFor('newPassword')}"
            >
              ${fieldFeedback(this.#errorFor('newPassword'))}
            </craft-input-password>
          </craft-field-group>

          <div class="auth-form__actions">
            <craft-button
              type="submit"
              variant="accent"
              ?loading="${this._busy}"
              style="width: 100%"
            >
              ${t('Set Password')}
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

if (!customElements.get('craft-set-password-form')) {
  customElements.define('craft-set-password-form', CraftSetPasswordForm);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-set-password-form': CraftSetPasswordForm;
  }
}
