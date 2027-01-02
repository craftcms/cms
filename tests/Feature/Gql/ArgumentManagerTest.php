<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Database\ElementRelationParamFilter;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Contracts\ArgumentHandlerInterface;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\GqlArguments;
use CraftCms\Cms\Gql\Handlers\RelatedAssets;
use CraftCms\Cms\Gql\Handlers\RelatedEntries;
use CraftCms\Cms\Gql\Handlers\RelationArgumentHandler;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;

it('supports class and factory handlers registered by argument name', function (): void {
    $registry = app(GqlArguments::class);
    $registry->register('initial', MultiplyArgumentHandler::class);

    expect(new ArgumentManager()->prepareArguments([
        'initial' => 5,
        'multiplier' => 2,
    ]))->toBe([
        'initial' => 5,
        'multiplier' => 2,
        'result' => 10,
    ]);

    $factoryManager = null;
    $factory = function (ArgumentManager $argumentManager) use (&$factoryManager): ReplaceArgumentHandler {
        $factoryManager = $argumentManager;

        return new ReplaceArgumentHandler;
    };
    $registry->register('initial', $factory);
    $argumentManager = new ArgumentManager;

    expect($argumentManager->prepareArguments([
        'initial' => 5,
        'multiplier' => 2,
    ]))->toBe([
        'initial' => 5,
        'multiplier' => 2,
        'result' => 99,
    ])->and($factoryManager)->toBe($argumentManager);
});

it('injects container dependencies into class handlers', function (): void {
    $dependency = new ArgumentHandlerDependency;
    app()->instance(ArgumentHandlerDependency::class, $dependency);
    app(GqlArguments::class)->register('containerBuilt', ContainerBuiltArgumentHandler::class);

    expect(new ArgumentManager()->prepareArguments(['containerBuilt' => true]))
        ->toHaveKey('dependency', $dependency);
});

it('reuses relation handler memoization within one manager but not across managers', function (): void {
    MemoizedRelationArgumentHandler::$lookups = 0;
    app(GqlArguments::class)->register('memoizedRelation', MemoizedRelationArgumentHandler::class);

    $firstManager = new ArgumentManager;
    $secondManager = new ArgumentManager;
    $firstManager->prepareArguments(['memoizedRelation' => [1]]);
    $firstManager->prepareArguments(['memoizedRelation' => [1]]);
    $secondManager->prepareArguments(['memoizedRelation' => [1]]);

    expect(MemoizedRelationArgumentHandler::$lookups)->toBe(2);
});

it('binds manager-local handlers when they are set', function (): void {
    $argumentManager = new ArgumentManager;
    $argumentManager->prepareArguments([]);

    $argumentManager->setHandler('object', new ManagerLocalArgumentHandler);
    $argumentManager->setHandler('class', ManagerLocalArgumentHandler::class);
    $factoryReceivedManager = false;
    $argumentManager->setHandler('factory', function (ArgumentManager $manager) use (&$factoryReceivedManager, $argumentManager): ManagerLocalArgumentHandler {
        $factoryReceivedManager = $manager === $argumentManager;

        return new ManagerLocalArgumentHandler;
    });

    expect($argumentManager->prepareArguments([
        'object' => true,
        'class' => true,
        'factory' => true,
    ]))->toHaveKey('boundHandlers', 3)
        ->and($factoryReceivedManager)->toBeTrue();
});

it('rejects invalid factory results when handlers are first resolved', function (): void {
    app(GqlArguments::class)->register('invalid', fn () => new stdClass);

    expect(fn () => new ArgumentManager()->prepareArguments(['invalid' => true]))
        ->toThrow(
            InvalidArgumentException::class,
            sprintf(
                'Argument handler [invalid] must resolve to an instance of [%s].',
                ArgumentHandlerInterface::class,
            ),
        );
});

it('prepares relation arguments with the registered handlers', function (): void {
    $argumentManager = new ArgumentManager;

    $relatedAssets = new class extends RelatedAssets
    {
        protected function getIds(string $elementType, array $criteriaList = []): array
        {
            expect($elementType)->toBe(Asset::class);

            return [[1, 2]];
        }
    };
    $relatedEntries = new class extends RelatedEntries
    {
        protected function getIds(string $elementType, array $criteriaList = []): array
        {
            expect($elementType)->toBe(Entry::class);

            return [[3], [4]];
        }
    };

    $argumentManager->setHandler('relatedToAssets', $relatedAssets);
    $argumentManager->setHandler('relatedToEntries', $relatedEntries);

    expect($argumentManager->prepareArguments([
        'relatedToAssets' => [['id' => 1]],
        'relatedToEntries' => [['id' => 2]],
    ]))->toBe([
        'relatedTo' => [
            'and',
            ['element' => [3]],
            ['element' => [4]],
            ['element' => [1, 2]],
        ],
    ]);
});

it('keeps each relation criterion’s relatedViaField and relatedViaSite', function (): void {
    $argumentManager = new ArgumentManager;
    $argumentManager->setHandler('relatedToEntries', new class extends RelatedEntries
    {
        protected function getIds(string $elementType, array $criteriaList = []): array
        {
            return [[3], [4], [5]];
        }
    });

    $arguments = $argumentManager->prepareArguments([
        'relatedToEntries' => [
            ['id' => 3, 'relatedViaField' => ['fieldA']],
            ['id' => 4],
            ['id' => 5, 'relatedViaField' => ['fieldC'], 'relatedViaSite' => 'siteC'],
        ],
    ]);

    expect($arguments['relatedTo'])->toBe([
        'and',
        ['element' => [3], 'field' => ['fieldA']],
        ['element' => [4]],
        ['element' => [5], 'field' => ['fieldC'], 'sourceSite' => 'siteC'],
    ]);
});

it('narrows relation criteria to the relatedViaSite sites', function (): void {
    $siteA = Site::factory()->create(['handle' => 'siteA']);
    $siteB = Site::factory()->create(['handle' => 'siteB']);
    Sites::refreshSites();

    $argumentManager = new ArgumentManager;
    $argumentManager->setHandler('relatedToEntries', new class extends RelatedEntries
    {
        protected function getIds(string $elementType, array $criteriaList = []): array
        {
            return [[4]];
        }
    });

    $relatedTo = fn (array $sites) => ElementRelationParamFilter::normalizeRelatedToParam(
        $argumentManager->prepareArguments([
            'relatedToEntries' => [['id' => 4, 'relatedViaSite' => $sites]],
        ])['relatedTo'],
    );

    expect($relatedTo(['siteB', 'siteA'])[1]['sourceSite'])->toBe([$siteB->id, $siteA->id])
        ->and(fn () => $relatedTo(['siteA', 'nonexistent']))->toThrow(InvalidArgumentException::class, 'Invalid site: nonexistent');
});

it('applies orderBy inside relation criteria', function (): void {
    $alpha = EntryModel::factory()->createElement(['title' => 'Alpha']);
    $charlie = EntryModel::factory()->createElement(['title' => 'Charlie']);
    $bravo = EntryModel::factory()->createElement(['title' => 'Bravo']);
    gqlActivateFullAccessSchema();

    $arguments = new ArgumentManager()->prepareArguments([
        'relatedToEntries' => [[
            'id' => [$alpha->id, $charlie->id, $bravo->id],
            'orderBy' => 'title desc',
            'limit' => 1,
        ]],
    ]);

    expect($arguments['relatedTo'])->toBe(['and', ['element' => [$charlie->id]]]);

    $arguments = new ArgumentManager()->prepareArguments([
        'relatedToEntries' => [['id' => [$charlie->id], 'orderBy' => '']],
    ]);

    expect($arguments['relatedTo'])->toBe(['and', ['element' => [$charlie->id]]]);
});

it('ignores query builder keys inside relation criteria', function (): void {
    $alpha = EntryModel::factory()->createElement(['title' => 'Alpha']);
    $bravo = EntryModel::factory()->createElement(['title' => 'Bravo']);
    gqlActivateFullAccessSchema();

    // Applied, `where` would match nothing and `orders` would order by a column that doesn't exist
    $arguments = new ArgumentManager()->prepareArguments([
        'relatedToEntries' => [[
            'id' => [$alpha->id, $bravo->id],
            'where' => ['elements.id' => 0],
            'orders' => [['sql' => 'notAColumn']],
            '__construct' => ['orders' => [['sql' => 'notAColumn']]],
            '__CONSTRUCT' => ['orders' => [['sql' => 'notAColumn']]],
        ]],
    ]);

    expect($arguments['relatedTo'][0])->toBe('and')
        ->and($arguments['relatedTo'][1]['element'])->toEqualCanonicalizing([$alpha->id, $bravo->id]);
});

it('only passes resolvers the relation criteria that their input type defines', function (string $argument): void {
    Volume::factory()->create();
    gqlActivateFullAccessSchema();

    // A resolver would refuse `whereRaw` rather than ignore it, and without either check the query would fail
    $arguments = new ArgumentManager()->prepareArguments([
        $argument => [['whereRaw' => 'not valid SQL (', 'limit' => 1]],
    ]);

    expect($arguments)->not->toHaveKey($argument)
        ->and($arguments['relatedTo'][0])->toBe('and')
        ->and($arguments['relatedTo'][1])->toHaveKey('element');
})->with(['relatedToAssets', 'relatedToUsers']);

class MultiplyArgumentHandler implements ArgumentHandlerInterface
{
    public function handleArgumentCollection(array $argumentList = []): array
    {
        $argumentList['result'] = $argumentList['initial'] * $argumentList['multiplier'];

        return $argumentList;
    }

    public function setArgumentManager(ArgumentManager $argumentManager): void {}
}

class ReplaceArgumentHandler implements ArgumentHandlerInterface
{
    public function handleArgumentCollection(array $argumentList = []): array
    {
        $argumentList['result'] = 99;

        return $argumentList;
    }

    public function setArgumentManager(ArgumentManager $argumentManager): void {}
}

class ArgumentHandlerDependency {}

class ContainerBuiltArgumentHandler implements ArgumentHandlerInterface
{
    public function __construct(
        public ArgumentHandlerDependency $dependency,
    ) {}

    public function handleArgumentCollection(array $argumentList = []): array
    {
        $argumentList['dependency'] = $this->dependency;

        return $argumentList;
    }

    public function setArgumentManager(ArgumentManager $argumentManager): void {}
}

class MemoizedRelationArgumentHandler extends RelationArgumentHandler
{
    public static int $lookups = 0;

    #[Override]
    protected string $argumentName = 'memoizedRelation';

    #[Override]
    protected function handleArgument($argumentValue): mixed
    {
        self::$lookups++;

        return [[$argumentValue[0]]];
    }
}

class ManagerLocalArgumentHandler implements ArgumentHandlerInterface
{
    public ?ArgumentManager $argumentManager = null;

    public function handleArgumentCollection(array $argumentList = []): array
    {
        if ($this->argumentManager !== null) {
            $argumentList['boundHandlers'] = ($argumentList['boundHandlers'] ?? 0) + 1;
        }

        return $argumentList;
    }

    public function setArgumentManager(ArgumentManager $argumentManager): void
    {
        $this->argumentManager = $argumentManager;
    }
}

it('parses safe orderBy arguments into column/direction pairs', function (string $orderBy, array $expected): void {
    expect(new ArgumentManager()->prepareArguments(['orderBy' => $orderBy])['orderBy'])->toBe($expected);
})->with([
    'column' => ['title', [['title', 'asc']]],
    'direction' => ['title DESC', [['title', 'desc']]],
    'extra whitespace' => ['title  desc, elements.id', [['title', 'desc'], ['elements.id', 'asc']]],
    'random' => ['RAND()', [['RAND()', 'asc']]],
]);

it('rejects unsafe orderBy arguments', function (string $orderBy): void {
    new ArgumentManager()->prepareArguments(['orderBy' => $orderBy]);
})->with([
    'subquery' => ['title, (select 1)'],
    'function' => ['lower(title)'],
])->throws(GqlException::class);
