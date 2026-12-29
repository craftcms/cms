<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stores address coordinates as numbers, so address queries can filter and sort by distance with an index.
 *
 * The text columns are renamed to `latitude_old` and `longitude_old`, and their valid values are copied to new numeric
 * `latitude` and `longitude` columns in one statement. Values that aren’t numbers in range become `null`. The old columns
 * are dropped only if every value converted, so no coordinates are lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Each step checks what earlier steps left behind, so a run that was interrupted part way through, such as
        // on MySQL, which commits each schema change on its own, picks up where it stopped
        foreach (['latitude', 'longitude'] as $column) {
            if (! Schema::hasColumn(Table::ADDRESSES, "{$column}_old") && Schema::hasColumn(Table::ADDRESSES, $column) && ! $this->isNumeric($column)) {
                Schema::table(Table::ADDRESSES, fn (Blueprint $table) => $table->renameColumn($column, "{$column}_old"));
            }

            if (! Schema::hasColumn(Table::ADDRESSES, $column)) {
                Schema::table(Table::ADDRESSES, fn (Blueprint $table) => $table->double($column)->nullable());
            }
        }

        // Fresh installs and sites that already finished this migration have no old columns
        if (! Schema::hasColumn(Table::ADDRESSES, 'latitude_old')) {
            return;
        }

        DB::table(Table::ADDRESSES)
            ->where(fn (Builder $query) => $query->whereNotNull('latitude_old')->orWhereNotNull('longitude_old'))
            ->update([
                'latitude' => $this->coordinate('latitude_old', 90),
                'longitude' => $this->coordinate('longitude_old', 180),
            ]);

        if (! Schema::hasIndex(Table::ADDRESSES, ['latitude', 'longitude'])) {
            Schema::createIndex(Table::ADDRESSES, ['latitude', 'longitude']);
        }

        if (! $this->hasUnconvertedValues()) {
            Schema::table(Table::ADDRESSES, fn (Blueprint $table) => $table->dropColumn(['latitude_old', 'longitude_old']));
        }
    }

    private function isNumeric(string $column): bool
    {
        return in_array(strtolower(Schema::getColumnType(Table::ADDRESSES, $column)), ['double', 'float', 'real', 'float8', 'double precision'], true);
    }

    public function down(): void {}

    /**
     * Returns SQL for an old column’s value as a number, or `null` if it isn’t a number from `-$max` to `$max`.
     *
     * Each value is checked to be a decimal number before it’s cast, since a failed cast is an error on MySQL and
     * PostgreSQL. Numbers can have up to three significant digits before the decimal point there, so none can overflow a double.
     */
    private function coordinate(string $column, int $max): Expression
    {
        $grammar = DB::getQueryGrammar();
        $column = $grammar->wrap($column);
        $trimmed = "TRIM($column)";

        [$isNumber, $number] = match (DB::getDriverName()) {
            'pgsql' => [
                "$column ~ '^ *[-+]?(0*[0-9]{1,3}([.][0-9]*)?|[.][0-9]+) *$'",
                "CAST($trimmed AS DOUBLE PRECISION)",
            ],
            'sqlite' => [
                // SQLite has no regular expressions: allow only digits, one decimal point, and a leading sign.
                // Its casts never fail, so long numbers are left to the range check.
                "$trimmed NOT GLOB '*[^0-9.+-]*' AND $trimmed GLOB '*[0-9]*' AND ".
                "SUBSTR($trimmed, 2) NOT GLOB '*[+-]*' AND $trimmed NOT GLOB '*.*.*'",
                "CAST($trimmed AS REAL)",
            ],
            // MySQL and MariaDB convert numeric strings to doubles in arithmetic
            default => [
                "$column REGEXP '^ *[-+]?(0*[0-9]{1,3}([.][0-9]*)?|[.][0-9]+) *$'",
                "($trimmed + 0)",
            ],
        };

        // Nested CASE expressions make sure only numbers are cast
        return DB::raw("CASE WHEN $isNumber THEN CASE WHEN $number BETWEEN -$max AND $max THEN $number END END");
    }

    /**
     * Returns whether any old value that isn’t blank couldn’t be converted.
     */
    private function hasUnconvertedValues(): bool
    {
        return DB::table(Table::ADDRESSES)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNull('latitude')->whereRaw("TRIM(latitude_old) <> ''"))
                ->orWhere(fn (Builder $query) => $query->whereNull('longitude')->whereRaw("TRIM(longitude_old) <> ''")))
            ->exists();
    }
};
