<?php

declare(strict_types=1);

use CraftCms\Cms\Component\Contracts\Statusable;
use CraftCms\Cms\Cp\Html\StatusHtml;
use CraftCms\Cms\Shared\Enums\Color;

describe('statusIndicatorHtml', function (): void {
    it('renders the draft icon for draft status', function (): void {
        $html = app(StatusHtml::class)->statusIndicatorHtml('draft');

        expect($html)->toContain('<craft-icon')
            ->and($html)->toContain('name="scribble"')
            ->and($html)->toContain('label="Status: Draft"');
    });

    it('renders standard status class and aria label', function (): void {
        $html = app(StatusHtml::class)->statusIndicatorHtml('enabled', [
            'label' => 'Enabled',
        ]);

        expect($html)->toContain('fill="enabled"')
            ->and($html)->toContain('label="Status: Enabled"')
            ->and($html)->toContain('shape="circle"')
            ->and($html)->not->toContain('appearance=');
    });

    it('fills each state with its status colors', function (string $status, string $fill): void {
        expect(app(StatusHtml::class)->statusIndicatorHtml($status))->toContain("fill=\"$fill\"");
    })->with([
        ['live', 'live'],
        ['active', 'enabled'],
        ['pending', 'pending'],
        ['suspended', 'expired'],
        ['disabled', 'disabled'],
        ['inactive', 'disabled'],
        ['warning', 'warning'],
        ['amber', 'amber'],
    ]);

    it('fills any other state with the color it names, or gray', function (string $status, string $fill): void {
        expect(app(StatusHtml::class)->statusIndicatorHtml($status))->toContain("fill=\"$fill\"");
    })->with([
        ['turquoise', 'teal'],
        ['grey', 'gray'],
        ['red', 'red'],
        ['unknown', 'gray'],
    ]);

    it('passes an appearance through to the indicator', function (): void {
        $html = app(StatusHtml::class)->statusIndicatorHtml('enabled', appearance: 'solid');

        expect($html)->toContain('appearance="solid"');
    });
});

describe('component status helpers', function (): void {
    it('renders status indicator from component statuses', function (): void {
        $component = new class implements Statusable
        {
            public static function statuses(): array
            {
                return ['pending' => ['label' => 'Pending', 'color' => Color::Yellow]];
            }

            public function getStatus(): string
            {
                return 'pending';
            }
        };

        $html = app(StatusHtml::class)->componentStatusIndicatorHtml($component);

        expect($html)->toContain('fill="yellow"')
            ->and($html)->toContain('label="Status: Pending"')
            ->and($html)->toContain('shape="triangle"');
    });

    it('renders no status indicator for components without a status', function (): void {
        $component = new class implements Statusable
        {
            public static function statuses(): array
            {
                return ['pending' => ['label' => 'Pending', 'color' => Color::Yellow]];
            }

            public function getStatus(): ?string
            {
                return null;
            }
        };

        expect(app(StatusHtml::class)->componentStatusIndicatorHtml($component))->toBeNull();
    });

    it('renders component status label and edited status label', function (): void {
        $component = new class implements Statusable
        {
            public static function statuses(): array
            {
                return ['pending' => ['label' => 'Pending', 'color' => Color::Yellow]];
            }

            public function getStatus(): string
            {
                return 'pending';
            }
        };

        $statusHtml = app(StatusHtml::class);
        $labelHtml = $statusHtml->componentStatusLabelHtml($component);
        $editedHtml = $statusHtml->editedStatusLabelHtml();

        expect($labelHtml)->toContain('<craft-badge')
            ->and($labelHtml)->toContain('fill="yellow"')
            ->and($labelHtml)->toContain('shape="triangle"')
            ->and($labelHtml)->toContain('Pending')
            ->and($editedHtml)->toContain('<craft-badge')
            ->and($editedHtml)->toContain('slot="prefix"')
            ->and($editedHtml)->toContain('Edited');
    });
});
