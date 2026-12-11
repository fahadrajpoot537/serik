<?php

namespace Botble\RssFeed\Supports;

use Botble\Base\Facades\Html;
use Botble\Language\Facades\Language;
use Botble\RssFeed\Feed;
use Illuminate\Support\Collection;

class RssFeed
{
    public function addFeedLink(string $url, string $title): self
    {
        add_filter(THEME_FRONT_HEADER, function ($html) use ($url, $title) {
            $html .= Html::style($url, [
                    'rel' => 'alternate',
                    'type' => 'application/atom+xml',
                    'title' => $title,
                    'media' => null,
                ])->toHtml() . PHP_EOL;

            if (is_plugin_active('language')) {
                $supportedLocales = Language::getSupportedLocales();

                foreach (array_keys($supportedLocales) as $supportedLocale) {
                    if ($supportedLocale == Language::getDefaultLocale()) {
                        continue;
                    }

                    $html .= Html::style(Language::getLocalizedURL($supportedLocale, $url), [
                            'rel' => 'alternate',
                            'type' => 'application/atom+xml',
                            'title' => $title,
                            'media' => null,
                        ])->toHtml() . PHP_EOL;
                }
            }

            return $html;
        }, 112);

        return $this;
    }

    public function renderFeedItems(Collection $items, string $title, string $description): Feed
    {
        $locale = is_plugin_active('language') ? Language::getCurrentLocaleCode() : 'en-US';

        return new Feed($title, $items, request()->url(), 'plugins/rss-feed::rss', $description, $locale);
    }

    public function remoteFilesize(string $url): int
    {
        // get_headers() uses default_socket_timeout (often 60s) per URL.
        // /feed/properties did this for every image and IIS closed the request
        // at 70–97s with HTTP 500. Enclosure length is optional.
        return 0;
    }
}
