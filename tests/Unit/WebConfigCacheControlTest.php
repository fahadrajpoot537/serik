<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Does not boot Laravel. public/web.config must stay valid IIS config:
 * one Cache-Control add per path, and no nested storage locations.
 */
class WebConfigCacheControlTest extends TestCase
{
    public function test_cache_control_locations_are_unique_and_well_formed(): void
    {
        $xml = simplexml_load_string($this->webConfig());

        $this->assertInstanceOf(SimpleXMLElement::class, $xml);

        $paths = [];
        foreach ($xml->location as $location) {
            $path = (string) $location['path'];
            $paths[] = $path;

            $adds = $location->xpath('.//httpProtocol/customHeaders/add[@name="Cache-Control"]');
            $this->assertCount(1, $adds, $path);
            $this->assertSame('public, max-age=31536000, immutable', (string) $adds[0]['value']);

            $clientCache = $location->xpath('./system.webServer/staticContent/clientCache');
            $this->assertCount(1, $clientCache, $path);
            $this->assertSame('NoControl', (string) $clientCache[0]['cacheControlMode']);
        }

        $this->assertSame(
            ['themes', 'vendor', 'storage', 'css', 'js', 'fonts'],
            $paths
        );
        $this->assertNotContains('storage/fonts', $paths);
        $this->assertNotContains('storage/properties/treb-cache', $paths);

        $rootClientCache = $xml->xpath('/configuration/system.webServer/staticContent/clientCache');
        $this->assertCount(1, $rootClientCache);
        $this->assertSame('UseMaxAge', (string) $rootClientCache[0]['cacheControlMode']);
        $this->assertSame('365.00:00:00', (string) $rootClientCache[0]['cacheControlMaxAge']);

        $rootRemove = $xml->xpath('/configuration/system.webServer/httpProtocol/customHeaders/remove[@name="Cache-Control"]');
        $this->assertCount(1, $rootRemove);

        $webp = $xml->xpath('/configuration/system.webServer/staticContent/mimeMap[@fileExtension=".webp"]');
        $this->assertCount(1, $webp);
        $this->assertSame('image/webp', (string) $webp[0]['mimeType']);
    }

    public function test_rewrite_and_security_headers_are_unchanged(): void
    {
        $xml = simplexml_load_string($this->webConfig());
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);

        $rules = [];
        foreach ($xml->xpath('/configuration/system.webServer/rewrite/rules/rule') as $rule) {
            $rules[] = (string) $rule['name'];
        }

        $this->assertSame([
            'Canonical WWW to non-WWW HTTPS',
            'Canonical HTTP to HTTPS',
            'Block Sensitive Public Prefix',
            'Redirect Public Prefix To Clean URL',
            'Redirect Public Prefix Path To Clean URL',
            'Laravel Homepage',
            'Imported Rule 1',
            'TREB images through Laravel',
            'Imported Rule 2',
        ], $rules);

        $compression = $xml->xpath('/configuration/system.webServer/urlCompression')[0];
        $this->assertSame('true', (string) $compression['doStaticCompression']);
        $this->assertSame('true', (string) $compression['doDynamicCompression']);

        $this->assertSame([], $xml->xpath('//scheme'));
        $this->assertSame([], $xml->xpath('//serverRuntime'));
        $this->assertStringNotContainsString('brotli.dll', $this->webConfig());

        $dynamic = [];
        foreach ($xml->xpath('/configuration/system.webServer/httpCompression/dynamicTypes/add') as $type) {
            $dynamic[(string) $type['mimeType']] = (string) $type['enabled'];
        }
        $this->assertSame([
            'text/html' => 'true',
            'text/plain' => 'true',
            'text/css' => 'true',
            'application/javascript' => 'true',
            'application/json' => 'true',
            'application/xml' => 'true',
            'image/svg+xml' => 'true',
            '*/*' => 'false',
        ], $dynamic);
        $this->assertSame([], $xml->xpath('/configuration/system.webServer/httpCompression/staticTypes/add'));

        $headers = [];
        foreach ($xml->xpath('/configuration/system.webServer/httpProtocol/customHeaders/add') as $header) {
            $headers[(string) $header['name']] = (string) $header['value'];
        }

        $this->assertSame('max-age=31536000; includeSubDomains', $headers['Strict-Transport-Security']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        $this->assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
        $this->assertArrayNotHasKey('Cache-Control', $headers);
    }

    private function webConfig(): string
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'web.config';
        $contents = file_get_contents($path);
        $this->assertIsString($contents);

        return $contents;
    }
}
