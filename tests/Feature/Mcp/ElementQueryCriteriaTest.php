<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Mcp\ElementQueryCriteria;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Models\User;
use Laravel\Passport\Passport;

it('orders by each column and direction without logging a deprecation', function () {
    $query = entryQuery();

    app(ElementQueryCriteria::class)->apply($query, ['orderBy' => 'postDate DESC, title']);
    $query->applyBeforeQueryCallbacks();

    expect($query->getQuery()->orders)
        ->toContain(['column' => 'entries.postDate', 'direction' => 'desc'])
        ->toContain(['column' => 'elements_sites.title', 'direction' => 'asc'])
        ->and(Deprecator::getRequestLogs())->toBe([]);
});

it('declares items for every array in tool input schemas', function () {
    Edition::set(Edition::Pro);
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');

    // Strict MCP clients, such as VS Code, reject tools whose input schemas declare arrays without items
    $arraysWithoutItems = function (array $schema, string $path) use (&$arraysWithoutItems): array {
        $type = (array) ($schema['type'] ?? []);
        $missing = in_array('array', $type, true) && ! isset($schema['items']) ? [$path] : [];

        foreach ($schema as $key => $value) {
            if (is_array($value)) {
                $missing = [...$missing, ...$arraysWithoutItems($value, "$path/$key")];
            }
        }

        return $missing;
    };

    $tools = McpRequest::tools($this);

    expect($tools)->not->toBeEmpty()
        ->and(collect($tools)->flatMap(fn (array $tool) => $arraysWithoutItems($tool['inputSchema'], $tool['name']))->all())->toBe([]);
});

it('names every tool in snake_case', function () {
    Edition::set(Edition::Pro);
    $key = passportKey();
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');

    // VS Code, claude.ai, and model provider APIs reject or rename tools with dots in their names
    $names = array_column(McpRequest::tools($this), 'name');

    expect($names)->not->toBeEmpty()
        ->and(array_values(array_filter($names, fn (string $name) => ! preg_match('/^[a-z0-9_]{1,64}$/', $name))))->toBe([]);
});

describe('query builder criteria', function () {
    beforeEach(function () {
        $key = passportKey();
        config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
        Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');

        $this->ids = [
            EntryModel::factory()->createElement(['title' => 'Criteria needle one'])->id,
            EntryModel::factory()->createElement(['title' => 'Criteria needle two'])->id,
        ];
        $this->callTool = fn (string $tool, array $arguments): array => McpRequest::send($this, 'tools/call', [
            'name' => $tool,
            'arguments' => $arguments,
        ])->assertOk()->json('result');
        $this->listIds = function (array $criteria): array {
            $result = ($this->callTool)('elements_list', ['type' => 'entries', 'criteria' => ['id' => $this->ids, ...$criteria]]);

            expect($result['isError'] ?? false)->toBeFalse(Json::encode($result));

            return array_column($result['structuredContent']['elements'], 'id');
        };
        $GLOBALS['mcpCriteriaCallableProbeCalls'] = 0;
    });

    it('ignores query builder criteria passed to elements_list', function (array $criteria) {
        expect(($this->listIds)($criteria))->toBe($this->ids)
            ->and($GLOBALS['mcpCriteriaCallableProbeCalls'])->toBe(0);
    })->with([
        'where' => [['where' => ['elements.id' => 0]]],
        'where list' => [['where' => [['elements.id', '<', 0]]]],
        'orWhere' => [['orWhere' => ['elements.id' => 0]]],
        'whereNot' => [['whereNot' => [['elements.id', '>', 0]]]],
        'having' => [['having' => '0=1', 'groupBy' => ['elements.id']]],
        'select' => [['select' => ['title' => "'injected'"]]],
        'raw orders' => [['orders' => [['type' => 'Raw', 'sql' => '(SELECT COUNT(*) FROM users), elements.id DESC']]]],
        'from' => [['from' => 'users']],
        'tap callable' => [['tap' => 'mcpCriteriaCallableProbe']],
        'each callable' => [['each' => 'mcpCriteriaCallableProbe']],
    ]);

    it('accepts column orderBy values', function () {
        expect(($this->listIds)(['orderBy' => 'title desc, elements.id']))->toBe(array_reverse($this->ids))
            ->and(($this->listIds)(['orderBy' => 'elements.id desc']))->toBe(array_reverse($this->ids));
    });

    it('rejects expression orderBy values', function (string $tool, array $arguments) {
        $result = ($this->callTool)($tool, [...$arguments, 'criteria' => ['orderBy' => 'elements.id, (SELECT 1)']]);

        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->toContain('criteria.orderBy must be a comma-separated list of column names');
    })->with([
        'elements_list' => ['elements_list', ['type' => 'entries']],
        'search_query' => ['search_query', ['query' => 'needle', 'types' => ['entries']]],
    ]);

    it('keeps eager-loading handle lists', function () {
        $query = entryQuery();
        $criteria = app(ElementQueryCriteria::class)->apply($query, ['with' => ['assetField', 'matrixField.entries']]);

        expect($query->with)->toBe(['assetField', 'matrixField.entries'])
            ->and($criteria['with'])->toBe(['assetField', 'matrixField.entries']);
    });

    // The tool schemas reject these before apply() runs, so they're tested on apply() directly
    it('drops unsafe eager-loading values', function (mixed $with) {
        $query = entryQuery();
        $criteria = app(ElementQueryCriteria::class)->apply($query, ['with' => $with]);

        expect($query->with)->toBeNull()
            ->and($criteria)->not->toHaveKey('with');
    })->with([
        'associative' => [['assetField' => 'assetField']],
        'nested criteria' => [[['assetField', ['orders' => [['type' => 'Raw', 'sql' => '1']]]]]],
        'mixed types' => [['assetField', 1]],
        'string' => ['assetField'],
    ]);
});

function mcpCriteriaCallableProbe(mixed ...$arguments): void
{
    $GLOBALS['mcpCriteriaCallableProbeCalls']++;
}

describe('distanceTo criteria', function () {
    beforeEach(function () {
        $key = passportKey();
        config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
        Passport::actingAs(User::query()->firstOrFail(), ['mcp:admin'], 'craft-mcp');
        $this->callTool = fn (array $arguments): array => McpRequest::send($this, 'tools/call', [
            'name' => 'elements_list',
            'arguments' => $arguments,
        ])->assertOk()->json('result');
    });

    it('describes distanceTo as an object in the addresses schema', function () {
        $schema = ElementQueryCriteria::properties(Address::class)['distanceTo'];

        expect($schema['type'])->toBe('object')
            ->and($schema['required'])->toBe(['latitude', 'longitude'])
            ->and(array_keys($schema['properties']))->toBe(['latitude', 'longitude', 'min', 'max', 'unit'])
            ->and($schema['properties']['unit']['enum'])->toBe(['m', 'km', 'mi', 'ft', 'yd', 'nmi']);
    });

    it('lists addresses by distance', function () {
        foreach (['far' => 3, 'near' => 1, 'tooFar' => 10] as $name => $longitude) {
            AddressModel::factory()->create(['primaryOwnerId' => User::query()->firstOrFail()->id, 'organization' => $name, 'latitude' => 0, 'longitude' => $longitude]);
        }

        $result = ($this->callTool)(['type' => 'addresses', 'criteria' => [
            'distanceTo' => ['latitude' => 0, 'longitude' => 0, 'max' => 400, 'unit' => 'km'],
            'orderBy' => 'distance',
        ]]);

        expect($result['isError'] ?? false)->toBeFalse(Json::encode($result));

        $elements = $result['structuredContent']['elements'];

        expect(array_column($elements, 'organization'))->toBe(['near', 'far'])
            ->and($elements[0]['distance'])->toEqualWithDelta(111195.08, 0.01);
    });

    it('rejects distanceTo without a longitude', function () {
        $result = ($this->callTool)(['type' => 'addresses', 'criteria' => ['distanceTo' => ['latitude' => 0]]]);

        expect($result['isError'])->toBeTrue();
    });
});
