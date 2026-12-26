<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('sets minimum authors before the workflow schema exists', function () {
    $config = app(ProjectConfig::class);
    $config->muteEvents = true;
    $minimums = [];
    foreach ([0 => 0, 3 => 1] as $max => $min) {
        $section = Section::factory()->make(['maxAuthors' => $max]);
        $section->save();
        $minimums[$section->uid] = $min;
        $config->set("sections.$section->uid", ['maxAuthors' => $max]);
    }
    $config->muteEvents = false;
    Schema::table(Table::SECTIONS, function (Blueprint $table) {
        $table->dropForeign(['workflowId']);
        $table->dropColumn(['workflowId', 'minAuthors']);
    });

    foreach (glob(dirname(__DIR__, 4).'/src/Database/Migrations/2026_04_01_*min_authors*.php') as $file) {
        (require $file)->up();
    }

    foreach ($minimums as $uid => $expected) {
        expect(DB::table(Table::SECTIONS)->where('uid', $uid)->value('minAuthors'))->toBe($expected)
            ->and($config->get("sections.$uid.minAuthors"))->toBe($expected);
    }
});

it('keeps malformed announcement text readable alongside translated text', function (string $heading, string $body, string $title, string $message) {
    Schema::create('announcements', function (Blueprint $table) {
        $table->id();
        $table->integer('userId');
        $table->integer('pluginId')->nullable();
        $table->string('heading');
        $table->text('body');
        $table->boolean('unread');
        $table->timestamp('dateRead')->nullable();
        $table->timestamp('dateCreated');
    });
    DB::table('announcements')->insert([
        'userId' => 1,
        'heading' => $heading,
        'body' => $body,
        'unread' => true,
        'dateCreated' => now(),
    ]);

    foreach (glob(dirname(__DIR__, 4).'/src/Database/Migrations/2026_09_01_*announcement*.php') as $file) {
        (require $file)->up();
    }

    $data = Json::decode(DB::table('notifications')->sole()->data);
    expect(I18N::translate($data['title']))->toBe($title)
        ->and(I18N::translate($data['message']))->toBe($message);
})->with([
    'malformed heading' => ['t9n:'.str_repeat('[', 251), 't9n:["app","Hello {name}",{"name":"Sam"}]', 't9n:'.str_repeat('[', 251), 'Hello Sam'],
    'malformed body' => ['News', 't9n:broken', 'News', 't9n:broken'],
]);
