<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Users;

it('returns the user field layout', function (): void {
    $layout = app(Users::class)->getFieldLayout();

    expect($layout->type)->toBe(User::class)
        ->and($layout->id)->toBe(app(Fields::class)->getLayoutByType(User::class)->id);
});

it('renders the email address as a link on user cards', function (): void {
    $user = new User(['email' => 'alice@example.com']);
    $layout = app(Users::class)->getFieldLayout()->cardView(['email']);

    expect($layout->getCardBodyElements($user)['email'])->toContain('href="mailto:alice@example.com"');
});
