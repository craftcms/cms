<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy;

use Craft;
use craft\base\ElementAction;
use craft\elements\actions\Delete as LegacyDelete;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Contracts\ElementActionInterface;
use CraftCms\Yii2Adapter\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

class ElementActionCompatibilityTest extends TestCase
{
    public function testLegacyActionClassNamesStillInstantiate(): void
    {
        $action = Craft::$app->getElements()->createAction(LegacyDelete::class);

        $this->assertInstanceOf(LegacyDelete::class, $action);
        $this->assertInstanceOf(Delete::class, $action);
        $this->assertInstanceOf(ElementActionInterface::class, $action);
    }

    public function testLegacyElementActionSupportsYiiDefineRules(): void
    {
        $action = new class() extends ElementAction {
            public ?string $status = null;

            protected function defineRules(): array
            {
                return [
                    [['status'], 'required'],
                ];
            }
        };

        $this->assertFalse($action->validate());
        $this->assertTrue($action->hasErrors('status'));
        $this->assertSame(['Status cannot be blank.'], $action->getErrors('status'));

        $action->status = 'enabled';

        $this->assertTrue($action->validate());
        $this->assertFalse($action->hasErrors('status'));
    }

    public function testLegacyDownloadActionsExposeSymfonyResponses(): void
    {
        $action = new class() extends ElementAction {
            public static function isDownload(): bool
            {
                return true;
            }
        };

        $response = Craft::$app->getResponse();
        $response->clear();
        $response->setStatusCode(200);
        $response->content = 'downloaded';
        $response->setDownloadHeaders('entries.txt');

        $downloadResponse = $action->getResponse();

        $this->assertInstanceOf(Response::class, $downloadResponse);
        $this->assertSame('downloaded', $downloadResponse->getContent());
        $this->assertStringContainsString('entries.txt', (string)$downloadResponse->headers->get('content-disposition'));
    }
}
