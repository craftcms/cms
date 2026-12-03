/**
 * Uploads held until the uploader decides what to do with them, such as one
 * that looks like a copy of an image that's already uploaded. The control
 * panel lists them in a banner at the top of the page, which stays across
 * Inertia visits, so people can keep working and decide when they're ready.
 */

import {computed, shallowRef} from 'vue';
import type {UploadDuplicate} from './upload-duplicates-notification.ce';

export interface HeldUpload {
  /** Unique for as long as the upload is held. */
  readonly id: number;
  readonly filename: string;
  /** The images the upload looks like a copy of, closest first. */
  readonly duplicates: readonly UploadDuplicate[];
  /** Why the last choice failed, shown in place of the usual message. */
  readonly error?: string;
  /** Keeps the upload alongside the images it looks like. */
  keep(): void;
  /** Opens the comparison, where it can be kept, discarded, or replace a match. */
  compare(): void;
}

const uploads = shallowRef<readonly HeldUpload[]>([]);

/** The held uploads, in the order they were held. */
export const heldUploads = computed(() => uploads.value);

/** Lists an upload as held, or updates it if it already is. */
export function holdUpload(upload: HeldUpload): void {
  const index = uploads.value.findIndex(({id}) => id === upload.id);
  uploads.value =
    index === -1
      ? [...uploads.value, upload]
      : uploads.value.map((held, i) => (i === index ? upload : held));
}

/** Removes an upload from the list once its choice has been made. */
export function releaseUpload(id: number): void {
  uploads.value = uploads.value.filter((held) => held.id !== id);
}
