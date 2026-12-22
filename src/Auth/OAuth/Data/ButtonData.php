<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuth\Data;

/**
 * @since 6.0.0
 */
readonly class ButtonData
{
    /**
     * @param  bool|null  $asWebComponent  Whether the page loads the control panel’s web components, such as
     *                                     Craft’s own login screens. Defaults to `$isCpRequest`.
     */
    public function __construct(
        public ProviderDefinition $provider,
        public bool $isCpRequest,
        public string $url,
        public string $label,
        public ?bool $asWebComponent = null,
    ) {}
}
