<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy;

use Craft;
use craft\base\Element;
use craft\base\ElementExporter;
use craft\elements\exporters\Raw;
use craft\events\RegisterElementExportersEvent;
use CraftCms\Cms\Element\Contracts\ElementExporterInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Yii2Adapter\Tests\TestCase;
use yii\base\Event as YiiEvent;

class ElementExporterCompatibilityTest extends TestCase
{
    public function testLegacyExporterClassNamesStillInstantiate(): void
    {
        $exporter = Craft::$app->getElements()->createExporter(Raw::class);

        $this->assertInstanceOf(\CraftCms\Cms\Element\Exporters\Raw::class, $exporter);
    }

    public function testLegacyElementExporterBaseClassStillWorks(): void
    {
        $exporter = new class() extends ElementExporter {
            public function export(ElementQueryInterface $query): mixed
            {
                return [];
            }
        };

        $exporter->setElementType(Entry::class);

        $this->assertSame('entries', $exporter->getFilename());
        $this->assertInstanceOf(ElementExporterInterface::class, $exporter);
    }

    public function testLegacyRegisterExportersHandlersBridgeIntoRegisterExporters(): void
    {
        YiiEvent::on(Entry::class, Element::EVENT_REGISTER_EXPORTERS, function(RegisterElementExportersEvent $event): void {
            $event->exporters = [Raw::class];
        });

        $this->assertSame([Raw::class], Entry::exporters('*'));
    }
}
