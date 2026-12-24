<script setup lang="ts">
  import {ref} from 'vue';
  import WidgetManager from '@/modules/dashboard/WidgetManager.vue';
  import type {DashboardWidget} from '@/modules/dashboard/types';

  /** Just what the widget settings read; nothing here is saved. */
  const widgets = ref(
    [
      {id: 1, name: 'Recent Entries', colspan: 1, color: null},
      {id: 2, name: 'Drafts', colspan: 2, color: 'blue'},
      {id: 3, name: 'Craft Support', colspan: 1, color: null},
      {id: 4, name: 'Updates', colspan: 1, color: 'green'},
    ].map(
      (widget) =>
        ({...widget, title: null, maxColspan: 3}) as unknown as DashboardWidget
    )
  );

  const colors = ['red', 'blue', 'green'] as CraftCms.Cms.Shared.Enums.Color[];

  function reorder(from: number, to: number) {
    const [widget] = widgets.value.splice(from, 1);
    widgets.value.splice(to, 0, widget!);
  }
</script>

<template>
  <div class="flex items-center gap-sm">
    <WidgetManager
      :widgets="widgets"
      :columns="3"
      :busy="false"
      :colors="colors"
      @reorder="reorder"
      @remove="(widget) => widgets.splice(widgets.indexOf(widget), 1)"
    />
    <span>Open the widget settings to reorder them.</span>
  </div>
</template>
