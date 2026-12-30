<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {swallowHeldEnterKeyup} from '@craftcms/ui/utilities/enter-keyup';
  import {
    computed,
    inject,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useId,
    watch,
  } from 'vue';
  import EmphasizedText from '@/common/components/EmphasizedText.vue';
  import {highlightField} from '@/common/composables/useFieldHighlight';
  import {firstFocusableWithin} from '@/common/utils/dom';
  import {fieldId, scopedId, UiFieldIdScope} from '@/modules/ui/runtime';

  const props = withDefaults(
    defineProps<{
      errors: Record<string, string>;
      /**
       * What the screen was trying to do. Settings screens are the default
       * because they were the first caller; an element editor says its own.
       */
      title?: string;
      /**
       * The control paths an error key could belong to, in order. The first
       * one whose field is on the page gets the link. Screens that render a UI
       * payload pass the renderer's own resolution, since a validator key (a
       * field handle, say) can sit deeper in the form than it says.
       */
      errorPaths?: (key: string) => (string[] | null)[];
    }>(),
    {
      title: () => t('Could not save settings'),
      errorPaths: (key: string) => [key.split('.')],
    }
  );

  const root = ref<HTMLElement | null>(null);
  const titleId = `error-summary-${useId()}`;

  const fieldIdScope = inject(UiFieldIdScope, undefined);

  // Cross-site validation shares the legacy editor's HTML message. Only take
  // the text and a local destination, never the message's markup.
  const siteLink = computed(() => {
    const message = props.errors.global;
    if (!message?.startsWith('<a ')) {
      return null;
    }

    const template = document.createElement('template');
    template.innerHTML = message;
    const link = template.content.firstElementChild;
    const href = link?.getAttribute('href');
    if (!href || !link?.matches('a.cross-site-validate')) {
      return null;
    }

    const url = document.createElement('a');
    url.href = href;
    return url.origin === location.origin && url.protocol === location.protocol
      ? {href, text: link.textContent}
      : null;
  });

  /** The id of the first field on the page that an error's key resolves to. */
  function targetId(key: string): string | null {
    for (const path of props.errorPaths(key)) {
      const id = path && scopedId(fieldIdScope, fieldId(path));
      if (id && document.getElementById(id)) {
        return id;
      }
    }

    return null;
  }

  /** Each linked error's key, with the id of the field it links to. */
  const targets = ref(new Map<string, string>());

  /**
   * The keys before each `.` or `[` in an error key: `blocks[abc].title` has
   * `blocks` and `blocks[abc]`.
   */
  function ancestorKeys(key: string): string[] {
    return [...key.matchAll(/[.[]/g)].map((match) => key.slice(0, match.index));
  }

  /**
   * Only the top-level errors, as in Craft 5: an error whose field already has
   * one of its own, such as a table cell's under its table, is left to show
   * beside its control instead.
   */
  const shownErrors = computed(() =>
    Object.fromEntries(
      Object.entries(props.errors).filter(
        ([key]) =>
          !ancestorKeys(key).some((ancestor) => ancestor in props.errors)
      )
    )
  );

  function findLinkedKeys(): void {
    const found = new Map(
      Object.keys(shownErrors.value).flatMap((key) => {
        const id = targetId(key);
        return id ? [[key, id] as const] : [];
      })
    );

    // Unchanged, so a relink doesn't re-render the links and wake the
    // observer below again.
    if (
      found.size !== targets.value.size ||
      [...found].some(([key, id]) => targets.value.get(key) !== id)
    ) {
      targets.value = found;
    }

    watchForFields();
  }

  /**
   * Fields can reach the page after the summary does: a tab the server held
   * back is filled in by a later request, after a failed save too. Until each
   * error has its link, the summary looks again whenever the page changes.
   */
  let fieldObserver: MutationObserver | undefined;
  let relinkFrame: number | undefined;

  function watchForFields(): void {
    const waiting = Object.keys(shownErrors.value).some(
      (key) => !targets.value.has(key) && !(key === 'global' && siteLink.value)
    );

    if (!waiting) {
      stopWatchingForFields();
    } else if (!fieldObserver) {
      fieldObserver = new MutationObserver(() => {
        relinkFrame ??= requestAnimationFrame(() => {
          relinkFrame = undefined;
          findLinkedKeys();
        });
      });
      fieldObserver.observe(document.body, {childList: true, subtree: true});
    }
  }

  function stopWatchingForFields(): void {
    fieldObserver?.disconnect();
    fieldObserver = undefined;

    if (relinkFrame !== undefined) {
      cancelAnimationFrame(relinkFrame);
      relinkFrame = undefined;
    }
  }

  /**
   * Shows and highlights the field an error belongs to, switching to its tab
   * first if it's on a hidden one, and puts focus in it.
   */
  async function goToField(event: MouseEvent, key: string): Promise<void> {
    const id = targets.value.get(key);
    const field = id ? document.getElementById(id) : null;

    if (!field) {
      return;
    }

    event.preventDefault();
    // Enter follows a link on keydown. Its keyup would otherwise land on the
    // control focused below, and a `craft-button` clicks on Enter's keyup:
    // a relation field's "Add" button would open its picker.
    swallowHeldEnterKeyup();
    // Highlighted as a deep link to it is, so where the link went is plain
    // after a click too, which shows no focus ring on a control that isn't a
    // text input.
    await highlightField(field);

    // The control rather than the first thing in the field, which can be its
    // actions menu.
    const control = firstFocusableWithin(
      field.querySelector<HTMLElement>(':scope > [slot="input"]') ?? field
    );

    if (control) {
      control.focus({preventScroll: true});
    } else {
      field.setAttribute('tabindex', '-1');
      field.focus({preventScroll: true});
    }
  }

  // Mounted once per failed save (the editor clears its errors as it submits),
  // so the failure is announced and in view, wherever the user had scrolled to.
  onMounted(async () => {
    findLinkedKeys();
    await nextTick();
    root.value?.focus();
  });

  watch(
    () => props.errors,
    () => nextTick(findLinkedKeys),
    {deep: true}
  );

  onBeforeUnmount(stopWatchingForFields);
</script>

<template>
  <!-- The focus target, as the callout's host has no box of its own to focus. -->
  <div
    ref="root"
    role="group"
    tabindex="-1"
    :aria-labelledby="titleId"
    class="mb-3"
  >
    <craft-callout variant="danger" rounded="none" appearance="fill">
      <div :id="titleId" slot="title" class="font-bold">
        {{ title }}
      </div>
      <ul>
        <li v-for="(error, key) in shownErrors" :key="key">
          <a
            v-if="key === 'global' && siteLink"
            class="cross-site-validate"
            :href="siteLink.href"
            target="_blank"
            >{{ siteLink.text }}
            <craft-icon name="external" :label="t('Opens in a new window')"
          /></a>
          <a
            v-else-if="targets.has(String(key))"
            :href="`#${targets.get(String(key))}`"
            @click="goToField($event, String(key))"
            ><EmphasizedText :text="error"
          /></a>
          <EmphasizedText v-else :text="error" />
        </li>
      </ul>
    </craft-callout>
  </div>
</template>

<style scoped lang="scss">
  craft-callout {
    --c-callout-padding-inline: calc(var(--cp-container-padding) - 1px);
    --c-callout-icon-padding-inline: 0 var(--c-spacing-sm);
  }

  a {
    color: inherit;
    text-decoration: underline;
  }

  li {
    line-height: 1.5rem;
  }

  li > a {
    display: inline-block;
  }

  li :deep(strong) {
    font-weight: 600;
  }
</style>
