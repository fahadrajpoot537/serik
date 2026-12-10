<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexed copies of amp_snapshot City and CityRegion.
 *
 * MySQL 8.0 (live): VIRTUAL generated columns do not rebuild the table.
 * The secondary indexes are created with ALGORITHM=INPLACE, LOCK=NONE so
 * inserts and updates continue during the index build. JSON_VALID skips
 * invalid JSON instead of failing the ALTER. LEFT() keeps a long City
 * inside the VARCHAR.
 *
 * MariaDB (local XAMPP only): PERSISTENT columns. That path rewrites the
 * table. Do not use it as the live timing.
 *
 * Measured on MySQL 8.0.40 (scratch server, not live), 637,999 rows of
 * 3,606-byte JSON, innodb_buffer_pool_size 512M:
 *   VIRTUAL columns: 3.8s then 0.1s
 *   two INPLACE indexes: 151s + 229s
 *   concurrent inserts during the index build stayed under 1s (max 0.83s)
 *   rollback: 0.3s
 * Live is MySQL 8.0.46 with 319,665 amp_snapshot rows (about half the test).
 * Index time scales with row count, so expect about 3.2 minutes there
 * (about 190s of index builds plus a few seconds for the virtual columns).
 * A larger live buffer pool can be faster. Rollback stays under a second.
 *
 * Rollback: php artisan migrate:rollback --step=1
 * That drops the two indexes, then the two generated columns, online on MySQL 8.
 * Recycle the IIS app pool after migrate and after rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meta_boxes')) {
            return;
        }

        $this->addGeneratedColumn('amp_city', '$.City', 80);
        $this->addGeneratedColumn('amp_region', '$.CityRegion', 120);

        $this->addOnlineIndex(
            'mb_amp_city_ref_idx',
            '`meta_key`, `reference_type`, `amp_city`, `reference_id`'
        );
        $this->addOnlineIndex(
            'mb_amp_region_city_idx',
            '`meta_key`, `reference_type`, `amp_region`, `amp_city`, `reference_id`'
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('meta_boxes')) {
            return;
        }

        $this->dropOnlineIndex('mb_amp_region_city_idx');
        $this->dropOnlineIndex('mb_amp_city_ref_idx');
        $this->dropOnlineColumn('amp_region');
        $this->dropOnlineColumn('amp_city');
    }

    private function addGeneratedColumn(string $column, string $path, int $length): void
    {
        if (Schema::hasColumn('meta_boxes', $column)) {
            return;
        }

        $expr = $this->generatedExpression($path, $length);
        if ($this->isMariaDb()) {
            DB::statement(
                "ALTER TABLE meta_boxes ADD COLUMN {$column} VARCHAR({$length}) "
                . "GENERATED ALWAYS AS ({$expr}) PERSISTENT"
            );

            return;
        }

        DB::statement(
            "ALTER TABLE meta_boxes ADD COLUMN {$column} VARCHAR({$length}) "
            . "GENERATED ALWAYS AS ({$expr}) VIRTUAL, ALGORITHM=INPLACE, LOCK=NONE"
        );
    }

    private function addOnlineIndex(string $name, string $columns): void
    {
        if ($this->indexExists($name)) {
            return;
        }

        $online = $this->isMariaDb() ? '' : ', ALGORITHM=INPLACE, LOCK=NONE';
        DB::statement("ALTER TABLE meta_boxes ADD INDEX {$name} ({$columns}){$online}");
    }

    private function dropOnlineIndex(string $name): void
    {
        if (! $this->indexExists($name)) {
            return;
        }

        $online = $this->isMariaDb() ? '' : ', ALGORITHM=INPLACE, LOCK=NONE';
        DB::statement("ALTER TABLE meta_boxes DROP INDEX {$name}{$online}");
    }

    private function dropOnlineColumn(string $column): void
    {
        if (! Schema::hasColumn('meta_boxes', $column)) {
            return;
        }

        $online = $this->isMariaDb() ? '' : ', ALGORITHM=INPLACE, LOCK=NONE';
        DB::statement("ALTER TABLE meta_boxes DROP COLUMN {$column}{$online}");
    }

    private function generatedExpression(string $path, int $length): string
    {
        $path = str_replace("'", '', $path);

        return "CASE WHEN JSON_VALID(meta_value) AND meta_key = 'amp_snapshot' "
            . "THEN LEFT(JSON_UNQUOTE(JSON_EXTRACT(meta_value, '" . $path . "')), " . $length . ') '
            . 'ELSE NULL END';
    }

    private function isMariaDb(): bool
    {
        $version = strtolower((string) Schema::getConnection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION));

        return str_contains($version, 'mariadb');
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
