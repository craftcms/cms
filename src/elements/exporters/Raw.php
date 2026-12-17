<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\elements\exporters;

use Craft;
use craft\base\ElementExporter;
use craft\elements\db\ElementQueryInterface;

/**
 * Raw represents a "Raw data" element exporter.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.4.0
 */
class Raw extends ElementExporter
{
    /**
     */
    public static function displayName(): string
    {
        return Craft::t('app', 'Raw data (fastest)');
    }

    /**
     */
    public function export(ElementQueryInterface $query): mixed
    {
        return $query->asArray()->all();
    }
}
