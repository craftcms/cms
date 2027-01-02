<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('plugin-cp', fn (): string => 'cp')->name('plugin.cp');
Route::get('plugin-cp-restricted', fn (): string => 'restricted cp')->middleware('can:testPluginPermission');
