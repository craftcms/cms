<script setup lang="ts">
  import {DeletionBlockersModal} from '@/modules/deletion-blockers-modal/deletion-blockers-modal';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import {useInertiaReorder} from '@/common/composables/useInertiaReorder';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import type {RouteIndexData} from './types';
  import {
    create,
    destroy,
    edit,
    reorder,
  } from '@actions/Settings/RoutesController';
  import {router} from '@inertiajs/vue3';
  import {t} from '@craftcms/ui';
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import CpLink from '@/common/components/CpLink.vue';
  import CpButtonLink from '@/common/components/CpButtonLink.vue';

  const props = defineProps<{
    title: string;
    routes: Array<RouteIndexData>;
    isMultiSite: boolean;
    readOnly?: boolean;
  }>();

  const handleReorder = useInertiaReorder({
    url: reorder(),
    prop: 'routes',
    key: 'uid',
    param: 'routeUids',
  });

  const {setItemRef, setHandleRef, getDragState, getDropState, getRowPosition} =
    useReorderableItems({
      getItemIds: () => props.routes.map((route) => route.uid),
      enabled: () => !props.readOnly && props.routes.length > 1,
      onReorder: handleReorder,
    });

  function routeDropEdge(routeUid: string): Edge | null {
    const state = getDropState(routeUid);

    return state.type === 'is-over' ? state.closestEdge : null;
  }

  async function deleteRoute(route: RouteIndexData) {
    const result = await DeletionBlockersModal.confirm('route', route.uid);
    if (
      !result ||
      (result === true &&
        !(await confirmInDialog({
          label: t('Delete route'),
          message: t('Are you sure you want to delete this route?'),
          confirmLabel: t('Delete'),
        })))
    ) {
      return;
    }

    router
      .optimistic<{routes: Array<RouteIndexData>}>(({routes}) => ({
        routes: routes.filter(({uid}) => uid !== route.uid),
      }))
      .delete(destroy({uid: route.uid}));
  }

  useAppLayout({title: props.title});
</script>

<template>
  <LayoutSlot name="content-actions">
    <CpButtonLink
      v-if="!readOnly"
      :href="create()"
      variant="primary"
      icon="plus"
    >
      {{ t('New route') }}
    </CpButtonLink>
  </LayoutSlot>

  <div v-if="routes.length === 0" class="empty-routes">
    <CpContainer>
      <craft-empty :label="t('No routes exist yet.')" class="rounded">
        <CpButtonLink
          v-if="!readOnly"
          :href="create()"
          variant="primary"
          icon="plus"
        >
          {{ t('New route') }}
        </CpButtonLink>
      </craft-empty>
    </CpContainer>
  </div>

  <CpContainer v-else>
    <div class="routes-list">
      <div
        v-for="(route, index) in routes"
        :key="route.uid"
        :ref="(el) => setItemRef(el, route.uid)"
        :class="{
          route: true,
          'route--readonly': readOnly,
          'route--dragging':
            !readOnly && getDragState(route.uid).type === 'is-dragging',
        }"
      >
        <div v-if="isMultiSite" class="route__site">
          <div class="route-site">
            {{ route.siteName }}
          </div>
        </div>

        <CpLink :href="edit({uid: route.uid})" class="route__parts" block>
          <div>
            <span
              v-if="route.uriDisplayHtml"
              v-html="route.uriDisplayHtml"
            ></span>
            <craft-icon v-else name="home" :label="t('Home')"></craft-icon>
          </div>
        </CpLink>

        <div class="route__icon">
          <craft-icon name="arrow-right" :label="t('Resolves to')"></craft-icon>
        </div>

        <div class="route__template">
          <craft-icon
            :name="route.route ? 'code' : 'template'"
            :label="route.route ? t('Controller action') : t('Template')"
          ></craft-icon>
          <span>{{ route.route ?? route.template }}</span>
        </div>

        <div class="route__actions" v-if="!readOnly" @click.stop>
          <CpButtonLink
            variant="plain"
            size="small"
            :href="edit({uid: route.uid})"
          >
            <craft-icon name="pencil" :label="t('Edit')"></craft-icon>
          </CpButtonLink>
          <craft-reorder-button
            :ref="(el: any) => setHandleRef(el, route.uid)"
            :position="getRowPosition(index)"
            @craft-reorder="
              (e: CustomEvent<{direction: 'up' | 'down'}>) =>
                handleReorder(
                  index,
                  e.detail.direction === 'up' ? index - 1 : index + 1
                )
            "
          ></craft-reorder-button>
          <craft-button
            @click="deleteRoute(route)"
            variant="danger-plain"
            size="small"
            icon
          >
            <craft-icon name="trash" :label="t('Delete')"></craft-icon>
          </craft-button>
        </div>

        <DropIndicator contained :edge="routeDropEdge(route.uid)" />
      </div>
    </div>
  </CpContainer>
</template>

<style scoped lang="css">
  .routes-list {
    display: grid;
    grid-template-areas: 'site parts icon template actions';
    grid-template-columns: auto auto auto 1fr auto;
    gap: var(--c-spacing-sm) 0;
  }

  .route {
    grid-column: 1 / -1;
    display: grid;
    align-items: center;
    border: 1px solid var(--c-color-border-quiet);
    border-radius: var(--c-radius-md);
    position: relative;
    padding-block: var(--c-spacing-sm);
    padding-inline: var(--c-spacing-md);
    background: var(--c-surface-raised);
    grid-template-columns: subgrid;
  }

  .route--readonly {
    cursor: pointer;
    opacity: 0.75;
  }

  .route--dragging {
    opacity: 0.45;
  }

  .route-site {
    background: var(--c-color-neutral-fill-quiet);
    border-radius: var(--c-radius-sm);
    box-shadow: inset 0 0 0 1px var(--c-color-neutral-border-quiet);
    color: var(--c-text-quiet);
    display: inline-flex;
    font-size: var(--c-text-sm);
    padding-block: 0.125rem;
    padding-inline: 0.35rem;
    white-space: nowrap;
  }

  .route__site {
    grid-area: site;
    padding-inline-end: var(--c-spacing-md);
  }

  .route__icon {
    grid-area: icon;
    padding-inline: var(--c-spacing-md);
  }

  .route__parts {
    align-items: center;
    display: block;
    grid-area: parts;
    word-break: break-word;
    padding-inline-end: var(--c-spacing-md);
  }

  .route__parts ::v-deep(.token) {
    align-items: center;
    background: color-mix(currentColor, transparent 90%);
    border: 1px solid transparent;
    border-radius: var(--c-radius-sm);
    color: currentColor;
    display: inline-flex;
    font-family: var(--c-font-mono);
    font-size: var(--c-text-sm);
    padding-block: 0;
    padding-inline: 0.25em;
  }

  .route__template {
    color: var(--c-text-quiet);
    font-family: var(--c-font-mono);
    font-size: var(--c-text-sm);
    grid-area: template;
    padding-inline-end: var(--c-spacing-md);
  }

  .route__template span {
    overflow-wrap: anywhere;
  }

  .route__actions {
    align-items: center;
    display: flex;
    gap: var(--c-spacing-xs);
    grid-area: actions;
  }

  @media (width < var(--breakpoint-md)) {
    .route {
      grid-template-areas: 'site actions' 'parts parts' 'template template';
      grid-template-columns: repeat(2, 1fr);
      gap: var(--c-spacing-sm) 0;
    }

    .route__icon {
      display: none;
    }

    .route__actions {
      justify-self: end;
    }
  }
</style>
