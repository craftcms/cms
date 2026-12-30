<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

use Dotenv\Repository\Adapter\AdapterInterface;
use Override;
use PhpOption\Option;
use PhpOption\Some;

/**
 * @since 6.0.0
 */
class ConstAdapter implements AdapterInterface
{
    /**
     * Create a new array adapter instance.
     */
    private function __construct() {}

    /**
     * Create a new instance of the adapter, if it is available.
     *
     * @return Option<AdapterInterface>
     */
    #[Override]
    public static function create(): Option
    {
        /** @var Option<AdapterInterface> */
        return Some::create(new self);
    }

    /**
     * Read an environment variable, if it exists.
     *
     * @param  non-empty-string  $name
     * @return Option<string>
     */
    #[Override]
    public function read(string $name): Option
    {
        return Option::fromValue(defined($name) ? constant($name) : null);
    }

    /**
     * Leaves constants alone, since this adapter only reads them.
     *
     * Environment files load through this adapter only when the configuration is cached, so defining constants
     * here would make cached and uncached requests differ, and a key repeated in `.env` would try to redefine one.
     * Returning `true` lets the repository's other adapters keep the last value, as they do without this adapter.
     *
     * @param  non-empty-string  $name
     */
    #[Override]
    public function write(string $name, string $value): bool
    {
        return true;
    }

    /**
     * Delete an environment variable, if possible.
     *
     * @param  non-empty-string  $name
     */
    #[Override]
    public function delete(string $name): bool
    {
        return false;
    }
}
