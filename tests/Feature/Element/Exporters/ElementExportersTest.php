<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Contracts\ElementExporterInterface;
use CraftCms\Cms\Element\ElementExporters;
use CraftCms\Cms\Element\Events\ElementExportersResolving;
use CraftCms\Cms\Element\Exporters\Expanded;
use CraftCms\Cms\Element\Exporters\Raw;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Formats\Yaml;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    actingAs(User::findOne());

    $this->elementExporters = app(ElementExporters::class);
});

it('creates exporters from strings, arrays, and existing instances', function () {
    $fromString = $this->elementExporters->createExporter(Raw::class, Entry::class);
    $fromArray = $this->elementExporters->createExporter([
        'type' => Raw::class,
    ], Entry::class);
    $existing = new Raw;
    $fromInstance = $this->elementExporters->createExporter($existing, Entry::class);

    expect($fromString)->toBeInstanceOf(Raw::class)
        ->and($fromString->getFilename())->toBe('entries')
        ->and($fromArray)->toBeInstanceOf(Raw::class)
        ->and($fromArray->getFilename())->toBe('entries')
        ->and($fromInstance)->toBe($existing)
        ->and($fromInstance->getFilename())->toBe('entries');
});

it('resolves canonical exporters for a source', function () {
    $exporters = $this->elementExporters->availableExporters(Entry::class, '*');
    $types = array_map(fn (ElementExporterInterface $exporter) => $exporter::class, $exporters);

    expect($types)->toBe([
        Raw::class,
        Expanded::class,
    ]);
});

it('serializes exporter configs for the control panel', function () {
    $serialized = $this->elementExporters->serializeExporters(
        $this->elementExporters->availableExporters(Entry::class, '*'),
    );

    expect($serialized)->toBe([
        [
            'type' => Raw::class,
            'name' => Raw::displayName(),
            'formattable' => true,
        ],
        [
            'type' => Expanded::class,
            'name' => Expanded::displayName(),
            'formattable' => true,
        ],
    ]);
});

it('resolves a cloned matching exporter and returns null when missing', function () {
    $exporters = $this->elementExporters->availableExporters(Entry::class, '*');

    $resolved = $this->elementExporters->resolveExporter($exporters, Raw::class);
    $missing = $this->elementExporters->resolveExporter($exporters, 'App\\MissingExporter');

    expect($resolved)->toBeInstanceOf(Raw::class)
        ->and($resolved)->not->toBe($exporters[0])
        ->and($missing)->toBeNull();
});

it('honors register exporters listeners when building available exporters', function () {
    $customExporter = new class extends Raw
    {
        public static function displayName(): string
        {
            return 'Custom';
        }
    };

    Event::listen(function (ElementExportersResolving $event) use ($customExporter) {
        if ($event->elementType === Entry::class) {
            $event->exporters[] = clone $customExporter;
        }
    });

    $exporters = $this->elementExporters->availableExporters(Entry::class, '*');

    expect(array_map(fn (ElementExporterInterface $exporter) => $exporter::class, $exporters))
        ->toContain($customExporter::class);
});

it('serializes each index export type with the formats it can be written as', function () {
    $ods = new class extends Yaml
    {
        public static function displayName(): string
        {
            return 'ODS';
        }

        public static function extension(): string
        {
            return 'ods';
        }
    };
    app(ExportFormats::class)->register($ods::class);
    $ownFile = new class extends Raw
    {
        public static function isFormattable(): bool
        {
            return false;
        }
    };

    $serialized = collect($this->elementExporters->serializeIndexExporters([new Expanded, $ownFile]))
        ->mapWithKeys(fn (array $exporter): array => [$exporter['type'] => array_column($exporter['formats'], 'name', 'extension')]);

    $builtIn = ['csv' => 'CSV', 'xlsx' => 'XLSX', 'json' => 'JSON', 'xml' => 'XML', 'yaml' => 'YAML'];

    expect($serialized->all())->toBe([
        ElementExporters::VISIBLE_COLUMNS => [...$builtIn, 'craft.json' => 'Craft (for Import)', 'ods' => 'ODS'],
        ElementExporters::ALL_COLUMNS => [...$builtIn, 'craft.json' => 'Craft (for Import)', 'ods' => 'ODS'],
        Expanded::class => $builtIn,
        $ownFile::class => [],
    ]);
});
