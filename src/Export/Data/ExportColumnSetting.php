<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Data;

use JsonSerializable;
use Spatie\TypeScriptTransformer\Attributes\Optional;

/**
 * A setting an export column offers, such as which attribute of related elements to export.
 *
 * @since 6.0.0
 */
readonly class ExportColumnSetting implements JsonSerializable
{
    /**
     * @param  list<array{value: string|int, label: string}>  $options
     */
    public function __construct(
        public string $name,
        public string $label,
        public array $options,
        public string $default,
        #[Optional]
        public ?string $instructions = null,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $payload = [
            'name' => $this->name,
            'label' => $this->label,
            'options' => $this->options,
            'default' => $this->default,
        ];

        if ($this->instructions !== null) {
            $payload['instructions'] = $this->instructions;
        }

        return $payload;
    }
}
