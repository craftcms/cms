<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Gql;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class SchemasController
{
    use RespondsWithFlash;

    public function __construct(
        private GeneralConfig $generalConfig,
        private Gql $gql,
    ) {}

    public function create(): CpScreenResponse
    {
        return $this->editScreen(new GqlSchema);
    }

    public function edit(int $schemaId): CpScreenResponse
    {
        return $this->editScreen($this->resolveSchema($schemaId));
    }

    public function store(Request $request): Response
    {
        return $this->saveSchema($request, new GqlSchema);
    }

    public function update(Request $request, int $schemaId): Response
    {
        return $this->saveSchema($request, $this->resolveSchema($schemaId));
    }

    public function destroy(Request $request, int $schemaId): Response
    {
        $schema = $this->gql->getSchemaById($schemaId);
        abort_if($schema?->isPublic, 403);

        if ($schema) {
            $this->gql->deleteSchema($schema);
        }

        return $this->asSuccess(t('Schema deleted.'));
    }

    private function saveSchema(Request $request, GqlSchema $schema): Response
    {
        if ($request->has('name')) {
            $schema->name = $request->input('name');
        }

        $permissions = $request->input('permissions', []);
        $schema->scope = is_array($permissions) ? $permissions : [$permissions];

        if (! $this->gql->saveSchema($schema)) {
            throw ValidationException::withMessages($schema->errors()->getMessages());
        }

        return $this->asModelSuccess(
            $schema,
            t('Schema saved.'),
            'schema',
            redirect: $this->getPostedRedirectUrl($schema)
                ?? route('craft.cp.settings.graphql.schemas.edit', ['schemaId' => $schema->id]),
        );
    }

    /** The public schema is managed on the GraphQL settings screen, so this only finds the others. */
    private function resolveSchema(int $schemaId): GqlSchema
    {
        $schema = $this->gql->getSchemaById($schemaId);

        abort_if(is_null($schema) || $schema->isPublic, 404, 'Schema not found');

        return $schema;
    }

    private function editScreen(GqlSchema $schema): CpScreenResponse
    {
        $title = $schema->id
            ? trim((string) $schema->name) ?: t('Edit GraphQL Schema')
            : t('Create a new GraphQL Schema');

        return new CpScreenResponse()
            ->title($title)
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
                new ActionItem()->label('GraphQL')->href(route('craft.cp.settings.graphql.index')),
                new ActionItem()->label($title),
            ])
            ->redirectUrl('settings/graphql')
            ->inertiaPage('graphql/schemas/Edit', [
                'readOnly' => ! $this->generalConfig->allowAdminChanges,
                'schema' => $schema->toArray(),
                'permissions' => $this->gql->getSchemaPermissionGroups(),
            ]);
    }
}
