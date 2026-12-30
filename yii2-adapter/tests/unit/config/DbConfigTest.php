<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\config;

use Codeception\Test\Unit;
use craft\config\DbConfig;
use craft\db\Connection;

/**
 * Unit tests for DbConfig
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.2.1
 */
class DbConfigTest extends Unit
{
    /**
     * Test DbConfig::dsn()
     */
    public function testDsn(): void
    {
        $config = DbConfig::create()
            ->driver(Connection::DRIVER_MYSQL)
            ->unixSocket('/foo/bar/mysql.sock')
            ->database('db');
        $this->assertSame("mysql:unix_socket=/foo/bar/mysql.sock;dbname=db", $config->dsn);

        $config = DbConfig::create()
            ->driver(Connection::DRIVER_MYSQL)
            ->server('127.0.0.1')
            ->database('db');
        $this->assertSame("mysql:host=127.0.0.1;dbname=db;port=3306", $config->dsn);

        $config = DbConfig::create()
            ->driver(Connection::DRIVER_PGSQL)
            ->server('127.0.0.1')
            ->database('db');
        $this->assertSame("pgsql:host=127.0.0.1;dbname=db;port=5432", $config->dsn);

        $config = DbConfig::create()
            ->dsn("pgsql:host=127.0.0.1;dbname=db;port=5432")
            ->database('db2');
        $this->assertSame("pgsql:host=127.0.0.1;dbname=db2;port=5432", $config->dsn);
        $this->assertSame('pgsql', $config->driver);
        $this->assertSame('127.0.0.1', $config->server);
        $this->assertSame('db2', $config->database);
        $this->assertSame(5432, $config->port);

        $config = DbConfig::create()
            ->url('mysql://127.0.0.1/db');
        $this->assertSame('mysql:host=127.0.0.1;dbname=db', $config->dsn);

        $config = DbConfig::create()
            ->url('pgsql://127.0.0.1:5432/db')
            ->database('db2');
        $this->assertSame('db2', $config->database);
        $this->assertSame("pgsql:host=127.0.0.1;dbname=db2;port=5432", $config->dsn);

        $config = new DbConfig([
            'dsn' => 'mysql:host=127.0.0.1;dbname=db',
        ]);
        $this->assertSame('mysql', $config->driver);
        $this->assertSame('127.0.0.1', $config->server);
        $this->assertSame('db', $config->database);
        $this->assertSame('utf8mb4', $config->getCharset());
    }
}
