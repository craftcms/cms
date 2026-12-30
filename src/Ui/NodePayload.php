<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui;

use CraftCms\Cms\Ui\Contracts\FieldGridItem;
use CraftCms\Cms\Ui\Contracts\Node;
use JsonSerializable;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\Optional;

/**
 * @since 6.0.0
 */
readonly class NodePayload implements JsonSerializable
{
    /**
     * @param  class-string<Node>  $type
     * @param  array<string, mixed>  $props
     * @param  list<NodePayload>|null  $children
     */
    public function __construct(
        public string $type,
        public string $component,
        #[LiteralTypeScriptType('Record<string, unknown>')]
        public array $props,
        #[Optional]
        public ?string $uid = null,
        #[Optional]
        public ?ControlPayload $control = null,
        #[Optional]
        public ?array $children = null,
        /** Whether the node lays out in rows with fields. See {@see FieldGridItem}. */
        #[Optional]
        public bool $gridItem = false,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $payload = [
            'type' => $this->type,
            'component' => $this->component,
            'props' => $this->props,
        ];

        if ($this->uid !== null) {
            $payload['uid'] = $this->uid;
        }

        if ($this->control !== null) {
            $payload['control'] = $this->control->jsonSerialize();
        }

        if ($this->gridItem) {
            $payload['gridItem'] = true;
        }

        if ($this->children !== null) {
            $payload['children'] = array_map(
                fn (NodePayload $child): array => $child->jsonSerialize(),
                $this->children,
            );
        }

        return $payload;
    }
}
