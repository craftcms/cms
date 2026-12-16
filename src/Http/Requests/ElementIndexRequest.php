<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Requests;

use Closure;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\EmbeddedElementIndex;
use CraftCms\Cms\Element\Validation\Rules\ElementTypeRule;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Http\Contracts\EmbeddedIndexScope;
use CraftCms\Cms\Http\EmbeddedElementIndexScope;
use CraftCms\Cms\Http\EmbeddedNestedElementScope;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Url;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class ElementIndexRequest extends FormRequest
{
    /**
     * Returns the posted element type class.
     *
     * @return class-string<ElementInterface>
     */
    public function elementType(): string
    {
        $this->validate([
            'elementType' => ['required', 'string', new ElementTypeRule],
        ]);

        return $this->input('elementType');
    }

    /**
     * Returns the context that this controller is being called in.
     */
    public function context(): string
    {
        return $this->input('context', ElementSources::CONTEXT_INDEX);
    }

    /**
     * Returns whether the request is for an embedded index that lists elements by fixed criteria rather than by owner.
     */
    public function hasEmbeddedIndexToken(): bool
    {
        return $this->filled('embeddedIndexToken');
    }

    /**
     * Returns the scope of an embedded index: the one in its token, its owner, or the `embeddedCriteria` the request posts.
     *
     * Posted criteria come from the browser, so their scope only shapes the list; only a token's criteria and
     * read-only state are enforced.
     */
    public function embeddedIndexScope(): EmbeddedIndexScope
    {
        if ($this->hasEmbeddedIndexToken()) {
            return EmbeddedElementIndexScope::fromToken((string) $this->input('embeddedIndexToken'));
        }

        if ($this->hasAny(['ownerElementType', 'ownerId', 'ownerSiteId', 'attribute'])) {
            return new EmbeddedNestedElementScope($this);
        }

        return new EmbeddedElementIndexScope(EmbeddedElementIndex::make($this->elementType())->criteria($this->array('embeddedCriteria')));
    }

    public function isAdministrative(?string $context = null): bool
    {
        return in_array($context ?? $this->context(), [ElementSources::CONTEXT_INDEX, ElementSources::CONTEXT_EMBEDDED_INDEX, 'embedded-index']);
    }

    /**
     * Returns the condition that should be applied to the element query, such as the filters the user chose.
     */
    public function condition(): ?ElementConditionInterface
    {
        return $this->conditionFromInput('condition');
    }

    /**
     * Returns the condition elements must match to be selected, such as a relation field's selection condition. It
     * applies along with {@see condition()}, which the user can change through the index's filters.
     */
    public function selectionCondition(): ?ElementConditionInterface
    {
        return $this->conditionFromInput('selectionCondition');
    }

    private function conditionFromInput(string $param): ?ElementConditionInterface
    {
        $this->validate([
            $param => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array($value) && ! is_string($value)) {
                    $fail(t('The {attribute} field must be a string or array.', ['attribute' => $attribute]));

                    return;
                }

                if (is_array($value)) {
                    $class = $value['class'] ?? null;

                    if (! is_string($class) || trim($class) === '') {
                        $fail(t('The {attribute} field must contain a `class` value.', ['attribute' => $attribute]));
                    }
                }
            }],
            'referenceElementId' => ['nullable', 'integer'],
            'referenceElementOwnerId' => ['nullable', 'integer'],
            'referenceElementSiteId' => ['nullable', 'integer'],
        ]);

        /** @var array{class:class-string<ElementConditionInterface>}|null $conditionConfig */
        $conditionConfig = $this->input($param);

        if (! $conditionConfig) {
            return null;
        }

        try {
            $condition = app(\CraftCms\Cms\Condition\Conditions::class)->createConditionFromRequest($conditionConfig);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$param => $e->getMessage()]);
        }

        if ($condition instanceof ElementCondition) {
            $condition->forQuery = true;

            $referenceElementId = $this->input('referenceElementId');

            if ($referenceElementId) {
                $ownerId = $this->input('referenceElementOwnerId');
                $siteId = $this->input('referenceElementSiteId');
                $criteria = [];

                if ($ownerId) {
                    $criteria['ownerId'] = $ownerId;
                }

                $referenceElement = Elements::getElementById(
                    (int) $referenceElementId,
                    siteId: $siteId,
                    criteria: $criteria,
                );

                // Condition rules can render Twig templates with the reference element
                if ($referenceElement) {
                    Gate::authorize('view', $referenceElement);
                }

                $condition->referenceElement = $referenceElement;
            }
        }

        if (! $condition instanceof ElementConditionInterface) {
            return null;
        }

        return $condition;
    }

    /**
     * Returns the posted view state, normalized to always carry a mode.
     */
    /** @return array<string, mixed> */
    public function viewState(): array
    {
        $viewState = $this->input('viewState', []);

        if (! is_array($viewState)) {
            $viewState = [];
        }

        if (empty($viewState['mode'])) {
            $viewState['mode'] = 'table';
        }

        return $viewState;
    }

    /**
     * Returns the posted field layouts, hydrated from their configs.
     *
     * @return FieldLayout[]|null
     */
    public function fieldLayouts(): ?array
    {
        $fieldLayouts = $this->input('fieldLayouts');

        if (empty($fieldLayouts) || ! is_array($fieldLayouts)) {
            return null;
        }

        return array_map(FieldLayout::createFromConfig(...), $fieldLayouts);
    }

    /**
     * Returns the posted return URL, with `?` replaced by the `:QS:` token
     * (see https://github.com/craftcms/cms/issues/18923).
     *
     * Element links encrypt the URL they pass along when it contains Twig code,
     * so a URL that does must already be encrypted, or it's rejected.
     */
    public function returnUrl(): ?string
    {
        $returnUrl = $this->input('returnUrl');

        if (! $returnUrl) {
            return null;
        }

        if (! is_string($returnUrl)) {
            abort(400, 'Invalid returnUrl param');
        }

        try {
            $returnUrl = Crypt::decrypt($returnUrl);
        } catch (DecryptException) {
            if (str_contains($returnUrl, '{')) {
                // The URL may contain its own (encrypted) returnUrl param
                // (see https://github.com/craftcms/cms/issues/19983)
                $returnUrl = Url::removeParam($returnUrl, 'returnUrl');

                if (str_contains($returnUrl, '{')) {
                    abort(400, "Invalid returnUrl param: $returnUrl");
                }
            }
        }

        return str_replace('?', ':QS:', $returnUrl);
    }

    /** @return array<string, mixed> */
    public function criteria(): array
    {
        return $this->array('criteria');
    }

    /** @return array<string, mixed> */
    public function baseCriteria(): array
    {
        return $this->array('baseCriteria');
    }

    /** @return list<int> */
    public function collapsedElementIds(): array
    {
        return $this->array('collapsedElementIds');
    }

    /**
     * Returns the filter condition config, posted either as a `filterConfig`
     * array or as a `filters` query string.
     */
    /** @return array<string, mixed>|null */
    public function filterConditionConfig(): ?array
    {
        $config = $this->input('filterConfig');

        if (! $config && ($serialized = $this->input('filters'))) {
            parse_str((string) $serialized, $parsed);
            $config = $parsed['condition'] ?? null;
        }

        if (! is_array($config)) {
            return null;
        }

        // Filters come from the request, so their element select rules can't be set to templates
        try {
            app(\CraftCms\Cms\Condition\Conditions::class)->requireNoElementIdTemplates(Conditions::createCondition($config));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['filterConfig' => $e->getMessage()]);
        }

        return $config;
    }
}
