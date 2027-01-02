<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Http\Controllers;

use Closure;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\Sitemaps;
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * Handles Settings → Sitemaps, which edits the `sitemaps` project config: whether Craft serves sitemaps, the number of
 * URLs on each sitemap page, and for each sitemap source, whether the sitemaps include it and a condition that limits
 * the elements it lists.
 *
 * @since 6.0.0
 */
readonly class SettingsController
{
    use RespondsWithFlash;

    public function __construct(
        private GeneralConfig $generalConfig,
        private ProjectConfig $projectConfig,
        private SitemapSources $sources,
        private Sitemaps $sitemaps,
        private Sites $sites,
        private UiResolver $uiResolver,
    ) {}

    public function index(): CpScreenResponse
    {
        $editable = $this->generalConfig->allowAdminChanges;
        $values = [
            'enabled' => $this->sitemaps->enabled(),
            'pageSize' => Sitemaps::pageSize(),
            'sources' => [],
        ];

        foreach ($this->sources->sources() as $source) {
            $elementType = $source instanceof ElementSitemapSourceInterface ? $source->elementType() : null;
            $values['sources'][$source->handle()] = array_filter([
                'enabled' => $this->sources->enabled($source),
                // Seed the class, so an untouched builder posts back a config that carries it
                'condition' => $elementType !== null ? SitemapSources::conditionConfig(
                    $this->projectConfig->get(ProjectConfig::PATH_SITEMAPS.".sources.{$source->handle()}.condition")
                        ?? $elementType::createCondition()->getConfig(),
                ) : null,
            ], fn (mixed $value): bool => $value !== null);
        }

        return new CpScreenResponse()
            ->title(t('Sitemaps'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
                new ActionItem()->label(t('Sitemaps')),
            ])
            ->redirectUrl('settings')
            ->ui($this->ui($values), new UiContext(
                values: $values,
                mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly,
                refreshable: $editable,
            ), props: [
                'readOnly' => ! $editable,
                'refreshUrl' => $editable ? route('craft.cp.settings.sitemaps.render-ui') : null,
                'submit' => [
                    'method' => 'post',
                    'url' => route('craft.cp.settings.sitemaps.store'),
                ],
            ]);
    }

    /** Rebuilds the settings Ui for the submitted form values, so each source's condition follows its toggle. */
    public function renderUi(Request $request): JsonResponse
    {
        $request->validate([
            'values' => ['required', 'array'],
            'scope' => ['present', 'array', 'size:0'],
        ]);

        $values = $request->array('values');

        return new JsonResponse([
            'ui' => $this->uiResolver->resolve($this->ui($values), new UiContext(
                values: $values,
                refreshable: true,
            )),
        ]);
    }

    public function store(Request $request): Response
    {
        $sources = $this->sources->sources();
        $rules = [
            'enabled' => ['required', 'boolean'],
            'pageSize' => ['required', 'integer', 'min:1', 'max:'.Sitemaps::MAX_PAGE_SIZE],
            'sources' => ['nullable', 'array'],
        ];

        foreach ($sources as $key => $source) {
            $rules["sources.$key.enabled"] = ['nullable', 'boolean'];

            if ($source instanceof ElementSitemapSourceInterface) {
                $rules["sources.$key.condition"] = ['nullable', 'array', $this->conditionRule($source)];
            }
        }

        $posted = $request->validate($rules);

        $this->sitemaps->saveSettings(
            enabled: $request->boolean('enabled'),
            pageSize: (int) $posted['pageSize'],
            sources: $sources->map(fn ($source, string $key): array => array_filter([
                'enabled' => $request->boolean("sources.$key.enabled", $source->enabledByDefault()),
                'condition' => $posted['sources'][$key]['condition'] ?? null,
            ], fn (mixed $value): bool => $value !== null))->all(),
        );

        return $this->asSuccess(t('Sitemap settings saved.'));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function ui(array $values): Ui
    {
        $nodes = [
            $this->generalConfig->headlessMode
                ? Callout::make('sitemaps-headless', t('Craft doesn’t serve sitemaps in headless mode. Front ends can get them with the {query} GraphQL query.', [
                    'query' => '`sitemap`',
                ]))
                : null,
            Field::make(t('Enable sitemaps'), Lightswitch::make('enabled'))
                ->instructions(t('Whether Craft serves XML sitemaps at `sitemap.xml`.')),
            Field::make(t('URLs per Page'), Number::make('pageSize')->size(6))
                ->required()
                ->instructions(t('How many URLs each sitemap page lists. Search engines accept up to 50,000, but Craft builds and caches smaller pages faster.')),
        ];

        $indexUrl = $this->sitemaps->indexUrl($this->sites->getPrimarySite());

        if ($indexUrl !== null && ($values['enabled'] ?? true) && ! $this->generalConfig->headlessMode) {
            $nodes[] = MarkdownContent::make('sitemaps-index-url', t('Search engines can find the sitemap index at {url}.', [
                'url' => "<$indexUrl>",
            ]));
        }

        foreach ($this->sources->sources() as $source) {
            $key = $source->handle();
            $elementType = $source instanceof ElementSitemapSourceInterface ? $source->elementType() : null;
            $enabled = (bool) ($values['sources'][$key]['enabled'] ?? true);
            $rules = $values['sources'][$key]['condition']['conditionRules']['rules'] ?? [];
            $group = Group::make("sitemap-source-$key")
                ->label($source->name())
                ->collapsible()
                ->expandable($enabled && $elementType !== null)
                ->summary(match (true) {
                    ! $enabled => t('Not included'),
                    is_array($rules) && $rules !== [] => t('{num, number} {num, plural, =1{filter} other{filters}}', ['num' => count($rules)]),
                    $elementType === null => t('Included'),
                    default => t('All {type}', ['type' => $elementType::pluralLowerDisplayName()]),
                })
                ->header(Field::make(t('Include {name} in sitemaps', ['name' => $source->name()]), Lightswitch::make(['sources', $key, 'enabled'])->reactive())->labelSrOnly())
                ->dependsOn(['sources', $key, 'enabled']);

            if ($elementType !== null) {
                // Hidden rather than dropped, so turning the source back on keeps the condition
                $group->add(Field::make(
                    t('{type} Criteria', ['type' => $elementType::displayName()]),
                    ConditionBuilder::make(['sources', $key, 'condition'])
                        ->conditionClass($elementType::createCondition()::class)
                        ->forProjectConfig()
                        ->addRuleLabel(t('Add a filter')),
                )->instructions(t('The sitemap includes live {type} that have URLs and match these rules.', [
                    'type' => $elementType::pluralLowerDisplayName(),
                ]))->visible($enabled));
            }

            $nodes[] = $group;
        }

        return Ui::make(array_values(array_filter($nodes)));
    }

    private function conditionRule(ElementSitemapSourceInterface $source): Closure
    {
        return function (string $attribute, mixed $config, Closure $fail) use ($source): void {
            if (! is_array($config) || ! isset($config['class'])) {
                return;
            }

            try {
                $this->sources->createCondition($source, $config);
            } catch (InvalidArgumentException) {
                $fail(t('The condition isn’t valid.'));
            }
        };
    }
}
