<?php

declare(strict_types=1);

use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Override;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'steps' => HyphenatedActionIdTestController::class,
            'mapped' => HyphenatedMappedActionTestController::class,
            'invalid-key' => HyphenatedInvalidAllowAnonymousKeyTestController::class,
            'filtered' => HyphenatedFilteredActionTestController::class,
            'mapped-normalized' => HyphenatedMappedNormalizedTestController::class,
            'custom-filter' => HyphenatedCustomFilterTestController::class,
            'access-rule' => HyphenatedAccessRuleTestController::class,
            'verbs' => HyphenatedVerbFilterTestController::class,
            'prefixed-filter' => HyphenatedPrefixedFilterTestController::class,
            'ignoring-filter' => HyphenatedIgnoringFilterTestController::class,
            'conditional-filter' => HyphenatedConditionalFilterTestController::class,
            'action-behaviors' => HyphenatedActionBehaviorsTestController::class,
            'requested-behaviors' => HyphenatedRequestedActionBehaviorsTestController::class,
            'conditional-parent' => HyphenatedConditionalParentFilterTestController::class,
            'verb-case' => HyphenatedVerbCaseTestController::class,
            'custom-rule' => HyphenatedCustomAccessRuleTestController::class,
            'rule-object' => HyphenatedAccessRuleObjectTestController::class,
            'optional-auth' => HyphenatedOptionalAuthTestController::class,
            'composite-auth' => HyphenatedCompositeAuthTestController::class,
            'before-action' => HyphenatedBeforeActionSetupTestController::class,
            'own-action' => HyphenatedOwnActionTestController::class,
            'own-requested-action' => HyphenatedOwnRequestedActionTestController::class,
        ],
    ]);
});

// Yii 2.0.56 returns 404 for action IDs with a hyphen before a digit or underscore. Craft still resolves them, under the
// ID Yii accepts, so access checks see the same ID for either form.
it('resolves hyphenated action IDs under the ID Yii accepts', function(string $id): void {
    $this->get("/actions/test-plugin/steps/$id")
        ->assertOk()
        ->assertSee('ran step2');
})->with(['step-2', 'step2']);

it('applies the same access checks to both forms of an action ID', function(string $id): void {
    $this->get("/actions/test-plugin/steps/$id")->assertForbidden();
})->with(['test-_1', 'test_1']);

it('resolves a hyphenated default action', function(): void {
    $this->get('/actions/test-plugin/steps')
        ->assertOk()
        ->assertSee('ran step2');
});

it('keeps an allowAnonymous key with the mapped action that uses it', function(): void {
    $this->get('/actions/test-plugin/mapped/step-2')->assertOk()->assertSee('ran mapped');
});

it('doesn’t apply a mapped action’s allowAnonymous key to an inline action', function(): void {
    $this->get('/actions/test-plugin/mapped/step2')->assertForbidden();
});

it('doesn’t apply an allowAnonymous key that was never a valid action ID', function(): void {
    $this->get('/actions/test-plugin/invalid-key/2fa')->assertForbidden();
});

it('doesn’t resolve a hyphenated ID that an action filter treats differently', function(): void {
    $this->get('/actions/test-plugin/filtered/step-2')->assertNotFound();
});

it('resolves hyphenated IDs that action filters treat alike', function(): void {
    $this->get('/actions/test-plugin/filtered/step-3')->assertOk()->assertSee('ran step3');
});

it('doesn’t resolve a hyphenated ID to a mapped action', function(): void {
    $this->get('/actions/test-plugin/mapped-normalized/step-2')->assertNotFound();
});

it('doesn’t resolve a hyphenated ID past a filter with its own activation logic', function(): void {
    $this->get('/actions/test-plugin/custom-filter/step-2')->assertNotFound();
});

it('doesn’t resolve a hyphenated ID that an access rule names', function(): void {
    $this->get('/actions/test-plugin/access-rule/step-2')->assertNotFound();
});

it('doesn’t resolve a hyphenated ID that a verb filter names', function(): void {
    $this->get('/actions/test-plugin/verbs/step-2')->assertNotFound();
});

it('doesn’t resolve a hyphenated ID past an access rule with a match callback', function(): void {
    $this->get('/actions/test-plugin/verbs/step-4')->assertNotFound();
});

it('doesn’t resolve a hyphenated ID past a filter with its own action ID logic', function(): void {
    $this->get('/actions/test-plugin/prefixed-filter/step-2')->assertNotFound();
});

it('doesn’t resolve a hyphenated ID past a filter whose activation logic ignores only/except', function(): void {
    $this->get('/actions/test-plugin/ignoring-filter/step-2')->assertNotFound();
});

// Craft's conditional filters check only/except first, so they can't apply when neither ID matches them
it('resolves a hyphenated ID that no conditional filter applies to', function(): void {
    $this->get('/actions/test-plugin/conditional-filter/step-2')->assertOk()->assertSee('ran step2');
});

// runAction() sets the action before it attaches behaviors, so behaviors() can depend on it
it('applies behaviors that depend on the action to both forms of an action ID', function(string $id): void {
    $this->get("/actions/test-plugin/action-behaviors/$id")->assertForbidden();
})->with(['step-2', 'step2']);

it('applies behaviors that depend on the requested action to both forms of an action ID', function(string $id): void {
    $this->get("/actions/test-plugin/requested-behaviors/$id")->assertForbidden();
})->with(['step-2', 'step2']);

// Conditional filters rely on their parent's isActive() to check only/except
it('doesn’t resolve a hyphenated ID past a conditional filter whose parent ignores only/except', function(): void {
    $this->get('/actions/test-plugin/conditional-parent/step-2')->assertNotFound();
});

// VerbFilter uppercases verbs and ignores their order
it('resolves a hyphenated ID whose verbs differ only in case and order', function(): void {
    $this->get('/actions/test-plugin/verb-case/step-2')->assertOk()->assertSee('ran step2');
});

it('doesn’t resolve a hyphenated ID past a custom access rule class', function(): void {
    $this->get('/actions/test-plugin/custom-rule/step-2')->assertNotFound();
});

// AccessControl accepts any rule object with an allows() method
it('doesn’t resolve a hyphenated ID past a custom access rule object', function(): void {
    $this->get('/actions/test-plugin/rule-object/step-2')->assertNotFound();
});

// Auth methods skip authentication for the actions in `optional`
it('doesn’t resolve a hyphenated ID whose auth optional actions differ', function(string $route): void {
    $this->get("/actions/test-plugin/$route/step-2")->assertNotFound();
})->with(['optional-auth', 'composite-auth']);

// Behaviors attach after beforeAction() setup, so checking the alias must not attach them early
it('applies behaviors that depend on beforeAction() setup to both forms of an action ID', function(string $id): void {
    $this->get("/actions/test-plugin/before-action/$id")->assertForbidden();
})->with(['step-2', 'step2']);

// behaviors() sees the action belong to the controller, as it does during the request
it('doesn’t resolve a hyphenated ID when behaviors that depend on the action’s controller treat it differently', function(string $route): void {
    $this->get("/actions/test-plugin/$route/step-2")->assertNotFound();
})->with(['own-action', 'own-requested-action']);

class HyphenatedActionIdTestController extends \craft\web\Controller
{
    #[Override]
    public $defaultAction = 'step-2';

    #[Override]
    protected array|bool|int $allowAnonymous = ['step-2'];

    public function actionStep2(): string
    {
        return "ran {$this->action->id}";
    }

    public function actionTest_1(): string
    {
        return "ran {$this->action->id}";
    }
}

class HyphenatedMappedActionTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = ['step-2'];

    public function actions(): array
    {
        return ['step-2' => HyphenatedMappedTestAction::class];
    }

    public function actionStep2(): string
    {
        return 'ran inline';
    }
}

class HyphenatedMappedTestAction extends \yii\base\Action
{
    public function run(): string
    {
        return 'ran mapped';
    }
}

class HyphenatedFilteredActionTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [['class' => \yii\filters\AccessControl::class, 'only' => ['step-2'], 'rules' => []]];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }

    public function actionStep3(): string
    {
        return 'ran step3';
    }
}

class HyphenatedMappedNormalizedTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function actions(): array
    {
        return ['step2' => HyphenatedMappedTestAction::class];
    }

    public function actionStep2(): string
    {
        return 'ran inline';
    }
}

class HyphenatedCustomActivationFilter extends \yii\base\ActionFilter
{
    protected function isActive($action): bool
    {
        return parent::isActive($action) && $action->id !== 'step2';
    }
}

class HyphenatedCustomFilterTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [HyphenatedCustomActivationFilter::class];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedAccessRuleTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [['class' => \yii\filters\AccessControl::class, 'rules' => [['allow' => false, 'actions' => ['step-2']]]]];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedVerbFilterTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [
            ['class' => \yii\filters\VerbFilter::class, 'actions' => ['step-2' => ['POST']]],
            ['class' => \yii\filters\AccessControl::class, 'only' => ['step4', 'step-4'], 'rules' => [['allow' => true, 'matchCallback' => fn(): true => true]]],
        ];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }

    public function actionStep4(): string
    {
        return 'ran step4';
    }
}

abstract class HyphenatedSingleFilterTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    abstract protected function filter(): \yii\base\ActionFilter;

    public function behaviors(): array
    {
        return ['filter' => $this->filter()];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedPrefixedFilterTestController extends HyphenatedSingleFilterTestController
{
    protected function filter(): \yii\base\ActionFilter
    {
        return new class(['only' => ['secured/step-2']]) extends \yii\base\ActionFilter {
            protected function getActionId($action): string
            {
                return 'secured/' . parent::getActionId($action);
            }
        };
    }
}

class HyphenatedIgnoringFilterTestController extends HyphenatedSingleFilterTestController
{
    protected function filter(): \yii\base\ActionFilter
    {
        return new class(['only' => ['unrelated']]) extends \yii\base\ActionFilter {
            protected function isActive($action): bool
            {
                return $action->id === 'step-2';
            }
        };
    }
}

class HyphenatedConditionalFilterTestController extends HyphenatedSingleFilterTestController
{
    protected function filter(): \yii\base\ActionFilter
    {
        return new class(['only' => ['unrelated'], 'when' => fn(): true => true]) extends \yii\base\ActionFilter {
            use \craft\filters\ConditionalFilterTrait;
        };
    }
}

class HyphenatedActionBehaviorsTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return $this->action?->id === 'step2' ? [
            'access' => [
                'class' => \yii\filters\AccessControl::class,
                'rules' => [['allow' => false]],
                'denyCallback' => fn(): never => throw new \yii\web\ForbiddenHttpException(),
            ],
        ] : [];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedRequestedActionBehaviorsTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return Craft::$app->requestedAction?->id === 'step2' ? [
            'access' => [
                'class' => \yii\filters\AccessControl::class,
                'rules' => [['allow' => false]],
                'denyCallback' => fn(): never => throw new \yii\web\ForbiddenHttpException(),
            ],
        ] : [];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedActionIdIgnoringFilter extends \yii\base\ActionFilter
{
    protected function isActive($action): bool
    {
        return $action->id === 'step-2';
    }
}

class HyphenatedConditionalParentFilterTestController extends HyphenatedSingleFilterTestController
{
    protected function filter(): \yii\base\ActionFilter
    {
        return new class(['only' => ['unrelated']]) extends HyphenatedActionIdIgnoringFilter {
            use \craft\filters\ConditionalFilterTrait;
        };
    }
}

class HyphenatedVerbCaseTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [['class' => \yii\filters\VerbFilter::class, 'actions' => ['step-2' => ['post', 'get'], 'step2' => ['GET', 'POST']]]];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedCustomAccessRuleTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [
            [
                'class' => \yii\filters\AccessControl::class,
                'rules' => [
                    new class(['allow' => false]) extends \yii\filters\AccessRule {
                        protected function matchCustom($action): bool
                        {
                            return $action->id === 'step-2';
                        }
                    },
                    ['allow' => true],
                ],
            ],
        ];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedAccessRuleObjectTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [
            [
                'class' => \yii\filters\AccessControl::class,
                'rules' => [
                    new class() {
                        public function allows($action, $user, $request): ?bool
                        {
                            return $action->id === 'step-2' ? false : null;
                        }
                    },
                    ['allow' => true],
                ],
            ],
        ];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedOptionalAuthTestController extends HyphenatedSingleFilterTestController
{
    protected function filter(): \yii\base\ActionFilter
    {
        return new \yii\filters\auth\HttpBasicAuth(['optional' => ['step2']]);
    }
}

class HyphenatedCompositeAuthTestController extends HyphenatedSingleFilterTestController
{
    protected function filter(): \yii\base\ActionFilter
    {
        return new \yii\filters\auth\CompositeAuth(['authMethods' => [\yii\filters\auth\HttpBasicAuth::class]]);
    }
}

class HyphenatedBeforeActionSetupTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    private bool $secure = false;

    public function behaviors(): array
    {
        return $this->secure ? [
            'access' => [
                'class' => \yii\filters\AccessControl::class,
                'rules' => [['allow' => false]],
                'denyCallback' => fn(): never => throw new \yii\web\ForbiddenHttpException(),
            ],
        ] : [];
    }

    public function beforeAction($action): bool
    {
        $this->secure = true;
        return parent::beforeAction($action);
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedInvalidAllowAnonymousKeyTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = ['-2fa'];

    public function action2fa(): string
    {
        return 'ran 2fa';
    }
}

class HyphenatedOwnActionTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return $this->ownsAction() ? ['verbs' => ['class' => \yii\filters\VerbFilter::class, 'actions' => ['step-2' => ['POST']]]] : [];
    }

    protected function ownsAction(): bool
    {
        return $this->action?->controller === $this;
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }
}

class HyphenatedOwnRequestedActionTestController extends HyphenatedOwnActionTestController
{
    protected function ownsAction(): bool
    {
        return Craft::$app->requestedAction?->controller === $this;
    }
}
