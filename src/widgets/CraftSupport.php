<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\widgets;

use Craft;
use craft\base\Widget;
use craft\helpers\App;

/**
 * CraftSupport represents a Craft Support dashboard widget.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class CraftSupport extends Widget
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('app', 'Craft Support');
    }

    /**
     * @inheritdoc
     */
    public static function isSelectable(): bool
    {
        // Only admins get the Craft Support widget.
        return (parent::isSelectable() && Craft::$app->getUser()->getIsAdmin());
    }

    /**
     * @inheritdoc
     */
    protected static function allowMultipleInstances(): bool
    {
        return false;
    }

    /**
     * @inheritdoc
     */
    public static function icon(): ?string
    {
        return 'life-ring';
    }

    /**
     * @inheritdoc
     */
    public function getBodyHtml(): ?string
    {
        // Only admins get the Craft Support widget.
        if (!Craft::$app->getUser()->getIsAdmin()) {
            return null;
        }

        $cmsMajorVersion = (int)Craft::$app->getVersion();

        return Craft::$app->getView()->renderTemplate('_components/widgets/CraftSupport/body.twig', [
            'links' => [
                ['url' => sprintf('https://craftcms.com/docs/%s.x/', $cmsMajorVersion), 'label' => Craft::t('app', 'Documentation'), 'icon' => 'book'],
                ['url' => 'https://craftcms.com/knowledge-base', 'label' => Craft::t('app', 'Knowledge Base'), 'icon' => 'lightbulb'],
                ['url' => 'https://craftcms.com/contact', 'label' => Craft::t('app', 'Contact Craft Support'), 'icon' => 'headset'],
                ['url' => $this->bugReportUrl($cmsMajorVersion), 'label' => Craft::t('app', 'Report a bug on GitHub'), 'icon' => 'bug'],
                ['url' => 'https://github.com/craftcms/cms/discussions/new?category=ideas', 'label' => Craft::t('app', 'Request a feature on GitHub'), 'icon' => '@app/icons/brands/github.svg'],
                ['url' => 'https://craftcms.com/discord', 'label' => Craft::t('app', 'Meet the Craft community'), 'icon' => '@app/icons/brands/discord.svg'],
                ['url' => 'https://craftcms.com/partners', 'label' => Craft::t('app', 'Find an official Craft Partner'), 'icon' => 'handshake'],
            ],
        ]);
    }

    /**
     * Returns the URL for a new GitHub issue from the bug report template, with this install’s environment filled in.
     */
    private function bugReportUrl(int $cmsMajorVersion): string
    {
        $pluginVersions = [];
        foreach (Craft::$app->getPlugins()->getAllPlugins() as $plugin) {
            $pluginVersions[] = sprintf('- %s %s', $plugin->name, $plugin->getVersion());
        }

        $db = Craft::$app->getDb();
        $imagesService = Craft::$app->getImages();
        $imageDriver = $imagesService->getIsGd() ? 'GD' : 'Imagick';

        $body = <<<EOD
### Description



### Steps to reproduce

1.

### Expected behavior



### Actual behavior


EOD;

        return 'https://github.com/craftcms/cms/issues/new?' . http_build_query([
            'template' => sprintf('BUG-REPORT-V%s.yml', $cmsMajorVersion),
            'labels' => sprintf('bug,craft%s', $cmsMajorVersion),
            'title' => sprintf('[%s.x]: ', $cmsMajorVersion),
            'body' => $body,
            'cmsVersion' => sprintf('%s (%s)', Craft::$app->getVersion(), Craft::$app->edition->name),
            'phpVersion' => App::phpVersion(),
            'os' => sprintf('%s %s', PHP_OS, php_uname('r')),
            'db' => sprintf('%s %s', $db->getDriverLabel(), App::normalizeVersion($db->getSchema()->getServerVersion())),
            'imageDriver' => sprintf('%s %s', $imageDriver, $imagesService->getVersion()),
            'plugins' => implode("\n", $pluginVersions),
        ], encoding_type: PHP_QUERY_RFC3986);
    }
}
