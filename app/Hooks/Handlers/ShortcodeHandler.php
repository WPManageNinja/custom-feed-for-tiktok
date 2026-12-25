<?php

/**
 * Renders TikTok feed templates through the core plugin's 'wpsocialreviews/*' hooks.
 */

namespace CustomFeedForTiktok\Application\Hooks\Handlers;
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

use CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok\TiktokFeed;
use WPSocialReviews\App\Services\GlobalSettings;
use WPSocialReviews\App\Hooks\Handlers\ShortcodeHandler as BaseShortCodeHandler;
use WPSocialReviews\Framework\Support\Arr;
use CustomFeedForTiktok\Application\Traits\LoadView;



class ShortcodeHandler
{
    use LoadView;
    public function renderTiktokTemplate($templateId, $platform)
    {
        // Tag the page so a LiteSpeed purge of wpsn_purge_tiktok clears it.
        if (defined('LSCWP_V')) {
            do_action('litespeed_tag_add', 'wpsn_purge_tiktok'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        }

        $shortcodeHandler = new BaseShortCodeHandler();

        $template_meta = $shortcodeHandler->templateMeta($templateId, $platform);
        $account_ids = Arr::get($template_meta, 'feed_settings.source_settings.selected_accounts');

        if(defined('WPSOCIALREVIEWS_VERSION') && version_compare(WPSOCIALREVIEWS_VERSION, '3.14.0', '>=')) {
            do_action('wpsocialreviews/before_display_tiktok_feed', $account_ids); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        }
        $feed = (new TiktokFeed())->getTemplateMeta($template_meta, $templateId);
        $settings      = $shortcodeHandler->formatFeedSettings($feed);


        $templateMapping = [
            'template1' => 'public/feeds-templates/tiktok/template1',
        ];

        $template = Arr::get($settings['feed_settings'], 'template', '');
        $layout = Arr::get($settings, 'feed_settings.layout_type');
        do_action('wp_social_review_loading_layout_' . $layout, $templateId, $settings); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        $pagination_settings = $shortcodeHandler->formatPaginationSettings($feed);

        $translations = GlobalSettings::getTranslations();
        $global_settings = get_option('wpsr_tiktok_global_settings');
        $advanceSettings = (new GlobalSettings())->getGlobalSettings('advance_settings');
        $hasLatestPost = Arr::get($settings, 'dynamic.has_latest_post', false);
        $feeds = Arr::get($settings, 'dynamic.items', []);

        if (Arr::get($settings['feed_settings'], 'post_settings.display_mode') === 'popup') {
            $feeds = $settings['feeds'];
            foreach ($feeds as $index => $feed) {
                $create_time = Arr::get($feed, 'created_at');
                /* translators: %s: Human-readable time difference. */
                $feeds[$index]['time_ago'] = sprintf(__('%s ago', 'custom-feed-for-tiktok'), human_time_diff($create_time));
            }
            $shortcodeHandler->makePopupModal($feeds, $settings['header'], $settings['feed_settings'], $templateId, $platform);
            $shortcodeHandler->enqueuePopupScripts();
        }

        $image_settings = [
            'optimized_images' => Arr::get($global_settings, 'global_settings.optimized_images', 'false'),
            'has_gdpr' => Arr::get($advanceSettings, 'has_gdpr', "false")
        ];
        // Writing avatar_url into missing header data would make header.php draw an empty header.
        if (!empty(Arr::get($settings, 'header.data.user'))) {
            $dp = Arr::get($settings, 'header.data.user.avatar_url');
            if ($image_settings['optimized_images'] === 'true') {
                // As on Instagram, an avatar not saved yet comes from TikTok unless GDPR allows only local images.
                $localAvatar = Arr::get($settings, 'header.avatar.local_avatar');
                $dp = $localAvatar ?: ($image_settings['has_gdpr'] === 'true' ? '' : $dp);
            }
            $settings['header']['data']['user']['avatar_url'] = $dp;
        }

        // Resize client-side when optimized images are on and some images aren't resized yet.
        $resizedImages = Arr::get($settings, 'dynamic.resize_data', []);
        $needsResizer = Arr::get($image_settings, 'optimized_images', 'false') === 'true' && (count($resizedImages) < count($feeds) || $hasLatestPost);
        if ($needsResizer) {
            wp_enqueue_script('wpsr-image-resizer');
        }

        $hasLoadMoreButton = TiktokTemplateHandler::hasLoadMoreButton($settings['feeds'], $pagination_settings, $settings['layout_type']);
        if (TiktokTemplateHandler::needsPublicScript($settings['feed_settings'], $needsResizer, $hasLoadMoreButton)) {
            $shortcodeHandler->enqueueScripts();
        }
        do_action('wpsocialreviews/load_template_assets', $templateId); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        $html = '';
        $error_data = Arr::get($settings['dynamic'], 'error_message');
        if (Arr::get($error_data, 'error_message')) {
            $html .= apply_filters('wpsocialreviews/display_frontend_error_message', $platform, $error_data['error_message'], $account_ids); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        } elseif ($error_data) {
            $html .= apply_filters('wpsocialreviews/display_frontend_error_message', $platform, $error_data, $account_ids); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        }

        $template_body_data = [
            'templateId'    => $templateId,
            'feeds'         => $settings['feeds'],
            'template_meta' => $settings['feed_settings'],
            'paginate'      => $pagination_settings['paginate'],
            'sinceId'       => $pagination_settings['sinceId'],
            'maxId'         => $pagination_settings['maxId'],
            'pagination_settings' => $pagination_settings,
            'translations'  => $translations,
            'image_settings' => $image_settings,
        ];

        $html .=  $this->loadView('public/feeds-templates/tiktok/header', array(
            'templateId'    => $templateId,
            'template'      => $template,
            'header'        => Arr::get($settings, 'header.data.user'),
            'feed_settings' => $settings['feed_settings'],
            'layout_type'   => $settings['layout_type'],
            'column_gaps'   => $settings['column_gaps'],
            'translations'  => $translations
        ));

        if (defined('WPSOCIALREVIEWS_PRO') && $template !== 'template1') {
            $html .= apply_filters('custom_feed_for_tiktok/add_tiktok_feed_template', $template_body_data);
        } else {
            $html .= $this->loadView('public/feeds-templates/tiktok/template1', $template_body_data);
        }

        $html .= $this->loadView('public/feeds-templates/tiktok/footer', array(
            'templateId'      => $templateId,
            'feed_settings'   => $settings['feed_settings'],
            'layout_type'     => $settings['layout_type'],
            'column_gaps'     => $settings['column_gaps'],
            'paginate'        => $pagination_settings['paginate'],
            'has_load_more_button' => $hasLoadMoreButton,
            'header'        => $settings['header']['data']['user'] ?? '',
            'total'           => $pagination_settings['total'],
        ));

        return $html;
    }
}
