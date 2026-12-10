<?php

namespace Tests\Unit;

use App\Support\MapFeaturePayload;
use PHPUnit\Framework\TestCase;

class MapFeaturePayloadTest extends TestCase
{
    public function test_zoom_10_cap_is_smaller_than_the_previous_2500(): void
    {
        $this->assertSame(1200, MapFeaturePayload::limitForZoom(10));
        $this->assertSame(800, MapFeaturePayload::limitForZoom(8));
        $this->assertLessThan(2500, MapFeaturePayload::limitForZoom(10));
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
