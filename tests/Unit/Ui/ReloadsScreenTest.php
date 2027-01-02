<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;

it('tells the client which controls fetch the screen again when they change', function (): void {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Field::make('Language', Text::make('language')->reloadsScreen()),
        Field::make('Subject', Text::make('subject')),
    ]), new UiContext);

    expect($payload->nodes[0]->control?->jsonSerialize()['reloadsScreen'] ?? null)->toBeTrue()
        ->and($payload->nodes[1]->control?->jsonSerialize())->not->toHaveKey('reloadsScreen');
});
