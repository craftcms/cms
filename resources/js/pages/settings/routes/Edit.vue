<script setup lang="ts">
  import {DeletionBlockersModal} from '@/modules/deletion-blockers-modal/deletion-blockers-modal';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import CraftInput from '@craftcms/ui/vue/CraftInput.vue';
  import type {TextExpanderTriggers} from '@craftcms/ui/components/text-expander/text-expander';
  import Select from '@/common/form/Select.vue';
  import {useSettingsSave} from '@/modules/settings/composables/useSettingsSave';
  import type {RouteData, RouteFormData, RouteUriPart} from './types';
  import {destroy, store, update} from '@actions/Settings/RoutesController';
  import {router, useForm} from '@inertiajs/vue3';
  import {t} from '@craftcms/ui';
  import {computed} from 'vue';
  import type {BaseOption, SelectItem} from '@/common/types';
  import CraftCombobox from '@/common/form/CraftCombobox.vue';
  import CpContainer from '@/common/components/CpContainer.vue';

  const props = defineProps<{
    title: string;
    route: RouteData;
    tokens: Array<BaseOption>;
    sites: Array<BaseOption>;
    isMultiSite: boolean;
    readOnly?: boolean;
    errors: Record<string, string> | null;
    destinationOptions: Array<SelectItem>;
  }>();

  const tokenPatterns = new Map<string, string>([
    ...props.tokens.map(({label, value}): [string, string] => [label, value]),
    ...props.route.uriParts.filter(
      (part): part is [string, string] => typeof part !== 'string'
    ),
  ]);

  const uriTriggers: TextExpanderTriggers = [
    {
      trigger: '{',
      boundary: 'anywhere',
      label: t('Tokens'),
      options: props.tokens.map(({label}) => ({label, value: `{${label}}`})),
    },
  ];

  const form = useForm<RouteFormData>({
    uri: props.route.uriParts
      .map((part) => (Array.isArray(part) ? `{${part[0]}}` : part))
      .join(''),
    destination: props.route.route ?? props.route.template,
    siteUid: props.route.siteUid ?? '',
  });

  const additionalActions = computed(() => {
    if (!props.route.uid || props.readOnly) {
      return [];
    }

    return [
      {
        variant: 'danger' as const,
        label: t('Delete'),
        onClick: deleteRoute,
      },
    ];
  });

  const routeAction = () =>
    props.route.uid ? update({uid: props.route.uid}) : store();

  const {save: saveRoute} = useSettingsSave(form, routeAction, {
    transform: ({uri, ...data}) => ({
      ...data,
      uriParts: uriParts(uri),
      siteUid: data.siteUid || null,
    }),
  });

  /**
   * Splits a URI like `blog/{slug}` into text and `[name, pattern]` token
   * parts. Braces around anything other than a known token stay as text.
   */
  function uriParts(uri: string): Array<RouteUriPart> {
    const parts: Array<RouteUriPart> = [];

    for (const segment of uri.replace(/^\/+/, '').split(/(\{[^{}]+\})/)) {
      const name = segment.slice(1, -1);
      const pattern =
        segment.startsWith('{') && segment.endsWith('}')
          ? tokenPatterns.get(name)
          : undefined;
      const last = parts.at(-1);

      if (pattern !== undefined) {
        parts.push([name, pattern]);
      } else if (typeof last === 'string') {
        parts[parts.length - 1] = last + segment;
      } else if (segment !== '') {
        parts.push(segment);
      }
    }

    return parts;
  }

  async function deleteRoute() {
    if (!props.route.uid) {
      return;
    }

    const result = await DeletionBlockersModal.confirm(
      'route',
      props.route.uid
    );
    if (
      !result ||
      (result === true &&
        !(await confirmInDialog({
          label: t('Delete route'),
          message: t('Are you sure you want to delete this route?'),
          confirmLabel: t('Delete'),
        })))
    ) {
      return;
    }

    router.delete(destroy({uid: props.route.uid}), {
      preserveScroll: true,
    });
  }

  useAppLayout(() => ({
    title: props.title,
    form,
    formAdditionalActions: additionalActions.value,
    onSave: saveRoute,
  }));
</script>

<template>
  <CpContainer>
    <div class="route-form">
      <Select
        :label="t('Site')"
        v-if="isMultiSite"
        class="route-site-select"
        id="route-site"
        name="siteUid"
        v-model="form.siteUid"
        :options="sites"
        :disabled="form.processing || readOnly"
        :aria-label="t('Site')"
      />

      <CraftInput
        v-model="form.uri"
        :label="t('If the URI looks like this')"
        name="uri"
        dir="ltr"
        monospace
        :disabled="form.processing || readOnly"
        :error="(form.errors as Record<string, string>).uriParts"
        :text-expander-triggers="uriTriggers"
      >
        <span
          slot="help-text"
          v-html="
            t('Type {trigger} to insert a token.', {trigger: '<kbd>{</kbd>'})
          "
        ></span>
      </CraftInput>

      <CraftCombobox
        :label="t('Route the request to')"
        id="route-destination"
        name="destination"
        v-model="form.destination"
        dir="ltr"
        monospace
        :disabled="form.processing || readOnly"
        :error="form.errors.destination"
        required
        :options="destinationOptions"
      />
    </div>
  </CpContainer>
</template>

<style scoped lang="css">
  .route-form {
    display: grid;
    gap: 22px;
    width: 100%;
  }

  .route-site-select {
    flex: 0 0 134px;
  }

  .route-site-select :deep(select) {
    min-height: var(--c-size-control-md);
    width: 100%;
  }

  @media (width < var(--breakpoint-md)) {
    .route-site-select {
      flex-basis: auto;
    }
  }
</style>
