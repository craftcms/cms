<script setup lang="ts">
  /**
   * Sends its own request rather than the screen's, with the values of the
   * controls inside it, and shows the errors it gets back on them. Renders no
   * `<form>`, since the screen may already be one, and forms can't nest.
   */
  import {mergeDataIntoQueryString} from '@inertiajs/core';
  import {router} from '@inertiajs/vue3';
  import {http, isHttpError} from '@craftcms/ui/utilities/api/http';
  import {computed, provide, ref} from 'vue';
  import {firstMessages} from '@/common/slideouts/errors';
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

  function showRequestErrors(errors: Record<string, string>): void {
    requestErrors.value = Object.entries(errors).map(([key, message]) => ({
      path: key.split('.'),
      messages: [message],
    }));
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
      await reloadSlideout();
    } catch (error) {
      if (!isHttpError<{errors?: Record<string, string | string[]>}>(error)) {
        throw error;
      }

      const body = error.response?.data;

      if (body?.errors) {
        showRequestErrors(firstMessages(body.errors));
      } else if (!showMessagesFromResponse(body)) {
        showError();
      }
    } finally {
      processing.value = false;
    }
  }

  function submit(): void {
    const {action, method, params, confirm} = props.node.props;

    if (processing.value || (confirm && !window.confirm(confirm))) {
      return;
    }

    const data = {...controlValues(), ...params};

    if (slideout) {
      void submitInSlideout(data);

      return;
    }

    router.visit(action, {
      method,
      data: data as Record<string, never>,
      preserveScroll: true,
      // A failed request leaves the screen as it was, to show its errors.
      preserveState: 'errors',
      onStart: () => {
        processing.value = true;
        requestErrors.value = [];
      },
      onError: showRequestErrors,
      onFinish: () => {
        processing.value = false;
      },
    });
  }

  provide(UiFormKey, {processing, submit});
</script>

<template>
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
</template>
