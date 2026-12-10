<?php

namespace Tests\Unit;

use App\Support\MapFeaturePayload;
use PHPUnit\Framework\TestCase;

class MapFeaturePayloadTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('SERIK_MAP_FEATURE_CAP');
        parent::tearDown();
    }

    public function test_default_cap_is_2500_at_city_zoom_and_above(): void
    {
        putenv('SERIK_MAP_FEATURE_CAP');

        $this->assertSame(2500, MapFeaturePayload::configuredCap());
        $this->assertSame(1200, MapFeaturePayload::limitForZoom(8));
        $this->assertSame(2500, MapFeaturePayload::limitForZoom(10));
        $this->assertSame(2500, MapFeaturePayload::limitForZoom(12));
        $this->assertSame(2500, MapFeaturePayload::limitForZoom(14));
    }

    public function test_cap_is_read_from_the_environment(): void
    {
        putenv('SERIK_MAP_FEATURE_CAP=4000');

        $this->assertSame(4000, MapFeaturePayload::configuredCap());
        $this->assertSame(1200, MapFeaturePayload::limitForZoom(8));
        $this->assertSame(2500, MapFeaturePayload::limitForZoom(10));
        $this->assertSame(4000, MapFeaturePayload::limitForZoom(12));
        $this->assertSame(4000, MapFeaturePayload::limitForZoom(16));
    }

    public function test_slim_drops_duplicate_coordinates_and_empty_image(): void
    {
        $before = [
            'id' => 1,
            'name' => '123 Main',
            'latitude' => 43.65321,
            'longitude' => -79.38321,
            'image' => '',
            'price' => 500000,
        ];
        $after = MapFeaturePayload::slim($before);

        $this->assertArrayNotHasKey('latitude', $after);
        $this->assertArrayNotHasKey('longitude', $after);
        $this->assertArrayNotHasKey('image', $after);
        $this->assertSame(500000, $after['price']);
        $this->assertLessThan(strlen(json_encode($before)), strlen(json_encode($after)));
    }

    public function test_slim_keeps_a_real_image_url(): void
    {
        $after = MapFeaturePayload::slim([
            'image' => 'https://serik.ca/storage/avatars/1.jpg',
            'latitude' => 1,
        ]);

        $this->assertSame('https://serik.ca/storage/avatars/1.jpg', $after['image']);
        $this->assertArrayNotHasKey('latitude', $after);
    }
}
