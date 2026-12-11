<script setup lang="ts">
  import {ref, shallowRef, watch} from 'vue';
  import {router} from '@inertiajs/vue3';
  import {t} from '@craftcms/ui';
  import {submitNativeForm} from '@/common/utils/forms';
  import {downloadAsset} from '@actions/Assets/ActionController';
  import ElementEditor from '@/modules/elements/components/ElementEditor.vue';
  import HtmlFragmentRenderer from '@/common/components/HtmlFragmentRenderer.vue';
  import ImageEditorDialog from '@/modules/image-editor/components/ImageEditorDialog.vue';
  import type {SaveResult} from '@/modules/image-editor/useImageEditor';
  import type {ImageEditorSettings} from '@/modules/image-editor/open-image-editor-dialog';

  // The shared edit payload comes from the ElementEditor pipeline; only the
  // Asset-specific keys (AssetEditViewModel) remain props, alongside the
  // identity the generic element save resolves the asset from.
  const props = defineProps<{
    elementType: string;
    elementId: number | null;
    siteId: number | null;
    previewFragment: CraftCms.Cms.View.HtmlFragment | null;
    /** Null when the asset has no file preview. */
    filePreview: {
      startingWidth: number | null;
      startingHeight: number | null;
    } | null;
    /** Null when the asset isn't an editable image. */
    imageEditor: ImageEditorSettings | null;
    /** Whether `?editing` asked for the image editor to open on load. */
    editingImage: boolean;
  }>();

  const imageEditorOpen = ref(props.editingImage);
  /** Remounts the image editor so it reads the refetched image settings. */
  const imageEditorKey = shallowRef(0);

  /**
   * Mirrors the editor's open state in `?editing`, so it can be linked to and
   * survives a refresh. `replaceState` rather than an Inertia visit: it's UI
   * state.
   */
  watch(imageEditorOpen, (editing) => {
    const url = new URL(window.location.href);

    if (editing) {
      url.searchParams.set('editing', 'true');
    } else {
      url.searchParams.delete('editing');
    }

    if (url.href !== window.location.href) {
      window.history.replaceState(window.history.state, '', url.href);
    }
  });

  function openFilePreview(): void {
    if (props.elementId && props.filePreview) {
      new Craft.PreviewFileModal(props.elementId, props.filePreview);
    }
  }

  function downloadFile(): void {
    // A real form post: the response is the file.
    submitNativeForm(downloadAsset.url(), {
      assetId: props.elementId,
    });
  }

  /** Saving in place refetches for the new thumbnail; a copy navigates to it. */
  function onImageSaved(result: SaveResult): void {
    if (result.newAssetUrl) {
      router.visit(result.newAssetUrl);
      return;
    }

    // Drop `editing` now: the watcher flushes after this handler, and
    // `reload()` refetches the current URL.
    const url = new URL(window.location.href);
    url.searchParams.delete('editing');

    router.visit(url.href, {
      replace: true,
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        imageEditorKey.value++;
      },
    });
  }

  // Assets have no store action of their own, so the generic element save
  // reads the identity attributes every element carries.
  const saveData = () => ({
    elementType: props.elementType,
    elementId: props.elementId,
    siteId: props.siteId,
  });
</script>

<template>
  <ElementEditor :save-data="saveData">
    <!-- The file preview sits above the meta fields, as in the legacy
      editor's sidebar. -->
    <template v-if="previewFragment || elementId" #details-header>
      <div v-if="previewFragment" class="asset-preview">
        <HtmlFragmentRenderer :fragment="previewFragment" />
      </div>
      <div v-if="elementId" class="image-actions">
        <craft-button
          v-if="filePreview"
          type="button"
          icon="eye"
          size="small"
          @click="openFilePreview"
          >{{ t('Preview') }}</craft-button
        >
        <craft-button
          v-if="imageEditor"
          type="button"
          icon="pencil"
          size="small"
          @click="
            imageEditorKey++;
            imageEditorOpen = true;
          "
          >{{ t('Edit Image') }}</craft-button
        >
        <craft-button
          type="button"
          icon="download"
          size="small"
          @click="downloadFile"
          >{{ t('Download') }}</craft-button
        >
      </div>
    </template>
  </ElementEditor>

  <ImageEditorDialog
    v-if="imageEditor"
    :key="imageEditorKey"
    :asset-id="imageEditor.assetId"
    :filename="imageEditor.filename"
    :focal-point="imageEditor.focalPoint"
    :image-width="imageEditor.imageWidth"
    :image-height="imageEditor.imageHeight"
    :image-editor-ratios="imageEditor.imageEditorRatios"
    :allow-degree-fractions="imageEditor.allowDegreeFractions"
    :orientation="imageEditor.orientation"
    v-model:open="imageEditorOpen"
    @saved="onImageSaved"
  />
</template>

<style scoped>
  /*
   * craft-thumbnail's own fixed --c-thumbnail-size square box doesn't fit
   * this preview, which is fluid-width and capped at 190px tall — override
   * its exposed `thumbnail` part so it shrinks to the (already
   * server-scaled) image's natural size instead, matching how the plain
   * <img> this preview used before craft-thumbnail was sized.
   */
  .asset-preview :deep(.preview-thumb craft-thumbnail) {
    --c-thumbnail-size: 190px;
  }

  .asset-preview :deep(.preview-thumb craft-thumbnail::part(thumbnail)) {
    width: fit-content;
    height: auto;
    margin-inline: auto;
    max-width: 100%;
    max-height: 190px;
    box-shadow: var(--c-shadow-2xl);
  }

  .asset-preview :deep(.preview-thumb-container) {
    overflow: hidden;
  }

  /* On the wrapper, not the container: an image's container is themed dark,
     which would resolve the border to the dark theme's color, and its
     background would show through the border. */
  .asset-preview {
    border-block-end: 1px solid var(--c-color-border-quiet);
  }

  .image-actions {
    padding-block: var(--c-spacing-md);
    padding-inline: var(--cp-container-padding);
    display: flex;
    flex-wrap: wrap;
    justify-content: end;
    gap: var(--c-spacing-sm);
  }

  .image-actions > * {
    flex-grow: 1;
  }
</style>
