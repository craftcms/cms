<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('plugin-web', fn (): string => 'web')->name('plugin.web');
