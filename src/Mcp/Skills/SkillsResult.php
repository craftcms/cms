<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Skills;

use Mcp\Schema\JsonRpc\ResultInterface;

/**
 * The result of a `skills/list` or `skills/get` request.
 *
 * The SDK only adds caching hints to the base protocol’s methods, so the result carries its own, which the extension
 * requires. Skills can change at any time in the control panel, and only signed-in users can read them, so clients
 * shouldn’t reuse a result or share it.
 *
 * @since 6.0.0
 */
readonly class SkillsResult implements ResultInterface
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [...$this->data, 'ttlMs' => 0, 'cacheScope' => 'private'];
    }
}
