<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\action_url;

/**
 * Injects JavaScript into HTML responses to trigger the queue runner.
 *
 * Inside {@see SetHeaders}, it checks the response once the pending {@see ResponseHeaders} are applied, so it sees the
 * `Content-Type` that templates set.
 *
 * @since 6.0.0
 */
readonly class RunQueue
{
    private const string SCRIPT_TAG = '<script type="text/javascript" data-craft-queue-runner="1">';

    private ResponseHeaders $responseHeaders;

    public function __construct(
        private Queue $queue,
        private JobProgress $progressService,
        ?ResponseHeaders $responseHeaders = null,
    ) {
        $this->responseHeaders = $responseHeaders ?? app(ResponseHeaders::class);
    }

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $runQueue = function (Response $response) use ($request): void {
            if ($this->shouldInjectQueueRunner($request, $response)) {
                $this->injectQueueRunner($response);
            }
        };

        if (SetHeaders::isWrapping($request)) {
            $this->responseHeaders->modify($runQueue);
        } else {
            $runQueue($response);
        }

        return $response;
    }

    private function shouldInjectQueueRunner(Request $request, Response $response): bool
    {
        if (! Cms::isInstalled()) {
            return false;
        }

        if (! Cms::config()->queue->runAutomatically) {
            return false;
        }

        if ($request->ajax() || $request->isMethod('HEAD')) {
            return false;
        }

        if (! $response->isSuccessful() || $response->isEmpty() || $response->getStatusCode() === Response::HTTP_RESET_CONTENT) {
            return false;
        }

        $contentType = (string) $response->headers->get('Content-Type');

        if (! in_array(strtolower(trim(explode(';', $contentType)[0])), ['text/html', 'application/xhtml+xml'], true)) {
            return false;
        }

        // A nested request through the Yii bridge applies the same pending headers twice.
        if (str_contains((string) $response->getContent(), self::SCRIPT_TAG)) {
            return false;
        }

        if ($this->progressService->hasReservedJobs()) {
            return false;
        }

        if ($this->queue->size() === 0) {
            return false;
        }

        return true;
    }

    private function injectQueueRunner(Response $response): Response
    {
        $content = $response->getContent();

        if ($content === false) {
            return $response;
        }

        $url = Json::encode(action_url('queue/run'));

        $tag = self::SCRIPT_TAG;

        $js = <<<JS
        {$tag}
        /*<![CDATA[*/
        (function(){
          try {
            var req = new XMLHttpRequest();
            req.open('GET', $url, true)
            req.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            if (req.readyState === 4) return;
            req.send();
          } catch (e) {}
        })();
        /*]]>*/
        </script>
        JS;

        $pos = strripos($content, '</body>');

        if ($pos !== false) {
            $content = substr($content, 0, $pos).$js.substr($content, $pos);
        } else {
            $content .= $js;
        }

        $response->setContent($content);

        // Keep Content-Length in sync, if it was already set (e.g. via the legacy `sendContentLengthHeader` config setting)
        if ($response->headers->has('Content-Length')) {
            $response->headers->set('Content-Length', (string) strlen($content));
        }

        return $response;
    }
}
