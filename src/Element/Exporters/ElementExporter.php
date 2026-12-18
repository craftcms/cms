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
     * @var list<string> The keys rows can hold personal data under, which `removePersonalData()` removes. Empty when
     *                   the user chose to include personal data and can export it.
     */
    protected array $personalDataKeys = [];

    /**
     * @var list<string> The keys, among `$personalDataKeys`, of fields whose nested elements hold personal data. An
     *                   exporter that masks nested elements itself, as Expanded does, removes these from
     *                   `$personalDataKeys` so the fields stay.
     */
    protected array $nestedPersonalDataKeys = [];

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
    public function setPersonalDataKeys(array $keys, array $nestedKeys = []): void
    {
        $this->personalDataKeys = $keys;
        $this->nestedPersonalDataKeys = $nestedKeys;
    }

    /**
     * Removes personal data from a row. Craft does this for the rows of formattable exporters; an exporter that
     * writes its own file calls it for each row it writes.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    public function removePersonalData(array $row): array
    {
        return ElementExporters::removePersonalData($row, $this->personalDataKeys);
    }

    public function getFilename(): string
    {
        $elementType = $this->elementType;

        return $elementType::pluralLowerDisplayName();
    }
}
