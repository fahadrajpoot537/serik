<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('serik_census_profiles')) {
            Schema::create('serik_census_profiles', function (Blueprint $table) {
                $table->string('dguid', 64)->primary();
                $table->string('level', 8)->default('da');
                $table->longText('payload');
                $table->timestamp('fetched_at')->nullable();
            });
        }

        if (! Schema::hasTable('serik_census_points')) {
            Schema::create('serik_census_points', function (Blueprint $table) {
                $table->string('point_key', 64)->primary();
                $table->string('level', 8);
                $table->string('geo_id', 32)->nullable();
                $table->string('dguid', 64);
                $table->string('pruid', 8)->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->index('dguid');
            });
        }

        if (! Schema::hasTable('serik_census_geocodes')) {
            Schema::create('serik_census_geocodes', function (Blueprint $table) {
                $table->string('address_hash', 32)->primary();
                $table->decimal('lat', 10, 7);
                $table->decimal('lng', 10, 7);
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('serik_census_geocodes');
        Schema::dropIfExists('serik_census_points');
        Schema::dropIfExists('serik_census_profiles');
    }
};
