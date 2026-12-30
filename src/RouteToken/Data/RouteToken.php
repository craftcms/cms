<?php

declare(strict_types=1);

namespace CraftCms\Cms\RouteToken\Data;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Validation\Rules\ElementTypeRule;
use Illuminate\Validation\Rule;

/**
 * @since 6.0.0
 */
class RouteToken extends Component
{
    /** @var class-string<ElementInterface> */
    public string $elementType;

    public int $siteId;

    public ?int $canonicalId = null;

    public ?int $sourceId = null;

    public ?int $draftId = null;

    public ?int $revisionId = null;

    public ?int $userId = null;

    public ?int $releaseId = null;

    public ?string $previewToken = null;

    public ?string $redirect = null;

    #[\Override]
    public function getRules(): array
    {
        return [
            'elementType' => ['required', 'string', new ElementTypeRule],
            'siteId' => ['required', 'integer', Rule::exists(Table::SITES, 'id')],
            'canonicalId' => ['nullable', 'required_without:sourceId'],
            'sourceId' => ['nullable', 'required_without:canonicalId'],
            'draftId' => ['nullable', 'integer'],
            'revisionId' => ['nullable', 'integer'],
            'userId' => ['nullable', 'integer', Rule::exists(Table::USERS, 'id')],
            'releaseId' => ['nullable', 'integer'],
            'previewToken' => ['nullable', 'string'],
            'redirect' => ['nullable', 'string'],
        ];
    }

    public function getCanonicalId(): int
    {
        return $this->canonicalId ?? $this->sourceId;
    }
}
