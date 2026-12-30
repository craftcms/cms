<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Data;

use CraftCms\Cms\Field\LinkTypes\Url;
use Override;

/**
 * Keeps a link for the picker without rendering a URL while its plugin is unavailable.
 *
 * @internal
 *
 * @since 6.0.0
 */
class MissingLinkData extends LinkData
{
    /** @param array{type: string, value: string, ...} $raw */
    public function __construct(private readonly array $raw)
    {
        parent::__construct('', new Url);
    }

    #[Override]
    public function getType(): string
    {
        return $this->raw['type'];
    }

    #[Override]
    public function serialize(): array
    {
        return $this->raw;
    }
}
