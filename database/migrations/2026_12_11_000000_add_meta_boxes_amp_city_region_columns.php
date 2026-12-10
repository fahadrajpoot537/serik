<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexed copies of amp_snapshot City and CityRegion.
 * JSON_EXTRACT on this column was a full scan (Ontario district pages and
 * community-index). Rollback: php artisan migrate:rollback --step=1
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meta_boxes')) {
            return;
        }

        $stored = $this->storedKeyword();

        if (! Schema::hasColumn('meta_boxes', 'amp_city')) {
            DB::statement(
                'ALTER TABLE meta_boxes ADD COLUMN amp_city VARCHAR(80) GENERATED ALWAYS AS ('
                . "CASE WHEN meta_key = 'amp_snapshot' THEN JSON_UNQUOTE(JSON_EXTRACT(meta_value, '$.City')) ELSE NULL END"
                . ') ' . $stored
            );
        }

        if (! Schema::hasColumn('meta_boxes', 'amp_region')) {
            DB::statement(
                'ALTER TABLE meta_boxes ADD COLUMN amp_region VARCHAR(120) GENERATED ALWAYS AS ('
                . "CASE WHEN meta_key = 'amp_snapshot' THEN JSON_UNQUOTE(JSON_EXTRACT(meta_value, '$.CityRegion')) ELSE NULL END"
                . ') ' . $stored
            );
        }

        Schema::table('meta_boxes', function (Blueprint $table): void {
            if (! $this->indexExists('mb_amp_city_ref_idx')) {
                $table->index(['meta_key', 'reference_type', 'amp_city', 'reference_id'], 'mb_amp_city_ref_idx');
            }
            if (! $this->indexExists('mb_amp_region_city_idx')) {
                $table->index(['meta_key', 'reference_type', 'amp_region', 'amp_city', 'reference_id'], 'mb_amp_region_city_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('meta_boxes')) {
            return;
        }

        Schema::table('meta_boxes', function (Blueprint $table): void {
            if ($this->indexExists('mb_amp_city_ref_idx')) {
                $table->dropIndex('mb_amp_city_ref_idx');
            }
            if ($this->indexExists('mb_amp_region_city_idx')) {
                $table->dropIndex('mb_amp_region_city_idx');
            }
        });

        if (Schema::hasColumn('meta_boxes', 'amp_region')) {
            Schema::table('meta_boxes', function (Blueprint $table): void {
                $table->dropColumn('amp_region');
            });
        }
        if (Schema::hasColumn('meta_boxes', 'amp_city')) {
            Schema::table('meta_boxes', function (Blueprint $table): void {
                $table->dropColumn('amp_city');
            });
        }
    }

    private function storedKeyword(): string
    {
        $version = (string) Schema::getConnection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);

        return str_contains(strtolower($version), 'mariadb') ? 'PERSISTENT' : 'STORED';
    }

    private function indexExists(string $name): bool
    {
        try {
            $database = Schema::getConnection()->getDatabaseName();
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM information_schema.statistics
                 WHERE table_schema = ? AND table_name = ? AND index_name = ?
                 LIMIT 1',
                [$database, 'meta_boxes', $name]
            );

            return $row !== null;
        } catch (\Throwable) {
            return false;
        }
    }
};
