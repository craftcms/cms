import {isRecord, pathsMatch, visitControls} from '@/modules/ui/runtime';
import {
  nestedOwnerContext,
  type NestedOwnerEditor,
  type NestedOwnerEditorRequest,
  type NestedOwnerRefreshOptions,
  NESTED_OWNER_EDITOR_REQUEST,
} from '@/modules/elements/nested-owner';
import {toReactive, useEventListener} from '@vueuse/core';
import {router, useForm, usePage} from '@inertiajs/vue3';
import {
  actionClient,
  appendBodyHtml,
  appendHeadHtml,
  t,
  type ButtonVariant,
} from '@craftcms/ui';
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onScopeDispose,
  readonly,
  ref,
  shallowRef,
  watch,
} from 'vue';
import {onBroadcast} from '@/common/craft/broadcast';
import {refreshPreviews} from '@/modules/elements/live-preview/previews';
import {
  useScreenPageProps,
  type ScreenPageProps,
} from '@/common/composables/screen';
import {useSlideout} from '@/common/slideouts/useSlideout';
import type {FormSaveOptions} from '@/common/types';
import type {UiChangeKind, UiPayload, UiValues} from '@/modules/ui/types';
import type {
  ElementActionBehavior,
  ElementActionMenuItem,
} from '@/modules/elements/composables/useElementActionMenu';
import {useInertiaUiRenderer} from '@/modules/ui/useInertiaUiRenderer';
import {useElementAutosave} from '@/modules/elements/composables/useElementAutosave';
import type {ElementPreview} from '@/modules/elements/live-preview/useLivePreview';
import {useElementActivity} from '@/modules/elements/composables/useElementActivity';
import {useSiteStatuses} from '@/modules/elements/composables/useSiteStatuses';
import {useSettingsSave} from '@/modules/settings/composables/useSettingsSave';
import {provideUiValueGroup} from '@/modules/ui/uiValueGroup';
import {createUiRefreshOrder} from '@/modules/ui/renderer/uiRefreshOrder';
import {
  canReuseUis,
  reusedScopes,
  sharePayload,
  UI_REUSE_HEADER,
  withReusedUis,
} from '@/modules/ui/renderer/uiTree';
import UpdateFieldLayoutController from '@/actions/CraftCms/Cms/Http/Controllers/Elements/UpdateFieldLayoutController';
import {attach} from '@actions/ReleasesController';
import {showError, showNotice, showSuccess} from '@/modules/messages/messages';

export interface ElementEditFormData {
  typeId?: string | number | null;
  enabled?: string | number | boolean | null;
  enabledForSite?: Record<string, string | number | boolean | null>;
  provisional?: number;
  dropProvisional?: number;
  workflowSave?: number;
  redirect?: string;
}

/**
 * A save the screen can perform besides the plain Save button — an alternate
 * save action, or a header button like "Create a draft".
 *
 * `actionUrl` of `null` means "the screen's ordinary save target", which
 * depends on whether a provisional draft exists by the time it's submitted.
 */
export interface ElementFormAction {
  label: string;
  actionUrl: string | null;
  params: UiValues;
  includeFormData?: boolean;
  disabled?: boolean;
  disabledReason?: string | null;
  /** Pre-encrypted by the server; the save controllers decrypt it. */
  redirect: string | null;
  variant?: ButtonVariant;
  shortcut?: boolean;
  shift?: boolean;
}

export type ElementFormActionSubmitter = (action: ElementFormAction) => void;

export interface ElementPrimaryAction extends ElementFormAction {
  panelId: string | null;
}

export interface ElementEditorActions {
  primary: ElementPrimaryAction;
  menu: Array<ElementFormAction>;
  buttons: Array<ElementFormAction>;
}

/** A button the element type or a plugin adds to the footer, beside the save controls. */
export interface ElementAdditionalButton {
  label: string;
  icon?: string;
  variant?: string;
  behavior: ElementActionBehavior;
}

/** Somewhere on the front end the element can be viewed. */
export interface ElementPreviewTarget {
  label: string;
  url: string;
  icon?: string;
}

export type ReleaseOption = Pick<
  CraftCms.Cms.Release.Data.ReleaseSummaryData,
  'id' | 'name' | 'status' | 'targetDate'
>;
export type AttachedRelease = CraftCms.Cms.Release.Data.AttachedReleaseData;

/**
 * An entry in the drafts-and-revisions switcher. Groups arrive flattened, with
 * `heading` rows standing in for the nesting the action menu has no shape for.
 */
export interface ElementContextMenuItem {
  type: 'link' | 'heading' | 'hr';
  label?: string;
  description?: string;
  href?: string;
  selected?: boolean;
  /** The Compare screen comparing this draft or revision with what it was based on. */
  compareHref?: string | null;
}

/**
 * Fills in the tabs `ui` deferred with the ones the page requested once it
 * loaded. Until they arrive, the tabs stay placeholders.
 */
function withDeferredTabs(
  ui: UiPayload | null,
  deferred: UiPayload | null | undefined
): UiPayload | null {
  if (!ui || !deferred) {
    return ui;
  }

  const filled = new Map(deferred.nodes.map((node) => [node.uid, node]));

  return {
    ...ui,
    nodes: ui.nodes.map((node) =>
      node.props.deferred ? (filled.get(node.uid) ?? node) : node
    ),
    values: mergeValues(ui.values, deferred.values),
  };
}

function mergeValues(target: UiValues, source: UiValues): UiValues {
  const merged: UiValues = {...target};

  for (const [key, value] of Object.entries(source)) {
    const current = merged[key];
    merged[key] =
      isRecord(current) && isRecord(value)
        ? mergeValues(current, value)
        : (current ?? value);
  }

  return merged;
}

/** The shared payload every {@link ElementEditViewModel} emits. */
export interface ElementEditPayload {
  editorContainerId?: string;
  elementId: number | null;
  canonicalId: number | null;
  elementType: string;
  /** The element type's reference handle, which its reference tags start with. */
  refHandle?: string | null;
  /** The element's front-end URL, when it has one. */
  elementUrl?: string | null;
  siteId: number | null;
  fieldLayoutId: number | null;
  title: string;
  docTitle: string;
  crumbs: Array<{label: string; url?: string}>;
  readOnly: boolean;
  ui: UiPayload | null;
  /**
   * The tabs `ui` holds back as `deferred` placeholders, which Inertia
   * requests once the page has loaded. Never sent to slideouts.
   */
  deferredTabs?: UiPayload | null;
  sidebarUi: UiPayload | null;
  metadataHtml: string | null;
  /** The element's status badge. `null` for element types without statuses. */
  statusLabelHtml: string | null;
  saveUrl: string;
  /** The element's own control panel edit page, if it has one. */
  cpEditUrl?: string | null;
  applyDraftUrl: string;
  editorActions: ElementEditorActions;
  additionalButtons: Array<ElementAdditionalButton>;
  autosaveUrl: string;
  discardDraftUrl: string;
  saveForDerivativeUrl?: string;
  /** The owner a nested element is being edited through. See `contextParams()`. */
  nestedContext?: {fieldId: number | null; ownerId: number} | null;
  /** A brand-new element being filled in for the first time. */
  fresh?: boolean;
  isProvisionalDraft: boolean;
  draftId: number | null;
  draftIsSaved: boolean;
  canAutosave: boolean;
  notice: string | null;
  mergeNotice: string | null;
  canDiscardDraft: boolean;
  /** The Compare screen comparing this version with what it was based on, when there's anything to compare. */
  compareChangesUrl?: string | null;
  actionMenu: Array<ElementActionMenuItem>;
  previewTargets: Array<ElementPreviewTarget>;
  /** What Live Preview needs; `null` when the element has no preview targets. */
  preview?: ElementPreview | null;
  /**
   * Set when the screen is only there for Live Preview, which stays open.
   * `redirect` is where saving leaves for, pre-encrypted by the server.
   */
  standalonePreview?: {redirect: string; editUrl: string | null} | null;
  elementDisplayName: string;
  activityUrl: string | null;
  /** Identifies the element to the AI assistant, when the user can add it to the assistant’s context. */
  aiAssistant: CraftCms.Cms.Ai.Assistant.Data.ElementParams | null;
  activityTimelineUrl: string | null;
  activityPageUrl: string | null;
  updatedTimestamps: {element: number | null; canonical: number | null};
  contextMenu: {
    label: string;
    items: Array<ElementContextMenuItem>;
  } | null;
  workflow: {
    convertedToDraft?: boolean;
    current: CraftCms.Cms.Workflow.Data.WorkflowReviewData | null;
    draftReviews: CraftCms.Cms.Workflow.Data.WorkflowDraftReviewData[];
  };
  release: AttachedRelease | null;
  releaseOptions: ReleaseOption[];
  canCreateRelease: boolean;
  canAddToRelease: boolean;
  releaseTimeZone: string;
}

type IncomingElementEditPayload = Omit<ElementEditPayload, 'workflow'> & {
  workflow?: ElementEditPayload['workflow'];
};

export type ElementEditPayloadUpdater = (
  patch:
    | Partial<ElementEditPayload>
    | ((payload: ElementEditPayload) => Partial<ElementEditPayload>)
) => void;

const emptyWorkflow = {
  convertedToDraft: false,
  current: null,
  draftReviews: [],
};

/*
 * `origin/6.x` added an `isElementEditPayload()` guard here that threw when the
 * merged payload was missing any key. It is dropped rather than merged: this
 * branch lets `pageProps()` read a slideout panel's own props, which are a
 * partial payload by design, so the guard rejected every slideout screen and
 * failed 14 of this composable's tests. Worth reinstating once the slideout
 * path supplies a complete payload.
 */
interface Options {
  /**
   * Identity and element-type attributes merged into every submission —
   * whatever the type's save action needs to resolve the element it's saving.
   */
  saveData?: () => UiValues;
  /** Adapts form state before autosave and explicit submissions. */
  transform?: (data: object) => UiValues;
  /**
   * Where the screen's content is rendered. Failed saves announce invalid
   * nested elements from here, so the nested element fields inside hear it.
   */
  root?: () => HTMLElement | null | undefined;
  /**
   * Another editor on the page that should take Cmd/Ctrl+S instead, such as
   * the other side of the Compare screen's while it's the one being edited:
   * its `saveForShortcut()`. Every editor's shortcut hears the press, and
   * the first to get it handles it.
   */
  saveShortcutTarget?: () => ((event: KeyboardEvent) => void) | null;
  /**
   * Runs before each submission, which goes ahead when it resolves true: so
   * another editor on the page, which the submission reloads, can save its
   * own changes first.
   */
  beforeSave?: () => Promise<boolean>;
}

/**
 * Drives an element edit screen: bridges the compiled field layout into an
 * Inertia form, collects the still-server-rendered sidebar meta fields, and
 * owns the unsaved-changes guard and saving. Tabs belong to `UiRenderer`.
 *
 * Element-type pages supply only what their save action needs via
 * {@link Options.saveData}; everything else comes from the shared payload.
 */
export function useElementEditor({
  saveData,
  root,
  transform,
  saveShortcutTarget,
  beforeSave,
}: Options = {}) {
  // Not `usePage()`: inside a slideout that's the page *behind* the panel, so
  // the editor would read the index's props and find no payload at all. This
  // resolves to the panel's own props there, and to `usePage()` on a full page.
  const pageProps = useScreenPageProps();
  const slideout = useSlideout();
  const page = slideout ? null : usePage();

  // Autosave answers with the edit screen as the server now sees it, and page
  // props are only replaced by a visit — so what it returns is held here and
  // read over the top of them. The first autosave of a canonical element
  // creates a provisional draft, and the notice, the Discard changes button and
  // the drafts menu all belong to the draft rather than to the page that
  // loaded. Dropped again as soon as a visit brings a newer payload.
  const savedScreen = shallowRef<Partial<ElementEditPayload> | null>(null);
  /**
   * Whether a save answered without replacing the payload it was made from,
   * as one that keeps a slideout open can. Its errors, or its lack of them,
   * then supersede the payload's own, such as a prevalidated editor's, even
   * once the next save clears them.
   */
  const submitted = shallowRef(false);
  /** The field layout payload a submission went out from. */
  let submittedFrom: unknown = null;
  /**
   * Whether that submission validates the element as the payload's errors
   * did. Draft saves only check the essentials, so they leave those errors
   * standing.
   */
  let submissionValidates = false;

  // Read through a computed rather than capturing the props object: it's
  // replaced wholesale on each visit, and saving in place — the normal path for
  // an element with no drafts — does that without remounting this component, so
  // the title, notices, and timestamps below have to track the live payload.
  const props = toReactive(
    computed(() => {
      const page = pageProps() as unknown as IncomingElementEditPayload;

      return {
        ...page,
        ...savedScreen.value,
        workflow: savedScreen.value?.workflow ?? page.workflow ?? emptyWorkflow,
      };
    })
  );

  const editingDraft = shallowRef(false);

  const blocksRelease = computed(() => Boolean(props.release?.blockers.length));

  /**
   * Whether the draft belongs to a scheduled release, so edits that leave it
   * unready would make the release fail, until the user chooses to edit it.
   * A draft that's already blocking the release can't make it any worse.
   */
  const releaseDraftLocked = computed(
    () =>
      props.release?.status === 'scheduled' &&
      !blocksRelease.value &&
      !editingDraft.value
  );

  watch(
    [() => props.draftId, () => props.release?.id, blocksRelease],
    (
      [draftId, releaseId, blocking],
      [previousDraftId, previousReleaseId, wasBlocking]
    ) => {
      if (draftId !== previousDraftId || releaseId !== previousReleaseId) {
        editingDraft.value = false;
      } else if (wasBlocking && !blocking) {
        // Fixing the draft's last issue mustn't lock the user out of it.
        editingDraft.value = true;
      }
    }
  );

  /**
   * Whether the draft's in review or approved, so editing it would undo its
   * approvals, until the user chooses to edit it. A reviewer of the stage it's
   * in who hasn't approved it yet can edit it and then approve it, so it isn't
   * locked for them while it's in review.
   */
  const workflowReviewLocked = computed(() => {
    const current = props.workflow?.current;

    if (editingDraft.value || !current) {
      return false;
    }

    return current.status === 'pending'
      ? !current.isReviewer || current.hasApproved
      : current.status === 'approved';
  });

  watch(
    () => props.workflow?.current?.status,
    (status, previousStatus) => {
      // Saving the user's own edits can reopen the review, which mustn't lock
      // them out of the edits they just chose to make.
      if (
        !applyingSavedPayload &&
        status !== previousStatus &&
        (status === 'pending' || status === 'approved')
      ) {
        editingDraft.value = false;
      }
    }
  );

  function startEditingDraft(): void {
    editingDraft.value = true;
  }

  // The field layout comes back on the response separately from the screen
  // payload — scoped to whatever the request asked for — and applying it is the
  // only way a nested element the save just created (a new Matrix entry or
  // address) receives its own UI payload. Until it does, the block has
  // nothing to render but a spinner.
  const savedUi = shallowRef<UiPayload | null>(null);
  const uiPayload = computed<UiPayload | null>((previous) =>
    sharePayload(
      previous,
      savedUi.value ?? withDeferredTabs(props.ui, props.deferredTabs)
    )
  );
  const sidebarPayload = computed<UiPayload | null>((previous) =>
    sharePayload(previous, props.sidebarUi)
  );
  const form = useForm<ElementEditFormData>({});
  const uiRefreshes = createUiRefreshOrder();
  let nestedElementsReloadPending = false;

  provideUiValueGroup();

  // Two bridges share one Inertia form. Each only ever deletes the root keys
  // it wrote itself, and both are constructed here — before either receives a
  // mutation — so neither can claim the other's keys.
  const {
    advanceBaseline,
    errorPath,
    errors,
    onMutation: onLayoutMutation,
    rebase,
    renderer,
    resetValues,
    values,
  } = useInertiaUiRenderer(form, uiPayload);

  /**
   * The field layout as the renderer shows it. The renderer's own refreshes
   * replace nested UIs without `uiPayload` seeing them, so placeholders are
   * filled from this, and it decides whether a request can ask for them.
   */
  function shownUi(): UiPayload | null {
    return renderer.value?.payload?.() ?? uiPayload.value;
  }

  /** `ui`, with the placeholders a server sent filled in from the nested UIs shown. */
  function withShownUis(ui: UiPayload): UiPayload {
    const shown = shownUi();

    return shown ? withReusedUis(shown, ui) : ui;
  }

  const {
    advanceBaseline: advanceSidebarBaseline,
    errorPath: sidebarErrorPath,
    errors: sidebarErrors,
    onMutation: onSidebarFormMutation,
    rebase: rebaseSidebar,
    renderer: sidebarRenderer,
    resetValues: resetSidebarValues,
  } = useInertiaUiRenderer(form, sidebarPayload);

  /**
   * The errors the renderers show: a submission's, once one fails or goes
   * through, and otherwise the ones the page loaded with, such as a
   * prevalidated editor's. Autosaves validate less than a save does, so the
   * layouts they return don't replace those.
   */
  function shownErrors(
    submissionErrors: UiPayload['errors'],
    loaded: UiPayload | null | undefined
  ): UiPayload['errors'] {
    const loadedErrors = loaded?.errors ?? [];

    // A draft save only checks the essentials, so its errors add to the
    // payload's rather than replacing them, unless a live save already has.
    if (form.hasErrors && !submissionValidates && !submitted.value) {
      const failed = new Set(
        submissionErrors.map((error) => JSON.stringify(error.path))
      );

      return [
        ...submissionErrors,
        ...loadedErrors.filter(
          (error) => !failed.has(JSON.stringify(error.path))
        ),
      ];
    }

    return form.hasErrors || submitted.value ? submissionErrors : loadedErrors;
  }

  const fieldErrors = computed(() =>
    shownErrors(errors.value, loadedPayload().ui)
  );
  const sidebarFieldErrors = computed(() =>
    shownErrors(sidebarErrors.value, loadedPayload().sidebarUi)
  );

  /**
   * Whether the payload's errors stay superseded once the submission that just
   * answered is done. A draft save leaves the answer to the last save that
   * validated the element live.
   */
  function supersedesLoadedErrors(): boolean {
    return (
      loadedPayload().ui === submittedFrom &&
      (submissionValidates || submitted.value)
    );
  }

  function loadedPayload(): IncomingElementEditPayload {
    return pageProps() as unknown as IncomingElementEditPayload;
  }

  /**
   * The control paths a server error key could belong to: the layout's, then
   * the sidebar's, as the error summary links whichever is on the page.
   */
  function errorPaths(key: string): (string[] | null)[] {
    return [errorPath(key), sidebarErrorPath(key)];
  }

  useSiteStatuses(form);

  /**
   * Params every request about the element carries besides its identity.
   *
   * A nested element resolves through its primary owner unless it's told
   * otherwise, so each request names the owner it's being edited through —
   * which may be a draft of it. A fresh element says so on each save, so the
   * server propagates it to all of its sites.
   */
  function contextParams(): UiValues {
    return {
      ...props.nestedContext,
      ...(props.fresh ? {fresh: 1} : {}),
      ...(props.editorContainerId
        ? {editorContainerId: props.editorContainerId}
        : {}),
    };
  }

  /**
   * The id of the element drafts are made from, as `elements/*` actions expect it.
   *
   * That's the canonical element for a draft, but the element itself otherwise —
   * including a nested element duplicated for an owner's draft, which keeps track
   * of its canonical without being a draft of it. `saveData()` carries the
   * server's answer, the same one the legacy editor's hidden input posts.
   */
  function draftableElementId(): number | null {
    const elementId = saveData?.().elementId;

    return typeof elementId === 'number' ? elementId : props.canonicalId;
  }

  const preparingOwnerGroups = new Map<symbol, string[]>();
  const draftElementIds = new Map<number, number>();

  const autosave = useElementAutosave(form, {
    url: props.autosaveUrl,
    params: contextParams,
    elementType: props.elementType,
    elementId: draftableElementId(),
    siteId: props.siteId,
    draftId: props.draftId,
    isProvisional: props.isProvisionalDraft,
    enabled: () =>
      props.canAutosave && !props.readOnly && !releaseDraftLocked.value,
    reuseUi: () => canReuseUis(shownUi()),
    transform: (data) =>
      requestValues(
        preparingOwnerGroups.size
          ? {
              ...data,
              ...renderer.value?.mutation([...preparingOwnerGroups.values()]),
            }
          : data
      ),
    // Autosave moves the draft's `dateUpdated` without a visit, so the poller
    // has to re-baseline against what the save just wrote — otherwise it reads
    // our own keystrokes back as an edit from elsewhere. `activity` is
    // initialized just below; this only ever runs after a save settles.
    onSaved: (timestamps, response) => {
      if (isRecord(response.draftElementIds)) {
        for (const [canonicalId, draftId] of Object.entries(
          response.draftElementIds
        )) {
          if (typeof draftId === 'number') {
            draftElementIds.set(Number(canonicalId), draftId);
          }
        }
      }

      activity.rebase(timestamps);
      // The draft is what an opener shows until the element is saved, so it
      // hears about each one — debounced on its side.
      slideout?.saved({draft: true, data: response as ScreenPageProps});
    },
  });

  /**
   * Whether the draft the screen is working against is provisional — either it
   * loaded that way, or autosave created one on a canonical element (autosave
   * only ever creates provisional drafts).
   *
   * Declared above the poller because its first poll runs during setup.
   */
  const draftIsProvisional = computed(
    () =>
      props.isProvisionalDraft ||
      (props.draftId === null && autosave.draftId.value !== null)
  );

  const activity = useElementActivity({
    url: props.activityUrl,
    elementType: props.elementType,
    elementId: draftableElementId(),
    // Autosave can create a provisional draft mid-session, and from then on
    // that's the element the screen is editing — so the poll has to ask about
    // it, not the canonical, or its timestamps won't be the ones the autosave
    // response re-baselined against.
    draftId: () => autosave.draftId.value ?? props.draftId,
    siteId: props.siteId,
    isProvisionalDraft: () => draftIsProvisional.value,
    updatedTimestamps: props.updatedTimestamps,
  });

  // Other tabs that reorder these nested elements
  onScopeDispose(
    onBroadcast('reorderNestedElements', (data: any) => {
      const draftId = autosave.draftId.value ?? props.draftId;
      if (
        data.event === 'reorderNestedElements' &&
        data.canonicalId === props.canonicalId &&
        (data.draftId === draftId || (data.isProvisionalDraft && !draftId))
      ) {
        if (slideout) {
          if (
            form.processing ||
            autosave.hasPendingChanges.value ||
            hasUnsavedChanges()
          ) {
            nestedElementsReloadPending = true;
            return;
          }

          void slideout.reload();
        } else {
          router.reload();
        }
      }
    })
  );

  // Applying a draft consumes it, and Inertia preserves this component across
  // the visit, so the server's view of the draft is authoritative afterwards.
  watch(
    () => props.draftId,
    (draftId) => autosave.setDraftId(draftId)
  );

  /**
   * Whether what autosave just returned is being handed to the renderers.
   * Reconciling a layout emits a mutation of its own, but that's the server
   * echoing what it already saved rather than a fresh edit, so it must not
   * re-arm autosave — which would save again, and never settle.
   */
  let applyingSavedPayload = false;

  /**
   * How many reverts are in progress. Discarding a draft replaces the values
   * the renderers are holding, which emits mutations like any other write —
   * but they describe values the user has just thrown away, so they must not
   * arm autosave and recreate the draft the discard deleted.
   *
   * A count rather than a flag: a discard reverts once against the payload the
   * page already has and again when the reload lands, and the two overlap.
   */
  let reverting = 0;

  watch(
    [() => autosave.ui.value, () => autosave.screen.value],
    ([form, screen]) => {
      if (!form && !screen) {
        return;
      }

      // A refresh of a nested UI the save left as a placeholder still stands,
      // as the save's answer doesn't show that UI any newer.
      uiRefreshes.invalidate(form ? reusedScopes(form.nodes) : []);
      applyingSavedPayload = true;

      // The renderers measure the form against the values the save wrote, not
      // the ones the page loaded with — otherwise a value edited back to what
      // it was on load would look unchanged, and never be saved.
      if (form) {
        savedUi.value = withShownUis(form);
        // The nested UIs the save left as placeholders keep their baselines.
        // The payload's values for them can be unsaved ones a refresh rendered.
        rebase(form.values, reusedScopes(form.nodes));
      }

      if (screen) {
        const payload: Partial<ElementEditPayload> = {};
        Object.assign(payload, screen);
        savedScreen.value = payload;

        if (payload.sidebarUi) {
          rebaseSidebar(payload.sidebarUi.values);
        }
      }

      // Released after the flush, so the renderers' pre-flush reconcile — and
      // the mutations it emits — are covered.
      void nextTick(() => (applyingSavedPayload = false));
    },
    {flush: 'sync'}
  );

  // A payload arriving by Inertia visit is the newer of the two; drop what
  // autosave stashed so it stops shadowing it. Keyed on the props object
  // itself, which Inertia replaces on every visit and the slideout store
  // reassigns on every panel load — `props` here is the merged view, so
  // watching that would see the overlay's own writes.
  //
  // The deferred tabs arriving isn't a newer payload: the partial reload that
  // brings them leaves `ui` as it was, and dropping what autosave stashed then
  // would discard edits made while they loaded.
  watch(
    () => pageProps(),
    (current, previous) => {
      if (
        current.ui === previous.ui &&
        current.deferredTabs !== previous.deferredTabs
      ) {
        return;
      }

      uiRefreshes.invalidate();
      draftElementIds.clear();
      savedUi.value = null;
      savedScreen.value = null;
      autosave.clearSaved();
      submitted.value = false;
    }
  );

  // The renderers' change callbacks are the authoritative "content changed"
  // signal, so autosave hangs off them rather than watching the form — and off
  // whether the values actually differ from the server's, not off having been
  // told a control changed.
  function onMutation(
    mutation: UiPayload['values'],
    kind: UiChangeKind = 'discrete'
  ): void {
    const changed = onLayoutMutation(mutation);

    if (!applyingSavedPayload && !reverting && changed) {
      autosave.schedule(kind);
    }
  }

  function onSidebarMutation(
    mutation: UiPayload['values'],
    kind: UiChangeKind = 'discrete'
  ): void {
    const changed = onSidebarFormMutation(mutation);

    // The screen payload carries the sidebar form too, so reconciling it emits
    // mutations here for the same reason the field layout does.
    if (!applyingSavedPayload && !reverting && changed) {
      autosave.schedule(kind);
    }
  }

  function resolveNestedElementId(id: number): number {
    return draftElementIds.get(id) ?? id;
  }

  // A deferred tab can mount after the validation event has fired.
  const invalidElementIds = ref(new Set<number>());
  const nestedOwnerEditor: NestedOwnerEditor = {
    invalidElementIds,
    async prepare(path, initialContext) {
      if (
        props.readOnly ||
        releaseDraftLocked.value ||
        workflowReviewLocked.value ||
        !(nestedOwnerContext(uiPayload.value, path) ?? initialContext)
      ) {
        return null;
      }

      const preparation = Symbol();

      try {
        if (props.canAutosave) {
          visitControls(uiPayload.value?.nodes ?? [], (control) => {
            if (
              control.mode === 'editable' &&
              control.path.every((segment, index) => path[index] === segment) &&
              !pathsMatch(control.deltaGroup, path)
            ) {
              preparingOwnerGroups.set(preparation, control.deltaGroup);
            }
          });

          await autosave.save();
          if (autosave.status.value !== 'saved') {
            return null;
          }
          await nextTick();
        }

        const context =
          nestedOwnerContext(uiPayload.value, path) ?? initialContext;
        if (!context) {
          return null;
        }

        const ownerId = resolveNestedElementId(context.ownerId);
        return {
          ...context,
          ownerId,
          ownerIsDerivative:
            ownerId !== context.ownerId || context.ownerIsDerivative,
          ownerIsInDerivativeTree:
            ownerId !== context.ownerId || context.ownerIsInDerivativeTree,
          requiresDerivative: Boolean(props.canAutosave),
          canonicalId: props.canonicalId,
          draftId: props.draftId,
          isProvisionalDraft: props.isProvisionalDraft,
        };
      } finally {
        preparingOwnerGroups.delete(preparation);
      }
    },
    resolveElementId: resolveNestedElementId,
    refresh: refreshAfterNestedChange,
  };

  useEventListener(
    () => root?.(),
    NESTED_OWNER_EDITOR_REQUEST,
    (event: NestedOwnerEditorRequest) => {
      event.detail.editor = nestedOwnerEditor;
      event.stopPropagation();
    }
  );

  function requestValues(data: object): UiValues {
    return transform?.(data) ?? ({...data} as UiValues);
  }

  /**
   * The form's current values, including the sidebar's, as a save would post
   * them.
   */
  function formValues(): UiValues {
    return {...saveData?.(), ...requestValues(form.data())};
  }

  /**
   * Re-renders the field layout from the server, keeping unsaved values.
   *
   * Resolves with the server's response once it's been applied, or nothing
   * when a newer refresh superseded it. Pass `reuseUis: false` when nested UIs
   * may have changed without their values changing, such as the cards of a
   * nested element saved from its own editor.
   */
  async function refreshUi(
    scope: string[] = uiPayload.value?.scope ?? [],
    {reuseUis = true}: {reuseUis?: boolean} = {}
  ): Promise<UiValues | undefined> {
    const superseded = uiRefreshes.start(scope);
    const rootScope = uiPayload.value?.scope ?? [];
    // Posts only what differs from what the server holds, as autosave does, so
    // the server can send placeholders for the nested UIs the refresh doesn't
    // change.
    const changedValues = renderer.value?.mutation() ?? values.value;
    const {data: response} = await actionClient.post(
      UpdateFieldLayoutController.url(),
      {
        ...saveData?.(),
        ...changedValues,
        ...contextParams(),
        ...(!reuseUis && invalidElementIds.value.size && {prevalidate: true}),
        elementType: props.elementType,
        elementId: props.elementId,
        draftId: autosave.draftId.value ?? props.draftId,
        siteId: props.siteId,
        provisional: draftIsProvisional.value ? 1 : null,
      },
      {
        headers: {
          'X-Craft-Ui-Root-Scope': JSON.stringify(rootScope),
          'X-Craft-Ui-Scope': JSON.stringify(scope),
          ...(reuseUis && canReuseUis(shownUi()) && {[UI_REUSE_HEADER]: '1'}),
        },
      }
    );

    if (superseded()) {
      return;
    }

    if (!response.ui) {
      throw new Error('The Element Editor did not return a UI payload.');
    }

    await appendHeadHtml(response.headHtml);

    if (superseded()) {
      return;
    }

    // A nested scope's payload is only that form; the renderer that asked for
    // it reconciles it into the layout. So does one that lands during a
    // submission: it was rendered from unsaved values, and the renderers take
    // a payload arriving then as what the submission saved.
    if (
      JSON.stringify(scope) === JSON.stringify(rootScope) &&
      !form.processing
    ) {
      applyingSavedPayload = true;
      if (Array.isArray(response.invalidNestedElementIds)) {
        invalidElementIds.value = new Set(response.invalidNestedElementIds);
      }
      savedUi.value = withShownUis(response.ui);
      await nextTick();
      applyingSavedPayload = false;
    }

    if (superseded()) {
      return;
    }

    await appendBodyHtml(response.bodyHtml);

    return response;
  }

  /**
   * Refreshes the field layout for the renderer's reactive controls.
   */
  async function refreshLayout(
    _values: UiValues,
    scope?: string[]
  ): Promise<UiPayload> {
    const response = await refreshUi(scope);

    if (!response) {
      throw new Error('A newer refresh superseded this one.');
    }

    return response.ui as UiPayload;
  }

  // Set for the duration of one submission when an alternate action owns it,
  // so the shared save pipeline (elevated sessions, error handling, the
  // processing flag) is reused rather than reimplemented per action.
  const pendingAction = ref<ElementFormAction | null>(null);
  const pendingRelease = shallowRef<ReleaseOption | null>(null);
  const activityTimelineVersion = ref(0);

  /**
   * The owner draft a nested element's changes are being saved into, when the
   * opener asked for that. Set just before each save; see `prepareNestedOwner`.
   */
  const nestedOwnerId = ref<number | null>(null);

  async function prepareNestedOwner(): Promise<boolean> {
    nestedOwnerId.value = null;

    try {
      const ownerId = await slideout!.instance.prepareNestedOwner!();

      // Element types without drafts (e.g. variants) save in place.
      if (!ownerId || !props.canAutosave) {
        return true;
      }

      // Only a draft of the nested element can be moved into the owner's draft.
      if (autosave.draftId.value === null) {
        await autosave.save();
      }

      if (autosave.draftId.value === null) {
        throw new Error(t('Could not save the nested entry draft.'));
      }

      nestedOwnerId.value = ownerId;

      return true;
    } catch (error) {
      showError(error instanceof Error ? error.message : t('Couldn’t save.'));

      return false;
    }
  }

  const {save: submit} = useSettingsSave(
    form,
    () => ({
      url:
        (nestedOwnerId.value !== null ? props.saveForDerivativeUrl : null) ??
        pendingAction.value?.actionUrl ??
        props.editorActions.primary.actionUrl ??
        (autosave.draftId.value !== null ? props.applyDraftUrl : props.saveUrl),
      method: 'post' as const,
    }),
    {
      keyboardShortcutEnabled: () =>
        Boolean(saveShortcutTarget?.()) || canSaveForShortcut(),
      onSaveShortcut: (event) => {
        const target = saveShortcutTarget?.();

        if (target) {
          target(event);
        } else {
          saveForShortcut(event);
        }
      },
      hasShiftSaveShortcut: () =>
        Boolean(saveShortcutTarget?.()) ||
        props.editorActions.menu.some(
          (item) => item.shortcut && item.shift && !item.disabled
        ),
      transform: (data) => {
        // Identity first, so the form wins where they overlap: the entry type
        // can be changed in the sidebar, and `saveData()` only knows the one
        // the page was rendered with.
        const transformed =
          pendingAction.value?.includeFormData === false
            ? {}
            : {...saveData?.(), ...requestValues(data)};
        // Shared `elements/*` actions need generic identity params: the
        // type-specific ones (an entry's `entryId`) mean nothing there.
        if (autosave.draftId.value !== null) {
          Object.assign(transformed, {
            elementType: props.elementType,
            elementId: draftableElementId(),
            siteId: props.siteId,
          });
          if (autosave.draftId.value !== null) {
            Object.assign(transformed, {draftId: autosave.draftId.value});
            if (draftIsProvisional.value) transformed.provisional = 1;
          }
        }

        Object.assign(transformed, contextParams());
        if (nestedOwnerId.value !== null) {
          Object.assign(transformed, {newOwnerId: nestedOwnerId.value});
        }

        const action = pendingAction.value ?? props.editorActions.primary;
        Object.assign(transformed, action.params);
        if (action.redirect) {
          transformed.redirect = action.redirect;
        } else if (!pendingAction.value && props.standalonePreview) {
          transformed.redirect = props.standalonePreview.redirect;
        }

        return transformed;
      },
      prepare: slideout?.instance.prepareNestedOwner
        ? prepareNestedOwner
        : undefined,
      // Saved into the owner's draft, the nested draft this panel was editing
      // is gone, so there's nothing left to keep editing.
      forceClose: () => nestedOwnerId.value !== null,
      // Applying a provisional draft deletes it, and replaces the nested
      // elements created in it with new ones, so the panel is still showing
      // the draft, with blocks that no longer exist. A save that made a new
      // draft of this element, as saving one under a workflow does, leaves
      // the panel on what the draft was made from, and saving that again
      // would make another draft. The full-page editor goes to the draft.
      reloadKeptOpen: (data) => {
        const saved = data?.element;
        const madeDraft =
          typeof saved?.draftId === 'number' &&
          saved.draftId !== props.draftId &&
          saved.canonicalId === props.canonicalId;

        if (!draftIsProvisional.value && !madeDraft) {
          return false;
        }

        showSavedElement(data);

        return true;
      },
      onError: (data) => {
        pendingRelease.value = null;

        // Only validation errors answer for the payload's; a 403 or 500 doesn't.
        if (data?.errors && Object.keys(data.errors).length) {
          submitted.value = supersedesLoadedErrors();
        }

        if (data?.message) {
          showError(data.message);
        }

        const ids = page
          ? page.flash?.invalidNestedElementIds
          : data?.invalidNestedElementIds;
        if (Array.isArray(ids)) {
          invalidElementIds.value = new Set(ids);
          root?.()?.dispatchEvent(
            new CustomEvent('craft:nested-validation', {
              bubbles: true,
              detail: {ids},
            })
          );
        }

        if (!slideout) {
          // A failed save still writes the draft, so the user's changes aren't
          // lost, which moves its `dateUpdated`; without this the next poll
          // would report our own write as someone else's change.
          activity.rebase(props.updatedTimestamps);
        }
      },
      // A submission supersedes any in-flight draft write, and what the last
      // one reported.
      onBeforeSave: () => {
        uiRefreshes.invalidate();
        autosave.cancel();
        autosave.resetStatus();
        submittedFrom = loadedPayload().ui;
        submissionValidates =
          (pendingAction.value ?? props.editorActions.primary).actionUrl !==
          props.autosaveUrl;
      },
      onSuccess: (data) => {
        invalidElementIds.value.clear();
        draftElementIds.clear();
        // A save that loaded a newer payload has that payload's errors to show.
        submitted.value = supersedesLoadedErrors();
        if (slideout) {
          announceSaved(data);
        }

        autosave.suspend(() => {
          advanceBaseline();
          advanceSidebarBaseline();
        });

        // Anything armed before the submission went out — the keystroke that
        // prompted it — describes values this save has just written, and
        // applying a provisional draft deletes the draft it would write them to.
        autosave.cancel();
        autosave.acknowledgeChanges();

        // The save itself moved the element's `dateUpdated`; without this the
        // next poll would report our own write as someone else's change. A
        // save that redirects lands on another screen, whose props carry no
        // stamps and which has nothing left to poll.
        if (!slideout && props.updatedTimestamps) {
          activity.rebase(props.updatedTimestamps);
        }

        activityTimelineVersion.value++;

        if (pendingRelease.value) {
          const release = pendingRelease.value;
          const finalDraftId = savedDraftId(data);
          pendingRelease.value = null;

          if (finalDraftId !== null) {
            void attachDraft(release, finalDraftId);
          }
        }
      },
    }
  );

  let unmounted = false;
  onBeforeUnmount(() => (unmounted = true));

  /** Whether a save is waiting on an autosave or `beforeSave`, before it submits. */
  const savePending = ref(false);

  function save(options?: FormSaveOptions): void {
    // One save at a time: another Save while this one waits would submit too.
    if (savePending.value) {
      return;
    }

    // A draft write already sent finishes on the server whether or not it's
    // aborted, so the submission waits for it: then it applies the draft that
    // write created, instead of leaving it behind with older values.
    const autosaving = autosave.settle();

    if (!autosaving && !beforeSave) {
      submit(options);

      return;
    }

    // The action owns only the submission it was chosen for, which its caller
    // stops waiting for on the next tick, well before the wait is over.
    const action = pendingAction.value;
    savePending.value = true;

    const ready = autosaving
      ? autosaving.then(() => beforeSave?.() ?? true)
      : beforeSave!();

    void ready
      .then((proceed) => {
        // Nor once the editor is gone, as another submission can take the page
        // away while this one waits.
        if (!proceed || unmounted) {
          return;
        }

        pendingAction.value = action;
        submit(options);
        void nextTick(() => (pendingAction.value = null));
      })
      .finally(() => (savePending.value = false));
  }

  /**
   * Autosaves the edits still waiting to be, and reports whether every edit is
   * saved, so another editor on the page can submit, and reload this one,
   * without losing them.
   */
  async function settleChanges(): Promise<boolean> {
    if (autosave.hasPendingChanges.value) {
      await autosave.save();
    }

    // An edit made while that save was in flight is still waiting for its own,
    // and a submission still in flight would be cancelled by another one.
    return (
      !form.processing &&
      !autosave.hasPendingChanges.value &&
      !hasUnsavedChanges()
    );
  }

  function canSaveForShortcut(): boolean {
    return (
      !props.readOnly &&
      !releaseDraftLocked.value &&
      !workflowReviewLocked.value
    );
  }

  /**
   * Saves as Cmd/Ctrl+S does, when the element can be saved. Cmd/Ctrl +
   * Shift + S submits the Save menu's shortcut action that takes Shift, such
   * as “Save and add another”, as clicking it would.
   */
  function saveForShortcut(event: KeyboardEvent): void {
    if (!canSaveForShortcut()) {
      return;
    }

    const action = event.shiftKey
      ? props.editorActions.menu.find(
          (item) => item.shortcut && item.shift && !item.disabled
        )
      : undefined;

    if (action) {
      submitAction(action);
    } else if (!event.shiftKey) {
      save({redirect: false});
    }
  }

  /**
   * Points the panel at what a save of its provisional draft wrote: the
   * element the draft was applied to, or the draft it was saved as. The
   * provisional draft it was opened for, if it named one, is gone, and a
   * panel opened for just that draft has nothing else to go on.
   */
  function showSavedElement(result: unknown): void {
    const element = (
      result as
        | {
            element?: {
              id?: unknown;
              canonicalId?: unknown;
              draftId?: unknown;
              isProvisionalDraft?: unknown;
            };
          }
        | undefined
    )?.element;
    const positive = (value: unknown) => {
      const number = Number(value);

      return Number.isInteger(number) && number > 0 ? number : null;
    };
    const id = positive(element?.canonicalId) ?? positive(element?.id);
    const draftId = positive(element?.draftId);

    if (!slideout?.instance.href || id === null) {
      return;
    }

    const url = new URL(slideout.instance.href, window.location.href);
    url.searchParams.delete('draftId');
    url.searchParams.delete('provisional');
    url.searchParams.set('elementId', String(id));

    // A panel opened at the element's own edit URL takes the element from
    // the URL's path, and only a draft from its query.
    if (draftId !== null) {
      url.searchParams.set('draftId', String(draftId));

      if (element?.isProvisionalDraft) {
        url.searchParams.set('provisional', '1');
      }
    }

    slideout.instance.href = url.href;
  }

  function savedDraftId(result: unknown): number | null {
    const response = result as
      | {
          props?: {draftId?: unknown; screen?: {draftId?: unknown}};
          draftId?: unknown;
          screen?: {draftId?: unknown};
        }
      | undefined;
    const value =
      response?.props?.draftId ??
      response?.props?.screen?.draftId ??
      response?.draftId ??
      response?.screen?.draftId ??
      props.draftId ??
      autosave.draftId.value;
    const id = Number(value);

    return Number.isInteger(id) && id > 0 ? id : null;
  }

  /**
   * Adds a saved draft to a release and shows it as a release member. In a
   * slideout that's the panel's own request: an Inertia visit would follow the
   * redirect on the page behind it and leave the panel showing the old state.
   */
  async function attachDraft(
    release: ReleaseOption,
    draftId: number
  ): Promise<void> {
    const target = attach({release: release.id});
    const data = {draftId, siteId: props.siteId};

    if (!slideout) {
      router.visit(target, {data});

      return;
    }

    try {
      const {data: response} = await actionClient.post<{
        message?: string;
        redirect?: string;
      }>(target.url, data);

      if (response.message) {
        showNotice(response.message);
      }

      if (response.redirect) {
        slideout.instance.href = response.redirect;
      }

      await slideout.reload();
    } catch (error: any) {
      showError(
        error?.response?.data?.message ?? t('A server error occurred.')
      );
    }
  }

  function addToRelease(release: ReleaseOption): void {
    const savedDraftId = props.draftId ?? autosave.draftId.value;
    const savedAndClean =
      savedDraftId !== null &&
      props.draftIsSaved &&
      !draftIsProvisional.value &&
      (!form.isDirty || !autosave.hasPendingChanges.value);

    if (savedAndClean) {
      void attachDraft(release, savedDraftId);

      return;
    }

    pendingRelease.value = release;
    pendingAction.value =
      props.isProvisionalDraft || props.draftId === null
        ? {
            label: t('Save draft'),
            actionUrl: props.autosaveUrl,
            params: {dropProvisional: 1},
            redirect: null,
          }
        : {
            label: t('Save draft'),
            actionUrl: props.autosaveUrl,
            params: {draftId: savedDraftId},
            redirect: null,
          };

    save({redirect: false});
    void nextTick(() => (pendingAction.value = null));
  }

  /**
   * Submits the edit form under an alternate action — a Save-menu entry or a
   * header button. The action owns the request only until it settles, so the
   * plain Save button reverts to the normal target afterwards.
   */
  function submitAction(action: ElementFormAction): void {
    pendingAction.value = action;

    // `redirect: false` keeps `useSettingsSave` from layering the screen's own
    // redirect on top of the one this action carries.
    save({redirect: false});

    void nextTick(() => (pendingAction.value = null));
  }

  const updatePayload: ElementEditPayloadUpdater = (patch): void => {
    const updatedPayload = typeof patch === 'function' ? patch(props) : patch;

    savedScreen.value = {
      ...savedScreen.value,
      ...updatedPayload,
    };
    activityTimelineVersion.value++;
  };

  /**
   * Re-seeds both renderers from the payload the screen currently holds,
   * dropping the unsaved values on top of it and re-baselining the form.
   *
   * A refresh deliberately merges a server payload *under* the client's
   * unsaved values — the client owns those — so nothing a reload brings can
   * clear them. Only the host knows the user has abandoned them, so it says so
   * explicitly.
   */
  async function revertToLoadedPayload(): Promise<void> {
    draftElementIds.clear();
    reverting++;

    try {
      // A payload that has just arrived has a reconcile queued behind it; let
      // that land first so the reset is the last word on the values.
      await nextTick();
      resetValues();
      resetSidebarValues();
      // …and cover the mutations the reset emits in turn.
      await nextTick();
    } finally {
      reverting--;
      // Anything already on the autosave debounce — the keystroke that
      // triggered all this — describes values that no longer exist.
      autosave.cancel();
      autosave.acknowledgeChanges();
    }
  }

  /**
   * Catches the screen up with a change to one of its nested elements — one
   * created, saved, moved or deleted from inside it, or saved elsewhere.
   *
   * Saving a nested element into this one bumps this one's `dateUpdated`.
   * When that's this screen's own doing, not someone else's edit, the
   * activity poll is re-baselined on what the server now reports rather than
   * left to flag it. A save from elsewhere is left for the poll to report.
   */
  async function refreshAfterNestedChange({
    changedElsewhere = false,
  }: NestedOwnerRefreshOptions = {}): Promise<void> {
    if (changedElsewhere) {
      return refreshForChangesElsewhere();
    }

    const response = await refreshUi(undefined, {reuseUis: false});

    if (!changedElsewhere && response && 'updatedTimestamp' in response) {
      activity.rebase({
        element: (response.updatedTimestamp as number | null) ?? null,
        canonical:
          (response.canonicalUpdatedTimestamp as number | null) ?? null,
      });
    }
  }

  /**
   * The refresh that nested fields asking about the same saves elsewhere
   * share, until it's sent. The fields hear of a save in the same task, and
   * each asks from a microtask of its own, so the end of the turn is waited
   * for.
   */
  let refreshForElsewhere: Promise<void> | null = null;

  function refreshForChangesElsewhere(): Promise<void> {
    refreshForElsewhere ??= new Promise((resolve) => setTimeout(resolve))
      .then(() => {
        refreshForElsewhere = null;
        return refreshUi(undefined, {reuseUis: false});
      })
      .then(() => undefined);

    return refreshForElsewhere;
  }

  /**
   * What a save from inside a panel tells the rest of the CP, since the page
   * behind it isn't reloaded: the confirmation, and Live Preview. Other tabs
   * hear about the save from the server.
   */
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  function announceSaved(data: any): void {
    if (data?.message) {
      showSuccess(data.message, data.notificationSettings);
    }

    refreshPreviews();
  }

  /** Throws away the provisional draft, reverting to the canonical element. */
  async function discardDraft(): Promise<void> {
    if (autosave.draftId.value === null) {
      return;
    }

    uiRefreshes.invalidate();

    // Held for the whole discard, so a mutation emitted while the screen is
    // being torn back down can't schedule a save against the deleted draft.
    reverting++;
    autosave.cancel();

    try {
      const {data} = await actionClient.post(props.discardDraftUrl, {
        ...contextParams(),
        elementType: props.elementType,
        elementId: draftableElementId(),
        siteId: props.siteId,
        draftId: autosave.draftId.value,
        provisional: 1,
      });

      // The opener heard about each autosave, so it shows the draft's changes,
      // such as an index row's “Edited” badge. It refreshes the same way to
      // show the canonical element again.
      slideout?.saved({draft: true, data: data as ScreenPageProps});

      // The draft is gone, so anything autosave stashed about it now describes
      // something that no longer exists — drop it before the reload rather than
      // waiting for the response, or the "unsaved changes" notice it carries
      // goes on shadowing the page props for the length of the round trip.
      savedUi.value = null;
      savedScreen.value = null;
      autosave.clearSaved();
      autosave.resetStatus();
      // The errors were the discarded changes' own.
      form.clearErrors();
      invalidElementIds.value.clear();
      // The draft the autosave pointer names has just been deleted; leaving it
      // set would send the next save at it, and `draftIsProvisional` reads it to
      // decide whether the screen is showing provisional changes.
      autosave.setDraftId(null);
      // Autosave baselined the poller on the draft's `dateUpdated`, but polls
      // now describe the canonical element. Stop comparing the element stamp
      // until the reload below hands over the canonical one, or the next poll
      // reports the discard as someone else's change.
      activity.rebase({
        element: null,
        canonical: props.updatedTimestamps.canonical,
      });
      // A provisional draft's preview token names the canonical element, so
      // the token survives the discard and Live Preview has no other reason to
      // reload the discarded changes away.
      refreshPreviews();

      // Revert against the payload the page already holds, so the fields go
      // back the moment the draft is deleted rather than a round trip later —
      // and so the form is clean before the reload, which is what keeps the
      // unsaved-changes guard from prompting on the way out.
      await revertToLoadedPayload();

      // Then re-render from the canonical element rather than patching state
      // here — a screen that *loaded* as a provisional draft only gets the
      // canonical values from the server. In a panel that's the panel's own
      // request: an Inertia visit would reload the page behind it and leave the
      // discarded draft on screen.
      if (slideout) {
        await slideout.reload();
        await revertToLoadedPayload();
        activity.rebase(props.updatedTimestamps);
      } else {
        // Not awaited: `router.reload()` doesn't resolve, and the visit's own
        // callbacks are the only way to know the payload has landed.
        router.reload({
          onFinish: () => {
            void revertToLoadedPayload();
            activity.rebase(props.updatedTimestamps);
          },
        });
      }
    } finally {
      reverting--;
    }
  }

  // Both the field layout and the sidebar feed the same Inertia form, so its
  // own dirty state covers the whole screen.
  //
  // When autosave is running, edits are already safe in a provisional draft, so
  // only warn if it hasn't caught up — mid-save, or after a failed write.
  function hasUnsavedChanges(): boolean {
    if (form.processing || !form.isDirty) {
      return false;
    }

    return !props.canAutosave || autosave.status.value !== 'saved';
  }

  if (slideout) {
    watch(
      [
        () => form.processing,
        () => form.isDirty,
        autosave.status,
        autosave.hasPendingChanges,
      ],
      () => {
        if (
          nestedElementsReloadPending &&
          !form.processing &&
          !autosave.hasPendingChanges.value &&
          !hasUnsavedChanges()
        ) {
          nestedElementsReloadPending = false;
          void slideout.reload();
        }
      }
    );
  }

  // Only on a full page. A panel's unsaved changes are the slideout store's to
  // guard — it prompts on close and on being replaced — and these would fire on
  // the base page's own navigation, including the reload that follows a
  // successful save from inside the panel.
  if (!slideout) {
    useEventListener(window, 'beforeunload', (event) => {
      if (hasUnsavedChanges()) {
        event.preventDefault();
      }
    });

    const removeNavigationGuard = router.on('before', (event) => {
      const visit = event.detail.visit;

      if (
        visit.method === 'get' &&
        !visit.prefetch &&
        hasUnsavedChanges() &&
        // The visit goes ahead unless this handler cancels it synchronously,
        // so this can't wait for an in-page dialog.
        !window.confirm(t('Any changes will be lost if you leave this page.'))
      ) {
        event.preventDefault();
      }
    });

    onBeforeUnmount(removeNavigationGuard);
  }

  onBeforeUnmount(() => uiRefreshes.invalidate());
  onBeforeUnmount(autosave.cancel);

  return {
    activity,
    activityTimelineVersion,
    autosave,
    addToRelease,
    discardDraft,
    submitAction,
    errorPaths,
    errors,
    form,
    uiPayload,
    onMutation,
    onSidebarMutation,
    props,
    renderer,
    nestedOwnerEditor,
    refreshUi,
    saveForShortcut,
    settleChanges,
    savePending: readonly(savePending),
    refreshLayout,
    formValues,
    save,
    sidebarErrors,
    sidebarPayload,
    sidebarRenderer,
    fieldErrors,
    sidebarFieldErrors,
    releaseDraftLocked,
    startEditingDraft,
    updatePayload,
    values,
    workflowReviewLocked,
  };
}
