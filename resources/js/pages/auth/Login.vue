<script setup lang="ts">
  import {computed, onMounted, ref, watch} from 'vue';
  import {usePage} from '@inertiajs/vue3';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import useCraftData from '@/common/composables/useCraftData';
  import AuthBase from '@/common/layouts/AuthBase.vue';
  import '@/modules/auth/components/login/login-form.js';
  import {useMessageOutlet} from '@/modules/messages/useMessages';
  import type {CpMessage} from '@/modules/messages';
  import type {TwoFactorData} from '@/modules/auth/components/login/login-challenge';

  const props = defineProps<{
    errors?: Record<string, string[]>;
    authFormData?: Omit<TwoFactorData, 'headHtml' | 'bodyHtml'>;
    oauthLoginButtons?: string[];
    loginMethods?: string[];
    action: string;
    showResetPasswordForm?: boolean;
  }>();

  // The page already includes the auth form's head and body HTML.
  const challenge = computed<TwoFactorData | null>(() =>
    props.authFormData
      ? {...props.authFormData, headHtml: '', bodyHtml: ''}
      : null
  );

  const passwordAllowed = computed(
    () => props.loginMethods?.includes('password') ?? true
  );

  const oauthLoginButtonsHtml = computed(
    () => props.oauthLoginButtons?.join('') ?? ''
  );

  const page = usePage<{
    username?: string;
    messages?: CpMessage[];
  }>();
  const {general} = useCraftData();

  // Sign-in errors the server targets at the form render beside its fields
  // rather than in the default message display.
  const loginError = ref(
    page.props.messages?.find(
      (message) => message.target === 'login' && message.type === 'error'
    )?.message ?? ''
  );

  useMessageOutlet('login', (message) => {
    loginError.value = message.message;
  });

  // Without a password form, a failed sign-in comes back from the provider
  // as a page load, and nothing else would announce its error.
  const {announce} = useAnnouncer();
  const announceLoginError = () => {
    if (!passwordAllowed.value && loginError.value) {
      announce(loginError.value);
    }
  };
  onMounted(announceLoginError);
  watch(loginError, announceLoginError);
</script>

<template>
  <AuthBase>
    <craft-login-form
      :action="action"
      :challenge.prop="challenge"
      .showPasswordForm="passwordAllowed"
      .showPasskeyBtn="loginMethods?.includes('passkey') ?? true"
      show-reset-password
      :showResetPasswordForm.prop="showResetPasswordForm ?? false"
      show-remember-me
      :username="page.props.username"
      :initial-error="loginError"
      :use-email-as-username="general.useEmailAsUsername ? '' : null"
    >
      <div
        class="grid gap-1"
        :class="{'pt-1': passwordAllowed || loginMethods?.includes('passkey')}"
        v-if="oauthLoginButtonsHtml"
        slot="alternative-methods"
        v-html="oauthLoginButtonsHtml"
      ></div>
    </craft-login-form>
  </AuthBase>
</template>
