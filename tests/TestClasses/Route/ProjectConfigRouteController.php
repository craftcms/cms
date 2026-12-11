<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\Route;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectConfigRouteController
{
    public function __invoke(Request $request): JsonResponse
    {
        return new JsonResponse(['path' => $request->path()]);
    }

    public function archive(string $year, Request $request): JsonResponse
    {
        return new JsonResponse(['year' => $year, 'routeYear' => $request->route('year')]);
    }
}
