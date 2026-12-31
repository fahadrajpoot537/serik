<?php

namespace App\Support;

use Botble\RealEstate\Models\Property;
use Theme\homzen\Supports\TrebPropertyHelper;

/**
 * TREB MlsStatus is the source of truth for listing state.
 * Local timestamps can match AMP while the stored status is still stale.
 */
final class AmpListingStatusSync
{
    public static function normalize(?string $status): string
    {
        return trim((string) $status);
    }

    public static function differs(?string $ampStatus, ?string $localStatus): bool
    {
        $amp = self::normalize($ampStatus);
        if ($amp === '') {
            return false;
        }

        return strcasecmp($amp, self::normalize($localStatus)) !== 0;
    }

    public static function cachedRecord(string $listingKey, ?array $local = null): array
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '' || ! class_exists(TrebPropertyHelper::class)) {
            return [];
        }

        try {
            $record = TrebPropertyHelper::resolveFactRecordForDetail($listingKey, $local);
        } catch (\Throwable) {
            return [];
        }

        return is_array($record) ? $record : [];
    }

    public static function cachedStatus(string $listingKey, ?array $local = null): string
    {
        $record = self::cachedRecord($listingKey, $local);

        return self::normalize($record['MlsStatus'] ?? null);
    }

    /**
     * Homepage-safe status overlay. Reads the stored AMP snapshot/cache only.
     * Never calls AMP and never fetches tax facts.
     *
     * @return array<string, mixed>
     */
    public static function storedRecord(string $listingKey): array
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '' || ! class_exists(TrebPropertyHelper::class)) {
            return [];
        }

        try {
            $record = TrebPropertyHelper::loadStoredAmpSnapshot($listingKey);
        } catch (\Throwable) {
            return [];
        }

        return is_array($record) ? $record : [];
    }

    /**
     * Overlay stored TREB status onto the in-memory model. Does not write MySQL
     * and does not call AMP. Used by homepage cards so a leased listing is not
     * labeled For Lease while the detail page already shows Leased.
     */
    public static function overlayStoredStatus(Property $property): bool
    {
        $listingKey = strtoupper(trim((string) ($property->external_id ?? '')));
        if ($listingKey === '') {
            return false;
        }

        $record = self::storedRecord($listingKey);
        $ampStatus = self::normalize($record['MlsStatus'] ?? null);

        if (! self::differs($ampStatus, $property->MlsStatus ?? null)) {
            return false;
        }

        $property->MlsStatus = $ampStatus;

        $transactionType = trim((string) ($record['TransactionType'] ?? ''));
        if ($transactionType !== '') {
            $property->TransactionType = $transactionType;
        }

        return true;
    }

    /**
     * Overlay a cached TREB status onto the in-memory model. Does not write MySQL.
     */
    public static function overlayCachedStatus(Property $property): bool
    {
        $listingKey = strtoupper(trim((string) ($property->external_id ?? '')));
        if ($listingKey === '') {
            return false;
        }

        $local = class_exists(TrebPropertyHelper::class)
            ? TrebPropertyHelper::dbRowToLocalArray($property)
            : null;
        $record = self::cachedRecord($listingKey, is_array($local) ? $local : null);
        $ampStatus = self::normalize($record['MlsStatus'] ?? null);

        if (! self::differs($ampStatus, $property->MlsStatus ?? null)) {
            return false;
        }

        $property->MlsStatus = $ampStatus;

        $closePrice = $record['ClosePrice'] ?? null;
        if (is_numeric($closePrice) && (float) $closePrice > 0) {
            $property->ClosePrice = $closePrice;
        }

        $transactionType = trim((string) ($record['TransactionType'] ?? ''));
        if ($transactionType !== '') {
            $property->TransactionType = $transactionType;
        }

        return true;
    }

    public static function hydrationSignature(Property $property): string
    {
        return (string) ($property->listing_modified_at ?: $property->updated_at ?: '0')
            . '|'
            . self::normalize($property->MlsStatus ?? null);
    }
}
