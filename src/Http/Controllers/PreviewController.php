<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Auth\Concerns\EnforcesPermissions;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Routing\ActionRoute;
use CraftCms\Cms\RouteToken\Data\RouteToken;
use CraftCms\Cms\RouteToken\Model\RouteToken as RouteTokenModel;
use CraftCms\Cms\RouteToken\RouteTokens;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class PreviewController
{
    use EnforcesPermissions;

    public function createToken(Request $request, RouteTokens $tokens): JsonResponse|RedirectResponse
    {
        // Craft 5 read these with `getParam()`, i.e. query *or* body: the View
        // links in the element editor are plain GET hrefs that mint a token and
        // redirect, so restricting this to POST left them with nothing to read.
        // Only the token's own keys are taken — a CP URL carries others (`site`)
        // that `RouteToken` rejects outright.
        $tokenData = new RouteToken(array_filter([
            'elementType' => $request->input('elementType'),
            'canonicalId' => $request->input('canonicalId'),
            'sourceId' => $request->input('sourceId'),
            'siteId' => $request->input('siteId'),
            'draftId' => $request->input('draftId'),
            'revisionId' => $request->input('revisionId'),
            'releaseId' => $request->input('releaseId'),
            'redirect' => $request->input('redirect'),
        ], fn (mixed $value): bool => $value !== null));

        if ($token = $request->input('previewToken')) {
            // Element editors sign pre-generated tokens as `preview:<token>:<userId>`
            try {
                $data = Crypt::decrypt($token);
                $data = is_string($data) ? explode(':', $data) : [];
            } catch (DecryptException) {
                $data = [];
            }

            abort_if(
                count($data) !== 3 ||
                $data[0] !== 'preview' ||
                $data[2] !== (string) $request->craftUser()?->getCraftUserId(),
                400,
                'Request contained an invalid preview token',
            );

            $tokenData->previewToken = $data[1];
        }

        // Only redirect to URLs that include the pre-generated token
        if (isset($tokenData->redirect)) {
            parse_str((string) parse_url($tokenData->redirect, PHP_URL_QUERY), $redirectParams);

            abort_if(
                ! isset($tokenData->previewToken) ||
                ($redirectParams[Cms::config()->routing->tokenParam] ?? null) !== $tokenData->previewToken,
                400,
                'Invalid redirect URL',
            );
        }

        $tokenData->validate(throw: true);

        match (true) {
            isset($tokenData->draftId) => $this->requireSessionAuthorization("previewDraft:{$tokenData->draftId}"),
            isset($tokenData->revisionId) => $this->requireSessionAuthorization("previewRevision:{$tokenData->revisionId}"),
            default => $this->requireSessionAuthorization("previewElement:{$tokenData->getCanonicalId()}"),
        };

        if (isset($tokenData->releaseId)) {
            $this->requireSessionAuthorization("previewRelease:{$tokenData->releaseId}");
        }

        $route = [
            ActionRoute::uriForSegments(['preview', 'preview'], false), [
                'elementType' => $tokenData->elementType,
                'canonicalId' => $tokenData->getCanonicalId(),
                'siteId' => $tokenData->siteId,
                'draftId' => $tokenData->draftId ?? null,
                'revisionId' => $tokenData->revisionId ?? null,
                'userId' => $request->craftUser()?->getCraftUserId(),
                ...(isset($tokenData->releaseId) ? ['releaseId' => $tokenData->releaseId] : []),
            ],
        ];

        $token = isset($tokenData->previewToken)
            ? $this->reusePreviewToken($tokens, $tokenData->previewToken, $route)
            : $tokens->createPreviewToken($route);

        abort_if($token === false, 500, t('Could not create a preview token.'));

        if (isset($tokenData->redirect)) {
            return redirect($tokenData->redirect);
        }

        return new JsonResponse(['token' => $token]);
    }

    /**
     * A pre-generated token is shared by everything on the edit screen, and
     * asked for again while it's in use, so it's created once and then kept
     * alive. Locked, as two of them can ask at once.
     *
     * @param  array<mixed>  $route
     */
    private function reusePreviewToken(RouteTokens $tokens, string $token, array $route): string|false
    {
        try {
            return Cache::lock("token:$token", 10)->block(5, function () use ($tokens, $token, $route) {
                $existing = RouteTokenModel::where('token', $token)->first();

                if (! $existing) {
                    try {
                        // In its own transaction, so a conflict only rolls back to a savepoint when nested,
                        // rather than aborting an enclosing Postgres transaction
                        return DB::transaction(fn (): string|false => $tokens->createPreviewToken($route, token: $token));
                    } catch (UniqueConstraintViolationException) {
                        // Another request created it after this one's lock expired
                        $existing = RouteTokenModel::where('token', $token)->firstOrFail();
                    }
                }

                abort_unless($existing->route == $route, 400, 'Invalid preview token.');

                $existing->expiryDate = now()->addSeconds($tokens->previewTokenDuration());
                $existing->save();

                return $existing->token;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }
}
