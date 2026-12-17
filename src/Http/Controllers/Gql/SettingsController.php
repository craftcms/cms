<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Gql;

use Closure;
use CraftCms\Cms\Auth\Concerns\ConfirmsPasswords;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Settings;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Http\ViewModels\ReleaseDateGroup;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Controls\DateTime;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\PermissionTree;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\CreateActionPosition;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Tab;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * Manages the GraphQL API’s status and endpoint, and lists its schemas.
 *
 * @since 6.0.0
 */
readonly class SettingsController
{
    use ConfirmsPasswords;
    use RespondsWithFlash;

    public function __construct(
        private GeneralConfig $generalConfig,
        private Gql $gql,
        private ProjectConfig $projectConfig,
        private UiResolver $uiResolver,
    ) {}

    public function index(Settings $settings): CpScreenResponse
    {
        return $this->screen($settings);
    }

    /**
     * Rebuilds the settings Ui for the submitted form values, so the endpoint's notice follows it.
     *
     * The form only holds the values of the fields it shows, so the saved values fill in the fields that turning the API
     * on reveals.
     */
    public function renderUi(Request $request, Settings $settings): JsonResponse
    {
        $request->validate([
            'values' => ['required', 'array'],
            'scope' => ['present', 'array', 'size:0'],
        ]);

        $values = [...$this->savedValues($settings), ...$request->array('values')];

        return new JsonResponse([
            'ui' => $this->uiResolver->resolve($this->ui($values), new UiContext(
                values: $values,
                refreshable: true,
            )),
        ]);
    }

    public function store(Request $request, Settings $settings): Response
    {
        $input = $request->validate([
            'enabled' => ['boolean'],
            'authenticatedEnabled' => ['boolean'],
            'route' => ['string'],
            'publicSchemaEnabled' => ['boolean'],
            'publicSchemaExpiryDate' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                // A blank date clears the expiry, but one that can't be read mustn't
                $blank = ! $value || (is_array($value) && empty($value['datetime']) && empty($value['date']) && empty($value['time']));

                if (! $blank && DateTimeHelper::toDateTime($value, assumeSystemTimeZone: true) === false) {
                    $fail('validation.date')->translate();
                }
            }],
            'publicSchemaScope' => ['array'],
            'publicSchemaScope.*' => ['string'],
        ]);
        Typecast::configure($settings, Arr::only($input, Settings::CONFIG_KEYS));

        $publicToken = $this->gql->getPublicToken();
        $publicSchema = $publicToken?->getSchema();
        $publicScope = $input['publicSchemaScope'] ?? null;

        // Changing what anyone can query without a token needs an elevated session, as it does on any other schema
        if ($publicSchema && $publicScope !== null && $this->scopeChanged($publicSchema->scope, $publicScope)) {
            $this->requireConfirmedPassword();
        }

        if (! $settings->validate()) {
            throw ValidationException::withMessages($settings->errors()->getMessages());
        }

        $this->projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.enabled', $settings->enabled, 'Update the GraphQL API’s status.');
        $this->projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.authenticatedEnabled', $settings->authenticatedEnabled, 'Update the GraphQL API’s authenticated access.');
        $this->projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', $settings->route, 'Update the GraphQL API’s endpoint.');

        if ($publicToken && $publicSchema) {
            if ($publicScope !== null && $this->scopeChanged($publicSchema->scope, $publicScope)) {
                $publicSchema->scope = array_values($publicScope);

                if (! $this->gql->saveSchema($publicSchema)) {
                    throw ValidationException::withMessages(['publicSchemaScope' => $publicSchema->errors()->all()]);
                }
            }

            $originalToken = [$publicToken->enabled, $publicToken->expiryDate?->getTimestamp()];

            if (array_key_exists('publicSchemaEnabled', $input)) {
                $publicToken->enabled = (bool) $input['publicSchemaEnabled'];
            }

            if (array_key_exists('publicSchemaExpiryDate', $input)) {
                $publicToken->expiryDate = DateTimeHelper::toDateTime($input['publicSchemaExpiryDate'], assumeSystemTimeZone: true) ?: null;
            }

            $tokenChanged = $originalToken !== [$publicToken->enabled, $publicToken->expiryDate?->getTimestamp()];

            if ($tokenChanged && ! $this->gql->saveToken($publicToken)) {
                throw ValidationException::withMessages(Arr::mapWithKeys(
                    $publicToken->errors()->getMessages(),
                    fn (array $messages, string $key): array => ['publicSchema'.ucfirst($key) => $messages],
                ));
            }
        }

        return $this->asSuccess(t('GraphQL settings saved.'));
    }

    private function screen(Settings $settings): CpScreenResponse
    {
        $editable = $this->generalConfig->allowAdminChanges;
        $values = $this->savedValues($settings);

        return new CpScreenResponse()
            ->title(t('GraphQL Settings'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
                new ActionItem()->label('GraphQL'),
            ])
            ->redirectUrl('settings')
            ->ui($this->ui($values), new UiContext(
                values: $values,
                errors: $settings->errors()->getMessages(),
                mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly,
                refreshable: $editable,
            ), [
                'readOnly' => ! $editable,
                'elevatedFields' => ['publicSchemaScope'],
                'refreshUrl' => $editable ? route('craft.cp.settings.graphql.render-ui') : null,
                'submit' => [
                    'method' => 'post',
                    'url' => route('craft.cp.settings.graphql.store'),
                ],
            ]);
    }

    /** @return array<string, mixed> */
    private function savedValues(Settings $settings): array
    {
        $publicToken = $this->gql->getPublicToken();

        return [
            ...$settings->toArray(),
            'publicSchemaEnabled' => (bool) $publicToken?->enabled,
            'publicSchemaExpiryDate' => ReleaseDateGroup::dateTimeValue($publicToken?->expiryDate),
            'publicSchemaScope' => $publicToken?->getSchema()->scope ?? [],
        ];
    }

    /** @param array<string, mixed> $values The form's current values, which decide which notices show. */
    private function ui(array $values): Ui
    {
        $settings = new Settings(['route' => (string) ($values['route'] ?? '')]);

        // The rest of the settings only apply while the API is enabled
        if (! ($values['enabled'] ?? false)) {
            return Ui::make([
                Tab::make('graphql-settings', t('Settings'), [$this->enabledField()]),
            ])->alwaysShowTabs();
        }

        return Ui::make([
            Tab::make('graphql-settings', t('Settings'), [
                $this->enabledField(),
                Field::make(t('Enable authenticated access'), Lightswitch::make('authenticatedEnabled'))
                    ->instructions(t('Let users sign in with OAuth and query the API with their own permissions.')),
                Field::make(t('Endpoint'), Text::make('route')->monospace()->reactive())
                    ->instructions(t('The app-relative path GraphQL clients send queries to, such as `/graphql`.'))
                    ->warning($settings->isCpRoute() ? t('This endpoint is in the control panel, so access tokens only work here for users with control panel access. The public schema and schema tokens work as they do anywhere else.') : null)
                    ->required(),
            ]),
            Tab::make('graphql-public-schema-tab', t('Public Schema'), [
                MarkdownContent::make('graphql-public-schema-description', t('Lets anyone query the content you choose, without a token.')),
                ...$this->publicSchemaNodes(),
            ]),
            Tab::make('graphql-schemas-tab', t('Schemas'), [
                MarkdownContent::make('graphql-schemas-description', t('Each schema chooses the content that the GraphQL tokens using it can query.')),
                $this->schemasTable(),
            ])->hideFooter(),
        ]);
    }

    private function enabledField(): Field
    {
        return Field::make(t('Enable the GraphQL API'), Lightswitch::make('enabled')->reactive());
    }

    /**
     * The public schema's settings: its status, expiry date, and what it can query.
     *
     * @return list<Field|MarkdownContent>
     */
    private function publicSchemaNodes(): array
    {
        // Creates the public schema if it doesn't exist yet, when admin changes are allowed
        $token = $this->gql->getPublicToken();

        if (! $token) {
            return [MarkdownContent::make('graphql-public-schema', t('The public schema doesn’t exist yet.'))];
        }

        return [
            Field::make(t('Enable the public schema'), Lightswitch::make('publicSchemaEnabled'))
                ->warning($token->enabled && $token->getIsExpired() ? t('The public schema has expired, so it can’t be queried until its expiry date is changed.') : null),
            Field::make(t('Expiry Date'), DateTime::make('publicSchemaExpiryDate')->showTime()->minuteIncrement(1))
                ->instructions(t('The public schema stops working after this date. Leave it blank to keep it working.')),
            Field::make(t('Scope'), PermissionTree::make('publicSchemaScope')->groups($this->gql->getSchemaPermissionGroups()))
                ->fieldset()
                ->instructions(t('Choose what anyone can query without a token.')),
        ];
    }

    /**
     * @param  list<string>  $current
     * @param  array<int, string>  $submitted
     */
    private function scopeChanged(array $current, array $submitted): bool
    {
        return array_diff($current, $submitted) !== [] || array_diff($submitted, $current) !== [];
    }

    private function schemasTable(): Table
    {
        $editable = $this->generalConfig->allowAdminChanges;
        $schemas = array_values(array_filter($this->gql->getSchemas(), fn (GqlSchema $schema): bool => ! $schema->isPublic));

        return Table::make('graphql-schemas')
            ->columns([
                ['key' => 'name', 'label' => t('Name')],
                ['key' => 'scope', 'label' => t('Scope')],
            ])
            ->rows(array_map(fn (GqlSchema $schema): array => [
                'id' => $schema->id,
                'name' => [
                    'label' => $schema->name,
                    'url' => route('craft.cp.settings.graphql.schemas.edit', ['schemaId' => $schema->id]),
                ],
                'scope' => $this->summarizeScope($schema->scope),
                '_deletable' => $editable,
                ...($editable ? [
                    '_deleteUrl' => route('craft.cp.settings.graphql.schemas.destroy', ['schemaId' => $schema->id]),
                    '_deleteConfirmMessage' => t('Are you sure you want to delete the “{name}” schema?', ['name' => $schema->name]),
                ] : []),
            ], $schemas))
            ->emptyMessage(t('No schemas exist yet.'))
            ->when($editable, fn (Table $table): Table => $table
                ->createAction(t('New schema'), route('craft.cp.settings.graphql.schemas.create'))
                ->createActionPosition(CreateActionPosition::End)
                ->deletable()
                ->deletionBlockers('graphql-schema'));
    }

    /**
     * A short summary of what a schema's scope includes, such as “3 queries, 1 mutation”.
     *
     * @param  list<string>  $scope
     */
    private function summarizeScope(array $scope): string
    {
        $counts = collect($scope)
            ->map(fn (string $component): string => match (true) {
                str_starts_with($component, 'directive:') => 'directives',
                str_ends_with($component, ':read') => 'queries',
                default => 'mutations',
            })
            ->countBy();

        $parts = array_filter([
            $counts->has('queries') ? t('{num, number} {num, plural, =1{query} other{queries}}', ['num' => $counts['queries']]) : null,
            $counts->has('mutations') ? t('{num, number} {num, plural, =1{mutation} other{mutations}}', ['num' => $counts['mutations']]) : null,
            $counts->has('directives') ? t('{num, number} {num, plural, =1{directive} other{directives}}', ['num' => $counts['directives']]) : null,
        ]);

        return $parts === [] ? t('Empty') : implode(', ', $parts);
    }
}
