<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Does not boot Laravel. The baseline scripts must stay read-only.
 */
class PerfBaselineScriptsTest extends TestCase
{
    public function test_page_timer_records_network_and_server_wait_separately(): void
    {
        $script = $this->script('baseline-pages.ps1');

        foreach (['time_namelookup', 'time_connect', 'time_appconnect', 'time_starttransfer', 'time_total', 'size_download'] as $field) {
            $this->assertStringContainsString($field, $script);
        }

        $this->assertStringContainsString('php_wait_s', $script);
        $this->assertStringContainsString('/favicon.ico', $script);
        $this->assertStringContainsString('/health/live', $script);
        $this->assertStringContainsString('-ResolveToLocalhost', $script);
        $this->assertStringContainsString('Samples must be 1, 2, or 3', $script);
        $this->assertStringNotContainsString('Set-Cookie', $script);
    }

    public function test_server_inventory_is_read_only_and_hides_secrets(): void
    {
        $script = $this->script('baseline-server.ps1');

        foreach (['maxInstances', 'activityTimeout', 'requestTimeout', 'opcache.enable', 'slow_query_log', 'time-taken'] as $needle) {
            $this->assertStringContainsString($needle, $script);
        }

        $this->assertStringContainsString('PASSWORD|SECRET|KEY|TOKEN|PRIVATE|AWS_', $script);
        $this->assertDoesNotMatchRegularExpression('/\b(DELETE FROM|INSERT INTO|DROP TABLE|ALTER TABLE|UPDATE\s+\w+\s+SET)\b/i', $script);
        $this->assertStringNotContainsString('C:\\php84\\php.exe -v', $script);
    }

    private function script(string $name): string
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'perf' . DIRECTORY_SEPARATOR . $name;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
