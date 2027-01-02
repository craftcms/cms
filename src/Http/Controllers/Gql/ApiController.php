<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Gql;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateAccessToken;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateStatefulRequest;
use CraftCms\Cms\Http\Responses\GqlResponse;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites as SiteSites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Models\User as OAuthUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use ValueError;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class ApiController extends GqlController implements HasMiddleware
{
    /** The header that GraphQL tokens can be sent in, alongside a user’s access token in the Authorization header. */
    private const string GQL_TOKEN_HEADER = 'X-Craft-Gql-Token';

    public function __construct(
        private GeneralConfig $generalConfig,
        private Gql $gql,
        private SiteSites $sites,
    ) {}

    /**
     * Lets requests from stateful domains use the session, on every route to the API, including custom ones.
     *
     * @return list<class-string>
     */
    public static function middleware(): array
    {
        return [AuthenticateStatefulRequest::class];
    }

    public function __invoke(Request $request): Response
    {
        $this->ensureGqlEnabled();

        $schema = $this->resolveSchema($request);

        $this->enforceSiteAccess($schema);

        [$singleQuery, $queries] = $this->resolveQueries($request);

        if ($this->generalConfig->gql->maxBatchSize && count($queries) > $this->generalConfig->gql->maxBatchSize) {
            abort(400, sprintf(
                'No more than %s GraphQL %s can be executed in a single batch.',
                $this->generalConfig->gql->maxBatchSize,
                Str::plural('query', $this->generalConfig->gql->maxBatchSize),
            ));
        }

        $cacheHeader = $request->headers->get('x-craft-gql-cache');
        $cache = $request->headers->get('x-craft-gql-cache') ? ($cacheHeader === 'cache') : null;

        if ($cache !== null) {
            $cacheSetting = $this->generalConfig->gql->enableCaching;
            $this->generalConfig->gql->enableCaching = $cache;
        }

        $result = [];
        $hasMutations = false;

        foreach ($queries as $key => [$query, $variables, $operationName]) {
            $query = is_string($query) ? trim($query) : trim((string) ($query ?? ''));
            $operationName = is_string($operationName) ? $operationName : null;

            try {
                if ($query === '') {
                    throw new ValueError('No GraphQL query was supplied');
                }

                $result[$key] = $this->gql->executeQuery(
                    $schema,
                    $query,
                    is_array($variables) ? $variables : null,
                    $operationName,
                    app()->hasDebugModeEnabled(),
                );
            } catch (ValueError $e) {
                $result[$key] = [
                    'errors' => [[
                        'message' => $e->getMessage(),
                    ]],
                ];
            } catch (Throwable $e) {
                report($e);

                $result[$key] = [
                    'errors' => [
                        $this->shouldShowExceptionDetails()
                            ? $this->exceptionAsArray($e)
                            : ['message' => t('Something went wrong when processing the GraphQL query.')],
                    ],
                ];
            }

            if (GqlHelper::isMutation($query, $operationName)) {
                $hasMutations = true;
            }
        }

        if (isset($cacheSetting)) {
            $this->generalConfig->gql->enableCaching = $cacheSetting;
        }

        $response = new GqlResponse($singleQuery ? reset($result) : $result);

        // Results for session requests can depend on the session, so keep them out of shared caches
        if ($hasMutations || $cache === false || $schema->session) {
            $response->nocache();
        }

        return $response;
    }

    /**
     * @return array{0:bool,1:array<int|string,array{0:mixed,1:mixed,2:mixed}>}
     */
    private function resolveQueries(Request $request): array
    {
        $query = null;
        $operationName = null;
        $variables = null;

        if ($request->isMethod('POST')) {
            if ($this->normalizedContentType($request) === 'application/graphql') {
                $query = $request->getContent();
            } else {
                $query = $request->input('query');
                $operationName = $request->input('operationName');
                $variables = $request->input('variables');
            }
        }

        if (($queryOverride = $request->query('query')) !== null) {
            $query = $queryOverride;
        }

        if (($variablesOverride = $request->query('variables')) !== null) {
            try {
                $variables = Json::decode($variablesOverride);
            } catch (InvalidArgumentException) {
                abort(400, 'The variables param must be valid JSON');
            }
        }

        if (($operationNameOverride = $request->query('operationName')) !== null) {
            $operationName = $operationNameOverride;
        }

        $queries = [];
        $singleQuery = $query !== null;

        if ($singleQuery) {
            $queries[] = [$query, $variables, $operationName];
        } else {
            if ($this->normalizedContentType($request) === 'application/json') {
                foreach ($request->json()->all() as $key => $param) {
                    $queries[$key] = [
                        is_array($param) ? ($param['query'] ?? null) : null,
                        is_array($param) ? ($param['variables'] ?? null) : null,
                        is_array($param) ? ($param['operationName'] ?? null) : null,
                    ];
                }
            }

            if ($queries === []) {
                $singleQuery = true;
                $queries[] = [null, null, null];
            }
        }

        return [$singleQuery, $queries];
    }

    private function resolveSchema(Request $request): GqlSchema
    {
        $requestHeaders = $request->headers;

        if ($requestHeaders->has('X-Craft-Gql-Schema')) {
            $user = $request->craftUser();

            abort_if(! $user, 401, 'Unauthenticated.');
            abort_unless($user->isAdmin(), 403, 'User is not permitted to perform this action.');

            $schemaUid = (string) $requestHeaders->get('X-Craft-Gql-Schema');

            if ($schemaUid === '*') {
                $schema = GqlHelper::createFullAccessSchema();
            } else {
                $schema = $this->gql->getSchemaByUid($schemaUid);

                abort_if($schema === null, 400, 'Invalid X-Craft-Gql-Schema header');
            }

            // Requests from stateful domains run with the session, so don’t change the cached schema
            if ($request->attributes->get(AuthenticateStatefulRequest::ATTRIBUTE) === true) {
                $schema = clone $schema;
                $schema->session = true;
            }

            return $schema;
        }

        // AuthenticateAccessToken authenticated the request’s access token, if it has one. When an X-Craft-Gql-Token
        // header is present, its token determines the schema, so the access token only logs the user in.
        $oauthUser = $request->attributes->get(AuthenticateAccessToken::USER_ATTRIBUTE);

        if ($oauthUser instanceof OAuthUser && ! $requestHeaders->has(self::GQL_TOKEN_HEADER)) {
            return $this->gql->getSchemaForUser($oauthUser->asElement(), $oauthUser->tokenCan(Gql::SCOPE_WRITE));
        }

        if ($request->attributes->get(AuthenticateStatefulRequest::ATTRIBUTE) === true) {
            $schema = $this->resolveSessionSchema($request);

            if ($schema) {
                return $schema;
            }
        }

        $token = $this->resolveToken($request, $this->gql);

        if (! $token) {
            try {
                return $this->gql->getActiveSchema();
            } catch (GqlException) {
                abort(400, 'Missing Authorization header');
            }
        }

        $now = now('UTC');

        if (
            ! $token->lastUsed ||
            Date::instance($token->lastUsed)->setTimezone('UTC')->format('Y-m-d H:i') !== $now->format('Y-m-d H:i')
        ) {
            $token->lastUsed = $now;
            $this->gql->saveToken($token);
        }

        return $token->getSchema();
    }

    /**
     * Returns the schema for a request from a first-party front end listed in the `security.statefulDomains` config
     * setting, which {@see AuthenticateStatefulRequest} has checked.
     *
     * Signed-in users with permission to use the GraphQL API get the schema for their account, and everyone else gets
     * the public schema, if it’s enabled. Either way, the schema can use the session.
     */
    private function resolveSessionSchema(Request $request): ?GqlSchema
    {
        $user = $request->craftUser();

        if ($user?->can('accessGraphql')) {
            $schema = $this->gql->getSchemaForUser($user->asElement());
        } else {
            $schema = $this->resolvePublicToken($this->gql)?->getSchema();

            if (! $schema) {
                return null;
            }

            // Don’t change the cached public schema
            $schema = clone $schema;
        }

        $schema->session = true;

        return $schema;
    }

    private function resolveToken(Request $request, Gql $gqlService): ?GqlToken
    {
        // A GraphQL token in an X-Craft-Gql-Token header takes precedence, so requests can pair it with an access
        // token in the Authorization header
        $headerToken = $request->headers->get(self::GQL_TOKEN_HEADER);

        if ($headerToken !== null) {
            try {
                $token = $gqlService->getTokenByAccessToken($headerToken);
            } catch (InvalidArgumentException) {
                $token = null;
            }

            abort_unless($token?->getIsValid(), 400, 'Invalid X-Craft-Gql-Token header');

            return $token;
        }

        $bearerToken = $request->bearerToken();

        if ($bearerToken) {
            try {
                $token = $gqlService->getTokenByAccessToken($bearerToken);

                abort_if(! $token->getIsValid(), 400, 'Invalid Authorization header');

                return $token;
            } catch (InvalidArgumentException) {
            }
        }

        return $this->resolvePublicToken($gqlService);
    }

    private function resolvePublicToken(Gql $gqlService): ?GqlToken
    {
        try {
            $token = $gqlService->getPublicToken();
        } catch (Throwable $e) {
            Log::info('Could not obtain the public token: '.$e->getMessage());
            report($e);

            return null;
        }

        return $token && $token->getIsValid() ? $token : null;
    }

    private function enforceSiteAccess(GqlSchema $schema): void
    {
        $allowedSites = GqlHelper::getAllowedSites($schema);
        $allowedSiteIds = array_flip(array_map(fn (Site $site): ?int => $site->id, $allowedSites));

        $currentSite = $this->sites->getCurrentSite();

        if (isset($allowedSiteIds[$currentSite->id])) {
            return;
        }

        $primarySite = $this->sites->getPrimarySite();

        if ($currentSite->id !== $primarySite->id && isset($allowedSiteIds[$primarySite->id])) {
            $this->sites->setCurrentSite($primarySite);

            return;
        }

        foreach ($this->sites->getAllSites() as $site) {
            if (isset($allowedSiteIds[$site->id])) {
                $this->sites->setCurrentSite($site);

                return;
            }
        }

        abort(403, sprintf('Schema doesn’t have access to the “%s” site.', $currentSite->getName()));
    }

    private function normalizedContentType(Request $request): ?string
    {
        $contentType = $request->headers->get('Content-Type');

        if ($contentType === null) {
            return null;
        }

        if (($pos = strpos($contentType, ';')) !== false) {
            $contentType = substr($contentType, 0, $pos);
        }

        return strtolower(trim($contentType));
    }

    /** @return array<string, mixed> */
    private function exceptionAsArray(Throwable $e): array
    {
        $array = [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => array_map(function (array $step): array {
                unset($step['args']);

                return $step;
            }, $e->getTrace()),
        ];

        if ($e->getPrevious() !== null) {
            $array['previous'] = $this->exceptionAsArray($e->getPrevious());
        }

        return $array;
    }

    private function shouldShowExceptionDetails(): bool
    {
        if (app()->hasDebugModeEnabled()) {
            return true;
        }

        $user = currentUser();

        return $user && $user->isAdmin() && $user->getPreference('showExceptionView');
    }
}
