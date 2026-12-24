<?php

namespace CustomFeedForTiktok\Application\Hooks\Handlers;
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

use CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok\TiktokFeed;
use CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok\Config;
use WPSocialReviews\Framework\Support\Arr;
use WPSocialReviews\App\Services\Helper as GlobalHelper;
use WPSocialReviews\App\Services\GlobalSettings;
use CustomFeedForTiktok\Application\Traits\LoadView;
use WPSocialReviews\App\Hooks\Handlers\ShortcodeHandler;


class TiktokTemplateHandler
{
    private static $gdprSettings = null;

    /**
     * Every TiktokFeed instance registers its own hooks, so build one per request, not one per post.
     */
    private function getGdprSettings()
    {
        if (self::$gdprSettings === null) {
            self::$gdprSettings = (new TiktokFeed())->getGdprSettings('tiktok');
        }

        return self::$gdprSettings;
    }

    /**
     *
     * Render parent opening div for the template item
     *
     * @param $template_meta
     *
     * @since 3.13.0
     *
     **/
    use LoadView;
    public function renderTemplateItemWrapper($template_meta = [])
    {
        $desktop_column = Arr::get($template_meta, 'responsive_column_number.desktop');
        $tablet_column = Arr::get($template_meta, 'responsive_column_number.tablet');
        $mobile_column = Arr::get($template_meta, 'responsive_column_number.mobile');

        $classes = 'wpsr-mb-30 wpsr-col-' . esc_attr($desktop_column) . ' wpsr-col-sm-' . esc_attr($tablet_column) . ' wpsr-col-xs-' . esc_attr($mobile_column);
        $html = $this->loadView('public/feeds-templates/tiktok/elements/item-parent-wrapper', array(
            'classes' => $classes,
        ));
        echo wp_kses_post($html);
    }

    public function renderFeedAuthor($feed = [], $template_meta = [])
    {
        $html = $this->loadView('public/feeds-templates/tiktok/elements/author', array(
            'feed'          => $feed,
            'account'       => Arr::get($feed, 'user'),
            'template_meta' => $template_meta
        ));

        echo wp_kses_post($html);
    }

    public function renderFeedAuthorName($feed = [], $template_meta = [])
    {
        $html = $this->loadView('public/feeds-templates/tiktok/elements/author-name', array(
            'account'       => Arr::get($feed, 'user'),
            'template_meta' => $template_meta
        ));

        echo wp_kses_post($html);
    }

    public function renderFeedDescription($feed = [], $template_meta = [])
    {
        if (Arr::get($template_meta, 'post_settings.display_description') === 'false') {
            return;
        }
        $allowed_tags = GlobalHelper::allowedHtmlTags();
        $text = Arr::get($feed, 'text');
        if (strlen($text) === 0) {
            return;
        }

        $html =$this->loadView('public/feeds-templates/tiktok/elements/description', array(
            'feed'          => $feed,
            'allowed_tags'  => $allowed_tags,
            'message'       => $text,
            'content_length'  => Arr::get($template_meta, 'post_settings.content_length' , null),
        ));
        echo wp_kses_post($html);
    }

    public function renderFeedMedia($feed = [], $template_meta = [], $index = null, $page_start = 0)
    {
        $html = $this->loadView('public/feeds-templates/tiktok/elements/media', array(
            'feed'          => $feed,
            'template_meta' => $template_meta,
            'image_settings' => $this->getGdprSettings(),
            'cover_attributes' => self::getCoverAttributes($index, $template_meta, null, $page_start)
        ));

        // wp_kses_post() drops fetchpriority.
        $allowed_html = wp_kses_allowed_html('post');
        $allowed_html['img']['fetchpriority'] = true;
        echo wp_kses($html, $allowed_html);
    }

    /**
     * Prints the cover's loading hints inside its <img> tag. Pro templates 2–4 fire this action.
     */
    public function renderCoverAttributes($index = null, $template_meta = [], $first_row = null, $page_start = 0)
    {
        foreach (self::getCoverAttributes($index, $template_meta, $first_row, $page_start) as $name => $value) {
            echo ' ' . esc_attr($name) . '="' . esc_attr($value) . '"';
        }
    }

    /**
     * Loading hints for a cover.
     *
     * @param int|null $index The post's position in the whole feed. Null adds no loading hints.
     * @param array $template_meta
     * @param int|null $first_row Covers in the first desktop rows, for a template with its own layout. Null reads the layout settings.
     * @param int $page_start Index of the first post on the rendered page. Above 0 means a load-more page.
     * @return array Attribute name => value.
     */
    public static function getCoverAttributes($index = null, $template_meta = [], $first_row = null, $page_start = 0)
    {
        // TikTok's API covers are 300×400. The tile CSS sizes the image, so these set only its shape.
        $attributes = ['width' => '300', 'height' => '400'];

        if (!is_numeric($index)) {
            return $attributes;
        }

        $index = (int) $index;
        $layout_type = Arr::get($template_meta, 'layout_type', 'grid');
        // Same gate as template1.php: without Pro, a saved carousel renders as a grid.
        if ($layout_type === 'carousel' && !defined('WPSOCIALREVIEWS_PRO')) {
            $layout_type = 'grid';
        }

        if (is_numeric($first_row)) {
            $first_row = (int) $first_row;
        } elseif ($layout_type === 'carousel') {
            $first_row = (int) Arr::get($template_meta, 'carousel_settings.responsive_slides_to_show.desktop', 3);
        } else {
            // Posts per row for each wpsr-col-* class. "5" and "1" are 20% and 10% wide, not 12-part columns.
            $posts_per_row = ['12' => 1, '6' => 2, '5' => 5, '4' => 3, '3' => 4, '2' => 6, '1' => 10];
            $desktop_column = (string) Arr::get($template_meta, 'responsive_column_number.desktop', '4');
            $first_row = Arr::get($posts_per_row, $desktop_column, 1);
        }
        $first_row = max(1, (int) $first_row);

        // Masonry tiles move when a late image loads. An explicit eager also stops WordPress lazy-loading the first row.
        $is_first_page = !is_numeric($page_start) || (int) $page_start <= 0;
        $attributes['loading'] = ($layout_type === 'masonry' || ($is_first_page && $index < $first_row)) ? 'eager' : 'lazy';

        if ($index === 0) {
            $attributes['fetchpriority'] = 'high';
        }

        return $attributes;
    }

    public function renderFeedIcon($class = '')
    {
        $html = $this->loadView('public/feeds-templates/tiktok/elements/icon', array(
            'class' => $class
        ));
        echo wp_kses_post($html);
    }

    public function getPaginatedFeedHtml($templateId = null, $page = null , $feed_id = null , $feed_type = '')
    {
        $shortcodeHandler = new ShortcodeHandler();
        $template_meta = $shortcodeHandler->templateMeta($templateId, 'tiktok');
        $templateNumber = Arr::get($template_meta, 'feed_settings.template');
        $feed = (new TiktokFeed())->getTemplateMeta($template_meta);
        $settings = $shortcodeHandler->formatFeedSettings($feed);
        $pagination_settings = $shortcodeHandler->formatPaginationSettings($feed);
        $sinceId = (($page - 1) * $pagination_settings['paginate']);
        $maxId = ($sinceId + $pagination_settings['paginate']) - 1;
        $gdpr_settings = $this->getGdprSettings();

        $template_body_data = [
            'templateId'    => $templateId,
            'feeds'         => $settings['feeds'],
            'template_meta' => $settings['feed_settings'],
            'paginate'      => $pagination_settings['paginate'],
            'sinceId'       => $sinceId,
            'maxId'         => $maxId,
            'translations'  => GlobalSettings::getTranslations(),
            'image_settings' => $gdpr_settings
        ];

        if (defined('WPSOCIALREVIEWS_PRO') && $templateNumber !== 'template1') {
            $html = apply_filters('custom_feed_for_tiktok/add_tiktok_feed_template', $template_body_data); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            return $html;
        } else {
            return (string)$this->loadView('public/feeds-templates/tiktok/template1', $template_body_data);
        }
    }

    public function renderLoadMoreButton ($template_meta = null, $templateId = null, $paginate = null, $layout_type = "", $total = null, $feed_type = "", $feed = null)
    {
        $html = $this->loadView('public/feeds-templates/tiktok/elements/load-more', array(
            'template_meta' => $template_meta,
            'templateId' => $templateId,
            'paginate' => $paginate,
            'layout_type' => $layout_type,
            'feed_type' => $feed_type,
            'feed' => $feed,
            'total' => $total
        ));
        echo wp_kses_post($html);
    }

    public function formatTiktokConfig($configs = [] , $response = [])
    {
        return Config::formatTiktokConfig($configs, $response);
    }

    public function getTemplateMeta($template_meta = [])
    {
        return (new TiktokFeed())->getTemplateMeta($template_meta);
    }

    /**
     * Whether a feed prints its Load More button: only when it has more posts than its first page shows.
     *
     * @param array $feeds
     * @param array $pagination_settings
     * @param string $layout_type
     * @return bool
     **/
    public static function hasLoadMoreButton($feeds, $pagination_settings, $layout_type)
    {
        return Arr::get($pagination_settings, 'pagination_type') === 'load_more'
            && $layout_type !== 'carousel'
            && is_array($feeds)
            && count($feeds) > (int) Arr::get($pagination_settings, 'paginate');
    }

    /**
     * Whether a feed needs the public script: the Load More button, the popup, or the image resizer,
     * which reads the params printed with it. Masonry and carousel load it through their layout hooks.
     *
     * @param array $feed_settings
     * @param bool $needs_resizer
     * @param bool $has_load_more_button
     * @return bool
     **/
    public static function needsPublicScript($feed_settings, $needs_resizer, $has_load_more_button)
    {
        if ($needs_resizer || $has_load_more_button) {
            return true;
        }

        return Arr::get($feed_settings, 'post_settings.display_mode') === 'popup';
    }
}