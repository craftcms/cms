<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Http\Controllers;

use Closure;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Sitemaps;
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * Handles Settings → Sitemaps, which edits the `sitemaps` project config: whether Craft serves sitemaps, the number of
 * URLs on each sitemap page, and a condition for each element type that sitemap sources list, which limits the elements
 * they list.
 *
 * @since 6.0.0
 */
readonly class SettingsController
{
    use RespondsWithFlash;

    public function __construct(
        private Conditions $conditions,
        private GeneralConfig $generalConfig,
        private ProjectConfig $projectConfig,
        private SitemapSources $sources,
        private Sitemaps $sitemaps,
        private Sites $sites,
    ) {}

    public function index(): CpScreenResponse
    {
        $editable = $this->generalConfig->allowAdminChanges;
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
        $values = [
            'enabled' => $this->sitemaps->enabled(),
            'pageSize' => $this->projectConfig->get(ProjectConfig::PATH_SITEMAPS.'.pageSize') ?? Sitemaps::DEFAULT_PAGE_SIZE,
            'conditions' => [],
        ];

        $indexUrl = $this->sitemaps->indexUrl($this->sites->getPrimarySite());

        if ($indexUrl !== null && $values['enabled'] && ! $this->generalConfig->headlessMode) {
            $nodes[] = MarkdownContent::make('sitemaps-index-url', t('Search engines can find the sitemap index at {url}.', [
                'url' => "<$indexUrl>",
            ]));
        }

        foreach ($this->elementTypes() as $handle => $elementType) {
            $nodes[] = Field::make(
                t('{type} Criteria', ['type' => $elementType::pluralDisplayName()]),
                ConditionBuilder::make(['conditions', $handle])
                    ->conditionClass($elementType::createCondition()::class)
                    ->forProjectConfig()
                    ->addRuleLabel(t('Add a filter')),
            )->instructions(t('Sitemaps list the live {type} with URLs that match these rules.', [
                'type' => $elementType::pluralLowerDisplayName(),
            ]));
            // Seed the class, so an untouched builder posts back a config that carries it
            $values['conditions'][$handle] = SitemapSources::conditionConfig(
                $this->projectConfig->get(ProjectConfig::PATH_SITEMAPS.".conditions.$handle")
                    ?? $elementType::createCondition()->getConfig(),
            );
        }

        return new CpScreenResponse()
            ->title(t('Sitemaps'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
                new ActionItem()->label(t('Sitemaps')),
            ])
            ->redirectUrl('settings')
            ->ui(Ui::make(array_values(array_filter($nodes))), new UiContext(
                values: $values,
                mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly,
            ), props: [
                'readOnly' => ! $editable,
                'submit' => [
                    'method' => 'post',
                    'url' => route('craft.cp.settings.sitemaps.store'),
                ],
            ]);
    }

    public function store(Request $request): Response
    {
        $elementTypes = $this->elementTypes();
        $posted = $request->validate([
            'enabled' => ['required', 'boolean'],
            'pageSize' => ['required', 'integer', 'min:1', 'max:50000'],
            'conditions' => ['nullable', 'array'],
            ...array_combine(
                array_map(fn (string $handle) => "conditions.$handle", array_keys($elementTypes)),
                array_map(fn (string $elementType) => ['nullable', 'array', $this->conditionRule($elementType)], $elementTypes),
            ),
        ]);

        $settings = [];
        $conditions = [];

        foreach (array_keys($elementTypes) as $handle) {
            $config = $posted['conditions'][$handle] ?? null;

            if (! is_array($config) || ! isset($config['class'])) {
                continue;
            }

            $config = $this->conditions->createCondition(SitemapSources::conditionConfig($config))->getConfig();

            // A condition without rules matches every element, so there's nothing to store
            if (($config['conditionRules']['rules'] ?? []) !== []) {
                $conditions[$handle] = $config;
            }
        }

        // Only settings that differ from the defaults are stored
        if (! $request->boolean('enabled')) {
            $settings['enabled'] = false;
        }

        if ((int) $posted['pageSize'] !== Sitemaps::DEFAULT_PAGE_SIZE) {
            $settings['pageSize'] = (int) $posted['pageSize'];
        }

        if ($conditions !== []) {
            $settings['conditions'] = $conditions;
        }

        if ($settings !== []) {
            $this->projectConfig->set(ProjectConfig::PATH_SITEMAPS, $settings, 'Update sitemap settings.');
        } else {
            $this->projectConfig->remove(ProjectConfig::PATH_SITEMAPS, 'Update sitemap settings.');
        }

        return $this->asSuccess(t('Sitemap settings saved.'));
    }

    /**
     * Returns the element types that sitemap sources list and that have a reference handle, which keys their
     * conditions.
     *
     * @return array<string, class-string<ElementInterface>>
     */
    private function elementTypes(): array
    {
        return $this->sources->sources()
            ->map(fn (SitemapSourceInterface $source) => $source->elementType())
            ->filter(fn (?string $elementType) => $elementType !== null && $elementType::refHandle() !== null)
            ->unique()
            ->keyBy(fn (string $elementType) => $elementType::refHandle())
            ->all();
    }

    /**
     * @param  class-string<ElementInterface>  $elementType
     */
    private function conditionRule(string $elementType): Closure
    {
        return function (string $attribute, mixed $config, Closure $fail) use ($elementType): void {
            if (! is_array($config) || ! isset($config['class'])) {
                return;
            }

            try {
                $condition = $this->conditions->createCondition(SitemapSources::conditionConfig($config));
            } catch (InvalidArgumentException) {
                $condition = null;
            }

            if (! $condition instanceof ElementCondition || $condition->elementType !== $elementType) {
                $fail(t('The condition isn’t valid.'));
            }
        };
    }
}
