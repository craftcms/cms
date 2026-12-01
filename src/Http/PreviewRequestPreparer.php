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
            default => null,
        };

        if (! $element) {
            return;
        }

        if (! is_null($tokenData->releaseId) && ! is_null($tokenData->userId)) {
            $this->setReleasePlaceholders($tokenData->releaseId, $tokenData->userId);
        }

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

            $drafts = $elementType::find()
                ->releaseId($releaseId)
                ->site('*')
                ->status(null)
                ->all();

            foreach ($drafts as $draft) {
                if ($user->can('view', $draft)) {
                    $this->copyStructurePosition($draft);
                    $placeholders->setPlaceholderElement($draft, replaceOnly: true);
                }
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
