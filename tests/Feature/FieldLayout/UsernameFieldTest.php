<?php

declare(strict_types=1);

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Edition;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\Users\UsernameField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Symfony\Component\DomCrawler\Crawler;

use function Pest\Laravel\actingAs;

/** The username field's rendered text input. */
function renderedUsernameInput(UsernameField $field, User $user): Crawler
{
    $context = new UiContext;
    $node = $field->uiNode(new FieldLayoutElementContext($user, $context));
    $payload = app(UiResolver::class)->resolve(Ui::make([$node]), $context);
    $input = new Crawler(app(UiHtmlRenderer::class)->render($payload))->filter('input[type="text"]');

    expect($input)->toHaveCount(1);

    return $input;
}

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    app(GeneralConfig::class)->users->useEmailAsUsername = false;

    $this->editor = UserModel::factory()
        ->withPermissions(['accessCp', 'viewUsers', 'editUsers'])
        ->createElement();
});

it('shows other users’ usernames as read-only to non-admins', function (): void {
    actingAs($this->editor);

    $input = renderedUsernameInput(new UsernameField, UserModel::factory()->createElement());

    expect($input->attr('readonly'))->not->toBeNull()
        ->and($input->attr('disabled'))->toBeNull()
        ->and($input->attr('name'))->toBeNull();
});

it('lets non-admins edit their own username', function (): void {
    actingAs($this->editor);

    $input = renderedUsernameInput(new UsernameField, $this->editor);

    expect($input->attr('readonly'))->toBeNull()
        ->and($input->attr('disabled'))->toBeNull()
        ->and($input->attr('name'))->toBe('username');
});

it('lets admins edit other users’ usernames', function (): void {
    actingAs(UserModel::factory()->admin()->createElement());

    $input = renderedUsernameInput(new UsernameField, $this->editor);

    expect($input->attr('readonly'))->toBeNull()
        ->and($input->attr('disabled'))->toBeNull()
        ->and($input->attr('name'))->toBe('username');
});

it('keeps a disabled username field disabled for non-admins', function (): void {
    actingAs($this->editor);

    $input = renderedUsernameInput(new UsernameField(['disabled' => true]), UserModel::factory()->createElement());

    expect($input->attr('disabled'))->not->toBeNull()
        ->and($input->attr('readonly'))->toBeNull();
});
