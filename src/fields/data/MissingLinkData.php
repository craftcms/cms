<?php

declare(strict_types=1);

namespace craft\fields\data;

use craft\fields\linktypes\Url;

/**
 * Preserves a saved link without rendering a URL while its plugin is unavailable.
 *
 * @internal
 * @since 5.12.9
 */
class MissingLinkData extends LinkData
{
    public function __construct(private readonly array $raw)
    {
        parent::__construct('', new Url());
    }

    public function getType(): string
    {
        return $this->raw['type'];
    }

    public function serialize(): array
    {
        return $this->raw;
    }
}
