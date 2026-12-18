<script setup lang="ts">
  /**
   * Every recorded activity event across the system, newest first, filterable by
   * what happened, who did it, and what it happened to.
   */
  import '@craftcms/ui/components/button/button';
  import '@craftcms/ui/components/icon/icon';
  import {t} from '@craftcms/ui';
  import {router} from '@inertiajs/vue3';
  import {ref} from 'vue';
  import CpContainer from '@/common/components/CpContainer.vue';

  type FilterKey = 'eventType' | 'actorType' | 'subjectType' | 'source';

  interface ActivityRow {
    id: number;
    occurredAt: string;
    eventType: string;
    label: string;
    icon: string | null;
    source: string;
    actorType: string;
    actorId: number | null;
    subjectType: string | null;
    subjectId: string | null;
    siteId: number | null;
    rootEventId: number | null;
    snapshots: Record<string, Record<string, string | number> | string> & {
      run?: {id: string; label: string};
    };
    changes: unknown[];
    data: Record<string, unknown>;
  }

  const props = defineProps<{
    filters: Partial<Record<FilterKey, string>> & {
      rootEventId: number | null;
      run: string | null;
    };
    options: Record<FilterKey, Array<{value: string; count: number}>>;
    total: number;
    page: number;
    pageCount: number;
    previousUrl: string | null;
    nextUrl: string | null;
    events: ActivityRow[];
  }>();

  const filterLabels: Record<FilterKey, string> = {
    eventType: t('Event'),
    actorType: t('Actor'),
    subjectType: t('Subject type'),
    source: t('Source'),
  };

  const open = ref(new Set<number>());

  function toggle(id: number): void {
    if (!open.value.delete(id)) {
      open.value.add(id);
    }
  }

  /** The last part of a class name, e.g. `ElementCreated`. */
  function shortName(value: string | null): string {
    return value?.split('\\').pop() ?? '';
  }

  function snapshot(row: ActivityRow, key: string, field = 'label'): string {
    const value = row.snapshots[key];

    if (value === undefined) {
      return '';
    }

    return typeof value === 'string' ? value : String(value[field] ?? '');
  }

  function visit(query: Record<string, string | number | null>): void {
    const next = Object.fromEntries(
      Object.entries({...props.filters, ...query}).filter(
        ([, value]) => value !== null && value !== ''
      )
    );
    router.get(window.location.pathname, next, {preserveScroll: true});
  }

  function formatTime(value: string): string {
    return new Date(value).toLocaleString(undefined, {
      dateStyle: 'medium',
      timeStyle: 'medium',
    });
  }
</script>

<template>
  <CpContainer>
    <div class="all-activity__filters">
      <label v-for="(label, key) in filterLabels" :key="key">
        <span>{{ label }}</span>
        <select
          :value="filters[key] ?? ''"
          @change="
            visit({[key]: ($event.target as HTMLSelectElement).value || null})
          "
        >
          <option value="">{{ t('All') }}</option>
          <option
            v-for="option in options[key]"
            :key="option.value"
            :value="option.value"
          >
            {{ shortName(option.value) }} ({{ option.count }})
          </option>
        </select>
      </label>
      <craft-button
        v-if="filters.rootEventId"
        size="small"
        icon="xmark"
        @click="visit({rootEventId: null})"
      >
        {{ t('Root event {id}', {id: filters.rootEventId}) }}
      </craft-button>
      <craft-button
        v-if="filters.run"
        size="small"
        icon="xmark"
        @click="visit({run: null})"
      >
        {{ t('Run {id}', {id: filters.run.slice(0, 8)}) }}
      </craft-button>
      <span class="all-activity__total text-quiet">
        {{ t('{count, number} events', {count: total}) }}
      </span>
    </div>

    <template #full>
      <div class="all-activity__scroll">
        <table class="cp-table cp-table--auto all-activity__table">
          <thead>
            <tr>
              <th scope="col">{{ t('When') }}</th>
              <th scope="col">{{ t('Event') }}</th>
              <th scope="col">{{ t('Subject') }}</th>
              <th scope="col">{{ t('Actor') }}</th>
              <th scope="col">{{ t('Origin') }}</th>
              <th scope="col">{{ t('Run') }}</th>
              <th scope="col">{{ t('Site') }}</th>
              <th scope="col">{{ t('Root') }}</th>
              <th scope="col">
                <span class="sr-only">{{ t('Details') }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <template v-for="row in events" :key="row.id">
              <tr>
                <td class="whitespace-nowrap text-quiet">
                  {{ formatTime(row.occurredAt) }}
                </td>
                <td>
                  <div class="all-activity__event">
                    <craft-icon v-if="row.icon" :name="row.icon"></craft-icon>
                    <!-- eslint-disable-next-line vue/no-v-html -- sanitized on the server -->
                    <span v-html="row.label"></span>
                  </div>
                  <code class="text-xs text-quiet">{{
                    shortName(row.eventType)
                  }}</code>
                </td>
                <td>
                  <template v-if="row.subjectType">
                    <div>{{ snapshot(row, 'subject') }}</div>
                    <code class="text-xs text-quiet">{{
                      shortName(row.subjectType)
                    }}</code>
                  </template>
                  <span v-else class="text-quiet">—</span>
                </td>
                <td>
                  <div>{{ snapshot(row, 'actor') }}</div>
                  <code class="text-xs text-quiet">{{ row.actorType }}</code>
                </td>
                <td>{{ snapshot(row, 'origin') || '—' }}</td>
                <td>
                  <button
                    v-if="row.snapshots.run"
                    type="button"
                    class="all-activity__link"
                    :title="row.snapshots.run.id"
                    @click="visit({run: row.snapshots.run.id})"
                  >
                    {{ row.snapshots.run.label }}
                    <code class="text-xs">{{
                      row.snapshots.run.id.slice(0, 8)
                    }}</code>
                  </button>
                  <span v-else class="text-quiet">—</span>
                </td>
                <td>{{ snapshot(row, 'site', 'name') || '—' }}</td>
                <td>
                  <button
                    v-if="row.rootEventId"
                    type="button"
                    class="all-activity__link"
                    @click="visit({rootEventId: row.rootEventId})"
                  >
                    #{{ row.rootEventId }}
                  </button>
                  <span v-else class="text-quiet">—</span>
                </td>
                <td>
                  <craft-button
                    size="small"
                    variant="plain"
                    :icon="open.has(row.id) ? 'chevron-up' : 'chevron-down'"
                    :aria-label="t('Details')"
                    :aria-expanded="open.has(row.id) ? 'true' : 'false'"
                    @click="toggle(row.id)"
                  ></craft-button>
                </td>
              </tr>
              <tr v-if="open.has(row.id)" class="all-activity__details">
                <td colspan="9">
                  <pre>{{
                    JSON.stringify(
                      {
                        id: row.id,
                        source: row.source,
                        actorId: row.actorId,
                        subjectId: row.subjectId,
                        siteId: row.siteId,
                        snapshots: row.snapshots,
                        changes: row.changes,
                        data: row.data,
                      },
                      null,
                      2
                    )
                  }}</pre>
                </td>
              </tr>
            </template>
            <tr v-if="!events.length">
              <td colspan="9" class="text-quiet">
                {{ t('No activity matches.') }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="pageCount > 1" class="all-activity__pages">
        <craft-button
          size="small"
          :disabled="!previousUrl"
          @click="previousUrl && router.visit(previousUrl)"
        >
          {{ t('Newer') }}
        </craft-button>
        <span class="text-quiet">{{
          t('Page {page} of {count}', {page, count: pageCount})
        }}</span>
        <craft-button
          size="small"
          :disabled="!nextUrl"
          @click="nextUrl && router.visit(nextUrl)"
        >
          {{ t('Older') }}
        </craft-button>
      </div>
    </template>
  </CpContainer>
</template>

<style scoped>
  .all-activity__filters {
    display: flex;
    flex-wrap: wrap;
    align-items: end;
    gap: var(--c-spacing-md);
  }

  .all-activity__filters label {
    display: grid;
    gap: var(--c-spacing-xs);
    font-size: var(--c-text-sm);
  }

  .all-activity__total {
    margin-inline-start: auto;
  }

  .all-activity__scroll {
    overflow-x: auto;
  }

  .all-activity__table td {
    vertical-align: top;
  }

  .all-activity__event {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm);
  }

  .all-activity__link {
    padding: 0;
    border: 0;
    background: none;
    color: var(--c-color-accent-on-quiet);
    font: inherit;
    text-decoration: underline;
    cursor: pointer;
  }

  .all-activity__details pre {
    margin: 0;
    max-block-size: 24rem;
    overflow: auto;
    font-size: var(--c-text-xs);
  }

  .all-activity__pages {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--c-spacing-md);
    padding-block: var(--c-spacing-lg);
  }
</style>
