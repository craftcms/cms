<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\validators;

use Craft;
use craft\elements\Entry;
use craft\errors\OperationAbortedException;
use craft\models\Section_SiteSettings;
use Twig\Error\Error as TwigError;
use yii\base\InvalidConfigException;

/**
 * Will validate that the given attribute is a valid URI for a single section.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class SingleSectionUriValidator extends UriFormatValidator
{
    public function validateAttribute($model, $attribute): void
    {
        if (!$model instanceof Section_SiteSettings || $attribute !== 'uriFormat') {
            throw new InvalidConfigException('Invalid use of SingleSectionUriValidator');
        }

        parent::validateAttribute($model, $attribute);

        $section = $model->getSection();
        if ($model->hasErrors('siteId') || $section->hasErrors('entryTypes')) {
            return;
        }

        $entry = null;
        if ($section->id) {
            $query = Entry::find()
                ->sectionId($section->id)
                ->siteId(array_keys($section->getSiteSettings()))
                ->unique()
                ->preferSites([$model->siteId, Craft::$app->getSites()->getPrimarySite()->id])
                ->status(null);
            $entry = (clone $query)->typeId(array_column($section->getEntryTypes(), 'id'))->one()
                ?? (clone $query)->trashed(null)->one()
                ?? $query->trashed(null)->where(['entries.deletedWithEntryType' => true])->one();
        }
        if ($entry) {
            $entry = clone $entry;
        } else {
            $entry = new Entry();
            $entry->title = $section->name;
            $entry->postDate = new \DateTime();
            $settings = $section->getSiteSettings();
            $source = $model->getSite();
            foreach (Craft::$app->getSites()->getAllSites() as $candidate) {
                if (isset($settings[$candidate->id])) {
                    $source = $candidate;
                    break;
                }
            }
            (new SlugValidator(['language' => $source->language]))->validateAttribute($entry, 'slug');
            if ($source->id !== $model->siteId && $settings[$source->id]->hasUrls) {
                $entry->siteId = $source->id;
                $entry->prepareForSectionValidation($section, (string)$settings[$source->id]->uriFormat);
                try {
                    Craft::$app->getElements()->setElementUri($entry);
                } catch (OperationAbortedException|TwigError) {
                    // The source site's validator reports its own URI errors.
                    return;
                }
                $entry->uri = null;
            }
        }
        $entry->siteId = $model->siteId;
        $entry->prepareForSectionValidation($section, (string)$model->uriFormat);

        try {
            Craft::$app->getElements()->setElementUri($entry);
            $uri = (string)$entry->uri;
            if ($uri !== '' && !(new UriValidator())->validate($uri)) {
                $this->addError($model, $attribute, Craft::t('app', '{attribute} is not a valid URI'));
            }
        } catch (OperationAbortedException) {
            if ($model->uriFormat === '__home__') {
                $message = '{site} already has a homepage.';
            } else {
                $message = '{site} already has an element with the URI “{value}”.';
            }

            $this->addError($model, $attribute, Craft::t('app', $message, [
                'site' => Craft::t('site', $model->getSite()->getName()),
            ]));
        } catch (TwigError) {
            $this->addError($model, $attribute, Craft::t('app', '{attribute} is not a valid URI'));
        }
    }
}
