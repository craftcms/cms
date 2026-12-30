<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Html;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementSources;
use Illuminate\Support\Facades\Gate;

use function CraftCms\Cms\currentUser;

/**
 * Permissions and links shared by one index row and its chip or card.
 *
 * @internal
 *
 * @since 6.0.0
 */
class ElementRenderState
{
    public readonly bool $canView;

    public ?string $indexEditUrl = null;

    public ?bool $entryMovable = null;

    private ?bool $canSave = null;

    /** @var array{copyable: bool, duplicatable: bool, deletable: bool, comparable: bool} */
    private array $capabilities;

    public function __construct(
        public readonly ElementInterface $element,
        private readonly string $context,
    ) {
        $this->canView = currentUser()?->can('view', $element) ?? false;
    }

    public function allowsActions(string $context): bool
    {
        // Legacy element HTML says `embedded-index`; element index requests say `embeddedIndex`.
        return $this->canView && in_array($context, ['index', 'embedded-index', ElementSources::CONTEXT_EMBEDDED_INDEX, 'field']);
    }

    public function canSave(): bool
    {
        return $this->canSave ??= Gate::check('save', $this->element);
    }

    public function cpEditUrl(): ?string
    {
        return once(fn (): ?string => $this->canView ? $this->element->getCpEditUrl() : null);
    }

    /** @return array{copyable: bool, duplicatable: bool, deletable: bool, comparable: bool} */
    public function capabilities(): array
    {
        $element = $this->element;
        $allowsActions = $this->allowsActions($this->context);

        return $this->capabilities ??= [
            'copyable' => $allowsActions && Gate::check('copy', $element),
            'duplicatable' => $allowsActions && Gate::check('duplicate', $element),
            'deletable' => $allowsActions && Gate::check('delete', $element),
            // The Compare screen shows elements with their own edit pages, so not nested ones, nor unpublished drafts.
            'comparable' => $this->canView && $this->context === 'index' && $element->id !== null && ! $element->getIsUnpublishedDraft(),
        ];
    }
}
