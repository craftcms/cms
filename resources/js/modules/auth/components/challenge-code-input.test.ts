import {afterEach, describe, expect, it} from 'vite-plus/test';
import '@craftcms/ui/components/input/input';
import './totp/totp-form';
import './recovery-codes/recovery-code-form';
import type {CraftAuthChallengeForm} from './auth-challenge-form';

/** The native input the person types the code into. */
async function renderCodeInput(tag: string): Promise<HTMLInputElement> {
  document.body.insertAdjacentHTML(
    'beforeend',
    `<${tag} return-url="/"></${tag}>`
  );
  const form = document.querySelector<CraftAuthChallengeForm>(tag)!;
  await form.updateComplete;
  const field = form.shadowRoot!.querySelector<
    HTMLElement & {updateComplete: Promise<unknown>}
  >('craft-input')!;
  await field.updateComplete;
  const input = field.querySelector('input');
  if (!input) {
    throw new Error(`${tag} rendered no code input`);
  }
  return input;
}

afterEach(() => {
  document.body.innerHTML = '';
});

describe.each(['craft-totp-form', 'craft-recovery-code-form'])('%s', (tag) => {
  it('marks its code input required', async () => {
    const input = await renderCodeInput(tag);

    expect(input.getAttribute('aria-required')).toBe('true');
  });
});

it('asks for the number keyboard on the authentication code input', async () => {
  const input = await renderCodeInput('craft-totp-form');

  expect(input.getAttribute('inputmode')).toBe('numeric');
});
