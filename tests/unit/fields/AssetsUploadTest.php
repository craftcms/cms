<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Craft;
use craft\elements\Asset;
use craft\elements\User;
use craft\events\LocateUploadedFilesEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use yii\base\Event;

class AssetsUploadTest extends TestCase
{
    private ?AssetsField $field = null;
    private ?FieldLayout $originalLayout = null;
    private ?string $originalSubpath = null;

    public function _fixtures(): array
    {
        return ['assets' => ['class' => AssetFixture::class]];
    }

    public function testUploadsAreRemovedWhenTheElementFailsValidation(): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $this->field = new AssetsField([
            'name' => 'Files',
            'handle' => 'files',
            'defaultUploadLocationSource' => "volume:$volume->uid",
            'defaultUploadLocationSubpath' => 'field-upload-test',
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($this->field));

        $this->originalLayout = $volume->getFieldLayout();
        $this->originalSubpath = $volume->getSubpath(false, false);
        $layout = new FieldLayout(['type' => Asset::class]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([new CustomField($this->field)]);
        $layout->setTabs([$tab]);
        $volume->setFieldLayout($layout);
        $volume->setSubpath('volume-1000');
        self::assertTrue(Craft::$app->getVolumes()->saveVolume($volume), json_encode($volume->getErrors()));

        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, 'uploaded');
        $owner = Asset::find()->filename('shinybrad.png')->one();
        Event::on(AssetsField::class, AssetsField::EVENT_LOCATE_UPLOADED_FILES, function(LocateUploadedFilesEvent $event) use ($owner, $path): void {
            if ($event->element === $owner) {
                $event->files[] = ['filename' => 'uploaded.txt', 'mimeType' => 'text/plain', 'path' => $path, 'type' => 'file'];
            }
        });

        $owner->title = '';

        self::assertFalse(Craft::$app->getElements()->saveElement($owner));
        self::assertTrue($owner->hasErrors('title'));
        self::assertSame([], $owner->getFieldValue('files')->ids());
        self::assertFalse(Asset::find()->filename('uploaded*')->exists());
        self::assertFalse($volume->fileExists('field-upload-test/uploaded.txt'));
    }

    protected function _before(): void
    {
        parent::_before();
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Event::off(AssetsField::class, AssetsField::EVENT_LOCATE_UPLOADED_FILES);

        foreach (Asset::find()->filename('uploaded*')->all() as $asset) {
            Craft::$app->getElements()->deleteElement($asset, true);
        }

        if ($this->originalLayout) {
            $volume = Craft::$app->getVolumes()->getVolumeById(1000);
            $volume->setFieldLayout($this->originalLayout);
            $volume->setSubpath($this->originalSubpath);
            Craft::$app->getVolumes()->saveVolume($volume);
        }

        if ($this->field) {
            Craft::$app->getFields()->deleteField($this->field);
        }

        Craft::$app->getUser()->setIdentity(null);
        parent::_after();
    }
}
