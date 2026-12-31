<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue\Listeners;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\RunQueue;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Json;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\action_url;

/**
 * Adds the queue runner after Laravel prepares the response and Craft applies template headers.
 *
 * @since 6.0.0
 */
readonly class InjectQueueRunner
{
    public const string RUN_QUEUE = 'craft.runQueue';

    public function __construct(
        private Queue $queue,
        private JobProgress $progressService,
    ) {}

    public static function handle(RequestHandled $event): void
    {
        // The event carries the original request, which has no route if Craft rewrote the URL.
        $request = request();
        $route = $request->route();
        if ($route === null || array_intersect(['craft.web', RunQueue::class], $route->excludedMiddleware())) {
            return;
        }

        $enabled = $request->attributes->get(self::RUN_QUEUE)
            ?? $route->getMetadata(self::RUN_QUEUE)
            ?? in_array('craft.web', $route->middleware(), true);

        if (! $enabled) {
            return;
        }

        // Laravel dispatches RequestHandled outside its exception handling, so a failed queue check must not break the page.
        try {
            app(self::class)->inject($request, $event->response);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @internal */
    public function inject(Request $request, Response $response): void
    {
        if (! Cms::isInstalled() || ! Cms::config()->queue->runAutomatically) {
            return;
        }

        if ($request->ajax() || $request->isMethod('HEAD')) {
            return;
        }

        if (! $response->isSuccessful() || $response->isEmpty() || $response->getStatusCode() === Response::HTTP_RESET_CONTENT) {
            return;
        }

        // Changing the body would invalidate a compressed body or an ETag that was computed for it.
        if ($response->headers->has('ETag') || ! in_array(strtolower((string) $response->headers->get('Content-Encoding', 'identity')), ['', 'identity'], true)) {
            return;
        }

        $contentType = (string) $response->headers->get('Content-Type');
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        if (! in_array($mediaType, ['text/html', 'application/xhtml+xml'], true)) {
            return;
        }

        $content = $response->getContent();
        if ($content === false || $this->progressService->hasReservedJobs() || $this->queue->size() === 0) {
            return;
        }

        $url = Json::encode(action_url('queue/run'));

        $js = <<<JS
        <script type="text/javascript">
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
    }
}
