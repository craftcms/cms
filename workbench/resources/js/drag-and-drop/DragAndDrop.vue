<script setup lang="ts">
  import CpContainer from '@/common/components/CpContainer.vue';
  import DynamicHtmlRenderer from '@/common/components/DynamicHtmlRenderer.vue';
  import UiRenderer from '@/modules/ui/UiRenderer.vue';
  import type {UiPayload} from '@/modules/ui/types';
  import CustomSourcesDemo from './CustomSourcesDemo.vue';
  import StressDemo from './StressDemo.vue';
  import WidgetsDemo from './WidgetsDemo.vue';

  type Example = {
    title: string;
    description: string;
    /** The drag implementation the example runs on. */
    engine: string;
    /** Whether it has a `craft-reorder-button`, which keyboard moves go through. */
    reorderButton: boolean;
    payload?: UiPayload;
    html?: string;
    demo?: 'custom-sources' | 'widgets' | 'stress';
    /** For an example that only works on its real page. */
    url?: string;
  };

  defineProps<{
    groups: Record<string, Example[]>;
  }>();

  const demos = {
    'custom-sources': CustomSourcesDemo,
    widgets: WidgetsDemo,
    stress: StressDemo,
  };
</script>

<template>
  <CpContainer>
    <p class="mb-xl max-w-[70ch]">
      Every drag-and-drop experience in the control panel. They should all pick
      up, show where they'll land, and move from the keyboard the same way. Each
      one names the implementation it runs on.
    </p>

    <section v-for="(examples, group) in groups" :key="group" class="mb-xl">
      <h2 class="cp-h2 mb-md">{{ group }}</h2>

      <article
        v-for="example in examples"
        :key="example.title"
        class="mb-xl"
        :data-dnd-example="example.title"
      >
        <h3 class="cp-h3">{{ example.title }}</h3>
        <p class="text-sm mb-sm">{{ example.description }}</p>
        <ul class="flex flex-wrap gap-sm mb-md p-0 list-none">
          <li>
            <craft-chip size="small">{{ example.engine }}</craft-chip>
          </li>
          <li>
            <craft-chip size="small">
              {{
                example.reorderButton
                  ? 'Reorder button'
                  : 'No reorder button (no keyboard moves)'
              }}
            </craft-chip>
          </li>
        </ul>

        <form v-if="example.payload" class="pane" @submit.prevent>
          <UiRenderer :payload="example.payload" />
        </form>
        <div v-else-if="example.html" class="pane">
          <DynamicHtmlRenderer :html="example.html" />
        </div>
        <div v-else-if="example.demo" class="pane">
          <component :is="demos[example.demo]" />
        </div>
        <p v-else-if="example.url" class="pane">
          <a :href="example.url">Open in the control panel</a>
        </p>
      </article>
    </section>
  </CpContainer>
</template>
