<script setup lang="ts">
  /**
   * The security badge on a changelog or update release. A release with
   * advisories gets a button, named for its worst severity, that lists them
   * in a popover. A critical release without any gets a plain Critical badge.
   */
  import {t} from '@craftcms/ui/utilities/translate';
  import {interfaceLanguage} from '@craftcms/ui/utilities/format';
  import type CraftPopover from '@craftcms/ui/components/popover/popover';
  import {computed, shallowRef, useTemplateRef} from 'vue';
  import type {SecurityAdvisory} from '@/common/types';

  type Severity = SecurityAdvisory['severity'];

  const props = defineProps<{
    version: string;
    critical?: boolean;
    advisories?: SecurityAdvisory[] | null;
  }>();

  const severityRanks: Record<Severity, number> = {
    critical: 4,
    high: 3,
    medium: 2,
    low: 1,
  };

  const severityColors: Record<Severity, string> = {
    critical: 'red',
    high: 'orange',
    medium: 'yellow',
    low: 'gray',
  };

  function severityLabel(severity: Severity): string {
    switch (severity) {
      case 'critical':
        return t('Critical');
      case 'high':
        return t('High');
      case 'medium':
        return t('Moderate');
      default:
        return t('Low');
    }
  }

  const sortedAdvisories = computed(() =>
    [...(props.advisories ?? [])].sort(
      (a, b) =>
        (severityRanks[b.severity] ?? 0) - (severityRanks[a.severity] ?? 0)
    )
  );

  const severity = computed<Severity>(
    () => sortedAdvisories.value[0]?.severity ?? 'low'
  );

  const title = computed(() =>
    t(
      '{num, number} {num, plural, =1{security fix} other{security fixes}} in {version}',
      {num: sortedAdvisories.value.length, version: props.version}
    )
  );

  /**
   * The ranges that mention the release's major version, or all of them when
   * none do, so a 5.x release doesn't list the 4.x ranges it also patched.
   */
  function affectedRanges(advisory: SecurityAdvisory): string {
    const ranges = advisory.affectedVersions.split(' || ');
    const major = props.version.split('.')[0];
    const matching = ranges.filter((range) =>
      [...range.matchAll(/(\d+)\.\d+/g)].some((match) => match[1] === major)
    );

    return new Intl.ListFormat(interfaceLanguage(), {
      type: 'disjunction',
    }).format(matching.length ? matching : ranges);
  }

  /** Heroicons v1's outline shield, as plugins.craftcms.com uses. */
  const shieldPath =
    'M20.618 5.984A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z';

  const popover = useTemplateRef<CraftPopover>('popover');
  const open = shallowRef(false);
</script>

<template>
  <craft-popover
    v-if="sortedAdvisories.length"
    ref="popover"
    placement="bottom-start"
    @craft-show.self="open = true"
    @craft-hide.self="open = false"
  >
    <craft-button
      slot="invoker"
      type="button"
      size="small"
      variant="outline"
      inherit
      :data-color="severityColors[severity]"
    >
      <craft-icon slot="prefix" class="security-advisories__shield">
        <svg
          xmlns="http://www.w3.org/2000/svg"
          fill="none"
          viewBox="0 0 24 24"
          stroke="currentColor"
          aria-hidden="true"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            stroke-width="2"
            :d="shieldPath"
          />
        </svg>
      </craft-icon>
      <span class="security-advisories__label">{{
        severityLabel(severity)
      }}</span>
      <span class="sr-only">{{ title }}</span>
      <craft-icon
        slot="suffix"
        :name="open ? 'chevron-up' : 'chevron-down'"
      ></craft-icon>
    </craft-button>
    <div slot="content" class="security-advisories__panel">
      <div class="security-advisories__header">
        <h3 class="cp-h4 m-0">{{ title }}</h3>
        <craft-button
          type="button"
          size="small"
          variant="plain"
          icon
          flush="inline-end"
          @click="popover?.hide()"
        >
          <craft-icon name="xmark-large" :label="t('Close')"></craft-icon>
        </craft-button>
      </div>
      <ul class="security-advisories__list">
        <li
          v-for="advisory in sortedAdvisories"
          :key="advisory.ghsaId"
          class="security-advisories__advisory"
        >
          <div class="security-advisories__summary">
            <span
              class="security-advisories__tag security-advisories__severity"
              :data-color="severityColors[advisory.severity]"
              ><span class="security-advisories__label">{{
                severityLabel(advisory.severity)
              }}</span></span
            >
            {{ advisory.summary || advisory.ghsaId }}
          </div>
          <div class="security-advisories__meta">
            <!-- Draft advisories have no URL, since their GitHub page is private -->
            <a
              v-if="advisory.url"
              :href="advisory.url"
              class="security-advisories__link"
              target="_blank"
              rel="noopener"
            >
              {{ advisory.ghsaId }}
              <span class="sr-only">{{ t('Opens in a new window') }}</span>
            </a>
            <span v-else class="security-advisories__id">{{
              advisory.ghsaId
            }}</span>
            <span>
              {{
                t('Affects {versions}', {versions: affectedRanges(advisory)})
              }}
            </span>
          </div>
        </li>
      </ul>
    </div>
  </craft-popover>
  <span
    v-else-if="critical"
    class="security-advisories__tag security-advisories__critical"
    data-color="red"
  >
    <craft-icon class="security-advisories__shield">
      <svg
        xmlns="http://www.w3.org/2000/svg"
        fill="none"
        viewBox="0 0 24 24"
        stroke="currentColor"
        aria-hidden="true"
      >
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          stroke-width="2"
          :d="shieldPath"
        />
      </svg>
    </craft-icon>
    <span class="security-advisories__label">{{ t('Critical') }}</span>
  </span>
</template>

<style scoped>
  .security-advisories__label {
    display: inline-block;
    text-transform: uppercase;
    text-box: trim-both cap alphabetic;
  }

  /*
   * At this size the trimmed cap box can't sit on whole pixels, and Inter's caps
   * render about 0.04em low in it.
   */
  :is(craft-button, .security-advisories__critical)
    .security-advisories__label {
    translate: 0 -0.04em;
  }

  .security-advisories__shield {
    --c-icon-size: 1.25em;
    vertical-align: middle;
  }

  /*
   * The 600 shades read as orange and yellow rather than brown, and still
   * meet 4.5:1 on neutral and red-tinted rows in both themes.
   */
  :is(craft-button, .security-advisories__tag):is(
    [data-color='orange'],
    [data-color='yellow']
  ) {
    --c-color-on-quiet: var(--c-color-border-normal);
    --c-color-border-loud: var(--c-color-border-normal);
  }

  /* The vivid expired-status red still meets 4.5:1 on red-tinted rows */
  :is(craft-button, .security-advisories__tag)[data-color='red'] {
    --c-color-on-quiet: var(--c-status-expired-text);
    --c-color-border-loud: var(--c-status-expired-text);
  }

  .security-advisories__tag {
    display: inline-flex;
    align-items: center;
    gap: 0.3em;
    box-sizing: border-box;
    min-block-size: var(--c-size-control-xs);
    padding-inline: var(--c-spacing-md);
    border: 1px solid var(--c-color-border-loud);
    border-radius: var(--c-form-control-radius);
    color: var(--c-color-on-quiet);
    font-size: var(--c-text-sm);
    line-height: 1;
    white-space: nowrap;
  }

  craft-popover::part(popup) {
    width: min(30rem, calc(100vw - 2rem));
    max-width: none;
  }

  .security-advisories__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--c-spacing-sm);
    padding-block: var(--c-spacing-md);
    padding-inline: var(--c-spacing-lg);
    border-block-end: 1px solid var(--c-color-neutral-border-quiet);
  }

  .security-advisories__list {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .security-advisories__advisory {
    display: grid;
    gap: var(--c-spacing-sm);
    padding-block: var(--c-spacing-md);
    padding-inline: var(--c-spacing-lg);
    overflow-wrap: anywhere;
  }

  .security-advisories__advisory + .security-advisories__advisory {
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  .security-advisories__critical {
    min-block-size: var(--c-size-control-sm);
    padding-inline: var(--c-spacing-sm) calc(var(--c-spacing-sm) * 1.5);
    font-size: 0.9em;
  }

  .security-advisories__severity {
    /* Inter's cap height is exactly 8px at 11px, so the label centers on whole pixels */
    font-size: calc(11rem / 16);
    /* Raise it so its 8px caps center on the summary's 10px caps */
    vertical-align: 1px;
    margin-inline-end: var(--c-spacing-xs);
  }

  .security-advisories__meta {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    column-gap: var(--c-spacing-md);
    color: var(--c-text-quiet);
    font-size: var(--c-text-sm);
  }

  .security-advisories__link,
  .security-advisories__id {
    font-family: var(--c-font-mono);
  }
</style>
