<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Events\ElementFieldLayoutsResolving;
use CraftCms\Cms\Element\Events\ElementSourcesResolving;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use Illuminate\Support\Facades\Event;

class TestHasSourcesElement extends Element
{
    #[Override]
    public static function displayName(): string
    {
        return 'Test Element';
    }
}

describe('multiPageSources', function (): void {
    test('returns false by default', function (): void {
        expect(TestHasSourcesElement::multiPageSources())->toBeFalse();
    });
});

describe('sources', function (): void {
    test('returns array for context', function (string $context): void {
        expect(Entry::sources($context))->toBeArray();
    })->with(['index', 'modal', 'field', 'settings']);

    test('memoizes results for same class and context', function (): void {
        $resolvedContexts = [];

        Event::listen(function (ElementSourcesResolving $event) use (&$resolvedContexts): void {
            if ($event->elementType === TestHasSourcesElement::class) {
                $resolvedContexts[] = $event->context;
                $event->sources = [['key' => 'resolved-'.count($resolvedContexts)]];
            }
        });

        TestHasSourcesElement::sources('index');
        $sources = TestHasSourcesElement::sources('index');
        TestHasSourcesElement::sources('modal');

        expect($sources)->toBe([['key' => 'resolved-1']])
            ->and($resolvedContexts)->toBe(['index', 'modal']);
    });

    test('triggers ElementSourcesResolving event', function (): void {
        $eventTriggered = false;

        Event::listen(function (ElementSourcesResolving $event) use (&$eventTriggered): void {
            if ($event->elementType === TestHasSourcesElement::class) {
                $eventTriggered = true;
                $event->sources = [];
            }
        });

        TestHasSourcesElement::sources('modal');

        expect($eventTriggered)->toBeTrue();
    });
});

describe('findSource', function (): void {
    test('returns null by default', function (): void {
        $result = Entry::findSource('nonexistent', 'index');

        expect($result)->toBeNull();
    });
});

describe('sourcePath', function (): void {
    test('returns null by default', function (): void {
        $result = Entry::sourcePath('source', 'step', 'index');

        expect($result)->toBeNull();
    });
});

describe('modifyCustomSource', function (): void {
    test('returns config unchanged by default', function (): void {
        $config = ['key' => 'value', 'nested' => ['array' => true]];
        $result = Entry::modifyCustomSource($config);

        expect($result)->toBe($config);
    });

    test('reads a condition saved as a rule group', function (): void {
        $section = Section::factory()->create(['handle' => 'news']);
        $sectionRule = ['class' => SectionConditionRule::class, 'values' => [$section->uid]];

        // An empty group, as project config stores it once `rules` is dropped.
        expect(Entry::modifyCustomSource(['condition' => ['conditionRules' => ['operator' => 'and']]]))
            ->not->toHaveKey('data');

        expect(Entry::modifyCustomSource([
            'condition' => ['conditionRules' => ['operator' => 'and', 'rules' => [$sectionRule]]],
        ])['data']['handle'] ?? null)->toBe('news');

        // Under “or”, the rule limits some entries, not the whole source.
        expect(Entry::modifyCustomSource([
            'condition' => ['conditionRules' => ['operator' => 'or', 'rules' => [$sectionRule]]],
        ]))->not->toHaveKey('data');

        // Conditions saved before rule groups: a flat list, all required.
        expect(Entry::modifyCustomSource([
            'condition' => ['conditionRules' => [$sectionRule]],
        ])['data']['handle'] ?? null)->toBe('news');
    });
});

describe('fieldLayouts', function (): void {
    test('returns array', function (): void {
        $layouts = Entry::fieldLayouts(null);

        expect($layouts)->toBeArray();
    });

    test('returns array for a single’s source', function (): void {
        $entryType = EntryType::factory()->create();

        $single = Section::factory()->withEntryTypes($entryType)->create([
            'type' => SectionType::Single,
        ]);

        $layouts = Entry::fieldLayouts("section:$single->uid");

        expect($layouts)->toBeArray()
            ->and($layouts)->not()->toBeEmpty();
    });

    test('triggers ElementFieldLayoutsResolving event', function (): void {
        $eventTriggered = false;

        Event::listen(function (ElementFieldLayoutsResolving $event) use (&$eventTriggered): void {
            if ($event->elementType === Entry::class) {
                $eventTriggered = true;
                $event->fieldLayouts = [];
            }
        });

        Entry::fieldLayouts(null);

        expect($eventTriggered)->toBeTrue();
    });
});
