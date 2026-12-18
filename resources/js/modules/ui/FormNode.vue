<script setup lang="ts">
  /**
   * Sends its own request rather than the screen's, with the values of the
   * controls inside it, and shows the errors it gets back on them. Renders no
   * `<form>`, since the screen may already be one, and forms can't nest.
   */
  import {t} from '@craftcms/ui';
  import {mergeDataIntoQueryString} from '@inertiajs/core';
  import {router} from '@inertiajs/vue3';
  import {http, isHttpError} from '@craftcms/ui/utilities/api/http';
  import {
    confirmInDialog,
    confirmationTitleFrom,
  } from '@craftcms/ui/utilities/confirm-dialog';
  import {computed, nextTick, provide, ref, useTemplateRef} from 'vue';
  import {firstMessages} from '@/common/slideouts/errors';
  import {firstFocusableWithin} from '@/common/utils/dom';
  import {useSlideout} from '@/common/slideouts/useSlideout';
  import {showError, showMessagesFromResponse} from '@/modules/messages';
  import {setValue, valueAt, visitControls} from './runtime';
  import UiLayoutList from './UiLayoutList.vue';
  import {UiFormKey} from './form';
  import type {UiLayout} from './layout';
  import type {
    UiChange,
    UiNodePayload,
    UiPayload,
    UiProperties,
    UiValues,
  } from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      action: string;
      method: 'get' | 'post' | 'put' | 'patch' | 'delete';
      params?: UiProperties;
      confirm?: string;
      navigates?: boolean;
      layout?: UiLayout;
    }>;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();

  const slideout = useSlideout();
  const root = useTemplateRef<HTMLElement>('root');
  const processing = ref(false);
  const requestErrors = ref<UiPayload['errors']>([]);
  const shownErrors = computed(() => [...props.errors, ...requestErrors.value]);

  /** The values of the controls inside the form, at their paths. */
  function controlValues(): UiValues {
    const data: UiValues = {};

    visitControls(props.node.children ?? [], (control) => {
      setValue(data, control.path, valueAt(props.values, control.path));
    });

    return data;
  }

  async function showRequestErrors(
    errors: Record<string, string>
  ): Promise<void> {
    requestErrors.value = Object.entries(errors).map(([key, message]) => ({
      path: key.split('.'),
      messages: [message],
    }));

    await nextTick();
    const invalid = root.value?.querySelector<HTMLElement>(
      '[aria-invalid="true"]'
    );
    if (invalid) {
      firstFocusableWithin(invalid)?.focus();
    }
  }

  /** Hands the slideout's screen its new props, or loads it afresh if that fails, to show why. */
  async function reloadSlideout(href?: string): Promise<void> {
    await slideout!
      .reload({href, preserveState: true})
      .catch(() => slideout!.reload({href}));
  }

  /**
   * A visit would replace the page behind the slideout, so the request goes
   * out directly, and the slideout reloads itself as the page would.
   */
  async function submitInSlideout(data: UiValues): Promise<void> {
    const {action, method} = props.node.props;

    processing.value = true;
    requestErrors.value = [];

    try {
      if (method === 'get') {
        const [href] = mergeDataIntoQueryString('get', action, data);
        await reloadSlideout(String(href));

        return;
      }

      const response = await http.request({
        url: action,
        method,
        data,
        headers: {'X-Craft-Container-Id': slideout!.instance.containerId},
      });

      showMessagesFromResponse(response.data);

      // The request can't receive a file, so the browser fetches it, staying on the page.
      const {downloadUrl} = (response.data ?? {}) as {downloadUrl?: unknown};
      if (typeof downloadUrl === 'string') {
        window.location.assign(downloadUrl);
      }

      await reloadSlideout();
    } catch (error) {
      if (!isHttpError<{errors?: Record<string, string | string[]>}>(error)) {
        throw error;
      }

      const body = error.response?.data;

      if (body?.errors) {
        void showRequestErrors(firstMessages(body.errors));
      } else if (!showMessagesFromResponse(body)) {
        showError();
      }
    } finally {
      processing.value = false;
    }
  }

  async function submit(): Promise<void> {
    const {action, method, params, confirm, navigates} = props.node.props;

    if (processing.value) {
      return;
    }

    if (confirm) {
      // Named after the control that submitted the form, if any.
      const label =
        confirmationTitleFrom(document.activeElement) || t('Confirm action');

      if (
        !(await confirmInDialog({
          label,
          message: confirm,
          confirmLabel: t('Continue'),
          variant: 'primary',
        }))
      ) {
        return;
      }
    }

    const data = {...controlValues(), ...params};

    if (slideout && !navigates) {
      void submitInSlideout(data);

      return;
    }

    // The response is another screen, which takes over the page.
    slideout?.close({force: true});

    router.visit(action, {
      method,
      data: data as Record<string, never>,
      preserveScroll: true,
      // The screen stays mounted when the response is for it, failed or not, so
      // the other forms on it keep their unsaved values.
      preserveState: (page) =>
        new URL(page.url, location.href).pathname === location.pathname,
      onStart: () => {
        processing.value = true;
        requestErrors.value = [];
      },
      onError: (errors) => void showRequestErrors(errors),
      onFinish: () => {
        processing.value = false;
      },
    });
  }

  /** The inputs a native form submits from when Enter is pressed in them. */
  const IMPLICIT_SUBMIT_TYPES = new Set([
    'text',
    'search',
    'url',
    'tel',
    'email',
    'password',
    'number',
    'date',
    'datetime-local',
    'month',
    'time',
    'week',
  ]);

  /**
   * Enter in a single-line field submits this form, as it would a native one,
   * rather than the screen's form around it. Keys a control already handled,
   * such as a combobox picking an option, and a nested form's, are left alone.
   */
  function onKeydown(event: KeyboardEvent): void {
    if (
      event.key !== 'Enter' ||
      event.defaultPrevented ||
      event.isComposing ||
      event.shiftKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.altKey
    ) {
      return;
    }

    const target = event.composedPath()[0];

    if (
      !(target instanceof HTMLInputElement) ||
      !IMPLICIT_SUBMIT_TYPES.has(target.type) ||
      target.getAttribute('role') === 'combobox'
    ) {
      return;
    }

    event.preventDefault();
    void submit();
  }

  provide(UiFormKey, {processing, submit});
</script>

<template>
  <!-- Scopes the errors to their controls, and Enter to this form; it takes no part in layout. -->
  <div ref="root" class="contents" @keydown="onKeydown">
    <UiLayoutList
      :layout="node.props.layout ?? {direction: 'vertical'}"
      :data-ui-node="node.uid"
      :nodes="node.children ?? []"
      :values="values"
      :errors="shownErrors"
      :touched-paths="touchedPaths"
      :scope="scope"
      :refreshable="refreshable"
      @change="emit('change', $event)"
    />
  </div>
</template>
