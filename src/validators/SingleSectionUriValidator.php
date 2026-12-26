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
use craft\elements\Entry;
use craft\errors\OperationAbortedException;
use craft\helpers\ElementHelper;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use Twig\Error\Error as TwigError;
use yii\base\Exception;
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
        if ($section->id && str_contains((string)$model->uriFormat, '{')) {
            $entry = Entry::find()
                ->sectionId($section->id)
                ->siteId(array_keys($section->getSiteSettings()))
                ->unique()
                ->preferSites([$model->siteId, Craft::$app->getSites()->getPrimarySite()->id])
                ->status(null)
                ->one();
            if ($entry && $entry->siteId !== $model->siteId) {
                $entry = clone $entry;
                $entry->siteId = $model->siteId;
            }
        }
        if (!$entry) {
            $entry = new class($section) extends Entry {
                public function __construct(private readonly Section $pendingSection)
                {
                    parent::__construct();
                }

                public function getSection(): Section
                {
                    return $this->pendingSection;
                }

                public function getAvailableEntryTypes(bool $triggerEvent = true): array
                {
                    return $this->pendingSection->getEntryTypes();
                }
            };
            $entry->siteId = $model->siteId;
            $entry->sectionId = $section->id;
            $entry->title = $section->name;
            $entry->postDate = new \DateTime();
            (new SlugValidator(['language' => $model->getSite()->language]))->validateAttribute($entry, 'slug');
        }

        try {
            $uri = ElementHelper::resolveUriFormat((string)$model->uriFormat, $entry);
        } catch (TwigError|OperationAbortedException) {
            $this->addError($model, $attribute, Craft::t('app', '{attribute} is not a valid URI'));
            return;
        }

        if ($uri !== '' && !(new UriValidator())->validate($uri)) {
            $this->addError($model, $attribute, Craft::t('app', '{attribute} is not a valid URI'));
            return;
        }

        // Make sure no other elements are using this URI already
        $query = (new Query())
            ->from(['elements_sites' => Table::ELEMENTS_SITES])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[elements_sites.elementId]]')
            ->where([
                'elements_sites.siteId' => $model->siteId,
                'elements.draftId' => null,
                'elements.revisionId' => null,
                'elements.dateDeleted' => null,
            ]);

        if (Craft::$app->getDb()->getIsMysql()) {
            $query->andWhere([
                'elements_sites.uri' => $uri,
            ]);
        } else {
            $query->andWhere([
                'lower([[elements_sites.uri]])' => mb_strtolower($uri),
            ]);
        }

        if ($section->id) {
            $query
                ->innerJoin(['entries' => Table::ENTRIES], '[[entries.id]] = [[elements.id]]')
                ->andWhere(['not', ['entries.sectionId' => $section->id]]);
        }

        if ($query->exists()) {
            $site = Craft::$app->getSites()->getSiteById($model->siteId);

            if (!$site) {
                throw new Exception('Invalid site ID: ' . $model->siteId);
            }

            if ($model->uriFormat === '__home__') {
                $message = '{site} already has a homepage.';
            } else {
                $message = '{site} already has an element with the URI “{value}”.';
            }

            $this->addError($model, $attribute, Craft::t('app', $message, [
                'site' => Craft::t('site', $site->getName()),
            ]));
        }
    }
}
