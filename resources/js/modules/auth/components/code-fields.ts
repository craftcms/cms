import {html, nothing} from 'lit';
import {t} from '@craftcms/ui';

/**
 * Markup shared by the forms that take a code from a password reset, activation or email verification email:
 * the set-password and verify-email pages, and the login page’s reset-password view.
 */

/**
 * Returns the field a server-rendered error belongs to, when the form shows that field and can display the error
 * inline. Otherwise it returns `null`, and the form shows the error on its own.
 */
export function inlineErrorField(
  message: string,
  field: string,
  shownFields: string[]
): string | null {
  return message && shownFields.includes(field) ? field : null;
}

/** An error message for a field, placed in its `feedback` slot. Without a message, renders nothing. */
export function fieldFeedback(message: string | null | undefined) {
  return message
    ? html`<ul slot="feedback" class="error-list">
        <li>${message}</li>
      </ul>`
    : nothing;
}

/** The username or email field, named `loginName`. */
export function loginNameInput({
  useEmailAsUsername,
  value,
  error,
}: {
  useEmailAsUsername: boolean;
  value: string;
  error?: string | null;
}) {
  return html`
    <craft-input
      label="${useEmailAsUsername ? t('Email') : t('Username or Email')}"
      id="loginName"
      type="${useEmailAsUsername ? 'email' : 'text'}"
      name="loginName"
      .value="${value}"
      autocomplete="username"
      .autoCapitalize="${false}"
      required
      ?invalid="${!!error}"
    >
      ${fieldFeedback(error)}
    </craft-input>
  `;
}

/** The verification code field, named `code`. */
export function codeInput({error}: {error?: string | null} = {}) {
  return html`
    <craft-input
      label="${t('Verification code')}"
      id="code"
      name="code"
      autocomplete="one-time-code"
      .autoCorrect="${false}"
      monospace
      required
      ?invalid="${!!error}"
    >
      ${fieldFeedback(error)}
    </craft-input>
  `;
}

/** Focuses a field by ID once it has rendered, such as the one an error is about. */
export async function focusField(root: ParentNode, id: string) {
  const field = root.querySelector<
    HTMLElement & {updateComplete?: Promise<unknown>}
  >(`#${id}`);
  if (!field) return;
  await customElements.whenDefined(field.localName);
  await field.updateComplete;
  field.focus();
}
