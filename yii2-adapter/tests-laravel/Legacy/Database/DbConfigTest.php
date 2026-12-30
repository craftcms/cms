<?php

declare(strict_types=1);

use craft\config\DbConfig;
use craft\db\mysql\Schema as MysqlSchema;
use craft\helpers\App;
use Illuminate\Support\Facades\Config;

it('configures the Yii connection for a MariaDB connection with Craft’s MySQL classes', function(): void {
    Config::set('database.connections.primary', ['driver' => 'mariadb', 'prefix' => 'craft_']);
    Config::set('database.default', 'primary');

    $config = App::dbConfig(new DbConfig());

    expect($config['driverName'])->toBe('mysql')
        ->and($config['schemaMap'])->toBe(['mysql' => ['class' => MysqlSchema::class]])
        ->and($config['tablePrefix'])->toBe('craft_');
});
