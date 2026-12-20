<script setup lang="ts">
  import {h, ref} from 'vue';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {router, useHttp} from '@inertiajs/vue3';
  import {actionClient, appendBodyHtml, appendHeadHtml, t} from '@craftcms/ui';
  import {useCraftTable} from '@/common/table/craftTable';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import AdminTable from '@/modules/admin-table/components/AdminTable.vue';
  import {createCraftColumnHelper} from '@/common/table/createCraftColumnHelper';
  import {elevatedSessionManager} from '@/modules/auth/elevated-session';
  import {destroy as removeMethodAction} from '@actions/Users/AuthMethodController';
  import type {ActionItems} from '@/common/types';
  import type {AuthMethod, AuthMethodAction} from './types';
  import '@/modules/auth-method-setup/recovery-codes-setup';
  import {showError} from '@/modules/messages/messages';
  import {runAction as runUiAction} from '@craftcms/ui/actions.mjs';
  import {AuthMethodSetupSlideout} from '@/modules/auth-method-setup/auth-method-setup-slideout';

  const props = defineProps<{
    methods: AuthMethod[];
  }>();

  const {Craft: craft} = window;

  // Re-request the full elevated-session window (capped at 5 minutes) so there's
  // time to complete a setup flow before it lapses.
  const ELEVATED_SETUP_SECONDS = 300;

  const processing = ref<string | null>(null);

  const removeRequest = useHttp<{method: string}, unknown>({method: ''});

  function refresh() {
    router.reload({only: ['authMethods']});
  }

  async function startSetup(method: AuthMethod) {
    if (processing.value) {
      return;
    }

    processing.value = method.type;

    try {
      const confirmed = await elevatedSessionManager.require({
        minimumRemainingSeconds: ELEVATED_SETUP_SECONDS,
      });

      if (!confirmed) {
        return;
      }

      await openSetup(method);
    } finally {
      processing.value = null;
    }
  }

  async function removeMethod(method: AuthMethod) {
    if (
      !(await confirmInDialog({
        label: t('Remove {name}', {name: method.name}),
        message: t('Are you sure you want to remove {name} verification?', {
          name: method.name,
        }),
        confirmLabel: t('Remove'),
      }))
    ) {
      return;
    }

    removeRequest.method = method.type;

    const response = await elevatedSessionManager.run(() =>
      removeRequest.post(
        removeMethodAction[
          '/{cpTrigger?}/{actionTrigger?}/auth/remove-method'
        ]().url
      )
    );

    if (response !== undefined) {
      refresh();
    }
  }

  function runAction(action: AuthMethodAction) {
    const url = action.action;
    if (!url) {
      return;
    }

    const run = async (): Promise<void> => {
      if (action.download) {
        await runUiAction({type: 'download', method: 'POST', url}).catch(
          (e: any) => showError(e?.response?.data?.message)
        );
        return;
      }

      // Generic POST action (plugin-provided).
      await actionClient.post(url).then(refresh);
    };

    if (action.requireElevatedSession) {
      void elevatedSessionManager.run(run);
    } else {
      void run();
    }
  }

  // Setup for every method is rendered by the server (`getSetupHtml()`) and
  // hosted in the legacy setup slideout. Its `refresh()` hook is shimmed onto
  // our Inertia partial reload so the listing updates once a method is added.
  async function openSetup(method: AuthMethod) {
    craft.authMethodSetup = {refresh};

    const {data} = await actionClient.post('auth/method-setup-html', {
      method: method.type,
    });

    const slideout = new AuthMethodSetupSlideout(data);
    await appendHeadHtml(data.headHtml);
    await appendBodyHtml(data.bodyHtml);
    slideout
      .container!.querySelector('.auth-method-close-btn')
      ?.addEventListener('click', () => slideout.close());
  }

  const columnHelper = createCraftColumnHelper<AuthMethod>();
  const table = useCraftTable<AuthMethod>({
    get data() {
      return props.methods;
    },
    get columns() {
      return [
        columnHelper.display({
          id: 'method',
          header: t('Method'),
          cell: ({row}) =>
            h('div', {class: 'grid py-2'}, [
              h('div', {class: 'font-bold'}, row.original.name),
              h(
                'div',
                {class: 'text-sm', style: 'opacity: 0.75'},
                row.original.description
              ),
            ]),
        }),
        columnHelper.display({
          id: 'status',
          header: t('Status'),
          cell: ({row}) =>
            h(
              'craft-badge',
              {fill: row.original.isActive ? 'success' : 'gray'},
              row.original.isActive ? t('Active') : t('Not active')
            ),
        }),
        columnHelper.actions(({row}) => {
          const method = row.original;

          if (!method.isActive) {
            return [
              h(
                'craft-button',
                {
                  type: 'button',
                  size: 'small',
                  'aria-label': t('Set up {name}', {name: method.name}),
                  loading: processing.value === method.type,
                  onclick: () => startSetup(method),
                },
                t('Set up')
              ),
            ];
          }

          const separators: ActionItems = method.actions.length
            ? [{type: 'hr'}]
            : [];
          const items: ActionItems = [
            ...method.actions.map((action): ActionItems[number] => ({
              type: 'button',
              label: action.label,
              icon: action.icon ?? undefined,
              onClick: () => runAction(action),
            })),
            ...separators,
            {
              type: 'button',
              label: t('Remove'),
              icon: 'xmark',
              variant: 'danger',
              onClick: () => removeMethod(method),
            },
          ];

          return [h(ActionMenu, {actions: items})];
        }),
      ];
    },
  });
</script>

<template>
  <craft-pane :padding="0" appearance="raised">
    <AdminTable :table="table" spacing="spacious" />
  </craft-pane>
</template>
