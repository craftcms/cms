<?php

declare(strict_types=1);

use craft\fields\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\File;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    $this->actingAs(User::findOne());
});

function legacyRelationInputHtml(Users $field): string
{
    return (fn(): string => $this->inputHtml($this->normalizeValue(null, null), null, false))->call($field);
}

it('renders the core element select without an input template', function(): void {
    expect(legacyRelationInputHtml(new Users(['handle' => 'reviewers'])))
        ->toContain('<craft-element-select-input ');
});

it('renders an input template declared by a subclass', function(): void {
    $dir = sys_get_temp_dir() . '/relation-input-' . uniqid();
    mkdir($dir);
    file_put_contents("$dir/input.twig", 'custom input for {{ name }}');
    app(TemplateRoots::class)->register(TemplateMode::Cp, 'relation-input-test', $dir);

    $field = new class(['handle' => 'reviewers']) extends Users {
        protected string $inputTemplate = 'relation-input-test/input.twig';
    };

    expect(legacyRelationInputHtml($field))->toBe('custom input for reviewers');

    File::deleteDirectory($dir);
});

it('still serves the legacy element select template for plugin inputs that extend it', function(): void {
    $field = new class(['handle' => 'reviewers']) extends Users {
        protected string $inputTemplate = '_includes/forms/elementSelect.twig';
    };

    // The template still renders for a subclass that points at it, and now
    // boots through the custom element rather than an inline
    // `new Craft.BaseElementSelectInput(…)`. A plugin's own class rides along
    // as `input-class`.
    expect(legacyRelationInputHtml($field))
        ->toContain('class="elementselect"')
        ->toContain('<craft-element-select-input');
});
