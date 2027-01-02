<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateManager;
use Twig\Error\RuntimeError;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->manager = app(TemplateManager::class);
});

describe('requireAdmin', function (): void {
    it('renders normally when user is an admin', function (): void {
        actingAs(User::find()->one());

        $result = $this->manager->renderString('{% requireAdmin %}Admin content');

        expect(trim($result))->toBe('Admin content');
    });

    it('throws ForbiddenHttpException when user is not an admin', function (): void {
        $user = CraftCms\Cms\User\Models\User::factory()->create(['admin' => false])->asElement();
        actingAs($user);

        $this->manager->renderString('{% requireAdmin %}');
    })->throws(RuntimeError::class);
});

describe('requirePermission', function (): void {
    it('throws when user lacks the permission', function (): void {
        $user = CraftCms\Cms\User\Models\User::factory()->create(['admin' => false])->asElement();
        actingAs($user);

        $this->manager->renderString('{% requirePermission "editEntries" %}');
    })->throws(RuntimeError::class);

    it('renders normally when user is admin', function (): void {
        actingAs(User::find()->one());

        $result = $this->manager->renderString('{% requirePermission "editEntries" %}Allowed');

        expect(trim($result))->toBe('Allowed');
    });
});
