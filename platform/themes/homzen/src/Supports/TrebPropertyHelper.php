<?php

namespace Theme\homzen\Supports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TrebPropertyHelper
{
    /**
     * On web page renders, only use cached TREB data — never block on remote AMP calls.
     */
    public static function shouldSkipRemoteAmpFetch(): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }

        return self::requestSkipsRemoteAmp(request());
    }

    public static function requestSkipsRemoteAmp($request): bool
    {
        if ($request === null) {
            return false;
        }

        // These two tabs must return local/cache data. AMP runs on the low queue.
        if ($request->is('api/v1/listing-history/*') || $request->is('api/v1/price-changes/*')) {
            return true;
        }

        if ($request->is('api/*')) {
            return false;
        }

        // Image proxy must reach AMP/CDN server-side (browsers get 403 on direct CDN).
        if ($request->is('storage/properties/treb/*')) {
            return false;
        }

        if ($request->boolean('warm_treb') || $request->boolean('refresh_treb')) {
            return false;
        }

        return true;
    }

    /**
     * Human-friendly relative "Listed" label instead of an exact date.
     * Returns e.g. "Listed today", "Listed 1 day ago", "Listed this week",
     * "Listed this month", or "Listed in May 2025" for older listings.
     *
     * @param  \Carbon\Carbon|\DateTimeInterface|string|null  $date
     */
    public static function relativeListedLabel($date, string $prefix = 'Listed'): string
    {
        if (empty($date)) {
            return '';
        }

        try {
            $listed = \Carbon\Carbon::parse($date)->startOfDay();
        } catch (\Throwable) {
            return '';
        }

        // Guard against obviously invalid dates coming from legacy rows.
        $year = (int) $listed->format('Y');
        if ($year < 2000 || $year > ((int) date('Y') + 1)) {
            return '';
        }

        $now = \Carbon\Carbon::now()->startOfDay();
        // Absolute calendar-day gap (listed in the past → positive).
        $days = (int) $listed->diffInDays($now);
        if ($listed->greaterThan($now)) {
            $days = 0;
        }

        if ($days === 0) {
            return trim($prefix . ' today');
        }

        if ($days === 1) {
            return trim($prefix . ' 1 day ago');
        }

        if ($days <= 6) {
            return trim($prefix . ' ' . $days . ' days ago');
        }

        if ($days <= 13) {
            return trim($prefix . ' this week');
        }

        if ($listed->isSameMonth($now) && $listed->isSameYear($now)) {
            return trim($prefix . ' this month');
        }

        // Older than this month: e.g. "Listed in May 2025".
        return trim($prefix . ' in ' . $listed->format('F Y'));
    }

    /**
     * Allow a single AMP fetch on property detail pages (not map index).
     */
    public static function shouldAllowPropertyDetailAmpFetch(): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }

        // Property pages should render from cached/local data only.
        // Live AMP calls here significantly hurt page speed and Time to Interactive.
        return false;
    }

    /**
     * Whether remote AMP calls are allowed for the current request.
     */
    public static function canFetchRemoteAmp(): bool
    {
        if (app()->bound('serik.live_treb_fallback') && app('serik.live_treb_fallback')) {
            return true;
        }

        return ! self::shouldSkipRemoteAmpFetch() || self::shouldAllowPropertyDetailAmpFetch();
    }

    public static function isPropertyDetailPageFetch(): bool
    {
        return self::shouldAllowPropertyDetailAmpFetch() && self::shouldSkipRemoteAmpFetch();
    }

    public static function streetSuffixWords(): array
    {
        return [
            'street', 'st', 'road', 'rd', 'avenue', 'ave', 'boulevard', 'blvd',
            'drive', 'dr', 'court', 'ct', 'lane', 'ln', 'way', 'crescent', 'cres',
            'circle', 'cir', 'place', 'pl', 'terrace', 'ter', 'trail', 'trl',
            'parkway', 'pkwy', 'highway', 'hwy', 'grove', 'gate', 'gardens',
            'square', 'sq', 'close', 'mews', 'row', 'path', 'passage',
        ];
    }

    public static function isStreetSuffixWord(?string $word): bool
    {
        return in_array(strtolower(trim((string) $word)), self::streetSuffixWords(), true);
    }

    public static function isUnitToken(?string $token): bool
    {
        $token = trim((string) $token);
        if ($token === '' || self::isStreetSuffixWord($token)) {
            return false;
        }

        // Condo/townhouse units: 805, C7, C-7, A4, PH1, TH12
        return (bool) preg_match('/^(?:[A-Za-z]{1,3}-?\d+[A-Za-z]?|\d{1,5}[A-Za-z]?|PH\d+|TH\d+)$/i', $token);
    }

    public static function formatUnitLabel(?string $unit): string
    {
        $unit = trim((string) $unit);
        if ($unit === '' || self::isStreetSuffixWord($unit)) {
            return '';
        }

        if (preg_match('/^([A-Za-z])-?(\d+)$/', $unit, $matches)) {
            return strtoupper($matches[1]) . '-' . $matches[2];
        }

        return $unit;
    }

    public static function formatDisplayAddress(array $record): string
    {
        $record = self::enrichRecordAddress($record);
        $unit = self::formatUnitLabel($record['UnitNumber'] ?? null);
        $street = self::formatStreetLine($record);

        if ($unit !== '' && $street !== '') {
            return $unit . ' - ' . $street;
        }

        if ($street !== '') {
            return $street;
        }

        $unparsed = (string) ($record['UnparsedAddress'] ?? '');

        return $unparsed !== ''
            ? self::guessDisplayAddressFromUnparsed($unparsed)
            : '';
    }

    public static function guessDisplayAddressFromUnparsed(string $unparsed): string
    {
        $unparsed = trim($unparsed);
        if ($unparsed === '') {
            return '';
        }

        // Fix previously corrupted names: "Avenue - 1035 Truman"
        if (preg_match('/^(' . implode('|', self::streetSuffixWords()) . ')\s*-\s*(\d+)\s+(.+)$/i', $unparsed, $matches)) {
            $suffix = ucwords(strtolower($matches[1]));
            $street = trim($matches[2] . ' ' . $matches[3] . ' ' . $suffix);

            return self::extractStreetLine($street);
        }

        $parsed = self::parseUnparsedAddress($unparsed);
        if (! empty($parsed['StreetNumber']) && ! empty($parsed['StreetName'])) {
            return self::formatDisplayAddress($parsed + ['UnparsedAddress' => $unparsed]);
        }

        return self::extractStreetLine($unparsed);
    }

    public static function formatStreetLine(array $record): string
    {
        $parts = array_filter([
            trim((string) ($record['StreetNumber'] ?? '')),
            trim((string) ($record['StreetDirPrefix'] ?? '')),
            trim((string) ($record['StreetName'] ?? '')),
            trim((string) ($record['StreetSuffix'] ?? '')),
            trim((string) ($record['StreetDirSuffix'] ?? '')),
        ]);

        if ($parts !== []) {
            return implode(' ', $parts);
        }

        return self::extractStreetLine((string) ($record['UnparsedAddress'] ?? ''));
    }

    public static function extractStreetLine(string $address): string
    {
        $address = trim($address);
        if ($address === '') {
            return '';
        }

        $parts = explode(',', $address);

        return trim($parts[0] ?? $address);
    }

    public static function formatCityLabel(?string $city): string
    {
        $city = trim((string) $city);
        if ($city === '') {
            return '';
        }

        return trim((string) preg_replace('/\s+[CW]\d+$/i', '', $city));
    }

    public static function formatRegionLabel(?string $region): string
    {
        $region = trim((string) $region);
        if ($region === '') {
            return '';
        }

        // "1003 - CP College Park" -> "College Park"
        $region = preg_replace('/^\d+\s*-\s*/', '', $region) ?? $region;
        $region = preg_replace('/^[A-Z]{1,3}\s+/', '', $region) ?? $region;

        return trim($region);
    }

    public static function formatLocationLine(array $record): string
    {
        $city = self::formatCityLabel($record['City'] ?? null);
        $region = self::formatRegionLabel($record['CityRegion'] ?? null);

        if ($city && $region) {
            return $city . ' - ' . $region;
        }

        return $city ?: $region;
    }

    public static function formatRelativeTime(?string $value): string
    {
        if (empty($value)) {
            return '-';
        }

        try {
            return \Carbon\Carbon::parse($value)->diffForHumans();
        } catch (\Throwable) {
            return self::formatDateValue($value) ?? '-';
        }
    }

    public static function formatSizeLabel(array $record, ?array $local = null): string
    {
        if (! empty($record['SquareFootSource']) && preg_match('/(\d[\d,]*)/', (string) $record['SquareFootSource'], $matches)) {
            return number_format((int) str_replace(',', '', $matches[1])) . ' sq. ft.';
        }

        $range = $record['LivingAreaRange']
            ?? self::normalizeSquareStorage($record['square'] ?? null)
            ?? self::normalizeSquareStorage($local['square'] ?? null);

        if (is_string($range) && preg_match('/^(\d+)\s*-\s*(\d+)$/', trim($range), $matches)) {
            return $matches[1] . '-' . $matches[2] . ' feet²';
        }

        $sqft = self::parseSquareFeet($range);

        if ($sqft > 0) {
            return number_format($sqft) . ' sq. ft.';
        }

        return is_string($range) && $range !== '' ? $range : '-';
    }

    public static function formatLotSize(array $record): string
    {
        $width = $record['LotWidth'] ?? $record['FrontageLength'] ?? null;
        $depth = $record['LotDepth'] ?? null;

        if ($width && $depth) {
            $w = (int) round((float) $width);
            $d = (int) round((float) $depth);

            return $w . ' x ' . $d . ' feet';
        }

        return '-';
    }

    public static function formatParkingLabel(array $record, ?array $local = null): string
    {
        $garage = $record['CoveredSpaces'] ?? ($local['CoveredSpaces'] ?? null);
        $total = $record['ParkingTotal'] ?? null;
        $type = $record['GarageType'] ?? null;
        $parts = [];

        if ($type && $garage) {
            $garageLabel = (int) $garage === 1 ? 'garage' : 'garages';
            $parts[] = trim($type . ' ' . $garage . ' ' . $garageLabel);
        } elseif ($garage) {
            $parts[] = (int) $garage . ((int) $garage === 1 ? ' garage' : ' garages');
        }

        if ($total) {
            $parts[] = 'total ' . (int) $total . ' parkings';
        }

        return $parts !== [] ? implode(', ', $parts) : '-';
    }

    public static function formatListValue(mixed $value): string
    {
        if (is_array($value)) {
            $value = array_filter(array_map(fn ($item) => is_scalar($item) ? (string) $item : '', $value));

            return $value !== [] ? implode(', ', $value) : '-';
        }

        if ($value === null || $value === '') {
            return '-';
        }

        return (string) $value;
    }

    public static function daysOnMarketValue(array $record, ?array $local = null): string
    {
        if (isset($record['DaysOnMarket']) && is_numeric($record['DaysOnMarket'])) {
            return max(0, (int) $record['DaysOnMarket']) . ' days';
        }

        $listingDate = $record['ListingContractDate'] ?? ($local['listing_contract_date'] ?? $local['created_at'] ?? null);
        $status = strtolower((string) ($record['MlsStatus'] ?? ($local['MlsStatus'] ?? '')));
        $standard = strtolower((string) ($record['StandardStatus'] ?? ''));

        $isActive = $standard === 'active'
            || in_array($status, ['new', 'active', 'ext', 'price change', 'active under contract'], true);

        if (! $listingDate) {
            return '-';
        }

        try {
            $start = \Carbon\Carbon::parse($listingDate)->startOfDay();
            $end = $isActive
                ? now()->startOfDay()
                : \Carbon\Carbon::parse(
                    $record['PurchaseContractDate']
                    ?? $record['CloseDate']
                    ?? $record['TerminatedDate']
                    ?? $record['ExpirationDate']
                    ?? $record['UnavailableDate']
                    ?? now()
                )->startOfDay();

            return max(0, (int) $start->diffInDays($end)) . ' days';
        } catch (\Throwable) {
            return '-';
        }
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function recordFromLocal(array $local, string $listingKey): array
    {
        $mainBeds = (int) ($local['number_bedroom'] ?? 0);
        $belowBeds = (int) ($local['BedroomsBelowGrade'] ?? 0);
        $basement = $local['Basement'] ?? null;

        if (is_string($basement) && str_starts_with(trim($basement), '[')) {
            $decoded = json_decode($basement, true);
            if (is_array($decoded)) {
                $basement = implode(', ', array_filter($decoded));
            }
        }

        $bedroomsAbove = $mainBeds;
        $bedroomsTotal = $mainBeds + $belowBeds;

        $floor = (int) ($local['number_floor'] ?? 0);
        $architecturalStyle = $local['ArchitecturalStyle'] ?? null;

        if (empty($architecturalStyle) && $floor > 0) {
            $architecturalStyle = $floor === 1 ? '1 Floor' : $floor . '-Storey';
        }

        $record = [
            'ListingKey' => $listingKey,
            'UnparsedAddress' => $local['name'] ?? null,
            'ListPrice' => $local['price'] ?? null,
            'ClosePrice' => $local['ClosePrice'] ?? null,
            'CloseDate' => $local['close_date'] ?? $local['CloseDate'] ?? null,
            'PurchaseContractDate' => $local['purchase_contract_date'] ?? $local['PurchaseContractDate'] ?? null,
            'LivingAreaRange' => $local['square'] ?? null,
            'MlsStatus' => $local['MlsStatus'] ?? null,
            'TransactionType' => $local['TransactionType'] ?? null,
            'PropertySubType' => $local['PropertySubType'] ?? null,
            'ListOfficeName' => $local['broker'] ?? null,
            'ListingContractDate' => $local['listing_contract_date'] ?? $local['created_at'] ?? null,
            'ModificationTimestamp' => $local['listing_modified_at'] ?? $local['updated_at'] ?? null,
            'OriginalEntryTimestamp' => $local['created_at'] ?? null,
            'ParkingSpaces' => $local['ParkingSpaces'] ?? null,
            'CoveredSpaces' => $local['CoveredSpaces'] ?? null,
            'ParkingTotal' => isset($local['CoveredSpaces'], $local['ParkingSpaces'])
                ? (int) $local['CoveredSpaces'] + (int) $local['ParkingSpaces']
                : ($local['ParkingSpaces'] ?? null),
            'BedroomsAboveGrade' => $bedroomsAbove > 0 ? $bedroomsAbove : null,
            'BedroomsBelowGrade' => $belowBeds > 0 ? $belowBeds : null,
            'BedroomsTotal' => $bedroomsTotal > 0 ? $bedroomsTotal : null,
            'BathroomsTotalInteger' => $local['number_bathroom'] ?? null,
            'Basement' => $basement,
            'ArchitecturalStyle' => $architecturalStyle,
            'StoriesTotal' => $floor > 0 ? $floor : null,
            'PublicRemarks' => ! empty($local['content'])
                ? strip_tags((string) $local['content'])
                : null,
        ];

        return array_filter(
            $record,
            fn ($value) => $value !== null && $value !== '' && $value !== []
        );
    }

    public static function parseUnparsedAddress(string $unparsed): array
    {
        $unparsed = trim($unparsed);
        if ($unparsed === '') {
            return [];
        }

        // Repair corrupted stored names: "Avenue - 1035 Truman"
        if (preg_match('/^(' . implode('|', self::streetSuffixWords()) . ')\s*-\s*(\d+)\s+(.+)$/i', $unparsed, $matches)) {
            $unparsed = trim($matches[2] . ' ' . $matches[3] . ' ' . $matches[1]);
        }

        $line = trim(explode(',', $unparsed)[0]);

        // Display format used by formatDisplayAddress: "101 - 123 Main Street"
        // (unit first). Parse this before the street-number-first path.
        if (preg_match(
            '/^([A-Za-z]{0,3}-?\d+[A-Za-z]?|PH\d+|TH\d+)\s*-\s*(\d+[A-Za-z]?)\s+(.+)$/i',
            $line,
            $unitFirst
        ) && self::isUnitToken($unitFirst[1])) {
            $rest = trim($unitFirst[3]);
            $tokens = preg_split('/\s+/', $rest) ?: [];
            $result = [
                'UnitNumber' => trim($unitFirst[1]),
                'StreetNumber' => trim($unitFirst[2]),
            ];

            if ($tokens !== [] && preg_match('/^(North|South|East|West|N|S|E|W)$/i', (string) end($tokens))) {
                $dir = array_pop($tokens);
                $result['StreetDirSuffix'] = strtoupper(substr((string) $dir, 0, 1));
            }

            if ($tokens !== [] && self::isStreetSuffixWord((string) end($tokens))) {
                $result['StreetSuffix'] = array_pop($tokens);
            }

            if ($tokens !== []) {
                $result['StreetName'] = implode(' ', $tokens);
            }

            return array_filter($result, fn ($value) => $value !== null && $value !== '');
        }

        $tokens = preg_split('/\s+/', $line) ?: [];
        if (count($tokens) < 2 || ! preg_match('/^\d+[A-Za-z]?$/', $tokens[0])) {
            return [];
        }

        $result = [
            'StreetNumber' => array_shift($tokens),
        ];

        // Optional unit at end (805, C7) — never street suffix words
        if ($tokens !== [] && self::isUnitToken(end($tokens))) {
            $result['UnitNumber'] = array_pop($tokens);
        }

        // Optional direction at end (W, East)
        if ($tokens !== [] && preg_match('/^(North|South|East|West|N|S|E|W)$/i', (string) end($tokens))) {
            $dir = array_pop($tokens);
            $result['StreetDirSuffix'] = strtoupper(substr((string) $dir, 0, 1));
        }

        // Optional street suffix (Avenue, Road)
        if ($tokens !== [] && self::isStreetSuffixWord((string) end($tokens))) {
            $result['StreetSuffix'] = array_pop($tokens);
        }

        if ($tokens !== []) {
            $result['StreetName'] = implode(' ', $tokens);
        }

        return array_filter($result, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @return array<string, string>
     */
    public static function parseLocationPartsFromAddress(string $unparsed): array
    {
        $unparsed = trim($unparsed);
        if ($unparsed === '') {
            return [];
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $unparsed))));
        if (count($parts) < 2) {
            return [];
        }

        $result = [];
        $provincePostal = $parts[count($parts) - 1] ?? '';

        if (preg_match('/^(ON|BC|AB|QC|MB|SK|NS|NB|NL|PE|YT|NT|NU)\s+([A-Z]\d[A-Z]\s?\d[A-Z]\d)$/i', $provincePostal, $matches)) {
            $result['StateOrProvince'] = strtoupper($matches[1]);
            $result['PostalCode'] = strtoupper(preg_replace('/\s+/', ' ', trim($matches[2])));
        } elseif (preg_match('/^([A-Z]\d[A-Z]\s?\d[A-Z]\d)$/i', $provincePostal, $matches)) {
            $result['PostalCode'] = strtoupper(preg_replace('/\s+/', ' ', trim($matches[1])));
        }

        $cityPart = count($parts) >= 3 ? $parts[count($parts) - 2] : $parts[1];

        if (preg_match('/^(.+?)\s+(E\d+|W\d+|C\d+|N\d+|S\d+)$/i', $cityPart, $matches)) {
            $result['City'] = trim($matches[1]);
            $result['CityRegion'] = trim($matches[2]);
        } elseif ($cityPart !== '') {
            $result['City'] = $cityPart;
        }

        return array_filter($result, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function enrichRecordAddress(array $record): array
    {
        // Clear bad unit values like "Avenue"
        if (! empty($record['UnitNumber']) && self::isStreetSuffixWord((string) $record['UnitNumber'])) {
            if (empty($record['StreetSuffix'])) {
                $record['StreetSuffix'] = $record['UnitNumber'];
            }
            unset($record['UnitNumber']);
        }

        $source = (string) ($record['UnparsedAddress'] ?? $record['name'] ?? '');

        if (empty($record['StreetNumber']) || empty($record['StreetName']) || self::isStreetSuffixWord((string) ($record['StreetName'] ?? ''))) {
            $parsed = self::parseUnparsedAddress($source);

            foreach ($parsed as $key => $value) {
                if (empty($record[$key]) || ($key === 'UnitNumber' && self::isStreetSuffixWord((string) ($record[$key] ?? '')))) {
                    $record[$key] = $value;
                }
            }
        } elseif (empty($record['UnitNumber']) && $source !== '') {
            // Street already known but unit missing — still recover unit from
            // "101 - 123 Main St" / trailing unit tokens so Sold History stays unit-exact.
            $parsed = self::parseUnparsedAddress($source);
            if (! empty($parsed['UnitNumber']) && self::isUnitToken($parsed['UnitNumber'])) {
                $record['UnitNumber'] = $parsed['UnitNumber'];
            }
        }

        foreach (self::parseLocationPartsFromAddress($source) as $key => $value) {
            if ($key === 'CityRegion' && ! empty($record['CityRegion']) && ! preg_match('/^[A-Z]\d+$/i', (string) $record['CityRegion'])) {
                continue;
            }

            if (empty($record[$key])) {
                $record[$key] = $value;
            }
        }

        return $record;
    }

    public static function excludedCommercialSubTypes(): array
    {
        return [
            'Industrial',
            'Commercial Retail',
            'Office',
            'Store W Apt/Office',
            'Store w/Apt/Office',
            'Sale Of Business',
            'Business',
            'Land',
            'Farm',
            'Parking',
            'Locker',
            'Commercial',
        ];
    }

    public static function isCommercialSubType(?string $subtype): bool
    {
        $subtype = rtrim(trim((string) $subtype));
        if ($subtype === '') {
            return false;
        }

        return in_array($subtype, self::excludedCommercialSubTypes(), true);
    }

    /**
     * @param  array<int, string>  $conditions
     */
    public static function appendOntarioResidentialAmpConditions(array &$conditions): void
    {
        $conditions[] = "StateOrProvince eq 'ON'";

        foreach (self::excludedCommercialSubTypes() as $subtype) {
            $escaped = str_replace("'", "''", $subtype);
            $conditions[] = "PropertySubType ne '{$escaped}'";
        }
    }

    public static function refreshPropertyRecord(string $listingKey): ?array
    {
        $listingKey = strtoupper($listingKey);
        Cache::forget('treb_property_record_v5_' . $listingKey);
        Cache::forget('treb_property_record_raw_v1_' . $listingKey);
        Cache::forget('treb_listing_history_v5_' . $listingKey);
        Cache::forget('treb_listing_history_v6_' . $listingKey);
        Cache::forget('treb_price_changes_v4_' . $listingKey);
        Cache::forget('treb_price_changes_v5_' . $listingKey);
        Cache::forget('treb_price_changes_v6_' . $listingKey);
        Cache::forget('treb_map_popup_bundle_v1_' . $listingKey);
        Cache::forget('treb_map_popup_bundle_v2_' . $listingKey);
        Cache::forget('treb_map_popup_bundle_v3_' . $listingKey);
        Cache::forget('treb_tax_facts_v1_' . $listingKey);
        Cache::forget('treb_tax_facts_v2_' . $listingKey);
        Cache::forget('treb_property_rooms_v1_' . $listingKey);

        return self::fetchPropertyRecord($listingKey) ?: self::fetchPropertyRecordRaw($listingKey);
    }

    public static function ensureAmpRecord(string $listingKey, ?array $local = null): ?array
    {
        $propertyDetailFetch = self::isPropertyDetailPageFetch();

        if (! self::canFetchRemoteAmp()) {
            $record = self::fetchPropertyRecord($listingKey) ?: self::fetchPropertyRecordRaw($listingKey);

            if (! $record && $local) {
                $record = self::enrichRecordAddress(self::recordFromLocal($local, $listingKey));
            }

            return $record;
        }

        $record = self::fetchPropertyRecord($listingKey) ?: self::fetchPropertyRecordRaw($listingKey);

        if ($propertyDetailFetch) {
            if (! $record && $local) {
                $record = self::enrichRecordAddress(self::recordFromLocal($local, $listingKey));
            }

            return $record;
        }

        if ($record && empty($record['TaxAnnualAmount']) && empty($record['AssociationFee']) && empty($record['LotWidth'])) {
            $record = self::refreshPropertyRecord($listingKey) ?: $record;
        }

        if (! $record && $local) {
            $record = self::enrichRecordAddress(self::recordFromLocal($local, $listingKey));
        }

        // Listing may be missing from AMP Property feed; fill facts from same-address history.
        if ($record && (empty($record['TaxAnnualAmount']) || empty($record['LotWidth']) || empty($record['City']))) {
            $record = self::mergeAddressFallbackRecord($record, $local);
        }

        return $record;
    }

    /**
     * When current ListingKey is absent/incomplete in AMP, use the newest same-address
     * AMP record for static facts (tax, lot, basement) while keeping current listing identity.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>|null  $local
     * @return array<string, mixed>
     */
    public static function mergeAddressFallbackRecord(array $record, ?array $local = null): array
    {
        $record = self::enrichRecordAddress($record);
        $siblings = self::fetchUnitPropertyRecords($record);
        $usedBuildingFallback = false;

        if ($siblings === []) {
            // Building-wide siblings are only for static facts (tax/lot) — never
            // for unit identity. Sold history must not inherit another unit's UnitNumber.
            $siblings = self::fetchBuildingPropertyRecords($record);
            $usedBuildingFallback = $siblings !== [];
        }

        if ($siblings === []) {
            return $record;
        }

        // Prefer the most recent sibling that has tax/lot details.
        $fallback = null;
        foreach ($siblings as $sibling) {
            $full = self::fetchAmpPropertyForResync((string) ($sibling['ListingKey'] ?? ''))
                ?: self::fetchPropertyRecordRaw((string) ($sibling['ListingKey'] ?? ''));

            if (! $full) {
                $full = self::enrichRecordAddress($sibling);
            }

            if (! empty($full['TaxAnnualAmount']) || ! empty($full['LotWidth']) || ! empty($full['HeatType']) || ! empty($full['CityRegion'])) {
                $fallback = $full;
                break;
            }

            $fallback ??= $full;
        }

        if (! $fallback) {
            return $record;
        }

        // Static property facts from fallback address record.
        $staticFields = [
            'TaxAnnualAmount', 'TaxYear', 'ApproximateAge', 'YearBuilt', 'LotWidth', 'LotDepth',
            'FrontageLength', 'Basement',
            'ArchitecturalStyle', 'ConstructionMaterials', 'Cooling', 'HeatType', 'HeatSource',
            'WaterSource', 'Sewer', 'Zoning', 'CrossStreet', 'DirectionFaces', 'City', 'CityRegion',
            'StateOrProvince', 'PostalCode', 'StreetNumber', 'StreetName', 'StreetSuffix',
            'StreetDirPrefix', 'StreetDirSuffix', 'UnitNumber', 'UnparsedAddress',
            'SourceSystemName', 'OriginatingSystemName', 'FireplaceYN', 'DenFamilyroomYN',
            'WashroomsType1', 'WashroomsType1Pcs', 'WashroomsType2',
            'WashroomsType2Pcs', 'WashroomsType3', 'WashroomsType3Pcs', 'WashroomsType4',
            'WashroomsType4Pcs', 'WashroomsType5', 'WashroomsType5Pcs', 'AssociationFee',
            'AssociationFeeIncludes', 'Locker', 'SquareFootSource', 'PetsAllowed', 'GarageType',
            'ParkingTotal', 'ParkingSpaces', 'CoveredSpaces', 'KitchensTotal', 'RoomsTotal',
            'ExteriorFeatures', 'OtherStructures', 'Driveway', 'BuildingAreaTotal',
        ];

        // Never copy unit/identity fields from a different apartment in the building.
        if ($usedBuildingFallback) {
            $staticFields = array_values(array_diff($staticFields, [
                'UnitNumber',
                'UnparsedAddress',
            ]));
        }

        $merged = $record;
        foreach ($staticFields as $field) {
            $currentEmpty = ! array_key_exists($field, $merged) || $merged[$field] === null || $merged[$field] === '' || $merged[$field] === [];
            if ($currentEmpty && array_key_exists($field, $fallback)) {
                $merged[$field] = $fallback[$field];
            }
        }

        if ($local) {
            if (! empty($local['square'])) {
                $merged['LivingAreaRange'] = $local['square'];
            }
            if (! empty($local['PropertySubType'])) {
                $merged['PropertySubType'] = $local['PropertySubType'];
            }
            if (! empty($local['price']) && empty($merged['ListPrice'])) {
                $merged['ListPrice'] = $local['price'];
            }
            if (! empty($local['MlsStatus']) && empty($merged['MlsStatus'])) {
                $merged['MlsStatus'] = $local['MlsStatus'];
            }
            if (! empty($local['TransactionType']) && empty($merged['TransactionType'])) {
                $merged['TransactionType'] = $local['TransactionType'];
            }
            if (! empty($local['broker'])) {
                $merged['ListOfficeName'] = $local['broker'];
            }
            if (! empty($local['created_at'])) {
                $merged['ListingContractDate'] = $local['created_at'];
            }
            if (! empty($local['CoveredSpaces'])) {
                $merged['CoveredSpaces'] = $local['CoveredSpaces'];
            }
            if (! empty($local['ParkingSpaces'])) {
                $merged['ParkingSpaces'] = $local['ParkingSpaces'];
            }
        }

        // Never inherit another listing's timeline/status fields.
        unset(
            $merged['PurchaseContractDate'],
            $merged['CloseDate'],
            $merged['TerminatedDate'],
            $merged['ExpirationDate'],
            $merged['UnavailableDate'],
            $merged['DaysOnMarket'],
            $merged['PriorMlsStatus']
        );

        $merged['ListingKey'] = $record['ListingKey'] ?? ($local['external_id'] ?? $merged['ListingKey'] ?? null);

        $currentRegion = trim((string) ($merged['CityRegion'] ?? ''));
        $fallbackRegion = trim((string) ($fallback['CityRegion'] ?? ''));

        if ($fallbackRegion !== '' && ($currentRegion === '' || preg_match('/^[A-Z]\d+$/i', $currentRegion))) {
            $merged['CityRegion'] = $fallback['CityRegion'];
        }

        return self::enrichRecordAddress($merged);
    }

    public static function normalizeBuildingAddress(string $address): string
    {
        $address = trim($address);

        $address = preg_replace('/^#?\d+[a-zA-Z]?-\s*/', '', $address);
        $address = preg_replace('/,?\s*(unit|apt|apartment|suite|ste)\s*#?\s*[\w-]+/i', '', $address);
        $address = preg_replace('/\s+#\s*[\w-]+$/i', '', $address);

        return strtolower(trim($address));
    }

    /**
     * Group MLS listings by building address (HouseSigma-style).
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, array<string, mixed>>
     */
    public static function groupListingsByBuilding(array $records): array
    {
        if (empty($records)) {
            return [];
        }

        $groups = collect($records)->groupBy(function (array $item) {
            $address = $item['UnparsedAddress'] ?? $item['name'] ?? '';

            return self::normalizeBuildingAddress((string) $address);
        });

        return $groups->map(function (Collection $units, string $buildingKey) {
            $units = $units->values();
            $primary = $units->first();

            if ($units->count() === 1) {
                return array_merge($primary, [
                    'grouped' => false,
                    'unit_count' => 1,
                    'building_address' => $primary['UnparsedAddress'] ?? $primary['name'] ?? '',
                    'units' => $units->all(),
                ]);
            }

            $buildingAddress = self::formatBuildingLabel($buildingKey, $units);

            return array_merge($primary, [
                'grouped' => true,
                'unit_count' => $units->count(),
                'building_address' => $buildingAddress,
                'UnparsedAddress' => $buildingAddress . ' (' . $units->count() . ' units)',
                'units' => $units->sortBy(fn ($u) => $u['UnparsedAddress'] ?? '')->values()->all(),
            ]);
        })->values()->all();
    }

    protected static function formatBuildingLabel(string $buildingKey, Collection $units): string
    {
        $sample = (string) ($units->first()['UnparsedAddress'] ?? $units->first()['name'] ?? $buildingKey);

        $normalized = self::normalizeBuildingAddress($sample);

        if ($normalized !== '' && str_contains(strtolower($sample), $normalized)) {
            // Return the sample with unit portion stripped for display
            $stripped = preg_replace('/^#?\d+[a-zA-Z]?-\s*/', '', $sample);
            $stripped = preg_replace('/,?\s*(unit|apt|apartment|suite|ste)\s*#?\s*[\w-]+/i', '', $stripped);
            $stripped = preg_replace('/\s+#\s*[\w-]+$/i', '', $stripped);

            return trim($stripped) ?: ucwords($buildingKey);
        }

        return ucwords($buildingKey);
    }

    /**
     * @return array<int, string>
     */
    public static function getPropertyImages(?string $listingKey, ?string $imageVal = null, bool $allowRemote = true): array
    {
        if (! empty($listingKey)) {
            $normalizedKey = strtoupper(trim($listingKey));

            $property = \Botble\RealEstate\Models\Property::query()
                ->where('external_id', $normalizedKey)
                ->orWhere('external_id', $listingKey)
                ->first(['images', 'image_val', 'external_id']);

            if ($property) {
                $browserSafe = \App\Support\SerikMediaUrl::mapListingGalleryUrls(
                    (string) ($property->external_id ?? $normalizedKey),
                    $property->image_val ?? $imageVal,
                    is_array($property->images) ? $property->images : []
                );

                if ($browserSafe !== []) {
                    return $browserSafe;
                }
            } elseif (! $allowRemote) {
                $browserSafe = \App\Support\SerikMediaUrl::mapListingGalleryUrls($normalizedKey, $imageVal, []);

                if ($browserSafe !== []) {
                    return $browserSafe;
                }

                return [];
            }

            $cacheKeys = [
                'treb_images_v6_' . $normalizedKey,
                'treb_property_images_v6_' . $normalizedKey,
            ];

            foreach ($cacheKeys as $cacheKey) {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && count($cached) > 0) {
                    $photos = \App\Support\TrebMediaFilter::filterPhotoUrls($cached);
                    if ($photos === []) {
                        continue;
                    }

                    return $allowRemote
                        ? $photos
                        : \App\Support\SerikMediaUrl::mapListingGalleryUrls($normalizedKey, $imageVal, []);
                }
            }

            if (! $allowRemote || ! self::canFetchRemoteAmp()) {
                return \App\Support\SerikMediaUrl::mapListingGalleryUrls($normalizedKey, $imageVal, []);
            }

            // Paginated AMP Media call — always fetch when cache is cold.
            $images = self::fetchMediaImagesFromAmp($normalizedKey);

            if ($images === [] && $normalizedKey !== $listingKey) {
                $images = self::fetchMediaImagesFromAmp($listingKey);
            }

            if ($images !== []) {
                $photos = \App\Support\TrebMediaFilter::filterPhotoUrls($images);
                if ($photos !== []) {
                    Cache::put('treb_images_v6_' . $normalizedKey, $photos, 3600);
                    Cache::put('treb_property_images_v6_' . $normalizedKey, $photos, 86400);

                    return $photos;
                }
            }
        }

        if (! empty($imageVal) && str_starts_with($imageVal, 'http')) {
            return ($allowRemote && \App\Support\TrebMediaFilter::isPhotoMediaUrl($imageVal)) ? [$imageVal] : [];
        }

        return [];
    }

    /**
     * TREB CDN URLs only — for queue WebP persistence. Never returns serik.ca /storage URLs.
     *
     * @return array<int, string>
     */
    public static function getPropertyImagesForPersistence(?string $listingKey, ?string $imageVal = null, bool $fresh = false): array
    {
        if (empty($listingKey)) {
            return [];
        }

        $normalizedKey = strtoupper(trim($listingKey));

        if (! $fresh) {
            $cacheKeys = [
                'treb_images_v6_' . $normalizedKey,
                'treb_property_images_v6_' . $normalizedKey,
            ];

            foreach ($cacheKeys as $cacheKey) {
                $cached = Cache::get($cacheKey);
                if (! is_array($cached) || $cached === []) {
                    continue;
                }

                $filtered = self::filterPersistenceImageUrls($cached);
                // Stale single-cover caches should still trigger AMP refetch.
                if (count($filtered) >= 2) {
                    return $filtered;
                }
            }
        }

        if (self::canFetchRemoteAmp()) {
            $images = self::fetchMediaImagesFromAmp($normalizedKey);
            if ($images === [] && $normalizedKey !== $listingKey) {
                $images = self::fetchMediaImagesFromAmp($listingKey);
            }

            if ($images !== []) {
                $photos = \App\Support\TrebMediaFilter::filterPhotoUrls($images);
                if ($photos !== []) {
                    Cache::put('treb_images_v6_' . $normalizedKey, $photos, 3600);
                    Cache::put('treb_property_images_v6_' . $normalizedKey, $photos, 86400);

                    return $photos;
                }
            }
        }

        if (! empty($imageVal)) {
            $resolved = \App\Support\SerikMediaUrl::resolveTrebRemoteUrl((string) $imageVal);
            if ($resolved !== null && $resolved !== '' && \App\Support\TrebMediaFilter::isPhotoMediaUrl($resolved)) {
                return [$resolved];
            }

            if (
                str_starts_with((string) $imageVal, 'http')
                && (str_contains((string) $imageVal, 'ampre.ca') || str_contains((string) $imageVal, 'trreb'))
                && \App\Support\TrebMediaFilter::isPhotoMediaUrl((string) $imageVal)
            ) {
                return [(string) $imageVal];
            }
        }

        return [];
    }

    /**
     * @param  array<int, string>  $urls
     * @return array<int, string>
     */
    protected static function filterPersistenceImageUrls(array $urls): array
    {
        return \App\Support\TrebMediaFilter::filterPhotoUrls(array_values(array_filter($urls, static function ($url): bool {
            if (! is_string($url) || trim($url) === '') {
                return false;
            }

            if (str_contains($url, 'serik.ca') || str_contains($url, '/storage/properties/treb/')) {
                return false;
            }

            return str_contains($url, 'ampre.ca') || str_contains($url, 'trreb');
        })));
    }

    /**
     * Fetch all photo MediaURLs from AMP for a listing.
     * Prefers LargestNoWatermark per Order and paginates so galleries are not truncated.
     *
     * @return array<int, string>
     */
    protected static function fetchMediaImagesFromAmp(string $listingKey): array
    {
        $listingKey = trim($listingKey);
        if ($listingKey === '') {
            return [];
        }

        $sizePriority = [
            'LargestNoWatermark' => 0,
            'Large' => 1,
            'Medium' => 2,
            'Thumbnail' => 3,
        ];

        $byOrder = [];
        $pageSize = 100;
        $maxPages = 50; // safety only — not a photo cap (50 pages × 100 media rows)
        $skip = 0;

        for ($page = 0; $page < $maxPages; $page++) {
            // Match historical AMP encoding (listing keys are alphanumeric).
            $url = 'https://query.ampre.ca/odata/Media?'
                . '%24filter=ResourceRecordKey%20eq%20%27' . $listingKey . '%27'
                . '&%24top=' . $pageSize
                . '&%24skip=' . $skip
                . '&%24select=MediaURL,ImageSizeDescription,Order,MediaCategory,MediaType,ResourceName'
                . '&%24orderby=Order';

            $payload = self::ampGet($url, 12);
            $items = $payload['value'] ?? [];

            if (! is_array($items) || $items === []) {
                break;
            }

            foreach ($items as $media) {
                if (! is_array($media) || ! \App\Support\TrebMediaFilter::isPhotoAmpMedia($media)) {
                    continue;
                }

                if (empty($media['MediaURL'])) {
                    continue;
                }

                $order = (int) ($media['Order'] ?? count($byOrder));
                $size = (string) ($media['ImageSizeDescription'] ?? '');
                $rank = $sizePriority[$size] ?? 4;

                // Prefer LargestNoWatermark; keep lesser sizes only when larger is missing.
                if (! isset($byOrder[$order]) || $rank < $byOrder[$order]['rank']) {
                    $byOrder[$order] = [
                        'url' => $media['MediaURL'],
                        'rank' => $rank,
                    ];
                }
            }

            if (count($items) < $pageSize) {
                break;
            }

            $skip += $pageSize;
        }

        ksort($byOrder);

        return array_values(array_unique(array_column(array_values($byOrder), 'url')));
    }

    public static function getCoverImage(?string $listingKey, ?string $imageVal = null, ?string $localImage = null): string
    {
        $images = self::getPropertyImages($listingKey, $imageVal);

        if (! empty($images[0])) {
            return $images[0];
        }

        if (! empty($imageVal) && str_starts_with($imageVal, 'http')) {
            return $imageVal;
        }

        if (! empty($localImage)) {
            return $localImage;
        }

        return '';
    }

    /**
     * City key for history matching. Board region codes ("Toronto W05") and
     * punctuation must not split one city into several.
     */
    public static function normalizeCityForHistory(?string $city): string
    {
        $city = strtolower(trim((string) $city));
        if ($city === '') {
            return '';
        }

        // Toronto board districts include central codes ("Toronto C14"), not only E/N/S/W.
        $city = preg_replace('/\s+[censw]\d+$/i', '', $city) ?? $city;
        $city = preg_replace('/[^a-z0-9]+/', ' ', $city) ?? $city;

        return trim(preg_replace('/\s+/', ' ', $city) ?? $city);
    }

    public static function isSoldHistoryMlsStatus(?string $mlsStatus): bool
    {
        return in_array($mlsStatus, [
            'Sold',
            'Sold Conditional',
            'Sold Conditional Escape',
            'Leased',
            'Leased Conditional',
        ], true);
    }

    /**
     * Canonical property detail URL: /properties/{slug}
     */
    public static function listingSeoUrl(\Botble\RealEstate\Models\Property $property): string
    {
        return \App\Support\PropertyUrl::forProperty($property);
    }

    public static function formatListingActiveMonthYear(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            $date = \Carbon\Carbon::parse($value);
            $year = (int) $date->format('Y');

            if ($year < 1990 || $year > ((int) date('Y') + 1)) {
                return null;
            }

            return $date->format('M Y');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{address: string, location: string, listed_ago: string, listed_active: ?string, beds: string, url: string}
     */
    public static function listingCardViewModel(\Botble\RealEstate\Models\Property $property): array
    {
        $name = (string) $property->name;
        $parts = array_map('trim', explode(',', $name, 3));
        $address = $parts[0] ?? $name;
        $location = '';

        if (isset($parts[1])) {
            $location = trim(preg_replace('/\s+(ON|Ontario)(\s+[A-Z]\d[A-Z]\s?\d[A-Z]\d)?$/i', '', $parts[1]));
        }

        if ($location === '' && ! empty($property->short_address)) {
            $location = (string) $property->short_address;
        }

        $bedMain = (int) ($property->number_bedroom ?? 0);
        $bedBelow = (int) ($property->BedroomsBelowGrade ?? 0);
        $beds = $bedMain > 0 ? $bedMain . ($bedBelow > 0 ? '+' . $bedBelow : '') : '';

        $listedAt = $property->listing_contract_date ?? $property->created_at;
        // Relative fragment without prefix — cards already render "Listed …".
        $listedActive = self::relativeListedLabel($listedAt, '');

        $status = \App\Support\MlsStatus::forProperty($property);
        $isSoldHistory = $property->isSoldHistory();
        $closePrice = (float) ($property->ClosePrice ?? 0);
        $listPriceFormat = (string) $property->price_format;
        $soldPriceFormat = ($isSoldHistory && $closePrice > 0)
            ? format_price($property->ClosePrice)
            : null;

        return [
            'address' => $address,
            'location' => $location,
            'listed_ago' => self::relativeListedLabel($listedAt),
            'listed_active' => $listedActive !== '' ? $listedActive : null,
            'beds' => $beds,
            'url' => self::listingSeoUrl($property),
            'price_format' => $soldPriceFormat ?? $listPriceFormat,
            'list_price_format' => ($soldPriceFormat !== null) ? $listPriceFormat : null,
            'show_sold_dual_price' => $soldPriceFormat !== null,
            'status_label' => $status['display_label'],
            'status_compact' => $status['compact_label'],
            'status_date_label' => $status['status_date_label'],
            'status_badge_variant' => $status['badge_variant'],
            'is_delisted' => $status['is_delisted'],
            'strike_price' => $status['strike_price'] || ($soldPriceFormat !== null),
        ];
    }

    /**
     * Card/list display price: ClosePrice for sold/leased, otherwise list price.
     */
    public static function listingDisplayPriceFormat(\Botble\RealEstate\Models\Property $property): string
    {
        if ($property->isSoldHistory() && (float) ($property->ClosePrice ?? 0) > 0) {
            return format_price($property->ClosePrice);
        }

        return (string) $property->price_format;
    }

    /**
     * Normalize condo unit tokens for strict history matching (805, #805, Unit 805).
     */
    public static function normalizeUnitToken(?string $unit): string
    {
        $unit = trim((string) $unit);
        $unit = ltrim($unit, '#');
        $unit = preg_replace('/^(unit|suite|apt|#)\s*/i', '', $unit) ?? $unit;

        return trim($unit);
    }

    /**
     * History identity for condo tokens and freehold labels such as "Unit A bsmt".
     * Empty means the listing is the whole house / no unit.
     */
    public static function historyUnitIdentity(?string $unit): string
    {
        $unit = strtolower(trim((string) $unit));
        if ($unit === '' || self::isStreetSuffixWord($unit)) {
            return '';
        }

        $unit = str_replace([',', '/', '-', '_', '#'], ' ', $unit);
        $unit = preg_replace('/\b(unit|suite|apt|apartment)\b/', ' ', $unit) ?? $unit;
        $unit = str_replace(['bsmt', 'bsmnt'], 'basement', $unit);
        $unit = preg_replace('/\s+/', ' ', trim($unit)) ?? $unit;
        if ($unit === '') {
            return '';
        }

        $tokens = array_values(array_filter(explode(' ', $unit), static fn (string $token): bool => $token !== ''));
        sort($tokens);

        return implode(' ', $tokens);
    }

    public static function historyUnitsMatch(?string $left, ?string $right): bool
    {
        $leftCondo = self::normalizeUnitToken((string) $left);
        $rightCondo = self::normalizeUnitToken((string) $right);
        if (self::isUnitToken($leftCondo) && self::isUnitToken($rightCondo)) {
            return strcasecmp(str_replace('-', '', $leftCondo), str_replace('-', '', $rightCondo)) === 0;
        }

        $a = self::historyUnitIdentity($left);
        $b = self::historyUnitIdentity($right);

        if ($a === '' && $b === '') {
            return true;
        }

        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        $aTokens = explode(' ', $a);
        $bTokens = explode(' ', $b);
        $aBasement = in_array('basement', $aTokens, true);
        $bBasement = in_array('basement', $bTokens, true);
        $aRest = implode(' ', array_values(array_filter($aTokens, static fn (string $token): bool => $token !== 'basement')));
        $bRest = implode(' ', array_values(array_filter($bTokens, static fn (string $token): bool => $token !== 'basement')));

        // "Suite A" and "Unit A bsmt" are the same basement room when TREB omitted bsmt.
        return $aRest !== '' && $aRest === $bRest && ($aBasement xor $bBasement);
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function historyUnitFromRecord(array $record): string
    {
        $unit = trim((string) ($record['UnitNumber'] ?? ''));
        if (self::historyUnitIdentity($unit) !== '') {
            return $unit;
        }

        $source = trim((string) ($record['UnparsedAddress'] ?? $record['name'] ?? $record['address'] ?? ''));
        if ($source === '') {
            return '';
        }

        $line = trim(explode(',', $source)[0]);
        if (preg_match('/^(.+?)\s+-\s+\d+[A-Za-z]?\s+/', $line, $matches)) {
            $candidate = trim($matches[1]);
            if (self::historyUnitIdentity($candidate) !== '') {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * First scalar from AMP array / JSON-encoded array fields in detail views.
     */
    public static function ampFieldFirst(array $record, string $key): ?string
    {
        if (! array_key_exists($key, $record)) {
            return null;
        }

        $value = $record[$key];

        if (is_array($value)) {
            $first = $value[0] ?? null;

            return $first === null || $first === '' ? null : (string) $first;
        }

        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded) && isset($decoded[0]) && $decoded[0] !== '') {
                return (string) $decoded[0];
            }
        }

        $scalar = trim((string) $value);

        return $scalar === '' ? null : $scalar;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder|\Botble\RealEstate\QueryBuilders\PropertyBuilder  $query
     */
    public static function applyResidentialScope($query)
    {
        $excluded = self::excludedCommercialSubTypes();

        return $query->where(function ($q) use ($excluded): void {
            $q->whereNull('PropertySubType')
                ->orWhereNotIn('PropertySubType', $excluded);
        });
    }

    public static function soldStatusLabel(?string $mlsStatus): string
    {
        return match (true) {
            $mlsStatus === 'Leased' => __('Leased'),
            str_contains((string) $mlsStatus, 'Sold') => __('Sold'),
            default => __('Sold'),
        };
    }

    public static function soldStatusBadgeHtml(?string $mlsStatus): string
    {
        $label = self::soldStatusLabel($mlsStatus);
        $variant = ($mlsStatus === 'Leased' || strcasecmp((string) $label, 'Leased') === 0)
            ? 'status-leased'
            : 'status-sold';

        return '<span class="flag-tag primary ' . $variant . '">' . e($label) . '</span>';
    }

    public static function eventLabel(?string $mlsStatus, ?string $transactionType = null): string
    {
        $mls = trim((string) $mlsStatus);
        $tx = trim((string) $transactionType);

        // Active board statuses (including Price Change) should read as the
        // transaction label — matches House Sigma / TREB consumer UIs.
        $activeStatuses = [
            'New',
            'Active',
            'Ext',
            'Extension',
            'Price Change',
            'Active Under Contract',
            'Previous Status',
        ];
        if (in_array($mls, $activeStatuses, true) && $tx !== '') {
            return $tx;
        }

        if ($mls !== '') {
            return $mls;
        }

        return $tx !== '' ? $tx : 'Active';
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function fetchPropertyRecord(string $listingKey): ?array
    {
        if ($listingKey === '') {
            return null;
        }

        $listingKey = strtoupper($listingKey);
        $cacheKey = 'treb_property_record_v5_' . $listingKey;

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (! self::canFetchRemoteAmp()) {
            return null;
        }

        return Cache::remember($cacheKey, 3600, function () use ($listingKey) {
            $select = self::propertyDetailSelectFields();
            $url = 'https://query.ampre.ca/odata/Property?'
                . "\$filter=ListingKey eq '{$listingKey}'"
                . "&\$top=1"
                . "&\$select={$select}";

            $payload = self::ampGet($url);
            $record = $payload['value'][0] ?? null;

            if ($record) {
                return self::enrichRecordAddress($record);
            }

            return self::fetchPropertyRecordRaw($listingKey);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function fetchPropertyRecordRaw(string $listingKey): ?array
    {
        $listingKey = strtoupper($listingKey);
        $cacheKey = 'treb_property_record_raw_v1_' . $listingKey;

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (! self::canFetchRemoteAmp()) {
            return null;
        }

        return Cache::remember($cacheKey, 3600, function () use ($listingKey) {
            $url = 'https://query.ampre.ca/odata/Property?'
                . "\$filter=ListingKey eq '{$listingKey}'"
                . '&$top=1';

            $payload = self::ampGet($url);
            $record = $payload['value'][0] ?? null;

            return $record ? self::enrichRecordAddress($record) : null;
        });
    }

    public static function propertyDetailSelectFields(): string
    {
        return implode(',', [
            'ListingKey', 'UnparsedAddress', 'UnitNumber', 'StreetNumber', 'StreetName', 'StreetSuffix',
            'StreetDirPrefix', 'StreetDirSuffix', 'City', 'CityRegion', 'StateOrProvince', 'PostalCode',
            'PropertySubType', 'ListPrice', 'ClosePrice', 'OriginalListPrice', 'PreviousListPrice',
            'MlsStatus', 'TransactionType', 'StandardStatus', 'PriorMlsStatus', 'ListingContractDate',
            'PurchaseContractDate', 'CloseDate', 'TerminatedDate', 'ExpirationDate', 'UnavailableDate',
            'ModificationTimestamp', 'OriginalEntryTimestamp', 'PriceChangeTimestamp',
            'TaxAnnualAmount', 'TaxYear', 'AssociationFee', 'AssociationFeeIncludes', 'YearBuilt',
            'ApproximateAge', 'LivingAreaRange', 'SquareFootSource', 'BuildingAreaTotal',
            'ParkingTotal', 'ParkingSpaces', 'GarageType', 'ListOfficeName', 'ListOfficeKey', 'MainOfficeKey', 'ListOfficePhone',
            'OriginatingSystemName',
            'SourceSystemName', 'PublicRemarks', 'BedroomsTotal', 'BedroomsAboveGrade', 'BathroomsTotalInteger', 'Locker',
            'BedroomsBelowGrade', 'Basement', 'DaysOnMarket', 'CumulativeDaysOnMarket', 'ArchitecturalStyle',
            'ConstructionMaterials', 'Cooling', 'HeatType', 'HeatSource', 'PetsAllowed', 'CrossStreet',
            'CoveredSpaces', 'LotWidth', 'LotDepth', 'FrontageLength', 'DirectionFaces', 'RoomsTotal',
            'KitchensTotal', 'FireplaceYN', 'WaterSource', 'Sewer', 'Zoning', 'DenFamilyroomYN', 'PropertyType',
            'OtherStructures', 'ExteriorFeatures',
            // TREB co-op / buyer-broker compensation (AMPRE field name).
            'TransactionBrokerCompensation',
            'WashroomsType1', 'WashroomsType1Pcs', 'WashroomsType1Level',
            'WashroomsType2', 'WashroomsType2Pcs', 'WashroomsType2Level',
            'WashroomsType3', 'WashroomsType3Pcs', 'WashroomsType3Level',
            'WashroomsType4', 'WashroomsType4Pcs', 'WashroomsType4Level',
            'WashroomsType5', 'WashroomsType5Pcs', 'WashroomsType5Level',
        ]);
    }

    /**
     * Format TREB TransactionBrokerCompensation for display (e.g. "2.5" → "2.5%").
     * Display ONLY the commission percentage — never "+", "plus", "HST", or "H.S.T".
     */
    public static function formatCoopCommission(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || strcasecmp($raw, 'null') === 0) {
            return null;
        }

        // Prefer first numeric percent token: "2.5% plus HST" → "2.5%"
        if (preg_match('/(\d+(?:\.\d+)?)\s*%/', $raw, $m)) {
            return $m[1] . '%';
        }

        // Bare number with tax/plus junk: "2.5 plus HST" / "2.5 + H.S.T" → "2.5%"
        if (preg_match('/(\d+(?:\.\d+)?)/', $raw, $m)) {
            return $m[1] . '%';
        }

        return null;
    }

    /**
     * Resolve Co-op Commission for a For Sale listing detail page.
     * AMPRE only returns TransactionBrokerCompensation when the filter references it.
     */
    public static function resolveCoopCommissionForDetail(string $listingKey): ?string
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '') {
            return null;
        }

        $cacheKey = 'treb_coop_commission_v2_' . $listingKey;
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if ($cached === false || $cached === null || $cached === '') {
                return null;
            }

            return self::formatCoopCommission(is_string($cached) ? $cached : (string) $cached);
        }

        $snapshot = self::loadStoredAmpSnapshot($listingKey);
        if (is_array($snapshot)) {
            $fromSnap = self::ampFieldFirst($snapshot, 'TransactionBrokerCompensation');
            if ($fromSnap !== null) {
                Cache::put($cacheKey, $fromSnap, 86400 * 14);

                return self::formatCoopCommission($fromSnap);
            }
        }

        // Never block property HTML on live AMP (IIS 500 / FastCGI timeout).
        if (self::shouldSkipRemoteAmpFetch()) {
            return null;
        }

        // AMPRE strips this field unless the filter references it.
        try {
            app()->instance('serik.live_treb_fallback', true);
            $filter = rawurlencode("ListingKey eq '{$listingKey}' and TransactionBrokerCompensation ne null");
            $select = rawurlencode('ListingKey,TransactionBrokerCompensation');
            $url = "https://query.ampre.ca/odata/Property?\$filter={$filter}&\$top=1&\$select={$select}";
            $response = self::ampRequest($url, 6, 1, 'coopCommission', $listingKey, 'all');
            $value = $response['data']['value'][0]['TransactionBrokerCompensation'] ?? null;

            if ($value !== null && trim((string) $value) !== '') {
                $raw = trim((string) $value);
                Cache::put($cacheKey, $raw, 86400 * 14);

                if (is_array($snapshot)) {
                    $snapshot['TransactionBrokerCompensation'] = $raw;
                    self::persistAmpSnapshot($listingKey, $snapshot);
                }

                return self::formatCoopCommission($raw);
            }

            // Empty / unavailable — hide section; short negative cache.
            Cache::put($cacheKey, false, 3600);
        } catch (\Throwable) {
            Cache::put($cacheKey, false, 600);
        }

        return null;
    }

    /**
     * DLA (TREB_AUTH3) Office phone directory — vendor-scoped (often only own office).
     * Cached once; used by GHL listing_brokerage_phone resolve (no per-MLS Office HTTP).
     *
     * @return array{by_key: array<string, string>, by_name: array<string, string>}
     */
    public static function dlaOfficePhoneDirectory(): array
    {
        $cacheKey = 'treb_dla_office_phone_dir_v3';
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['by_key'], $cached['by_name'])) {
            return $cached;
        }

        $byKey = [];
        $byName = [];

        if (self::ampTokens('dla') === []) {
            $empty = ['by_key' => [], 'by_name' => []];
            Cache::put($cacheKey, $empty, 600);

            return $empty;
        }

        try {
            app()->instance('serik.live_treb_fallback', true);
            $url = 'https://query.ampre.ca/odata/Office?$filter='
                . rawurlencode('OfficePhone ne null')
                . '&$top=100&$select='
                . rawurlencode('OfficeKey,OfficeName,OfficePhone,OfficePhone2,Office800Phone');
            $response = self::ampRequest($url, 8, 1, 'dlaOfficeDir', null, 'dla');
            $rows = $response['data']['value'] ?? [];
            // Fallback: some DLA tokens reject OfficePhone filter — browse Office top N.
            if (! is_array($rows) || $rows === []) {
                $url = 'https://query.ampre.ca/odata/Office?$top=100&$select='
                    . rawurlencode('OfficeKey,OfficeName,OfficePhone,OfficePhone2,Office800Phone');
                $response = self::ampRequest($url, 8, 1, 'dlaOfficeDirBrowse', null, 'dla');
                $rows = $response['data']['value'] ?? [];
            }

            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $phone = null;
                    foreach (['OfficePhone', 'OfficePhone2', 'Office800Phone'] as $field) {
                        $raw = trim((string) ($row[$field] ?? ''));
                        if ($raw !== '' && preg_replace('/\D+/', '', $raw) !== '') {
                            $phone = $raw;
                            break;
                        }
                    }
                    if ($phone === null) {
                        continue;
                    }
                    $key = trim((string) ($row['OfficeKey'] ?? ''));
                    $name = trim((string) ($row['OfficeName'] ?? ''));
                    if ($key !== '') {
                        $byKey[$key] = $phone;
                    }
                    if ($name !== '') {
                        $norm = preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?? '';
                        if ($norm !== '') {
                            $byName[$norm] = $phone;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // fall through to empty / short cache
        }

        $out = ['by_key' => $byKey, 'by_name' => $byName];
        Cache::put($cacheKey, $out, $byKey === [] ? 600 : 86400);

        return $out;
    }

    /**
     * Resolve listing office phone for GHL Showings only → custom_objects.showings.listing_brokerage_phone.
     * IDX/VOW omit phones; DLA (TREB_AUTH3) exposes Office.OfficePhone (vendor-scoped).
     * Fast path: match office key/name against a once-cached DLA directory (no per-MLS Office HTTP).
     */
    public static function resolveListOfficePhoneForDetail(
        string $listingKey,
        ?string $officeKey = null,
        ?string $officeName = null
    ): ?string {
        $listingKey = strtoupper(trim($listingKey));
        $officeKey = $officeKey !== null ? trim($officeKey) : '';
        $officeName = $officeName !== null ? trim($officeName) : '';
        if ($listingKey === '' && $officeKey === '' && $officeName === '') {
            return null;
        }

        if (self::ampTokens('dla') === []) {
            return null;
        }

        $cacheKey = 'treb_list_office_phone_v5_dla_' . md5($listingKey . '|' . $officeKey . '|' . strtolower($officeName));
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if ($cached === false || $cached === null || $cached === '') {
                return null;
            }

            return is_string($cached) ? $cached : (string) $cached;
        }

        $dir = self::dlaOfficePhoneDirectory();
        if ($dir['by_key'] === [] && $dir['by_name'] === []) {
            Cache::put($cacheKey, false, 600);

            return null;
        }

        $match = static function () use ($dir, &$officeKey, &$officeName): ?string {
            if ($officeKey !== '' && isset($dir['by_key'][$officeKey])) {
                return $dir['by_key'][$officeKey];
            }
            if ($officeName !== '') {
                $norm = preg_replace('/[^a-z0-9]+/', '', strtolower($officeName)) ?? '';
                if ($norm !== '' && isset($dir['by_name'][$norm])) {
                    return $dir['by_name'][$norm];
                }
                // Soft contains (e.g. "SERIK REALTY INC." vs "SERIK REALTY INC")
                foreach ($dir['by_name'] as $nameNorm => $phone) {
                    if ($nameNorm !== '' && (str_contains($norm, $nameNorm) || str_contains($nameNorm, $norm))) {
                        return $phone;
                    }
                }
            }

            return null;
        };

        try {
            $hit = $match();
            if ($hit !== null) {
                Cache::put($cacheKey, $hit, 86400 * 14);

                return $hit;
            }

            // Only when IDX gave no office identity: one DLA Property probe (Serik listings).
            if ($listingKey !== '' && $officeKey === '' && $officeName === '') {
                app()->instance('serik.live_treb_fallback', true);
                $filter = rawurlencode("ListingKey eq '{$listingKey}'");
                $select = rawurlencode('ListingKey,ListOfficeKey,MainOfficeKey,ListOfficeName');
                $url = "https://query.ampre.ca/odata/Property?\$filter={$filter}&\$top=1&\$select={$select}";
                $response = self::ampRequest($url, 4, 1, 'dlaPropOfficeKey', $listingKey, 'dla');
                $row = $response['data']['value'][0] ?? null;
                if (is_array($row)) {
                    foreach (['ListOfficeKey', 'MainOfficeKey'] as $field) {
                        $v = trim((string) ($row[$field] ?? ''));
                        if ($v !== '') {
                            $officeKey = $v;
                            break;
                        }
                    }
                    $n = trim((string) ($row['ListOfficeName'] ?? ''));
                    if ($n !== '') {
                        $officeName = $n;
                    }
                    $hit = $match();
                    if ($hit !== null) {
                        Cache::put($cacheKey, $hit, 86400 * 14);

                        return $hit;
                    }
                }
            }
        } catch (\Throwable) {
            Cache::put($cacheKey, false, 300);

            return null;
        }

        // Not in DLA office directory (most IDX/VOW listing brokerages) — fail fast, no Office HTTP.
        Cache::put($cacheKey, false, 3600);

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $local
     * @return array<int, array<string, mixed>>
     */
    public static function fetchListingHistory(string $listingKey, ?array $local = null): array
    {
        // v6: sold/leased history price uses ClosePrice (sale), not ListPrice.
        $cacheKey = 'treb_listing_history_v6_' . strtoupper($listingKey);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        if (! self::canFetchRemoteAmp() || self::isPropertyDetailPageFetch()) {
            $record = self::ensureAmpRecord($listingKey, $local);

            if (! $record) {
                return [];
            }

            $record = self::enrichRecordAddress($record);
            $rows = self::fetchLocalDbHistory($record, $listingKey);

            $hasCurrent = false;
            foreach ($rows as $row) {
                if (strcasecmp((string) ($row['listing_id'] ?? ''), strtoupper($listingKey)) === 0) {
                    $hasCurrent = true;
                    break;
                }
            }

            if (! $hasCurrent) {
                array_unshift($rows, self::propertyToHistoryRow($record));
            }

            if ($rows === []) {
                $rows[] = self::propertyToHistoryRow($record);
            }

            $rows = self::filterListingHistoryForViewer(
                $rows,
                auth('account')->check() || auth()->check()
            );

            if ($rows !== []) {
                Cache::put($cacheKey, $rows, 1800);
            }

            return $rows;
        }

        return Cache::remember($cacheKey, 1800, function () use ($listingKey, $local) {
            $record = self::ensureAmpRecord($listingKey, $local);

            if (! $record) {
                return [];
            }

            $record = self::enrichRecordAddress($record);
            $rows = self::fetchUnitListingRows($record);

            // Prefer AMP history; only use local DB when AMP returns nothing
            if ($rows === []) {
                $rows = self::fetchLocalDbHistory($record, $listingKey);
            }

            // Current listing may be missing from AMP Property feed — still show it.
            $hasCurrent = false;
            foreach ($rows as $row) {
                if (strcasecmp((string) ($row['listing_id'] ?? ''), $listingKey) === 0) {
                    $hasCurrent = true;
                    break;
                }
            }
            if (! $hasCurrent) {
                array_unshift($rows, self::propertyToHistoryRow($record));
            }

            if ($rows === []) {
                $rows[] = self::propertyToHistoryRow($record);
            }

            $unique = [];
            foreach ($rows as $row) {
                $key = strtoupper((string) ($row['listing_id'] ?? '')) . '|' . ($row['date_start'] ?? '') . '|' . ($row['price'] ?? '');
                $unique[$key] = $row;
            }

            usort($unique, function ($a, $b) {
                return strcmp($b['date_start'] ?? '', $a['date_start'] ?? '');
            });

            $rows = array_values($unique);

            return self::filterListingHistoryForViewer(
                $rows,
                auth('account')->check() || auth()->check()
            );
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected static function dedupeHistoryRows(array $rows): array
    {
        $byListing = [];
        $anonymous = [];

        foreach ($rows as $row) {
            $listingId = strtoupper(trim((string) ($row['listing_id'] ?? '')));

            if ($listingId === '') {
                $anonymous[] = $row;
                continue;
            }

            if (! isset($byListing[$listingId])) {
                $byListing[$listingId] = $row;
                continue;
            }

            $byListing[$listingId] = self::mergeHistoryRows($byListing[$listingId], $row);
        }

        return array_merge(array_values($byListing), $anonymous);
    }

    /**
     * @param  array<string, mixed>  $primary
     * @param  array<string, mixed>  $secondary
     * @return array<string, mixed>
     */
    protected static function mergeHistoryRows(array $primary, array $secondary): array
    {
        $score = static function (array $row): int {
            $points = 0;

            if (! empty($row['date_start'])) {
                $points += 4;
            }

            if (! empty($row['price'])) {
                $points += 2;
            }

            if (! empty($row['date_end'])) {
                $points += 1;
            }

            return $points;
        };

        $winner = $score($primary) >= $score($secondary) ? $primary : $secondary;
        $loser = $winner === $primary ? $secondary : $primary;

        return array_merge($loser, $winner);
    }

    public static function isProtectedHistoryEvent(?string $event): bool
    {
        $event = strtolower(trim((string) $event));

        foreach (['sold', 'leased', 'expired', 'terminated', 'suspended'] as $needle) {
            if ($event !== '' && str_contains($event, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected static function historyPlaceholderLabel(?string $event): string
    {
        $event = strtolower((string) $event);

        if (str_contains($event, 'leas') || str_contains($event, 'rent')) {
            return 'Leased';
        }

        if (str_contains($event, 'terminated')) {
            return 'Terminated';
        }

        if (str_contains($event, 'expired')) {
            return 'Expired';
        }

        return 'Sold';
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function filterListingHistoryForViewer(array $rows, bool $authenticated): array
    {
        if ($authenticated || $rows === []) {
            return $rows;
        }

        $visible = [];
        $hidden = [];

        foreach ($rows as $row) {
            if (! empty($row['locked'])) {
                continue;
            }

            if (self::isProtectedHistoryEvent($row['event'] ?? null)) {
                $hidden[] = $row;
                continue;
            }

            $visible[] = $row;
        }

        foreach ($hidden as $row) {
            $visible[] = [
                'locked' => true,
                'date_start' => null,
                'date_end' => null,
                'price' => null,
                'event' => '(Sign in required) ' . self::historyPlaceholderLabel($row['event'] ?? null),
                'listing_id' => null,
            ];
        }

        usort($visible, function (array $a, array $b): int {
            $aLocked = ! empty($a['locked']);
            $bLocked = ! empty($b['locked']);

            if ($aLocked !== $bLocked) {
                return $aLocked <=> $bLocked;
            }

            return strcmp($b['date_start'] ?? '', $a['date_start'] ?? '');
        });

        return $visible;
    }

    public static function hasDisplayValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === '-') {
            return false;
        }

        if ($value === 'N/A' || $value === 'N' || $value === 'No') {
            return false;
        }

        return true;
    }

    public static function hasDetailFieldValue(mixed $value): bool
    {
        if ($value === null || $value === '' || $value === '-' || $value === []) {
            return false;
        }

        return true;
    }

    public static function formatYesNo(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        $normalized = strtolower(trim((string) $value));

        if (in_array($normalized, ['y', 'yes', '1', 'true'], true)) {
            return 'Yes';
        }

        if (in_array($normalized, ['n', 'no', '0', 'false'], true)) {
            return 'No';
        }

        return (string) $value;
    }

    public static function formatBedroomTotal(array $record, ?array $local = null): string
    {
        $total = (int) ($record['BedroomsTotal'] ?? 0);

        if ($total <= 0) {
            $above = (int) ($record['BedroomsAboveGrade'] ?? ($local['number_bedroom'] ?? 0));
            $below = (int) ($record['BedroomsBelowGrade'] ?? ($local['BedroomsBelowGrade'] ?? 0));
            $total = $above + $below;
        }

        return $total > 0 ? (string) $total : '-';
    }

    /**
     * @return array<int, string>
     */
    public static function buildBathroomDetailsList(array $record): array
    {
        $details = [];

        for ($i = 1; $i <= 5; $i++) {
            $count = $record['WashroomsType' . $i] ?? null;
            $pcs = $record['WashroomsType' . $i . 'Pcs'] ?? null;
            $level = $record['WashroomsType' . $i . 'Level'] ?? null;

            if (! $count && ! $pcs) {
                continue;
            }

            $line = trim(($count ?: '1') . ($pcs ? ', ' . $pcs . 'pc' : ''));

            if ($level) {
                $line .= ' ' . $level . ' floor';
            }

            $details[] = $line;
        }

        return $details;
    }

    public static function propertyDaysOnMarketValue(array $record, ?array $local = null): string
    {
        if (isset($record['CumulativeDaysOnMarket']) && is_numeric($record['CumulativeDaysOnMarket'])) {
            return max(0, (int) $record['CumulativeDaysOnMarket']) . ' days';
        }

        $listingDate = $record['OriginalEntryTimestamp'] ?? $record['ListingContractDate'] ?? ($local['created_at'] ?? null);

        if (! $listingDate) {
            return '-';
        }

        try {
            $start = \Carbon\Carbon::parse($listingDate)->startOfDay();

            return max(0, (int) $start->diffInDays(now()->startOfDay())) . ' days';
        } catch (\Throwable) {
            return '-';
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    protected static function fetchUnitPropertyRecords(array $record): array
    {
        $record = self::enrichRecordAddress($record);
        $filters = [];

        $streetNumber = trim((string) ($record['StreetNumber'] ?? ''));
        $unitNumber = self::historyUnitFromRecord($record);
        $pinExactCondoUnit = $unitNumber !== '' && self::isUnitToken($unitNumber);

        if ($streetNumber !== '') {
            $filters[] = "StreetNumber eq '" . str_replace("'", "''", $streetNumber) . "'";
        }

        if (! empty($record['StreetName']) && ! self::isStreetSuffixWord((string) $record['StreetName'])) {
            $filters[] = "StreetName eq '" . str_replace("'", "''", (string) $record['StreetName']) . "'";
        }

        // Condo/townhouse: exact unit. Freehold labels like "Unit A bsmt" vary
        // across TREB rows, so those are filtered client-side after the street query.
        if ($pinExactCondoUnit) {
            $filters[] = "UnitNumber eq '" . str_replace("'", "''", $unitNumber) . "'";
        }

        if (count($filters) < 2) {
            $line = self::formatDisplayAddress($record);
            if ($line !== '') {
                $filters = ["contains(UnparsedAddress,'" . str_replace("'", "''", $line) . "')"];
            }
        }

        if ($filters === []) {
            return [];
        }

        // v3: keep freehold unit labels such as "Unit A bsmt" instead of mixing the whole house.
        $unitCacheKey = 'treb_unit_records_v3_' . md5(json_encode([
            $record['StreetNumber'] ?? null,
            $record['StreetName'] ?? null,
            $record['UnitNumber'] ?? null,
        ]));
        $cachedRows = Cache::get($unitCacheKey);
        if (is_array($cachedRows)) {
            return $cachedRows;
        }

        $filter = implode(' and ', $filters);

        $select = implode(',', [
            'ListingKey', 'ListPrice', 'ClosePrice', 'OriginalListPrice', 'PreviousListPrice', 'PriceChangeTimestamp',
            'MlsStatus', 'TransactionType', 'PriorMlsStatus', 'ListingContractDate',
            'PurchaseContractDate', 'CloseDate', 'TerminatedDate', 'ExpirationDate', 'UnavailableDate',
            'ModificationTimestamp', 'UnparsedAddress', 'UnitNumber', 'StreetNumber', 'StreetName',
            'StreetSuffix', 'StreetDirPrefix', 'StreetDirSuffix',
        ]);

        $url = 'https://query.ampre.ca/odata/Property?'
            . "\$filter={$filter}"
            . '&$orderby=ListingContractDate desc'
            . '&$top=' . ($pinExactCondoUnit ? '50' : '100')
            . "&\$select={$select}";

        $valuesByKey = [];
        foreach (['historical', 'live'] as $profile) {
            $payload = self::ampGetFresh($url, 12, 2, $profile);
            foreach ($payload['value'] ?? [] as $item) {
                $key = strtoupper(trim((string) ($item['ListingKey'] ?? '')));
                if ($key !== '') {
                    $valuesByKey[$key] = $item;
                }
            }
        }

        if ($valuesByKey === []) {
            $rawUrl = 'https://query.ampre.ca/odata/Property?'
                . "\$filter={$filter}"
                . '&$orderby=ListingContractDate desc'
                . '&$top=' . ($pinExactCondoUnit ? '50' : '100');
            foreach (['historical', 'live'] as $profile) {
                $rawPayload = self::ampGetFresh($rawUrl, 12, 2, $profile);
                foreach ($rawPayload['value'] ?? [] as $item) {
                    $key = strtoupper(trim((string) ($item['ListingKey'] ?? '')));
                    if ($key !== '') {
                        $valuesByKey[$key] = $item;
                    }
                }
            }
        }

        $values = array_values($valuesByKey);

        $filtered = array_values(array_filter($values, function (array $item) use ($unitNumber, $streetNumber, $record) {
            $itemNumber = trim((string) ($item['StreetNumber'] ?? ''));
            if ($streetNumber !== '' && $itemNumber !== '' && $itemNumber !== $streetNumber) {
                return false;
            }

            $itemName = strtolower(trim((string) ($item['StreetName'] ?? '')));
            $streetName = strtolower(trim((string) ($record['StreetName'] ?? '')));
            if ($streetName !== '' && $itemName !== '' && $itemName !== $streetName) {
                return false;
            }

            $itemUnit = self::historyUnitFromRecord($item);
            if ($unitNumber !== '') {
                return self::historyUnitsMatch($itemUnit, $unitNumber);
            }

            return self::historyUnitIdentity($itemUnit) === '';
        }));

        Cache::put($unitCacheKey, $filtered, $filtered === [] ? 120 : 900);

        return $filtered;
    }

    /**
     * Same street/building AMP records without restricting to a single unit.
     *
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    protected static function fetchBuildingPropertyRecords(array $record): array
    {
        $record = self::enrichRecordAddress($record);
        $streetNumber = trim((string) ($record['StreetNumber'] ?? ''));
        $streetName = trim((string) ($record['StreetName'] ?? ''));

        if ($streetNumber === '' || $streetName === '' || self::isStreetSuffixWord($streetName)) {
            return [];
        }

        $filter = "StreetNumber eq '" . str_replace("'", "''", $streetNumber) . "'"
            . " and StreetName eq '" . str_replace("'", "''", $streetName) . "'";

        $url = 'https://query.ampre.ca/odata/Property?'
            . '$filter=' . rawurlencode($filter)
            . '&$orderby=ListingContractDate desc'
            . '&$top=20'
            . '&$select=' . rawurlencode(self::propertyDetailSelectFields());

        $payload = self::ampGetFresh($url, 12, 2);
        $values = $payload['value'] ?? [];

        if ($values === []) {
            return [];
        }

        return array_values(array_filter($values, function (array $item) use ($streetNumber, $streetName) {
            return trim((string) ($item['StreetNumber'] ?? '')) === $streetNumber
                && strcasecmp(trim((string) ($item['StreetName'] ?? '')), $streetName) === 0;
        }));
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    protected static function fetchLocalDbHistory(array $record, string $listingKey): array
    {
        $record = self::enrichRecordAddress($record);
        $streetNumber = trim((string) ($record['StreetNumber'] ?? ''));
        $streetName = trim((string) ($record['StreetName'] ?? ''));
        $unitNumber = self::historyUnitFromRecord($record);

        if ($streetNumber === '' || $streetName === '') {
            return [];
        }

        $city = self::normalizeCityForHistory($record['City'] ?? null);

        // Brief cache: same address+unit is hit by detail + map popup.
        // v10: freehold unit labels such as "Unit A bsmt" stay unit-exact.
        $cacheKey = 'serik_addr_hist_v10_' . md5(strtolower($streetNumber . '|' . $streetName . '|' . $unitNumber . '|' . $city));

        return Cache::remember($cacheKey, 300, function () use ($streetNumber, $streetName, $unitNumber, $city) {
            $filterRows = function ($candidates) use ($streetNumber, $streetName, $unitNumber, $city) {
                $rows = [];
                foreach ($candidates as $item) {
                    $parsed = self::enrichRecordAddress([
                        'UnparsedAddress' => $item->name,
                        'name' => $item->name,
                    ]);

                    $itemNumber = trim((string) ($parsed['StreetNumber'] ?? ''));
                    $itemName = strtolower(trim((string) ($parsed['StreetName'] ?? '')));
                    $itemUnit = self::historyUnitFromRecord($parsed + [
                        'UnparsedAddress' => $item->name,
                        'name' => $item->name,
                    ]);

                    if ($itemNumber !== $streetNumber || $itemName !== strtolower($streetName)) {
                        continue;
                    }

                    // Same street number/name exists in many cities — keep them apart.
                    $itemCity = self::normalizeCityForHistory($parsed['City'] ?? null);
                    if ($city !== '' && $itemCity !== '' && $itemCity !== $city) {
                        continue;
                    }

                    if ($unitNumber !== '') {
                        if (! self::historyUnitsMatch($itemUnit, $unitNumber)) {
                            continue;
                        }
                    } elseif (self::historyUnitIdentity($itemUnit) !== '') {
                        continue;
                    }

                    $rows[] = self::dbPropertyToHistoryRow($item, $parsed);
                }

                return $rows;
            };

            $cols = \Botble\RealEstate\Supports\PropertyFulltextSearch::HISTORY_COLUMNS;
            $search = app(\Botble\RealEstate\Services\PropertySearchService::class);
            $merged = [];

            $absorb = static function ($candidates) use (&$merged, $filterRows): void {
                foreach ($filterRows($candidates) as $row) {
                    $id = strtoupper(trim((string) ($row['listing_id'] ?? '')));
                    if ($id === '') {
                        $merged[] = $row;
                        continue;
                    }
                    $merged[$id] = $row;
                }
            };

            // 1) Meilisearch — fast, but may lag right after fresh AMP imports.
            $meiliIds = $search->searchStreetCandidateIds($streetNumber, $streetName, 100, [
                'unit' => $unitNumber !== '' ? $unitNumber : null,
            ]);
            if (is_array($meiliIds) && $meiliIds !== []) {
                $absorb($search->hydrateIds($meiliIds, $cols));
            }

            // When a unit is known, never widen to the whole building — that merged
            // other condos' sold history into the wrong detail page.

            // 2) MySQL FULLTEXT with required tokens — always merge (catches Meili lag +
            // purged AMP siblings that only exist locally after import).
            //
            // Two passes, because neither is a superset of the other:
            //   a) street + city + unit — the only way to reach one condo unit when the
            //      street number is too short for MySQL to require (e.g. "8 Hillcrest").
            //   b) street only — keeps rows whose name omits city/unit.
            $fulltext = \Botble\RealEstate\Supports\PropertyFulltextSearch::class;
            $ftAvailable = $fulltext::fulltextAvailable();
            $streetTokens = $fulltext::requiredTokenExpression($streetNumber, $streetName);
            $preciseTokens = $fulltext::requiredTokenExpression($streetNumber, $streetName, $city, $unitNumber);

            if ($ftAvailable && $preciseTokens !== '' && $preciseTokens !== $streetTokens) {
                $absorb(
                    $fulltext::applyRequiredTokensFulltext(
                        $fulltext::baseQuery($cols),
                        $streetNumber,
                        $streetName,
                        $city,
                        $unitNumber
                    )->orderByDesc('created_at')->limit(200)->get()
                );
            }

            if ($ftAvailable && $streetTokens !== '') {
                $absorb(
                    $fulltext::applyRequiredTokensFulltext(
                        $fulltext::baseQuery($cols),
                        $streetNumber,
                        $streetName
                    )->orderByDesc('created_at')->limit(200)->get()
                );
            }

            // 3) Relevance-ranked fallback for addresses whose tokens MySQL cannot
            // require (below innodb_ft_min_token_size / stopwords).
            if ($merged === [] && $ftAvailable) {
                $phrase = $fulltext::sanitizePhrase($streetNumber . ' ' . $streetName);
                if ($phrase !== '') {
                    $absorb(
                        $fulltext::applyFulltext($fulltext::baseQuery($cols), $phrase)
                            ->orderByDesc('created_at')
                            ->limit(80)
                            ->get()
                    );
                }
            }

            // Do NOT fall back to leading name LIKE here — under sync/geocode load that
            // scanned ~180k rows and blew the 60s PHP limit ("Something is broken").

            return array_values($merged);
        });
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    protected static function dbPropertyToHistoryRow(object $item, array $parsed): array
    {
        $mlsStatus = (string) ($item->MlsStatus ?? '');
        $isActive = \App\Support\MlsStatus::isPublicActive($mlsStatus);

        $dateEnd = null;
        if (! $isActive) {
            $dateEnd = $item->close_date
                ?? $item->purchase_contract_date
                ?? $item->listing_modified_at
                ?? $item->expire_date
                ?? null;
        }

        $price = $item->price ?? null;
        if (self::isSoldHistoryMlsStatus($mlsStatus) && isset($item->ClosePrice) && (float) $item->ClosePrice > 0) {
            $price = $item->ClosePrice;
        }

        return [
            'date_start' => self::formatDateValue($item->listing_contract_date ?? $item->created_at ?? null),
            'date_end' => self::formatDateValue($dateEnd),
            'price' => $price,
            'event' => self::eventLabel($mlsStatus ?: null, $item->TransactionType ?? null),
            'listing_id' => $item->external_id ?? $item->id,
            'address' => self::formatDisplayAddress($parsed),
            'unit_number' => self::historyUnitFromRecord($parsed + [
                'UnparsedAddress' => $item->name ?? ($parsed['UnparsedAddress'] ?? ''),
                'name' => $item->name ?? '',
            ]),
            'street_number' => trim((string) ($parsed['StreetNumber'] ?? '')),
            'street_name' => trim((string) ($parsed['StreetName'] ?? '')),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, array<string, mixed>>
     */
    public static function extractPriceChangesFromRecords(array $records): array
    {
        $changes = [];

        foreach ($records as $item) {
            $listingId = $item['ListingKey'] ?? null;
            $current = $item['ListPrice'] ?? null;
            $previous = $item['PreviousListPrice'] ?? null;
            $original = $item['OriginalListPrice'] ?? null;
            $priceChangeAt = self::formatDateValue($item['PriceChangeTimestamp'] ?? $item['ModificationTimestamp'] ?? null);
            $listedAt = self::formatDateValue($item['ListingContractDate'] ?? $item['OriginalEntryTimestamp'] ?? null);

            if ($previous !== null && $current !== null && (float) $previous !== (float) $current) {
                $changes[] = [
                    'date' => $priceChangeAt ?: $listedAt,
                    'old_price' => $previous,
                    'new_price' => $current,
                    'event' => 'Price Change',
                    'listing_id' => $listingId,
                ];
            }

            // AMP often omits PreviousListPrice but still returns OriginalListPrice
            // after a board price change (MlsStatus = Price Change).
            if (
                $original !== null
                && $current !== null
                && (float) $original !== (float) $current
                && (float) $original !== (float) ($previous ?? -1)
            ) {
                $changes[] = [
                    'date' => $priceChangeAt ?: $listedAt,
                    'old_price' => $original,
                    'new_price' => $current,
                    'event' => 'Price Change',
                    'listing_id' => $listingId,
                ];

                if ($listedAt) {
                    $changes[] = [
                        'date' => $listedAt,
                        'old_price' => null,
                        'new_price' => $original,
                        'event' => 'Listed',
                        'listing_id' => $listingId,
                    ];
                }
            }
        }

        return self::dedupePriceChangeRows($changes);
    }

    /**
     * Build price-change rows from local observation log (re_property_history).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function extractPriceChangesFromPropertyHistory(string $listingKey): array
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '' || ! \Illuminate\Support\Facades\Schema::hasTable('re_property_history')) {
            return [];
        }

        try {
            $rows = DB::table('re_property_history')
                ->where('external_id', $listingKey)
                ->where('event', 'price_change')
                ->orderByDesc('recorded_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get();
        } catch (\Throwable) {
            return [];
        }

        $changes = [];
        foreach ($rows as $row) {
            $changed = [];
            if (is_string($row->changed ?? null) && $row->changed !== '') {
                $decoded = json_decode($row->changed, true);
                $changed = is_array($decoded) ? $decoded : [];
            } elseif (is_array($row->changed ?? null)) {
                $changed = $row->changed;
            }

            $old = $changed['price']['old'] ?? null;
            $new = $changed['price']['new'] ?? ($row->price ?? null);
            if ($old === null || $new === null || (float) $old === (float) $new) {
                continue;
            }

            $date = self::formatDateValue($row->listing_modified_at ?? $row->recorded_at ?? null);

            $changes[] = [
                'date' => $date,
                'old_price' => $old,
                'new_price' => $new,
                'event' => 'Price Change',
                'listing_id' => $listingKey,
            ];
        }

        return self::dedupePriceChangeRows($changes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $changes
     * @return array<int, array<string, mixed>>
     */
    protected static function dedupePriceChangeRows(array $changes): array
    {
        $unique = [];
        foreach ($changes as $change) {
            $key = ($change['listing_id'] ?? '')
                . '|' . ($change['date'] ?? '')
                . '|' . ($change['old_price'] ?? '')
                . '|' . ($change['new_price'] ?? '')
                . '|' . ($change['event'] ?? '');
            $unique[$key] = $change;
        }

        $rows = array_values($unique);
        usort($rows, fn ($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

        return $rows;
    }

    /**
     * Build price-change rows from listing history when AMP price fields are missing.
     *
     * @param  array<int, array<string, mixed>>  $history
     * @return array<int, array<string, mixed>>
     */
    public static function extractPriceChangesFromHistory(array $history): array
    {
        if ($history === []) {
            return [];
        }

        $sorted = $history;
        usort($sorted, function ($a, $b) {
            return strcmp($a['date_start'] ?? '', $b['date_start'] ?? '');
        });

        $changes = [];

        for ($i = 1, $count = count($sorted); $i < $count; $i++) {
            $prev = $sorted[$i - 1];
            $curr = $sorted[$i];
            $oldPrice = $prev['price'] ?? null;
            $newPrice = $curr['price'] ?? null;

            if ($oldPrice === null || $newPrice === null) {
                continue;
            }

            if ((float) $oldPrice === (float) $newPrice) {
                continue;
            }

            $event = (string) ($curr['event'] ?? 'Price Change');
            if (stripos($event, 'price') === false) {
                $event = (float) $newPrice > (float) $oldPrice ? 'Price Increase' : 'Price Change';
            }

            $changes[] = [
                'date' => $curr['date_start'] ?? '',
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'event' => $event,
                'listing_id' => $curr['listing_id'] ?? null,
            ];
        }

        return self::dedupePriceChangeRows($changes);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function localPropertyArray(string $listingKey): ?array
    {
        $property = DB::table('re_properties')
            ->where('external_id', strtoupper($listingKey))
            ->first();

        if (! $property) {
            return null;
        }

        return self::dbRowToLocalArray($property);
    }

    /**
     * @return array<string, mixed>
     */
    public static function dbRowToLocalArray(object $property): array
    {
        return [
            'property_id' => $property->id,
            'name' => $property->name,
            'price' => $property->price,
            'ClosePrice' => $property->ClosePrice ?? null,
            'close_date' => $property->close_date ?? null,
            'CloseDate' => $property->close_date ?? null,
            'purchase_contract_date' => $property->purchase_contract_date ?? null,
            'PurchaseContractDate' => $property->purchase_contract_date ?? null,
            'square' => $property->square,
            'MlsStatus' => $property->MlsStatus,
            'TransactionType' => $property->TransactionType,
            'PropertySubType' => $property->PropertySubType,
            'broker' => $property->broker,
            'external_id' => $property->external_id,
            'created_at' => $property->created_at,
            'updated_at' => $property->updated_at,
            'listing_contract_date' => $property->listing_contract_date ?? null,
            'listing_modified_at' => $property->listing_modified_at ?? null,
            'image_val' => $property->image_val ?? null,
            'content' => $property->content ?? null,
            'ParkingSpaces' => $property->ParkingSpaces ?? null,
            'CoveredSpaces' => $property->CoveredSpaces ?? null,
            'number_bedroom' => $property->number_bedroom ?? null,
            'number_bathroom' => $property->number_bathroom ?? null,
            'BedroomsBelowGrade' => $property->BedroomsBelowGrade ?? null,
            'number_floor' => $property->number_floor ?? null,
            'Basement' => $property->Basement ?? null,
            'zip_code' => $property->zip_code ?? null,
        ];
    }

    /** @var array<string, array<string, mixed>> */
    private static array $factRecordMemo = [];

    /** @var array<string, bool> */
    private static array $scheduledThinHydrates = [];

    /**
     * Clear request-scoped TREB memoization for long-running Octane workers.
     */
    public static function flushStaticState(): void
    {
        self::$factRecordMemo = [];
        self::$scheduledThinHydrates = [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function resolveFactRecordForDetail(string $listingKey, ?array $local = null, ?array $preferredAmp = null): array
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($preferredAmp === null && isset(self::$factRecordMemo[$listingKey])) {
            return self::$factRecordMemo[$listingKey];
        }

        $local ??= self::localPropertyArray($listingKey) ?? [];

        // Prefer rich AMP snapshot/cache over the sparse local DB mapping.
        if ($preferredAmp) {
            $record = self::enrichRecordAddress($preferredAmp);
        } else {
            $cached = Cache::get('treb_property_record_raw_v1_' . $listingKey);
            if (is_array($cached) && $cached !== []) {
                $record = self::enrichRecordAddress($cached);
            } else {
                $snapshot = self::loadStoredAmpSnapshot($listingKey);
                $record = is_array($snapshot) && $snapshot !== []
                    ? self::enrichRecordAddress($snapshot)
                    : [];
            }
        }

        $localRecord = $local !== [] ? self::recordFromLocal($local, $listingKey) : [];

        if ($record === []) {
            $record = $localRecord;
        } elseif ($localRecord !== []) {
            foreach ($localRecord as $field => $value) {
                $currentEmpty = ! array_key_exists($field, $record)
                    || $record[$field] === null
                    || $record[$field] === ''
                    || $record[$field] === [];
                if ($currentEmpty && $value !== null && $value !== '' && $value !== []) {
                    $record[$field] = $value;
                }
            }
        }

        if ($record === []) {
            return [];
        }

        $record = self::enrichRecordAddress($record);
        $record['ListingKey'] = $record['ListingKey'] ?? $listingKey;
        $record = self::applyMissingTaxFacts($record, $listingKey);

        if ($local) {
            foreach ([
                'City', 'CityRegion', 'PostalCode', 'StreetNumber', 'StreetName',
                'StreetSuffix', 'UnitNumber', 'UnparsedAddress', 'TaxAnnualAmount',
                'LotWidth', 'LotDepth', 'ArchitecturalStyle', 'Basement',
            ] as $field) {
                $currentEmpty = ! array_key_exists($field, $record) || $record[$field] === null || $record[$field] === '' || $record[$field] === [];
                if ($currentEmpty && ! empty($local[$field])) {
                    $record[$field] = $local[$field];
                }
            }
        }

        // Never block property-page SSR on live AMP (php artisan serve waits on
        // terminate/afterResponse). Thin records + sold rows missing ClosePrice
        // warm in the background via queue when available.
        if (self::isThinDetailFactRecord($record) && self::shouldHydrateThinDetailRecord()) {
            self::scheduleThinDetailHydrate($listingKey);
        }

        if ($preferredAmp === null) {
            self::$factRecordMemo[$listingKey] = $record;
        }

        return $record;
    }

    /**
     * MLS tax is often absent from the stored snapshot. Read TaxAnnualAmount
     * and TaxYear from the same AMP feed, once, and keep the result cached.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function applyMissingTaxFacts(array $record, string $listingKey): array
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '' || ! empty($record['TaxAnnualAmount'])) {
            return $record;
        }

        $cacheKey = 'treb_tax_facts_v2_' . $listingKey;
        $cached = Cache::get($cacheKey);
        if (! is_array($cached)) {
            $cached = self::fetchTaxFactsFromAmp($listingKey, (string) ($record['MlsStatus'] ?? ''));
            $hasAmount = ($cached['amount'] ?? null) !== null && $cached['amount'] !== '';
            $ttl = $hasAmount ? 86400 * 14 : (! empty($cached['ok']) ? 21600 : 600);
            Cache::put($cacheKey, $cached, $ttl);
        }

        $amount = $cached['amount'] ?? null;
        if ($amount === null || $amount === '') {
            return $record;
        }

        $record['TaxAnnualAmount'] = $amount;
        $year = $cached['year'] ?? null;
        if ($year !== null && $year !== '' && empty($record['TaxYear'])) {
            $record['TaxYear'] = $year;
        }

        return $record;
    }

    /**
     * @return array{amount: mixed, year: mixed, ok: bool}
     */
    private static function fetchTaxFactsFromAmp(string $listingKey, string $status): array
    {
        $empty = ['amount' => null, 'year' => null, 'ok' => false];
        $soldLike = in_array(strtolower(trim($status)), [
            'sold', 'leased', 'sold conditional', 'sold conditional escape', 'leased conditional',
            'expired', 'terminated', 'suspended',
        ], true);
        $profiles = $soldLike ? ['historical', 'live'] : ['live', 'historical'];
        $alreadyLive = app()->bound('serik.live_treb_fallback') && app('serik.live_treb_fallback');

        if (! $alreadyLive) {
            app()->instance('serik.live_treb_fallback', true);
        }

        try {
            $sawOk = false;
            foreach ($profiles as $profile) {
                $url = 'https://query.ampre.ca/odata/Property?'
                    . '$filter=' . rawurlencode("ListingKey eq '{$listingKey}'")
                    . '&$top=1&$select=' . rawurlencode('ListingKey,TaxAnnualAmount,TaxYear');
                $result = self::ampRequest($url, 6, 1, 'taxFacts', $listingKey, $profile);
                if (empty($result['ok'])) {
                    continue;
                }
                $sawOk = true;
                $item = $result['data']['value'][0] ?? null;
                if (! is_array($item)) {
                    continue;
                }
                $amount = $item['TaxAnnualAmount'] ?? null;
                if ($amount === null || $amount === '') {
                    continue;
                }

                return [
                    'amount' => $amount,
                    'year' => $item['TaxYear'] ?? null,
                    'ok' => true,
                ];
            }

            $empty['ok'] = $sawOk;

            return $empty;
        } catch (\Throwable) {
            return $empty;
        } finally {
            if (! $alreadyLive) {
                try {
                    app()->forgetInstance('serik.live_treb_fallback');
                } catch (\Throwable) {
                }
            }
        }
    }

    private static function scheduleThinDetailHydrate(string $listingKey): void
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '' || isset(self::$scheduledThinHydrates[$listingKey])) {
            return;
        }
        self::$scheduledThinHydrates[$listingKey] = true;

        // The static flag dies with the PHP request. Without this, every
        // property-page view queued another copy onto `low`.
        try {
            if (! Cache::add('serik:thin-hydrate:' . $listingKey, 1, 900)) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        $runner = static function () use ($listingKey): void {
            try {
                $cached = Cache::get('treb_property_record_raw_v1_' . $listingKey);
                if (is_array($cached) && $cached !== [] && ! self::isThinDetailFactRecord($cached)) {
                    return;
                }
                $snap = self::loadStoredAmpSnapshot($listingKey);
                if (is_array($snap) && $snap !== [] && ! self::isThinDetailFactRecord($snap)) {
                    return;
                }
            } catch (\Throwable) {
            }

            try {
                app()->instance('serik.live_treb_fallback', true);
                $item = self::fetchAmpPropertyForResync($listingKey);
                // Persist ClosePrice / sold dates onto re_properties so SSR header
                // can show sold price on the next request (and after cache clears).
                if (is_array($item) && $item !== []) {
                    try {
                        self::importAmpHistoryListing($item, false);
                    } catch (\Throwable) {
                    }
                }
            } catch (\Throwable) {
            } finally {
                try {
                    app()->forgetInstance('serik.live_treb_fallback');
                } catch (\Throwable) {
                }
            }
        };

        try {
            // afterResponse() uses dispatchSync in terminate() and blocks
            // php artisan serve until AMP finishes. Prefer the real queue.
            if (config('queue.default') === 'sync') {
                return;
            }
            dispatch($runner)->onQueue(\App\Support\SerikQueue::low());
        } catch (\Throwable) {
            // Never fall back to sync terminating AMP on the web request.
        }
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function isThinDetailFactRecord(array $record): bool
    {
        $status = (string) ($record['MlsStatus'] ?? $record['StandardStatus'] ?? '');
        // Sold/leased without ClosePrice must rehydrate — otherwise the detail
        // header permanently shows list price only (no sold price / sold-on date).
        if (self::isSoldHistoryMlsStatus($status)) {
            $close = $record['ClosePrice'] ?? null;
            if ($close === null || $close === '' || (float) $close <= 0) {
                return true;
            }
        }

        $signals = [
            'TaxAnnualAmount',
            'ArchitecturalStyle',
            'LotWidth',
            'LotDepth',
            'HeatType',
            'Cooling',
            'GarageType',
            'CityRegion',
            'WaterSource',
            'Sewer',
            'ConstructionMaterials',
            'DirectionFaces',
        ];

        $present = 0;
        foreach ($signals as $field) {
            if (! array_key_exists($field, $record)) {
                continue;
            }
            $value = $record[$field];
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $present++;
        }

        return $present < 3;
    }

    private static function shouldHydrateThinDetailRecord(): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }

        try {
            $request = request();
        } catch (\Throwable) {
            return false;
        }

        if (! $request || ! $request->isMethod('GET') || $request->ajax()) {
            return false;
        }

        $slugPrefix = \Botble\Slug\Facades\SlugHelper::getPrefix(
            \Botble\RealEstate\Models\Property::class,
            'properties'
        ) ?: 'properties';

        return $request->is($slugPrefix . '/*');
    }

    public static function persistAmpSnapshot(string $listingKey, array $ampRecord): void
    {
        $listingKey = strtoupper(trim($listingKey));
        $ampRecord = self::enrichRecordAddress($ampRecord);

        if ($listingKey === '' || $ampRecord === []) {
            return;
        }

        Cache::put('treb_property_record_raw_v1_' . $listingKey, $ampRecord, 86400 * 14);
        Cache::put('treb_property_record_v5_' . $listingKey, $ampRecord, 86400 * 14);

        $property = DB::table('re_properties')->where('external_id', $listingKey)->first();

        if (! $property) {
            return;
        }

        $json = json_encode($ampRecord, JSON_UNESCAPED_UNICODE);
        $referenceType = 'Botble\\RealEstate\\Models\\Property';
        $existing = DB::table('meta_boxes')
            ->where('reference_type', $referenceType)
            ->where('reference_id', $property->id)
            ->where('meta_key', 'amp_snapshot')
            ->first();

        if ($existing) {
            DB::table('meta_boxes')->where('id', $existing->id)->update(['meta_value' => $json]);
        } else {
            DB::table('meta_boxes')->insert([
                'reference_type' => $referenceType,
                'reference_id' => $property->id,
                'meta_key' => 'amp_snapshot',
                'meta_value' => $json,
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function loadStoredAmpSnapshot(string $listingKey): ?array
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($listingKey === '') {
            return null;
        }

        $cached = Cache::get('treb_property_record_raw_v1_' . $listingKey);
        if (is_array($cached) && $cached !== []) {
            return self::enrichRecordAddress($cached);
        }

        $property = DB::table('re_properties')->where('external_id', $listingKey)->first();

        if (! $property) {
            return null;
        }

        $row = DB::table('meta_boxes')
            ->where('reference_type', 'Botble\\RealEstate\\Models\\Property')
            ->where('reference_id', $property->id)
            ->where('meta_key', 'amp_snapshot')
            ->first();

        if (! $row || empty($row->meta_value)) {
            return null;
        }

        $decoded = json_decode((string) $row->meta_value, true);

        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        Cache::put('treb_property_record_raw_v1_' . $listingKey, $decoded, 86400 * 14);
        Cache::put('treb_property_record_v5_' . $listingKey, $decoded, 86400 * 14);

        return self::enrichRecordAddress($decoded);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    protected static function fetchUnitListingRows(array $record): array
    {
        $rows = [];

        foreach (self::fetchUnitPropertyRecords($record) as $item) {
            $rows[] = self::propertyToHistoryRow($item);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected static function propertyToHistoryRow(array $item): array
    {
        $item = self::enrichRecordAddress($item);
        $mlsStatus = strtolower((string) ($item['MlsStatus'] ?? ''));
        $standardStatus = strtolower((string) ($item['StandardStatus'] ?? ''));
        $isActive = $standardStatus === 'active'
            || in_array($mlsStatus, ['new', 'active', 'ext', 'price change', 'active under contract'], true);

        $dateEnd = null;
        if (! $isActive) {
            $dateEnd = $item['PurchaseContractDate']
                ?? $item['CloseDate']
                ?? $item['TerminatedDate']
                ?? $item['ExpirationDate']
                ?? $item['UnavailableDate']
                ?? null;
        }

        $event = self::eventLabel($item['MlsStatus'] ?? null, $item['TransactionType'] ?? null);

        if (($item['PriorMlsStatus'] ?? '') === 'Price Change' && ($item['MlsStatus'] ?? '') === 'New') {
            $event = $item['TransactionType'] ?? 'For Sale';
        }

        $unit = self::historyUnitFromRecord($item);

        // Sold/leased history must show ClosePrice (actual sale), not ListPrice.
        $mlsStatusRaw = (string) ($item['MlsStatus'] ?? '');
        $price = $item['ListPrice'] ?? null;
        if (self::isSoldHistoryMlsStatus($mlsStatusRaw) && isset($item['ClosePrice']) && (float) $item['ClosePrice'] > 0) {
            $price = $item['ClosePrice'];
        } elseif ($price === null || $price === '' || (float) $price <= 0) {
            $price = $item['ClosePrice'] ?? null;
        }

        return [
            'date_start' => self::formatDateValue($item['ListingContractDate'] ?? $item['OriginalEntryTimestamp'] ?? null),
            'date_end' => self::formatDateValue($dateEnd),
            'price' => $price,
            'event' => $event,
            'listing_id' => $item['ListingKey'] ?? null,
            'address' => self::formatDisplayAddress($item),
            'unit_number' => $unit,
            'street_number' => trim((string) ($item['StreetNumber'] ?? '')),
            'street_name' => trim((string) ($item['StreetName'] ?? '')),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function fetchPriceChanges(string $listingKey): array
    {
        $listingKey = strtoupper($listingKey);
        $cacheKey = 'treb_price_changes_v6_' . $listingKey;
        $local = self::localPropertyArray($listingKey);

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        // Always start with local observation log — never blank the tab just because
        // SSR skips remote AMP (that previously pinned Price Changes (0)).
        $localChanges = self::extractPriceChangesFromPropertyHistory($listingKey);

        if (self::shouldSkipRemoteAmpFetch()) {
            if ($localChanges !== []) {
                Cache::put($cacheKey, $localChanges, 1800);

                return $localChanges;
            }

            // Never run fetchListingHistory on HTML SSR — rural address FULLTEXT/Meili
            // scans can take 10–20s+ and tip IIS into HTTP 500. Warm after response.
            self::schedulePriceChangesWarm($listingKey, $local, $cacheKey);

            return $localChanges;
        }

        try {
            $resolved = Cache::remember($cacheKey, 1800, function () use ($listingKey, $local, $localChanges): array {
                $changes = $localChanges;

                $record = self::fetchPropertyRecord($listingKey) ?: self::fetchPropertyRecordRaw($listingKey);
                if ($record) {
                    $record = self::enrichRecordAddress($record);
                    $candidates = self::fetchUnitPropertyRecords($record);
                    if ($candidates === []) {
                        $candidates = [$record];
                    }
                    $changes = array_merge($changes, self::extractPriceChangesFromRecords($candidates));
                }

                if ($changes === []) {
                    $history = self::fetchListingHistory($listingKey, $local);
                    $changes = array_merge($changes, self::extractPriceChangesFromHistory($history));
                } else {
                    // Still merge sibling diffs so multi-listing address timelines appear.
                    try {
                        $history = self::fetchListingHistory($listingKey, $local);
                        $changes = array_merge($changes, self::extractPriceChangesFromHistory($history));
                    } catch (\Throwable) {
                    }
                }

                return self::dedupePriceChangeRows($changes);
            });

            // Do not permanently cache an empty miss — allow a later warm to fill.
            if ($resolved === []) {
                Cache::forget($cacheKey);
            }

            return $resolved;
        } catch (\Throwable $e) {
            try {
                report($e);
            } catch (\Throwable) {
            }

            return $localChanges;
        }
    }

    protected static function schedulePriceChangesWarm(string $listingKey, ?array $local, string $cacheKey): void
    {
        if (! Cache::add('serik:price-warm:' . $listingKey, 1, 900)) {
            return;
        }

        dispatch(function () use ($listingKey, $local, $cacheKey): void {
            $existing = Cache::get($cacheKey);
            if (is_array($existing) && $existing !== []) {
                return;
            }

            \App\Support\AmpRequestBudget::useShort();
            try {
                $localChanges = self::extractPriceChangesFromPropertyHistory($listingKey);
                $changes = $localChanges;

                $record = self::fetchPropertyRecord($listingKey) ?: self::fetchPropertyRecordRaw($listingKey);
                    if ($record) {
                        $record = self::enrichRecordAddress($record);
                        $candidates = self::fetchUnitPropertyRecords($record);
                        if ($candidates === []) {
                            $candidates = [$record];
                        }
                    $changes = array_merge($changes, self::extractPriceChangesFromRecords($candidates));
                    }

                    $history = self::fetchListingHistory($listingKey, $local);
                $changes = array_merge($changes, self::extractPriceChangesFromHistory($history));
                $changes = self::dedupePriceChangeRows($changes);

                if ($changes !== []) {
                    Cache::put($cacheKey, $changes, 1800);
                }
            } catch (\Throwable $e) {
                try {
                    report($e);
                } catch (\Throwable) {
                }
            } finally {
                \App\Support\AmpRequestBudget::reset();
            }
        })->onQueue(\App\Support\SerikQueue::low());
    }

    /**
     * Single cached payload for map popup (one HTTP round-trip, shared history fetch).
     *
     * @param  array<string, mixed>|null  $local
     * @return array<string, mixed>
     */
    public static function fetchMapPopupBundle(string $listingKey, ?array $local = null): array
    {
        $listingKey = strtoupper($listingKey);
        $cacheKey = 'treb_map_popup_bundle_v3_' . $listingKey;

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $local ??= self::localPropertyArray($listingKey);

        $historyCacheKey = 'treb_listing_history_detail_v8_' . $listingKey . '_guest';
        $history = Cache::get($historyCacheKey);
        if (! is_array($history)) {
            $history = self::fetchListingHistoryForDetail($listingKey, $local);
        }

        $record = self::resolveFactRecordForDetail($listingKey, $local);

        $priceChanges = self::dedupePriceChangeRows(array_merge(
            self::extractPriceChangesFromPropertyHistory($listingKey),
            self::extractPriceChangesFromHistory($history)
        ));
        if ($priceChanges === []) {
            $priceCached = Cache::get('treb_price_changes_v6_' . $listingKey)
                ?? Cache::get('treb_price_changes_v5_' . $listingKey);
            if (is_array($priceCached)) {
                $priceChanges = $priceCached;
            }
        }

        $imageVal = $local['image_val'] ?? $local['image'] ?? null;
        $images = self::getPropertyImages($listingKey, is_string($imageVal) ? $imageVal : null, false);

        $description = '';
        if (! empty($local['content'])) {
            $description = strip_tags((string) $local['content']);
        } elseif (! empty($record['PublicRemarks'])) {
            $description = (string) $record['PublicRemarks'];
        }

        if ($record) {
            $record['display_address'] = self::formatDisplayAddress($record);
            $record['display_location'] = self::formatLocationLine($record);
        }

        $bundle = [
            'success' => true,
            'data' => $record,
            'key_facts' => $record ? self::buildKeyFacts($record, $local) : [],
            'property_details' => $record ? self::buildPropertyDetails($record, $local) : [],
            'description' => $description,
            'listing_history' => self::filterListingHistoryForViewer(
                $history,
                auth('account')->check() || auth()->check()
            ),
            'price_changes' => $priceChanges,
            'rooms' => self::fetchPropertyRoomsForDetail($listingKey),
            'images' => $images,
            'property_id' => $local['property_id'] ?? null,
            'is_locked' => false,
        ];

        Cache::put($cacheKey, $bundle, 3600);

        return $bundle;
    }

    /**
     * Local DB + AMP cache only — no live TREB calls (map popup fast path).
     *
     * @param  array<string, mixed>|null  $local
     * @return array<int, array<string, mixed>>
     */
    public static function fetchListingHistoryFast(string $listingKey, ?array $local = null): array
    {
        $listingKey = strtoupper($listingKey);
        $record = self::resolveMapPopupRecordFast($listingKey, $local);

        if (! $record) {
            return [];
        }

        $rows = self::fetchLocalDbHistory($record, $listingKey);

        $hasCurrent = false;
        foreach ($rows as $row) {
            if (strcasecmp((string) ($row['listing_id'] ?? ''), $listingKey) === 0) {
                $hasCurrent = true;
                break;
            }
        }
        if (! $hasCurrent) {
            array_unshift($rows, self::propertyToHistoryRow($record));
        }

        if ($rows !== []) {
            Cache::put('treb_listing_history_v6_' . $listingKey, $rows, 3600);
        }

        return self::filterListingHistoryForViewer(
            $rows,
            auth('account')->check() || auth()->check()
        );
    }

    /**
     * Cache/local record only — skips slow address-wide AMP lookups.
     *
     * @param  array<string, mixed>|null  $local
     * @return array<string, mixed>|null
     */
    public static function resolveMapPopupRecordFast(string $listingKey, ?array $local = null): ?array
    {
        $record = self::fetchPropertyRecord($listingKey) ?: self::fetchPropertyRecordRaw($listingKey);

        if (! $record && $local) {
            $record = self::enrichRecordAddress(self::recordFromLocal($local, $listingKey));
        }

        return $record;
    }

    /**
     * Fast AMP record for map popup — cache/local only, no live refresh.
     *
     * @param  array<string, mixed>|null  $local
     * @return array<string, mixed>|null
     */
    private static function resolveMapPopupRecord(string $listingKey, ?array $local = null): ?array
    {
        return self::resolveMapPopupRecordFast($listingKey, $local);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>|null  $local
     * @return array<string, mixed>
     */
    public static function buildKeyFacts(array $record, ?array $local = null): array
    {
        $record = self::enrichRecordAddress($record);
        $normalizedSquare = self::normalizeSquareStorage($record['LivingAreaRange'] ?? ($local['square'] ?? null));
        $listingDate = $record['ListingContractDate'] ?? ($local['created_at'] ?? null);
        $style = self::formatListValue($record['ArchitecturalStyle'] ?? null);
        $propertyType = $record['PropertySubType'] ?? ($local['PropertySubType'] ?? '-');
        if ($style !== '-' && $propertyType !== '-') {
            $propertyType .= ', ' . $style;
        }

        $dataSource = $record['SourceSystemName'] ?? $record['OriginatingSystemName'] ?? null;
        if (! $dataSource) {
            $dataSource = 'PROPTX';
        }

        // Relative "Listed on" value for the facts table (label already says
        // "Listed on"), e.g. Today / This week / This month / June 2026.
        $listedRelative = self::relativeListedLabel($listingDate, '');
        $listedRelative = $listedRelative !== '' ? ucfirst($listedRelative) : '-';

        return [
            'tax' => isset($record['TaxAnnualAmount'])
                ? '$' . number_format((float) $record['TaxAnnualAmount']) . ' / ' . ($record['TaxYear'] ?? '-')
                : '-',
            'property_type' => $propertyType,
            'building_age' => $record['ApproximateAge'] ?? $record['YearBuilt'] ?? '-',
            'size' => self::formatSizeLabel(array_merge($record, [
                'LivingAreaRange' => $normalizedSquare,
                'square' => $normalizedSquare,
            ]), $local),
            'lot_size' => self::formatLotSize($record),
            'parking' => self::formatParkingLabel($record, $local),
            'basement' => self::formatListValue($record['Basement'] ?? null),
            'listing_number' => $record['ListingKey'] ?? ($local['external_id'] ?? '-'),
            'data_source' => $dataSource,
            'brokerage' => $record['ListOfficeName'] ?? ($local['broker'] ?? '-'),
            'days_on_market' => self::daysOnMarketValue($record, $local),
            'property_days_on_market' => isset($record['CumulativeDaysOnMarket']) && is_numeric($record['CumulativeDaysOnMarket'])
                ? max(0, (int) $record['CumulativeDaysOnMarket']) . ' days'
                : '-',
            'status_change' => self::formatRelativeTime($record['ModificationTimestamp'] ?? null),
            'listed_on' => $listedRelative,
            'updated_on' => self::formatDateValue($record['ModificationTimestamp'] ?? null) ?? '-',
            'bedrooms' => self::formatBedroomLabel($record, $local),
            'bathrooms' => $record['BathroomsTotalInteger'] ?? ($local['number_bathroom'] ?? '-'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildPropertyDetails(array $record, ?array $local = null): array
    {
        $record = self::enrichRecordAddress($record);
        $bathDetails = self::buildBathroomDetailsList($record);
        $structures = self::formatListValue($record['OtherStructures'] ?? null);
        $exterior = self::formatListValue($record['ExteriorFeatures'] ?? null);
        $propertyFeatures = $structures !== '-' && $exterior !== '-'
            ? $structures . ', ' . $exterior
            : ($structures !== '-' ? $structures : $exterior);
        $water = self::formatListValue($record['WaterSource'] ?? null);
        $petsAllowed = self::formatListValue($record['PetsAllowed'] ?? null);

        return [
            'property_type' => $record['PropertySubType'] ?? ($local['PropertySubType'] ?? '-'),
            'style' => self::formatArchitecturalStyle($record, $local),
            'fronting_on' => $record['DirectionFaces'] ?? '-',
            'community' => self::formatRegionLabel($record['CityRegion'] ?? null) ?: '-',
            'municipality' => self::formatCityLabel($record['City'] ?? null) ?: '-',
            'bedrooms' => self::formatBedroomTotal($record, $local),
            'bathrooms' => $record['BathroomsTotalInteger'] ?? ($local['number_bathroom'] ?? '-'),
            'bathrooms_details' => $bathDetails,
            'bathrooms_detail' => $bathDetails !== [] ? implode(' · ', $bathDetails) : '-',
            'basement' => self::formatListValue($record['Basement'] ?? null),
            'basement_type' => self::formatListValue($record['Basement'] ?? null),
            'kitchens' => $record['KitchensTotal'] ?? '-',
            'rooms' => $record['RoomsTotal'] ?? '-',
            'family_room' => self::formatYesNo($record['DenFamilyroomYN'] ?? null),
            'fireplace' => self::formatYesNo($record['FireplaceYN'] ?? null),
            'water' => $water,
            'cooling' => self::formatListValue($record['Cooling'] ?? null),
            'heating_type' => self::formatListValue($record['HeatType'] ?? null),
            'heating_fuel' => self::formatListValue($record['HeatSource'] ?? null),
            'size' => self::formatSizeLabel($record, $local),
            'structures' => $structures,
            'construction' => self::formatListValue($record['ConstructionMaterials'] ?? null),
            'driveway' => self::formatListValue($record['Driveway'] ?? null),
            'garage_type' => $record['GarageType'] ?? '-',
            'garage' => $record['CoveredSpaces'] ?? ($local['CoveredSpaces'] ?? '-'),
            'parking_places' => $record['ParkingSpaces'] ?? ($local['ParkingSpaces'] ?? '-'),
            'parking_total' => $record['ParkingTotal'] ?? '-',
            'property_features' => $propertyFeatures,
            'pets_allowed' => $petsAllowed,
            'sewer' => self::formatListValue($record['Sewer'] ?? null),
            'frontage' => isset($record['LotWidth']) ? rtrim(rtrim(number_format((float) $record['LotWidth'], 2, '.', ''), '0'), '.') : ($record['FrontageLength'] ?? '-'),
            'depth' => isset($record['LotDepth']) ? rtrim(rtrim(number_format((float) $record['LotDepth'], 2, '.', ''), '0'), '.') : '-',
            'lot_size' => self::formatLotSize($record),
            'lot_size_code' => self::formatLotSize($record) !== '-' ? 'Feet' : '-',
            'cross_street' => $record['CrossStreet'] ?? '-',
            'listed_line' => ! empty($record['ListPrice']) && ! empty($record['ListingContractDate'])
                ? 'Property listed for $' . number_format((float) $record['ListPrice']) . ' on ' . (self::formatDateValue($record['ListingContractDate']) ?? '-')
                : null,
        ];
    }

    /**
     * Listing-history API. Page HTML stays a one-row stub; this call reads the
     * same-address TREB rows (and local siblings) and caches them.
     *
     * @param  array<string, mixed>|null  $local
     * @return array<int, array<string, mixed>>
     */
    public static function fetchListingHistoryNow(string $listingKey, ?array $local = null): array
    {
        $listingKey = strtoupper(trim($listingKey));
        $authenticated = auth('account')->check() || auth()->check();
        $cacheKey = 'treb_listing_history_detail_v13_' . $listingKey . ($authenticated ? '_auth' : '_guest');

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            if ($authenticated && self::historyPayloadLooksGuestLocked($cached)) {
                Cache::forget($cacheKey);
            } else {
                return $cached;
            }
        }

        $alreadyLive = app()->bound('serik.live_treb_fallback') && app('serik.live_treb_fallback');
        if (! $alreadyLive) {
            app()->instance('serik.live_treb_fallback', true);
        }

        try {
            return self::computeListingHistoryForDetail($listingKey, $local, null, $authenticated, $cacheKey);
        } finally {
            if (! $alreadyLive) {
                try {
                    app()->forgetInstance('serik.live_treb_fallback');
                } catch (\Throwable) {
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $local
     * @param  array<string, mixed>|null  $ampRecord
     * @return array<int, array<string, mixed>>
     */
    public static function fetchListingHistoryForDetail(string $listingKey, ?array $local = null, ?array $ampRecord = null): array
    {
        $listingKey = strtoupper(trim($listingKey));
        $authenticated = auth('account')->check() || auth()->check();
        // v13: freehold unit labels such as "Unit A bsmt" stay unit-exact.
        $cacheKey = 'treb_listing_history_detail_v13_' . $listingKey . ($authenticated ? '_auth' : '_guest');

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            // Defend against older poisoned `_auth` payloads that still contain locks.
            if ($authenticated && self::historyPayloadLooksGuestLocked($cached)) {
                Cache::forget($cacheKey);
            } else {
                return $cached;
            }
        }

        if (self::shouldSkipRemoteAmpFetch()) {
            $record = $ampRecord ?: self::resolveFactRecordForDetail($listingKey, $local);
            if ($record === []) {
                self::scheduleListingHistoryWarm($listingKey, $local, $ampRecord, $cacheKey);

                return [];
            }

            $stub = self::filterListingHistoryForViewer(
                [self::propertyToHistoryRow(self::enrichRecordAddress($record))],
                $authenticated
            );

            self::scheduleListingHistoryWarm($listingKey, $local, $ampRecord ?: $record, $cacheKey);

            return $stub;
        }

        return self::computeListingHistoryForDetail($listingKey, $local, $ampRecord, $authenticated, $cacheKey);
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    public static function historyPayloadLooksGuestLocked(array $rows): bool
    {
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (! empty($row['locked'])) {
                return true;
            }
            $event = (string) ($row['event'] ?? '');
            if (str_contains($event, 'Sign in required')) {
                return true;
            }
        }

        return false;
    }

    protected static function scheduleListingHistoryWarm(
        string $listingKey,
        ?array $local,
        ?array $ampRecord,
        string $cacheKey
    ): void {
        if (! Cache::add('serik:history-warm:' . md5($cacheKey), 1, 900)) {
            return;
        }

        dispatch(function () use ($listingKey, $local, $ampRecord, $cacheKey): void {
            if (Cache::has($cacheKey)) {
                return;
            }

            \App\Support\AmpRequestBudget::useShort();
            try {
                // Queue workers have no HTTP session. Derive viewer mode from the
                // cache key suffix so `_auth` is never filled with guest-locked rows.
                $authenticated = str_ends_with($cacheKey, '_auth');
                self::computeListingHistoryForDetail($listingKey, $local, $ampRecord, $authenticated, $cacheKey);
            } catch (\Throwable $e) {
                try {
                    report($e);
                } catch (\Throwable) {
                }
            } finally {
                \App\Support\AmpRequestBudget::reset();
            }
        })->onQueue(\App\Support\SerikQueue::low());
    }

    /**
     * @param  array<string, mixed>|null  $local
     * @param  array<string, mixed>|null  $ampRecord
     * @return array<int, array<string, mixed>>
     */
    protected static function computeListingHistoryForDetail(
        string $listingKey,
        ?array $local,
        ?array $ampRecord,
        bool $authenticated,
        string $cacheKey
    ): array {
        try {
            $record = $ampRecord
                ?: self::resolveFactRecordForDetail($listingKey, $local);

            if (! $record) {
                Cache::put($cacheKey, [], 120);

                return [];
            }

            $record = self::enrichRecordAddress($record);
            $rows = [];
            $rowsByListing = [];

            if (self::canFetchRemoteAmp()) {
                $unitRecords = self::fetchUnitPropertyRecords($record);
                foreach ($unitRecords as $item) {
                    $row = self::propertyToHistoryRow($item);
                    $id = strtoupper(trim((string) ($row['listing_id'] ?? '')));
                    if ($id === '') {
                        $rows[] = $row;
                        continue;
                    }
                    $rowsByListing[$id] = isset($rowsByListing[$id])
                        ? self::mergeHistoryRows($rowsByListing[$id], $row)
                        : $row;
                }
                unset($unitRecords);
            }

            $localRows = self::fetchLocalDbHistory($record, $listingKey);
            foreach ($localRows as $row) {
                $id = strtoupper(trim((string) ($row['listing_id'] ?? '')));
                if ($id === '') {
                    $rows[] = $row;
                    continue;
                }
                $rowsByListing[$id] = isset($rowsByListing[$id])
                    ? self::mergeHistoryRows($rowsByListing[$id], $row)
                    : $row;
            }
            unset($localRows);

            $normalizedListingKey = strtoupper($listingKey);
            $hasCurrent = isset($rowsByListing[$normalizedListingKey]);
            $rows = array_merge(array_values($rowsByListing), $rows);
            unset($rowsByListing);

            if (! $hasCurrent) {
                array_unshift($rows, self::propertyToHistoryRow($record));
            }

            $rows = self::filterHistoryRowsToSameUnit($rows, $record);
            $rows = self::dedupeHistoryRows($rows);

            usort($rows, fn ($a, $b) => strcmp($b['date_start'] ?? '', $a['date_start'] ?? ''));

            $rows = self::filterListingHistoryForViewer($rows, $authenticated);

            Cache::put($cacheKey, $rows, $rows !== [] ? 1800 : 120);

            unset($record);

            return $rows;
        } catch (\Throwable $e) {
            try {
                report($e);
            } catch (\Throwable) {
            }

            Cache::put($cacheKey, [], 120);

            return [];
        }
    }

    /**
     * Keep only history rows for the same unit (condo) or freehold (no unit).
     * Defense-in-depth after AMP/DB fetches.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    protected static function filterHistoryRowsToSameUnit(array $rows, array $record): array
    {
        $record = self::enrichRecordAddress($record);
        $unitNumber = self::historyUnitFromRecord($record);
        $streetNumber = trim((string) ($record['StreetNumber'] ?? ''));
        $streetName = strtolower(trim((string) ($record['StreetName'] ?? '')));

        return array_values(array_filter($rows, function (array $row) use ($unitNumber, $streetNumber, $streetName) {
            $itemUnit = trim((string) ($row['unit_number'] ?? ''));
            $itemNumber = trim((string) ($row['street_number'] ?? ''));
            $itemName = strtolower(trim((string) ($row['street_name'] ?? '')));

            // Fallback: parse display address when structured fields missing (old cache).
            if ($itemUnit === '' && ! empty($row['address'])) {
                $itemUnit = self::historyUnitFromRecord([
                    'UnparsedAddress' => (string) $row['address'],
                    'address' => (string) $row['address'],
                ]);
            }

            if ($itemNumber === '' && $itemName === '' && ! empty($row['address'])) {
                $parsed = self::enrichRecordAddress([
                    'UnparsedAddress' => (string) $row['address'],
                ]);
                $itemNumber = trim((string) ($parsed['StreetNumber'] ?? ''));
                $itemName = strtolower(trim((string) ($parsed['StreetName'] ?? '')));
            }

            if ($streetNumber !== '' && $itemNumber !== '' && $itemNumber !== $streetNumber) {
                return false;
            }

            if ($streetName !== '' && $itemName !== '' && $itemName !== $streetName) {
                return false;
            }

            if ($unitNumber !== '') {
                return self::historyUnitsMatch($itemUnit, $unitNumber);
            }

            return self::historyUnitIdentity($itemUnit) === '';
        }));
    }

    /**
     * PropertyRooms has ListingKey. ResourceRecordKey is not a property on that
     * entity and AMP returns 400: "The property 'ResourceRecordKey' ... is invalid."
     *
     * @return list<string>
     */
    public static function propertyRoomsUrls(string $listingKey): array
    {
        $listingKey = strtoupper(trim($listingKey));
        $listingKey = str_replace("'", "''", $listingKey);
        if ($listingKey === '') {
            return [];
        }

        $filter = rawurlencode("ListingKey eq '{$listingKey}'");

        return [
            'https://query.ampre.ca/odata/PropertyRooms?$filter=' . $filter . '&$orderby=Order asc&$top=40',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function fetchPropertyRoomsForDetail(string $listingKey): array
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($listingKey === '') {
            return [];
        }

        $cacheKey = 'treb_property_rooms_detail_v3_' . $listingKey;

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        if (self::shouldSkipRemoteAmpFetch()) {
            return [];
        }

        foreach (self::propertyRoomsUrls($listingKey) as $url) {
            try {
                $payload = self::ampGetFresh($url, 12, 2);
            } catch (\Throwable $e) {
                try {
                    report($e);
                } catch (\Throwable) {
                }

                continue;
            }

            $rooms = $payload['value'] ?? [];

            if ($rooms !== []) {
                $mapped = array_map([self::class, 'mapAmpRoomRow'], $rooms);
                Cache::put($cacheKey, $mapped, 3600);

                return $mapped;
            }
        }

        return [];
    }

    /**
     * @return array{size: string, dimensions: string, sqft: int|null}
     */
    public static function formatAmpRoomSize(array $room): array
    {
        $dims = trim((string) ($room['RoomDimensions'] ?? ''));
        $area = $room['RoomArea'] ?? null;
        $areaUnits = strtolower(trim((string) ($room['RoomAreaUnits'] ?? '')));
        $length = $room['RoomLength'] ?? null;
        $width = $room['RoomWidth'] ?? null;
        $units = strtolower(trim((string) ($room['RoomLengthWidthUnits'] ?? '')));

        $sqft = null;
        $dimLabel = '';

        if ($dims !== '' && $dims !== '-') {
            $dimLabel = $dims;
        }

        if ($length !== null && $width !== null && (float) $length > 0 && (float) $width > 0) {
            $len = (float) $length;
            $wid = (float) $width;
            $inFeet = str_contains($units, 'foot') || str_contains($units, 'feet') || $units === 'ft';

            if (! $inFeet) {
                $len *= 3.28084;
                $wid *= 3.28084;
            }

            $sqft = (int) round($len * $wid);
            $dimLabel = self::formatRoomFeetDimension($len) . ' x ' . self::formatRoomFeetDimension($wid) . ' ft';
        }

        if ($sqft === null && $area !== null && (float) $area > 0) {
            $areaVal = (float) $area;
            if (str_contains($areaUnits, 'meter') || str_contains($areaUnits, 'metre')) {
                $sqft = (int) round($areaVal * 10.76391041671);
            } else {
                $sqft = (int) round($areaVal);
            }
        }

        if ($sqft !== null && $dimLabel === '') {
            $dimLabel = number_format($sqft) . ' sq.ft.';
        } elseif ($sqft !== null) {
            $dimLabel = $dimLabel . ' (' . number_format($sqft) . ' sq.ft.)';
        }

        $size = $dimLabel !== '' ? $dimLabel : '-';

        return [
            'size' => $size,
            'dimensions' => $dimLabel !== '' ? $dimLabel : '-',
            'sqft' => $sqft,
        ];
    }

    protected static function formatRoomFeetDimension(float $feet): string
    {
        $formatted = number_format($feet, 1, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    /**
     * @return array<string, mixed>
     */
    protected static function mapAmpRoomRow(array $room): array
    {
        $features = array_values(array_filter([
            $room['RoomFeature1'] ?? null,
            $room['RoomFeature2'] ?? null,
            $room['RoomFeature3'] ?? null,
        ]));

        if (! empty($room['RoomFeatures']) && is_array($room['RoomFeatures'])) {
            $features = array_values(array_filter(array_merge($features, $room['RoomFeatures'])));
        }

        $featureText = $features !== [] ? implode(',', $features) : '-';
        $sizeInfo = self::formatAmpRoomSize($room);

        return [
            'name' => $room['RoomDescription'] ?? $room['RoomType'] ?? 'Room',
            'size' => $sizeInfo['size'],
            'dimensions' => $sizeInfo['dimensions'],
            'sqft' => $sizeInfo['sqft'],
            'level' => $room['RoomLevel'] ?? $room['Level'] ?? '-',
            'features' => $featureText,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function fetchPropertyRooms(string $listingKey): array
    {
        if ($listingKey === '') {
            return [];
        }

        $detailRooms = self::fetchPropertyRoomsForDetail($listingKey);

        if ($detailRooms !== []) {
            return $detailRooms;
        }

        $cacheKey = 'treb_property_rooms_v1_' . strtoupper($listingKey);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        if (! self::canFetchRemoteAmp()) {
            return [];
        }

        return Cache::remember($cacheKey, 3600, function () use ($listingKey) {
            foreach (self::propertyRoomsUrls($listingKey) as $url) {
                $payload = self::ampGet($url);
                $rooms = $payload['value'] ?? [];
                if ($rooms !== []) {
                    return array_map([self::class, 'mapAmpRoomRow'], $rooms);
                }
            }

            return [];
        });
    }

    public static function normalizeSquareStorage(mixed $square): ?string
    {
        if ($square === null || $square === '') {
            return null;
        }

        if (is_string($square) && preg_match('/^(\d+)\s*-\s*(\d+)$/', trim($square))) {
            return trim($square);
        }

        if (is_numeric($square)) {
            $number = (int) $square;
            $digits = (string) abs($number);

            if ($number >= 100000 && strlen($digits) % 2 === 0) {
                $half = (int) (strlen($digits) / 2);
                $low = (int) substr($digits, 0, $half);
                $high = (int) substr($digits, $half);

                if ($high > $low && ($high - $low) <= 5000) {
                    return $low . '-' . $high;
                }
            }

            return (string) $number;
        }

        return is_string($square) ? trim($square) : null;
    }

    public static function parseSquareFeet(mixed $value): float
    {
        if (is_numeric($value)) {
            $normalized = self::normalizeSquareStorage($value);
            if ($normalized && preg_match('/^(\d+)\s*-\s*(\d+)$/', $normalized, $matches)) {
                return (float) $matches[2];
            }

            return (float) $value;
        }

        if (! is_string($value) || $value === '') {
            return 0;
        }

        $value = trim($value);

        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $value, $matches)) {
            return (float) $matches[2];
        }

        if (str_contains($value, '-')) {
            $parts = explode('-', $value);
            $value = trim(end($parts));
        }

        $digits = preg_replace('/[^0-9.]/', '', $value);

        if ($digits === '') {
            return 0;
        }

        $number = (float) $digits;

        return $number > 10000 ? 0 : $number;
    }

    public static function formatDateValue(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return is_string($value) ? $value : null;
        }
    }

    public static function formatBedroomLabel(array $record, ?array $local = null): string
    {
        $below = (int) ($record['BedroomsBelowGrade'] ?? ($local['BedroomsBelowGrade'] ?? 0));
        $above = (int) ($record['BedroomsAboveGrade'] ?? 0);

        if ($above > 0) {
            return $below > 0 ? $above . '+' . $below : (string) $above;
        }

        $total = (int) ($record['BedroomsTotal'] ?? ($local['number_bedroom'] ?? 0));

        if ($below > 0 && $total >= $below) {
            $main = $total - $below;

            return $main . '+' . $below;
        }

        if ($total > 0) {
            return (string) $total;
        }

        return '-';
    }

    public static function formatArchitecturalStyle(array $record, ?array $local = null): string
    {
        $style = self::formatListValue($record['ArchitecturalStyle'] ?? null);

        if ($style !== '-') {
            return $style;
        }

        $floor = (int) ($record['StoriesTotal'] ?? $local['number_floor'] ?? 0);

        if ($floor <= 0) {
            return '-';
        }

        return $floor === 1 ? '1 Floor' : $floor . '-Storey';
    }

    /**
     * AMP vendor tokens.
     *
     * Profiles (two TREB keys — proven split):
     * - live: TRREB_AUTH — current/new active inventory
     * - historical: TRREB_AUTH1 — older archive (2000+) that AUTH does not expose
     * - all: AUTH then AUTH1 (fallback for single-listing lookups)
     * - dla / auth3: TREB_AUTH3 — DLA OfficePhone only (GHL Showings); never mixed into live/historical
     *
     * @return list<string>
     */
    public static function ampTokens(string $profile = 'all'): array
    {
        $auth = self::normalizeAmpToken(
            config('treb.auth') ?: self::readEnvFileValue('TRREB_AUTH')
        );
        $auth1 = self::normalizeAmpToken(
            config('treb.auth1') ?: self::readEnvFileValue('TRREB_AUTH1')
        );
        $auth3 = self::normalizeAmpToken(
            config('treb.auth3')
            ?: self::readEnvFileValue('TREB_AUTH3')
            ?: self::readEnvFileValue('TRREB_AUTH3')
        );

        $tokens = match ($profile) {
            'live' => array_values(array_filter([$auth, $auth1])),
            'historical' => array_values(array_filter([$auth1, $auth])),
            'dla', 'auth3' => array_values(array_filter([$auth3])),
            default => array_values(array_unique(array_filter([$auth, $auth1]))),
        };

        return $tokens;
    }

    protected static function normalizeAmpToken(?string $token): ?string
    {
        if (! is_string($token)) {
            return null;
        }

        $token = trim($token, " \t\n\r\0\x0B\"'");

        return $token !== '' ? $token : null;
    }

    protected static function readEnvFileValue(string $key): ?string
    {
        static $envValues = null;

        if ($envValues === null) {
            $envValues = [];
            $path = base_path('.env');

            if (is_readable($path)) {
                foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    $line = trim($line);

                    if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                        continue;
                    }

                    [$envKey, $envValue] = explode('=', $line, 2);
                    $envValues[trim($envKey)] = trim($envValue, " \t\n\r\0\x0B\"'");
                }
            }
        }

        return $envValues[$key] ?? null;
    }

    /**
     * Exponential backoff delay (seconds) for AMP retries — attempt is 1-based.
     */
    public static function ampBackoffSeconds(int $attempt, int $baseSeconds = 2, int $maxSeconds = 120): int
    {
        $attempt = max(1, $attempt);

        return min($maxSeconds, $baseSeconds * (2 ** ($attempt - 1)));
    }

    /**
     * AMPRE OData rule: when $expand=Media is present, $top may not exceed 100.
     * Larger $top returns HTTP 400 ("$top limited to 100 if $expand is specified")
     * and aborts the whole Property page (SyncLiveJob then imports 0 rows).
     */
    public static function clampAmpODataTopForMediaExpand(string $url): string
    {
        if ($url === '' || ! preg_match('/(?:\?|&|\$)expand=Media\b/i', $url)) {
            return $url;
        }

        return (string) preg_replace_callback(
            '/(?:\$|%24)top=(\d+)/i',
            static function (array $m) use ($url): string {
                $requested = (int) $m[1];
                if ($requested <= 100) {
                    return $m[0];
                }

                self::safeLog('warning', 'AMP URL clamped: $expand=Media requires $top<=100', [
                    'from' => $requested,
                    'to' => 100,
                    'url' => substr($url, 0, 300),
                ]);

                return str_replace((string) $requested, '100', $m[0]);
            },
            $url,
            1
        );
    }

    /**
     * @param  'live'|'historical'|'all'|'dla'|'auth3'  $tokenProfile
     * @return array{ok:bool,data:?array,status:?int,url:string,body:?string,error:?string,token_profile:?string}
     */
    public static function ampRequest(
        string $url,
        int $timeout = 12,
        int $maxAttempts = 3,
        ?string $context = null,
        ?string $listingKey = null,
        string $tokenProfile = 'all'
    ): array {
        $url = self::clampAmpODataTopForMediaExpand($url);
        $timeout = \App\Support\AmpRequestBudget::timeout($timeout);
        $maxAttempts = \App\Support\AmpRequestBudget::attempts($maxAttempts);

        $result = [
            'ok' => false,
            'data' => null,
            'status' => null,
            'url' => $url,
            'body' => null,
            'error' => null,
            'token_profile' => $tokenProfile,
        ];

        // Never block HTML page renders on remote AMP (Media / Property / Rooms).
        // API + console + warm_treb still allowed via canFetchRemoteAmp().
        if (! self::canFetchRemoteAmp()) {
            $result['error'] = 'remote AMP disabled for page render';

            return $result;
        }

        $tokens = self::ampTokens($tokenProfile);

        if ($tokens === []) {
            $result['error'] = 'no AMP auth tokens configured';

            self::logAmpRequestFailure($context ?? 'ampRequest', $listingKey, $result);

            return $result;
        }

        $retryableStatuses = [408, 425, 429, 500, 502, 503, 504];

        foreach ($tokens as $tokenIndex => $token) {
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                if ($attempt > 1) {
                    sleep(self::ampBackoffSeconds($attempt - 1));
                }

                try {
                    $response = Http::timeout($timeout)
                        ->connectTimeout(min(8, $timeout))
                        ->withHeaders([
                            'Authorization' => 'Bearer ' . $token,
                            'Accept' => 'application/json',
                            'OData-Version' => '4.0',
                            'OData-MaxVersion' => '4.0',
                        ])
                        ->get($url);

                    $status = $response->status();
                    $body = $response->body();
                    $result['status'] = $status;
                    $result['body'] = self::truncateAmpBody($body);

                    if ($response->successful()) {
                        $json = $response->json();

                        if (! is_array($json)) {
                            $result['error'] = 'response is not valid JSON';

                            // try next token
                            break;
                        }

                        if (! empty($json['error']['message'])) {
                            $result['error'] = (string) $json['error']['message'];

                            // Auth/permission errors — try next token
                            break;
                        }

                        // AUTH can return HTTP 200 + empty value[] for archive years while
                        // AUTH1 still has rows (and vice-versa). Always try the next token.
                        $isCollection = array_key_exists('value', $json) && is_array($json['value']);
                        $isEmptyCollection = $isCollection && $json['value'] === [];
                        $hasMoreTokens = $tokenIndex < (count($tokens) - 1);

                        if ($isEmptyCollection && $hasMoreTokens) {
                            $result['error'] = 'empty collection — trying next AMP token';
                            break; // next token
                        }

                        // A token can return the listing with TaxAnnualAmount omitted.
                        // Sold rows often have the amount only on the other token.
                        if ($context === 'taxFacts' && $hasMoreTokens) {
                            $taxItem = $json['value'][0] ?? null;
                            $taxAmount = is_array($taxItem) ? ($taxItem['TaxAnnualAmount'] ?? null) : null;
                            if ($taxAmount === null || $taxAmount === '') {
                                $result['error'] = 'tax missing — trying next AMP token';
                                break;
                            }
                        }

                        return [
                            'ok' => true,
                            'data' => $json,
                            'status' => $status,
                            'url' => $url,
                            'body' => null,
                            'error' => null,
                            'token_profile' => $tokenProfile,
                            'token_index' => $tokenIndex,
                        ];
                    }

                    $json = $response->json();
                    $odataMessage = is_array($json) ? ($json['error']['message'] ?? null) : null;
                    $result['error'] = is_string($odataMessage) && $odataMessage !== ''
                        ? $odataMessage
                        : 'HTTP ' . $status;

                    if ($attempt < $maxAttempts && in_array($status, $retryableStatuses, true)) {
                        continue;
                    }

                    // Non-retryable for this token — try next token
                    break;
                } catch (\Throwable $e) {
                    $result['status'] = null;
                    $result['error'] = $e->getMessage();
                    $result['body'] = null;

                    if ($attempt < $maxAttempts) {
                        continue;
                    }

                    break; // next token
                }
            }
        }

        self::logAmpRequestFailure($context ?? 'ampRequest', $listingKey, $result);

        return $result;
    }

    protected static function truncateAmpBody(?string $body, int $limit = 2000): ?string
    {
        if ($body === null || $body === '') {
            return $body;
        }

        if (strlen($body) <= $limit) {
            return $body;
        }

        return substr($body, 0, $limit) . '…';
    }

    /**
     * @param  array{ok:bool,data:?array,status:?int,url:string,body:?string,error:?string}  $result
     */
    protected static function logAmpRequestFailure(string $context, ?string $listingKey, array $result): void
    {
        self::safeLog('warning', 'AMP request failed', [
            'context' => $context,
            'listing_key' => $listingKey,
            'url' => $result['url'] ?? null,
            'status' => $result['status'] ?? null,
            'error' => $result['error'] ?? null,
            'body' => $result['body'] ?? null,
        ]);
    }

    /**
     * Never let a locked/unwritable laravel.log take down property detail pages.
     * Live IIS has returned UnexpectedValueException: Permission denied on Log::*.
     */
    protected static function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            match ($level) {
                'info' => Log::info($message, $context),
                'error' => Log::error($message, $context),
                'debug' => Log::debug($message, $context),
                default => Log::warning($message, $context),
            };
        } catch (\Throwable) {
            // ignore — page render must continue
        }
    }

    protected static function isAmpSelectFieldError(array $result): bool
    {
        $haystack = strtolower((string) ($result['error'] ?? '') . ' ' . (string) ($result['body'] ?? ''));

        return str_contains($haystack, 'not defined in type')
            || str_contains($haystack, 'could not find a property named');
    }

    public static function ampGet(string $url, int $timeout = 5, string $tokenProfile = 'all'): ?array
    {
        $result = self::ampRequest($url, $timeout, 2, null, null, $tokenProfile);

        return $result['ok'] ? $result['data'] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function fetchAmpBackfillRecord(string $listingKey): ?array
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($listingKey === '') {
            return null;
        }

        $url = 'https://query.ampre.ca/odata/Property?'
            . '$filter=' . rawurlencode("ListingKey eq '{$listingKey}'")
            . '&$select=ListingKey,ListPrice,CoveredSpaces,ParkingSpaces,BedroomsAboveGrade,BedroomsBelowGrade,BedroomsTotal,ArchitecturalStyle,KitchensTotal';

        $payload = self::ampGet($url, 5);

        return $payload['value'][0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildLegacyBackfillChanges(object $property, ?array $ampItem = null): array
    {
        $changes = [];

        if (is_array($ampItem)) {
            $listPrice = (float) ($ampItem['ListPrice'] ?? 0);
            if ($listPrice > 0 && (float) $property->price !== $listPrice) {
                $changes['price'] = $listPrice;
            }

            if (array_key_exists('CoveredSpaces', $ampItem) && (int) ($property->CoveredSpaces ?? -1) !== (int) $ampItem['CoveredSpaces']) {
                $changes['CoveredSpaces'] = (int) $ampItem['CoveredSpaces'];
            }

            if (array_key_exists('ParkingSpaces', $ampItem) && (int) ($property->ParkingSpaces ?? -1) !== (int) $ampItem['ParkingSpaces']) {
                $changes['ParkingSpaces'] = (int) $ampItem['ParkingSpaces'];
            }

            $mainBeds = (int) ($ampItem['BedroomsAboveGrade'] ?? 0);
            if ($mainBeds <= 0) {
                $total = (int) ($ampItem['BedroomsTotal'] ?? 0);
                $below = (int) ($ampItem['BedroomsBelowGrade'] ?? 0);
                $mainBeds = $total > 0 && $total >= $below ? $total - $below : $total;
            }

            if ($mainBeds > 0 && (int) $property->number_bedroom !== $mainBeds) {
                $changes['number_bedroom'] = $mainBeds;
            }

            $belowGrade = (int) ($ampItem['BedroomsBelowGrade'] ?? 0);
            if ($belowGrade >= 0 && (int) ($property->BedroomsBelowGrade ?? -1) !== $belowGrade) {
                $changes['BedroomsBelowGrade'] = $belowGrade;
            }

            $value = $ampItem['ArchitecturalStyle'] ?? null;
            if (is_array($value)) {
                $value = implode(', ', $value);
            }
            if (is_string($value) && preg_match('/(\d+)/', $value, $matches)) {
                $floor = (int) $matches[1];
                if ($floor > 0 && (int) ($property->number_floor ?? 0) !== $floor) {
                    $changes['number_floor'] = $floor;
                }
            }
        } else {
            $below = (int) ($property->BedroomsBelowGrade ?? 0);
            $beds = (int) ($property->number_bedroom ?? 0);

            if ($below > 0 && $beds > $below) {
                $mainBeds = $beds - $below;
                if ($mainBeds > 0 && $mainBeds !== $beds) {
                    $changes['number_bedroom'] = $mainBeds;
                }
            }

            if (empty($property->CoveredSpaces) && ! empty($property->ParkingSpaces)) {
                $changes['CoveredSpaces'] = (int) $property->ParkingSpaces;
            }

            if (is_string($property->Basement ?? null) && str_starts_with(trim($property->Basement), '[')) {
                $decoded = json_decode($property->Basement, true);
                if (is_array($decoded)) {
                    $normalized = implode(', ', array_filter($decoded));
                    if ($normalized !== '' && $normalized !== $property->Basement) {
                        $changes['Basement'] = $normalized;
                    }
                }
            }
        }

        return $changes;
    }

    public static function clearPropertyRelatedCaches(string $listingKey): void
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($listingKey === '') {
            return;
        }

        foreach ([
            'treb_property_record_v5_',
            'treb_property_record_raw_v1_',
            'treb_listing_history_v5_',
            'treb_listing_history_v6_',
            'treb_price_changes_v4_',
            'treb_price_changes_v5_',
            'treb_price_changes_v6_',
            'treb_map_popup_bundle_v1_',
            'treb_map_popup_bundle_v2_',
            'treb_map_popup_bundle_v3_',
            'treb_tax_facts_v1_',
            'treb_tax_facts_v2_',
            'treb_property_rooms_detail_v2_',
            'treb_listing_history_detail_v6_',
            'treb_listing_history_detail_v7_',
            'treb_listing_history_detail_v8_',
            'treb_listing_history_detail_v9_',
            'treb_listing_history_detail_v10_',
            'treb_listing_history_detail_v11_',
            'treb_listing_history_detail_v12_',
            'treb_listing_history_detail_v13_',
        ] as $prefix) {
            Cache::forget($prefix . $listingKey);
            Cache::forget($prefix . $listingKey . '_guest');
            Cache::forget($prefix . $listingKey . '_auth');
        }
    }

    /**
     * Fresh AMP OData request with retries — never uses response cache.
     *
     * @return array<string, mixed>|null
     */
    public static function ampGetFresh(string $url, int $timeout = 12, int $retries = 3, string $tokenProfile = 'all'): ?array
    {
        $result = self::ampRequest($url, $timeout, max(1, $retries), null, null, $tokenProfile);

        return $result['ok'] ? $result['data'] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function fetchAmpPropertyForResync(string $listingKey): ?array
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($listingKey === '') {
            return null;
        }

        $filter = rawurlencode("ListingKey eq '{$listingKey}'");
        $select = rawurlencode(self::propertyDetailSelectFields());

        $attempts = [
            'detail' => "https://query.ampre.ca/odata/Property?\$filter={$filter}&\$top=1&\$select={$select}",
            'full' => "https://query.ampre.ca/odata/Property?\$filter={$filter}&\$top=1",
        ];

        foreach ($attempts as $mode => $url) {
            $response = self::ampRequest($url, 30, 3, 'fetchAmpPropertyForResync', $listingKey, 'all');

            if (! $response['ok']) {
                if ($mode === 'detail' && self::isAmpSelectFieldError($response)) {
                    self::safeLog('info', 'AMP resync retrying without $select after field error', [
                        'listing_key' => $listingKey,
                        'status' => $response['status'],
                        'error' => $response['error'],
                    ]);

                    continue;
                }

                return null;
            }

            $record = $response['data']['value'][0] ?? null;

            if (is_array($record) && $record !== []) {
                $record = self::enrichRecordAddress($record);
                self::persistAmpSnapshot($listingKey, $record);

                return $record;
            }
        }

        self::safeLog('info', 'AMP listing not found (empty OData value)', [
            'listing_key' => $listingKey,
            'filter' => "ListingKey eq '{$listingKey}'",
        ]);

        return null;
    }

    /**
     * Bounded AMP lookup for known ListingKeys. Used by stale-status repair.
     *
     * @param  list<string>  $listingKeys
     * @return array<string, array<string, mixed>>
     */
    public static function fetchAmpPropertiesByKeys(array $listingKeys): array
    {
        return self::fetchAmpPropertiesByKeysDetailed($listingKeys)['records'];
    }

    /**
     * @return array{ok: bool, records: array<string, array<string, mixed>>}
     */
    public static function fetchAmpPropertiesByKeysDetailed(array $listingKeys): array
    {
        $keys = [];
        foreach ($listingKeys as $listingKey) {
            $listingKey = strtoupper(trim((string) $listingKey));
            if ($listingKey !== '' && preg_match('/^[A-Z]{1,2}\d{5,}$/', $listingKey)) {
                $keys[$listingKey] = $listingKey;
            }
        }
        $keys = array_values($keys);

        if ($keys === [] || ! self::canFetchRemoteAmp()) {
            return ['ok' => false, 'records' => []];
        }

        $quoted = implode(',', array_map(
            static fn (string $key): string => "'" . str_replace("'", "''", $key) . "'",
            $keys
        ));
        $filter = rawurlencode('ListingKey in (' . $quoted . ')');
        $select = rawurlencode(self::propertyDetailSelectFields());
        $url = 'https://query.ampre.ca/odata/Property?$filter=' . $filter
            . '&$top=' . count($keys)
            . '&$select=' . $select;

        $response = self::ampRequest($url, 30, 2, 'fetchAmpPropertiesByKeys', $keys[0], 'all');
        if (! $response['ok'] && self::isAmpSelectFieldError($response)) {
            $url = 'https://query.ampre.ca/odata/Property?$filter=' . $filter . '&$top=' . count($keys);
            $response = self::ampRequest($url, 30, 2, 'fetchAmpPropertiesByKeys', $keys[0], 'all');
        }

        if (! $response['ok'] || ! is_array($response['data']['value'] ?? null)) {
            return ['ok' => false, 'records' => []];
        }

        $records = [];
        foreach ($response['data']['value'] as $record) {
            if (! is_array($record)) {
                continue;
            }
            $listingKey = strtoupper(trim((string) ($record['ListingKey'] ?? '')));
            if ($listingKey === '') {
                continue;
            }
            $record = self::enrichRecordAddress($record);
            self::persistAmpSnapshot($listingKey, $record);
            $records[$listingKey] = $record;
        }

        // Live AMP tokens can return HTTP 200 with only the still-active keys.
        // AUTH1 / ListingKey eq is required to see leased, expired, and terminated rows.
        $absent = [];
        $failedKeys = [];
        foreach ($keys as $listingKey) {
            if (isset($records[$listingKey])) {
                continue;
            }
            $one = self::fetchAmpPropertyByKeyDetailed($listingKey);
            if (! ($one['ok'] ?? false)) {
                $failedKeys[] = $listingKey;
                continue;
            }
            if (is_array($one['record'] ?? null) && $one['record'] !== []) {
                $records[$listingKey] = $one['record'];
                continue;
            }
            $absent[] = $listingKey;
        }

        return ['ok' => true, 'records' => $records, 'absent' => $absent, 'failed_keys' => $failedKeys];
    }

    /**
     * @return array{ok: bool, record: ?array<string, mixed>}
     */
    public static function fetchAmpPropertyByKeyDetailed(string $listingKey): array
    {
        $listingKey = strtoupper(trim($listingKey));
        if ($listingKey === '' || ! self::canFetchRemoteAmp()) {
            return ['ok' => false, 'record' => null];
        }

        $filter = rawurlencode("ListingKey eq '{$listingKey}'");
        $select = rawurlencode(self::propertyDetailSelectFields());
        $attempts = [
            "https://query.ampre.ca/odata/Property?\$filter={$filter}&\$top=1&\$select={$select}",
            "https://query.ampre.ca/odata/Property?\$filter={$filter}&\$top=1",
        ];

        $sawSuccess = false;
        foreach ($attempts as $url) {
            $response = self::ampRequest($url, 30, 2, 'fetchAmpPropertyByKeyDetailed', $listingKey, 'all');
            if (! $response['ok'] && self::isAmpSelectFieldError($response)) {
                continue;
            }
            if (! $response['ok'] || ! is_array($response['data']['value'] ?? null)) {
                continue;
            }
            $sawSuccess = true;
            $record = $response['data']['value'][0] ?? null;
            if (is_array($record) && $record !== []) {
                $record = self::enrichRecordAddress($record);
                self::persistAmpSnapshot($listingKey, $record);

                return ['ok' => true, 'record' => $record];
            }
        }

        return ['ok' => $sawSuccess, 'record' => null];
    }

    public static function extractMainBedroomsFromAmp(array $item): int
    {
        if (isset($item['BedroomsAboveGrade']) && is_numeric($item['BedroomsAboveGrade'])) {
            return max(0, (int) $item['BedroomsAboveGrade']);
        }

        $total = (int) ($item['BedroomsTotal'] ?? 0);
        $below = max(0, (int) ($item['BedroomsBelowGrade'] ?? 0));

        if ($total > 0 && $total >= $below) {
            return $total - $below;
        }

        return max(0, $total);
    }

    public static function extractNumberFloorFromAmp(array $item): int
    {
        $candidates = [
            is_array($item['ArchitecturalStyle'] ?? null)
                ? implode(' ', $item['ArchitecturalStyle'])
                : ($item['ArchitecturalStyle'] ?? null),
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate)) {
                return max(0, (int) $candidate);
            }

            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $value = trim($candidate);

            if (preg_match('/(\d+(?:\.\d+)?)\s*-\s*storey/i', $value, $matches)) {
                return max(0, (int) round((float) $matches[1]));
            }

            if (preg_match('/(\d+(?:\.\d+)?)\s*(?:storey|story|floor)/i', $value, $matches)) {
                return max(0, (int) round((float) $matches[1]));
            }
        }

        return 0;
    }

    public static function parseAmpDateForResync(?string $value): ?\Carbon\Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $parsed = \Carbon\Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }

        $year = (int) $parsed->format('Y');

        if ($year < 2000 || $year > ((int) date('Y') + 1)) {
            return null;
        }

        return $parsed;
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildAmpResyncChanges(object $property, array $item): array
    {
        $changes = [];

        $assignString = function (string $column, mixed $value) use (&$changes, $property): void {
            if ($value === null || $value === '') {
                return;
            }

            $new = is_array($value) ? implode(', ', array_filter($value)) : trim((string) $value);

            if ($new === '') {
                return;
            }

            $old = trim((string) ($property->{$column} ?? ''));

            if ($old !== $new) {
                $changes[$column] = $new;
            }
        };

        $assignInt = function (string $column, mixed $value) use (&$changes, $property): void {
            if ($value === null || $value === '') {
                return;
            }

            $new = (int) $value;

            if ((int) ($property->{$column} ?? -999999) !== $new) {
                $changes[$column] = $new;
            }
        };

        $assignFloat = function (string $column, mixed $value) use (&$changes, $property): void {
            if ($value === null || $value === '') {
                return;
            }

            $new = (float) $value;

            if ($new <= 0) {
                return;
            }

            if (abs((float) ($property->{$column} ?? 0) - $new) > 0.001) {
                $changes[$column] = $new;
            }
        };

        $assignDate = function (string $column, ?string $ampValue) use (&$changes, $property): void {
            $parsed = self::parseAmpDateForResync($ampValue);

            if ($parsed === null) {
                return;
            }

            $new = $parsed->format('Y-m-d H:i:s');
            $old = $property->{$column} ?? null;
            $oldFormatted = $old ? \Carbon\Carbon::parse($old)->format('Y-m-d H:i:s') : null;

            if ($oldFormatted !== $new) {
                $changes[$column] = $parsed;
            }
        };

        $assignString('name', $item['UnparsedAddress'] ?? null);
        $assignString('location', $item['UnparsedAddress'] ?? null);
        $assignString('PropertySubType', $item['PropertySubType'] ?? null);
        $assignString('broker', $item['ListOfficeName'] ?? null);
        $assignString('zip_code', $item['PostalCode'] ?? null);
        $assignString('TransactionType', $item['TransactionType'] ?? null);
        $assignString('MlsStatus', $item['MlsStatus'] ?? null);
        $assignString('private_notes', $item['PrivateRemarks'] ?? null);

        if (! empty($item['PublicRemarks'])) {
            $assignString('description', $item['PublicRemarks']);
            $content = trim((string) $item['PublicRemarks'])
                . (empty($item['PrivateRemarks']) ? '' : '<br>' . $item['PrivateRemarks']);
            $assignString('content', $content);
        }

        $mainBeds = self::extractMainBedroomsFromAmp($item);
        if ($mainBeds > 0) {
            $assignInt('number_bedroom', $mainBeds);
        }

        if (isset($item['BathroomsTotalInteger']) && $item['BathroomsTotalInteger'] !== '') {
            $assignInt('number_bathroom', $item['BathroomsTotalInteger']);
        }

        if (isset($item['BedroomsBelowGrade']) && $item['BedroomsBelowGrade'] !== '') {
            $assignInt('BedroomsBelowGrade', $item['BedroomsBelowGrade']);
        }

        $floor = self::extractNumberFloorFromAmp($item);
        if ($floor > 0) {
            $assignInt('number_floor', $floor);
        }

        if (isset($item['CoveredSpaces']) && $item['CoveredSpaces'] !== '') {
            $assignInt('CoveredSpaces', $item['CoveredSpaces']);
        }

        if (isset($item['ParkingSpaces']) && $item['ParkingSpaces'] !== '') {
            $assignInt('ParkingSpaces', $item['ParkingSpaces']);
        }

        if (isset($item['Basement'])) {
            $assignString('Basement', $item['Basement']);
        }

        $assignFloat('price', $item['ListPrice'] ?? null);

        if (isset($item['ClosePrice']) && $item['ClosePrice'] !== '' && (float) $item['ClosePrice'] > 0) {
            $assignFloat('ClosePrice', $item['ClosePrice']);
        }

        $square = is_array($item['LivingAreaRange'] ?? null)
            ? null
            : self::normalizeSquareStorage($item['LivingAreaRange'] ?? null);

        if ($square) {
            $assignString('square', $square);
        }

        if (! empty($item['StandardStatus'])) {
            $newStatus = ($item['StandardStatus'] === 'Active') ? 'selling' : 'draft';
            $oldStatus = (string) ($property->status ?? '');

            if ($oldStatus !== $newStatus) {
                $changes['status'] = $newStatus;
            }
        }

        $assignDate('listing_contract_date', $item['ListingContractDate'] ?? $item['OriginalEntryTimestamp'] ?? null);
        $assignDate('listing_modified_at', $item['ModificationTimestamp'] ?? $item['PriceChangeTimestamp'] ?? null);
        $assignDate('close_date', $item['CloseDate'] ?? null);
        $assignDate('purchase_contract_date', $item['PurchaseContractDate'] ?? null);
        $assignDate('expire_date', $item['ExpirationDate'] ?? null);

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<int, array<string, mixed>>
     */
    public static function fetchAmpListingsForAddressHistory(array $record, float $deadline = 0.0): array
    {
        $record = self::enrichRecordAddress($record);
        $streetNumber = trim((string) ($record['StreetNumber'] ?? ''));
        $streetName = trim((string) ($record['StreetName'] ?? ''));
        $unitNumber = self::historyUnitFromRecord($record);
        $pinExactCondoUnit = $unitNumber !== '' && self::isUnitToken($unitNumber);
        $rollNumber = trim((string) ($record['RollNumber'] ?? ''));

        $select = implode(',', [
            'ListingKey', 'ListPrice', 'ClosePrice', 'OriginalListPrice', 'MlsStatus', 'TransactionType',
            'StandardStatus', 'ListingContractDate', 'PurchaseContractDate', 'CloseDate', 'TerminatedDate',
            'ExpirationDate', 'UnavailableDate', 'ModificationTimestamp', 'OriginalEntryTimestamp',
            'UnparsedAddress', 'UnitNumber', 'StreetNumber', 'StreetName', 'StreetSuffix', 'RollNumber', 'PostalCode',
            'PropertySubType', 'ListOfficeName', 'BedroomsTotal', 'BedroomsAboveGrade', 'BedroomsBelowGrade',
            'BathroomsTotalInteger', 'LivingAreaRange', 'PublicRemarks', 'PrivateRemarks',
            'ParkingSpaces', 'CoveredSpaces', 'Basement',
        ]);

        $filters = [];

        // Prefer structured street filter — AUTH1 (historical) still holds many sold/terminated.
        if ($streetNumber !== '' && $streetName !== '' && ! self::isStreetSuffixWord($streetName)) {
            $escapedStreet = str_replace("'", "''", $streetName);
            $base = "StreetNumber eq '{$streetNumber}' and StreetName eq '{$escapedStreet}'";
            // Condo/apt: pin UnitNumber in OData — otherwise $top=50 returns other
            // units and the exact unit's older sold/leased keys never appear.
            if ($pinExactCondoUnit) {
                $base .= " and UnitNumber eq '" . str_replace("'", "''", $unitNumber) . "'";
            }
            $filters[] = $base;
        }

        if ($rollNumber !== '') {
            $filters[] = "RollNumber eq '" . str_replace("'", "''", $rollNumber) . "'";
        }

        // Exact address contains — catches rows where StreetName is empty/odd.
        $addressLine = self::formatDisplayAddress($record);
        if ($addressLine !== '') {
            $filters[] = "contains(UnparsedAddress,'" . str_replace("'", "''", $addressLine) . "')";
        }
        if ($streetNumber !== '' && $streetName !== '') {
            $filters[] = "contains(UnparsedAddress,'" . str_replace("'", "''", $streetNumber . ' ' . $streetName) . "')";
        }

        $unique = [];

        $ampTimeout = $deadline > 0 ? 12 : 20;
        $ampRetries = $deadline > 0 ? 1 : 2;

        foreach (array_values(array_unique($filters)) as $filter) {
            if ($deadline > 0 && microtime(true) >= $deadline) {
                break;
            }

            $url = 'https://query.ampre.ca/odata/Property?'
                . '$filter=' . rawurlencode($filter)
                . '&$top=' . ($pinExactCondoUnit ? '50' : '100')
                . '&$orderby=ListingContractDate desc'
                . '&$select=' . rawurlencode($select);

            // Merge AUTH1 + AUTH — live token often returns only the newest row and
            // would short-circuit before historical archive rows are seen.
            foreach (['historical', 'live'] as $profile) {
                if ($deadline > 0 && microtime(true) >= $deadline) {
                    break 2;
                }

                $payload = self::ampGetFresh($url, $ampTimeout, $ampRetries, $profile);

                foreach ($payload['value'] ?? [] as $item) {
                    $key = strtoupper(trim((string) ($item['ListingKey'] ?? '')));
                    if ($key === '') {
                        continue;
                    }

                    $itemNumber = trim((string) ($item['StreetNumber'] ?? ''));
                    $itemName = strtolower(trim((string) ($item['StreetName'] ?? '')));
                    $itemUnit = self::historyUnitFromRecord($item);

                    if ($streetNumber !== '' && $itemNumber !== '' && $itemNumber !== $streetNumber) {
                        continue;
                    }
                    if ($streetName !== '' && $itemName !== '' && $itemName !== strtolower($streetName)) {
                        continue;
                    }
                    if ($unitNumber !== '') {
                        if (! self::historyUnitsMatch($itemUnit, $unitNumber)) {
                            continue;
                        }
                    } elseif (self::historyUnitIdentity($itemUnit) !== '') {
                        continue;
                    }

                    $unique[$key] = $item;
                }
            }
        }

        return array_values($unique);
    }

    public static function importAmpHistoryListing(array $item, bool $dryRun = false): string
    {
        $listingKey = strtoupper(trim((string) ($item['ListingKey'] ?? '')));

        if ($listingKey === '') {
            return 'skipped';
        }

        $keeperId = \App\Support\PropertyExternalIdGate::keeperId($listingKey);
        $existing = $keeperId
            ? DB::table('re_properties')->where('id', $keeperId)->first()
            : null;
        $changes = self::buildAmpResyncChanges($existing ?? (object) ['external_id' => $listingKey], $item);

        if ($dryRun) {
            return $existing ? 'would_update' : 'would_import';
        }

        if ($existing) {
            if ($changes !== []) {
                DB::table('re_properties')->where('id', $existing->id)->update($changes);
            }

            self::persistAmpSnapshot($listingKey, $item);
            self::clearListingHistoryCaches($listingKey);

            return $changes !== [] ? 'updated' : 'skipped';
        }

        $mlsStatus = (string) ($item['MlsStatus'] ?? 'New');
        $isActive = \App\Support\MlsStatus::isPublicActive($mlsStatus);
        $portalStatus = $isActive
            ? 'selling'
            : (self::isSoldHistoryMlsStatus($mlsStatus)
                ? (str_contains(strtolower($mlsStatus), 'lease') ? 'rented' : 'sold')
                : 'draft');

        $row = array_merge([
            'external_id' => $listingKey,
            'unique_id' => strtoupper(substr(md5(uniqid((string) mt_rand(), true)), 0, 10)),
            'author_id' => 1,
            'author_type' => 'Botble\\ACL\\Models\\User',
            'currency_id' => 1,
            'status' => $portalStatus,
            'moderation_status' => 'approved',
            'period' => 'month',
            'project_id' => 0,
            'is_featured' => 0,
            'featured_priority' => 0,
            'auto_renew' => 1,
            'never_expired' => 0,
            'country_id' => 1,
            'views' => 0,
            'latitude' => 0,
            'longitude' => 0,
            'created_at' => now(),
            'updated_at' => now(),
            'name' => self::formatDisplayAddress($item) ?: ($item['UnparsedAddress'] ?? $listingKey),
            'location' => $item['UnparsedAddress'] ?? null,
            'PropertySubType' => $item['PropertySubType'] ?? null,
            'MlsStatus' => $mlsStatus,
            'TransactionType' => $item['TransactionType'] ?? null,
            'price' => $item['ListPrice'] ?? 0,
            'broker' => $item['ListOfficeName'] ?? null,
            'zip_code' => $item['PostalCode'] ?? null,
            'number_bedroom' => self::extractMainBedroomsFromAmp($item),
            'number_bathroom' => (int) ($item['BathroomsTotalInteger'] ?? 0),
            'number_floor' => self::extractNumberFloorFromAmp($item),
            // MySQL strict: NOT NULL columns without defaults must be set.
            'BedroomsBelowGrade' => max(0, (int) ($item['BedroomsBelowGrade'] ?? 0)),
            'ParkingSpaces' => max(0, (int) ($item['ParkingSpaces'] ?? 0)),
            'CoveredSpaces' => max(0, (int) ($item['CoveredSpaces'] ?? 0)),
            'Basement' => is_array($item['Basement'] ?? null)
                ? implode(', ', array_filter($item['Basement']))
                : (string) ($item['Basement'] ?? ''),
            'square' => is_array($item['LivingAreaRange'] ?? null) ? null : self::normalizeSquareStorage($item['LivingAreaRange'] ?? null),
            'listing_contract_date' => self::parseAmpDateForResync($item['ListingContractDate'] ?? $item['OriginalEntryTimestamp'] ?? null),
            'listing_modified_at' => self::parseAmpDateForResync($item['ModificationTimestamp'] ?? null),
            'close_date' => self::parseAmpDateForResync($item['CloseDate'] ?? $item['PurchaseContractDate'] ?? null),
            'purchase_contract_date' => self::parseAmpDateForResync($item['PurchaseContractDate'] ?? null),
            'expire_date' => self::parseAmpDateForResync($item['ExpirationDate'] ?? null),
            'ClosePrice' => (float) ($item['ClosePrice'] ?? 0),
            'private_notes' => $item['PrivateRemarks'] ?? null,
            'description' => $item['PublicRemarks'] ?? null,
            'content' => trim((string) ($item['PublicRemarks'] ?? ''))
                . (empty($item['PrivateRemarks']) ? '' : '<br>' . $item['PrivateRemarks']),
        ], $changes);

        // array_merge can overwrite with null from $changes — force safe ints.
        $row['BedroomsBelowGrade'] = max(0, (int) ($row['BedroomsBelowGrade'] ?? 0));
        $row['ParkingSpaces'] = max(0, (int) ($row['ParkingSpaces'] ?? 0));
        $row['CoveredSpaces'] = max(0, (int) ($row['CoveredSpaces'] ?? 0));
        if (! isset($row['Basement']) || $row['Basement'] === null) {
            $row['Basement'] = '';
        }

        $update = $changes;
        unset($update['latitude'], $update['longitude'], $update['external_id'], $update['id'], $update['unique_id']);
        \App\Support\PropertyExternalIdGate::updateOrInsert($listingKey, $row, $update);
        self::persistAmpSnapshot($listingKey, $item);
        self::clearListingHistoryCaches($listingKey);

        return 'imported';
    }

    /**
     * @return array<string, mixed>
     */
    public static function syncAddressHistoryForListing(
        string $listingKey,
        bool $dryRun = false,
        int $maxSiblings = 0,
        int $maxSeconds = 0
    ): array
    {
        $listingKey = strtoupper(trim($listingKey));
        // 0 = unlimited (manual artisan). Live/queue jobs pass a small cap.
        $maxSiblings = max(0, $maxSiblings);
        $maxSeconds = max(0, $maxSeconds);
        $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : 0.0;

        $stats = [
            'listing' => $listingKey,
            'amp_found' => 0,
            'imported' => 0,
            'updated' => 0,
            'skipped' => 0,
            'history_rows' => 0,
            'listing_ids' => [],
            'timed_out' => false,
            'last_op' => 'start',
        ];

        if ($listingKey === '') {
            return $stats;
        }

        $stats['last_op'] = 'resolve_local_record';
        $local = self::localPropertyArray($listingKey);
        $record = self::resolveFactRecordForDetail($listingKey, $local);

        if ($record === []) {
            $record = self::enrichRecordAddress(self::recordFromLocal($local ?? [], $listingKey));
        }

        $hasStreet = trim((string) ($record['StreetNumber'] ?? '')) !== ''
            && trim((string) ($record['StreetName'] ?? '')) !== '';

        // RollNumber is an extra AMP filter. Street is enough for siblings.
        // Skip the 30s×retry resync when the local row already has an address.
        if (! empty($record['ListingKey']) && empty($record['RollNumber']) && ! $hasStreet) {
            $stats['last_op'] = 'fetch_amp_property_resync';
            $raw = self::fetchAmpPropertyForResync($listingKey) ?: self::loadStoredAmpSnapshot($listingKey);

            if ($raw && ! empty($raw['RollNumber'])) {
                $record['RollNumber'] = $raw['RollNumber'];
            }
        } elseif (! empty($record['ListingKey']) && empty($record['RollNumber'])) {
            $raw = self::loadStoredAmpSnapshot($listingKey);
            if ($raw && ! empty($raw['RollNumber'])) {
                $record['RollNumber'] = $raw['RollNumber'];
            }
        }

        $stats['last_op'] = 'fetch_amp_address_listings';
        $candidates = self::fetchAmpListingsForAddressHistory($record, $deadline);
        $stats['amp_found'] = count($candidates);

        if ($deadline > 0 && microtime(true) >= $deadline) {
            $stats['timed_out'] = true;
        }

        // Process the anchor listing first, then a capped set of siblings.
        usort($candidates, function ($a, $b) use ($listingKey) {
            $ka = strtoupper((string) ($a['ListingKey'] ?? ''));
            $kb = strtoupper((string) ($b['ListingKey'] ?? ''));
            if ($ka === $listingKey) {
                return -1;
            }
            if ($kb === $listingKey) {
                return 1;
            }

            return 0;
        });

        $processed = 0;
        foreach ($candidates as $item) {
            if ($deadline > 0 && microtime(true) >= $deadline) {
                $stats['timed_out'] = true;
                $stats['skipped'] += count($candidates) - $processed;
                break;
            }

            if ($maxSiblings > 0 && $processed >= $maxSiblings) {
                $stats['skipped'] += count($candidates) - $processed;
                break;
            }

            try {
                $stats['last_op'] = 'import_sibling:' . strtoupper((string) ($item['ListingKey'] ?? ''));
                $result = self::importAmpHistoryListing($item, $dryRun);
            } catch (\Throwable $e) {
                self::safeLog('warning', '[syncAddressHistory] sibling import failed', [
                    'anchor' => $listingKey,
                    'sibling' => $item['ListingKey'] ?? null,
                    'error' => $e->getMessage(),
                    'exception_class' => $e::class,
                ]);
                $stats['skipped']++;
                $processed++;
                continue;
            }

            $processed++;
            $stats['listing_ids'][] = strtoupper((string) ($item['ListingKey'] ?? ''));

            if ($result === 'imported' || $result === 'would_import') {
                $stats['imported']++;
            } elseif ($result === 'updated' || $result === 'would_update') {
                $stats['updated']++;
            } else {
                $stats['skipped']++;
            }
        }

        if (! $dryRun) {
            self::clearAddressHistoryLookupCaches($record);
            self::clearListingHistoryCaches($listingKey);

            foreach ($stats['listing_ids'] as $relatedKey) {
                if ($relatedKey !== '' && $relatedKey !== $listingKey) {
                    self::clearListingHistoryCaches($relatedKey);
                }
            }

            $local = self::localPropertyArray($listingKey);
            $fact = self::resolveFactRecordForDetail($listingKey, $local);
            $history = self::fetchListingHistoryForDetail($listingKey, $local, $fact);
            $stats['history_rows'] = count($history);
        }

        return $stats;
    }

    /**
     * Drop short-lived street/unit lookup caches so Fast history sees freshly imported siblings.
     *
     * @param  array<string, mixed>  $record
     */
    public static function clearAddressHistoryLookupCaches(array $record): void
    {
        $record = self::enrichRecordAddress($record);
        $streetNumber = trim((string) ($record['StreetNumber'] ?? ''));
        $streetName = trim((string) ($record['StreetName'] ?? ''));
        $unitNumber = self::historyUnitFromRecord($record);

        if ($streetNumber === '' || $streetName === '') {
            return;
        }

        $legacyHash = md5(strtolower($streetNumber . '|' . $streetName . '|' . $unitNumber));
        Cache::forget('serik_addr_hist_v6_' . $legacyHash);
        Cache::forget('serik_addr_hist_v7_' . $legacyHash);

        $city = self::normalizeCityForHistory($record['City'] ?? null);
        Cache::forget('serik_addr_hist_v8_' . md5(strtolower($streetNumber . '|' . $streetName . '|' . $unitNumber . '|' . $city)));
        Cache::forget('serik_addr_hist_v9_' . md5(strtolower($streetNumber . '|' . $streetName . '|' . $unitNumber . '|' . $city)));
        Cache::forget('serik_addr_hist_v10_' . md5(strtolower($streetNumber . '|' . $streetName . '|' . $unitNumber . '|' . $city)));

        $unitHash = md5(json_encode([
            $record['StreetNumber'] ?? null,
            $record['StreetName'] ?? null,
            $record['UnitNumber'] ?? null,
        ]));
        Cache::forget('treb_unit_records_v1_' . $unitHash);
        Cache::forget('treb_unit_records_v2_' . $unitHash);
        Cache::forget('treb_unit_records_v3_' . $unitHash);
    }

    public static function clearListingHistoryCaches(string $listingKey): void
    {
        $listingKey = strtoupper(trim($listingKey));

        if ($listingKey === '') {
            return;
        }

        foreach (['treb_listing_history_v5_', 'treb_listing_history_v6_', 'treb_listing_history_detail_v6_', 'treb_listing_history_detail_v7_', 'treb_listing_history_detail_v8_', 'treb_listing_history_detail_v9_', 'treb_listing_history_detail_v10_', 'treb_listing_history_detail_v11_', 'treb_listing_history_detail_v12_', 'treb_listing_history_detail_v13_'] as $prefix) {
            Cache::forget($prefix . $listingKey);
            Cache::forget($prefix . $listingKey . '_guest');
            Cache::forget($prefix . $listingKey . '_auth');
        }

        self::clearPropertyRelatedCaches($listingKey);
    }
}
