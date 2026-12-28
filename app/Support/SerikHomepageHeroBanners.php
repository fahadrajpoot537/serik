<?php

namespace App\Support;

/**
 * Homepage hero slides from public/Serik.ca websites Banners.
 */
final class SerikHomepageHeroBanners
{
    private const FOLDER = 'Serik.ca websites Banners';

    /** @var list<string> */
    private const FILES = [
        'BannersArtboard 1.webp',
        'BannersArtboard 2.webp',
        'BannersArtboard 3.webp',
        'BannersArtboard 4.webp',
    ];

    /**
     * @return list<string>
     */
    public static function urls(): array
    {
        $urls = [];

        foreach (self::FILES as $file) {
            $relative = self::FOLDER . '/' . $file;
            if (! is_file(public_path($relative))) {
                return [];
            }

            $encoded = implode('/', array_map('rawurlencode', explode('/', $relative)));
            $urls[] = asset($encoded);
        }

        return $urls;
    }
}
