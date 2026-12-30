<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Operations\ElementPlaceholders;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\RouteToken\Data\RouteToken;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

/**
 * @since 6.0.0
 */
readonly class PreviewRequestPreparer
{
    public function __construct(
        private Elements $elements,
    ) {}

    /** @param array<string, mixed> $data */
    public function prepare(array $data): void
    {
        $tokenData = new RouteToken($data);
        $tokenData->validate(throw: true);

        $query = $tokenData->elementType::find()
            ->siteId($tokenData->siteId)
            ->status(null);

        $element = match (true) {
            ! is_null($tokenData->draftId) => $query->draftId($tokenData->draftId)->one(),
            ! is_null($tokenData->revisionId) => $query->revisionId($tokenData->revisionId)->one(),
            ! is_null($tokenData->userId) => $this->userPreviewElement($query, $tokenData),
            // Tokens without a user, such as from the elements_preview_url MCP tool, show the element as it’s saved
            default => $query->id($tokenData->getCanonicalId())->one(),
        };

        if (! $element) {
            return;
        }

        if (! is_null($tokenData->releaseId) && ! is_null($tokenData->userId)) {
            $this->setReleasePlaceholders($tokenData->releaseId, $tokenData->userId);
        }

        $this->preparePreviewElement($element);
    }

    /**
     * Marks an element as previewed and makes it the placeholder for its canonical element,
     * so the page and anything that relates to it show the previewed version.
     */
    public function preparePreviewElement(ElementInterface $element): void
    {
        $this->copyStructurePosition($element);
        $element->previewing = true;
        $this->elements->setPlaceholderElement($element);
    }

    /**
     * Has element queries return the release's drafts that the token's creator
     * can view in place of the elements they'll replace once the release is
     * published, when those elements are among a query's results anyway.
     */
    private function setReleasePlaceholders(int $releaseId, int $userId): void
    {
        $user = User::find()->id($userId)->status(null)->one();

        if (! $user) {
            return;
        }

        $elementTypes = DB::table(Table::RELEASE_ITEMS, 'release_items')
            ->join(Table::ELEMENTS.' as elements', 'elements.draftId', 'release_items.draftId')
            ->where('release_items.releaseId', $releaseId)
            ->distinct()
            ->pluck('elements.type');

        $placeholders = app(ElementPlaceholders::class);

        foreach ($elementTypes as $elementType) {
            if (! is_string($elementType) || ! is_a($elementType, ElementInterface::class, true)) {
                continue;
            }

            $drafts = array_filter(
                $elementType::find()->releaseId($releaseId)->site('*')->status(null)->all(),
                fn (ElementInterface $draft): bool => $user->can('view', $draft),
            );

            $this->primeCanonicals($elementType, $drafts);

            foreach ($drafts as $draft) {
                $this->copyStructurePosition($draft);
                $draft->previewing = true;
                $placeholders->setPlaceholderElement($draft, replaceOnly: true);
            }
        }
    }

    /**
     * Loads the canonical elements of derivatives that `copyStructurePosition()`
     * will need, in one query, rather than one query per derivative.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  ElementInterface[]  $elements
     */
    private function primeCanonicals(string $elementType, array $elements): void
    {
        $elements = array_filter($elements, fn (ElementInterface $element): bool => ! $element->lft && $element->getIsDerivative());

        if ($elements === []) {
            return;
        }

        $canonicals = [];

        foreach ($elementType::find()
            ->id(array_values(array_unique(array_map(fn (ElementInterface $element): ?int => $element->getCanonicalId(), $elements))))
            ->site('*')
            ->status(null)
            ->trashed(null)
            ->ignorePlaceholders()
            ->all() as $canonical) {
            $canonicals[$canonical->id][$canonical->siteId] = $canonical;
        }

        foreach ($elements as $element) {
            if ($canonical = $canonicals[$element->getCanonicalId()][$element->siteId] ?? null) {
                $element->setCanonical($canonical);
            }
        }
    }

    /** Gives a derivative element its canonical element’s place in their structure. */
    private function copyStructurePosition(ElementInterface $element): void
    {
        if (! $element->lft && $element->getIsDerivative()) {
            $canonical = $element->getCanonical(true);
            $element->structureId = $canonical->structureId;
            $element->root = $canonical->root;
            $element->lft = $canonical->lft;
            $element->rgt = $canonical->rgt;
            $element->level = $canonical->level;
        }
    }

    private function userPreviewElement(ElementQueryInterface $query, RouteToken $tokenData): ?ElementInterface
    {
        Context::addHidden(Drafts::CONTEXT_PREVIEW_USER_ID, $tokenData->userId);

        return (clone $query)
            ->draftOf($tokenData->canonicalId)
            ->provisionalDrafts()
            ->draftCreator($tokenData->userId)
            ->one() ?? $query->id($tokenData->canonicalId)->one();
    }
}
