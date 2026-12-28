<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\validators;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\helpers\Assets;
use craft\helpers\Assets as AssetsHelper;
use yii\base\InvalidConfigException;
use yii\base\Model;
use yii\validators\Validator;

/**
 * Class AssetLocationValidator.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class AssetLocationValidator extends Validator
{
    /**
     * @var string The folder ID attribute on the model
     */
    public string $folderIdAttribute = 'folderId';

    /**
     * @var string The filename attribute on the model
     */
    public string $filenameAttribute = 'filename';

    /**
     * @var string The suggested filename attribute on the model
     */
    public string $suggestedFilenameAttribute = 'suggestedFilename';

    /**
     * @var string The conflicting filename attribute on the model
     */
    public string $conflictingFilenameAttribute = 'conflictingFilename';

    /**
     * @var string The error code attribute on the model
     */
    public string $errorCodeAttribute = 'locationError';

    /**
     * @var string[]|string|null Allowed file extensions. Set to `'*'` to allow all extensions.
     */
    public string|array|null $allowedExtensions = null;

    /**
     * @var string|null User-defined error message used when the extension is disallowed.
     */
    public ?string $disallowedExtension = null;

    /**
     * @var string|null User-defined error message used when a file already exists with the same name.
     */
    public ?string $filenameConflict = null;

    /**
     * @var bool Whether the asset should avoid filename conflicts when saved.
     */
    public bool $avoidFilenameConflicts;

    public function init(): void
    {
        parent::init();

        $this->allowedExtensions ??= Craft::$app->getConfig()->getGeneral()->allowedFileExtensions;

        $this->disallowedExtension ??= Craft::t('app', '“{extension}” is not an allowed file extension.');

        $this->filenameConflict ??= Craft::t('app', 'A file with the name “{filename}” already exists.');
    }

    public function validateAttribute($model, $attribute): void
    {
        /** @var Asset $model */
        [$folderId, $filename] = Assets::parseFileLocation($model->$attribute);

        // Figure out which of them has changed
        $hasNewFolderId = $folderId != $model->{$this->folderIdAttribute};
        $hasNewFilename = $filename != $model->{$this->filenameAttribute};

        // If nothing has changed, just null-out the newLocation attribute
        if (!$hasNewFolderId && !$hasNewFilename) {
            $model->$attribute = null;

            return;
        }

        // Get the folder
        if (Craft::$app->getAssets()->getFolderById($folderId) === null) {
            throw new InvalidConfigException('Invalid folder ID: ' . $folderId);
        }

        // Make sure the new filename has a valid extension
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (is_array($this->allowedExtensions) && !in_array($extension, $this->allowedExtensions, true)) {
            $this->addLocationError($model, $attribute, Asset::ERROR_DISALLOWED_EXTENSION, $this->disallowedExtension, ['extension' => $extension]);
            return;
        }

        // Prepare the filename
        $filename = AssetsHelper::prepareAssetName($filename);

        // A rename that only changes the case would conflict with the asset itself, so check other assets instead.
        // Replacements keep the usual check, since they write the new file before deleting the old one.
        if (
            !$hasNewFolderId &&
            $model->id &&
            !isset($model->tempFilePath) &&
            mb_convert_case($filename, MB_CASE_FOLD) === mb_convert_case((string)$model->{$this->filenameAttribute}, MB_CASE_FOLD) &&
            // Compare in PHP, since some databases only ignore the case of ASCII letters
            !in_array(mb_convert_case($filename, MB_CASE_FOLD), array_map(
                fn (string $otherFilename): string => mb_convert_case($otherFilename, MB_CASE_FOLD),
                (new Query())
                    ->select(['assets.filename'])
                    ->from(['assets' => Table::ASSETS])
                    ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[assets.id]]')
                    ->where([
                        'assets.folderId' => $folderId,
                        'elements.dateDeleted' => null,
                    ])
                    ->andWhere(['not', ['assets.id' => $model->id]])
                    ->column(),
            ), true)
        ) {
            $suggestedFilename = $filename;
        } else {
            $suggestedFilename = Craft::$app->getAssets()->getNameReplacementInFolder($filename, $folderId);
        }

        if ($suggestedFilename !== $filename) {
            $model->{$this->conflictingFilenameAttribute} = $filename;
            $model->{$this->suggestedFilenameAttribute} = $suggestedFilename;

            if (!$this->avoidFilenameConflicts) {
                $this->addLocationError($model, $attribute, Asset::ERROR_FILENAME_CONFLICT, $this->filenameConflict, ['filename' => $filename]);

                return;
            }
        }

        // Update the newLocation attribute in case the filename changed
        $model->$attribute = "{folder:$folderId}$suggestedFilename";
    }

    /**
     * Adds a location error to the model.
     */
    public function addLocationError(Model $model, string $attribute, string $errorCode, string $message, array $params = []): void
    {
        $this->addError($model, $attribute, $message, $params);
        $model->{$this->errorCodeAttribute} = $errorCode;
    }
}
