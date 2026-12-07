<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Models;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BasePivot;
use CraftCms\Cms\Shared\Concerns\HasUid;
use CraftCms\Cms\Site\Models\Site;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @since 6.0.0
 */
class ElementSiteSettings extends BasePivot
{
    use HasUid;

    #[\Override]
    protected $primaryKey = 'id';

    #[\Override]
    public $incrementing = true;

    #[\Override]
    protected $table = Table::ELEMENTS_SITES;

    #[\Override]
    protected $casts = [
        'enabled' => 'bool',
        'content' => 'json',
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setPivotKeys('elementId', 'siteId');
    }

    /**
     * @return BelongsTo<Element, $this>
     */
    public function element(): BelongsTo
    {
        return $this->belongsTo(Element::class, 'elementId');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'siteId');
    }
}
