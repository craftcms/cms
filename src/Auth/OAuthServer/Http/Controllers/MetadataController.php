<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuthServer\Http\Controllers;

use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** @since 6.0.0 */
readonly class MetadataController
{
    public function __construct(private OAuthResources $resources) {}

    public function resource(Request $request): JsonResponse
    {
        $resource = $this->resourceFor($request);
        // Matched by the metadata URL's path, so the resource comes from the current settings, even with cached routes
        $resourceUrl = $resource->resourceUrlFor($request->getSchemeAndHttpHost().Str::after($request->getPathInfo(), 'oauth-protected-resource'));

        return new JsonResponse($resource->protectedResourceMetadataFor($resourceUrl));
    }

    public function authorizationServer(Request $request): JsonResponse
    {
        return new JsonResponse($this->resourceFor($request)->authorizationServerMetadata());
    }

    private function resourceFor(Request $request): OAuthResource
    {
        return $this->resources->forRequest($request) ?? abort(404);
    }
}
