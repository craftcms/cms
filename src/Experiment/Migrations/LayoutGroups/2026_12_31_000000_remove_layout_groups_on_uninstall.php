<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\DB;

/**
 * Takes layout groups back out of every field layout when the experiment is uninstalled, leaving their fields where
 * they were. Installing it changes nothing, as layouts only get groups once someone adds them.
 *
 * Like `2026_09_27_000000_migrate_field_layout_element_types`, it updates the stored layouts and project config
 * separately, with project config's events muted. Project config skips changes under an item it has already processed
 * in the same request, so updating each layout through its events would miss all but the first of an item's tabs.
 */
return new class extends Migration
{
    /**
     * Names, not classes, so it still runs if the experiment is cancelled and the classes are gone. Layouts without
     * groups are left alone.
     */
    private const array TYPES = [
        'CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroup',
        'CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroupEnd',
    ];

    public function down(): void
    {
        // Stored layouts, and layouts in fields' settings, such as Content Block fields'
        foreach ([Table::FIELDLAYOUTS => 'config', Table::FIELDS => 'settings'] as $table => $column) {
            foreach (DB::table($table)->whereNotNull($column)->lazyById() as $row) {
                $config = Json::decode($row->$column);
                $updated = $this->withoutGroups($config);

                if ($updated !== $config) {
                    DB::table($table)->where('id', $row->id)->update([$column => Json::encode($updated)]);
                }
            }
        }

        app(Fields::class)->invalidateCaches();

        // Project config, where fields' settings are packed. `--force` uninstalls even where admin changes aren't
        // allowed, which makes project config read-only.
        $projectConfig = app(ProjectConfig::class);
        $muteEvents = $projectConfig->muteEvents;
        $readOnly = $projectConfig->readOnly;
        $projectConfig->muteEvents = true;
        $projectConfig->readOnly = false;

        try {
            foreach ($projectConfig->get() ?? [] as $key => $config) {
                $updated = $this->withoutGroups($config);

                if ($updated !== $config) {
                    $projectConfig->set((string) $key, $updated);
                }
            }
        } finally {
            $projectConfig->muteEvents = $muteEvents;
            $projectConfig->readOnly = $readOnly;
        }
    }

    /** Removes the groups from every `elements` list in a layout config, packed or not. */
    private function withoutGroups(mixed $config, int|string|null $key = null): mixed
    {
        if (! is_array($config)) {
            return $config;
        }

        if ($key === 'elements' && array_is_list($config)) {
            return array_values(array_filter($config, fn ($element): bool => ! in_array($this->type($element), self::TYPES, true)));
        }

        if (isset($config[ProjectConfig::ASSOC_KEY])) {
            foreach ($config[ProjectConfig::ASSOC_KEY] as &$pair) {
                $pair[1] = $this->withoutGroups($pair[1], $pair[0]);
            }

            return $config;
        }

        foreach ($config as $childKey => &$value) {
            $value = $this->withoutGroups($value, $childKey);
        }

        return $config;
    }

    private function type(mixed $element): mixed
    {
        if (! is_array($element)) {
            return null;
        }

        foreach ($element[ProjectConfig::ASSOC_KEY] ?? [] as [$key, $value]) {
            if ($key === 'type') {
                return $value;
            }
        }

        return $element['type'] ?? null;
    }
};
