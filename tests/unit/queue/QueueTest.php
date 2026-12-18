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
        Craft::$app->getConfig()->getGeneral()->runQueueAutomatically = true;
        Craft::$app->getRequest()->setIsCpRequest(false);

        $response = new Response();
        $response->attachBehavior(TemplateResponseBehavior::NAME, [
            'class' => TemplateResponseBehavior::class,
            'template' => 'index',
            'templateMode' => 'site',
        ]);
        $response->formatters[TemplateResponseFormatter::FORMAT] = TemplateResponseFormatter::class;
        $response->format = TemplateResponseFormatter::FORMAT;
        Craft::$app->set('response', $response);

        Craft::$app->getQueue()->push(new ResaveElements(['elementType' => Entry::class]));

        // Same steps as Response::send(), up to sending the headers
        $response->trigger(Response::EVENT_BEFORE_SEND);
        $this->invokeMethod($response, 'prepare');
        $response->trigger(Response::EVENT_AFTER_PREPARE);

        self::assertStringStartsWith('<h1>Hello</h1>', $response->content);
        self::assertStringContainsString('XMLHttpRequest', (string) $response->content);
        self::assertSame((string)strlen($response->content), $response->getHeaders()->get('content-length'));
    }
}
