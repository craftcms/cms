<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\IdConditionRule;
use CraftCms\Cms\Element\Conditions\SlugConditionRule;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Conditions\LightswitchFieldConditionRule;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

function createEntryForTest(?string $title = null, ?string $slug = null): Entry
{
    $model = EntryModel::factory()->create();

    $updates = [];
    if ($title !== null) {
        $updates['title'] = $title;
    }
    if ($slug !== null) {
        $updates['slug'] = $slug;
    }

    if ($updates !== []) {
        DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $model->id)
            ->update($updates);
    }

    return Entry::find()->id($model->id)->status(null)->one();
}

function createCondition(): ElementCondition
{
    return new ElementCondition(Entry::class);
}

beforeEach(function (): void {
    actingAs(User::findOne());
});

describe('modifyQuery with multiple rules', function (): void {
    it('applies AND logic — only entries matching all rules are returned', function (): void {
        $entry1 = createEntryForTest(title: 'Alpha');
        $entry2 = createEntryForTest(title: 'Beta');

        $condition = createCondition();
        $condition->forQuery = true;

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Alpha';
        $condition->addConditionRule($titleRule);

        $idRule = $condition->createConditionRule(IdConditionRule::class);
        $idRule->operator = '=';
        $idRule->value = (string) $entry1->id;
        $condition->addConditionRule($idRule);

        $query = Entry::find();
        $condition->modifyQuery($query);

        expect($query->count())->toBe(1)
            ->and($query->one()->id)->toBe($entry1->id)
            ->and($query->one()->title)->toBe('Alpha');
    });

    it('returns nothing when rules contradict each other', function (): void {
        $entry1 = createEntryForTest(title: 'Alpha');
        $entry2 = createEntryForTest(title: 'Beta');

        $condition = createCondition();
        $condition->forQuery = true;

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Alpha';
        $condition->addConditionRule($titleRule);

        // ID rule points to a different entry
        $idRule = $condition->createConditionRule(IdConditionRule::class);
        $idRule->operator = '=';
        $idRule->value = (string) $entry2->id;
        $condition->addConditionRule($idRule);

        $query = Entry::find();
        $condition->modifyQuery($query);

        expect($query->count())->toBe(0);
    });
});

describe('matchElement with multiple rules', function (): void {
    it('returns true when all rules match', function (): void {
        $entry = createEntryForTest(title: 'Alpha', slug: 'alpha');

        $condition = createCondition();

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Alpha';
        $condition->addConditionRule($titleRule);

        $slugRule = $condition->createConditionRule(SlugConditionRule::class);
        $slugRule->operator = '=';
        $slugRule->value = 'alpha';
        $condition->addConditionRule($slugRule);

        expect($condition->matchElement($entry))->toBeTrue();
    });

    it('returns false when one rule fails', function (): void {
        $entry = createEntryForTest(title: 'Alpha', slug: 'alpha');

        $condition = createCondition();

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Alpha';
        $condition->addConditionRule($titleRule);

        $slugRule = $condition->createConditionRule(SlugConditionRule::class);
        $slugRule->operator = '=';
        $slugRule->value = 'wrong-slug';
        $condition->addConditionRule($slugRule);

        expect($condition->matchElement($entry))->toBeFalse();
    });

    it('returns false when all rules fail', function (): void {
        $entry = createEntryForTest(title: 'Alpha', slug: 'alpha');

        $condition = createCondition();

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Wrong';
        $condition->addConditionRule($titleRule);

        $slugRule = $condition->createConditionRule(SlugConditionRule::class);
        $slugRule->operator = '=';
        $slugRule->value = 'wrong-slug';
        $condition->addConditionRule($slugRule);

        expect($condition->matchElement($entry))->toBeFalse();
    });
});

describe('empty condition (no rules)', function (): void {
    it('modifyQuery does not filter anything', function (): void {
        createEntryForTest(title: 'Alpha');
        createEntryForTest(title: 'Beta');

        $condition = createCondition();
        $condition->forQuery = true;

        $queryWithout = Entry::find();
        $totalCount = $queryWithout->count();

        $queryWith = Entry::find();
        $condition->modifyQuery($queryWith);

        expect($queryWith->count())->toBe($totalCount);
    });

    it('matchElement matches any element', function (): void {
        $entry = createEntryForTest(title: 'Alpha');

        $condition = createCondition();

        expect($condition->matchElement($entry))->toBeTrue();
    });
});

describe('modifyQuery with status + title rules', function (): void {
    it('combines different rule types to narrow results', function (): void {
        EntryModel::factory()->count(3)->create();

        $condition = createCondition();
        $condition->forQuery = true;

        // StatusConditionRule isn't selectable for query-mode conditions (status is
        // already a first-class query param), so apply it directly on the query.
        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = 'not empty';
        $condition->addConditionRule($titleRule);

        $query = Entry::find()->status('live');
        $condition->modifyQuery($query);

        foreach ($query->all() as $entry) {
            expect($entry->getStatus())->toBe('live')
                ->and($entry->title)->not->toBeNull()
                ->and($entry->title)->not->toBe('');
        }
    });
});

describe('getConfig', function (): void {
    it('includes class and elementType in config', function (): void {
        $condition = createCondition();

        $config = $condition->getConfig();

        expect($config)
            ->toHaveKey('class', ElementCondition::class)
            ->toHaveKey('elementType', Entry::class)
            ->toHaveKey('conditionRules')
            ->and($config['conditionRules'])->toHaveKey('operator', 'and')
            ->and($config['conditionRules']['rules'])->toBeArray()->toBeEmpty();
    });

    it('includes configured rules in config output', function (): void {
        $condition = createCondition();

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Test Title';
        $condition->addConditionRule($titleRule);

        $slugRule = $condition->createConditionRule(SlugConditionRule::class);
        $slugRule->operator = '=';
        $slugRule->value = 'test-slug';
        $condition->addConditionRule($slugRule);

        $config = $condition->getConfig();

        expect($config['conditionRules']['rules'])->toHaveCount(2)
            ->and($config['conditionRules']['rules'][0])->toHaveKey('class', TitleConditionRule::class)
            ->and($config['conditionRules']['rules'][0])->toHaveKey('value', 'Test Title')
            ->and($config['conditionRules']['rules'][0])->toHaveKey('operator', '=')
            ->and($config['conditionRules']['rules'][1])->toHaveKey('class', SlugConditionRule::class)
            ->and($config['conditionRules']['rules'][1])->toHaveKey('value', 'test-slug');
    });

    it('preserves rule UIDs in config', function (): void {
        $condition = createCondition();

        $titleRule = $condition->createConditionRule(TitleConditionRule::class);
        $titleRule->operator = '=';
        $titleRule->value = 'Alpha';
        $condition->addConditionRule($titleRule);

        $config = $condition->getConfig();

        expect($config['conditionRules']['rules'][0])->toHaveKey('uid')
            ->and($config['conditionRules']['rules'][0]['uid'])->toBe($titleRule->uid);
    });
});

describe('rule validation', function (): void {
    /** An entry condition that counts how often it loads its field layouts. */
    function layoutCountingCondition(): ElementCondition
    {
        return new class(Entry::class) extends ElementCondition
        {
            public int $layoutLoads = 0;

            public function getFieldLayouts(): array
            {
                $this->layoutLoads++;

                return parent::getFieldLayouts();
            }
        };
    }

    it('validates rules that aren’t for fields without loading the field layouts', function (): void {
        $condition = layoutCountingCondition();

        $condition->setConditionRules([
            ['class' => SlugConditionRule::class, 'operator' => '=', 'value' => 'alpha'],
        ]);
        $condition->addConditionRule($condition->createConditionRule(TitleConditionRule::class));

        expect($condition->getConditionRules()->getRules())->toHaveCount(2)
            ->and($condition->layoutLoads)->toBe(0);
    });

    it('validates field rules against the field layouts', function (): void {
        $field = Field::factory()->create(['handle' => 'ruleTestText', 'type' => PlainText::class]);
        Fields::refreshFields();
        $layoutElementUid = Str::uuid()->toString();

        $condition = layoutCountingCondition();
        $condition->setFieldLayouts([[
            'tabs' => [[
                'name' => 'Content',
                'elements' => [[
                    'uid' => $layoutElementUid,
                    'type' => CustomField::class,
                    'fieldUid' => $field->uid,
                ]],
            ]],
        ]]);
        $condition->setConditionRules([
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $field->uid, 'layoutElementUid' => $layoutElementUid, 'operator' => '=', 'value' => 'foo'],
        ]);

        expect($condition->getConditionRules()->getRules())->toHaveCount(1)
            ->and($condition->getConditionRules()->getRules()[0])->toBeInstanceOf(TextFieldConditionRule::class);

        // No field in the layouts offers a Lightswitch rule
        expect(fn () => $condition->addConditionRule($condition->createConditionRule([
            'class' => LightswitchFieldConditionRule::class,
            'fieldUid' => $field->uid,
            'layoutElementUid' => $layoutElementUid,
        ])))->toThrow(InvalidArgumentException::class, 'Invalid condition rule');
    });

    it('validates field rules created without the condition', function (): void {
        $field = Field::factory()->create(['handle' => 'ruleTestText', 'type' => PlainText::class]);
        Fields::refreshFields();
        $layoutElementUid = Str::uuid()->toString();
        $layout = [
            'tabs' => [[
                'name' => 'Content',
                'elements' => [[
                    'uid' => $layoutElementUid,
                    'type' => CustomField::class,
                    'fieldUid' => $field->uid,
                ]],
            ]],
        ];
        $config = ['fieldUid' => $field->uid, 'layoutElementUid' => $layoutElementUid, 'operator' => '=', 'value' => 'foo'];

        $condition = layoutCountingCondition();
        $condition->setFieldLayouts([$layout]);
        $condition->setConditionRules([new TextFieldConditionRule($config)]);
        expect($condition->getConditionRules()->getRules())->toHaveCount(1);

        $condition = layoutCountingCondition();
        $condition->setFieldLayouts([$layout]);
        $condition->addConditionRule(new TextFieldConditionRule($config));
        expect($condition->getConditionRules()->getRules())->toHaveCount(1);
    });

    it('ignores fields missing from the field layouts', function (): void {
        $field = Field::factory()->create(['handle' => 'ruleTestText', 'type' => PlainText::class]);
        $missingField = Field::factory()->create(['handle' => 'missingText', 'type' => PlainText::class]);
        Fields::refreshFields();

        $condition = layoutCountingCondition();
        $condition->setFieldLayouts([[
            'tabs' => [[
                'name' => 'Content',
                'elements' => [[
                    'uid' => Str::uuid()->toString(),
                    'type' => CustomField::class,
                    'fieldUid' => $field->uid,
                ]],
            ]],
        ]]);
        $condition->setConditionRules([
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $missingField->uid, 'layoutElementUid' => Str::uuid()->toString(), 'operator' => '=', 'value' => 'foo'],
        ]);

        // The rule is kept, but it ignores the missing field each time, rather than failing elements
        expect($condition->getConditionRules()->getRules())->toHaveCount(1)
            ->and($condition->matchElement(new Entry))->toBeTrue()
            ->and($condition->matchElement(new Entry))->toBeTrue();
    });

    it('uses field layouts set after its rules', function (): void {
        $field = Field::factory()->create(['handle' => 'ruleTestText', 'type' => PlainText::class]);
        Fields::refreshFields();
        $layout = fn (string $label, string $uid): array => [
            'tabs' => [[
                'name' => 'Content',
                'elements' => [[
                    'uid' => $uid,
                    'type' => CustomField::class,
                    'fieldUid' => $field->uid,
                    'label' => $label,
                ]],
            ]],
        ];
        $secondUid = Str::uuid()->toString();

        // Element indexes set the field layouts after creating the condition with its rules
        $condition = layoutCountingCondition();
        $condition->setFieldLayouts([$layout('First', Str::uuid()->toString())]);
        $condition->setConditionRules([
            ['class' => TextFieldConditionRule::class, 'fieldUid' => $field->uid, 'layoutElementUid' => $secondUid, 'operator' => '=', 'value' => 'foo'],
        ]);
        $condition->setFieldLayouts([$layout('Second', $secondUid)]);

        $rules = $condition->getConditionRules()->getRules();
        expect($rules)->toHaveCount(1)
            ->and($rules[0]->getLabel())->toBe('Second');
    });

    it('still rejects rules the condition doesn’t offer', function (): void {
        $condition = layoutCountingCondition();

        $condition->addConditionRule($condition->createConditionRule(AdminConditionRule::class));
    })->throws(InvalidArgumentException::class, 'Invalid condition rule');
});
