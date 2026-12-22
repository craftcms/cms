<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Skills;

use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\JsonRpc\Request;

/**
 * A `skills/get` request, for a skill by its `SKILL.md` URI.
 *
 * @since 6.0.0
 */
class GetSkillRequest extends Request
{
    final public function __construct(public readonly string $uri) {}

    public static function getMethod(): string
    {
        return 'skills/get';
    }

    protected static function fromParams(?array $params): static
    {
        if (! is_string($params['uri'] ?? null) || $params['uri'] === '') {
            throw new InvalidArgumentException('Missing or invalid "uri" parameter for skills/get.');
        }

        return new static($params['uri']);
    }

    /** @return array{uri: string} */
    protected function getParams(): array
    {
        return ['uri' => $this->uri];
    }
}
