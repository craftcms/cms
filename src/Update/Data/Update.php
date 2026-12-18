<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update\Data;

use CraftCms\Cms\Update\Enums\UpdateStatus;
use Illuminate\Contracts\Support\Arrayable;

/**
 * @internal
 *
 * @implements Arrayable<string, UpdateStatus|array<int, array<string, mixed>>|bool|float|string|null>
 *
 * @since 6.0.0
 */
readonly class Update implements Arrayable
{
    public function __construct(
        public UpdateStatus $status = UpdateStatus::ELIGIBLE,
        public string $packageName = '',
        public ?float $renewalPrice = null,
        public ?string $renewalCurrency = null,
        public ?string $renewalUrl = null,
        /** @var UpdateRelease[] */
        public array $releases = [],
        public ?string $phpConstraint = null,
        public bool $abandoned = false,
        public ?string $replacementName = null,
        public ?string $replacementHandle = null,
        public ?string $replacementUrl = null,
    ) {}

    public function hasReleases(): bool
    {
        return ! empty($this->releases);
    }

    public function hasCritical(): bool
    {
        return array_any(
            $this->releases,
            fn (UpdateRelease $release): bool => $release->isCritical($this),
        );
    }

    public function latest(): ?UpdateRelease
    {
        return $this->releases[0] ?? null;
    }

    /** @param array<string, bool|float|string|array<array-key, array<string, mixed>>|null> $data */
    public static function fromArray(array $data): self
    {
        $data['status'] = UpdateStatus::tryFrom($data['status'] ?? '') ?? UpdateStatus::ELIGIBLE;
        $data['releases'] = array_map(
            UpdateRelease::fromArray(...),
            $data['releases'] ?? [],
        );
        $data['abandoned'] = (bool) ($data['abandoned'] ?? false);

        return new self(...$data);
    }

    #[\Override]
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'packageName' => $this->packageName,
            'renewalPrice' => $this->renewalPrice,
            'renewalCurrency' => $this->renewalCurrency,
            'renewalUrl' => $this->renewalUrl,
            'releases' => array_map(fn (UpdateRelease $release): array => [
                'version' => $release->version,
                'date' => $release->date,
                'critical' => $release->isCritical($this),
                'notes' => $release->notes,
                // Releases cached before advisories existed don’t have them
                'securityAdvisories' => $release->securityAdvisories ?? [],
            ], $this->releases),
            'phpConstraint' => $this->phpConstraint,
            'abandoned' => $this->abandoned,
            'replacementName' => $this->replacementName,
            'replacementHandle' => $this->replacementHandle,
            'replacementUrl' => $this->replacementUrl,
        ];
    }
}
