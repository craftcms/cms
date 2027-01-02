<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/bootstrap-plugin', fn (): array => ['plugin' => 'bootstrap-plugin'])->name('bootstrap-plugin.index');
