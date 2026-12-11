<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Intentionally a no-op.
 *
 * The first version of this migration deleted duplicate external_id rows and
 * added a unique index. Live still has those duplicates and only the non-unique
 * index idx_external_id. Running the delete would drop listing URLs.
 * Imports now update the keeper row without a unique index. Adding the index
 * is a separate step after the duplicates are redirected and removed.
 */
return new class extends Migration
{
    private function indexExists(string $index): bool
    {
        $rows = DB::select(
            'SHOW INDEX FROM re_properties WHERE Key_name = ?',
            [$index]
        );

        return ! empty($rows);
    }

    public function up(): void
    {
        // Do not delete rows and do not add re_properties_external_id_unique here.
    }

    public function down(): void
    {
        Schema::table('re_properties', function ($table) {
            if ($this->indexExists('re_properties_external_id_unique')) {
                $table->dropUnique('re_properties_external_id_unique');
            }
            if (! $this->indexExists('re_properties_external_id_index')) {
                $table->index('external_id', 're_properties_external_id_index');
            }
        });
    }
};
