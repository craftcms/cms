<script setup lang="ts">
  import {Deferred, Head, useHttp} from '@inertiajs/vue3';
  import {t} from '@craftcms/ui';
  import backgroundUrl from '@public/images/install/installer-bg.png';
  import {computed, nextTick, reactive, useTemplateRef, watch} from 'vue';
  import AccountFields from '@/modules/install/components/AccountFields.vue';
  import SiteFields from '@/modules/install/components/SiteFields.vue';
  import {useInstall} from '@/modules/install/composables/useInstall';
  import accountBg from '@public/images/install/account.png';
  import siteBg from '@public/images/install/site.png';
  import dbBg from '@public/images/install/db.png';
  import DbFields from '@/modules/install/components/DbFields.vue';
  import InstallingScreen from '@/modules/install/components/InstallingScreen.vue';
  import Modal from '@/common/components/Modal.vue';
  import StepScreen from '@/modules/install/components/StepScreen.vue';
  import type {SelectItem} from '@/common/types';
  import {useAnnouncer} from '@/common/composables/useAnnouncer';

  type DbDriver = 'mysql' | 'mariadb' | 'pgsql' | 'sqlite';
  type InstallFormStep = 'account' | 'db' | 'site';
  type DbDefaults = {
    host?: string;
    port?: string;
    database: string;
    username?: string;
    prefix?: string;
  };
  type InstallFormData = {
    account: {
      username: string;
      email: string;
      password: string;
    };
    db: {
      driver: DbDriver;
      host?: string;
      port?: number | string;
      database?: string;
      username?: string;
      password?: string;
      prefix?: string;
    };
    site: {
      name: string;
      baseUrl: string;
      language: string;
      timezone: string;
    };
  };

  const backgroundImageUrl = computed(() => `url(${backgroundUrl})`);
  const props = defineProps<{
    dbConfig: {
      driver: DbDriver;
    };
    dbDefaults: Record<DbDriver, DbDefaults>;
    localeOptions?: Array<{id: string; value: string; label: string}>;
    timezoneOptions?: Array<SelectItem>;
    licenseHtml?: string;
    defaultSystemName: string;
    defaultSiteUrl: string;
    defaultSiteLanguage: string;
    defaultTimezone: string | null;
    showDbScreen: boolean;
  }>();

  const {
    dotSteps,
    current,
    currentId,
    goTo,
    goToNext,
    goToPrevious,
    isCurrent,
  } = useInstall({showDbScreen: () => props.showDbScreen});

  function beginInstall() {
    goTo('license');
  }

  const licenseHeading = useTemplateRef<HTMLElement>('licenseHeading');
  watch(currentId, async (id) => {
    if (id === 'license') {
      await nextTick();
      licenseHeading.value?.focus();
    }
  });

  const errors = reactive<Record<InstallFormStep, Record<string, string>>>({
    account: {},
    db: {},
    site: {},
  });

  const formData = useHttp<InstallFormData>({
    account: {
      username: '',
      email: '',
      password: '',
    },
    db: {
      driver: props.dbConfig.driver,
      host: undefined,
      port: undefined,
      database: undefined,
      username: undefined,
      password: undefined,
      prefix: undefined,
    },
    site: {
      name: props.defaultSystemName,
      baseUrl: props.defaultSiteUrl,
      language: props.defaultSiteLanguage,
      timezone:
        props.defaultTimezone ??
        Intl.DateTimeFormat().resolvedOptions().timeZone,
    },
  });

  /**
   * Leaves out the database settings when the database screen was skipped
   * because the configured connection already works, so the install keeps it.
   */
  const installData = computed(() => {
    const {account, db, site} = formData.data();

    return props.showDbScreen ? {account, db, site} : {account, site};
  });

  const modalActive = computed(() => !isCurrent('start'));
  const {announce} = useAnnouncer();

  function handleSubmit(evt: Event) {
    if (formData.processing) {
      return;
    }

    const step = currentId.value;
    if (step !== 'account' && step !== 'db' && step !== 'site') {
      throw new Error(`The ${step} installer step has no form.`);
    }
    errors[step] = {};

    if (!(evt.currentTarget instanceof HTMLFormElement)) {
      throw new Error('Expected an installer form submission.');
    }
    const form = evt.currentTarget;
    formData
      .transform((data) => data[step])
      .post(form.action, {
        onSuccess: () => {
          goToNext();
        },
        onError: async (validationErrors) => {
          errors[step] = validationErrors;
          await nextTick();
          const invalid = form.querySelector<HTMLElement>(
            '[aria-invalid="true"]'
          );
          if (invalid) {
            invalid.focus();
          } else {
            announce(validationErrors['*'] ?? null);
          }
        },
      });
  }
</script>

<template>
  <Head :title="t('Install Craft CMS')" />

  <main class="install">
    <h1 v-if="isCurrent('start')" class="sr-only">
      {{ t('Install Craft CMS') }}
    </h1>

    <template v-if="isCurrent('start')">
      <craft-button
        type="button"
        @click="beginInstall"
        variant="primary"
        class="begin-button"
      >
        {{ t('Install Craft CMS') }}
        <craft-icon name="arrow-right" slot="suffix"></craft-icon>
      </craft-button>
    </template>

    <Modal
      :is-active="modalActive"
      :label="t('Install Craft CMS')"
      :overlay="false"
      :hold-height="false"
      width="2xl"
    >
      <!-- License screen -->
      <template v-if="isCurrent('license')">
        <craft-pane class="max-w-[80ch] mx-auto">
          <h1 ref="licenseHeading" tabindex="-1" class="mb-4">
            {{ t('License') }}
          </h1>

          <Deferred data="licenseHtml">
            <template #fallback>
              <div class="flex justify-center">
                <craft-spinner></craft-spinner>
              </div>
            </template>

            <div class="license" v-html="licenseHtml"></div>
          </Deferred>

          <div slot="actions" class="flex justify-center w-full">
            <craft-button
              type="button"
              variant="primary"
              @click="goTo('account')"
            >
              {{ t('Got it') }}
            </craft-button>
          </div>
        </craft-pane>
      </template>

      <!-- Installing -->
      <template v-else-if="isCurrent('installing')">
        <InstallingScreen :data="installData" @success="goToNext()" />
      </template>

      <!-- Form screens -->
      <template v-else>
        <!--
          `craft-pane` can't be rendered as a `<form>` the way the old Vue
          `Pane` could (its `as` prop is gone), so the form wraps the pane
          instead. The footer's submit button is still a light-DOM descendant
          of the form, so submission behaves the same.
        -->
        <form :action="current.action" @submit.prevent="handleSubmit">
          <craft-pane>
            <StepScreen
              :illustration-src="accountBg"
              :heading="current.heading"
              v-if="isCurrent('account')"
              class="screen"
            >
              <AccountFields
                v-model:username="formData.account.username"
                v-model:email="formData.account.email"
                v-model:password="formData.account.password"
                :errors="errors.account"
              />
            </StepScreen>
            <StepScreen
              :illustration-src="dbBg"
              :heading="current.heading"
              v-if="isCurrent('db')"
              class="screen"
            >
              <DbFields
                v-model:driver="formData.db.driver"
                v-model:host="formData.db.host"
                v-model:port="formData.db.port"
                v-model:database="formData.db.database"
                v-model:username="formData.db.username"
                v-model:password="formData.db.password"
                v-model:prefix="formData.db.prefix"
                :defaults="dbDefaults"
                :errors="errors.db"
              />
            </StepScreen>

            <StepScreen
              :illustration-src="siteBg"
              :heading="current.heading"
              v-if="isCurrent('site')"
              class="screen"
            >
              <Deferred :data="['localeOptions', 'timezoneOptions']">
                <template #fallback>
                  <craft-spinner></craft-spinner>
                </template>

                <SiteFields
                  v-model:name="formData.site.name"
                  v-model:base-url="formData.site.baseUrl"
                  v-model:language="formData.site.language"
                  v-model:timezone="formData.site.timezone"
                  :locale-options="localeOptions ?? []"
                  :timezone-options="timezoneOptions ?? []"
                  :errors="errors.site"
                />
              </Deferred>
            </StepScreen>

            <div
              slot="footer-content"
              class="grid grid-cols-3 items-center gap-2 w-full"
            >
              <craft-button
                type="button"
                @click="goToPrevious"
                variant="plain"
                class="justify-self-start"
              >
                {{ t('Back') }}
                <craft-icon name="arrow-left" slot="prefix"></craft-icon>
              </craft-button>
              <ul class="flex gap-2 justify-center">
                <li
                  v-for="(step, id) in dotSteps"
                  :key="id"
                  :aria-current="isCurrent(id) ? 'step' : undefined"
                >
                  <span
                    class="dot"
                    :class="{
                      'dot--active': isCurrent(id),
                    }"
                  >
                    <span class="sr-only">
                      {{ step.label }}
                    </span>
                  </span>
                </li>
              </ul>
              <craft-button
                class="justify-self-end"
                type="submit"
                variant="primary"
                .loading="formData.processing"
              >
                {{ current.submitLabel ?? t('Next') }}
                <craft-icon name="arrow-right" slot="suffix"></craft-icon>
              </craft-button>
            </div>
          </craft-pane>
        </form>
      </template>
    </Modal>
  </main>
</template>

<style scoped lang="scss">
  .install {
    background-image: v-bind(backgroundImageUrl);
    background-position: 50% 50%;
    background-repeat: no-repeat;
    background-size: cover;
    height: 100vh;
    display: grid;
    place-items: center;
    justify-items: center;
  }

  .begin-button {
    border-radius: var(--c-radius-lg);
    font-size: calc(19rem / 16);
    min-height: calc(50rem / 16);
    padding-block: 0;
    padding-inline: 1.5em;
    box-shadow:
      inset 0 1px #fff3,
      inset 0 -1px #0002,
      0 0 0 1px #21377066,
      0 0 1px 2px #21377055,
      0 10px 10px -10px #213770,
      0 10px 20px -10px #213770;
  }

  .dot {
    display: inline-block;
    appearance: none;
    border: 1px solid var(--c-color-neutral-border-quiet);
    background-color: var(--c-color-neutral-fill-quiet);
    border-radius: var(--c-radius-full);
    padding: 0;
    width: calc(10rem / 16);
    height: calc(10rem / 16);
    flex-shrink: 0;
  }

  .dot--active {
    background-color: var(--c-color-accent-fill-loud);
    border: 1px solid var(--c-color-accent-border-loud);

    @media (forced-colors: active) {
      border-width: calc(5rem / 16);
    }
  }

  .license {
    font-size: calc(13rem / 16);
    font-family: var(--c-font-mono);
    padding: var(--c-spacing-lg);

    :deep(* + *) {
      margin-block: 1em;
    }

    :deep(ol) {
      list-style-type: decimal;
      padding-inline-start: 2.25em;
    }
  }
</style>
