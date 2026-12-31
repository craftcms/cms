<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\fixtures;

use Craft;
use craft\records\UserGroup;
use craft\services\UserGroups;
use craft\test\ActiveFixture;
use Override;
use yii\base\Exception;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class UserGroupsFixture extends ActiveFixture
{
    #[Override]
    public $modelClass = UserGroup::class;

    #[Override]
    public $dataFile = __DIR__ . '/data/user-groups.php';

    /**
     * @throws Exception
     */
    public function load(): void
    {
        parent::load();

        Craft::$app->set('userGroups', new UserGroups());
    }
}
