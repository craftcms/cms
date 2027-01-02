<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Controllers\AddressesController;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::find()->one());
});

it('can list fields with a namespace and countryCode', function (): void {
    postJson(action([AddressesController::class, 'fields'], [
        'namespace' => 'test',
        'countryCode' => 'US',
    ]))->assertOk()->assertJsonStructure([
        'fieldsHtml',
        'fieldDefinitions' => [
            '*' => ['name', 'label', 'type', 'visible', 'required'],
        ],
        'headHtml',
        'bodyHtml',
    ]);
});
