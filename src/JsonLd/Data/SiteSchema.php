<?php

declare(strict_types=1);

namespace CraftCms\Cms\JsonLd\Data;

use CraftCms\Cms\JsonLd\Vocabulary;
use CraftCms\Cms\Site\Data\Site;

/**
 * The organization or person a site represents in its JSON-LD graph, from the site’s settings.
 *
 * @since 6.0.0
 */
readonly class SiteSchema
{
    public const string DEFAULT_TYPE = 'Organization';

    /**
     * @param  string  $type  `Organization`, `Person`, or a schema.org subtype of either, such as `LocalBusiness`
     * @param  string|null  $name  The name to publish, or `null` for the site’s name
     * @param  string|null  $logo  The UID of the logo asset, or of the person’s image
     * @param  list<string>  $sameAs  URLs of the organization’s or person’s profiles elsewhere
     */
    public function __construct(
        public string $type = self::DEFAULT_TYPE,
        public ?string $name = null,
        public ?string $logo = null,
        public array $sameAs = [],
    ) {}

    public static function forSite(Site $site): self
    {
        return self::fromConfig($site->getSchema());
    }

    /**
     * Reads the settings from a site’s config. Invalid values fall back to the defaults.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $type = is_string($config['type'] ?? null) ? $config['type'] : null;
        $name = is_string($config['name'] ?? null) ? trim($config['name']) : '';
        $logo = $config['logo'] ?? null;
        $sameAs = is_array($config['sameAs'] ?? null) ? $config['sameAs'] : [];

        return new self(
            type: $type !== null && self::isValidType($type) ? $type : self::DEFAULT_TYPE,
            name: $name !== '' ? $name : null,
            logo: is_string($logo) && $logo !== '' ? $logo : null,
            sameAs: array_values(array_filter(array_map(
                fn (mixed $url): string => is_string($url) ? trim($url) : '',
                $sameAs,
            ), fn (string $url): bool => $url !== '')),
        );
    }

    /**
     * Returns whether a schema.org type can describe a site: `Organization`, `Person` or a subtype of either.
     */
    public static function isValidType(string $type): bool
    {
        $vocabulary = app(Vocabulary::class);

        return $vocabulary->isA($type, 'Organization') || $vocabulary->isA($type, 'Person');
    }

    public function isPerson(): bool
    {
        return app(Vocabulary::class)->isA($this->type, 'Person');
    }

    /**
     * Returns the settings to store, without values that match the defaults.
     *
     * @return array{type?: string, name?: string, logo?: string, sameAs?: list<string>}
     */
    public function toConfig(): array
    {
        return array_filter([
            'type' => $this->type !== self::DEFAULT_TYPE ? $this->type : null,
            'name' => $this->name,
            'logo' => $this->logo,
            'sameAs' => $this->sameAs !== [] ? $this->sameAs : null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
