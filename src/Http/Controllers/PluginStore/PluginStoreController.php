<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\PluginStore;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\TerminalCommands;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Edition;
use CraftCms\Cms\License\License;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\PHP;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @since 6.0.0
 */
readonly class PluginStoreController
{
    public function index(): InertiaResponse
    {
        return $this->render('plugin-store/Index');
    }

    public function category(int $id): InertiaResponse
    {
        return $this->render('plugin-store/Category', ['categoryId' => $id]);
    }

    public function featured(string $handle): InertiaResponse
    {
        return $this->render('plugin-store/Featured', ['handle' => $handle]);
    }

    public function developer(int $id): InertiaResponse
    {
        return $this->render('plugin-store/Developer', ['developerId' => $id]);
    }

    public function search(Request $request): InertiaResponse
    {
        return $this->render('plugin-store/Search', ['query' => trim((string) $request->query('q', ''))]);
    }

    public function plugin(string $handle, string $tab = 'overview'): InertiaResponse
    {
        return $this->render('plugin-store/Plugin', ['handle' => $handle, 'tab' => $tab]);
    }

    /**
     * Adds a plugin edition to the cart, for links from license notices.
     */
    public function buy(string $handle, ?string $edition = null): InertiaResponse
    {
        return $this->render('plugin-store/Buy', ['handle' => $handle, 'edition' => $edition]);
    }

    public function upgradeCraft(): InertiaResponse
    {
        return $this->render('plugin-store/UpgradeCraft', ['title' => t('Upgrade Craft CMS')]);
    }

    public function buyAllTrials(): InertiaResponse
    {
        return $this->render('plugin-store/Buy', ['handle' => null, 'edition' => null]);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function render(string $component, array $props = []): InertiaResponse
    {
        return Inertia::render($component, [
            'title' => t('Plugin Store'),
            // The secondary nav's selected item follows this in the trail.
            'crumbs' => [
                new ActionItem()->label(t('Plugin Store'))->href(Url::cpUrl('plugin-store')),
            ],
            'context' => $this->context(),
            ...$props,
        ]);
    }

    /**
     * What the store needs to know about this install to decide which plugins it can offer.
     *
     * @return array{edition: string, licensedEdition: string|null, editions: list<string>, canTestEditions: bool, phpVersion: string, composerPhpVersion: string|null, yii2AdapterRequired: bool, allowUpdates: bool, allowPurchases: bool, cmsLicenseKey: string|null, craftIdEndpoint: string, pluginInstallCommand: string, composerExecutable: string}
     */
    private function context(): array
    {
        $generalConfig = app(GeneralConfig::class);
        $terminalCommands = app(TerminalCommands::class);
        $composerConfig = app(Composer::class)->getConfig();
        $allowPurchases = $generalConfig->allowUpdates && $generalConfig->allowAdminChanges && request()->craftUser()?->can('performUpdates');

        return [
            'edition' => Edition::get()->handle(),
            'licensedEdition' => Edition::getLicensed()?->handle(),
            'editions' => array_map(fn (Edition $edition): string => $edition->handle(), Edition::cases()),
            'canTestEditions' => Edition::canTest(),
            'phpVersion' => PHP::version(),
            'composerPhpVersion' => $composerConfig['config']['platform']['php'] ?? null,
            'yii2AdapterRequired' => isset($composerConfig['require']['craftcms/yii2-adapter']),
            'allowUpdates' => $allowPurchases && app(Composer::class)->getIsAvailableForUi(),
            'allowPurchases' => $allowPurchases,
            // Ties cart items to this install's license, and checkout hands the cart to Craft Console.
            'cmsLicenseKey' => app(License::class)->key(),
            'craftIdEndpoint' => Api::craftIdEndpoint(),
            // Installation instructions use the local development environment’s wrappers, such as `ddev artisan`.
            'pluginInstallCommand' => $terminalCommands->craft('plugin:install'),
            'composerExecutable' => $terminalCommands->composerExecutable(),
        ];
    }
}
