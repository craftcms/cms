<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuth\Actions;

use CraftCms\Cms\Auth\OAuth\Contracts\RendersOAuthButton;
use CraftCms\Cms\Auth\OAuth\Data\ButtonData;
use CraftCms\Cms\Support\Html;
use Illuminate\Support\HtmlString;

/**
 * @since 6.0.0
 */
class ButtonRenderer implements RendersOAuthButton
{
    /**
     * Renders a `<craft-button>` on pages that load the control panel's web components.
     * Site templates don't, so they get a plain link.
     */
    public function handle(ButtonData $button): HtmlString
    {
        if (! ($button->asWebComponent ?? $button->isCpRequest)) {
            return new HtmlString(Html::tag('a', Html::encode($button->label), [
                'href' => $button->url,
                'data-provider' => $button->provider->handle,
            ]));
        }

        return new HtmlString(Html::tag('craft-button', Html::encode($button->label), [
            'href' => $button->url,
            'variant' => 'outline',
            'class' => 'w-full',
            'data-provider' => $button->provider->handle,
        ]));
    }
}
