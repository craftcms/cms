<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import type {TextExpanderTriggers} from '@craftcms/ui/components/text-expander/text-expander';
  import CraftInput from '@craftcms/ui/vue/CraftInput.vue';
  import Select from '@/common/form/Select.vue';
  import CraftCombobox from '@/common/form/CraftCombobox.vue';
  import {usePage} from '@inertiajs/vue3';
  import type {BaseOption, SelectItem} from '@/common/types';

  withDefaults(
    defineProps<{
      localeOptions: Array<BaseOption & {id: string}>;
      timezoneOptions?: Array<SelectItem>;
      errors?: Record<string, string>;
    }>(),
    {errors: () => ({}), localeOptions: () => [], timezoneOptions: () => []}
  );

  const name = defineModel<string>('name');
  const baseUrl = defineModel<string>('baseUrl');
  const language = defineModel<string>('language', {required: true});
  const timezone = defineModel<string>('timezone');

  const page = usePage<{
    baseUrlTextExpanderTriggers: TextExpanderTriggers;
    languageOptions: Array<SelectItem>;
  }>();
</script>

<template>
  <craft-field :label="t('System Name')" required>
    <CraftInput
      slot="input"
      name="name"
      id="site-name"
      v-model="name"
      maxlength="255"
      :error="errors?.name"
      required
    />
  </craft-field>

  <CraftInput
    v-model="baseUrl"
    :label="t('Base URL')"
    :help-text="t('The base URL for the site.')"
    id="base-url"
    name="baseUrl"
    :error="errors?.baseUrl"
    :text-expander-triggers="page.props.baseUrlTextExpanderTriggers"
  />

  <craft-field :label="t('Language')" required>
    <Select
      slot="input"
      v-model="language"
      :options="localeOptions"
      id="site-language"
      name="language"
      :error="errors?.language"
      required
    >
      <template #option-label="{option}">
        {{ option.value }} ({{ option.label }})
      </template>
    </Select>
  </craft-field>

  <CraftCombobox
    v-model="timezone"
    :label="t('Time Zone')"
    id="site-timezone"
    name="timezone"
    :options="timezoneOptions"
    :error="errors?.timezone"
    require-option-match
    show-all-on-empty
  />
</template>

<style scoped lang="scss"></style>
