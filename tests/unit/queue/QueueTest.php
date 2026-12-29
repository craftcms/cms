<?php

namespace crafttests\unit\queue;

use Craft;
use craft\elements\Entry;
use craft\queue\jobs\ResaveElements;
use craft\test\TestCase;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\TemplateResponseFormatter;

class QueueTest extends TestCase
{
    /**
     * The queue runner script is added after the template formatter sets Content-Length.
     *
     * @see https://github.com/craftcms/cms/issues/21797
     */
    public function testContentLengthIncludesQueueRunnerScript(): void
    {
        Craft::$app->getConfig()->getGeneral()->sendContentLengthHeader = true;

        $response = $this->sendTemplateResponse('index');

        self::assertStringStartsWith('<h1>Hello</h1>', $response->content);
        self::assertStringContainsString('XMLHttpRequest', (string) $response->content);
        self::assertSame((string)strlen($response->content), $response->getHeaders()->get('content-length'));
    }

    /**
     * The queue runner script isn't added to templates that set a non-HTML content type.
     *
     * @see https://github.com/craftcms/cms/issues/22050
     */
    public function testQueueRunnerScriptSkipsJsonTemplates(): void
    {
        $response = $this->sendTemplateResponse('queue-runner-json');

        self::assertSame('application/json', $response->getHeaders()->get('content-type'));
        self::assertSame('{"ok": true}', $response->content);
    }

    /**
     * Renders a site template with a job waiting, following Response::send() up to sending the headers.
     */
    private function sendTemplateResponse(string $template): Response
    {
        Craft::$app->getConfig()->getGeneral()->runQueueAutomatically = true;
        Craft::$app->getRequest()->setIsCpRequest(false);

        $response = new Response();
        $response->attachBehavior(TemplateResponseBehavior::NAME, [
            'class' => TemplateResponseBehavior::class,
            'template' => $template,
            'templateMode' => 'site',
        ]);
        $response->formatters[TemplateResponseFormatter::FORMAT] = TemplateResponseFormatter::class;
        $response->format = TemplateResponseFormatter::FORMAT;
        Craft::$app->set('response', $response);

        Craft::$app->getQueue()->push(new ResaveElements(['elementType' => Entry::class]));

        $response->trigger(Response::EVENT_BEFORE_SEND);
        $this->invokeMethod($response, 'prepare');
        $response->trigger(Response::EVENT_AFTER_PREPARE);

        return $response;
    }
}
