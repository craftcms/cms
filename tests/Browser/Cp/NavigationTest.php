<?php

declare(strict_types=1);

use CraftCms\Cms\User\Models\User;

use function Pest\Laravel\actingAs;

beforeEach(fn () => actingAs(User::first()));

it('takes each primary navigation item to its page', function (string $item, string $heading): void {
    visitCp('myaccount')
        ->click("nav[aria-label=\"Primary\"] >> role=link[name=\"$item\"]")
        ->assertSeeIn('#main h1', $heading);
})->with([
    'Dashboard' => ['Dashboard', 'Dashboard'],
    'Users' => ['Users', 'Users'],
    'Utilities' => ['Utilities', 'System Report'],
    'Settings' => ['Settings', 'Settings'],
]);

it('marks the current page in the primary navigation', function (): void {
    visitCp('settings')
        ->assertAttribute('nav[aria-label="Primary"] >> role=link[name="Settings"]', 'aria-current', 'page');
});

it('focuses the skip link first', function (): void {
    visitCp('dashboard')
        ->keys('html > body', 'Tab')
        ->assertScript('document.activeElement.textContent.trim()', 'Skip to main section');
});

it('moves focus to the main section from the skip link', function (string $path, string $target): void {
    // GraphiQL is only available while the GraphQL API is enabled
    enableGql();

    visitCp($path)
        ->keys('role=link[name="Skip to main section"]', 'Enter')
        ->assertScript('document.activeElement.id', $target);
})->with([
    'without a secondary navigation' => ['dashboard', 'content-main'],
    'past the secondary navigation' => ['settings/users', 'content-main'],
    'on a page with its own main landmark' => ['graphql/explore', 'content-main'],
]);
