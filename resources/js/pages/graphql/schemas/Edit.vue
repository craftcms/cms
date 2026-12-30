<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import CraftInput from '@craftcms/ui/vue/CraftInput.vue';
  import PermissionTree from '@craftcms/ui/vue/CraftPermissionTree.vue';
  import {useSettingsSave} from '@/modules/settings/composables/useSettingsSave';
  import {store, update} from '@actions/Gql/SchemasController';
  import {useForm} from '@inertiajs/vue3';
  import CpContainer from '@/common/components/CpContainer.vue';

  interface SchemaForm {
    name: string;
    permissions: Array<string>;
  }

  type PermissionGroup = Omit<
    CraftCms.Cms.User.Data.PermissionGroup,
    'permissions'
  > & {
    permissions: Record<string, CraftCms.Cms.User.Data.Permission>;
  };

  const props = defineProps<{
    schema: CraftCms.Cms.Gql.Data.GqlSchema;
    permissions: Array<PermissionGroup>;
    readOnly?: boolean;
  }>();

  const form = useForm<SchemaForm>({
    name: props.schema.name ?? '',
    permissions: props.schema.scope ?? [],
  });
  const initialPermissions = new Set(form.permissions);

  const routeAction = () => {
    if (!props.schema.id) {
      return store();
    }

    return update({schemaId: props.schema.id});
  };

  const {save} = useSettingsSave(form, routeAction, {
    passwordConfirmation: {
      required: ({permissions}) =>
        permissions.length !== initialPermissions.size ||
        permissions.some((permission) => !initialPermissions.has(permission)),
    },
  });

  useAppLayout({form, onSave: save});
</script>

<template>
  <CpContainer>
    <div class="grid gap-3">
      <CraftInput
        :label="t('Name')"
        :help-text="t('What this schema will be called in the control panel.')"
        id="name"
        name="name"
        v-model="form.name"
        :error="form.errors.name"
        :disabled="readOnly"
        required
        autofocus
      />

      <hr />

      <section class="grid gap-3">
        <h2 class="cp-h3">
          {{ t('Choose the available content for querying with this schema:') }}
        </h2>

        <PermissionTree
          :groups="permissions"
          v-model="form.permissions"
          :disabled="readOnly"
        />
      </section>
    </div>
  </CpContainer>
</template>
