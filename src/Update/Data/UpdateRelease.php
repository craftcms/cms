<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update\Data;

use CraftCms\Cms\Update\Events\CriticalUpdateReleased;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;

/**
 * @internal
 *
 * @phpstan-type SecurityAdvisory array{ghsaId: string, cveId: string|null, severity: string, summary: string|null, url: string|null, affectedVersions: string}
 *
 * @since 6.0.0
 */
readonly class UpdateRelease
{
    public function __construct(
        public string $version,
        public ?DateTimeInterface $date = null,
        private bool $critical = false,
        public ?string $notes = null,
        /**
         * The GitHub security advisories this release patches.
         * Read it with `??`: releases cached before it existed don’t have it.
         *
         * @var SecurityAdvisory[]|null
         */
        public ?array $securityAdvisories = null,
    ) {}

    public function isCritical(Update $update): bool
    {
        if (! $this->critical) {
            return false;
        }

        event($event = new CriticalUpdateReleased($update));

        return $event->isValid;
    }

    /** @param array{version: string, date?: string|null, critical?: bool, notes?: string|null, securityAdvisories?: SecurityAdvisory[]} $data */
    public static function fromArray(array $data): self
    {
        return new self(
            version: $data['version'],
            date: isset($data['date']) ? Date::parse($data['date']) : null,
            critical: (bool) ($data['critical'] ?? false),
            notes: $data['notes'] ?? null,
            securityAdvisories: $data['securityAdvisories'] ?? [],
        );
    }
}
