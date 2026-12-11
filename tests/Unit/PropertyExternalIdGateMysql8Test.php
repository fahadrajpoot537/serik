<?php

namespace Tests\Unit;

use App\Support\PropertyExternalIdGate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * GET_LOCK on MySQL 8.0. sqlite never runs that branch.
 * This connects only to 127.0.0.1:3307 / serik_gate_test.
 */
class PropertyExternalIdGateMysql8Test extends TestCase
{
    private const HOST = '127.0.0.1';

    private const PORT = 3307;

    private const DATABASE = 'serik_gate_test';

    private const USER = 'root';

    private const PASSWORD = 'serik_gate_test';

    private ?string $previousConnection = null;

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            try {
                DB::setDefaultConnection($this->previousConnection);
            } catch (Throwable) {
            }
        }

        parent::tearDown();
    }

    public function test_get_lock_on_mysql_8_updates_the_existing_row(): void
    {
        if (self::DATABASE === 'serik_DB') {
            $this->fail('Refusing to run the import-gate test against serik_DB.');
        }

        $this->requireMysql8();

        $this->previousConnection = DB::getDefaultConnection();
        config([
            'database.connections.mysql8_gate' => $this->connectionConfig(self::DATABASE),
            'database.connections.mysql8_holder' => $this->connectionConfig(self::DATABASE),
            'serik.property_external_id_lock_seconds' => 1,
        ]);
        DB::purge('mysql8_gate');
        DB::purge('mysql8_holder');
        DB::setDefaultConnection('mysql8_gate');

        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertMatchesRegularExpression('/^8\./', $version);
        $this->assertStringNotContainsString('MariaDB', $version);

        Schema::dropIfExists('re_properties');
        Schema::create('re_properties', function (Blueprint $table): void {
            $table->id();
            $table->string('external_id', 64)->index('idx_external_id');
            $table->string('name')->nullable();
            $table->decimal('price', 15, 2)->nullable();
            $table->double('latitude')->default(0);
            $table->double('longitude')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        $indexes = collect(DB::select('SHOW INDEX FROM re_properties WHERE Column_name = ?', ['external_id']));
        $this->assertTrue($indexes->isNotEmpty());
        $this->assertTrue($indexes->every(fn (object $index): bool => (int) $index->Non_unique === 1));

        $this->assertTrue(PropertyExternalIdGate::usesDatabaseLock());

        $name = PropertyExternalIdGate::lockName('W100');
        $holder = DB::connection('mysql8_holder');
        $acquired = $holder->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name]);
        $this->assertSame(1, (int) $acquired->acquired);

        try {
            PropertyExternalIdGate::lock('W100');
            $this->fail('A second connection should time out while GET_LOCK is held.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Timed out waiting to write listing W100', $e->getMessage());
        } finally {
            $holder->selectOne('SELECT RELEASE_LOCK(?)', [$name]);
        }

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

        $released = DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$name]);
        $this->assertSame(1, (int) $released->free);

        Schema::dropIfExists('re_properties');
    }

    private function requireMysql8(): void
    {
        try {
            $pdo = new PDO(
                'mysql:host=' . self::HOST . ';port=' . self::PORT . ';dbname=' . self::DATABASE,
                self::USER,
                self::PASSWORD,
                [PDO::ATTR_TIMEOUT => 3]
            );
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        } catch (Throwable $e) {
            $this->markTestSkipped(
                'MySQL 8.0 is not accepting connections on 127.0.0.1:3307 database serik_gate_test. '
                . 'Start it with: docker run --name serik-mysql8-gate -e MYSQL_ROOT_PASSWORD=serik_gate_test -e MYSQL_DATABASE=serik_gate_test -p 127.0.0.1:3307:3306 mysql:8.0.46 '
                . 'Then: php vendor/phpunit/phpunit/phpunit tests/Unit/PropertyExternalIdGateMysql8Test.php '
                . '(' . $e->getMessage() . ')'
            );
        }

        $this->assertMatchesRegularExpression('/^8\./', $version);
        $this->assertStringNotContainsString('MariaDB', $version);
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionConfig(string $database): array
    {
        return [
            'driver' => 'mysql',
            'host' => self::HOST,
            'port' => (string) self::PORT,
            'database' => $database,
            'username' => self::USER,
            'password' => self::PASSWORD,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ];
    }
}
