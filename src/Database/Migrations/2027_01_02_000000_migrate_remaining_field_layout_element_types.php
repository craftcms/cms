<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\LayoutElements;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\DB;

/**
 * Updates the Craft 5 layout element types that `2026_09_27_000000_migrate_field_layout_element_types` missed, which
 * only resolve while the Yii 2 adapter is installed: every type in field settings, such as a Content Block’s field
 * layout, which it didn’t update because it muted project config events, and `Template` everywhere, including the
 * adapter’s class name, which layouts saved while the adapter was installed store.
 */
return new class extends Migration
{
    /** @var array<string, class-string> */
    private array $map = [
        'craft\fieldlayoutelements\CustomField' => LayoutElements\CustomField::class,
        'craft\fieldlayoutelements\FullNameField' => LayoutElements\FullNameField::class,
        'craft\fieldlayoutelements\Heading' => LayoutElements\Heading::class,
        'craft\fieldlayoutelements\HorizontalRule' => LayoutElements\HorizontalRule::class,
        'craft\fieldlayoutelements\LineBreak' => LayoutElements\LineBreak::class,
        'craft\fieldlayoutelements\Markdown' => LayoutElements\Markdown::class,
        'craft\fieldlayoutelements\Template' => LayoutElements\Template::class,
        'craft\fieldlayoutelements\TextareaField' => LayoutElements\TextareaField::class,
        'craft\fieldlayoutelements\TextField' => LayoutElements\TextField::class,
        'craft\fieldlayoutelements\Tip' => LayoutElements\Tip::class,
        'craft\fieldlayoutelements\TitleField' => LayoutElements\TitleField::class,
        'craft\fieldlayoutelements\addresses\AddressField' => LayoutElements\Addresses\AddressField::class,
        'craft\fieldlayoutelements\addresses\CountryCodeField' => LayoutElements\Addresses\CountryCodeField::class,
        'craft\fieldlayoutelements\addresses\LabelField' => LayoutElements\Addresses\LabelField::class,
        'craft\fieldlayoutelements\addresses\LatLongField' => LayoutElements\Addresses\LatLongField::class,
        'craft\fieldlayoutelements\addresses\OrganizationField' => LayoutElements\Addresses\OrganizationField::class,
        'craft\fieldlayoutelements\addresses\OrganizationTaxIdField' => LayoutElements\Addresses\OrganizationTaxIdField::class,
        'craft\fieldlayoutelements\assets\AltField' => LayoutElements\Assets\AltField::class,
        'craft\fieldlayoutelements\assets\AssetTitleField' => LayoutElements\Assets\AssetTitleField::class,
        'craft\fieldlayoutelements\entries\EntryTitleField' => LayoutElements\Entries\EntryTitleField::class,
        'craft\fieldlayoutelements\users\AffiliatedSiteField' => LayoutElements\Users\AffiliatedSiteField::class,
        'craft\fieldlayoutelements\users\EmailField' => LayoutElements\Users\EmailField::class,
        'craft\fieldlayoutelements\users\FullNameField' => LayoutElements\Users\FullNameField::class,
        'craft\fieldlayoutelements\users\PhotoField' => LayoutElements\Users\PhotoField::class,
        'craft\fieldlayoutelements\users\UsernameField' => LayoutElements\Users\UsernameField::class,
        'CraftCms\Yii2Adapter\FieldLayout\LayoutElements\Template' => LayoutElements\Template::class,
    ];

    public function up(): void
    {
        foreach ([Table::FIELDLAYOUTS => ['config', 'fieldLayout'], Table::FIELDS => ['settings', null]] as $table => [$column, $root]) {
            foreach (DB::table($table)->whereNotNull($column)->lazyById() as $row) {
                $config = Json::decode($row->{$column});
                $updated = $this->updateTypes($config, $root !== null ? [$root] : []);

                if ($updated !== $config) {
                    DB::table($table)->where('id', $row->id)->update([
                        $column => Json::encode($updated),
                    ]);
                }
            }
        }

        app(Fields::class)->refreshFields();

        $this->changeProjectConfig(function (ProjectConfig $projectConfig): void {
            $muteEvents = $projectConfig->muteEvents;
            $projectConfig->muteEvents = true;

            try {
                foreach ($projectConfig->get() as $key => $config) {
                    $updated = $this->updateTypes($config, [$key]);

                    if ($updated !== $config) {
                        $projectConfig->set($key, $updated);
                    }
                }
            } finally {
                $projectConfig->muteEvents = $muteEvents;
            }
        });
    }

    /** @param list<string|int> $path */
    private function updateTypes(mixed $config, array $path): mixed
    {
        if (! is_array($config)) {
            return is_string($config) && isset($this->map[$config]) && $this->isElementTypePath($path)
                ? $this->map[$config]
                : $config;
        }

        if (isset($config[ProjectConfig::ASSOC_KEY])) {
            foreach ($config[ProjectConfig::ASSOC_KEY] as &$pair) {
                $pair[1] = $this->updateTypes($pair[1], [...$path, $pair[0]]);
            }

            return $config;
        }

        foreach ($config as $key => &$value) {
            $value = $this->updateTypes($value, [...$path, $key]);
        }

        return $config;
    }

    /** @param list<string|int> $path */
    private function isElementTypePath(array $path): bool
    {
        $path = array_reverse($path);

        return ($path[0] ?? null) === 'type'
            && ($path[2] ?? null) === 'elements'
            && ($path[4] ?? null) === 'tabs'
            && (($path[5] ?? null) === 'fieldLayout' || ($path[6] ?? null) === 'fieldLayouts');
    }

    /** Existing modern types cannot be distinguished from migrated types. */
    public function down(): void {}
};
