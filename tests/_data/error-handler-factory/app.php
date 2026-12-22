<?php

use craft\web\ErrorHandler;

return [
    'components' => [
        'errorHandler' => static fn (): ErrorHandler => new ErrorHandler(['errorAction' => 'custom/error']),
    ],
];
