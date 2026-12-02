<script setup lang="ts">
  import {QueueService} from '@/modules/queue/queue';
  import {t} from '@craftcms/ui';
  import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
  import {router} from '@inertiajs/vue3';
  import {computed, onBeforeUnmount, onMounted, ref, watch} from 'vue';
  import ResolveUploadConflictController from '@/actions/CraftCms/Cms/Http/Controllers/Assets/ResolveUploadConflictController';
  import {deleteAsset} from '@/actions/CraftCms/Cms/Http/Controllers/Assets/ActionController';
  import {store} from '@/routes/craft/actions/craft/cp/uploads';
  import {assetUploadQueue} from '@/modules/uploader/asset-upload-queue';
  import type {UploaderCallbacks} from '@/modules/uploader/base-uploader';
  import {PromptHandler} from '@/modules/prompt-handler/prompt-handler';
  import type {AssetUploadDestination} from '@/modules/uploader/upload-notification';

  import {Uploader as FileUploader} from '@/modules/uploader/uploader';
  import {showError} from '@/modules/messages/messages';

  interface Uploader {
    destroy(): void;
    isLastUpload(): boolean;
    setParams(params: Record<string, unknown>): void;
  }

  type UploadResult = Omit<CraftCms.Cms.Asset.Data.UploadResult, 'status'>;

  interface ConflictPrompt extends UploadResult {
    assetId: number;
    filename: string;
    conflict: string;
    choice?: string;
    prompt: {
      message: string;
      choices: {value: string; title: string}[];
      modalSettings: {hideOnEsc: boolean; hideOnShadeClick: boolean};
    };
  }

  // `withDefaults`, because Vue casts an absent optional Boolean prop to
  // `false` rather than leaving it undefined — so `reloadOnComplete` has to
  // say out loud that it defaults to true, or no caller ever reloads.
  const props = withDefaults(
    defineProps<{
      canUpload: boolean;
      folderId?: number;
      /**
       * Destination parameters to upload with instead of `folderId` and
       * `siteId`, such as a relation field's `fieldId`, `elementId`, and
       * `siteId`, so the field's own restrictions apply.
       */
      params?: Record<string, number>;
      /** The site uploaded assets should be saved in, if not the primary site. */
      siteId?: number;
      allowedKinds?: string[];
      /** Assets index uploads belong to the application queue when a destination is supplied. */
      destination?: AssetUploadDestination;
      /**
       * An element that also accepts dropped files, and files pasted while
       * focus is within it. The asset index doesn't set one — its drop target
       * is the whole page, handled elsewhere — but a relation field passes its
       * own container so files can be dropped or pasted onto it.
       */
      dropZone?: HTMLElement | null;
      /**
       * Whether finishing an upload should reload the page's index props.
       *
       * True for the asset index, whose listing is what the upload changed.
       * A relation field sets this false and handles `uploaded` instead:
       * there is no index behind it to refresh, and reloading an element edit
       * screen would throw away unsaved changes.
       */
      reloadOnComplete?: boolean;
    }>(),
    {reloadOnComplete: true}
  );

  const emit = defineEmits<{
    /** One completed upload, as the upload session reported it. */
    (event: 'uploaded', asset: {id: number; label: string}): void;
  }>();

  const fileInput = ref<HTMLInputElement>();
  const enabled = computed(
    () => props.canUpload && (!!props.params || !!props.folderId)
  );
  const promptHandler = new PromptHandler(
    () =>
      fileInput.value?.closest<HTMLElement>('craft-element-selector-modal') ??
      document.body
  );
  let uploader: Uploader | null = null;

  function reportUploaded(result: UploadResult): void {
    if (!result.assetId) {
      return;
    }

    emit('uploaded', {
      id: Number(result.assetId),
      label: String(result.filename ?? result.assetId),
    });
  }

  function queueConflict(result: Omit<ConflictPrompt, 'prompt'>): void {
    promptHandler.addPrompt({
      ...result,
      prompt: {
        message: result.conflict,
        choices: [
          {value: 'keepBoth', title: t('Keep both')},
          {value: 'replace', title: t('Replace it')},
        ],
        modalSettings: {hideOnEsc: false, hideOnShadeClick: false},
      },
    });
  }

  function finishUploads(): void {
    promptHandler.resetPrompts();

    if (props.reloadOnComplete) {
      router.reload({only: ['data', 'pagination']});
    }
  }

  async function resolveConflicts(conflicts: ConflictPrompt[]): Promise<void> {
    try {
      for (const conflict of conflicts) {
        if (conflict.choice === 'keepBoth') {
          reportUploaded({
            ...conflict,
            filename: conflict.suggestedFilename ?? conflict.filename,
          });
        } else if (conflict.choice === 'replace') {
          const target = conflict.conflictingAssetId
            ? {assetId: conflict.conflictingAssetId}
            : {targetFilename: conflict.filename};
          const {data} = await actionClient.post<UploadResult>(
            ResolveUploadConflictController.url(),
            {sourceAssetId: Number(conflict.assetId), ...target}
          );

          reportUploaded(data);
        } else {
          await actionClient.post(deleteAsset.url(), {
            assetId: Number(conflict.assetId),
          });
        }
      }
    } catch (error) {
      showError(error instanceof Error ? error.message : t('Upload failed.'));
    } finally {
      finishUploads();
    }
  }

  function createUploader(): void {
    uploader?.destroy();
    uploader = null;

    if (!enabled.value || !fileInput.value) {
      return;
    }

    const input = fileInput.value;
    const destination = props.destination ? {...props.destination} : null;

    uploader = new FileUploader(input, {
      fileInput: input,
      allowedKinds: props.allowedKinds,
      ...(props.dropZone
        ? {dropZone: props.dropZone, pasteZone: props.dropZone}
        : {}),
      url: store.url(),
      ...(destination
        ? {
            enqueueUpload: (file: File, selection: File[]) =>
              assetUploadQueue.enqueue(file, destination, selection),
          }
        : {}),
      on: {
        start: () => promptHandler.resetPrompts(),
        done: ({result}: {result: UploadResult}) => {
          QueueService.getInstance().startTracking(false, true);

          if (result.assetId && result.filename && result.conflict) {
            queueConflict(result as Omit<ConflictPrompt, 'prompt'>);
          } else {
            reportUploaded(result);
          }
        },
        fail: ({error, canceled}) => {
          if (!canceled) {
            showError(
              error instanceof Error ? error.message : t('Upload failed.')
            );
          }
        },
        settled: () => {
          if (!uploader?.isLastUpload()) {
            return;
          }

          if (promptHandler.getPromptCount()) {
            promptHandler.showBatchPrompts((conflicts) => {
              void resolveConflicts(conflicts as ConflictPrompt[]);
            });
          } else {
            finishUploads();
          }
        },
      } satisfies UploaderCallbacks,
    }) as Uploader;

    uploader.setParams(
      props.params ?? {
        folderId: props.folderId,
        ...(props.siteId ? {siteId: props.siteId} : {}),
      }
    );
  }

  onMounted(createUploader);
  // An array of getters, not a getter returning an array: the latter yields a
  // fresh array every evaluation, so it never compares equal and re-runs on
  // unrelated invalidations — each of which tears the uploader down and, if
  // the input isn't resolvable at that moment, leaves it null.
  watch(
    [
      () => props.canUpload,
      () => props.folderId,
      () => props.params,
      () => props.siteId,
      () => props.allowedKinds,
      () => props.dropZone,
      () => props.destination?.folderId,
      () => props.destination?.url,
      () => props.destination?.label,
    ],
    createUploader
  );
  onBeforeUnmount(() => uploader?.destroy());
</script>

<template>
  <input ref="fileInput" type="file" name="assets-upload" multiple hidden />
  <craft-button
    icon="upload"
    .disabled="!enabled"
    @click="fileInput?.click()"
    v-bind="$attrs"
  >
    {{ t('Upload files') }}
  </craft-button>
</template>
