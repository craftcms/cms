<?php

declare(strict_types=1);

use craft\web\assets\axios\AxiosAsset;
use craft\web\assets\cp\CpAsset;
use craft\web\assets\jquery\JqueryAsset;
use craft\web\assets\xregexp\XregexpAsset;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Cms\View\HtmlStack as HtmlStackService;
use CraftCms\Yii2Adapter\Http\RegisterLegacyCompatAssets;
use Illuminate\Http\Request;
use yii\web\AssetBundle;
use yii\web\JqueryAsset as YiiJqueryAsset;

use function CraftCms\Cms\cp_url;

class CpAssetDependentAssetBundle extends AssetBundle
{
    #[Override]
    public $baseUrl = 'https://example.test/assets';

    #[Override]
    public $depends = [
        CpAsset::class,
    ];

    #[Override]
    public $js = [
        'dependent.js',
    ];
}

class YiiJqueryDependentAssetBundle extends AssetBundle
{
    #[Override]
    public $baseUrl = 'https://example.test/assets';

    #[Override]
    public $depends = [
        YiiJqueryAsset::class,
    ];

    #[Override]
    public $js = [
        'depends-on-yii-jquery.js',
    ];
}

class CraftJqueryDependentAssetBundle extends AssetBundle
{
    #[Override]
    public $baseUrl = 'https://example.test/assets';

    #[Override]
    public $depends = [
        JqueryAsset::class,
    ];

    #[Override]
    public $js = [
        'depends-on-craft-jquery.js',
    ];
}

class CraftAxiosDependentAssetBundle extends AssetBundle
{
    #[Override]
    public $baseUrl = 'https://example.test/assets';

    #[Override]
    public $depends = [
        AxiosAsset::class,
    ];

    #[Override]
    public $js = [
        'depends-on-craft-axios.js',
    ];
}

beforeEach(function(): void {
    $this->withoutVite();

    HtmlStack::clear();

    $view = Craft::$app->getView();
    $view->assetBundles = [];
    $view->registeredAssetBundles = [];
    $view->registeredJsFiles = [];
});

it('renders the internal CP asset files before Yii asset bundle dependents', function(): void {
    $view = Craft::$app->getView();

    $view->registerAssetBundle(CpAssetDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect($html)->toContain('legacy/jquery/dist/jquery.js')
        ->and($html)->toContain('https://example.test/assets/dependent.js')
        ->and(strpos($html, 'legacy/jquery/dist/jquery.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/dependent.js'))
        ->and($html)->not->toContain('xregexp-all.js');
});

it('resolves Yii jQuery asset bundles to the internal jQuery asset', function(): void {
    $view = Craft::$app->getView();

    $view->registerAssetBundle(YiiJqueryDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect($html)
        ->toContain('legacy/jquery/dist/jquery.js')
        ->and($html)->toContain('https://example.test/assets/depends-on-yii-jquery.js')
        ->and($html)->toContain('legacy/jquery/dist/jquery-migrate.js')
        ->and(strpos($html, 'legacy/jquery/dist/jquery.js'))->toBeLessThan(strpos($html, 'legacy/jquery/dist/jquery-migrate.js'))
        ->and(strpos($html, 'legacy/jquery/dist/jquery-migrate.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/depends-on-yii-jquery.js'))
        ->and($html)->not->toContain('cpresources');
});

it('renders the internal jQuery asset before Craft asset bundle dependents', function(): void {
    $view = Craft::$app->getView();

    $view->registerAssetBundle(CraftJqueryDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect($html)->toContain('legacy/jquery/dist/jquery.js')
        ->and($html)->toContain('https://example.test/assets/depends-on-craft-jquery.js')
        ->and(strpos($html, 'legacy/jquery/dist/jquery.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/depends-on-craft-jquery.js'));
});

it('renders other internal assets before Craft asset bundle dependents', function(): void {
    $view = Craft::$app->getView();

    $view->registerAssetBundle(CraftAxiosDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect($html)->toContain('legacy/axios/dist/axios.js')
        ->and($html)->toContain('https://example.test/assets/depends-on-craft-axios.js')
        ->and(strpos($html, 'legacy/axios/dist/axios.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/depends-on-craft-axios.js'));
});

it('renders the global axios before plugin bundles that only depend on the CP asset', function(): void {
    // Core's CP bundle no longer loads axios; plugins written for Craft 5 got
    // it implicitly through CpAsset, so the adapter registers it for CP requests.
    app(RegisterLegacyCompatAssets::class)->handle(Request::create(cp_url('dashboard')), fn(): null => null);

    $view = Craft::$app->getView();
    $view->registerAssetBundle(CpAssetDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect($html)->toContain('legacy/axios/dist/axios.js')
        ->and(strpos($html, 'legacy/axios/dist/axios.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/dependent.js'));
});

it('does not register the global axios outside the control panel', function(): void {
    app(RegisterLegacyCompatAssets::class)->handle(Request::create('/'), fn(): null => null);

    $view = Craft::$app->getView();
    $view->registerAssetBundle(CpAssetDependentAssetBundle::class);

    expect($view->placeholderHtml()['bodyEndHtml'])->not->toContain('legacy/axios/dist/axios.js');
});

it('renders Craft.js before plugin bundles that depend on the CP asset outside the control panel', function(): void {
    app(RegisterLegacyCompatAssets::class)->handle(Request::create('/'), fn(): null => null);

    $view = Craft::$app->getView();
    $view->registerAssetBundle(CpAssetDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect($html)->toContain('legacy/cpcompat/dist/craft.js')
        ->and(strpos($html, 'legacy/cpcompat/dist/craft.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/dependent.js'))
        ->and($html)->toContain('legacy/jqueryui/dist/jquery-ui.js')
        ->and($html)->not->toContain('legacy/cpcompat/dist/ui.js');
});

it('renders Craft.js once, before the frozen legacy CP scripts, in the control panel', function(): void {
    app(RegisterLegacyCompatAssets::class)->handle(Request::create(cp_url('dashboard')), fn(): null => null);

    $view = Craft::$app->getView();
    $view->registerAssetBundle(CpAssetDependentAssetBundle::class);

    $html = $view->placeholderHtml()['bodyEndHtml'];

    expect(substr_count($html, 'legacy/cpcompat/dist/craft.js'))->toBe(1)
        ->and(strpos($html, 'legacy/cpcompat/dist/craft.js'))->toBeLessThan(strpos($html, 'legacy/cpcompat/dist/ui.js'))
        // Craft 5's `Craft.publishableSections`, ahead of the legacy and plugin scripts that read it
        ->and($html)->toContain('legacy/cpcompat/dist/publishable-sections.js')
        ->and(strpos($html, 'legacy/cpcompat/dist/publishable-sections.js'))->toBeLessThan(strpos($html, 'legacy/cpcompat/dist/element-index.js'))
        ->and(strpos($html, 'legacy/cpcompat/dist/publishable-sections.js'))->toBeLessThan(strpos($html, 'https://example.test/assets/dependent.js'));
});

it('registers the XRegExp compatibility asset', function(): void {
    $view = Craft::$app->getView();

    $view->registerAssetBundle(XregexpAsset::class);

    expect($view->placeholderHtml()['bodyEndHtml'])->toContain('xregexp-all.js');
});

it('uses the current scoped HtmlStack after scoped instances are flushed', function(): void {
    $view = Craft::$app->getView();

    app(HtmlStackService::class)->js('window.firstScopedStack = true', Position::Head);
    expect($view->placeholderHtml()['headHtml'])->toContain('window.firstScopedStack = true;');

    app()->forgetScopedInstances();

    app(HtmlStackService::class)->js('window.secondScopedStack = true', Position::Head);
    $html = $view->placeholderHtml()['headHtml'];

    expect($html)
        ->toContain('window.secondScopedStack = true;')
        ->not->toContain('window.firstScopedStack = true;');
});

it('writes the window.Craft config for the Craft 5 CP bundle only outside the control panel', function(bool $isCpRequest): void {
    // Control panel documents write the config from their own layout.
    request()->attributes->set('isCpRequest', $isCpRequest);
    $view = Craft::$app->getView();

    $view->registerAssetBundle(\craft\web\assets\cp\CpAsset::class);

    $html = $view->placeholderHtml()['headHtml'];

    expect(str_contains($html, 'window.Craft = Object.assign(window.Craft || {}, {"'))->toBe(!$isCpRequest);
})->with(['front end' => false, 'control panel' => true]);
