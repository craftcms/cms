<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Conditions\AddressCondition;
use CraftCms\Cms\Address\Conditions\AdministrativeAreaConditionRule;
use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Condition\ConditionBuilder;
use CraftCms\Cms\Element\Conditions\DateCreatedConditionRule;
use CraftCms\Cms\Element\Conditions\HasUrlConditionRule;
use CraftCms\Cms\Element\Conditions\IdConditionRule;
use CraftCms\Cms\Element\Conditions\SlugConditionRule;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Entry\Conditions\AuthorConditionRule;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule;
use CraftCms\Cms\Field\Conditions\MoneyFieldConditionRule;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Http\Controllers\ConditionsController;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
    $condition = new EntryCondition(Entry::class);
    $builder = app(ConditionBuilder::class)->resolve($condition);
    $this->payload = ['config' => $builder->config, 'value' => $builder->value];
});

it('requires a builder config and portable value', function (): void {
    postJson(action([ConditionsController::class, 'show']))
        ->assertJsonValidationErrors(['config', 'value']);
});

it('requires matching condition classes', function (): void {
    $this->payload['value']['class'] = TitleConditionRule::class;

    postJson(action([ConditionsController::class, 'show']), $this->payload)
        ->assertJsonValidationErrorFor('value.class');
});

it('resolves nested and repeated rules into scoped Forms', function (): void {
    $this->payload['value']['conditionRules'] = [
        'operator' => 'or',
        'rules' => [
            ['class' => TitleConditionRule::class, 'operator' => '=', 'value' => 'Alpha'],
            ['operator' => 'and', 'rules' => [
                ['class' => TitleConditionRule::class, 'operator' => '=', 'value' => 'Beta'],
            ]],
        ],
    ];

    $response = postJson(action([ConditionsController::class, 'show']), $this->payload)
        ->assertOk()
        ->assertJsonPath('builder.value.conditionRules.operator', 'or')
        ->assertJsonPath('builder.value.conditionRules.rules.1.rules.0.value', 'Beta');

    $rules = $response->json('builder.rules');

    expect($rules)->toHaveCount(2);

    foreach ($rules as $uid => $rule) {
        expect($rule['ui']['scope'])->toBe(['_conditionRules', $uid])
            ->and($rule['ui']['values']['_conditionRules'][$uid]['value'])->toBeIn(['Alpha', 'Beta']);
    }
});

it('keeps a single ID selected when reopening a membership rule', function (string $operator): void {
    $uid = (string) Str::uuid();
    $this->payload['value']['conditionRules'] = [[
        'uid' => $uid,
        'class' => IdConditionRule::class,
        'operator' => $operator,
        'value' => '123',
    ]];

    $url = action([ConditionsController::class, 'show']);
    $builder = postJson($url, $this->payload)->assertOk()->json('builder');
    postJson($url, ['config' => $builder['config'], 'value' => $builder['value']])
        ->assertOk()->assertJsonPath("builder.rules.$uid.ui.values._conditionRules.$uid.value", ['123']);
})->with(['in', 'ni']);

it('renders administrative areas without a country', function (): void {
    $builder = app(ConditionBuilder::class)->resolve(new AddressCondition(Address::class));
    $uid = (string) Str::uuid();
    postJson(action([ConditionsController::class, 'show']), [
        'config' => $builder->config,
        'value' => ['conditionRules' => [[
            'uid' => $uid,
            'class' => AdministrativeAreaConditionRule::class,
            'countryCode' => '',
            'values' => ['Custom region'],
        ]]],
    ])->assertOk()->assertJsonPath("builder.rules.$uid.ui.values._conditionRules.$uid.values", ['Custom region']);
});

it('keeps a deleted field rule removable without rendering its inputs', function (string $ruleClass, bool $lastField): void {
    if ($lastField) {
        $this->payload['config']['fieldLayouts'] = [];
    } elseif ($ruleClass === GeneratedFieldConditionRule::class) {
        $this->payload['config']['fieldLayouts'] = [['generatedFields' => [
            ['uid' => (string) Str::uuid(), 'name' => 'Summary', 'handle' => 'summary'],
        ]]];
    } else {
        EntryModel::factory()->withField('summary', PlainText::class)->createElementWithFields();
    }

    $uid = (string) Str::uuid();
    $fieldUid = (string) Str::uuid();
    $this->payload['config']['elementType'] = Entry::class;
    $this->payload['value']['conditionRules'] = [
        ['uid' => $uid, 'class' => $ruleClass, 'fieldUid' => $fieldUid],
        ['class' => TitleConditionRule::class, 'value' => 'Alpha'],
    ];

    postJson(action([ConditionsController::class, 'show']), $this->payload)
        ->assertOk()
        ->assertJsonCount(2, 'builder.rules')
        ->assertJsonPath("builder.rules.$uid.label", 'Missing')
        ->assertJsonPath("builder.rules.$uid.config.uid", $uid)
        ->assertJsonPath("builder.rules.$uid.config.fieldUid", $fieldUid)
        ->assertJsonPath("builder.rules.$uid.ui.nodes", []);
})->with([
    'custom field' => [TextFieldConditionRule::class, false],
    'generated field' => [GeneratedFieldConditionRule::class, false],
    'last custom field' => [TextFieldConditionRule::class, true],
    'last generated field' => [GeneratedFieldConditionRule::class, true],
]);

it('rejects a new rule when the last field of its type was deleted', function (string $ruleClass): void {
    $this->payload['config']['fieldLayouts'] = [];
    $rule = ['uid' => (string) Str::uuid(), 'class' => $ruleClass, 'fieldUid' => (string) Str::uuid()];
    $this->payload['value']['conditionRules'] = [$rule];

    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => [...$rule, 'uid' => (string) Str::uuid()],
    ])->assertUnprocessable()->assertJsonValidationErrorFor('rule');
})->with([TextFieldConditionRule::class, GeneratedFieldConditionRule::class]);

it('rejects an unavailable field rule without a field UID', function (string $ruleClass): void {
    $this->payload['config']['fieldLayouts'] = [];
    $this->payload['value']['conditionRules'] = [['class' => $ruleClass]];

    postJson(action([ConditionsController::class, 'show']), $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrorFor('config');
})->with([TextFieldConditionRule::class, GeneratedFieldConditionRule::class]);

it('creates the selected rule with its UI and assets', function (): void {
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['type' => TitleConditionRule::class],
    ])->assertOk()
        ->assertJsonPath('rule.config.class', TitleConditionRule::class)
        ->assertJsonStructure(['rule' => ['ui', 'config', 'label'], 'headHtml', 'bodyHtml']);
});

it('preserves compatible values when switching rule types', function (): void {
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['class' => TitleConditionRule::class, 'type' => SlugConditionRule::class, 'operator' => 'bw', 'value' => 'keep-me'],
    ])->assertOk()
        ->assertJsonPath('rule.config.class', SlugConditionRule::class)
        ->assertJsonPath('rule.config.operator', 'bw')
        ->assertJsonPath('rule.config.value', 'keep-me');
});

it('rejects invalid rule identity', function (array $rule, string $error): void {
    postJson(action([ConditionsController::class, 'rule']), [...$this->payload, 'rule' => $rule])
        ->assertJsonValidationErrorFor($error);
})->with([
    'invalid class' => [['type' => stdClass::class], 'rule'],
    'invalid operator type' => [['class' => TitleConditionRule::class, 'operator' => ['=']], 'rule'],
    'invalid uid' => [['class' => TitleConditionRule::class, 'uid' => 'not-a-uuid'], 'rule.uid'],
]);

it('rejects a rule for a field outside the available layouts', function (): void {
    EntryModel::factory()->withField('summary', PlainText::class)->createElementWithFields();
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['class' => TextFieldConditionRule::class, 'fieldUid' => (string) Str::uuid()],
    ])->assertJsonValidationErrorFor('rule');
});

it('rejects a new rule without an available generated field', function (array $config): void {
    $this->payload['config']['fieldLayouts'] = [['generatedFields' => [
        ['uid' => (string) Str::uuid(), 'name' => 'Price', 'handle' => 'price'],
    ]]];
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['class' => GeneratedFieldConditionRule::class, ...$config],
    ])->assertUnprocessable()->assertJsonValidationErrorFor('rule');
})->with([fn () => ['fieldUid' => (string) Str::uuid()], fn () => []]);

it('rejects a posted field rule without a field UID', function (string $class): void {
    if ($class === GeneratedFieldConditionRule::class) {
        $this->payload['config']['fieldLayouts'] = [['generatedFields' => [
            ['uid' => (string) Str::uuid(), 'name' => 'Price', 'handle' => 'price'],
        ]]];
    } else {
        EntryModel::factory()->withField('summary', PlainText::class)->createElementWithFields();
    }

    $this->payload['value']['conditionRules'] = [['class' => $class]];
    postJson(action([ConditionsController::class, 'show']), $this->payload)->assertUnprocessable();
})->with([GeneratedFieldConditionRule::class, TextFieldConditionRule::class]);

it('rejects a money input for an unavailable field', function (string $action): void {
    $rule = [
        'class' => MoneyFieldConditionRule::class,
        'fieldUid' => (string) Str::uuid(),
        'value' => ['value' => '5', 'locale' => 'en'],
    ];
    if ($action === 'rule') {
        $this->payload['rule'] = $rule;
    } else {
        $this->payload['value']['conditionRules'] = [$rule];
    }

    postJson(action([ConditionsController::class, $action]), $this->payload)->assertUnprocessable();
})->with(['rule', 'show']);

it('can add a valid rule alongside a missing field rule', function (): void {
    EntryModel::factory()->withField('summary', PlainText::class)->createElementWithFields();
    $this->payload['value']['conditionRules'] = [
        ['class' => TextFieldConditionRule::class, 'fieldUid' => (string) Str::uuid()],
    ];

    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['type' => TitleConditionRule::class],
    ])->assertOk()->assertJsonPath('rule.config.class', TitleConditionRule::class);
});

it('rejects malformed attributes in an existing rule', function (): void {
    $this->payload['value']['conditionRules'] = [['class' => TitleConditionRule::class, 'operator' => ['=']]];
    postJson(action([ConditionsController::class, 'show']), $this->payload)->assertUnprocessable();
});

it('validates nested rule values on apply', function (array $config, ?string $attribute): void {
    $uid = (string) Str::uuid();
    $this->payload['value']['conditionRules'] = ['operator' => 'or', 'rules' => [
        ['operator' => 'and', 'rules' => [['uid' => $uid, ...$config]]],
    ]];

    $response = postJson(action([ConditionsController::class, 'validate']), $this->payload);

    if ($attribute !== null) {
        $response->assertJsonValidationErrorFor("_conditionRules.$uid.$attribute");
    } else {
        $response->assertOk()->assertJsonPath('valid', true);
    }
})->with([
    'invalid operator' => [['class' => TitleConditionRule::class, 'operator' => 'invalid'], 'operator'],
    'invalid range maximum' => [['class' => IdConditionRule::class, 'operator' => 'between', 'maxValue' => 'invalid'], 'maxValue'],
    'unused range maximum' => [['class' => IdConditionRule::class, 'operator' => 'empty', 'maxValue' => 'invalid'], null],
    'empty text operator' => [['class' => TitleConditionRule::class, 'operator' => 'empty'], null],
    'date without an operator' => [['class' => DateCreatedConditionRule::class], null],
    'boolean without an operator' => [['class' => HasUrlConditionRule::class], null],
]);

it('rejects posted element ID templates outside of project config conditions', function (string $action, array $extra): void {
    $this->payload['value']['conditionRules'] = [
        ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '{{ currentUser.id }}'],
    ];

    postJson(action([ConditionsController::class, $action]), [...$this->payload, ...$extra])
        ->assertJsonValidationErrorFor('value');
})->with([
    'show' => ['show', []],
    'rule' => ['rule', ['rule' => ['type' => TitleConditionRule::class]]],
]);

it('allows element ID templates in project config conditions, which only show them as text', function (): void {
    $this->payload['config']['forProjectConfig'] = true;
    $this->payload['value']['conditionRules'] = [
        ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '{{ object.authorId }}'],
    ];

    postJson(action([ConditionsController::class, 'show']), $this->payload)->assertOk();
});
