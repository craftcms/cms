<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn(Table::SECTIONS, 'minAuthors')) {
            Schema::table(Table::SECTIONS, function (Blueprint $table): void {
                $table->unsignedSmallInteger('minAuthors')->default(1)->after('enableVersioning');
            });
        }

        DB::table(Table::SECTIONS)
            ->where('maxAuthors', 0)
            ->where('minAuthors', 1)
            ->update(['minAuthors' => 0]);

        $this->changeProjectConfig(function (ProjectConfig $config): void {
            $minimums = DB::table(Table::SECTIONS)->pluck('minAuthors', 'uid');
            $muteEvents = $config->muteEvents;
            $config->muteEvents = true;
            try {
                foreach ($config->get(ProjectConfig::PATH_SECTIONS) ?? [] as $uid => $section) {
                    if (! isset($section['minAuthors']) && isset($minimums[$uid])) {
                        $config->set("sections.$uid.minAuthors", $minimums[$uid]);
                    }
                }
            } finally {
                $config->muteEvents = $muteEvents;
            }
        });
    }
};
