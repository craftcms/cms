<script setup lang="ts">
  /**
   * The Craft CMS Canary mark: Craft's “C”, drawn as a blueprint, in blue.
   *
   * @internal
   */
  import {useId} from 'vue';

  /** Unique per mark, as About Craft can show more than one on a page. */
  const clipId = `canary-mark-${useId()}`;

  /** Grid lines every 10 units, between the edges */
  const lines = [10, 20, 30, 40, 50, 60, 70, 80, 90];
</script>

<template>
  <!-- Decorative: “Craft CMS” is written beside it. -->
  <svg
    xmlns="http://www.w3.org/2000/svg"
    viewBox="0 0 100 100"
    aria-hidden="true"
    focusable="false"
  >
    <defs>
      <clipPath :id="clipId">
        <rect width="100" height="100" rx="10.5" />
      </clipPath>
    </defs>
    <g :clip-path="`url(#${clipId})`">
      <!-- The light theme's accent blue, as on the update arrow and button beside it. It's fixed, so the mark
           looks the same in the dark theme, whose accent is too pale for the white “C”. -->
      <rect width="100" height="100" fill="oklch(0.5625 0.2004 263.07)" />
      <!-- Blueprint paper: a fine grid -->
      <g stroke="#fff" fill="none">
        <path
          :d="lines.map((n) => `M${n} 0V100M0 ${n}H100`).join('')"
          stroke-width="0.6"
          stroke-opacity="0.16"
        />
      </g>
      <!-- Craft's “C”, in outline -->
      <path
        fill="#fff"
        fill-opacity="0.25"
        stroke="#fff"
        stroke-width="3.2"
        stroke-linejoin="round"
        d="M49.8 60.9c3.3 0 6.8-1.3 10.2-4.3l4.7 5.4c-4.9 4-10.5 6.2-16.1 6.2-11.1 0-18.1-7.4-16.5-17.8C33.7 40 43.2 32.6 54.4 32.6c5.4 0 10.4 2.1 13.9 6L61.7 44c-1.9-2.5-5-4.1-8.5-4.1-6.7 0-11.8 4.3-12.9 10.5C39.3 56.6 43 60.9 49.8 60.9z"
      />
    </g>
  </svg>
</template>
