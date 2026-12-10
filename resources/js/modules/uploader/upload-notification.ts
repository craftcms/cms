import {t} from '@craftcms/ui';
import {router} from '@inertiajs/vue3';
import {getSpeed} from '@uppy/core/utils';
import {html, nothing, render} from 'lit';
import type {UploadState} from '@/upload-client';
import type {ConflictResolution} from '@/modules/assets/assetMover';
import {AssetConflictResolutionElement} from '@/modules/assets/asset-conflict-resolution.ce';
import {FileUploadNotificationElement} from './file-upload-notification.ce';
import {UploadCompleteNotificationElement} from './upload-complete-notification.ce';
import {
  type UploadDuplicate,
  UploadDuplicatesNotificationElement,
} from './upload-duplicates-notification.ce';
import {showNotice, type MessageType} from '@/modules/messages/messages';

/** Uses the existing CP notification for per-file upload controls. */
export function createFileUploadNotification(
  file: File,
  actions: {
    retry: () => void;
    cancel: () => void;
    pause: () => void;
    resume: () => void;
  }
): {
  updateProgress: (loaded: number) => void;
  updateState: (
    state: UploadState,
    message?: string,
    canPause?: boolean
  ) => void;
  /**
   * Replaces the transfer controls with `content` until the next
   * `updateState()`, titled `title` in place of the filename until then, and
   * announces `announcement`.
   */
  showDetails: (
    content: HTMLElement,
    options?: {title?: string; announcement?: string}
  ) => void;
  close: () => void;
} {
  const details = new FileUploadNotificationElement();
  let sample: {loaded: number; time: number} | undefined;
  details.total = file.size;
  for (const [action, handler] of Object.entries(actions)) {
    details.addEventListener(`craft-upload-${action}`, handler);
  }

  const container = document.createElement('div');
  container.tabIndex = -1;
  container.append(details);
  const swap = (content: HTMLElement) => {
    if (container.firstElementChild === content) {
      return;
    }
    const hadFocus = container.contains(document.activeElement);
    container.replaceChildren(content);
    if (hadFocus) {
      container.focus();
    }
  };

  // Not announced as it appears, nor as its progress changes: only failures,
  // and what its uploader says matters, such as an upload being held
  const {close, retitle, announce, retype, doneWaiting} = createUploadNotice(
    file.name,
    container,
    {announce: false}
  );

  return {
    updateProgress(loaded: number) {
      if (details.state === 'uploading') {
        if (!sample || loaded < details.loaded) {
          sample = {loaded, time: Date.now()};
        }
        const speed = getSpeed({
          bytesUploaded: loaded - sample.loaded,
          bytesTotal: file.size,
          uploadStarted: sample.time,
        });
        details.speed = Number.isFinite(speed) && speed > 0 ? speed : 0;
      }
      details.loaded = loaded;
    },
    updateState(state: UploadState, message = '', canPause = false) {
      swap(details);
      retitle(file.name);
      // Any choice it was waiting for has been made
      doneWaiting();
      // A failure says it failed first, and why in a second call
      const newFailure =
        state === 'failed' &&
        message !== '' &&
        (state !== details.state || message !== details.message);
      const announceFailure = () => {
        // Retry and Cancel are in the notification
        announce(`${file.name}. ${message}`, {action: true});
      };
      if (state !== details.state) {
        sample = undefined;
        details.speed = 0;
        void retype(state === 'failed' ? 'error' : 'notice').then(() => {
          if (newFailure) {
            announceFailure();
          }
        });
      } else if (newFailure) {
        announceFailure();
      }
      details.state = state;
      details.canPause = canPause;
      details.message = message;

      if (state === 'completed' || state === 'canceled') {
        close();
      }
    },
    showDetails(content: HTMLElement, {title, announcement} = {}) {
      swap(content);
      retitle(title ?? file.name);
      if (announcement) {
        // Its choices are in the notification
        announce(announcement, {action: true});
      }
    },
    close,
  };
}

export interface AssetUploadDestination {
  folderId: number;
  url: string;
  label: string;
}

/** One dismissible notification for the successful files in a selection. */
export function createUploadCompleteNotification(
  destination: AssetUploadDestination,
  onClose: () => void
): {update: (count: number) => void; close: () => void} {
  const details = new UploadCompleteNotificationElement();
  details.url = destination.url;
  details.label = destination.label;
  details.addEventListener('craft-upload-navigate', () =>
    router.visit(destination.url)
  );

  const {close} = createUploadNotice(t('Upload complete.'), details, {
    onClose,
  });

  return {
    update(count: number) {
      details.count = count;
    },
    close,
  };
}

/**
 * Warns that an upload looks like a copy of images that are already uploaded,
 * until it's dismissed, for uploaders that don't hold uploads for a choice.
 * Links open the images' edit pages, with `navigate` if it's given, such as to
 * visit them with Inertia.
 */
export function showUploadDuplicates(
  filename: string,
  duplicates: UploadDuplicate[],
  navigate?: (url: string) => void
): () => void {
  return createUploadNotice(
    uploadDuplicatesMessage(filename, duplicates.length),
    createDuplicateList(duplicates, navigate),
    {onClose: () => {}}
  ).close;
}

/** Says that an upload looks like a copy of `count` images that are already uploaded. */
export function uploadDuplicatesMessage(
  filename: string,
  count: number
): string {
  return count === 1
    ? t('“{filename}” looks like an image you already have.', {filename})
    : t('“{filename}” looks like {num, number} images you already have.', {
        filename,
        num: count,
      });
}

/**
 * A held upload's message and choices, for a transfer notification's details.
 * With `onCompare`, for an upload that looks like a copy of other images, the
 * choices are just keeping it and comparing: discarding and replacing are
 * left to the comparison, where the images can be seen.
 */
export function createUploadConflictDetails(
  message: string,
  onChoice: (choice: ConflictResolution) => void,
  {
    duplicates,
    filename,
    navigate,
    onCompare,
  }: {
    /** Images the upload looks like a copy of, listed under the message. */
    duplicates?: UploadDuplicate[];
    navigate?: (url: string) => void;
    /** Opens a comparison of the upload with `duplicates`, from a Compare button among the choices. */
    onCompare?: () => void;
    /**
     * The upload's name, which the Keep it and Compare buttons are named
     * after, so each notification's can be told apart.
     */
    filename?: string;
  } = {}
): HTMLElement {
  const details = document.createElement('div');
  details.className = 'flex flex-col items-start gap-2';
  render(html`<span class="wrap-anywhere">${message}</span>`, details);
  if (duplicates?.length) {
    details.append(createDuplicateList(duplicates, navigate));
  }
  if (onCompare) {
    const choices = document.createElement('div');
    choices.className = 'flex flex-wrap gap-2';
    const hiddenFilename = filename
      ? html`<span class="sr-only"> ${filename}</span>`
      : nothing;
    render(
      html`<craft-button @click=${() => onChoice('keepBoth')}
          >${t('Keep it')}${hiddenFilename}</craft-button
        ><craft-button @click=${onCompare}
          ><craft-icon
            slot="prefix"
            name="code-compare"
            class="text-(--c-field-modified-indicator)"
          ></craft-icon
          >${t('Compare')}${hiddenFilename}</craft-button
        >`,
      choices
    );
    details.append(choices);
    return details;
  }
  const choices = new AssetConflictResolutionElement();
  choices.className = 'flex flex-wrap gap-2';
  choices.discards = true;
  choices.addEventListener('craft-conflict-resolve', (event) =>
    onChoice((event as CustomEvent<ConflictResolution>).detail)
  );
  details.append(choices);
  return details;
}

function createDuplicateList(
  duplicates: UploadDuplicate[],
  navigate?: (url: string) => void
): UploadDuplicatesNotificationElement {
  const list = new UploadDuplicatesNotificationElement();
  list.duplicates = duplicates;
  // Without a way to visit them in place, they open in a new window instead, leaving this page and its notice be
  list.newWindow = !navigate;
  if (navigate) {
    list.addEventListener('craft-upload-navigate', (event) => {
      event.preventDefault();
      navigate((event as CustomEvent<string>).detail);
    });
  }
  return list;
}

/**
 * CP notices appear asynchronously, so a close request may precede the show
 * event. `retitle()` replaces the message shown as the notice's title, without
 * announcing it; `announce()` announces text for screen readers.
 */
function createUploadNotice(
  message: string,
  details: HTMLElement,
  {onClose, announce = true}: {onClose?: () => void; announce?: boolean} = {}
): {
  close: () => void;
  retitle: (title: string) => void;
  announce: (text: string, options?: {action?: boolean}) => void;
  retype: (type: MessageType) => Promise<void>;
  doneWaiting: () => void;
} {
  let shown = false;
  let finished = false;
  const notification = showNotice(message, {
    details,
    persist: true,
    announce,
  });
  if (!notification) {
    return {
      close: () => onClose?.(),
      retitle: () => {},
      announce: () => {},
      retype: async () => {},
      doneWaiting: () => {},
    };
  }
  notification.on('show', () => {
    shown = true;
    if (onClose) {
      notification.closeButton?.addEventListener('click', onClose);
    } else {
      notification.closeButton?.setAttribute('hidden', '');
    }
    if (finished) {
      notification.close();
    }
  });

  return {
    close: () => {
      finished = true;
      onClose?.();
      if (shown) {
        notification.close();
      }
    },
    retitle: (title) => {
      if (notification.message !== title) {
        notification.updateMessage?.(title, {announce: false});
      }
    },
    announce: (text, options) => notification.announce?.(text, options),
    retype: async (type) => {
      if (notification.type !== type) {
        await notification.setType?.(type);
      }
    },
    doneWaiting: () => notification.doneWaiting?.(),
  };
}
