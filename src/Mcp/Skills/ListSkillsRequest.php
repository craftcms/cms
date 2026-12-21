<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Skills;

use Mcp\Schema\JsonRpc\Request;

/**
 * A `skills/list` request. Craft returns every skill on one page, so it ignores `cursor`.
 *
 * @since 6.0.0
 */
class ListSkillsRequest extends Request
{
    final public function __construct() {}

    public static function getMethod(): string
    {
        return 'skills/list';
    }

    protected static function fromParams(?array $params): static
    {
        return new static;
    }

    protected function getParams(): array
    {
        return [];
    }
}
