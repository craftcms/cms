<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuth\Actions;

use CraftCms\Cms\Auth\OAuth\Contracts\RendersOAuthButton;
use CraftCms\Cms\Auth\OAuth\Data\ButtonData;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\View\WebComponents;
use Illuminate\Support\HtmlString;

/**
 * @since 6.0.0
 */
class ButtonRenderer implements RendersOAuthButton
{
    /**
     * Renders a `<craft-button>`, and loads Craft’s web components for it on a site page.
     */
    public function handle(ButtonData $button): HtmlString
    {
        app(WebComponents::class)->register('craft-button');

        return new HtmlString(Html::tag('craft-button', Html::encode($button->label), [
            'href' => $button->url,
            'variant' => 'outline',
            'class' => 'w-full',
            'data-provider' => $button->provider->handle,
        ]));
    }
}
