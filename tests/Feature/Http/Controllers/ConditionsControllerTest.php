<?php

declare(strict_types=1);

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

beforeEach(function () {
    actingAs(User::findOne());
    $condition = new EntryCondition(Entry::class);
    $builder = app(ConditionBuilder::class)->resolve($condition);
    $this->payload = ['config' => $builder->config, 'value' => $builder->value];
});

it('requires a builder config and portable value', function () {
    postJson(action([ConditionsController::class, 'show']))
        ->assertJsonValidationErrors(['config', 'value']);
});

it('requires matching condition classes', function () {
    $this->payload['value']['class'] = TitleConditionRule::class;

    postJson(action([ConditionsController::class, 'show']), $this->payload)
        ->assertJsonValidationErrorFor('value.class');
});

it('resolves nested and repeated rules into scoped Forms', function () {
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

it('creates the selected rule with its UI and assets', function () {
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['type' => TitleConditionRule::class],
    ])->assertOk()
        ->assertJsonPath('rule.config.class', TitleConditionRule::class)
        ->assertJsonStructure(['rule' => ['ui', 'config', 'label'], 'headHtml', 'bodyHtml']);
});

it('preserves compatible values when switching rule types', function () {
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['class' => TitleConditionRule::class, 'type' => SlugConditionRule::class, 'operator' => 'bw', 'value' => 'keep-me'],
    ])->assertOk()
        ->assertJsonPath('rule.config.class', SlugConditionRule::class)
        ->assertJsonPath('rule.config.operator', 'bw')
        ->assertJsonPath('rule.config.value', 'keep-me');
});

it('rejects invalid rule identity', function (array $rule, string $error) {
    postJson(action([ConditionsController::class, 'rule']), [...$this->payload, 'rule' => $rule])
        ->assertJsonValidationErrorFor($error);
})->with([
    'invalid class' => [['type' => stdClass::class], 'rule'],
    'invalid operator type' => [['class' => TitleConditionRule::class, 'operator' => ['=']], 'rule'],
    'invalid uid' => [['class' => TitleConditionRule::class, 'uid' => 'not-a-uuid'], 'rule.uid'],
]);

it('rejects a rule for a field outside the available layouts', function () {
    EntryModel::factory()->withField('summary', PlainText::class)->createElementWithFields();
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['class' => TextFieldConditionRule::class, 'fieldUid' => (string) Str::uuid()],
    ])->assertJsonValidationErrorFor('rule');
});

it('rejects a new rule without an available generated field', function (array $config) {
    $this->payload['config']['fieldLayouts'] = [['generatedFields' => [
        ['uid' => (string) Str::uuid(), 'name' => 'Price', 'handle' => 'price'],
    ]]];
    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['class' => GeneratedFieldConditionRule::class, ...$config],
    ])->assertUnprocessable()->assertJsonValidationErrorFor('rule');
})->with([fn () => ['fieldUid' => (string) Str::uuid()], fn () => []]);

it('rejects a posted field rule without a field UID', function (string $class) {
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

it('rejects a money input for an unavailable field', function (string $action) {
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

it('can add a valid rule alongside a missing field rule', function () {
    EntryModel::factory()->withField('summary', PlainText::class)->createElementWithFields();
    $this->payload['value']['conditionRules'] = [
        ['class' => TextFieldConditionRule::class, 'fieldUid' => (string) Str::uuid()],
    ];

    postJson(action([ConditionsController::class, 'rule']), [
        ...$this->payload,
        'rule' => ['type' => TitleConditionRule::class],
    ])->assertOk()->assertJsonPath('rule.config.class', TitleConditionRule::class);
});

it('rejects malformed attributes in an existing rule', function () {
    $this->payload['value']['conditionRules'] = [['class' => TitleConditionRule::class, 'operator' => ['=']]];
    postJson(action([ConditionsController::class, 'show']), $this->payload)->assertUnprocessable();
});

it('validates nested rule values on apply', function (array $config, ?string $attribute) {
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

it('rejects posted element ID templates outside of project config conditions', function (string $action, array $extra) {
    $this->payload['value']['conditionRules'] = [
        ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '{{ currentUser.id }}'],
    ];

    postJson(action([ConditionsController::class, $action]), [...$this->payload, ...$extra])
        ->assertJsonValidationErrorFor('value');
})->with([
    'show' => ['show', []],
    'rule' => ['rule', ['rule' => ['type' => TitleConditionRule::class]]],
]);

it('allows element ID templates in project config conditions, which only show them as text', function () {
    $this->payload['config']['forProjectConfig'] = true;
    $this->payload['value']['conditionRules'] = [
        ['class' => AuthorConditionRule::class, 'operator' => 'in', 'elementIds' => '{{ object.authorId }}'],
    ];

    postJson(action([ConditionsController::class, 'show']), $this->payload)->assertOk();
});
