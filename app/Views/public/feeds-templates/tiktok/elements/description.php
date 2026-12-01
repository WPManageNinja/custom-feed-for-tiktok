<?php
use CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok\Helper as TiktokHelper;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

$wpsr_tiktok_description = $content_length ? wp_trim_words($message, $content_length, '...') : $message; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
// Hashtags are linked here; wpsr_more_added tells the public script to leave the text alone.
?>
<div class="wpsr-feed-description-link">
    <p class="wpsr-feed-description-text wpsr-tiktok-feed-content wpsr_more_added" dir="auto">
        <?php echo TiktokHelper::linkHashtags($wpsr_tiktok_description); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- linkHashtags() escapes the text and builds each link with esc_url(). ?>
    </p>
</div>