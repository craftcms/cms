<script setup lang="ts">
  import {computed} from 'vue';
  import {getCpUrl, showError, showSuccess} from '@craftcms/cp';
  import CpContainer from '@/common/components/CpContainer.vue';

  interface Row {
    label: string;
    context: string;
    file: string;
    href?: string;
    demo?: string;
    icon: string | null;
    resolved: string | null;
    line: number | null;
    via?: string;
    problem?: string;
    drawIcon: string | null;
    shot: string | null;
  }

  interface Group {
    heading: string;
    expect: string;
    expectIcon: string;
    note?: string;
    rows: Row[];
  }

  const props = defineProps<{
    concept: string;
    summary: string;
    demos: string[];
    groups: Group[];
  }>();

  const has = (demo: string) => props.demos.includes(demo);

  const mismatches = computed(() =>
    props.groups.reduce(
      (n, group) => n + group.rows.filter((row) => !matches(row, group)).length,
      0
    )
  );

  function matches(row: Row, group: Group) {
    return row.resolved === group.expect && !row.problem;
  }

  type LegacyCp = Record<
    'displaySuccess' | 'displayError',
    (message: string) => void
  >;
  const legacyCp = () =>
    (window as unknown as {Craft: {cp: LegacyCp}}).Craft.cp;
</script>

<template>
  <CpContainer>
    <div class="grid gap-lg">
      <craft-pane appearance="raised">
        <div class="grid gap-md">
          <p>{{ summary }}</p>
          <p class="text-sm text-(--c-text-quiet)">
            Icons are read from source on each load. Rows whose icon doesn’t
            match their group are highlighted.
            <strong>{{ mismatches }}</strong>
            {{ mismatches === 1 ? 'row doesn’t' : 'rows don’t' }} match.
          </p>

          <div class="flex flex-wrap items-center gap-sm">
            <craft-button
              v-if="has('flash')"
              :href="getCpUrl('workbench/icon-audit/flash/success')"
              >Server flash</craft-button
            >
            <craft-button
              v-if="has('show-success')"
              type="button"
              @click="showSuccess('Saved. (showSuccess)')"
              >showSuccess()</craft-button
            >
            <craft-button
              v-if="has('display-success')"
              type="button"
              @click="
                legacyCp().displaySuccess('Saved. (Craft.cp.displaySuccess)')
              "
              >Craft.cp.displaySuccess()</craft-button
            >
            <craft-button
              v-if="has('flash-error')"
              :href="getCpUrl('workbench/icon-audit/flash/error')"
              >Server error flash</craft-button
            >
            <craft-button
              v-if="has('flash-notice')"
              :href="getCpUrl('workbench/icon-audit/flash/notice')"
              >Server notice flash</craft-button
            >
            <craft-button
              v-if="has('show-error')"
              type="button"
              @click="showError('Couldn’t save. (showError)')"
              >showError()</craft-button
            >
            <craft-button
              v-if="has('display-error')"
              type="button"
              @click="
                legacyCp().displayError(
                  'Couldn’t save. (Craft.cp.displayError)'
                )
              "
              >Craft.cp.displayError()</craft-button
            >
            <craft-copy-button
              v-if="has('copy-button')"
              value="Copied from the icon audit"
              label="Copy button"
              variant="default"
            ></craft-copy-button>
            <craft-link v-if="has('copy-link')">
              <a href="https://craftcms.com/">craftcms.com</a>
            </craft-link>
          </div>

          <craft-callout v-if="has('callout')" variant="success">
            A success callout with its default icon.
          </craft-callout>
          <craft-callout v-if="has('callout-danger')" variant="danger">
            A danger callout with its default icon.
          </craft-callout>
          <craft-callout v-if="has('callout-warning')" variant="warning">
            A warning callout with its default icon.
          </craft-callout>
          <craft-callout v-if="has('callout-info')" variant="info">
            An info callout with its default icon.
          </craft-callout>
        </div>
      </craft-pane>

      <craft-pane
        v-for="group in groups"
        :key="group.heading"
        appearance="raised"
      >
        <div class="grid gap-md">
          <h2 class="cp-h2 flex items-center gap-sm">
            <craft-icon :name="group.expectIcon"></craft-icon>
            {{ group.heading }}
            <code class="text-sm font-normal">{{ group.expect }}</code>
          </h2>
          <p v-if="group.note" class="text-sm text-(--c-text-quiet)">
            {{ group.note }}
          </p>
          <table class="data fullwidth">
            <thead>
              <tr>
                <th scope="col">Icon</th>
                <th scope="col">Where</th>
                <th scope="col">Screenshot</th>
                <th scope="col">Source</th>
                <th scope="col"><span class="sr-only">Open</span></th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in group.rows"
                :key="`${row.file}:${row.label}`"
                :class="{'icon-audit__mismatch': !matches(row, group)}"
              >
                <td class="whitespace-nowrap">
                  <span class="flex items-center gap-sm">
                    <craft-icon
                      v-if="row.drawIcon"
                      :name="row.drawIcon"
                      class="text-lg"
                    ></craft-icon>
                    <code v-if="row.icon">{{ row.icon }}</code>
                    <span v-else class="text-(--c-text-danger)">not found</span>
                    <span v-if="row.via" class="text-xs text-(--c-text-quiet)"
                      >({{ row.via }})</span
                    >
                    <span
                      v-if="row.icon && row.resolved !== row.icon"
                      class="text-xs text-(--c-text-quiet)"
                      >→ {{ row.resolved }}</span
                    >
                  </span>
                </td>
                <td>
                  <strong>{{ row.label }}</strong>
                  <div
                    v-if="row.problem"
                    class="text-sm text-(--c-text-danger)"
                  >
                    {{ row.problem }}
                  </div>
                  <div class="text-sm text-(--c-text-quiet)">
                    {{ row.context }}
                  </div>
                </td>
                <td>
                  <a v-if="row.shot" :href="row.shot" target="_blank">
                    <img
                      :src="row.shot"
                      :alt="`${row.label} screenshot`"
                      class="icon-audit__shot"
                    />
                  </a>
                </td>
                <td>
                  <code class="text-xs break-all"
                    >{{ row.file }}{{ row.line ? `:${row.line}` : '' }}</code
                  >
                </td>
                <td class="whitespace-nowrap">
                  <a v-if="row.href" :href="getCpUrl(row.href)" target="_blank"
                    >Open</a
                  >
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </craft-pane>
    </div>
  </CpContainer>
</template>

<style scoped>
  .icon-audit__shot {
    display: block;
    max-width: 16rem;
    height: auto;
    border-radius: var(--c-radius-sm, 4px);
  }

  .icon-audit__mismatch td {
    background-color: var(--c-color-warning-fill-quiet);
  }
</style>
