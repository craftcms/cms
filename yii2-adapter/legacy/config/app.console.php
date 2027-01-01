<?php

use craft\console\Application;
use craft\console\ErrorHandler;
use craft\console\Request;
use craft\console\User;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use yii\console\Controller;

return [
    'class' => Application::class,
    'bootstrap' => [
        'queue',
    ],
    'components' => [
        'dumper' => function (): CliDumper {
            $dumper = new CliDumper();
            $dumper->setColors(Craft::$app->controller instanceof Controller && Craft::$app->controller->isColorEnabled());
            return $dumper;
        },
        'errorHandler' => [
            'class' => ErrorHandler::class,
            // Yii2ServiceProvider defines YII_ENV_TEST, which would otherwise make uncaught exceptions exit with status 0
            'silentExitOnException' => false,
        ],
        'request' => [
            'class' => Request::class,
            'isConsoleRequest' => true,
        ],
        'user' => [
            'class' => User::class,
        ],
    ],
    'controllerNamespace' => 'craft\\console\\controllers',
];
