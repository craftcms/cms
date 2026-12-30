<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Http;

use Closure;
use CraftCms\Yii2Adapter\LooseEnds\LegacyUsage;
use Illuminate\Http\Request;

readonly class NormalizeLegacyPath
{
    public function handle(Request $request, Closure $next): mixed
    {
        // A GET or HEAD body must not change the request's target (RFC 9110 §9.3.1).
        $path = in_array($request->method(), ['GET', 'HEAD'], true)
            ? $request->query('p')
            : $request->get('p');

        if ($request->uri()->path() !== 'index.php' || $path === null) {
            return $next($request);
        }

        LegacyUsage::record(
            'request.index-php-path',
            'Requests use `index.php?p=` URLs. Configure the web server to rewrite requests to `index.php`, and use path URLs.',
            requestLevel: true,
        );

        $query = $request->query->all();
        unset($query['p']);

        $normalizedRequest = $request->duplicateWithUri((string)$path, $query);
        $normalizedRequest->request->remove('p');

        app()->instance('request', $normalizedRequest);

        return $next($normalizedRequest);
    }
}
