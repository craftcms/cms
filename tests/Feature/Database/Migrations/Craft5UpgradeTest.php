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

it('sets minimum authors before the workflow schema exists', function (bool $retry): void {
    $config = app(ProjectConfig::class);
    $config->muteEvents = true;
    $minimums = [];
    foreach ([0 => 0, 3 => 1, 4 => $retry ? 2 : 1] as $max => $min) {
        $settings = ['maxAuthors' => $max];
        if ($retry && $max === 4) {
            $settings['minAuthors'] = 2;
        }
        $section = Section::factory()->make($settings);
        $section->save();
        $minimums[$section->uid] = $min;
        $config->set("sections.$section->uid", $settings);
    }
    $config->muteEvents = false;
    Schema::table(Table::SECTIONS, function (Blueprint $table) use ($retry): void {
        $table->dropForeign(['workflowId']);
        $table->dropColumn('workflowId');
        if (! $retry) {
            $table->dropColumn('minAuthors');
        }
    });

    foreach (glob(dirname(__DIR__, 4).'/src/Database/Migrations/2026_04_01_*min_authors*.php') as $file) {
        (require $file)->up();
    }

    foreach ($minimums as $uid => $expected) {
        expect(DB::table(Table::SECTIONS)->where('uid', $uid)->value('minAuthors'))->toBe($expected)
            ->and($config->get("sections.$uid.minAuthors"))->toBe($expected);
    }
})->with(['first attempt' => false, 'retry after adding the column' => true]);

it('keeps malformed announcement text readable alongside translated text', function (string $heading, string $body, string $title, string $message): void {
    Schema::create('announcements', function (Blueprint $table): void {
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
    'escaped notification exceeds 64 KiB' => ['News', 't9n:'.str_repeat('\\', 20000), 'News', 't9n:'.str_repeat('\\', 20000)],
]);
