<script setup lang="ts">
  import {computed, ref} from 'vue';
  import CustomSourceList from '@/modules/elements/index/components/customize-sources/CustomSourceList.vue';

  type Page = {name: string; icon: string};
  type Source = {key: string; label: string; page: string};

  const pages = ref<Page[]>([
    {name: 'Content', icon: 'newspaper'},
    {name: 'Archive', icon: 'box-archive'},
  ]);
  const sources = ref<Source[]>([
    {key: 'all', label: 'All entries', page: 'Content'},
    {key: 'news', label: 'News', page: 'Content'},
    {key: 'pages', label: 'Pages', page: 'Content'},
    {key: 'events', label: 'Events', page: 'Content'},
    {key: 'old-news', label: 'Old news', page: 'Archive'},
  ]);
  const selectedPage = ref('Content');

  const visibleSources = computed(() =>
    sources.value.filter((source) => source.page === selectedPage.value)
  );

  function move<T>(items: T[], from: number, to: number): void {
    const [item] = items.splice(from, 1);
    items.splice(to, 0, item!);
  }

  function reorderSources(from: number, to: number): void {
    const visible = visibleSources.value;
    const indexes = visible.map((source) => sources.value.indexOf(source));
    move(sources.value, indexes[from]!, indexes[to]!);
  }

  function moveToPage(key: string, page: string): void {
    const source = sources.value.find((source) => source.key === key);
    if (source) source.page = page;
  }
</script>

<template>
  <div class="grid grid-cols-2 gap-lg max-w-[40rem]">
    <CustomSourceList
      :items="pages"
      :item-id="(page) => page.name"
      :label="(page) => page.name"
      :icon="(page) => page.icon"
      :selected="selectedPage"
      accepts="source"
      :can-drop-into="(page) => page.name !== selectedPage"
      @select="(name) => (selectedPage = name)"
      @reorder="(from, to) => move(pages, from, to)"
      @drop-into="(page, key) => moveToPage(key, page)"
    />
    <CustomSourceList
      :items="visibleSources"
      :item-id="(source) => source.key"
      :label="(source) => source.label"
      :moves="
        () =>
          pages
            .filter((page) => page.name !== selectedPage)
            .map((page) => ({
              value: page.name,
              label: `Move to ${page.name}`,
              icon: page.icon,
            }))
      "
      drag-type="source"
      @reorder="reorderSources"
      @move-to="moveToPage"
    />
  </div>
</template>
