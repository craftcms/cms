<script setup lang="ts">
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/icon/icon';
  import '@craftcms/ui/components/pane/pane';
  import '@craftcms/ui/components/select/select';
  import '@craftcms/ui/components/tooltip/tooltip';
  import CraftSwitch from '@craftcms/ui/components/switch/switch';
  import {actionClient, ButtonVariant} from '@craftcms/ui';
  import {t} from '@craftcms/ui/utilities/translate';
  import {router} from '@inertiajs/vue3';
  import {useEventListener} from '@vueuse/core';
  import {
    computed,
    inject,
    onBeforeUnmount,
    ref,
    useId,
    useTemplateRef,
  } from 'vue';
  import {destroyForSite} from '@/actions/CraftCms/Cms/Http/Controllers/Elements/DeleteElementController';
  import {useSlideout} from '@/common/slideouts/useSlideout';
  import type {ActionItems} from '@/common/types';
  import type {UiControlPayload} from './types';
  import {FieldActionItems, inputName} from './runtime';
  import {showError} from '@/modules/messages/messages';
  import CpButtonLink from '@/common/components/CpButtonLink.vue';

  type Site = {
    id: number;
    name: string;
    url: string | null;
    current: boolean;
    removable: boolean;
    /** The Compare screen for this site's version and the current site's. */
    compareUrl?: string | null;
  };

  type AdditionalSite = {
    id: number;
    name: string;
    enabledByDefault: boolean;
  };

  type ElementSitesProps = {
    sites: Site[];
    additionalSites: AdditionalSite[];
    withStatuses: boolean;
    deleteParams: {elementId: number; draftId: number | null} | null;
  };

  type Statuses = Record<string, boolean>;

  const props = defineProps<{
    control: UiControlPayload<ElementSitesProps>;
    value: unknown;
    label?: string;
    editable: boolean;
    invalid: boolean;
    required: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'update:value', value: Statuses, kind: 'discrete'): void;
  }>();

  const slideout = useSlideout();
  const idPrefix = `element-sites-${useId()}`;
  const expanded = ref(false);
  const root = useTemplateRef<HTMLElement>('root');
  const deleting = ref<number | null>(null);

  const statuses = computed<Statuses>(() =>
    props.value &&
    typeof props.value === 'object' &&
    !Array.isArray(props.value)
      ? (props.value as Statuses)
      : {}
  );
  const name = computed(() => inputName(props.control.path));

  const currentSites = computed(() =>
    props.control.props.sites.filter((site) => site.current)
  );
  const otherSites = computed(() =>
    props.control.props.sites.filter((site) => !site.current)
  );

  const orderedSites = computed(() => [
    ...currentSites.value,
    ...otherSites.value,
  ]);

  // If there are more than 10 sites, list the other sites within a disclosure
  const collapsible = computed(() => orderedSites.value.length > 10);
  // Like craft-disclosure's invoker: down while open, toward the end of the line while closed
  const toggleIcon = computed(() => {
    if (expanded.value) {
      return 'chevron-down';
    }

    return root.value && getComputedStyle(root.value).direction === 'rtl'
      ? 'chevron-left'
      : 'chevron-right';
  });
  const toggleLabel = computed(() =>
    t('{num, number} other {num, plural, =1{site} other{sites}}', {
      num: otherSites.value.length,
    })
  );

  // Sites that have been added here, but not saved yet
  const addedSites = computed(() =>
    props.control.props.additionalSites.filter((site) =>
      Object.hasOwn(statuses.value, String(site.id))
    )
  );
  const addableSites = computed(() =>
    props.control.props.additionalSites.filter(
      (site) => !Object.hasOwn(statuses.value, String(site.id))
    )
  );

  /**
   * The field's “Enable for all sites” and “Disable for all sites” actions
   * (see `HasControlPanelUI::sitesNodes()`) fire this event.
   */
  const SET_STATUSES_EVENT = 'craft:set-element-site-statuses';

  // The sites listed with a status switch
  const statusSiteIds = computed(() =>
    props.control.props.withStatuses
      ? [...orderedSites.value, ...addedSites.value].map((site) => site.id)
      : []
  );

  /** Whether the item is one of the status actions, and which one. */
  function statusActionEnables(item: ActionItems[number]): boolean | null {
    const action = (item as {action?: unknown}).action as
      | {name?: string; detail?: {enabled?: unknown}}
      | undefined;

    return action?.name === SET_STATUSES_EVENT
      ? action.detail?.enabled === true
      : null;
  }

  // Shows the status actions once there are 2+ sites, and disables the ones
  // that wouldn't change anything
  const fieldActionItems = inject(FieldActionItems, undefined);
  if (fieldActionItems) {
    fieldActionItems.value = (items) =>
      items.map((item) => {
        const enables = statusActionEnables(item);

        if (enables === null) {
          return item;
        }

        const siteIds = statusSiteIds.value;
        const onCount = siteIds.filter((id) => statuses.value[id]).length;

        return {
          ...item,
          hidden: !props.editable || siteIds.length < 2,
          disabled: enables ? onCount === siteIds.length : onCount === 0,
        };
      }) as ActionItems;
  }
  onBeforeUnmount(() => {
    if (fieldActionItems) {
      fieldActionItems.value = undefined;
    }
  });

  useEventListener(window, SET_STATUSES_EVENT, (event: Event) => {
    const detail = (
      event as CustomEvent<{enabled?: unknown; trigger?: unknown}>
    ).detail;
    const field = root.value?.closest('craft-field');

    if (
      !props.editable ||
      !field ||
      !(detail?.trigger instanceof HTMLElement) ||
      detail.trigger.closest('craft-field') !== field
    ) {
      return;
    }

    const enabled = detail.enabled === true;
    emit(
      'update:value',
      {
        ...statuses.value,
        ...Object.fromEntries(statusSiteIds.value.map((id) => [id, enabled])),
      },
      'discrete'
    );
  });

  function rowId(site: {id: number}): string {
    return `${idPrefix}-${site.id}`;
  }

  function nameId(site: {id: number}): string {
    return `${rowId(site)}-name`;
  }

  function setStatus(siteId: number, enabled: boolean): void {
    emit('update:value', {...statuses.value, [siteId]: enabled}, 'discrete');
  }

  function removeStatus(siteId: number): void {
    const value = {...statuses.value};
    delete value[siteId];
    emit('update:value', value, 'discrete');
  }

  function onStatusChanged(siteId: number, event: Event): void {
    if (!(event.currentTarget instanceof CraftSwitch)) {
      throw new TypeError('Expected a switch event target.');
    }

    setStatus(siteId, event.currentTarget.checked);
  }

  function addSite(event: Event): void {
    const select = event.target as HTMLSelectElement;
    const site = addableSites.value.find(
      (site) => String(site.id) === select.value
    );
    select.value = '';

    if (site) {
      setStatus(
        site.id,
        props.control.props.withStatuses ? site.enabledByDefault : true
      );
    }
  }

  function switchSite(event: MouseEvent, site: Site): void {
    if (
      !site.url ||
      event.altKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey ||
      event.button !== 0
    ) {
      return;
    }

    event.preventDefault();

    if (slideout) {
      slideout.instance.href = site.url;
      void slideout.reload();
    } else {
      // Keep the same details panel open (the page mirrors it in the URL hash)
      router.visit(site.url + window.location.hash);
    }
  }

  async function deleteSite(site: Site): Promise<void> {
    const params = props.control.props.deleteParams;

    if (!params) {
      return;
    }

    deleting.value = site.id;

    try {
      await actionClient.post(destroyForSite.url(), {
        elementId: params.elementId,
        siteId: site.id,
        ...(params.draftId ? {draftId: params.draftId} : {}),
      });
    } catch (error: any) {
      deleting.value = null;
      showError(
        error?.response?.data?.message ?? t('A server error occurred.')
      );
      return;
    }

    removeStatus(site.id);

    if (slideout) {
      await slideout.reload();
    } else {
      router.reload();
    }

    deleting.value = null;
  }
</script>

<template>
  <craft-pane class="element-sites-pane" appearance="outline" padding="sm">
    <div
      ref="root"
      class="element-sites"
      :aria-invalid="invalid ? 'true' : undefined"
    >
      <template v-for="site in orderedSites" :key="site.id">
        <div
          v-if="collapsible && site.id === otherSites[0]?.id"
          class="element-sites__toggle"
        >
          <craft-button
            type="button"
            variant="plain"
            size="small"
            flush="inline"
            :icon="toggleIcon"
            icon-position="suffix"
            :aria-expanded="expanded ? 'true' : 'false'"
            :aria-controls="otherSites.map(rowId).join(' ')"
            @click="expanded = !expanded"
            >{{ toggleLabel }}</craft-button
          >
        </div>
        <div
          v-show="site.current || !collapsible || expanded"
          :id="rowId(site)"
          class="element-sites__site"
        >
          <span class="element-sites__name">
            <craft-icon
              v-if="site.current"
              name="check"
              class="element-sites__check"
            ></craft-icon>
            <span :id="nameId(site)">
              <a
                v-if="site.url"
                :href="site.url"
                @click="switchSite($event, site)"
                >{{ site.name }}</a
              >
              <template v-else>{{ site.name }}</template>
            </span>
            <span v-if="site.current" class="sr-only"
              >, {{ t('selected') }}</span
            >
          </span>
          <craft-button
            v-if="editable && site.removable"
            type="button"
            icon="xmark"
            variant="plain"
            size="small"
            :flush="
              control.props.withStatuses || site.compareUrl
                ? undefined
                : 'inline-end'
            "
            :aria-label="t('Remove {name}', {name: site.name})"
            .loading="deleting === site.id"
            @click="deleteSite(site)"
          ></craft-button>
          <template v-if="site.compareUrl">
            <CpButtonLink
              :id="`${rowId(site)}-compare`"
              :href="site.compareUrl"
              icon=""
              size="small"
              :flush="control.props.withStatuses ? undefined : 'inline-end'"
              :variant="ButtonVariant.Plain"
            >
              <craft-icon
                name="code-compare"
                class="element-sites__compare"
                :label="`${t('Compare changes')} ${site.name}`"
              ></craft-icon>
            </CpButtonLink>
            <craft-tooltip :for="`${rowId(site)}-compare`">{{
              t('Compare changes')
            }}</craft-tooltip>
          </template>
          <craft-switch
            v-if="control.props.withStatuses"
            :name="editable ? `${name}[${site.id}]` : ''"
            .checked="Boolean(statuses[site.id])"
            size="small"
            :labelled-by="nameId(site)"
            .disabled="!editable"
            @change="onStatusChanged(site.id, $event)"
          ></craft-switch>
        </div>
      </template>

      <div
        v-for="site in addedSites"
        :id="rowId(site)"
        :key="site.id"
        class="element-sites__site"
      >
        <span class="element-sites__name">
          <span :id="nameId(site)">{{ site.name }}</span>
        </span>
        <craft-button
          type="button"
          icon="xmark"
          variant="plain"
          size="small"
          :flush="control.props.withStatuses ? undefined : 'inline-end'"
          :aria-label="t('Remove {name}', {name: site.name})"
          @click="removeStatus(site.id)"
        ></craft-button>
        <craft-switch
          v-if="control.props.withStatuses"
          :name="`${name}[${site.id}]`"
          .checked="Boolean(statuses[site.id])"
          size="small"
          :labelled-by="nameId(site)"
          @change="onStatusChanged(site.id, $event)"
        ></craft-switch>
      </div>

      <craft-select
        v-if="editable && addableSites.length"
        class="element-sites__add"
        label-sr-only
      >
        <span slot="label">{{ t('Add a site…') }}</span>
        <select slot="input" @change="addSite">
          <option value="">{{ t('Add a site…') }}</option>
          <option
            v-for="site in addableSites"
            :key="site.id"
            :value="String(site.id)"
          >
            {{ site.name }}
          </option>
        </select>
      </craft-select>
    </div>
  </craft-pane>
</template>

<style scoped>
  .element-sites-pane {
    --c-pane-background: transparent;
  }

  .element-sites {
    --element-sites-indent: 1.25rem;

    display: flex;
    flex-direction: column;
    gap: var(--c-spacing-xs, 0.25rem);
  }

  .element-sites__site {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-xs, 0.25rem);
    min-block-size: 1.75rem;
    padding-inline-end: var(--c-spacing-xs, 0.25rem);
  }

  .element-sites__name {
    position: relative;
    flex-grow: 1;
    padding-inline-start: var(--element-sites-indent);
  }

  .element-sites__compare {
    color: var(--c-field-modified-indicator);
  }

  .element-sites__check {
    position: absolute;
    inset-inline-start: 0;
    inset-block-start: 50%;
    translate: 0 -50%;
    font-size: 0.75rem;
  }

  .element-sites__toggle {
    display: flex;
    padding-inline-start: var(--element-sites-indent);
  }

  .element-sites__add {
    --c-input-fill: transparent;
    --c-input-border-color: transparent;
    --c-input-shadow: none;
    --c-focus-outline-offset: calc(var(--c-focus-outline-width) * -1);

    margin-block-start: var(--c-spacing-xs, 0.25rem);
  }

  .element-sites__add select {
    padding-inline-start: calc(
      var(--element-sites-indent) - var(--c-input-border-width, 1px)
    );
  }

  @media (hover: hover) {
    .element-sites__add:hover {
      --c-input-fill: color-mix(
        in oklab,
        var(--c-color-neutral-fill-quiet),
        var(--c-color-mix-hover)
      );
    }
  }
</style>
