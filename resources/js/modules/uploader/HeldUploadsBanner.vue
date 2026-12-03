<script setup lang="ts">
  /**
   * Lists the uploads waiting on a choice, such as ones that look like copies
   * of images that are already uploaded, at the top of the page. It stays on
   * every page until each upload is resolved, and never takes focus by itself,
   * so people can keep working and decide when they're ready.
   */
  import {computed, nextTick, useId, useTemplateRef, watch} from 'vue';
  import {t} from '@craftcms/ui';
  import CpContainer from '@/common/components/CpContainer.vue';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';
  import {heldUploads} from './held-uploads';
  import {uploadDuplicatesMessage} from './upload-notification';

  const titleId = useId();
  const root = useTemplateRef<HTMLElement>('root');
  const titleElement = useTemplateRef<HTMLElement>('title');
  const {announce} = useAnnouncer();

  const uploads = computed(() =>
    heldUploads.value.map((upload) => ({
      upload,
      message:
        upload.error ??
        uploadDuplicatesMessage(upload.filename, upload.duplicates.length),
    }))
  );

  const title = computed(() =>
    t(
      '{count, number} {count, plural, =1{upload is} other{uploads are}} waiting for your choice',
      {count: uploads.value.length}
    )
  );

  // Each upload's message is announced when it's held, and again only if it
  // changes, such as to say why a choice failed. Messages that arrive together
  // are announced together, as each announcement replaces the last.
  watch(
    uploads,
    (current) => {
      const messages = current
        .filter(({upload, message}) => announced.get(upload.id) !== message)
        .map(({upload, message}) => {
          announced.set(upload.id, message);
          return message;
        });
      if (messages.length) {
        announce(messages.join(' '));
      }
    },
    {immediate: true}
  );

  // A choice removes the upload it was made in, along with the button that had
  // focus, so focus moves to the updated count, or once there's none, to the
  // page's heading
  watch(
    uploads,
    () => {
      if (!root.value?.contains(document.activeElement)) {
        return;
      }
      const main = root.value.closest('main');
      void nextTick(() => {
        if (root.value?.contains(document.activeElement)) {
          return;
        }
        if (titleElement.value) {
          titleElement.value.focus();
          return;
        }
        if (!focus(main?.querySelector('h1')) && main) {
          focus(main);
        }
        announce(t('All uploads handled.'));
      });
    },
    {flush: 'pre'}
  );

  /**
   * Focuses an element that isn't normally focusable, until it loses focus.
   * Returns whether it took focus, which a hidden one can't.
   */
  function focus(element: HTMLElement | null | undefined): boolean {
    if (!element) {
      return false;
    }
    const added = !element.hasAttribute('tabindex');
    if (added) {
      element.tabIndex = -1;
    }
    element.focus({preventScroll: true});
    const focused = document.activeElement === element;
    if (added && !focused) {
      element.removeAttribute('tabindex');
    } else if (added) {
      element.addEventListener(
        'blur',
        () => element.removeAttribute('tabindex'),
        {once: true}
      );
    }
    return focused;
  }
</script>

<script lang="ts">
  /** The message last announced for each upload, shared by every page's banner. */
  const announced = new Map<number, string>();
</script>

<template>
  <div v-if="uploads.length" class="pbs-lg">
    <CpContainer>
      <section ref="root" class="held-uploads" :aria-labelledby="titleId">
        <craft-callout variant="info" appearance="outline">
          <h2
            :id="titleId"
            ref="title"
            slot="title"
            tabindex="-1"
            class="held-uploads__title"
          >
            {{ title }}
          </h2>
          <ul class="held-uploads__list">
            <li
              v-for="{upload, message: text} in uploads"
              :key="upload.id"
              class="held-uploads__item"
            >
              <p class="held-uploads__message">{{ text }}</p>
              <ul class="held-uploads__matches">
                <!-- The chip's HTML comes from the server, escaped there -->
                <li
                  v-for="duplicate in upload.duplicates"
                  :key="duplicate.id"
                  v-html="duplicate.chipHtml"
                ></li>
              </ul>
              <div class="held-uploads__actions">
                <craft-button
                  type="button"
                  size="small"
                  inherit
                  @click="upload.keep()"
                >
                  {{ t('Keep it') }}
                </craft-button>
                <craft-button
                  type="button"
                  size="small"
                  inherit
                  @click="upload.compare()"
                >
                  <craft-icon
                    slot="prefix"
                    name="code-compare"
                    class="text-(--c-field-modified-indicator)"
                  ></craft-icon>
                  {{ t('Compare') }}
                </craft-button>
              </div>
            </li>
          </ul>
        </craft-callout>
      </section>
    </CpContainer>
  </div>
</template>

<style scoped>
  .held-uploads__title {
    margin: 0;
    font-size: inherit;
  }

  .held-uploads__list,
  .held-uploads__matches {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .held-uploads__list {
    display: grid;
    gap: var(--c-spacing-md);
    margin-block-start: var(--c-spacing-sm);
  }

  .held-uploads__item + .held-uploads__item {
    padding-block-start: var(--c-spacing-md);
    border-block-start: 1px solid var(--c-color-border-quiet);
  }

  .held-uploads__message {
    margin: 0;
  }

  .held-uploads__matches,
  .held-uploads__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--c-spacing-sm);
    margin-block-start: var(--c-spacing-sm);
  }
</style>
