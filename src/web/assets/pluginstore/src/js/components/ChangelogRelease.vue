<template>
  <div v-if="release" class="changelog-release">
    <div class="version">
      <a :href="'#' + release.version" class="anchor">
        <c-icon icon="link" />
      </a>
      <h2 :id="release.version">
        {{ 'Version {version}' | t('app', {version: release.version}) }}
      </h2>
      <div class="date">{{ date }}</div>
      <div ref="badge" class="release-badge-container"></div>
    </div>

    <div class="details readable" v-html="release.notes"></div>
  </div>
</template>

<script>
  /* global Craft */
  import $ from 'jquery';

  export default {
    props: ['release'],

    computed: {
      date() {
        return Craft.formatDate(this.release.date);
      },
    },

    watch: {
      release() {
        this.removeBadge();
        this.createBadge();
      },
    },

    mounted() {
      this.createBadge();
    },

    beforeDestroy() {
      this.removeBadge();
    },

    methods: {
      createBadge() {
        const $badge =
          this.release && Craft.ui.createReleaseBadge(this.release);
        if ($badge) {
          $badge.appendTo(this.$refs.badge);
        }
      },

      removeBadge() {
        const $badge = $(this.$refs.badge).children();
        const disclosureMenu = $badge.data('disclosureMenu');
        if (disclosureMenu) {
          // Hiding unregisters the menu’s UI layer, and the menu was moved
          // to <body>, so it has to be removed separately
          disclosureMenu.hide();
          disclosureMenu.$container.remove();
          disclosureMenu.destroy();
        }
        $badge.remove();
      },
    },
  };
</script>

<style lang="scss">
  @import '@craftcms/sass/mixins';

  .changelog-release {
    @apply tw-pt-2 tw-pb-4 tw-border-b tw-border-gray-200 tw-border-solid;
    @apply md:tw-flex;

    .version {
      @apply tw-relative;
      @apply md:tw-w-48;

      .anchor {
        @apply tw-absolute tw-text-white tw-p-1 tw-rounded-full;
        @include left(-24px);
        @apply tw-top-5;
        font-size: 14px;
        transform: rotate(45deg);

        &:hover {
          @apply tw-text-black;
        }
      }

      &:hover {
        .anchor {
          @apply tw-text-black;
        }
      }

      h2 {
        @apply tw-mt-6 tw-mb-2 tw-text-lg;
      }

      .date {
        @apply tw-text-gray-600;
      }

      .release-badge-container:not(:empty) {
        display: flex;
        margin-top: 6px;
      }
    }

    .details {
      @apply tw-p-0 tw-pt-6;
      @apply md:tw-flex-1;

      h3 {
        @apply tw-mt-6 tw-mb-4 tw-text-base;
      }

      ul {
        @apply tw-mb-4 tw-ml-6 tw-leading-normal;
        list-style-type: disc;

        li:not(:first-child) {
          @apply tw-mt-1;
        }
      }
    }
  }
</style>
