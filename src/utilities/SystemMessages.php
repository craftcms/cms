<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\utilities;

use Craft;
use craft\base\Utility;
use craft\enums\CmsEdition;
use craft\web\assets\systemmessages\SystemMessagesAsset;

/**
 * SystemMessages represents a System Messages utility.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.1.0
 */
class SystemMessages extends Utility
{
    /**
     */
    public static function displayName(): string
    {
        return Craft::t('app', 'System Messages');
    }

    /**
     */
    public static function id(): string
    {
        return 'system-messages';
    }

    /**
     */
    public static function icon(): ?string
    {
        return 'envelope';
    }

    /**
     */
    public static function contentHtml(): string
    {
        Craft::$app->requireEdition(CmsEdition::Pro);

        $view = Craft::$app->getView();
        $view->registerAssetBundle(SystemMessagesAsset::class);

        $messages = Craft::$app->getSystemMessages()->getAllMessages();

        return $view->renderTemplate('_components/utilities/SystemMessages/index.twig', [
            'messages' => $messages,
        ]);
    }
}
