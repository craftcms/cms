<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\elements\User;
use craft\filters\ConditionalFilterTrait;
use craft\test\mockclasses\controllers\TestController;
use craft\test\TestCase;
use craft\test\TestSetup;
use craft\web\Controller;
use craft\web\Response;
use craft\web\TemplateResponseFormatter;
use craft\web\View;
use UnitTester;
use yii\base\Action;
use yii\base\ActionFilter;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\filters\AccessControl;
use yii\filters\AccessRule;
use yii\filters\auth\CompositeAuth;
use yii\filters\auth\HttpBasicAuth;
use yii\filters\VerbFilter;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;

/**
 * Unit tests for Controller
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class ControllerTest extends TestCase
{
    protected UnitTester $tester;

    private TestController $controller;

    private ?string $requestMethod = null;

    public static function invalidRedirectParams(): array
    {
        return [
            ['null'],
            ['{"#":["invalid"]}'],
        ];
    }

    #[DataProvider('invalidRedirectParams')]
    public function testRejectsInvalidRedirectParams(string $params): void
    {
        Craft::$app->getRequest()->setBodyParams([
            'redirect' => Craft::$app->getSecurity()->hashData('thanks'),
            'redirectParams' => $params,
        ]);
        $this->expectException(BadRequestHttpException::class);
        $this->controller->redirectToPostedUrl();
    }

    public function testBeforeAction(): void
    {
        Craft::$app->getConfig()->getGeneral()->isSystemLive = true;

        $this->tester->expectThrowable(ForbiddenHttpException::class, function (): void {
            // AllowAnonymous should redirect and Craft::$app->exit(); I.E. An exit exception
            $this->controller->beforeAction(new Action('not-allow-anonymous', $this->controller));
        });

        self::assertTrue($this->controller->beforeAction(new Action('allow-anonymous', $this->controller)));
    }

    /**
     * Yii 2.0.56 returns 404 for action IDs with a hyphen before a digit or underscore. Craft still resolves them, under
     * the ID Yii accepts, so access checks see the same ID for either form.
     */
    public function testLegacyHyphenatedActionIds(): void
    {
        Craft::$app->getConfig()->getGeneral()->isSystemLive = true;
        $controller = new class('test', Craft::$app) extends Controller {
            protected array|bool|int $allowAnonymous = ['step-2'];

            public function actionStep2(): void
            {
            }

            public function actionTest_1(): void
            {
            }
        };

        foreach (['step-2', 'step2'] as $id) {
            $action = $controller->createAction($id);
            self::assertSame('step2', $action?->id, $id);
            self::assertTrue($controller->beforeAction($action), $id);
        }

        self::assertSame('test_1', $controller->createAction('test-_1')?->id);
        self::assertNull($controller->createAction('step--2'));
        self::assertNotEmpty(array_filter(array_keys(Craft::$app->getDeprecator()->getRequestLogs()), fn (string $key): bool => str_starts_with($key, 'action:test/step-2-')));

        $this->tester->expectThrowable(ForbiddenHttpException::class, function () use ($controller): void {
            $controller->beforeAction($controller->createAction('test-_1'));
        });

        $controller->defaultAction = 'step-2';
        self::assertSame('step2', $controller->createAction('')?->id);
    }

    /**
     * A hyphenated ID that an action filter treats differently from the normalized ID isn't resolved.
     */
    public function testLegacyHyphenatedActionIdNamedByActionFilter(): void
    {
        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [['class' => AccessControl::class, 'only' => ['step-2'], 'rules' => []]];
            }

            public function actionStep2(): void
            {
            }

            public function actionStep3(): void
            {
            }
        };

        self::assertNull($controller->createAction('step-2'));
        self::assertSame('step2', $controller->createAction('step2')?->id);
        self::assertSame('step3', $controller->createAction('step-3')?->id);
    }

    /**
     * Hyphenated IDs aren't resolved to mapped actions, through filters with their own action ID or activation logic, or past access
     * rules that name them.
     */
    public function testLegacyHyphenatedActionIdGuards(): void
    {
        $controller = new class('test', Craft::$app) extends Controller {
            public function actions(): array
            {
                return ['step2' => Action::class];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    new class() extends ActionFilter {
                        protected function isActive($action): bool
                        {
                            return parent::isActive($action) && $action->id !== 'step2';
                        }
                    },
                ];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [['class' => AccessControl::class, 'rules' => [['allow' => false, 'actions' => ['step-2']]]]];
            }

            public function actionStep2(): void
            {
            }

            public function actionStep3(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));
        self::assertSame('step3', $controller->createAction('step-3')?->id);

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    ['class' => VerbFilter::class, 'actions' => ['step-2' => ['POST']]],
                    ['class' => AccessControl::class, 'only' => ['step4', 'step-4'], 'rules' => [['allow' => true, 'matchCallback' => fn (): true => true]]],
                ];
            }

            public function actionStep2(): void
            {
            }

            public function actionStep3(): void
            {
            }

            public function actionStep4(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));
        self::assertSame('step3', $controller->createAction('step-3')?->id);
        self::assertNull($controller->createAction('step-4'));

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    'prefixed' => new class(['only' => ['secured/step-2']]) extends ActionFilter {
                        protected function getActionId($action): string
                        {
                            return 'secured/' . parent::getActionId($action);
                        }
                    },
                ];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    'custom' => new class(['only' => ['unrelated']]) extends ActionFilter {
                        protected function isActive($action): bool
                        {
                            return $action->id === 'step-2';
                        }
                    },
                ];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));

        // Craft's conditional filters check only/except first, so they can't apply when neither ID matches them
        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    'conditional' => new class(['only' => ['unrelated'], 'when' => fn (): true => true]) extends ActionFilter {
                        use ConditionalFilterTrait;
                    },
                ];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertSame('step2', $controller->createAction('step-2')?->id);

        // Behaviors can depend on the action, which runAction() sets before attaching them
        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return $this->action?->id === 'step2' ? ['verbs' => ['class' => VerbFilter::class, 'actions' => ['step-2' => ['POST']]]] : [];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));
        self::assertNull($controller->action);

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return Craft::$app->requestedAction?->id === 'step2' ? ['verbs' => ['class' => VerbFilter::class, 'actions' => ['step-2' => ['POST']]]] : [];
            }

            public function actionStep2(): void
            {
            }
        };
        $requestedAction = Craft::$app->requestedAction;
        self::assertNull($controller->createAction('step-2'));
        self::assertSame($requestedAction, Craft::$app->requestedAction);

        // Conditional filters rely on their parent's isActive() to check only/except
        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    'conditional' => new class(['only' => ['unrelated']]) extends ActionIdIgnoringFilter {
                        use ConditionalFilterTrait;
                    },
                ];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));

        // VerbFilter uppercases verbs and ignores their order
        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [['class' => VerbFilter::class, 'actions' => ['step-2' => ['post', 'get'], 'step2' => ['GET', 'POST']]]];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertSame('step2', $controller->createAction('step-2')?->id);

        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    [
                        'class' => AccessControl::class,
                        'rules' => [
                            new class(['allow' => false]) extends AccessRule {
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

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));

        // Auth methods skip authentication for the actions in `optional`
        foreach ([
            ['class' => HttpBasicAuth::class, 'optional' => ['step2']],
            ['class' => CompositeAuth::class, 'authMethods' => [HttpBasicAuth::class]],
        ] as $filter) {
            $controller = new class('test', Craft::$app) extends Controller {
                public array $filter = [];

                public function behaviors(): array
                {
                    return ['auth' => $this->filter];
                }

                public function actionStep2(): void
                {
                }
            };
            $controller->filter = $filter;
            self::assertNull($controller->createAction('step-2'));
        }

        // behaviors() sees the action belong to the controller, as it does during the request
        foreach ([
            fn (Controller $controller): bool => $controller->action?->controller === $controller,
            fn (Controller $controller): bool => Craft::$app->requestedAction?->controller === $controller,
        ] as $condition) {
            $controller = new class('test', Craft::$app) extends Controller {
                public ?\Closure $condition = null;

                public function behaviors(): array
                {
                    return ($this->condition)($this) ? ['verbs' => ['class' => VerbFilter::class, 'actions' => ['step-2' => ['POST']]]] : [];
                }

                public function actionStep2(): void
                {
                }
            };
            $controller->condition = $condition;
            self::assertNull($controller->createAction('step-2'));
        }

        // Behaviors attach after beforeAction() setup, so checking the alias must not attach them early
        $controller = new class('test', Craft::$app) extends Controller {
            public bool $secure = false;

            public function behaviors(): array
            {
                return $this->secure ? ['access' => ['class' => AccessControl::class, 'rules' => [['allow' => false]]]] : [];
            }

            public function actionStep2(): void
            {
            }
        };
        self::assertSame('step2', $controller->createAction('step-2')?->id);
        $controller->secure = true;
        self::assertNotNull($controller->getBehavior('access'));

        // AccessControl accepts any rule object with an allows() method
        $controller = new class('test', Craft::$app) extends Controller {
            public function behaviors(): array
            {
                return [
                    [
                        'class' => AccessControl::class,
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

            public function actionStep2(): void
            {
            }
        };
        self::assertNull($controller->createAction('step-2'));
    }

    /**
     * An `allowAnonymous` key that names an action from `actions()` stays with that action.
     */
    public function testLegacyHyphenatedAllowAnonymousKeyForMappedAction(): void
    {
        Craft::$app->getConfig()->getGeneral()->isSystemLive = true;
        $controller = new class('test', Craft::$app) extends Controller {
            protected array|bool|int $allowAnonymous = ['step-2'];

            public function actions(): array
            {
                return ['step-2' => Action::class];
            }

            public function actionStep2(): void
            {
            }
        };

        self::assertTrue($controller->beforeAction($controller->createAction('step-2')));

        $this->tester->expectThrowable(ForbiddenHttpException::class, function () use ($controller): void {
            $controller->beforeAction($controller->createAction('step2'));
        });

        // Keys that were never valid action IDs don't name an action
        $controller = new class('test', Craft::$app) extends Controller {
            protected array|bool|int $allowAnonymous = ['-2fa'];

            public function action2fa(): void
            {
            }
        };

        $this->tester->expectThrowable(ForbiddenHttpException::class, function () use ($controller): void {
            $controller->beforeAction($controller->createAction('2fa'));
        });
    }

    /**
     * A bool assigned to `allowAnonymous` after `init()` works like the bool would have from the start.
     *
     * @see https://github.com/craftcms/cms/issues/21977
     */
    public function testAllowAnonymousSetToBoolAfterInit(): void
    {
        Craft::$app->getConfig()->getGeneral()->isSystemLive = true;
        $controller = new class('test', Craft::$app) extends Controller {
            public bool $allowAnonymousAfterInit;
            protected array|bool|int $allowAnonymous = ['foo'];

            public function beforeAction($action): bool
            {
                $this->allowAnonymous = $this->allowAnonymousAfterInit;
                return parent::beforeAction($action);
            }

            public function actionFoo(): void
            {
            }
        };

        $controller->allowAnonymousAfterInit = true;
        self::assertTrue($controller->beforeAction($controller->createAction('foo')));

        $controller->allowAnonymousAfterInit = false;
        $this->tester->expectThrowable(ForbiddenHttpException::class, function () use ($controller): void {
            $controller->beforeAction($controller->createAction('foo'));
        });
    }

    /**
     * @throws Exception
     */
    public function testTemplateRendering(): void
    {
        // We need to render a template from the site dir.
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_SITE);

        $response = $this->controller->renderTemplate('template.twig');
        (new TemplateResponseFormatter())->format($response);

        // Again. If this is all good. We can expect Yii to do its thing.
        self::assertSame('Im a template!', $response->content);
        self::assertSame(TemplateResponseFormatter::FORMAT, $response->format);
        self::assertSame('text/html; charset=UTF-8', $response->getHeaders()->get('content-type'));
    }

    /**
     * If the content-type headers are already set. Render Template should ignore attempting to set them.
     *
     * @throws Exception
     */
    public function testTemplateRenderingIfHeadersAlreadySet(): void
    {
        // We need to render a template from the site dir.
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_SITE);
        Craft::$app->getResponse()->getHeaders()->set('content-type', 'HEADERS');

        $response = $this->controller->renderTemplate('template.twig');
        (new TemplateResponseFormatter())->format($response);

        // Again. If this is all good. We can expect Yii to do its thing.
        self::assertSame('Im a template!', $response->content);
        self::assertSame(TemplateResponseFormatter::FORMAT, $response->format);
        self::assertSame('HEADERS', $response->getHeaders()->get('content-type'));
    }

    /**
     * @throws Exception
     * @throws InvalidConfigException
     * @throws BadRequestHttpException
     */
    public function testRedirectToPostedUrl(): void
    {
        $this->tester->mockCraftMethods('request', [
            'getPathInfo' => '',
        ]);
        $this->controller->request = Craft::$app->getRequest();

        $redirect = Craft::$app->getSecurity()->hashData('craft/do/stuff');

        // Default
        $default = $this->controller->redirectToPostedUrl();

        // Test that with nothing passed in. It defaults to the base. See self::getBaseUrlForRedirect() for more info.
        self::assertSame(TestSetup::SITE_URL, $default->headers->get('Location'));

        // What happens when we pass in a param.
        Craft::$app->getRequest()->setBodyParams(['redirect' => $redirect]);
        $default = $this->controller->redirectToPostedUrl();
        self::assertSame(TestSetup::SITE_URL . 'craft/do/stuff', $default->headers->get('Location'));
    }

    /**
     * @throws BadRequestHttpException
     */
    public function testRedirectToPostedWithSetDefault(): void
    {
        $withDefault = $this->controller->redirectToPostedUrl(null, 'craft/do/stuff');
        self::assertSame(TestSetup::SITE_URL . 'craft/do/stuff', $withDefault->headers->get('Location'));
    }

    public function testAsJsonP(): void
    {
        $result = $this->controller->asJsonP(['test' => 'test']);
        self::assertSame(Response::FORMAT_JSONP, $result->format);
        self::assertSame(['test' => 'test'], $result->data);
    }

    public function testAsRaw(): void
    {
        $result = $this->controller->asRaw(['test' => 'test']);
        self::assertSame(Response::FORMAT_RAW, $result->format);
        self::assertSame(['test' => 'test'], $result->data);
    }

    public function testAsErrorJson(): void
    {
        $result = $this->controller->asErrorJson('im an error');
        self::assertSame(Response::FORMAT_JSON, $result->format);
        self::assertSame(['error' => 'im an error'], $result->data);
    }

    public function testRedirect(): void
    {
        self::assertSame(TestSetup::SITE_URL . 'do/stuff', $this->controller->redirect('do/stuff')->headers->get('Location'));

        // We dont use _getBaseUrlForRedirect because the :port80 wont work with urlWithScheme.
        self::assertSame(rtrim(TestSetup::SITE_URL, '/') . ':80/', $this->controller->redirect(null)->headers->get('Location'));

        // Absolute url
        self::assertSame(
            'https://craftcms.com',
            $this->controller->redirect('https://craftcms.com')->headers->get('Location')
        );

        // Custom status code
        self::assertSame(
            500,
            $this->controller->redirect('https://craftcms.com', 500)->statusCode
        );
    }

    public static function statefulRequestData(): array
    {
        return [
            'CSRF token from a stateful domain' => [true, ['Origin' => 'https://spa.example.com'], true, true],
            'bearer token from a stateful domain' => [true, ['Origin' => 'https://spa.example.com', 'Authorization' => 'Bearer token'], false, false],
            'guest without a CSRF token' => [false, ['Origin' => 'https://spa.example.com'], false, false],
            'other domain' => [true, ['Origin' => 'https://evil.example.com'], true, false],
        ];
    }

    #[DataProvider('statefulRequestData')]
    public function testAuthenticateStatefulRequest(bool $signedIn, array $headers, bool $sendCsrfToken, bool $expected): void
    {
        $this->prepareStatefulRequest($signedIn, $headers, $sendCsrfToken ? Craft::$app->getRequest()->getCsrfToken() : null);

        self::assertSame($expected, $this->controller->authenticateStatefulRequest());
    }

    public function testAuthenticateStatefulRequestValidatesCsrfTokens(): void
    {
        $this->prepareStatefulRequest(true, ['Origin' => 'https://spa.example.com'], 'nope');

        $this->expectException(BadRequestHttpException::class);
        $this->controller->authenticateStatefulRequest();
    }

    private function prepareStatefulRequest(bool $signedIn, array $headers, ?string $csrfToken): void
    {
        Craft::$app->getConfig()->getGeneral()->statefulDomains = ['spa.example.com'];
        $this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        if ($signedIn) {
            Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        }

        $requestHeaders = Craft::$app->getRequest()->getHeaders();
        foreach ($headers as $name => $value) {
            $requestHeaders->set($name, $value);
        }
        if ($csrfToken !== null) {
            $requestHeaders->set('X-CSRF-Token', $csrfToken);
        }
    }

    protected function _after(): void
    {
        Craft::$app->getConfig()->getGeneral()->statefulDomains = [];
        Craft::$app->getUser()->setIdentity(null);
        Craft::$app->getRequest()->getHeaders()->removeAll();
        if ($this->requestMethod !== null) {
            $_SERVER['REQUEST_METHOD'] = $this->requestMethod;
        } else {
            unset($_SERVER['REQUEST_METHOD']);
        }

        parent::_after();
    }

    protected function _before(): void
    {
        parent::_before();
        $_SERVER['REQUEST_URI'] = 'https://craftcms.com/admin/dashboard';
        $this->controller = new TestController('test', Craft::$app);
    }
}

/**
 * A filter that applies to `step-2` regardless of `only` and `except`.
 */
class ActionIdIgnoringFilter extends ActionFilter
{
    protected function isActive($action): bool
    {
        return $action->id === 'step-2';
    }
}
