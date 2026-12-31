<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementActionInterface;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\FieldInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User as UserElement;
use craft\errors\FieldNotFoundException;
use craft\errors\GqlException;
use craft\errors\InvalidFieldException;
use craft\errors\OperationAbortedException;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\Gql as GqlHelper;
use craft\i18n\Locale;
use craft\services\ElementSources;
use craft\web\View;
use DateTime;
use Throwable;
use Twig\Extension\CoreExtension;
use Twig\Markup;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class ElementHelper
{
    private const URI_MAX_LENGTH = 255;

    /**
     * How many levels of owners [[publicOwnerCondition()]] checks. Nested elements deeper than this don't match.
     */
    private const PUBLIC_OWNER_MAX_DEPTH = 5;

    private static ?UserElement $provisionalDraftUser = null;

    /**
     * Generates a new temporary slug.
     *
     * @since 3.2.2
     */
    public static function tempSlug(): string
    {
        return '__temp_' . StringHelper::randomString();
    }

    /**
     * Returns whether the given slug is temporary.
     *
     * @since 3.2.2
     */
    public static function isTempSlug(?string $slug): bool
    {
        if ($slug === null) {
            return false;
        }

        return str_starts_with($slug, '__temp_');
    }

    /**
     * Returns whether a string contains a temporary slug.
     *
     * @since 5.11.0
     */
    public static function containsTempSlug(?string $str): bool
    {
        if ($str === null) {
            return false;
        }

        return (bool)preg_match('/\b__temp_[a-z]{36}\b/', $str);
    }

    /**
     * Generates a new slug based on a given string.
     *
     * This is different from [[normalizeSlug()]] in two ways:
     *
     * - Periods and underscores will be converted to dashes, whereas [[normalizeSlug()]] will leave those in-tact.
     * - The string may be converted to ASCII.
     *
     * @param string $str The string
     * @param bool|null $ascii Whether the slug should be converted to ASCII. If null, it will depend on
     * the <config5:limitAutoSlugsToAscii> config setting value.
     * @param string|null $language The language to pull ASCII character mappings for, if needed
     * @since 3.5.0
     */
    public static function generateSlug(string $str, ?bool $ascii = null, ?string $language = null): string
    {
        // Replace periods, underscores, and hyphens with spaces so they get separated with the slugWordSeparator
        // to mimic the default JavaScript-based slug generation.
        $slug = str_replace(['.', '_', '-'], ' ', $str);

        if ($ascii ?? Craft::$app->getConfig()->getGeneral()->limitAutoSlugsToAscii) {
            $slug = StringHelper::toAscii($slug, $language);
        }

        return static::normalizeSlug($slug, $language);
    }

    /**
     * @param string|null $language The slug’s langauge
     * @since 3.5.0
     */
    public static function normalizeSlug(string $slug, ?string $language = null): string
    {
        // Special case for the homepage
        if ($slug === Element::HOMEPAGE_URI) {
            return $slug;
        }

        // Remove HTML tags
        $slug = StringHelper::stripHtml($slug);

        // Remove inner-word punctuation
        $slug = preg_replace('/[\'"‘’“”ʻ\[\]\(\)\{\}:]/u', '', $slug);

        // Make it lowercase
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        if (!$generalConfig->allowUppercaseInSlug) {
            $slug = StringHelper::toLowerCase($slug, $language);
        }

        // Get the "words". Split on anything that is not alphanumeric or allowed punctuation
        // Reference: http://www.regular-expressions.info/unicode.html
        $words = ArrayHelper::filterEmptyStringsFromArray(preg_split('/[^\p{L}\p{N}\p{M}\._\-]+/u', $slug));

        return implode($generalConfig->slugWordSeparator, $words);
    }

    /**
     * Sets the URI on an element using a given URL format, tweaking its slug if necessary to ensure it's unique.
     *
     * @throws OperationAbortedException if a unique URI could not be found
     */
    public static function setUniqueUri(ElementInterface $element): void
    {
        $uriFormat = $element->getUriFormat();

        // No URL format, no URI.
        if ($uriFormat === null) {
            $element->uri = null;
            return;
        }

        // If the URL format returns an empty string, the URL format probably wrapped everything in a condition
        $testUri = self::_renderUriFormat($uriFormat, $element);
        if ($testUri === '') {
            $element->uri = null;
            return;
        }

        // Does the URL format even have a {slug} tag?
        if (!static::doesUriFormatHaveSlugTag($uriFormat)) {
            // Make sure it's unique
            if (!self::_isUniqueUri($testUri, $element)) {
                throw new OperationAbortedException('Could not find a unique URI for this element');
            }

            $element->uri = $testUri;
            return;
        }

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $maxSlugIncrement = Craft::$app->getConfig()->getGeneral()->maxSlugIncrement;
        $originalSlug = $element->slug ?? '';
        $originalSlugLen = mb_strlen($originalSlug);

        for ($i = 1; $i <= $maxSlugIncrement; $i++) {
            $suffix = ($i !== 1) ? $generalConfig->slugWordSeparator . $i : '';
            $element->slug = $originalSlug . $suffix;
            $testUri = self::_renderUriFormat($uriFormat, $element);

            // Make sure we're not over our max length.
            $testUriLen = mb_strlen($testUri);
            if ($testUriLen > self::URI_MAX_LENGTH) {
                // See how much over we are.
                $overage = $testUriLen - self::URI_MAX_LENGTH;

                // If the slug is too small to be trimmed down, we're SOL
                if ($overage >= $originalSlugLen) {
                    $element->slug = $originalSlug;
                    throw new OperationAbortedException('Could not find a unique URI for this element');
                }

                $trimmedSlug = mb_substr($originalSlug, 0, -$overage);
                if ($generalConfig->slugWordSeparator) {
                    $trimmedSlug = rtrim($trimmedSlug, $generalConfig->slugWordSeparator);
                }
                $element->slug = $trimmedSlug . $suffix;
                $testUri = self::_renderUriFormat($uriFormat, $element);
            }

            if (self::_isUniqueUri($testUri, $element)) {
                // OMG!
                $element->uri = $testUri;
                return;
            }
        }

        $element->slug = $originalSlug;
        throw new OperationAbortedException('Could not find a unique URI for this element');
    }

    /**
     * Runs a callback with dates shown in the system time zone, rather than the logged-in user’s preferred time zone,
     * so URIs don’t depend on who saves the element.
     */
    private static function _withSystemTimeZone(callable $callback): mixed
    {
        $systemTimeZone = App::parseEnv(
            Craft::$app->getConfig()->getGeneral()->timezone
            ?? Craft::$app->getProjectConfig()->get('system.timeZone')
            ?? (ini_get('date.timezone') ?: 'UTC')
        );
        $timeZone = Craft::$app->getTimeZone();

        if ($systemTimeZone === $timeZone) {
            return $callback();
        }

        $formatter = Craft::$app->getFormatter();
        $formatterTimeZone = $formatter->timeZone;
        // Get the site Twig environment in site mode, so it gets site extensions if this creates it
        $view = Craft::$app->getView();
        $templateMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
        try {
            /** @var CoreExtension $core */
            $core = $view->getTwig()->getExtension(CoreExtension::class);
        } finally {
            $view->setTemplateMode($templateMode);
        }
        $twigTimeZone = $core->getTimezone();

        Craft::$app->setTimeZone($systemTimeZone);
        $formatter->timeZone = $systemTimeZone;
        $core->setTimezone($systemTimeZone);

        try {
            return $callback();
        } finally {
            Craft::$app->setTimeZone($timeZone);
            $formatter->timeZone = $formatterTimeZone;
            $core->setTimezone($twigTimeZone);
        }
    }

    /**
     * Renders and normalizes a given element URI Format.
     */
    private static function _renderUriFormat(string $uriFormat, ElementInterface $element): string
    {
        $variables = [];

        // If the URI format contains {id}/{canonicalId}/{sourceId} but the element doesn't have one yet, preserve the tag
        if (!$element->id) {
            $element->tempId = 'id-' . StringHelper::randomString(10);
            if (str_contains($uriFormat, '{id')) {
                $variables['id'] = $element->tempId;
            }
            if (!$element->getCanonicalId()) {
                if (str_contains($uriFormat, '{canonicalId')) {
                    $variables['canonicalId'] = $element->tempId;
                }
                if (str_contains($uriFormat, '{sourceId')) {
                    $variables['sourceId'] = $element->tempId;
                }
            }
        }

        $uri = self::_withSystemTimeZone(
            fn () => Craft::$app->getView()->renderObjectTemplate($uriFormat, $element, $variables),
        );

        // Remove any leading/trailing/double slashes
        return preg_replace('/^\/+|(?<=\/)\/+|\/+$/', '', $uri);
    }

    /**
     * Tests a given element URI for uniqueness.
     */
    private static function _isUniqueUri(string $testUri, ElementInterface $element): bool
    {
        $query = (new Query())
            ->select(['elements.id', 'elements.type'])
            ->from(['elements_sites' => Table::ELEMENTS_SITES])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[elements_sites.elementId]]')
            ->where([
                'elements_sites.siteId' => $element->siteId,
                'elements.draftId' => null,
                'elements.revisionId' => null,
                'elements.dateDeleted' => null,
            ]);

        if (Craft::$app->getDb()->getIsMysql()) {
            $query->andWhere([
                'elements_sites.uri' => $testUri,
            ]);
        } else {
            // Postgres is case-sensitive
            $query->andWhere([
                'lower([[elements_sites.uri]])' => mb_strtolower($testUri),
            ]);
        }

        if (($sourceId = $element->getCanonicalId()) !== null) {
            $query->andWhere([
                'not', [
                    'elements.id' => $sourceId,
                ],
            ]);
        }

        $info = $query->all();

        if (empty($info)) {
            return true;
        }

        // Make sure the element(s) isn't owned by a draft/revision
        foreach ($info as $row) {
            $conflictingElement = Craft::$app->getElements()->getElementById($row['id'], $row['type'], $element->siteId);
            if ($conflictingElement && !static::isDraftOrRevision($conflictingElement)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns whether a given URL format has a proper {slug} tag.
     */
    public static function doesUriFormatHaveSlugTag(string $uriFormat): bool
    {
        return (bool)preg_match('/\bslug\b/', $uriFormat);
    }

    /**
     * Returns a list of sites that a given element supports.
     *
     * Each site is represented as an array with `siteId`, `propagate`, and `enabledByDefault` keys.
     *
     * @param ElementInterface $element The element to return supported site info for
     * @param bool $withUnpropagatedSites Whether to include sites the element is currently not being propagated to
     * @return array[]
     * @throws Exception if any of the element’s supported sites are invalid
     */
    public static function supportedSitesForElement(ElementInterface $element, bool $withUnpropagatedSites = false): array
    {
        $sites = [];
        $siteUidMap = ArrayHelper::map(Craft::$app->getSites()->getAllSites(true), 'id', 'uid');

        foreach ($element->getSupportedSites() as $site) {
            if (!is_array($site)) {
                $site = [
                    'siteId' => (int)$site,
                ];
            } else {
                if (!isset($site['siteId'])) {
                    throw new Exception('Missing "siteId" key in ' . $element::class . '::getSupportedSites()');
                }
                $site['siteId'] = (int)$site['siteId'];
            }

            if (!isset($siteUidMap[$site['siteId']])) {
                continue;
            }

            $site['siteUid'] = $siteUidMap[$site['siteId']];

            $site += [
                'propagate' => true,
                'enabledByDefault' => true,
            ];

            if ($withUnpropagatedSites || $site['propagate']) {
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /**
     * Returns the site statuses for a given element.
     *
     * @param ElementInterface $element The element to return site statuses for
     * @param bool $editableOnly Whether to only return statuses for sites the user has access to
     * @return array<int,bool> The site statuses, indexed by site ID
     * @since 4.4.7
     */
    public static function siteStatusesForElement(ElementInterface $element, bool $editableOnly = false): array
    {
        $supportedSites = static::supportedSitesForElement($element, true);
        $propagatedSites = array_values(array_filter($supportedSites, fn (array $site): mixed => $site['propagate']));
        $propagatedSiteIds = array_map(fn (array $site) => $site['siteId'], $propagatedSites);

        if ($editableOnly) {
            $propagatedSiteIds = array_intersect($propagatedSiteIds, Craft::$app->getSites()->getEditableSiteIds());
        }

        if (!$element->enabled || !$element->id) {
            // If the element isn't saved yet, assume other sites will share its current status
            $defaultStatus = !$element->id && $element->enabled && $element->getEnabledForSite();
            return array_combine($propagatedSiteIds, array_map(fn (): bool => $defaultStatus, $propagatedSiteIds));
        }

        $siteStatusesQuery = $element::find()
            ->drafts($element->getIsDraft())
            ->provisionalDrafts($element->isProvisionalDraft)
            ->revisions($element->getIsRevision())
            ->id($element->id)
            ->siteId($propagatedSiteIds)
            ->status(null)
            ->trashed(null)
            ->asArray()
            ->select(['elements_sites.siteId', 'elements_sites.enabled']);

        return array_map(fn ($enabled): bool => (bool)$enabled, $siteStatusesQuery->pairs());
    }

    /**
     * Returns whether changes should be tracked for the given element.
     *
     * @since 3.7.4
     */
    public static function shouldTrackChanges(ElementInterface $element): bool
    {
        return (
            $element->id &&
            $element->siteSettingsId &&
            $element->duplicateOf === null &&
            $element::trackChanges() &&
            !$element->mergingCanonicalChanges &&
            !$element->resaving
        );
    }

    /**
     * Returns whether the given element is editable by the current user, taking user permissions into account.
     */
    public static function isElementEditable(ElementInterface $element): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        if ($user && Craft::$app->getElements()->canView($element, $user)) {
            if (!Craft::$app->getIsMultiSite()) {
                return true;
            }

            foreach (static::supportedSitesForElement($element) as $siteInfo) {
                if ($user->can(sprintf('editSite:%s', $siteInfo['siteUid']))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns the editable site IDs for a given element, taking user permissions into account.
     */
    public static function editableSiteIdsForElement(ElementInterface $element): array
    {
        $siteIds = [];
        $user = Craft::$app->getUser()->getIdentity();

        if ($user && Craft::$app->getElements()->canView($element, $user)) {
            if (Craft::$app->getIsMultiSite()) {
                foreach (static::supportedSitesForElement($element) as $siteInfo) {
                    if ($user->can(sprintf('editSite:%s', $siteInfo['siteUid']))) {
                        $siteIds[] = $siteInfo['siteId'];
                    }
                }
            } else {
                $siteIds[] = Craft::$app->getSites()->getPrimarySite()->id;
            }
        }

        return $siteIds;
    }

    /**
     * Returns the root owner of a given element.
     *
     * @since 3.2.0
     * @deprecated in 5.4.0. Use [[ElementInterface::getRootOwner()]] instead.
     */
    public static function rootElement(ElementInterface $element): ElementInterface
    {
        return $element->getRootOwner();
    }

    /**
     * Returns the root element of a given element, unless the element or any of its owners are not canonical.
     *
     * @since 5.0.0
     */
    public static function rootElementIfCanonical(ElementInterface $element): ?ElementInterface
    {
        if (!$element->getIsCanonical()) {
            return null;
        }

        if ($element instanceof NestedElementInterface) {
            $owner = $element->getOwner();
            if ($owner) {
                return static::rootElementIfCanonical($owner);
            }
        }

        return $element;
    }

    /**
     * Returns whether the given element (or its root element if a block element) is a draft.
     *
     * @since 3.7.0
     */
    public static function isDraft(ElementInterface $element): bool
    {
        if ($element->getIsDraft()) {
            return true;
        }

        // Defer to the owner element, if there is one
        if ($element instanceof NestedElementInterface) {
            $owner = $element->getOwner();
            if ($owner) {
                return static::isDraft($owner);
            }
        }

        return false;
    }

    /**
     * Returns whether the given element (or its root element if a block element) is a revision.
     *
     * @since 3.7.0
     */
    public static function isRevision(ElementInterface $element): bool
    {
        if ($element->getIsRevision()) {
            return true;
        }

        // Defer to the owner element, if there is one
        if ($element instanceof NestedElementInterface) {
            $owner = $element->getOwner();
            if ($owner) {
                return static::isRevision($owner);
            }
        }

        return false;
    }

    /**
     * Returns whether the given element (or its root element if a block element) is a draft or revision.
     *
     * @since 3.2.0
     */
    public static function isDraftOrRevision(ElementInterface $element): bool
    {
        if ($element->getIsDraft() || $element->getIsRevision()) {
            return true;
        }

        // Defer to the owner element, if there is one
        if ($element instanceof NestedElementInterface) {
            $owner = $element->getOwner();
            if ($owner) {
                return static::isDraftOrRevision($owner);
            }
        }

        return false;
    }

    /**
     * Returns whether the given element (or its root element if a block element) is a canonical element.
     *
     * @since 3.7.17
     */
    public static function isCanonical(ElementInterface $element): bool
    {
        return $element->getRootOwner()->getIsCanonical();
    }

    /**
     * Returns whether the given nested element primarily belongs to the given owner element’s canonical element.
     *
     * @since 5.10.0
     */
    public static function belongsToCanonicalOwner(NestedElementInterface $element, ElementInterface $owner): bool
    {
        $ownerId = $element->getPrimaryOwnerId();
        if ($ownerId === $owner->getCanonicalId()) {
            return true;
        }

        if ($owner->getIsCanonical()) {
            return false;
        }

        // try again with the owner's canonical element, in case it is also a derivative
        return static::belongsToCanonicalOwner($element, $owner->getCanonical(true));
    }

    /**
     * Returns whether the given element (or its root element if a block element) is a derivative of another element.
     *
     * @since 3.7.17
     */
    public static function isDerivative(ElementInterface $element): bool
    {
        return $element->getRootOwner()->getIsDerivative();
    }

    /**
     * Returns whether the given derivative element is outdated compared to its canonical element.
     *
     * @since 3.7.12
     */
    public static function isOutdated(ElementInterface $element): bool
    {
        if ($element->getIsCanonical()) {
            return false;
        }

        $canonical = $element->getCanonical();

        if ($element->dateCreated > $canonical->dateUpdated) {
            return false;
        }

        if (!$element->dateLastMerged) {
            return true;
        }

        return $element->dateLastMerged < $canonical->dateUpdated;
    }

    /**
     * Returns the canonical version of an element.
     *
     * @param ElementInterface $element The source/draft/revision element
     * @param bool $anySite Whether the source element can be retrieved in any site
     * @since 3.3.0
     * @deprecated in 3.7.0. Use [[ElementInterface::getCanonical()]] instead.
     */
    public static function sourceElement(ElementInterface $element, bool $anySite = false): ElementInterface
    {
        return $element->getCanonical($anySite);
    }

    /**
     * Given an array of elements, will go through and set the appropriate "next"
     * and "prev" elements on them.
     *
     * @param iterable|ElementInterface[] $elements The array of elements.
     */
    public static function setNextPrevOnElements(iterable $elements): void
    {
        /** @var ElementInterface|null $lastElement */
        $lastElement = null;

        foreach ($elements as $element) {
            if ($lastElement) {
                $lastElement->setNext($element);
                $element->setPrev($lastElement);
            } else {
                $element->setPrev(false);
            }

            $lastElement = $element;
        }

        $lastElement?->setNext(false);
    }

    /**
     * Returns the root level source key for a given source key/path
     *
     * @since 3.7.25.1
     */
    public static function rootSourceKey(string $sourceKey): string
    {
        $pos = strpos($sourceKey, '/');
        return $pos !== false ? substr($sourceKey, 0, $pos) : $sourceKey;
    }

    /**
     * Returns an element type's source definition based on a given source key/path and context.
     *
     * @param class-string<ElementInterface> $elementType The element type class
     * @param string $sourceKey The source key/path
     * @param string $context The context
     * @param bool $withDisabled Whether disabled sources should be included
     * @param string|null $page The page to fetch sources for
     * @return array|null The source definition, or null if it cannot be found
     */
    public static function findSource(
        string $elementType,
        string $sourceKey,
        string $context = ElementSources::CONTEXT_INDEX,
        bool $withDisabled = false,
        ?string $page = null,
    ): ?array {
        $path = explode('/', $sourceKey);
        $sources = Craft::$app->getElementSources()->getSources($elementType, $context, $withDisabled, $page);
        $rootSource = null;

        while ($path) {
            $key = array_shift($path);
            $source = null;

            foreach ($sources as $testSource) {
                if (isset($testSource['key']) && $testSource['key'] === $key) {
                    $source = $testSource;
                    break;
                }
            }

            if ($source === null) {
                break;
            }

            // Is that the end of the path?
            if ($path === []) {
                // Is this a nested source?
                if (isset($rootSource)) {
                    $source['type'] = $rootSource['type'];
                    $source['keyPath'] = $sourceKey;
                }

                return $source;
            }

            // Prepare for searching nested sources
            $rootSource ??= $source;
            $sources = $source['nested'] ?? [];
        }

        if (!str_starts_with($sourceKey, 'custom:')) {
            // Let the element get involved
            $source = $elementType::findSource($sourceKey, $context);
            if ($source) {
                $source['type'] = ElementSources::TYPE_NATIVE;
                return $source;
            }
        }

        return null;
    }

    /**
     * Returns the description of a field’s translation support.
     *
     * @since 3.5.0
     */
    public static function translationDescription(string $translationMethod): ?string
    {
        return match ($translationMethod) {
            Field::TRANSLATION_METHOD_SITE => Craft::t('app', 'This field is translated for each site.'),
            Field::TRANSLATION_METHOD_SITE_GROUP => Craft::t('app', 'This field is translated for each site group.'),
            Field::TRANSLATION_METHOD_LANGUAGE => Craft::t('app', 'This field is translated for each language.'),
            default => null,
        };
    }

    /**
     * Returns the translation key for an element title or custom field, based on the given translation method
     * and translation key format.
     *
     * @since 3.5.0
     */
    public static function translationKey(ElementInterface $element, string $translationMethod, ?string $translationKeyFormat = null): string
    {
        switch ($translationMethod) {
            case Field::TRANSLATION_METHOD_NONE:
                return '1';
            case Field::TRANSLATION_METHOD_SITE:
                return (string)$element->siteId;
            case Field::TRANSLATION_METHOD_SITE_GROUP:
                return (string)$element->getSite()->groupId;
            case Field::TRANSLATION_METHOD_LANGUAGE:
                return $element->getSite()->language;
            default:
                // Translate for each site if a translation key format wasn’t specified
                if ($translationKeyFormat === null) {
                    return (string)$element->siteId;
                }
                return Craft::$app->getView()->renderObjectTemplate($translationKeyFormat, $element);
        }
    }

    /**
     * Returns whether the attribute on the given element is empty.
     *
     * @since 4.2.6
     */
    public static function isAttributeEmpty(ElementInterface $element, string $attribute): bool
    {
        // See if we're setting a custom field
        $fieldLayout = $element->getFieldLayout();
        if ($fieldLayout) {
            foreach ($fieldLayout->getTabs() as $tab) {
                foreach ($tab->getElements() as $layoutElement) {
                    if ($layoutElement instanceof CustomField && $layoutElement->attribute() === $attribute) {
                        try {
                            $field = $layoutElement->getField();
                        } catch (FieldNotFoundException) {
                            continue;
                        }
                        return $field->isValueEmpty($element->getFieldValue($attribute), $element);
                    }
                }
            }
        }

        return empty($element->$attribute);
    }

    /**
     * Returns the HTML for a given attribute value, to be shown in table and card views.
     *
     * @param mixed $value The field value
     * @since 5.0.0
     */
    public static function attributeHtml(mixed $value): string
    {
        if ($value instanceof DateTime) {
            $formatter = Craft::$app->getFormatter();
            return Html::tag('span', $formatter->asTimestamp($value, Locale::LENGTH_SHORT), [
                'title' => $formatter->asDatetime($value, Locale::LENGTH_SHORT, true),
            ]);
        }

        if (is_bool($value)) {
            if (!$value) {
                return '';
            }

            return Html::tag('span', '', [
                'class' => 'checkbox-icon',
                'role' => 'img',
                'title' => Craft::t('app', 'Enabled'),
                'aria' => [
                    'label' => Craft::t('app', 'Enabled'),
                ],
            ]);
        }

        if ($value instanceof Markup) {
            return (string)$value;
        }

        try {
            $value = (string)$value;
        } catch (Throwable) {
            return '';
        }

        return Html::encode(StringHelper::stripHtml($value));
    }

    /**
     * Returns the HTML for a link attribute based on provided URL.
     *
     * @since 5.5.0
     */
    public static function linkAttributeHtml(?string $url): string
    {
        return Html::beginTag('a',  [
            'href' => $url,
            'rel' => 'noopener',
            'target' => '_blank',
            'title' => Craft::t('app', 'Visit webpage'),
            'aria-label' => Craft::t('app', 'View'),
        ]) .
        Html::tag('span', Cp::iconSvg('world'), [
            'class' => ['cp-icon', 'small', 'inline-flex'],
        ]) .
        Html::endTag('a');
    }

    /**
     * Returns the HTML for URI attribute based on a value (text) and a URL it's supposed to link to.
     *
     * @since 5.5.0
     */
    public static function uriAttributeHtml(?string $value, ?string $url): string
    {
        return Html::a(Html::tag('span', $value, ['dir' => 'ltr']), $url, [
            'href' => $url,
            'rel' => 'noopener',
            'target' => '_blank',
            'class' => 'go',
            'title' => Craft::t('app', 'Visit webpage'),
        ]);
    }

    /**
     * Returns the searchable attributes for a given element, ensuring that `slug` and `title` are included.
     *
     * @return string[]
     * @since 4.6.0
     */
    public static function searchableAttributes(ElementInterface $element): array
    {
        $searchableAttributes = array_flip($element::searchableAttributes());
        $searchableAttributes['slug'] = true;
        if ($element::hasTitles()) {
            $searchableAttributes['title'] = true;
        }
        return array_keys($searchableAttributes);
    }

    /**
     * Returns a generic editor URL for the given element.
     *
     * @param bool $withParams Whether to include the necessary query string params
     * @since 5.0.0
     */
    public static function elementEditorUrl(ElementInterface $element, bool $withParams = true): string
    {
        $url = sprintf('edit/%s', $element->getCanonicalId());

        if ($element->slug && !static::isTempSlug($element->slug)) {
            $url .= "-$element->slug";
        }

        if ($withParams) {
            return static::addElementEditorUrlParams($url, $element);
        }

        return UrlHelper::cpUrl($url);
    }

    /**
     * Ensures the given element edit URL includes the necessary query string params.
     *
     * @since 5.0.0
     */
    public static function addElementEditorUrlParams(string $url, ElementInterface $element): string
    {
        $params = [];

        if (Craft::$app->getIsMultiSite()) {
            $params['site'] = $element->getSite()->handle;
        }

        if ($element->getIsDraft() && !$element->isProvisionalDraft) {
            $params['draftId'] = $element->draftId;
        } elseif ($element->getIsRevision()) {
            $params['revisionId'] = $element->revisionId;
        }

        return UrlHelper::cpUrl($url, $params);
    }

    /**
     * Returns the URL that users should be redirected to after editing the given element.
     *
     * @since 5.2.0
     */
    public static function postEditUrl(ElementInterface $element): string
    {
        if ($element instanceof NestedElementInterface) {
            // redirect to the owner's edit page, if possible
            $ownerEditUrl = $element->getOwner()?->getCpEditUrl();
            if ($ownerEditUrl) {
                return $ownerEditUrl;
            }
        }

        return $element->getPostEditUrl() ?? Craft::$app->getConfig()->getGeneral()->getPostCpLoginRedirect();
    }

    /**
     * Returns a generic URL for viewing an element’s revisions.
     *
     * @since 5.9.7
     */
    public static function elementRevisionsUrl(ElementInterface $element): string
    {
        $url = sprintf('revisions/%s', $element->getCanonicalId());

        if ($element->slug && !static::isTempSlug($element->slug)) {
            $url .= "-$element->slug";
        }

        return UrlHelper::cpUrl($url);
    }

    /**
     * Returns an element action’s JavaScript configuration.
     *
     * @since 5.0.0
     */
    public static function actionConfig(ElementActionInterface $action): array
    {
        return [
            'type' => $action::class,
            'destructive' => $action->isDestructive(),
            'download' => $action->isDownload(),
            'name' => $action->getTriggerLabel(),
            'trigger' => $action->getTriggerHtml(),
            'triggerId' => $action->getTriggerId(),
            'confirm' => $action->getConfirmationMessage(),
            'settings' => $action->getSettings() ?: null,
        ];
    }

    /**
     * Renders the given elements using their partial templates.
     *
     * If no partial template exists for an element, its string representation will be output instead.
     *
     * @param ElementInterface[] $elements
     * @throws InvalidConfigException
     * @throws NotSupportedException
     * @since 5.0.0
     * @deprecated in 5.12.0. [[\craft\helpers\Template::render()]] should be used instead.
     */
    public static function renderElements(array $elements, array $variables = []): Markup
    {
        return Template::render($elements, $variables);
    }

    /**
     * Swaps out any canonical elements with provisional drafts, when they exist.
     *
     * @template T of ElementInterface
     * @param T[] $elements
     * @since 5.2.0
     */
    public static function swapInProvisionalDrafts(array &$elements): void
    {
        /** @var T[] $drafts */
        $drafts = self::provisionalDrafts($elements);

        if (empty($drafts)) {
            return;
        }

        // array_filter() preserves keys, so it's safe to loop through it rather than $elements here
        foreach ($elements as $i => $element) {
            if (isset($drafts[$element->id])) {
                $draft = $drafts[$element->id];
                $draft->setCanonical($element);

                // retain canonical element structure data => ['root', 'lft', 'rgt', 'level']
                if ($element->structureId !== null) {
                    $draft->structureId = $element->structureId;
                    $draft->root = $element->root;
                    $draft->lft = $element->lft;
                    $draft->rgt = $element->rgt;
                    $draft->level = $element->level;
                }

                // retain the canonical element's ownerId
                if ($element instanceof NestedElementInterface && $draft instanceof NestedElementInterface) {
                    $draft->setOwnerId($element->getOwnerId());
                }

                $elements[$i] = $draft;
            }
        }
    }

    /**
     * Swaps out any canonical elements with provisional drafts, when they exist.
     *
     * @template T of ElementInterface
     * @param T[] $elements
     * @since 5.9.0
     */
    public static function loadProvisionalChanges(array $elements): void
    {
        $drafts = self::provisionalDrafts($elements);

        if ($drafts === []) {
            return;
        }

        // array_filter() preserves keys, so it's safe to loop through it rather than $elements here
        foreach ($elements as $element) {
            if (isset($drafts[$element->id])) {
                $draft = $drafts[$element->id];
                $element->hasProvisionalChanges = true;

                foreach ($draft->getModifiedAttributes() as $name) {
                    if ($element->canSetProperty($name)) {
                        $element->$name = $draft->$name;
                    }
                }

                foreach ($draft->getModifiedFields() as $handle) {
                    $element->setFieldValue($handle, $draft->getFieldValue($handle));
                }
            }
        }
    }

    /**
     * @param ElementInterface[] $elements
     * @return ElementInterface[]
     */
    private static function provisionalDrafts(array $elements): array
    {
        $user = self::$provisionalDraftUser ?? Craft::$app->getUser()->getIdentity();
        if (!$user) {
            return [];
        }

        // filter out drafts and revisions
        // (don't just exclude derivative elements though! see https://github.com/craftcms/cms/issues/16626)
        $canonicalElements = array_filter(
            $elements,
            fn (ElementInterface $element): bool => !$element->getIsDraft() && !$element->getIsRevision(),
        );

        if ($canonicalElements === []) {
            return [];
        }

        $first = reset($canonicalElements);

        return $first::find()
            ->draftOf($canonicalElements)
            ->draftCreator($user)
            ->provisionalDrafts()
            ->siteId($first->siteId)
            ->status(null)
            ->indexBy('canonicalId')
            ->all();
    }

    /**
     * Returns whether the given element is a multi-site element.
     *
     * Saved elements must also exist in at least one other supported site.
     *
     * @throws Exception
     * @since 5.8.0
     */
    public static function isMultiSite(ElementInterface $element): bool
    {
        // Site info
        $supportedSites = self::supportedSitesForElement($element, true);
        if (count($supportedSites) <= 1) {
            return false;
        }

        $propSites = array_filter($supportedSites, fn (array $site): mixed => $site['propagate']);
        if (count($propSites) <= 1) {
            return false;
        }

        if (!$element->id) {
            return true;
        }

        $otherSiteIds = array_values(array_filter(
            array_map(fn (array $site) => $site['siteId'], $propSites),
            fn (int $siteId): bool => $siteId !== $element->siteId,
        ));

        return (new Query())
            ->from(Table::ELEMENTS_SITES)
            ->where([
                'elementId' => $element->id,
                'siteId' => $otherSiteIds,
            ])
            ->exists();
    }

    /**
     * Sets user to be used for swapping in provisional drafts.
     *
     * @since 5.8.0
     */
    public static function setProvisionalDraftUser(?UserElement $user): void
    {
        self::$provisionalDraftUser = $user;
    }

    /**
     * Returns the user set by [[setProvisionalDraftUser()]], if any.
     *
     * @since 5.13.0
     */
    public static function getProvisionalDraftUser(): ?UserElement
    {
        return self::$provisionalDraftUser;
    }

    /**
     * Removes values from a posted element query criteria, which would typically not be user-editable.
     *
     * @since 5.9.9
     * @param array<string, mixed> $criteria
     */
    public static function cleanseQueryCriteria(array $criteria): array
    {
        unset(
            $criteria['from'],
            $criteria['groupBy'],
            $criteria['having'],
            $criteria['indexBy'],
            $criteria['join'],
            $criteria['orderBy'],
            $criteria['params'],
            $criteria['select'],
            $criteria['selectOption'],
            $criteria['union'],
            $criteria['where'],
            $criteria['with'],
            $criteria['withQueries'],
        );

        if (isset($criteria['search']) && !is_string($criteria['search'])) {
            unset($criteria['search']);
        }

        return $criteria;
    }

    /**
     * Sets custom field values on an element from request data, mirroring
     * [[ElementInterface::setFieldValuesFromRequest()]]: only fields that are visible and editable for the element
     * are set.
     *
     * Values for fields that aren’t in the element’s field layout are ignored.
     *
     * @param array $values The field values, indexed by field handle
     * @return string[] The handles of fields in the layout that weren’t set, because they aren’t editable
     * @internal
     */
    public static function setEditableFieldValuesFromRequest(ElementInterface $element, array $values): array
    {
        $fieldLayout = $element->getFieldLayout();
        if (!$fieldLayout) {
            return [];
        }

        $layoutHandles = array_map(fn (FieldInterface $field): ?string => $field->handle, $fieldLayout->getCustomFields());
        $values = array_intersect_key($values, array_flip($layoutHandles));

        // Run through this multiple times, in case any fields become visible or editable as a result of other field
        // value changes
        do {
            $processedAnyFields = false;

            foreach ($fieldLayout->getEditableCustomFields($element) as $field) {
                if (array_key_exists($field->handle, $values)) {
                    $element->setFieldValueFromRequest($field->handle, $values[$field->handle]);
                    unset($values[$field->handle]);
                    $processedAnyFields = true;
                }
            }
        } while ($processedAnyFields && $values !== []);

        return array_map(strval(...), array_keys($values));
    }

    /**
     * Sets custom field values on a nested element from request data submitted with its owner.
     *
     * Fields that aren’t visible and editable for the nested element are ignored, like they are for top-level
     * elements. For GraphQL requests authenticated as a user, an error is thrown for them instead. GraphQL requests
     * made with a schema token can set any field.
     *
     * @param array $values The field values, indexed by field handle
     * @internal
     */
    public static function setNestedFieldValuesFromRequest(ElementInterface $element, array $values): void
    {
        try {
            $gqlSchema = Craft::$app->getGql()->getActiveSchema();
        } catch (GqlException) {
            $gqlSchema = null;
        }

        if ($gqlSchema?->user) {
            GqlHelper::populateFieldValues($element, $values);
            return;
        }

        if ($gqlSchema) {
            foreach ($values as $fieldHandle => $fieldValue) {
                try {
                    $element->setFieldValueFromRequest($fieldHandle, $fieldValue);
                } catch (InvalidFieldException) {
                }
            }
            return;
        }

        self::setEditableFieldValuesFromRequest($element, $values);
    }

    /**
     * Returns an element query condition that the nested element in `$elementIdColumn` has at least one owner that
     * is public: not trashed, not a draft or revision unless allowed, and unless inactive owners are allowed,
     * enabled, not archived, enabled in the queried site and (for entries) live. An owner that's nested itself
     * needs a public owner too. If `$sectionIds` is set, the outermost owner must be an entry in one of those sections,
     * and if `$ownerIds` is set, it must be one of the elements that query selects.
     *
     * Only the nested element's primary owner counts as an owner, along with drafts and revisions of it (or of its
     * canonical element), which share its nested elements. Other owners don't, so adding a nested element to another
     * owner doesn't make it public. Nested elements whose primary owner isn't known (ones that aren't entries,
     * content blocks or addresses) may have any owner.
     *
     * Only the nested element's primary owner counts as an owner, along with drafts and revisions of it (or of its
     * canonical element), which share its nested elements. Other owners don't, so adding a nested element to another
     * owner doesn't make it public. Nested elements whose primary owner isn't known (ones that aren't entries,
     * content blocks or addresses) may have any owner.
     *
     * The condition refers to the element query's `elements_sites.siteId` column, so add it with `andWhere()`.
     *
     * @param string $elementIdColumn The column with the nested element's ID
     * @param bool $allowDrafts Whether owners may be drafts
     * @param bool $allowRevisions Whether owners may be revisions
     * @param bool $allowInactive Whether owners may be disabled, archived, pending or expired
     * @param int[]|null $sectionIds The sections the outermost owner must be an entry in, if any
     * @param Query|null $ownerIds A query selecting the IDs the outermost owner must be among, if any
     * @return array{string, Query}
     * @internal
     */
    public static function publicOwnerCondition(
        string $elementIdColumn,
        bool $allowDrafts,
        bool $allowRevisions,
        bool $allowInactive,
        int $depth = 1,
        ?array $sectionIds = null,
        ?Query $ownerIds = null,
    ): array {
        $ownership = "public_owners_$depth";
        $owners = "public_owner_elements_$depth";
        $ownerSites = "public_owner_sites_$depth";
        $ownerEntries = "public_owner_entries_$depth";
        $ownerOwnership = "public_owner_owners_$depth";
        $primaryEntries = "public_primary_entries_$depth";
        $primaryContentBlocks = "public_primary_contentblocks_$depth";
        $primaryAddresses = "public_primary_addresses_$depth";
        $primaryOwners = "public_primary_owners_$depth";

        $query = (new Query())
            ->from([$ownership => Table::ELEMENTS_OWNERS])
            ->innerJoin([$owners => Table::ELEMENTS], "[[$owners.id]] = [[$ownership.ownerId]]")
            // The nested element's primary owner, if it's an entry, content block or address
            ->leftJoin([$primaryEntries => Table::ENTRIES], "[[$primaryEntries.id]] = [[$ownership.elementId]]")
            ->leftJoin([$primaryContentBlocks => Table::CONTENTBLOCKS], "[[$primaryContentBlocks.id]] = [[$ownership.elementId]]")
            ->leftJoin([$primaryAddresses => Table::ADDRESSES], "[[$primaryAddresses.id]] = [[$ownership.elementId]]")
            ->leftJoin([$primaryOwners => Table::ELEMENTS], "[[$primaryOwners.id]] = COALESCE([[$primaryEntries.primaryOwnerId]], [[$primaryContentBlocks.primaryOwnerId]], [[$primaryAddresses.primaryOwnerId]])")
            ->where("[[$ownership.elementId]] = [[$elementIdColumn]]")
            // Only the primary owner counts, or a draft or revision of it, which share its nested elements
            ->andWhere(['or',
                ["$primaryOwners.id" => null],
                "COALESCE([[$owners.canonicalId]], [[$owners.id]]) = COALESCE([[$primaryOwners.canonicalId]], [[$primaryOwners.id]])",
            ])
            ->andWhere(["$owners.dateDeleted" => null]);

        if (!$allowDrafts) {
            $query->andWhere(["$owners.draftId" => null]);
        }

        if (!$allowRevisions) {
            $query->andWhere(["$owners.revisionId" => null]);
        }

        if (!$allowInactive) {
            // Round "now" up to the end of the minute, as EntryQuery::statusCondition() does
            $now = new DateTime();
            $now->setTime((int)$now->format('H'), (int)$now->format('i'), 59);
            $now = Db::prepareDateForDb($now);
            $query
                ->innerJoin([$ownerSites => Table::ELEMENTS_SITES], "[[$ownerSites.elementId]] = [[$owners.id]] AND [[$ownerSites.siteId]] = [[elements_sites.siteId]]")
                ->leftJoin([$ownerEntries => Table::ENTRIES], "[[$ownerEntries.id]] = [[$owners.id]]")
                ->andWhere([
                    "$owners.enabled" => true,
                    "$owners.archived" => false,
                    "$ownerSites.enabled" => true,
                ])
                ->andWhere(['or',
                    ["$ownerEntries.id" => null],
                    // Match EntryQuery::statusCondition(), which uses the stored status when statuses are static
                    Craft::$app->getConfig()->getGeneral()->staticStatuses
                        ? ["$ownerEntries.status" => Entry::STATUS_LIVE]
                        : ['and',
                            ['<=', "$ownerEntries.postDate", $now],
                            ['or', ["$ownerEntries.expiryDate" => null], ['>', "$ownerEntries.expiryDate", $now]],
                        ],
                ]);
        }

        $ownerIsNested = (new Query())
            ->from([$ownerOwnership => Table::ELEMENTS_OWNERS])
            ->where("[[$ownerOwnership.elementId]] = [[$owners.id]]");

        $outermostOwner = ['not exists', $ownerIsNested];
        if ($sectionIds !== null) {
            $outermostOwner = ['and', $outermostOwner, ['exists', (new Query())
                ->from(["public_owner_section_entries_$depth" => Table::ENTRIES])
                ->where("[[public_owner_section_entries_$depth.id]] = [[$owners.id]]")
                ->andWhere(["public_owner_section_entries_$depth.sectionId" => $sectionIds]),
            ]];
        }

        if ($ownerIds !== null) {
            $outermostOwner = ['and', $outermostOwner, ['in', "$owners.id", $ownerIds]];
        }

        $query->andWhere($depth < self::PUBLIC_OWNER_MAX_DEPTH
            ? ['or', $outermostOwner, self::publicOwnerCondition("$owners.id", $allowDrafts, $allowRevisions, $allowInactive, $depth + 1, $sectionIds, $ownerIds)]
            : $outermostOwner);

        return ['exists', $query];
    }
}
