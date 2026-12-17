<?php

namespace CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok;

use WPSocialReviews\Framework\Support\Arr;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class Helper
{
    public static function getConnectedSourceList()
    {
        $configs = get_option('wpsr_tiktok_connected_sources_config', []);
        $sourceList = Arr::get($configs, 'sources') ? $configs['sources'] : [];
        return $sourceList;
    }

    /**
     *
     * Resolve the header layout CSS class from the feed settings.
     * 'classic' keeps the original header, 'minimal' renders the flat header.
     *
     * @param $feed_settings
     *
     * @return string
     *
     **/
    public static function getHeaderLayoutClass($feed_settings = [])
    {
        $layout = Arr::get($feed_settings, 'header_settings.header_layout', 'classic');
        if (!in_array($layout, array('classic', 'minimal'), true)) {
            $layout = 'classic';
        }

        return 'wpsr-tiktok-feed-header-layout-' . $layout;
    }

    /**
     * Escape a description and link its hashtags to TikTok's tag pages. Plain URLs stay text.
     *
     * @param string $text Plain description text.
     *
     * @return string Safe HTML.
     */
    public static function linkHashtags($text)
    {
        $escaped = esc_html((string) $text);
        if ($escaped === '' || strpos($escaped, '#') === false) {
            return $escaped;
        }

        // A URL is matched first so its #fragment is not a tag. It continues only on URL characters and paired () or [],
        // so a closing ] } " > or emoji ends it and "[https://a.com]#tag" still links #tag. (?<!&) keeps &#039; whole.
        $urlChar = '(?:&amp;|[\p{L}\p{M}\p{N}\-._\~:\/?#@!$*+,;=%])';
        $linked = preg_replace_callback(
            '~[A-Za-z]+://' . $urlChar . '+(?:(?:\(' . $urlChar . '*\)|\[' . $urlChar . '*\])' . $urlChar . '*)*|(?<!&)#([\p{L}\p{M}\p{N}_]+)~u',
            static function ($match) {
                if (!isset($match[1]) || $match[1] === '') {
                    return $match[0];
                }

                return '<a href="' . esc_url('https://www.tiktok.com/tag/' . rawurlencode($match[1])) . '" target="_blank" rel="nofollow noopener noreferrer">#' . $match[1] . '</a>';
            },
            $escaped
        );

        return is_string($linked) ? $linked : $escaped;
    }
}