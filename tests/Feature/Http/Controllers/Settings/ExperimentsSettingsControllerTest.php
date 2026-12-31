<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Experiment\Experiment;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\User\Elements\User;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::find()->one());

    // Without Craft's own experiments, so only the test ones are listed
    $this->experiments = app(Experiments::class);
    new ReflectionProperty(Experiments::class, 'experiments')->setValue($this->experiments, []);
});

function registerTestExperiments(Experiments $experiments): void
{
    $experiments->register(new Experiment('alpha', 'Alpha', description: 'Adds `<head>` tags, not <b>bold</b> ones, *alpha* style.', links: [
        'Docs' => 'https://example.com/alpha/docs',
        'Share feedback' => 'https://example.com/alpha',
    ]));
    $experiments->register(new Experiment('beta', 'Beta'));
}

it('lists each experiment with whether it’s installed', function () {
    registerTestExperiments($this->experiments);
    $this->experiments->install('beta');

    get(route('craft.cp.settings.experiments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/Experiments')
            ->where('experiments.0.handle', 'alpha')
            ->where('experiments.0.descriptionHtml', 'Adds <code>&lt;head&gt;</code> tags, not &lt;b&gt;bold&lt;/b&gt; ones, <em>alpha</em> style.')
            ->where('experiments.1.descriptionHtml', null)
            ->where('experiments.0.links', [
                ['label' => 'Docs', 'url' => 'https://example.com/alpha/docs'],
                ['label' => 'Share feedback', 'url' => 'https://example.com/alpha'],
            ])
            ->where('experiments.1.links', [])
            ->where('experiments.0.isInstalled', false)
            ->where('experiments.1.handle', 'beta')
            ->where('experiments.1.isInstalled', true)
            ->where('readOnly', false));
});

it('installs and uninstalls experiments', function () {
    registerTestExperiments($this->experiments);

    post(route('craft.cp.settings.experiments.install', ['handle' => 'alpha']))->assertRedirect();

    expect($this->experiments->isInstalled('alpha'))->toBeTrue()
        ->and($this->experiments->isInstalled('beta'))->toBeFalse();

    post(route('craft.cp.settings.experiments.uninstall', ['handle' => 'alpha']))->assertRedirect();

    expect($this->experiments->isInstalled('alpha'))->toBeFalse();
});

it('returns the updated experiment to Ajax requests', function () {
    registerTestExperiments($this->experiments);

    postJson(route('craft.cp.settings.experiments.install', ['handle' => 'alpha']))
        ->assertOk()
        ->assertJsonPath('experiment.handle', 'alpha')
        ->assertJsonPath('experiment.isInstalled', true);

    postJson(route('craft.cp.settings.experiments.uninstall', ['handle' => 'alpha']))
        ->assertOk()
        ->assertJsonPath('experiment.isInstalled', false);
});

it('keeps an experiment installed and says why when its uninstall is blocked', function () {
    $this->blockReason = 'Wait for alpha to finish.';
    $this->experiments->register(new Experiment('alpha', 'Alpha', uninstallBlocker: fn (): ?string => $this->blockReason));
    $this->experiments->install('alpha');

    postJson(route('craft.cp.settings.experiments.uninstall', ['handle' => 'alpha']))
        ->assertBadRequest()
        ->assertJsonPath('message', 'Wait for alpha to finish.');

    expect($this->experiments->isInstalled('alpha'))->toBeTrue();

    $this->blockReason = null;

    postJson(route('craft.cp.settings.experiments.uninstall', ['handle' => 'alpha']))->assertOk();

    expect($this->experiments->isInstalled('alpha'))->toBeFalse();
});

it('returns a 404 for experiments that aren’t registered', function () {
    post(route('craft.cp.settings.experiments.install', ['handle' => 'missing']))->assertNotFound();
});

it('can’t install experiments when admin changes are disallowed', function () {
    registerTestExperiments($this->experiments);
    Cms::config()->allowAdminChanges = false;

    get(route('craft.cp.settings.experiments.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('readOnly', true));

    post(route('craft.cp.settings.experiments.install', ['handle' => 'alpha']))->assertForbidden();

    expect($this->experiments->isInstalled('alpha'))->toBeFalse();
});

it('links to the page at the end of System only when experiments exist', function () {
    get(route('craft.cp.settings.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('settings.System.general')
            ->missing('settings.System.experiments'));

    registerTestExperiments($this->experiments);

    get(route('craft.cp.settings.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('settings.System', fn ($system): bool => array_key_last($system->all()) === 'experiments')
            ->where('settings.System.experiments.url', fn (string $url): bool => str_ends_with($url, '/settings/experiments')));
});
