<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\validators;

use Craft;
use craft\base\Element;
use craft\elements\Entry;
use craft\errors\OperationAbortedException;
use craft\helpers\ElementHelper;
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

        if ($model->hasUrls && !$this->isEmpty($model->uriFormat)) {
            parent::validateAttribute($model, $attribute);
        }

        $section = $model->getSection();
        if ($model->hasErrors('siteId') || $section->hasErrors('entryTypes')) {
            return;
        }

        $entry = null;
        if ($section->id) {
            $query = Entry::find()
                ->sectionId($section->id)
                ->siteId(array_keys($section->getSiteSettings()))
                ->withStructure(false)
                ->unique()
                ->preferSites([Craft::$app->getSites()->getPrimarySite()->id])
                ->status(null);
            $entry = (clone $query)->typeId(array_column($section->getEntryTypes(), 'id'))->one()
                ?? (clone $query)->trashed(null)->one()
                ?? $query->trashed(null)->where(['entries.deletedWithEntryType' => true])->one();
        }
        $settings = $section->getSiteSettings();
        if ($entry) {
            $entry = clone $entry;
            $sourceId = $entry->siteId;
        } else {
            $entry = new Entry();
            $entry->title = $section->name;
            $entry->postDate = new \DateTime();
            $source = $model->getSite();
            foreach (Craft::$app->getSites()->getAllSites() as $candidate) {
                if (isset($settings[$candidate->id])) {
                    $source = $candidate;
                    break;
                }
            }
            $sourceId = $source->id;
            (new SlugValidator(['language' => $source->language]))->validateAttribute($entry, 'slug');
        }
        if ($sourceId !== $model->siteId) {
            $entry->siteId = $sourceId;
            $entry->prepareForSectionValidation($section, (string)$settings[$sourceId]->uriFormat);
            try {
                $this->prepareEntry($entry, $settings[$sourceId]->hasUrls);
            } catch (OperationAbortedException|TwigError) {
                // The source site's validator reports its own URI errors.
                return;
            }
            $entry->uri = null;
        }
        try {
            if ($entry->id && $sourceId !== $model->siteId) {
                $localized = Entry::find()->id($entry->id)->siteId($model->siteId)->status(null)->trashed(null)->one();
                if ($localized) {
                    $localized = clone $localized;
                    $localized->prepareForSectionValidation($section, (string)$model->uriFormat);
                    if ($localized->getTitleTranslationKey() === $entry->getTitleTranslationKey()) {
                        $localized->title = $entry->title;
                    }
                    if ($localized->getSlugTranslationKey() === $entry->getSlugTranslationKey()) {
                        $localized->slug = $entry->slug;
                    }
                    $entry = $localized;
                }
            }
            $entry->siteId = $model->siteId;
            $entry->prepareForSectionValidation($section, (string)$model->uriFormat);
            $this->prepareEntry($entry, $model->hasUrls, propagating: $sourceId !== $model->siteId);
            if ($entry->hasErrors()) {
                $this->addError($model, $attribute, implode(', ', $entry->getFirstErrors()));
                return;
            }
            $uri = (string)$entry->uri;
            if ($entry->tempId) {
                // Reserve ten digits for the integer ID that replaces the temporary token.
                $uri = str_replace($entry->tempId, '2147483647', $uri);
            }
            if (mb_strlen($uri) > 255 || ($uri !== '' && !(new UriValidator())->validate($uri))) {
                $this->addError($model, $attribute, Craft::t('app', '{attribute} is not a valid URI'));
            }
        } catch (OperationAbortedException) {
            if ($model->uriFormat === '__home__') {
                $message = '{site} already has a homepage.';
            } elseif (ElementHelper::doesUriFormatHaveSlugTag((string)$model->uriFormat)) {
                $message = 'Could not generate a unique URI based on the URI format.';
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

    private function prepareEntry(Entry $entry, bool $hasUrls, bool $propagating = false): void
    {
        if (!$hasUrls) {
            $entry->uri = null;
        } elseif ($propagating) {
            Craft::$app->getElements()->setElementUri($entry);
        }
        if ($entry->getSection()->getEntryTypes() !== []) {
            $entry->updateTitle();
        }
        $entry->setScenario(Element::SCENARIO_ESSENTIALS);
        $entry->validate(['title', 'slug']);
        if ($hasUrls && !$propagating) {
            $slug = $entry->slug;
            Craft::$app->getElements()->setElementUri($entry);
            if ($entry->slug !== $slug && $entry->getSection()->getEntryTypes() !== []) {
                $title = $entry->title;
                $entry->updateTitle();
                $entry->validate(['title', 'slug']);
                if ($entry->sectionId && $entry->title !== $title) {
                    Craft::$app->getElements()->setElementUri($entry);
                }
            }
        }
    }
}
