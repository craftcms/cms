<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Craft;
use craft\base\Element;
use craft\elements\Asset;
use craft\elements\User;
use craft\events\DeleteElementEvent;
use craft\events\ElementEvent;
use craft\events\LocateUploadedFilesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Volume;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use RuntimeException;
use yii\base\Event;

class AssetsUploadTest extends TestCase
{
    /** @var AssetsField[] */
    private array $fields = [];
    private ?FieldLayout $originalLayout = null;
    private ?string $originalSubpath = null;
    private Volume $volume;
    private Asset $owner;

    public function _fixtures(): array
    {
        return ['assets' => ['class' => AssetFixture::class]];
    }

    public function testUploadsAreRemovedWhenTheElementFailsValidation(): void
    {
        $this->upload(['files' => ['uploaded.txt']]);
        $this->owner->title = '';

        self::assertFalse(Craft::$app->getElements()->saveElement($this->owner));
        self::assertTrue($this->owner->hasErrors('title'));
        self::assertSame([], $this->owner->getFieldValue('files')->ids());
        self::assertFalse(Asset::find()->filename('uploaded*')->exists());
        self::assertFalse($this->volume->fileExists('field-upload-test/uploaded.txt'));
    }

    public function testUploadsAreKeptWhenADraftFailsValidation(): void
    {
        $this->owner = Craft::$app->getDrafts()->createDraft($this->owner);
        $this->upload(['files' => ['uploaded.txt']]);
        $this->owner->title = '';
        $this->owner->setScenario(Element::SCENARIO_LIVE);

        self::assertFalse(Craft::$app->getElements()->saveElement($this->owner));

        Event::off(AssetsField::class, AssetsField::EVENT_LOCATE_UPLOADED_FILES);
        self::assertTrue(Craft::$app->getElements()->saveElement($this->owner, false));

        $uploaded = Asset::find()->filename('uploaded.txt')->one();
        self::assertNotNull($uploaded);
        self::assertSame([$uploaded->id], Asset::find()->id($this->owner->id)->drafts()->status(null)->one()->getFieldValue('files')->ids());
        self::assertTrue($uploaded->getVolume()->fileExists($uploaded->getPath()));
    }

    public function testEarlierUploadsAreRemovedWhenALaterOneThrows(): void
    {
        $this->upload(['files' => ['uploaded.txt', 'uploaded-broken.txt']]);
        Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, function (ElementEvent $event): void {
            if ($event->element instanceof Asset && $event->element->getFilename() === 'uploaded-broken.txt') {
                throw new RuntimeException('Upload failed');
            }
        });

        try {
            Craft::$app->getElements()->saveElement($this->owner);
            self::fail('The save should have thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('Upload failed', $e->getMessage());
        }

        self::assertFalse(Asset::find()->filename('uploaded*')->exists());
        self::assertFalse($this->volume->fileExists('field-upload-test/uploaded.txt'));
    }

    public function testOtherUploadsAreRemovedWhenRemovingOneThrows(): void
    {
        $this->upload(['files' => ['uploaded.txt', 'uploaded-second.txt'], 'moreFiles' => ['uploaded-more.txt']]);
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, function (DeleteElementEvent $event): void {
            if ($event->element instanceof Asset && $event->element->getFilename() === 'uploaded.txt') {
                throw new RuntimeException('Delete failed');
            }
        });
        $this->owner->title = '';

        self::assertFalse(Craft::$app->getElements()->saveElement($this->owner));
        self::assertSame([], $this->owner->getFieldValue('files')->ids());
        self::assertFalse(Asset::find()->filename('uploaded-second.txt')->exists());
        self::assertFalse($this->volume->fileExists('field-upload-test/uploaded-second.txt'));
        self::assertFalse(Asset::find()->filename('uploaded-more.txt')->exists());
        self::assertFalse($this->volume->fileExists('field-upload-test/uploaded-more.txt'));
    }

    public function testUploadsAreRemovedWhenSomethingThrowsAfterOneIsSaved(): void
    {
        $this->upload(['files' => ['uploaded.txt']]);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function (ElementEvent $event): void {
            if ($event->element instanceof Asset && $event->element->getFilename() === 'uploaded.txt') {
                throw new RuntimeException('Listener failed');
            }
        });

        try {
            Craft::$app->getElements()->saveElement($this->owner);
            self::fail('The save should have thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('Listener failed', $e->getMessage());
        }

        self::assertFalse(Asset::find()->filename('uploaded*')->exists());
        self::assertFalse($this->volume->fileExists('field-upload-test/uploaded.txt'));
    }

    public function testFilesAreRemovedWhenAnUploadIsRolledBack(): void
    {
        $this->upload(['files' => ['uploaded.txt']]);
        Event::on(Asset::class, Asset::EVENT_AFTER_SAVE, function (Event $event): void {
            if ($event->sender->getFilename() === 'uploaded.txt') {
                throw new RuntimeException('Listener failed');
            }
        });

        try {
            Craft::$app->getElements()->saveElement($this->owner);
            self::fail('The save should have thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('Listener failed', $e->getMessage());
        }

        self::assertFalse(Asset::find()->filename('uploaded*')->exists());
        self::assertFalse($this->volume->fileExists('field-upload-test/uploaded.txt'));
    }

    public function testUploadsAreKeptWhenSomethingThrowsAfterTheElementIsSaved(): void
    {
        $this->upload(['files' => ['uploaded.txt']]);
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function (ElementEvent $event): void {
            if ($event->element === $this->owner) {
                throw new RuntimeException('Listener failed');
            }
        });

        try {
            Craft::$app->getElements()->saveElement($this->owner);
            self::fail('The save should have thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('Listener failed', $e->getMessage());
        }

        $owner = Asset::find()->id($this->owner->id)->one();
        $uploaded = Asset::find()->filename('uploaded.txt')->one();
        self::assertNotNull($uploaded);
        self::assertSame([$uploaded->id], $owner->getFieldValue('files')->ids());
        self::assertTrue($this->volume->fileExists('field-upload-test/uploaded.txt'));
    }

    /**
     * Uploads files to the owner’s Assets fields when it’s next saved.
     *
     * @param array<string, string[]> $filenames Filenames by field handle
     */
    private function upload(array $filenames): void
    {
        $files = [];

        foreach ($filenames as $handle => $names) {
            foreach ($names as $name) {
                $path = tempnam(sys_get_temp_dir(), 'upload');
                file_put_contents($path, $name);
                $files[$handle][] = ['filename' => $name, 'mimeType' => 'text/plain', 'path' => $path, 'type' => 'file'];
            }
        }

        Event::on(AssetsField::class, AssetsField::EVENT_LOCATE_UPLOADED_FILES, function (LocateUploadedFilesEvent $event) use ($files): void {
            if ($event->element === $this->owner) {
                /** @var AssetsField $field */
                $field = $event->sender;
                array_push($event->files, ...$files[$field->handle] ?? []);
            }
        });
    }

    protected function _before(): void
    {
        parent::_before();
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

        $this->volume = Craft::$app->getVolumes()->getVolumeById(1000);

        foreach (['files', 'moreFiles'] as $handle) {
            $field = new AssetsField([
                'name' => $handle,
                'handle' => $handle,
                'defaultUploadLocationSource' => "volume:{$this->volume->uid}",
                'defaultUploadLocationSubpath' => 'field-upload-test',
            ]);
            self::assertTrue(Craft::$app->getFields()->saveField($field));
            $this->fields[] = $field;
        }

        $this->originalLayout = $this->volume->getFieldLayout();
        $this->originalSubpath = $this->volume->getSubpath(false, false);
        $layout = new FieldLayout(['type' => Asset::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements(array_map(fn (AssetsField $field): \craft\fieldlayoutelements\CustomField => new CustomField($field), $this->fields));
        $layout->setTabs([$tab]);
        $this->volume->setFieldLayout($layout);
        $this->volume->setSubpath('volume-1000');
        self::assertTrue(Craft::$app->getVolumes()->saveVolume($this->volume), json_encode($this->volume->getErrors()));

        $this->owner = Asset::find()->filename('shinybrad.png')->one();
    }

    protected function _after(): void
    {
        Event::off(AssetsField::class, AssetsField::EVENT_LOCATE_UPLOADED_FILES);
        Event::off(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT);
        Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT);
        Event::off(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT);
        Event::off(Asset::class, Asset::EVENT_AFTER_SAVE);

        foreach (Asset::find()->filename('uploaded*')->all() as $asset) {
            Craft::$app->getElements()->deleteElement($asset, true);
        }

        if ($this->originalLayout) {
            $this->volume->setFieldLayout($this->originalLayout);
            $this->volume->setSubpath($this->originalSubpath);
            Craft::$app->getVolumes()->saveVolume($this->volume);
        }

        foreach ($this->fields as $field) {
            Craft::$app->getFields()->deleteField($field);
        }

        Craft::$app->getUser()->setIdentity(null);
        parent::_after();
    }
}
