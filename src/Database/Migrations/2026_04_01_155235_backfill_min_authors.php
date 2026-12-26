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
        if (Schema::hasColumn(Table::SECTIONS, 'minAuthors')) {
            return;
        }

        Schema::table(Table::SECTIONS, function (Blueprint $table): void {
            $table->unsignedSmallInteger('minAuthors')->default(1)->after('enableVersioning');
        });

        DB::table(Table::SECTIONS)->where('maxAuthors', 0)->update(['minAuthors' => 0]);

        $this->changeProjectConfig(function (ProjectConfig $config): void {
            $muteEvents = $config->muteEvents;
            $config->muteEvents = true;
            try {
                foreach ($config->get(ProjectConfig::PATH_SECTIONS) ?? [] as $uid => $section) {
                    $config->set("sections.$uid.minAuthors", ($section['maxAuthors'] ?? null) === 0 ? 0 : 1);
                }
            } finally {
                $config->muteEvents = $muteEvents;
            }
        });
    }
};
