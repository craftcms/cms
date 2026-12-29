<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\controllers;

use Craft;
use craft\elements\User;
use craft\errors\GqlException;
use craft\errors\MissingComponentException;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\GqlSchema;
use craft\models\GqlToken;
use craft\models\Site;
use craft\services\Gql as GqlService;
use craft\web\assets\graphiql\GraphiqlAsset;
use craft\web\Controller;
use craft\web\ErrorHandler;
use craft\web\Response;
use DateTimeZone;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use Throwable;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\base\InvalidValueException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response as YiiResponse;
use yii\web\UnauthorizedHttpException;

/**
 * The GqlController class is a controller that handles various GraphQL related tasks.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
class GraphqlController extends Controller
{
    protected array|bool|int $allowAnonymous = ['api'];

    public $defaultAction = 'api';

    /**
     * @var string[] The scopes of the request’s OAuth access token, once it’s authenticated
     */
    private array $_oauthScopes;

    /**
     * @throws NotFoundHttpException
     */
    public function beforeAction($action): bool
    {
        if (!Craft::$app->getConfig()->getGeneral()->enableGql) {
            throw new NotFoundHttpException(Craft::t('yii', 'Page not found.'));
        }

        if ($action->id === 'api') {
            $this->enableCsrfValidation = false;

            // Authenticate OAuth access tokens before the base controller's checks, so their users go through the
            // same checks as any other signed-in request, including control panel access for control panel requests.
            // Preflight requests stay anonymous, and admins' X-Craft-Gql-Schema requests are handled by _schema().
            // OAuth access tokens are JWTs, whereas GraphQL tokens never contain dots.
            $bearerToken = $this->request->getBearerToken();
            if (
                !$this->request->getIsOptions() &&
                !$this->request->getHeaders()->has('x-craft-gql-schema') &&
                $bearerToken &&
                substr_count($bearerToken, '.') === 2
            ) {
                $this->response->format = YiiResponse::FORMAT_JSON;
                $this->_authenticateOAuth();
                $this->allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;
            }
        }

        if (!parent::beforeAction($action)) {
            return false;
        }

        return true;
    }

    /**
     * Performs a GraphQL query.
     *
     * @throws BadRequestHttpException
     * @throws GqlException
     * @throws ForbiddenHttpException
     */
    public function actionApi(): YiiResponse
    {
        // Add CORS headers
        $headers = $this->response->getHeaders();
        $headers->setDefault('Access-Control-Allow-Credentials', 'true');
        $headers->setDefault('Access-Control-Allow-Headers', 'Authorization, Content-Type, X-Craft-Authorization, X-Craft-Gql-Token, X-Craft-Token');

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        if (is_array($generalConfig->allowedGraphqlOrigins)) {
            if (($origins = $this->request->getOrigin()) !== null) {
                $origins = ArrayHelper::filterEmptyStringsFromArray(array_map(trim(...), explode(',', $origins)));
                foreach ($origins as $origin) {
                    if (in_array($origin, $generalConfig->allowedGraphqlOrigins)) {
                        $headers->setDefault('Access-Control-Allow-Origin', $origin);
                        break;
                    }
                }
            }
        } elseif ($generalConfig->allowedGraphqlOrigins !== false) {
            $headers->setDefault('Access-Control-Allow-Origin', '*');
        }

        if ($this->request->getIsOptions()) {
            // This is just a preflight request, no need to run the actual query yet
            $this->response->format = YiiResponse::FORMAT_RAW;
            $this->response->data = '';
            return $this->response;
        }

        $this->response->format = YiiResponse::FORMAT_JSON;

        $gqlService = Craft::$app->getGql();
        $schema = $this->_schema($gqlService);

        $this->_enforceSiteAccess($schema);

        $query = null;
        $operationName = null;
        $variables = null;

        // Check the body if it's a POST request
        if ($this->request->getIsPost()) {
            // If it's an application/graphql request, the whole body is the query
            if ($this->request->getIsGraphql()) {
                $query = $this->request->getRawBody();
            } else {
                $query = $this->request->getBodyParam('query');
                $operationName = $this->request->getBodyParam('operationName');
                $variables = $this->request->getBodyParam('variables');
            }
        }

        // query/variables/operationName GET params supersede BODY params
        if (($qQuery = $this->request->getQueryParam('query')) !== null) {
            $query = $qQuery;
        }

        if (($qVariables = $this->request->getQueryParam('variables')) !== null) {
            // Must be valid JSON
            try {
                $variables = Json::decode($qVariables);
            } catch (InvalidArgumentException $e) {
                throw new BadRequestHttpException('The variables param must be valid JSON', 0, $e);
            }
        }

        if (($qOperationName = $this->request->getQueryParam('operationName')) !== null) {
            $operationName = $qOperationName;
        }

        $queries = [];
        if ($singleQuery = ($query !== null)) {
            $queries[] = [$query, $variables, $operationName];
        } else {
            if ($this->request->getIsJson()) {
                // Check if there are any queries defined in the JSON body
                foreach ($this->request->getBodyParams() as $key => $param) {
                    $queries[$key] = [$param['query'] ?? null, $param['variables'] ?? null, $param['operationName'] ?? null];
                }
            }

            if ($queries === []) {
                $singleQuery = true;
                $queries[] = [null, null, null];
            }
        }

        if ($generalConfig->maxGraphqlBatchSize && count($queries) > $generalConfig->maxGraphqlBatchSize) {
            throw new BadRequestHttpException(sprintf(
                'No more than %s GraphQL %s can be executed in a single batch.',
                $generalConfig->maxGraphqlBatchSize,
                $generalConfig->maxGraphqlBatchSize === 1 ? 'query' : 'queries'
            ));
        }


        // Generate all transforms immediately
        $generalConfig->generateTransformsBeforePageLoad = true;

        // Check for the cache-bust header
        $cacheHeader = $this->request->getHeaders()->get('x-craft-gql-cache');
        $cache = $cacheHeader ? ($cacheHeader === 'cache') : null;
        if ($cache !== null) {
            $cacheSetting = $generalConfig->enableGraphqlCaching;
            $generalConfig->enableGraphqlCaching = $cache;
        }

        $result = [];
        $hasMutations = false;

        foreach ($queries as $key => [$query, $variables, $operationName]) {
            $query = trim($query);
            $operationName = is_string($operationName) ? $operationName : null;
            try {
                if (empty($query)) {
                    throw new InvalidValueException('No GraphQL query was supplied');
                }
                $result[$key] = $gqlService->executeQuery($schema, $query, $variables, $operationName, App::devMode());
            } catch (InvalidValueException $e) {
                $result[$key] = [
                    'errors' => [
                        [
                            'message' => $e->getMessage(),
                        ],
                    ],
                ];
            } catch (Throwable $e) {
                /** @var ErrorHandler $errorHandler */
                $errorHandler = Craft::$app->getErrorHandler();
                $errorHandler->logException($e);
                $result[$key] = [
                    'errors' => [
                        $errorHandler->showExceptionDetails()
                            ? $errorHandler->exceptionAsArray($e)
                            : ['message' => Craft::t('app', 'Something went wrong when processing the GraphQL query.')],
                    ],
                ];
            }

            if (GqlHelper::isMutation($query, $operationName)) {
                $hasMutations = true;
            }
        }

        if (isset($cacheSetting)) {
            $generalConfig->enableGraphqlCaching = $cacheSetting;
        }

        $this->response->format = Response::FORMAT_GQL;
        $this->response->data = $singleQuery ? reset($result) : $result;

        // send no-cache headers?
        if ($hasMutations || $cache === false) {
            $this->response->setNoCacheHeaders();
        }

        return $this->response;
    }

    /**
     * Returns the requested GraphQL schema
     *
     * @throws ForbiddenHttpException
     * @throws BadRequestHttpException
     */
    private function _schema(GqlService $gqlService): GqlSchema
    {
        $requestHeaders = $this->request->getHeaders();

        // Admins can access schemas directly with a X-Craft-Gql-Schema header
        if ($requestHeaders->has('x-craft-gql-schema')) {
            $this->requireAdmin(false);
            $schemaUid = $requestHeaders->get('x-craft-gql-schema');
            if ($schemaUid === '*') {
                return GqlHelper::createFullAccessSchema();
            }
            $schema = $gqlService->getSchemaByUid($schemaUid);
            if (!$schema) {
                throw new BadRequestHttpException('Invalid X-Craft-Gql-Schema header');
            }
            return $schema;
        }

        // OAuth requests were authenticated by beforeAction(). When an X-Craft-Gql-Token header is present, its token
        // determines the schema, so the access token only logs the user in.
        if (isset($this->_oauthScopes) && !$requestHeaders->has('x-craft-gql-token')) {
            return $gqlService->getSchemaForUser(static::currentUser(), in_array(GqlService::SCOPE_WRITE, $this->_oauthScopes, true));
        }

        // First-party front ends listed in the statefulDomains config setting authenticate with the session instead
        if (($schema = $this->_sessionSchema($gqlService)) !== null) {
            return $schema;
        }

        $token = $this->_token($gqlService);

        // If we couldn't find a token, then return the active schema if there is one, otherwise bail
        if (!$token) {
            try {
                return $gqlService->getActiveSchema();
            } catch (GqlException) {
                throw new BadRequestHttpException('Missing Authorization header');
            }
        }

        // Update the lastUsed timestamp
        $now = DateTimeHelper::currentUTCDateTime();
        if (
            !$token->lastUsed ||
            $token->lastUsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i') !== $now->format('Y-m-d H:i')
        ) {
            $token->lastUsed = $now;
            $gqlService->saveToken($token);
        }

        return $token->getSchema();
    }

    /**
     * Authenticates the request’s OAuth access token, and sets its user as the identity for the request.
     *
     * @throws UnauthorizedHttpException
     */
    private function _authenticateOAuth(): void
    {
        $oauth = Craft::$app->getOAuth();
        $session = Craft::$app->getUser();
        $session->enableSession = false;
        $session->enableAutoLogin = false;
        $session->setIdentity(null);

        try {
            $user = $oauth->authenticate(ServerRequest::fromGlobals(), 'graphql', scopes: $scopes);
        } catch (OAuthServerException|InvalidConfigException $e) {
            if ($e instanceof InvalidConfigException && $oauth->hasKeys()) {
                throw $e;
            }

            $this->response->getHeaders()->set('WWW-Authenticate', sprintf(
                'Bearer error="invalid_token", resource_metadata="%s"',
                $oauth->resourceMetadataUrl('graphql'),
            ));
            $message = $e instanceof OAuthServerException ? $e->getMessage() : 'Invalid access token.';
            throw new UnauthorizedHttpException($message, previous: $e);
        }

        // Set the user as the identity for the request, so permission checks and element queries apply to them
        $session->setIdentity($user);
        $this->_oauthScopes = $scopes;
    }

    /**
     * Returns the schema for a request from a first-party front end listed in the statefulDomains config setting.
     *
     * Like any other session request from another origin, it must be a `POST` request with a valid CSRF token.
     * Requests with a GraphQL or OAuth token use that instead. Signed-in users with permission to use the GraphQL API
     * get the schema for their account, and everyone else gets the public schema. Either way, the schema can use the
     * session.
     *
     * @throws BadRequestHttpException if the CSRF token is missing or invalid
     */
    private function _sessionSchema(GqlService $gqlService): ?GqlSchema
    {
        $headers = $this->request->getHeaders();
        if (
            !$this->request->getIsPost() ||
            $headers->has('x-craft-gql-token') ||
            $this->request->getBearerToken() !== null ||
            !$this->request->getIsFromStatefulDomain()
        ) {
            return null;
        }

        // Guests that send no CSRF token, such as cookie-less public queries, are treated like any other request
        $user = static::currentUser();
        $sentToken = $this->request->getCsrfTokenFromHeader() !== null ||
            $this->request->getBodyParam($this->request->csrfParam) !== null;
        if (!$user && !$sentToken) {
            return null;
        }

        if (!$this->request->validateCsrfToken()) {
            throw new BadRequestHttpException(Craft::t('yii', 'Unable to verify your data submission.'));
        }

        if ($user?->can('accessGraphql')) {
            $schema = $gqlService->getSchemaForUser($user);
        } else {
            $schema = $this->_publicToken($gqlService)?->getSchema();
            if (!$schema) {
                return null;
            }
            // Don’t change the cached public schema
            $schema = clone $schema;
        }

        $schema->session = true;

        // The results can depend on the session, so keep them out of shared caches
        $this->response->setNoCacheHeaders();

        return $schema;
    }

    private function _token(GqlService $gqlService): ?GqlToken
    {
        // A GraphQL token in an X-Craft-Gql-Token header takes precedence, so requests can pair it with an OAuth
        // access token in the Authorization header
        $headerToken = $this->request->getHeaders()->get('x-craft-gql-token');
        if ($headerToken !== null) {
            try {
                $token = $gqlService->getTokenByAccessToken($headerToken);
            } catch (InvalidArgumentException) {
                $token = null;
            }

            if (!$token?->getIsValid()) {
                throw new BadRequestHttpException('Invalid X-Craft-Gql-Token header');
            }

            return $token;
        }

        $bearerToken = $this->request->getBearerToken();

        if ($bearerToken) {
            try {
                $token = $gqlService->getTokenByAccessToken($bearerToken);

                if (!$token->getIsValid()) {
                    throw new BadRequestHttpException('Invalid Authorization header');
                }

                return $token;
            } catch (InvalidArgumentException) {
            }
        }

        // Get the public schema, if it exists & is valid
        return $this->_publicToken($gqlService);
    }

    /**
     * Returns the public token, if it exists and is valid.
     */
    private function _publicToken(GqlService $gqlService): ?GqlToken
    {
        try {
            $token = $gqlService->getPublicToken();
        } catch (Throwable $e) {
            Craft::warning('Could not obtain the public token: ' . $e->getMessage());
            Craft::$app->getErrorHandler()->logException($e);
            return null;
        }

        return $token->getIsValid() ? $token : null;
    }

    /**
     * Enforce site access based on used schema.
     *
     * @throws ForbiddenHttpException
     * @throws \craft\errors\SiteNotFoundException
     */
    private function _enforceSiteAccess(GqlSchema $schema): void
    {
        $sitesService = Craft::$app->getSites();
        $allowedSites = GqlHelper::getAllowedSites($schema);
        $allowedSiteIds = array_flip(array_map(fn (Site $site): ?int => $site->id, $allowedSites));

        // check if schema has access to the current site
        $currentSite = $sitesService->getCurrentSite();
        if (isset($allowedSiteIds[$currentSite->id])) {
            return;
        }

        // if not, check if it has access to the primary site (if different from the current site)
        $primarySite = $sitesService->getPrimarySite();
        if ($currentSite->id !== $primarySite->id && isset($allowedSiteIds[$primarySite->id])) {
            $sitesService->setCurrentSite($primarySite);
            return;
        }

        // otherwise, loop through all sites until we find one that the token has access to
        foreach ($sitesService->getAllSites() as $site) {
            if (isset($allowedSiteIds[$site->id])) {
                $sitesService->setCurrentSite($site);
                return;
            }
        }

        // no allowed sites could be found, so throw a ForbiddenHttpException
        throw new ForbiddenHttpException(sprintf('Schema doesn’t have access to the “%s” site.', $currentSite->getName()));
    }

    /**
     * @throws ForbiddenHttpException
     * @throws InvalidConfigException
     * @throws BadRequestHttpException
     */
    public function actionGraphiql(): YiiResponse
    {
        $this->requireAdmin(false);
        $this->getView()->registerAssetBundle(GraphiqlAsset::class);

        $schemaUid = $this->request->getQueryParam('schemaUid');
        $gqlService = Craft::$app->getGql();

        // Ensure the public schema is created.
        Craft::$app->getGql()->getPublicSchema();

        if ($schemaUid && $schemaUid !== '*') {
            try {
                $selectedSchema = $gqlService->getSchemaByUid($schemaUid);
            } catch (InvalidArgumentException) {
                throw new BadRequestHttpException('Invalid token UID.');
            }
            Craft::$app->getSession()->authorize("graphql-schema:$schemaUid");
        } else {
            $selectedSchema = GqlHelper::createFullAccessSchema();
        }

        $schemas = [
            [
                'label' => Craft::t('app', 'Full Schema'),
                'value' => '*',
            ],
        ];

        foreach ($gqlService->getSchemas() as $schema) {
            $schemas[] = [
                'label' => $schema->name,
                'value' => $schema->uid,
            ];
        }

        return $this->renderTemplate('graphql/graphiql.twig', [
            'url' => UrlHelper::actionUrl('graphql/api'),
            'schemas' => $schemas,
            'selectedSchema' => $selectedSchema,
        ]);
    }

    /**
     * Redirects to the GraphQL Schemas/Tokens page in the control panel.
     *
     * @throws NotFoundHttpException if this isn't a control panel request
     * @throws ForbiddenHttpException if the logged-in user isn't an admin
     * @since 3.5.0
     */
    public function actionCpIndex(): YiiResponse
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        if (!$this->request->getIsCpRequest() || !$generalConfig->enableGql) {
            throw new NotFoundHttpException();
        }

        $this->requireAdmin(false);

        if ($generalConfig->allowAdminChanges) {
            return $this->redirect('graphql/schemas');
        }

        return $this->redirect('graphql/tokens');
    }

    /**
     * @throws ForbiddenHttpException
     * @since 3.4.0
     */
    public function actionViewSchemas(): YiiResponse
    {
        $this->requireAdmin();

        // Ensure the public schema is created.
        Craft::$app->getGql()->getPublicSchema();

        return $this->renderTemplate('graphql/schemas/_index.twig');
    }

    /**
     * @throws ForbiddenHttpException
     * @throws NotFoundHttpException
     * @since 3.4.0
     */
    public function actionEditToken(?int $tokenId = null, ?GqlToken $token = null): YiiResponse
    {
        $this->requireAdmin(false);

        $gqlService = Craft::$app->getGql();
        $accessToken = null;

        if ($token || $tokenId) {
            if (!$token) {
                $token = $gqlService->getTokenById($tokenId);
            }

            if (!$token || $token->getIsPublic()) {
                throw new NotFoundHttpException('Token not found');
            }

            // Keep a new token's access token when it's sent back after failing validation
            if (!$token->id) {
                $accessToken = $token->accessToken;
            }

            $title = trim($token->name ?? '') ?: Craft::t('app', 'Edit GraphQL Token');
        } else {
            $token = new GqlToken();
            $accessToken = $this->_generateToken();
            $title = trim($token->name ?? '') ?: Craft::t('app', 'Create a new GraphQL token');
        }

        $schemas = $gqlService->getSchemas();

        $schemaOptions = [];

        $publicSchema = $gqlService->getPublicSchema();

        foreach ($schemas as $schema) {
            if (!$publicSchema || $schema->id !== $publicSchema->id) {
                $schemaOptions[] = [
                    'label' => $schema->name,
                    'value' => $schema->id,
                ];
            }
        }

        if ($token->id && !$token->schemaId && $schemaOptions !== []) {
            // Add a blank option to the top so it's clear no schema is currently selected
            array_unshift($schemaOptions, [
                'label' => '',
                'value' => '',
            ]);
        }

        return $this->renderTemplate('graphql/tokens/_edit.twig', [
            'token' => $token,
            'title' => $title,
            'accessToken' => $accessToken,
            'schemaOptions' => $schemaOptions,
        ]);
    }

    /**
     * @throws BadRequestHttpException
     * @throws ForbiddenHttpException
     * @throws NotFoundHttpException
     * @throws MissingComponentException
     * @throws Exception
     * @since 3.4.0
     */
    public function actionSaveToken(): ?YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAdmin(false);
        $this->requireElevatedSession();

        $gqlService = Craft::$app->getGql();
        $tokenId = $this->request->getBodyParam('tokenId');

        if ($tokenId) {
            $token = $gqlService->getTokenById($tokenId);

            if (!$token) {
                throw new NotFoundHttpException('Token not found');
            }
        } else {
            $token = new GqlToken();
        }

        $token->name = $this->request->getBodyParam('name') ?? $token->name;
        $token->accessToken = $this->request->getBodyParam('accessToken') ?? $token->accessToken;
        $token->enabled = (bool)$this->request->getRequiredBodyParam('enabled');
        $token->schemaId = $this->request->getBodyParam('schema');

        if (!$this->_setTokenExpiryDate($token) || !$gqlService->saveToken($token)) {
            return $this->asFailure(
                Craft::t('app', 'Couldn’t save token.'),
                routeParams: [
                    'token' => $token,
                ]
            );
        }

        return $this->asSuccess(Craft::t('app', 'Schema saved.'));
    }

    /**
     * @throws BadRequestHttpException
     * @since 3.4.0
     */
    public function actionDeleteToken(): YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireAdmin(false);

        $schemaId = $this->request->getRequiredBodyParam('id');

        Craft::$app->getGql()->deleteTokenById($schemaId);

        return $this->asSuccess();
    }


    /**
     * @throws ForbiddenHttpException
     * @since 3.4.0
     */
    public function actionViewTokens(): YiiResponse
    {
        $this->requireAdmin(false);
        return $this->renderTemplate('graphql/tokens/_index.twig');
    }

    /**
     * @throws ForbiddenHttpException
     * @throws NotFoundHttpException
     * @since 3.4.0
     */
    public function actionEditSchema(?int $schemaId = null, ?GqlSchema $schema = null): YiiResponse
    {
        $this->requireAdmin();

        $gqlService = Craft::$app->getGql();

        if ($schema || $schemaId) {
            if (!$schema) {
                $schema = $gqlService->getSchemaById($schemaId);
            }

            if (!$schema) {
                throw new NotFoundHttpException('Schema not found');
            }

            $title = trim($schema->name) ?: Craft::t('app', 'Edit GraphQL Schema');
        } else {
            $schema = new GqlSchema();
            $title = trim($schema->name) ?: Craft::t('app', 'Create a new GraphQL Schema');
        }

        return $this->renderTemplate('graphql/schemas/_edit.twig', ['schema' => $schema, 'title' => $title]);
    }

    /**
     * @throws ForbiddenHttpException
     * @throws NotFoundHttpException
     * @since 3.4.0
     */
    public function actionEditPublicSchema(?GqlSchema $schema = null, ?GqlToken $token = null): YiiResponse
    {
        $this->requireAdmin();

        $gqlService = Craft::$app->getGql();

        if (!$schema) {
            $schema = $gqlService->getPublicSchema();
        }

        $token ??= $gqlService->getPublicToken();
        $title = Craft::t('app', 'Edit the public GraphQL schema');

        return $this->renderTemplate('graphql/schemas/_edit.twig', [
            'schema' => $schema,
            'token' => $token,
            'title' => $title,
        ]);
    }

    /**
     * @throws ForbiddenHttpException
     * @throws NotFoundHttpException
     * @since 3.4.0
     */
    public function actionSavePublicSchema(): ?YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAdmin();
        $this->requireElevatedSession();

        $gqlService = Craft::$app->getGql();
        $schema = $gqlService->getPublicSchema();
        $schema->scope = $this->request->getBodyParam('permissions') ?? [];

        $token = $gqlService->getPublicToken();
        $token->enabled = (bool)$this->request->getRequiredBodyParam('enabled');

        // Check the expiry date before saving anything
        if (!$this->_setTokenExpiryDate($token)) {
            $this->setFailFlash(Craft::t('app', 'Couldn’t save public schema settings.'));

            Craft::$app->getUrlManager()->setRouteParams([
                'schema' => $schema,
                'token' => $token,
            ]);

            return null;
        }

        if (!$gqlService->saveSchema($schema)) {
            $this->setFailFlash(Craft::t('app', 'Couldn’t save schema.'));

            // Send the schema back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'schema' => $schema,
            ]);

            return null;
        }

        if (!$gqlService->saveToken($token)) {
            $this->setFailFlash(Craft::t('app', 'Couldn’t save public schema settings.'));

            return null;
        }

        $this->setSuccessFlash(Craft::t('app', 'Schema saved.'));
        return $this->redirectToPostedUrl();
    }

    /**
     * @throws BadRequestHttpException
     * @throws ForbiddenHttpException
     * @throws NotFoundHttpException
     * @throws MissingComponentException
     * @throws Exception
     * @since 3.4.0
     */
    public function actionSaveSchema(): ?YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAdmin();
        $this->requireElevatedSession();

        $gqlService = Craft::$app->getGql();
        $schemaId = $this->request->getBodyParam('schemaId');

        if ($schemaId) {
            $schema = $gqlService->getSchemaById($schemaId);

            if (!$schema) {
                throw new NotFoundHttpException('Schema not found');
            }
        } else {
            $schema = new GqlSchema();
        }

        $schema->name = $this->request->getBodyParam('name') ?? $schema->name;
        $schema->scope = $this->request->getBodyParam('permissions') ?? [];

        if (!$gqlService->saveSchema($schema)) {
            $this->setFailFlash(Craft::t('app', 'Couldn’t save schema.'));

            // Send the schema back to the template
            Craft::$app->getUrlManager()->setRouteParams([
                'schema' => $schema,
            ]);

            return null;
        }

        $this->setSuccessFlash(Craft::t('app', 'Schema saved.'));
        return $this->redirectToPostedUrl($schema);
    }

    /**
     * @throws BadRequestHttpException
     * @since 3.4.0
     */
    public function actionDeleteSchema(): YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireAdmin();

        $schemaId = $this->request->getRequiredBodyParam('id');

        Craft::$app->getGql()->deleteSchemaById($schemaId);

        return $this->asSuccess();
    }

    /**
     * @throws BadRequestHttpException
     */
    public function actionFetchToken(): YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireAdmin(false);
        $this->requireElevatedSession();

        $tokenUid = $this->request->getRequiredBodyParam('tokenUid');

        try {
            $schema = Craft::$app->getGql()->getTokenByUid($tokenUid);
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid schema UID.');
        }

        return $this->asJson([
            'accessToken' => $schema->accessToken,
        ]);
    }

    public function actionGenerateToken(): YiiResponse
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireAdmin(false);

        return $this->asJson([
            'accessToken' => $this->_generateToken(),
        ]);
    }

    private function _generateToken(): string
    {
        return Craft::$app->getSecurity()->generateRandomString(32);
    }

    /**
     * Sets a token’s expiry date from the request, or adds an error to the token if the date can’t be read.
     */
    private function _setTokenExpiryDate(GqlToken $token): bool
    {
        $expiryDate = $this->request->getBodyParam('expiryDate');

        if ($expiryDate === null) {
            return true;
        }

        // A blank date clears the expiry, but one that can't be read mustn't
        $parts = is_array($expiryDate)
            ? [$expiryDate['datetime'] ?? null, $expiryDate['date'] ?? null, $expiryDate['time'] ?? null]
            : [$expiryDate];
        $filledParts = array_filter($parts, fn ($part): bool => $part !== null && $part !== '');

        if ($filledParts === []) {
            $token->expiryDate = null;
            return true;
        }

        $expiryDateTime = DateTimeHelper::toDateTime($expiryDate);

        // toDateTime() skips parts PHP considers empty, such as '0', and fills in the current date or midnight instead
        if (array_filter($filledParts, fn ($part): bool => empty($part)) || $expiryDateTime === false) {
            $token->addError('expiryDate', Craft::t('yii', 'The format of {attribute} is invalid.', [
                'attribute' => $token->getAttributeLabel('expiryDate'),
            ]));

            return false;
        }

        $token->expiryDate = $expiryDateTime;

        return true;
    }
}
