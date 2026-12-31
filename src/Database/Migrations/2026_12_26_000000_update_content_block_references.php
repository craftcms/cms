<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Jobs\UpdateFieldReferences;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\TracksReferencesFieldInterface;
use CraftCms\Cms\Field\Elements\ContentBlock;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\FieldLayout;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $layoutIds = app(Fields::class)->getLayoutsByType(ContentBlock::class)
            ->filter(fn (FieldLayout $layout): bool => array_any(
                $layout->getCustomFields(),
                fn (FieldInterface $field): bool => $field instanceof TracksReferencesFieldInterface,
            ))
            ->pluck('id')->all();

        if ($layoutIds !== []) {
            dispatch(new UpdateFieldReferences(ContentBlock::class, $layoutIds));
        }
    }

    public function down(): void {}
};
