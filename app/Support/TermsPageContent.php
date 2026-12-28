<?php

namespace App\Support;

use Botble\Page\Models\Page;

/**
 * Public Terms page copy. CMS text still contains placeholder brackets.
 */
final class TermsPageContent
{
    public static function apply(?string $html, mixed $page = null): ?string
    {
        if (! is_string($html) || $html === '') {
            return $html;
        }

        if (! self::isTermsPage($page)) {
            return $html;
        }

        $html = str_replace('[05 Mar 2026]', '05 Mar 2026', $html);

        $linked = preg_replace(
            '/\[\s*<a\b[^>]*>\s*(?:<span[^>]*>)?\s*www\.serik\.ca(?:&nbsp;|\s)*(?:<\/span>)?\s*<\/a>\s*\]/i',
            '<a href="https://www.serik.ca">www.serik.ca</a>',
            $html
        );

        if (is_string($linked)) {
            $html = $linked;
        }

        $plain = preg_replace(
            '/\[\s*www\.serik\.ca\s*\]/i',
            '<a href="https://www.serik.ca">www.serik.ca</a>',
            $html
        );

        return is_string($plain) ? $plain : $html;
    }

    private static function isTermsPage(mixed $page): bool
    {
        $path = trim((string) request()->path(), '/');
        if (in_array($path, ['term-and-conditions', 'terms-conditions', 'terms', 'terms-of-service'], true)) {
            return true;
        }

        if ($page instanceof Page) {
            $name = html_entity_decode(strip_tags((string) $page->name), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return strcasecmp(trim($name), 'Terms & Conditions') === 0
                || strcasecmp(trim($name), 'Terms and Conditions') === 0;
        }

        return false;
    }
}
