<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\OAuth;

use CraftCms\Cms\Auth\OAuth\Contracts\RendersOAuthButton;
use CraftCms\Cms\Auth\OAuth\Data\ButtonData;
use Illuminate\Support\HtmlString;

class EmptyButtonRenderer implements RendersOAuthButton
{
    public function handle(ButtonData $button): HtmlString
    {
        return new HtmlString(' ');
    }
}
