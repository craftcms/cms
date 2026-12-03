<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {computed} from 'vue';
  import {usePage} from '@inertiajs/vue3';
  import AuthBase from '@/common/layouts/AuthBase.vue';
  import '@/modules/auth/components/verify-email/verify-email-form.js';

  defineProps<{
    uid: string;
    code: string;
    loginName: string;
    useEmailAsUsername: boolean;
    action: string;
  }>();

  const page = usePage<{
    errors?: Record<string, string>;
  }>();

  const errorField = computed(() =>
    ['code', 'loginName', 'uid'].find((field) => page.props.errors?.[field])
  );
  const initialError = computed(() =>
    errorField.value ? page.props.errors?.[errorField.value] : undefined
  );
</script>

<template>
  <AuthBase :title="t('Verify your email address')">
    <craft-verify-email-form
      :action="action"
      :uid="uid"
      :code="code"
      :login-name="loginName"
      :use-email-as-username="useEmailAsUsername ? '' : null"
      :initial-error="initialError"
      :error-field="errorField"
    ></craft-verify-email-form>
  </AuthBase>
</template>
