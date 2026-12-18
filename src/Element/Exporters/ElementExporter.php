<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Exporters;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Element\Contracts\ElementExporterInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementExporters;

/**
 * @since 6.0.0
 */
abstract class ElementExporter extends Component implements ElementExporterInterface
{
    /**
     * @var class-string<ElementInterface>
     */
    protected string $elementType;

    /**
     * @var list<string> The keys rows can hold sensitive data under, which `removeSensitiveData()` removes. Empty when
     *                   the user chose to include sensitive data and can export it.
     */
    protected array $sensitiveDataKeys = [];

    /**
     * @var list<string> The keys, among `$sensitiveDataKeys`, of fields whose nested elements hold sensitive data. An
     *                   exporter that masks nested elements itself, as Expanded does, removes these from
     *                   `$sensitiveDataKeys` so the fields stay.
     */
    protected array $nestedSensitiveDataKeys = [];

    public static function isFormattable(): bool
    {
        return true;
    }

    public function setElementType(string $elementType): void
    {
        $this->elementType = $elementType;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $nestedKeys
     */
    public function setSensitiveDataKeys(array $keys, array $nestedKeys = []): void
    {
        $this->sensitiveDataKeys = $keys;
        $this->nestedSensitiveDataKeys = $nestedKeys;
    }

    /**
     * Removes sensitive data from a row. Craft does this for the rows of formattable exporters; an exporter that
     * writes its own file calls it for each row it writes.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public function removeSensitiveData(array $row): array
    {
        return ElementExporters::removeSensitiveData($row, $this->sensitiveDataKeys);
    }

    public function getFilename(): string
    {
        $elementType = $this->elementType;

        return $elementType::pluralLowerDisplayName();
    }
}
