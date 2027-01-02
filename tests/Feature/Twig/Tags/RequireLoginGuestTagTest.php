<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateManager;
use Twig\Error\RuntimeError;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->manager = app(TemplateManager::class);
});

describe('requireLogin', function (): void {
    it('renders normally when user is logged in', function (): void {
        actingAs(User::find()->one());

        $result = $this->manager->renderString('{% requireLogin %}Protected content');

        expect(trim($result))->toBe('Protected content');
    });

    it('throws when user is a guest', function (): void {
        $this->manager->renderString('{% requireLogin %}');
    })->throws(RuntimeError::class);
});

describe('requireGuest', function (): void {
    it('renders normally when user is a guest', function (): void {
        $result = $this->manager->renderString('{% requireGuest %}Guest content');

        expect(trim($result))->toBe('Guest content');
    });

    it('throws when user is logged in', function (): void {
        actingAs(User::find()->one());

        $this->manager->renderString('{% requireGuest %}');
    })->throws(RuntimeError::class);
});
