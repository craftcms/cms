<script setup lang="ts">
  import {computed} from 'vue';
  import {
    capitalize,
    colors,
    statusFill,
    statusShape,
    statusVariant,
    variants,
  } from '@craftcms/ui';

  type Color = string | {value: string};

  const props = withDefaults(
    defineProps<{
      label?: string;
      value: string | number;
      mode?: 'badge' | 'inline';
      color?: Color;
    }>(),
    {mode: 'inline'}
  );

  /**
   * What the dot is filled with, as `craft-indicator` takes it: a status, a
   * variant or palette color name, or any CSS value. An empty value is “all”,
   * which gets the gradient. Null for a value it can't color, so the
   * indicator keeps its own fill.
   */
  const fill = computed((): string | null => {
    if (props.color) {
      return typeof props.color === 'string' ? props.color : props.color.value;
    }

    const value = props.value.toString();

    if (!value) {
      return 'linear-gradient(60deg, var(--c-color-blue-fill-loud), var(--c-color-red-fill-loud)) border-box';
    }

    if (value === 'red') {
      return 'danger';
    }

    return (
      statusFill(value) ??
      ([...variants, ...colors] as string[]).find((name) => name === value) ??
      null
    );
  });

  /** The badge's tint: the variant a status shares its colors with. */
  const tint = computed(() =>
    fill.value ? (statusVariant(fill.value) ?? fill.value) : undefined
  );

  const computedLabel = computed(
    () => props.label ?? capitalize(props.value.toString())
  );
</script>

<template>
  <div
    :data-color="mode === 'badge' ? tint : undefined"
    :class="{
      'inline-flex border items-center': true,
      'gap-2 border-transparent': mode === 'inline',
      'bg-fill-quiet border-[var(--c-color-border-quiet)]': mode === 'badge',
      'gap-1 px-1.5 py-0.5 rounded-full text-xs': mode === 'badge',
    }"
  >
    <craft-indicator
      v-bind="fill ? {fill} : {}"
      :shape="statusShape(value.toString())"
    ></craft-indicator>
    {{ computedLabel }}
  </div>
</template>

<style scoped lang="scss"></style>
