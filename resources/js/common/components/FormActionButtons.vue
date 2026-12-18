<script setup lang="ts">
  /**
   * The buttons beside a form's save button. Each shows its own spinner while
   * the submission it started is in flight.
   */
  import {ButtonVariant} from '@craftcms/ui';
  import type {InertiaForm} from '@inertiajs/vue3';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import {useFormSubmitter} from '@/common/composables/useFormSubmitter';
  import type {ActionItemButton} from '@/common/types';

  const props = defineProps<{
    form: InertiaForm<any>;
    buttons: Array<ActionItemButton>;
  }>();

  const submitter = useFormSubmitter(() => props.form);

  function onClick(button: ActionItemButton, event: Event) {
    if (button.disabled) {
      return;
    }

    if (!button.action) {
      submitter.claim(button.label);
    }

    button.onClick?.(event);
  }
</script>

<template>
  <component
    :is="button.menu?.length ? 'craft-button-group' : 'div'"
    v-for="(button, index) in buttons"
    :key="button.label"
    :class="{contents: !button.menu?.length}"
  >
    <craft-button
      :id="
        button.disabled && button.disabledReason
          ? `disabled-form-action-${index}`
          : undefined
      "
      type="button"
      :variant="button.variant ?? ButtonVariant.Solid"
      .action="button.action"
      .feedback="button.feedback"
      .loading="submitter.isSubmitting(button.label)"
      .disabled="form.processing || button.disabled"
      :focusable-when-disabled="
        button.disabled && button.disabledReason ? true : undefined
      "
      @click="onClick(button, $event)"
    >
      <craft-icon
        v-if="button.icon"
        :name="button.icon"
        slot="prefix"
      ></craft-icon>
      {{ button.label }}
    </craft-button>
    <ActionMenu v-if="button.menu?.length" :actions="button.menu">
      <template #invoker="{label}">
        <craft-button
          slot="invoker"
          :variant="button.variant ?? ButtonVariant.Solid"
          type="button"
          icon
          .disabled="form.processing"
        >
          <craft-icon name="chevron-down" :label="label"></craft-icon>
        </craft-button>
      </template>
    </ActionMenu>
    <craft-tooltip
      v-if="button.disabled && button.disabledReason"
      :for="`disabled-form-action-${index}`"
    >
      {{ button.disabledReason }}
    </craft-tooltip>
  </component>
</template>
