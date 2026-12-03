import {html, LitElement, nothing} from 'lit';
import {property, query, state} from 'lit/decorators.js';
import {actionClient, t} from '@craftcms/ui';
import componentStyles from './login-form.styles.js';
import {useAnnouncer} from '@/common/composables/useAnnouncer';
import {codeInput, fieldFeedback, focusField} from '../code-fields.js';

type CodeField = 'code' | 'newPassword';

/**
 * @summary Password-reset form. It requests the reset email, then takes the code from it and a new password in
 * place.
 * @since 6.0
 *
 * @fires craft:login:reset-back - User clicked "Back to sign in". Detail: `{ username: string }`
 * @fires craft:login:password-set - User set a new password with the emailed code. Detail: `{ username: string }`
 */
export default class CraftLoginResetPassword extends LitElement {
  static override styles = [componentStyles];

  /** Whether email is used as the username */
  @property({type: Boolean, attribute: 'use-email-as-username'})
  useEmailAsUsername = false;

  /** Pre-filled value carried over from the login form */
  @property() username = '';

  /** The new password’s rules, for password managers */
  @property({attribute: 'password-rules'}) passwordRules = '';

  @state() private _busy = false;
  @state() private _error = '';

  /** The username or email the reset email was sent for. Once set, the form asks for the code from it. */
  @state() private _loginName = '';

  /** The field `_error` is about. It's marked invalid and focused. */
  @state() private _errorField: CodeField | '' = '';

  @query('.reset-username') private _input?: HTMLInputElement;

  override firstUpdated() {
    this.updateComplete.then(() => {
      this._input?.focus();
    });
  }

  #label() {
    return this.useEmailAsUsername ? t('Email') : t('Username or Email');
  }

  #setError(message: string, field: CodeField | '' = '') {
    const trimmedMessage = message.trim();
    this._error = trimmedMessage;
    this._errorField = field;

    // An error on a field is announced through the field’s description when it’s focused
    if (field) {
      void this.#focusField(field);
    } else {
      useAnnouncer().announce(trimmedMessage);
    }
  }

  async #focusField(id: CodeField) {
    await this.updateComplete;
    await focusField(this.renderRoot, id);
  }

  #field(name: CodeField): (HTMLElement & {value: string}) | null {
    return this.renderRoot.querySelector(`#${name}`);
  }

  async #onRequest(event: Event) {
    event.preventDefault();

    this._error = '';
    this._busy = true;

    try {
      const loginName = this._input!.value;
      await actionClient.post('users/send-password-reset-email', {loginName});
      this._loginName = loginName;
      useAnnouncer().announce(this.#sentMessage());
      void this.#focusField('code');
    } catch (e: any) {
      this.#setError(
        e?.response?.data?.message ?? t('A server error occurred.')
      );
    } finally {
      this._busy = false;
    }
  }

  async #onSetPassword(event: Event) {
    event.preventDefault();

    this._error = '';
    this._errorField = '';
    this._busy = true;

    try {
      await actionClient.post('users/set-password', {
        loginName: this._loginName,
        code: this.#field('code')?.value ?? '',
        newPassword: this.#field('newPassword')?.value ?? '',
      });
      this.#dispatch('craft:login:password-set');
    } catch (e: any) {
      const data = e?.response?.data ?? {};
      const field = (['code', 'newPassword'] as const).find(
        (name) => data.errors?.[name]?.[0]
      );
      this.#setError(
        field
          ? data.errors[field][0]
          : (data.message ?? t('A server error occurred.')),
        field ?? ''
      );
    } finally {
      this._busy = false;
    }
  }

  #sentMessage() {
    return t(
      'Check your email for a code, and enter it here. You can also follow the link in the email.'
    );
  }

  #dispatch(type: 'craft:login:reset-back' | 'craft:login:password-set') {
    this.dispatchEvent(
      new CustomEvent(type, {
        bubbles: true,
        composed: true,
        detail: {username: this._loginName || (this._input?.value ?? '')},
      })
    );
  }

  #errorFor(field: CodeField) {
    return this._errorField === field ? this._error : null;
  }

  #renderRequestForm() {
    return html`
      <form
        class="auth-form auth-form--reset"
        method="post"
        accept-charset="UTF-8"
        @submit="${this.#onRequest}"
      >
        <craft-field-group>
          <craft-input
            label="${this.#label()}"
            id="reset-username"
            type="${this.useEmailAsUsername ? 'email' : 'text'}"
            class="reset-username"
            name="username"
            .value="${this.username}"
            autocomplete="username"
            autocapitalize="off"
            required
          >
          </craft-input>
        </craft-field-group>

        <div class="auth-form__actions">
          <craft-button type="submit" variant="accent" ?loading="${this._busy}">
            ${t('Reset password')}
          </craft-button>
        </div>
      </form>
    `;
  }

  #renderCodeForm() {
    return html`
      <form
        class="auth-form auth-form--reset"
        method="post"
        accept-charset="UTF-8"
        @submit="${this.#onSetPassword}"
      >
        <p>${this.#sentMessage()}</p>

        <!-- Lets password managers save the new password under the right account -->
        <input
          type="hidden"
          name="username"
          autocomplete="username"
          .value="${this._loginName}"
        />

        <craft-field-group>
          ${codeInput({error: this.#errorFor('code')})}
          <craft-input-password
            label="${t('Choose a new password')}"
            id="newPassword"
            name="newPassword"
            autocomplete="new-password"
            passwordrules="${this.passwordRules}"
            required
            ?invalid="${!!this.#errorFor('newPassword')}"
          >
            ${fieldFeedback(this.#errorFor('newPassword'))}
          </craft-input-password>
        </craft-field-group>

        <div class="auth-form__actions">
          <craft-button type="submit" variant="accent" ?loading="${this._busy}">
            ${t('Set Password')}
          </craft-button>
        </div>
      </form>
    `;
  }

  override render() {
    return html`
      <craft-pane>
        ${this._loginName ? this.#renderCodeForm() : this.#renderRequestForm()}
        ${this._error && !this._errorField
          ? html`<craft-callout variant="danger" class="auth-form__error"
              >${this._error}</craft-callout
            >`
          : nothing}

        <hr />

        <craft-button
          type="button"
          variant="link"
          size="small"
          @click="${() => this.#dispatch('craft:login:reset-back')}"
        >
          <craft-icon slot="prefix" name="arrow-left"></craft-icon>
          ${t('Back to sign in')}
        </craft-button>
      </craft-pane>
    `;
  }
}

if (!customElements.get('craft-login-reset-password')) {
  customElements.define('craft-login-reset-password', CraftLoginResetPassword);
}

declare global {
  interface HTMLElementTagNameMap {
    'craft-login-reset-password': CraftLoginResetPassword;
  }
}
