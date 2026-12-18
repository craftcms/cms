<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use Closure;
use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Hash;

/**
 * Runs the registered sanitizers against a database.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class Sanitize
{
    public function __construct(
        private Sanitizers $sanitizers,
    ) {}

    /**
     * Returns the operations each sanitizer will perform, keyed by the sanitizer’s name.
     *
     * Sanitizers with nothing to do are left out.
     *
     * @return array<string, list<string>>
     */
    public function plan(Connection $connection): array
    {
        $context = $this->context($connection);
        $plan = [];

        foreach ($this->sanitizers() as $sanitizer) {
            $operations = $sanitizer->operations($context);

            if ($operations !== []) {
                $plan[$sanitizer::displayName()] = $operations;
            }
        }

        return $plan;
    }

    /**
     * Runs every sanitizer against the given connection.
     *
     * @param  (Closure(string $name, Closure(): void $sanitize): void)|null  $each  Called for each sanitizer with its name and a callback that runs it.
     */
    public function run(Connection $connection, ?Closure $each = null): void
    {
        $context = $this->context($connection);
        $each ??= fn (string $name, Closure $sanitize) => $sanitize();

        foreach ($this->sanitizers() as $sanitizer) {
            $each($sanitizer::displayName(), fn () => $sanitizer->sanitize($context));
        }
    }

    /**
     * @return list<SanitizerInterface>
     */
    private function sanitizers(): array
    {
        return $this->sanitizers->types()
            ->map(fn (string $type) => app($type))
            ->values()
            ->all();
    }

    private function context(Connection $connection): SanitizeContext
    {
        return new SanitizeContext(
            connection: $connection,
            unknownPasswordHash: Hash::make(Str::random(64)),
            randomToken: Str::random(32),
        );
    }
}
