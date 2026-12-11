<?php

namespace Tests\Unit;

use App\Support\PropertyExternalIdGate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PropertyExternalIdGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('re_properties');
        Schema::create('re_properties', function (Blueprint $table): void {
            $table->id();
            $table->string('external_id', 64)->index();
            $table->string('name')->nullable();
            $table->decimal('price', 15, 2)->nullable();
            $table->double('latitude')->default(0);
            $table->double('longitude')->default(0);
            $table->timestamp('updated_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('re_properties');
        parent::tearDown();
    }

    public function test_a_second_write_updates_the_row_when_external_id_is_not_unique(): void
    {
        $this->assertFalse(PropertyExternalIdGate::usesDatabaseLock());

        $id = PropertyExternalIdGate::updateOrInsert('w100', [
            'name' => 'First',
            'price' => 100,
            'latitude' => 43.6,
            'longitude' => -79.4,
            'updated_at' => '2026-01-01 00:00:00',
        ], [
            'name' => 'First',
            'price' => 100,
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $again = PropertyExternalIdGate::updateOrInsert('W100', [
            'name' => 'Replacement insert',
            'price' => 1,
            'latitude' => 0,
            'longitude' => 0,
            'updated_at' => '2026-06-01 00:00:00',
        ], [
            'name' => 'Updated',
            'price' => 250,
            'updated_at' => '2026-06-01 00:00:00',
        ]);

        $this->assertSame($id, $again);
        $this->assertSame(1, DB::table('re_properties')->count());

        $row = DB::table('re_properties')->where('id', $id)->first();
        $this->assertSame('Updated', $row->name);
        $this->assertEquals(250, (float) $row->price);
        $this->assertEquals(43.6, (float) $row->latitude);
    }

    public function test_duplicates_stay_and_only_the_keeper_is_updated(): void
    {
        DB::table('re_properties')->insert([
            [
                'external_id' => 'W200',
                'name' => 'Geocoded',
                'price' => 10,
                'latitude' => 43.7,
                'longitude' => -79.4,
                'updated_at' => '2026-01-01 00:00:00',
            ],
            [
                'external_id' => 'W200',
                'name' => 'Copy',
                'price' => 10,
                'latitude' => 0,
                'longitude' => 0,
                'updated_at' => '2026-08-01 00:00:00',
            ],
        ]);

        $keeper = PropertyExternalIdGate::keeperId('w200');
        $this->assertSame(
            (int) DB::table('re_properties')->where('name', 'Geocoded')->value('id'),
            $keeper
        );

        PropertyExternalIdGate::updateOrInsert('W200', [
            'name' => 'Should not insert',
            'price' => 1,
            'latitude' => 0,
            'longitude' => 0,
            'updated_at' => '2026-09-01 00:00:00',
        ], [
            'name' => 'Geocoded updated',
            'price' => 99,
            'updated_at' => '2026-09-01 00:00:00',
        ]);

        $this->assertSame(2, DB::table('re_properties')->where('external_id', 'W200')->count());
        $this->assertSame('Geocoded updated', DB::table('re_properties')->where('id', $keeper)->value('name'));

        $copy = DB::table('re_properties')->where('external_id', 'W200')->where('id', '!=', $keeper)->first();
        $this->assertSame('Copy', $copy->name);
        $this->assertEquals(10, (float) $copy->price);
    }

    public function test_a_second_writer_does_not_insert_while_the_listing_lock_is_held(): void
    {
        PropertyExternalIdGate::lock('W300');
        $blocked = false;

        try {
            PropertyExternalIdGate::updateOrInsert('W300', [
                'name' => 'Racer',
                'price' => 1,
                'updated_at' => '2026-01-01 00:00:00',
            ], [
                'name' => 'Racer',
                'price' => 1,
            ]);
        } catch (RuntimeException) {
            $blocked = true;
        } finally {
            PropertyExternalIdGate::unlock('W300');
        }

        $this->assertTrue($blocked);
        $this->assertSame(0, DB::table('re_properties')->count());

        $id = PropertyExternalIdGate::updateOrInsert('W300', [
            'name' => 'Only row',
            'price' => 5,
            'latitude' => 43.1,
            'updated_at' => '2026-01-01 00:00:00',
        ], [
            'name' => 'Only row',
            'price' => 5,
        ]);

        $this->assertSame(1, DB::table('re_properties')->count());
        $this->assertSame($id, (int) DB::table('re_properties')->where('external_id', 'W300')->value('id'));
    }
}
