<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Eloquent\EloquentElement;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Singleton]
class ElementRefs
{
    /**
     * @var array<string,true> Keys of the element attributes whose values are being parsed for reference tags
     *
     * @see getRefTokenReplacement()
     */
    private array $parsingRefAttributes = [];

    public function __construct(
        private readonly Elements $elements,
        private readonly Sites $sites,
    ) {}

    public function parseRefs(string $str, ?int $defaultSiteId = null): string
    {
        if (! str_contains($str, '{')) {
            return $str;
        }

        $allRefTagTokens = [];
        $str = preg_replace_callback(
            Elements::REF_TAG_PATTERN,
            function (array $matches) use ($defaultSiteId, &$allRefTagTokens): string {
                $fullMatch = $matches[0];
                $elementType = $matches['elementType'];
                $ref = $matches['ref'];
                $siteId = $matches['site'] ?? null;
                $attribute = $matches['attr'] ?? null;
                $fallback = $matches['fallback'] ?? $fullMatch;

                $elementType = $this->elements->getElementTypeByRefHandle($elementType);

                if ($elementType === null) {
                    return $fallback;
                }

                $siteId = $this->siteIdForReference($siteId, $defaultSiteId);

                if ($siteId === false) {
                    return $fallback;
                }

                $refType = ctype_digit((string) $ref) ? 'id' : 'ref';
                $token = '{'.Str::random(9).'}';
                $allRefTagTokens[$siteId ?? '*'][$elementType][$refType][$ref][] = [$token, $attribute, $fallback, $fullMatch];

                return $token;
            },
            $str,
            -1,
            $count,
        );

        if ($count === 0) {
            return $str;
        }

        $search = [];
        $replace = [];

        // When parsing on behalf of an authenticated GraphQL user, only resolve elements they can view
        $user = GqlHelper::getSchemaUser();

        foreach ($allRefTagTokens as $siteId => $siteTokens) {
            foreach ($siteTokens as $elementType => $tokensByType) {
                foreach ($tokensByType as $refType => $tokensByName) {
                    $refNames = array_keys($tokensByName);
                    $elementQuery = $this->elements->createElementQuery($elementType)
                        ->siteId($siteId === '*' ? null : $siteId)
                        ->status(null);

                    if ($refType === 'id') {
                        $elementQuery->id($refNames);
                    } elseif (method_exists($elementQuery, 'ref')) {
                        $elementQuery->ref($refNames);
                    }

                    $elements = [];
                    foreach ($elementQuery->all() as $element) {
                        if ($user && ! $this->canView($element, $user)) {
                            continue;
                        }

                        $ref = $refType === 'id' ? $element->id : $element->getRef();
                        $elements[$ref] = $element;

                        if ($refType === 'ref' && ($slash = strrpos((string) $ref, '/')) !== false) {
                            $elements[substr((string) $ref, $slash + 1)] ??= $element;
                        }
                    }

                    foreach ($tokensByName as $refName => $tokens) {
                        $element = $elements[$refName] ?? null;

                        foreach ($tokens as [$token, $attribute, $fallback, $fullMatch]) {
                            $search[] = $token;

                            // Custom fields hidden from the user by field layout conditions get the fallback too
                            if ($user && $element && $attribute && $this->isFieldHidden($element, $attribute, $user)) {
                                $replace[] = $fallback;

                                continue;
                            }

                            $replace[] = $this->getRefTokenReplacement($element, $attribute, $fallback, $fullMatch, $user);
                        }
                    }
                }
            }
        }

        return str_replace($search, $replace, $str);
    }

    /**
     * @return int[]
     */
    public function targetIds(string $str, ?int $defaultSiteId = null): array
    {
        if (! str_contains($str, '{')) {
            return [];
        }

        preg_match_all(Elements::REF_TAG_PATTERN, $str, $matches, PREG_SET_ORDER);

        $targetIds = [];
        $resolvedRefs = [];
        $numericRefs = [];

        foreach ($matches as $match) {
            if (ctype_digit($match['ref'])) {
                $elementType = $this->elements->getElementTypeByRefHandle($match['elementType']);
                $siteId = $this->siteIdForReference($match['site'] ?? null, $defaultSiteId);

                if ($elementType !== null && $siteId !== false) {
                    $numericRefs[$siteId ?? '*'][$elementType][(int) $match['ref']] = true;
                }

                continue;
            }

            $targetId = $this->targetIdForRefTag($match, $defaultSiteId, $resolvedRefs);

            if ($targetId !== null) {
                $targetIds[$targetId] = true;
            }
        }

        foreach ($numericRefs as $siteId => $refsByType) {
            foreach ($refsByType as $elementType => $refs) {
                $query = $this->elements->createElementQuery($elementType)
                    ->siteId($siteId === '*' ? null : $siteId)
                    ->status(null)
                    ->id(array_keys($refs));

                foreach ($query->all() as $element) {
                    $targetIds[$element->id] = true;
                }
            }
        }

        return array_keys($targetIds);
    }

    /**
     * @param  int[]  $oldTargetIds
     */
    public function replaceTargetRefs(string $str, array $oldTargetIds, int $newTargetId, ?int $defaultSiteId = null): string
    {
        $oldTargetIds = array_flip(array_map(intval(...), $oldTargetIds));

        return preg_replace_callback(Elements::REF_TAG_PATTERN, function (array $matches) use ($oldTargetIds, $newTargetId, $defaultSiteId): string {
            $targetId = $this->targetIdForRefTag($matches, $defaultSiteId);

            if ($targetId === null || ! isset($oldTargetIds[$targetId])) {
                return $matches[0];
            }

            return substr_replace(
                $matches[0],
                (string) $newTargetId,
                strlen($matches['elementType']) + 2,
                strlen($matches['ref']),
            );
        }, $str) ?? $str;
    }

    /**
     * @param  array<string|int, string>  $matches
     * @param  array<string, int|null>  $resolvedRefs
     */
    private function targetIdForRefTag(array $matches, ?int $defaultSiteId, array &$resolvedRefs = []): ?int
    {
        $elementType = $this->elements->getElementTypeByRefHandle($matches['elementType']);

        if ($elementType === null) {
            return null;
        }

        $siteId = $this->siteIdForReference($matches['site'] ?? null, $defaultSiteId);

        if ($siteId === false) {
            return null;
        }

        $ref = $matches['ref'];

        $cacheKey = sprintf('%s:%s:%s', $elementType, $siteId ?? '*', $ref);

        if (! ctype_digit((string) $ref)) {

            if (isset($resolvedRefs[$cacheKey])) {
                return $resolvedRefs[$cacheKey];
            }
        }

        $query = $this->elements->createElementQuery($elementType)
            ->siteId($siteId)
            ->status(null);

        if (ctype_digit((string) $ref)) {
            return ($query->id((int) $ref)->all()[0] ?? null)?->id;
        }

        if (method_exists($query, 'ref')) {
            $query->ref($ref);
        }

        foreach ($query->all() as $element) {
            $elementRef = $element->getRef();

            if ($elementRef === null) {
                continue;
            }

            if ($elementRef === $ref) {
                return $resolvedRefs[$cacheKey] = $element->id;
            }

            if (($slash = strrpos($elementRef, '/')) !== false && substr($elementRef, $slash + 1) === $ref) {
                return $resolvedRefs[$cacheKey] = $element->id;
            }
        }

        return null;
    }

    private function siteIdForReference(?string $site, ?int $defaultSiteId): int|false|null
    {
        if ($site === null || $site === '') {
            return $defaultSiteId;
        }

        if (is_numeric($site)) {
            return (int) $site;
        }

        try {
            $site = Str::isUuid($site)
                ? $this->sites->getSiteByUid($site)
                : $this->sites->getSiteByHandle($site);
        } catch (SiteNotFoundException) {
            return false;
        }

        return $site === null ? false : $site->id;
    }

    /**
     * Returns whether a user can view an element, including, for nested elements, whether the field that contains
     * them is visible to the user on each owner in the chain.
     */
    private function canView(ElementInterface $element, User $user): bool
    {
        if (! Gate::forUser($user)->allows('view', $element)) {
            return false;
        }

        while ($element instanceof NestedElementInterface) {
            $owner = $element->getOwner();
            $field = $element->getField();

            if (! $owner || ! $field) {
                break;
            }

            if ($this->isFieldHidden($owner, "field:$field->handle", $user)) {
                return false;
            }

            $element = $owner;
        }

        return true;
    }

    /**
     * Returns whether a reference tag’s attribute is a custom field that the element’s field layout conditions hide
     * from the user.
     */
    private function isFieldHidden(ElementInterface $element, string $attribute, User $user): bool
    {
        // Elements read `field:handle` as the field with that handle
        if (str_starts_with($attribute, 'field:')) {
            $attribute = substr($attribute, 6);
        } elseif ($element instanceof EloquentElement && $element->isModelAttribute($attribute)) {
            // Model attributes take precedence over same-named custom fields
            return false;
        }

        $layout = $element->getFieldLayout();
        $field = $layout?->getFieldByHandle($attribute);

        if (! $field) {
            return false;
        }

        // Check user conditions against the schema user, as the schema does, whoever the current user is
        if (! GqlHelper::isFieldVisibleToUser($field, $user)) {
            return true;
        }

        return array_all($layout->getVisibleCustomFields($element), fn (FieldInterface $field): bool => $field->handle !== $attribute);
    }

    /**
     * @param  User|null  $user  The authenticated GraphQL user, whose permissions element values are checked against
     */
    private function getRefTokenReplacement(
        ?ElementInterface $element,
        ?string $attribute,
        string $fallback,
        string $fullMatch,
        ?User $user = null,
    ): string {
        if ($element === null) {
            return $fallback;
        }

        // {asset:123:transform:handle} references a transform of the asset
        $transform = $element instanceof Asset && $attribute !== null && str_starts_with($attribute, 'transform:')
            ? substr($attribute, 10)
            : null;

        // Default to the URL if no attribute was given, or the element doesn't have it.
        // (Attributes that exist but are null resolve to an empty string.)
        if (
            empty($attribute) ||
            ($transform === null && ! isset($element->$attribute) && ! $element->canGetProperty($attribute))
        ) {
            return (string) $element->getUrl();
        }

        // A value that references an attribute already being parsed would loop forever
        $key = "$element->id:$element->siteId:$attribute";

        if (isset($this->parsingRefAttributes[$key])) {
            return $fallback;
        }

        $this->parsingRefAttributes[$key] = true;

        try {
            $value = $transform !== null ? $element->transform($transform)->url : $element->$attribute;

            // Elements returned by the attribute (e.g. `parent` or `author`) must be viewable too
            if ($user && $value instanceof ElementInterface && ! $this->canView($value, $user)) {
                return $fallback;
            }

            if (is_object($value) && ! method_exists($value, '__toString')) {
                throw new Exception('Object of class '.$value::class.' could not be converted to string');
            }

            return $this->parseRefs((string) $value);
        } catch (Throwable $throwable) {
            Log::error("An exception was thrown when parsing the ref tag \"$fullMatch\":\n".$throwable->getMessage(), [__METHOD__]);

            return $fallback;
        } finally {
            unset($this->parsingRefAttributes[$key]);
        }
    }
}
