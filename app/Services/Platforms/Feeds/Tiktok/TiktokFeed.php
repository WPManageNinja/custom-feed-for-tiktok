<?php

namespace CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok;

use CustomFeedForTiktok\Application\Services\Platforms\Feeds\Tiktok\Config as TiktokConfig;
use WPSocialReviews\App\Services\DataProtector;
use WPSocialReviews\App\Services\GlobalSettings;
use WPSocialReviews\App\Services\Platforms\Feeds\BaseFeed;
use WPSocialReviews\App\Services\Platforms\Feeds\CacheHandler;
use WPSocialReviews\App\Services\Platforms\PlatformErrorManager;
use WPSocialReviews\App\Services\Platforms\Feeds\Common\FeedFilters;
use WPSocialReviews\App\Services\Platforms\ImageOptimizationHandler;
use WPSocialReviews\App\Services\Platforms\PlatformData;
use WPSocialReviews\Framework\Support\Arr;
use WPSocialReviews\App\Services\Helper;
use WPSocialReviews\App\Services\Platforms\RemoteAuth;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class TiktokFeed extends BaseFeed
{
    /**
     * TikTok app generation the account was authorized against.
     * Bump when the TikTok developer app changes; accounts without it must reconnect.
     */
    const AUTH_APP_VERSION = 2;

    /** The hourly update refreshes a token this long before it expires. Longer than one hour, so one run falls inside it. */
    const TOKEN_REFRESH_AHEAD = 2 * HOUR_IN_SECONDS;

    /** A request that must call TikTok refreshes the token itself only this close to expiry. */
    const TOKEN_REFRESH_BUFFER = 5 * MINUTE_IN_SECONDS;

    const TOKEN_REFRESH_BACKOFF = 15 * MINUTE_IN_SECONDS;

    /** Longer than the 30 s bridge timeout, so only a lock left by a request that died is taken over. */
    const TOKEN_REFRESH_LOCK_TTL = MINUTE_IN_SECONDS;

    public $platform = 'tiktok';
    protected $authProvider = 'tiktok';
    protected $authFlow = 'feed';
    public $feedData = [];
    protected $protector;
    protected $platfromData;
    private $remoteFetchUrl = 'https://open.tiktokapis.com/v2/';
    protected $cacheHandler;
    private $client_key = '';
    private $client_secret = '';
    private $redirect_uri = 'https://wpsocialninja.com/api/tiktok_callback';
    private $postId = null;
    /** Set when a feed or header fetch stores new data, so the scheduled update knows to clear the page cache. */
    private $storedNewData = false;
    
    protected $errorManager;

    /** @var array<string, bool> Accounts whose refresh failed. The feed and the header of one template then wait on the bridge once. */
    private $failedRefreshes = [];

    public function __construct()
    {
        parent::__construct($this->platform);
        $this->cacheHandler = new CacheHandler('tiktok');
        $this->protector = new DataProtector();
        $this->platfromData = new PlatformData($this->platform);
        (new ImageOptimizationHandler($this->platform))->registerHooks();
        $this->errorManager = new PlatformErrorManager($this->platform);
        add_action('wpsr_tiktok_send_email_report', array($this, 'maybeSendFeedIssueEmail'));
    }

    public function pushValidPlatform($platforms)
    {
        $isActive = get_option('wpsr_tiktok_connected_sources_config');
        if ($isActive) {
            $platforms['tiktok'] = __('TikTok', 'custom-feed-for-tiktok');
        }
        return $platforms;
    }

    public function handleCredential($args = [])
    {
        try {
            if (!empty($args['access_code'])) {
                $this->saveVerificationConfigs($args['access_code']);
            }

            wp_send_json_success([
                'message' => __('You are Successfully Verified.', 'custom-feed-for-tiktok'),
                'status' => true
            ], 200);

        } catch (\Exception $exception) {
            wp_send_json_error([
                'message' => $exception->getMessage()
            ], 423);
        }
    }

    protected function getAccessToken($access_code = '')
    {
//        $app_credentials = $this->getAppCredentials();

        $args = build_query(array(
//            'client_key' => Arr::get($app_credentials, 'client_id'),
//            'client_secret' => $this->protector->maybe_decrypt(Arr::get($app_credentials, 'client_secret')),
            'client_key' => $this->client_key,
            'client_secret' => $this->client_secret,
            'code' => $access_code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirect_uri,
//            'redirect_uri' => Arr::get($app_credentials, 'redirect_uri')
        ));

        $fetchUrl = $this->remoteFetchUrl . 'oauth/token/';

        $response = wp_remote_post($fetchUrl, array(
            'body' => $args,
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        ));

        if (is_wp_error($response)) {
            throw new \Exception($response->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if (200 !== wp_remote_retrieve_response_code($response)) {
            $errorMessage = $this->getErrorMessage($response);
            throw new \Exception($errorMessage); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $response;
    }

    public function saveVerificationConfigs($access_code = '')
    {
        $response = $this->getAccessToken($access_code);

        if (200 === wp_remote_retrieve_response_code($response)) {
            $token = json_decode(wp_remote_retrieve_body($response), true);
            $this->persistTokenConfig($token);
        }
    }

    /**
     * Verify a TikTok token, fetch the account profile and store it as a connected source.
     *
     * Shared by the legacy access-code flow (saveVerificationConfigs) and the remote auth
     * bridge flow (persistAuthResult). The token array is the decoded TikTok oauth/token
     * response: access_token, refresh_token, expires_in, refresh_expires_in, open_id.
     *
     * @param array $token
     * @return array account metadata (open_id, display_name, username)
     * @throws \Exception
     */
    protected function persistTokenConfig($token = [])
    {
        $access_token = Arr::get($token, 'access_token');
        if (empty($access_token)) {
            throw new \Exception(__('TikTok access token is missing.', 'custom-feed-for-tiktok')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $refresh_token = Arr::get($token, 'refresh_token');
        $refresh_expires_in = Arr::get($token, 'refresh_expires_in');
        $expires_in = intval(Arr::get($token, 'expires_in'));
        $open_id = Arr::get($token, 'open_id');

        $fetchUrl = $this->remoteFetchUrl . 'user/info/?fields=avatar_url,display_name,profile_deep_link';
        $response = wp_remote_get($fetchUrl, [
            'headers' => [
                'Authorization' => "Bearer " . $access_token,
                'Content-Type' => 'application/json'
            ],
        ]);

        do_action( 'wpsocialreviews/tiktok_feed_api_connect_response', $response ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        if (is_wp_error($response)) {
            throw new \Exception($response->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if (200 !== wp_remote_retrieve_response_code($response)) {
            $errorMessage = $this->getErrorMessage($response);
            throw new \Exception($errorMessage); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if(Arr::get($response, 'error.code') && (new PlatformData('tiktok'))->isAppPermissionError($response)){
            do_action( 'wpsocialreviews/tiktok_feed_app_permission_revoked' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        }

        $responseArr = json_decode(wp_remote_retrieve_body($response), true);
        $name = Arr::get($responseArr, 'data.user.display_name');
        $profile_url = Arr::get($responseArr, 'data.user.profile_deep_link');
        $avatar = Arr::get($responseArr, 'data.user.avatar_url');

        $data = [
            'display_name' => $name,
            'avatar_url' => $avatar,
            'profile_url' => $profile_url,
            'access_token' => $this->protector->encrypt($access_token),
            'refresh_token' => $refresh_token,
            'expiration_time' => time() + $expires_in,
            'refresh_expires_in' => $refresh_expires_in,
            'open_id' => $open_id,
            'auth_app_version' => self::AUTH_APP_VERSION,
            'error_message'  => '',
            'error_code'     => '',
            'has_app_permission_error'     => false,
            'has_critical_error'     => false,
            'encryption_error'     => false,
        ];

        $sourceList = $this->getFreshConnectedSourceList();
        $sourceList[$open_id] = $data;
        $accountArgs = [
            'user_id' => $open_id,
            'username' => $open_id,
        ];

        $this->clearFeedCache($open_id);
        $this->errorManager->removeErrors('connection', $accountArgs);
        update_option('wpsr_tiktok_connected_sources_config', array('sources' => $sourceList));

        // add global tiktok settings when user verified
        $this->setGlobalSettings();

        return [
            'open_id'      => $open_id,
            'display_name' => $name,
            'username'     => $open_id,
        ];
    }

    /**
     * Persist a token returned by the remote auth bridge.
     *
     * Called by BaseFeed::consumeAuth via RemoteAuth::consumeAuth after the bridge
     * has completed OAuth and the plugin has decrypted/claimed the token.
     *
     * @param array $result
     * @return array
     * @throws \RuntimeException
     */
    protected function persistAuthResult($result)
    {
        if (!Arr::get($result, 'ok')) {
            return $result;
        }

        $platform = Arr::get($result, 'platform', '');
        if ($platform && $platform !== $this->platform) {
            throw new \RuntimeException(__('Invalid auth platform response.', 'custom-feed-for-tiktok')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $token = Arr::get($result, 'token', []);
        $result['account']  = $this->persistTokenConfig($token);
        $result['platform'] = $this->platform;

        return $result;
    }

    protected function formatAuthResultForResponse($result)
    {
        return [
            'ok'       => true,
            'platform' => $this->platform,
            'account'  => Arr::get($result, 'account', []),
        ];
    }

    /**
     * Returns the access token to call TikTok with, refreshed first if it expires within $refreshAhead seconds.
     * No refresh while another request holds the refresh lock, or during the back-off after a failure if the token still works.
     *
     * @return string|false False when the token has expired and another request is renewing it. Do not call TikTok then.
     */
    public function maybeRefreshToken($account, $refreshAhead = self::TOKEN_REFRESH_BUFFER)
    {
        $accessToken = Arr::get($account, 'access_token');
        $userId = Arr::get($account, 'open_id');
        $sourceList = $this->getConnectedSourceList();

        if (empty($userId) || !array_key_exists($userId, $sourceList)) {
            return $this->protector->decrypt($accessToken) ?: $accessToken;
        }

        $existingData = $sourceList[$userId];
        $currentToken = $this->resolveAccessToken($existingData, $accessToken);

        if (isset($this->failedRefreshes[$userId]) || !$this->isTokenRefreshDue($existingData, $refreshAhead)) {
            return $currentToken;
        }

        if (!$this->acquireRefreshLock($userId)) {
            // TikTok answers an expired token with a 401 that core reads as a revoked app, and emails the owner.
            return $this->hasTokenExpired($existingData) ? false : $currentToken;
        }

        try {
            // Read again under the lock: a request that refreshed since the read above has rotated the refresh token.
            $existingData = Arr::get($this->getFreshConnectedSourceList(), $userId, []);
            $currentToken = $this->resolveAccessToken($existingData, $accessToken);
            if (!$this->isTokenRefreshDue($existingData, $refreshAhead)) {
                return $currentToken;
            }

            $refreshToken = Arr::get($existingData, 'refresh_token', '');
            $refreshResult = $this->refreshAccessToken($refreshToken, $userId);
            if (is_string($refreshResult) && '' !== $refreshResult) {
                return $refreshResult;
            }

            $this->failedRefreshes[$userId] = true;
            $this->updateRefreshedSource($userId, $refreshToken, ['token_refresh_failed_at' => time()]);
            return $currentToken;
        } finally {
            $this->releaseRefreshLock($userId);
        }
    }

    /** The stored token wins: a caller can hold a copy read before a refresh replaced it. */
    private function resolveAccessToken($account, $fallback)
    {
        $token = Arr::get($account, 'access_token', '');
        if (empty($token)) {
            $token = $fallback;
        }

        $decrypted = $this->protector->decrypt($token);
        return $decrypted ? $decrypted : $token;
    }

    private function isTokenRefreshDue($account, $refreshAhead)
    {
        if (empty($account) || empty(Arr::get($account, 'refresh_token'))) {
            return false;
        }

        // No back-off once the token has expired: TikTok refuses it, and core reads that 401 as a revoked app.
        $failedAt = (int) Arr::get($account, 'token_refresh_failed_at', 0);
        if ($failedAt && $failedAt + self::TOKEN_REFRESH_BACKOFF > time() && !$this->hasTokenExpired($account)) {
            return false;
        }

        return $this->shouldRefreshToken($account, $refreshAhead);
    }

    private function hasTokenExpired($account)
    {
        $expirationTime = (int) Arr::get($account, 'expiration_time', 0);

        return $expirationTime > 0 && $expirationTime <= time();
    }

    /**
     * Skips this request's option cache, which can still hold tokens that another request replaced.
     * Every save writes the whole list, so read it with this first, or the save puts the replaced tokens back.
     */
    private function getFreshConnectedSourceList()
    {
        wp_cache_delete('wpsr_tiktok_connected_sources_config', 'options');
        wp_cache_delete('alloptions', 'options');
        return $this->getConnectedSourceList();
    }

    private function refreshLockName($userId)
    {
        return 'wpsr_tiktok_token_refresh_lock_' . md5($userId);
    }

    /** One query each, so two requests cannot both take the lock. add_option() reads before it writes. */
    private function acquireRefreshLock($userId)
    {
        global $wpdb;

        $name = $this->refreshLockName($userId);
        $now = time();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock, must skip the option cache
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) $now
        ));

        if ($inserted) {
            return true;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock, must skip the option cache
        return (bool) $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
            (string) $now,
            $name,
            $now - self::TOKEN_REFRESH_LOCK_TTL
        ));
    }

    private function releaseRefreshLock($userId)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row never enters the option cache
        $wpdb->delete($wpdb->options, ['option_name' => $this->refreshLockName($userId)]);
    }

    /** Refreshes tokens before they expire, so a visitor's render never waits on the bridge. */
    public function doCronEvent()
    {
        $this->refreshTokensDueSoon();
        parent::doCronEvent();
    }

    private function refreshTokensDueSoon()
    {
        foreach ($this->getConnectedSourceList() as $openId => $source) {
            if (empty($openId) || empty($source['access_token'])) {
                continue;
            }

            $this->maybeRefreshToken([
                'access_token' => $source['access_token'],
                'open_id'      => $openId,
            ], self::TOKEN_REFRESH_AHEAD);
        }
    }

    public function refreshAccessToken($refreshTokenReceived, $userId)
    {
        // Older core lacks RemoteAuth; boot file already shows an update notice.
        if (!class_exists(RemoteAuth::class)) {
            return ['error_message' => 'Token refresh unavailable'];
        }

        // Refresh through the wpsn-auth bridge — the TikTok client secret now lives only there.
        $token = RemoteAuth::refreshAuth('tiktok', 'feed', $refreshTokenReceived);

        if (is_wp_error($token)) {
            $errorData = [
                // Generic, safe-to-store reason + code — never the raw bridge/provider message.
                'error_message' => $token->get_error_message(),
                'error_code'    => $token->get_error_code(),
            ];
            // While the token still works, the feed is fine and the next update tries again, so show the admin no error yet.
            if ($this->hasTokenExpired(Arr::get($this->getConnectedSourceList(), $userId, []))) {
                $this->updateRefreshedSource($userId, $refreshTokenReceived, $errorData);
            }
            return $errorData;
        }

        if (!empty($token['access_token'])) {
            // created_at is the bridge's clock; use it as the issued-at for expiry math.
            $createdAt = (int) Arr::get($token, 'created_at', time());
            $expiresIn = intval(Arr::get($token, 'expires_in', 0));

            $updateData = [
                'access_token'    => $this->protector->encrypt($token['access_token']),
                // TikTok ROTATES the refresh token — always persist the new one for next refresh.
                'refresh_token'   => Arr::get($token, 'refresh_token', $refreshTokenReceived),
                'expiration_time' => $createdAt + $expiresIn,
                'open_id'         => Arr::get($token, 'open_id', $userId),
                'error_message'   => '', // Clear previous errors
                'error_code'      => '',
                'token_refresh_failed_at' => 0,
            ];

            $this->updateRefreshedSource($userId, $refreshTokenReceived, $updateData);
            return $token['access_token'];
        }

        return ['error_message' => 'Invalid refresh response'];
    }

    /** Writes nothing when the account was reconnected or disconnected during the bridge call. */
    private function updateRefreshedSource($userId, $sentRefreshToken, $data)
    {
        $sourceList = $this->getFreshConnectedSourceList();
        if (!isset($sourceList[$userId]) || Arr::get($sourceList[$userId], 'refresh_token') !== $sentRefreshToken) {
            return;
        }

        $sourceList[$userId] = array_merge($sourceList[$userId], $data);
        update_option('wpsr_tiktok_connected_sources_config', ['sources' => $sourceList]);
    }

    public function getVerificationConfigs()
    {
        $connected_source_list  = $this->getConnectedSourceList();
        foreach ($connected_source_list as $openId => $source) {
            $connected_source_list[$openId]['needs_reconnect'] = (int) Arr::get($source, 'auth_app_version', 0) < self::AUTH_APP_VERSION;
        }
        wp_send_json_success([
            'connected_source_list'  => $connected_source_list,
            'status'                 => true,
        ], 200);
    }

    public function clearVerificationConfigs($userId)
    {
        $sources = $this->getConnectedSourceList();

        $sources[$userId]['open_id'] = $userId;
        $sources[$userId]['user_id'] = $userId;
        $sources[$userId]['username'] = $userId;

        $this->errorManager->removeErrors('connection',  $sources[$userId]);
        $this->errorManager->removeErrors('platform_data_deleted');

        $this->platfromData->deleteDataByUser($sources[$userId]);
        $sources = $this->getFreshConnectedSourceList();
        unset($sources[$userId]);
        update_option('wpsr_tiktok_connected_sources_config', array('sources' => $sources));

        if (!count($sources)) {
            delete_option('wpsr_tiktok_connected_sources_config');
            delete_option('wpsr_tiktok_local_avatars');
            delete_option('wpsr_tiktok_revoke_platform_data');
        }

        $this->clearFeedCache($userId);

        wp_send_json_success([
            'message' => __('Successfully Disconnected!', 'custom-feed-for-tiktok'),
        ], 200);
    }

    /**
     * Clear multiple cache entries related to a user's feed and account.
     *
     * @param string|int|null $userId User ID associated with the cache.
     */
    private function clearFeedCache($userId)
    {
        if (is_null($userId)) {
            return; // avoid clearing global keys if userId is missing
        }

        $cache_names = [
            'user_account_header_' . $userId,
            'user_feed_id_' . $userId,
            'single_video_feed_id' . $userId,
        ];

        foreach ($cache_names as $cache_name) {
            $this->cacheHandler->clearCacheByName($cache_name);
        }
    }

    public function getConnectedSourceList()
    {
        $configs = get_option('wpsr_tiktok_connected_sources_config', []);
        $sourceList = Arr::get($configs, 'sources') ? $configs['sources'] : [];
        return $sourceList;
    }

    public function getTemplateMeta($settings = array(), $postId = null)
    {
        $this->postId = $postId;
        $feed_settings = Arr::get($settings, 'feed_settings', array());
        $apiSettings   = Arr::get($feed_settings, 'source_settings', array());
        $data = [];
        $settings['dynamic'] = [];
        if(!empty(Arr::get($apiSettings, 'selected_accounts'))) {
            $response = $this->apiConnection($apiSettings);
            if(isset($response['error_message']) && empty(Arr::get($response, 'items'))) {
                $settings['dynamic']['error_message'] = [
                    'error_message' => $response['error_message']
                ];
            } else {
                $data['items'] = $response['items'];
            }
        } else {
            $settings['dynamic']['error_message'] = [
                'error_message' => __('Please select an Account to get feeds.', 'custom-feed-for-tiktok')
            ];
        }

        $account = Arr::get($feed_settings, 'header_settings.account_to_show');
        $connectedSources = !empty($account) ? $this->getConnectedSourceList() : [];
        // A disconnected header account has no token to fetch with, so the header is skipped.
        if(!empty($account) && !empty($connectedSources[$account])) {
            $connectedAccount = $connectedSources[$account];
            $accessToken = $this->protector->decrypt($connectedAccount['access_token']) ?: $connectedAccount['access_token'];
            $accountDetails = $this->getAccountDetails($account, $accessToken);
            $has_account_error_code = Arr::get($connectedAccount, 'error_code');

            if(isset($accountDetails['error_message'])) {
                $settings['dynamic'] = $accountDetails;
            } else {
                $data['header'] = $accountDetails;
            }

            if($has_account_error_code && $has_account_error_code !== 'ok'){
                $errorMessage = Arr::get($connectedAccount, 'error_message');
                $userName = Arr::get($connectedAccount, 'display_name');

                if($this->hasEncryptionError($accessToken) && method_exists(Helper::class, 'getEncryptionErrorData')){
                    $encryptionError = Helper::getEncryptionErrorData();
                    $errorMessage = Arr::get($encryptionError, 'message');
                    $has_account_error_code = Arr::get($encryptionError, 'code');
                }

                if (empty($errorMessage)) {
                    // translators: %s: Account username or display name
                    $errorMessage = sprintf(__('There has been a problem with your account (%s). Please reconnect your account.', 'custom-feed-for-tiktok'), $userName);
                }

                if($has_account_error_code === 401){
                    // translators: %s: Account username or display name
                    $errorMessage = sprintf(__('There has been a problem with your account (%s). The user has not authorized application or revoked permission. Please reconnect your account.', 'custom-feed-for-tiktok'), $userName);
                }

                if($has_account_error_code === 'invalid_grant'){
                    // translators: %s: Account username or display name
                    $errorMessage =  sprintf(__('There has been a problem with your account(%s). Your access token is invalid has expired. Please reconnect your account. Otherwise, the feed will no longer work.', 'custom-feed-for-tiktok'), $userName);
                }

                $errorData = [
                    'error_message' => $errorMessage,
                    'error_code' => $has_account_error_code,
                ];
                $settings['dynamic']['error_message'] = $errorData;

                if ($has_account_error_code === 'invalid_grant' || $has_account_error_code === 401) {
                    $errorArray = [
                        'message' => $errorMessage,
                        'code' => $has_account_error_code,
                    ];
                    $errorResponse = [
                        'error' => $errorArray,
                    ];
                    if(Arr::get($errorResponse, 'error.code') && (new PlatformData('tiktok'))->isAppPermissionError($errorResponse)){
                        do_action( 'wpsocialreviews/tiktok_feed_app_permission_revoked' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                    }

//                    $userId = Arr::get($accountDetails, 'data.user.open_id', '');
//                    $accountDetails['username'] = $userId;
//                    $accountDetails['user_id'] = $userId;
//                    $this->errorManager->addError('api', $errorResponse, $accountDetails);
                }
            }
        }

        if (Arr::get($settings, 'dynamic.error_message.error_message')) {
            $filterResponse = (new FeedFilters())->filterFeedResponse($this->platform, $feed_settings, $data);

//            $filterResponse = $settings['dynamic'];
        } else {
            $filterResponse = (new FeedFilters())->filterFeedResponse($this->platform, $feed_settings, $data);
        }
        $settings['dynamic'] = array_merge($settings['dynamic'], $filterResponse);

        $global_settings = get_option('wpsr_tiktok_global_settings');
        $advanceSettings = (new GlobalSettings())->getGlobalSettings('advance_settings');

        $optimized_images = Arr::get($global_settings, 'global_settings.optimized_images', 'false');
        $has_gdpr = Arr::get($advanceSettings, 'has_gdpr', "false");
        $items = $settings['dynamic']['items'] ?? [];

        $localAvatars = [];
        foreach ($items as $index => $item) {
            $userAvatar = $item['user']['profile_image_url'] ?? null;
            $accountId = $item['user']['name'] ?? null;
            $headerMeta = 'avatars';

            $imageOptimizationHandler = new ImageOptimizationHandler($this->platform);
            if (method_exists($imageOptimizationHandler, 'maybeLocalHeader')) {
                // A failed save is downloaded again on every call, so ask once per account, not once per post.
                // Keyed by both arguments, so accounts that share a display name still each get a try.
                $avatarKey = $accountId . '|' . $userAvatar;
                if (!array_key_exists($avatarKey, $localAvatars)) {
                    $localAvatars[$avatarKey] = $imageOptimizationHandler->maybeLocalHeader($accountId, $userAvatar, $global_settings, $headerMeta);
                }
                $local_avatar = $localAvatars[$avatarKey];
                $avatar = $userAvatar;
                if ($optimized_images == "true") {
                    // As on Instagram, TikTok's avatar stands in for a missing saved copy only while GDPR is off.
                    $avatar = $local_avatar ?: ($has_gdpr === "true" ? '' : $userAvatar);
                }
                $settings['dynamic']['items'][$index]['user_avatar'] = $avatar;
            }
        }

        if($has_gdpr === "true" && $optimized_images == "false") {
            $settings['dynamic']['items'] = [];
            $settings['dynamic']['header'] = [];
            $settings['dynamic']['error_message'] = [
                'error_message' => __('TikTok feeds are not being displayed due to the "optimize images" option being disabled. If the GDPR settings are set to "Yes," it is necessary to enable the optimize images option.', 'custom-feed-for-tiktok')
            ];
        }

        if ( class_exists('\WPSocialReviews\App\Services\Onboarding\OnboardingHelper') && Arr::get($settings, 'feed_settings.created_from_onboarding')) {
            $onboardingHelper = new \WPSocialReviews\App\Services\Onboarding\OnboardingHelper();
            $onboardingHelper::applyOnboardingSettings($postId, 'tiktok', $settings);
        }

        return $settings;
    }

    public function getEditorSettings($args = [])
    {
        $postId = Arr::get($args, 'postId');
        $this->postId = $postId;
        $tiktokConfig = new TiktokConfig();
        $feed_meta       = get_post_meta($postId, '_wpsr_template_config', true);
        $feed_template_style_meta = get_post_meta($postId, '_wpsr_template_styles_config', true);
        $decodedMeta     = json_decode($feed_meta, true);
        $feed_settings   = Arr::get($decodedMeta, 'feed_settings', array());
        $feed_settings   = TiktokConfig::formatTiktokConfig($feed_settings, array());

        $settings        = $this->getTemplateMeta($feed_settings, $postId);
        $templateDetails = get_post($this->postId);

        $settings['feed_type'] = Arr::get($settings, 'feed_settings.source_settings.feed_type');
        $settings['styles_config'] = $tiktokConfig->formatStylesConfig(json_decode($feed_template_style_meta, true), $postId);

        $global_settings = get_option('wpsr_'.$this->platform.'_global_settings');
        $advanceSettings = (new GlobalSettings())->getGlobalSettings('advance_settings');

        $image_settings = [
            'optimized_images' => Arr::get($global_settings, 'global_settings.optimized_images', 'false'),
            'has_gdpr' => Arr::get($advanceSettings, 'has_gdpr', "false")
        ];

        $translations = GlobalSettings::getTranslations();
        wp_send_json_success([
            'message'          => __('Success', 'custom-feed-for-tiktok'),
            'settings'         => $settings,
            'image_settings'   => $image_settings,
            'sources'          => $this->getConnectedSourceList(),
            'template_details' => $templateDetails,
            'elements'         => $tiktokConfig->getStyleElement(),
            'default_styles'   => $tiktokConfig->formatStylesConfig([], $postId),
            'translations'     => $translations
        ], 200);
    }

    public function updateEditorSettings($settings = array(), $postId = null)
    {
        if(defined('WPSOCIALREVIEWS_PRO') && class_exists('\WPSocialReviewsPro\App\Services\TemplateCssHandler')){
            (new \WPSocialReviewsPro\App\Services\TemplateCssHandler())->saveCss($settings, $postId);
        }

        // Remove template from onboarding sessions since it's now been edited
        if ( class_exists('\WPSocialReviews\App\Services\Onboarding\OnboardingHelper') && Arr::get($settings, 'feed_settings.created_from_onboarding')) {
            $onboardingHelper = new \WPSocialReviews\App\Services\Onboarding\OnboardingHelper();
            $onboardingHelper::removeFromOnboardingSessions($postId);
        }

        // unset them for wpsr_template_config meta
        $unsetKeys = ['dynamic', 'feed_type', 'styles_config', 'styles', 'responsive_styles'];
        foreach ($unsetKeys as $key){
            if(Arr::get($settings, $key, false)){
                unset($settings[$key]);
            }
        }

        $encodedMeta = json_encode($settings, JSON_UNESCAPED_UNICODE);
        update_post_meta($postId, '_wpsr_template_config', wp_slash($encodedMeta));

        $this->cacheHandler->clearPageCaches($this->platform);
        wp_send_json_success([
            'message' => __('Template Saved Successfully!!', 'custom-feed-for-tiktok'),
        ], 200);
    }

    public function editEditorSettings($settings = array(), $postId = null)
    {
        $this->postId = $postId;
        $styles_config = Arr::get($settings, 'styles_config');

        $format_feed_settings = TiktokConfig::formatTiktokConfig($settings['feed_settings'], array());
        $settings             = $this->getTemplateMeta($format_feed_settings, $postId);
        $settings['feed_type'] = Arr::get($settings, 'feed_settings.source_settings.feed_type');

        $settings['styles_config'] = $styles_config;

        $global_settings = get_option('wpsr_'.$this->platform.'_global_settings');
        $advanceSettings = (new GlobalSettings())->getGlobalSettings('advance_settings');

        $image_settings = [
            'optimized_images' => Arr::get($global_settings, 'global_settings.optimized_images', 'false'),
            'has_gdpr' => Arr::get($advanceSettings, 'has_gdpr', "false")
        ];
        $settings['image_settings'] = $image_settings;

        wp_send_json_success([
            'settings' => $settings,
        ]);
    }

    public function apiConnection($apiSettings)
    {
        return $this->getMultipleFeeds($apiSettings);
    }

    public function getMultipleFeeds($apiSettings)
    {
        $ids = Arr::get($apiSettings, 'selected_accounts');
        $connectedAccounts = $this->getConnectedSourceList();
        $multiple_feeds = [];
        $cacheData = [];
        $multipleAccountsConnected = count($ids) > 1;
        foreach ($ids as $id) {
            if (isset($connectedAccounts[$id])) {
                $accountInfo = $connectedAccounts[$id];
                $feedCacheName = 'user_feed_id_' . $id;
                $feed = $this->getAccountFeed($accountInfo, $apiSettings);
                if(isset($feed['error'])) {
                    $cacheData = $this->cacheHandler->getFeedCache($feedCacheName);
                    $error_message = $feed['error']['error_message'];
                    continue;
                }
                if(!empty($feed['videos'])) {
                    $multiple_feeds[] = $feed['videos'];
                }
            }
            else{
                // translators: %s: Account ID linked to the configuration
                $base_error_message = __('The account ID (%s) linked to your configuration has been deleted. To continue displaying your feed from this account, please reauthorize and reconnect it in the configuration settings. Then, go to the template editor, navigate to Source → Select Account, and choose the account again.', 'custom-feed-for-tiktok');
                if ($multipleAccountsConnected) {
                    $error_message = __('There are multiple accounts being used on this template. ', 'custom-feed-for-tiktok') . sprintf($base_error_message, $id);
                } else {
                    $error_message = sprintf($base_error_message, $id);
                }
            }
        }
        $tiktok_feeds = [];
        foreach ($multiple_feeds as $index => $feeds) {
            if(!empty($feeds) && is_array($feeds)) {
                $tiktok_feeds = array_merge($tiktok_feeds, $feeds);
            }
        }
        if(!empty($cacheData)){
            $tiktok_feeds = array_merge($tiktok_feeds, $cacheData);
        }

        return [
            'items' => $tiktok_feeds,
            'error_message' => $error_message ?? ''
        ];
    }

    public function getAccountId($connectedSources, $accountId)
    {
        foreach ($connectedSources as $source){
            $source_account_id = Arr::get($source, 'open_id');
            if($accountId === $source_account_id){
                $account_id = Arr::get($source, 'open_id');
                return $account_id;
            }
        }
    }

    /**
     * The tier ceiling applies after tiktok_feeds_limit, so the filter can lower a feed but not
     * lift it past the tier. Pro's ceiling is itself filterable; a feed is cached as one blob.
     */
    public function resolveFeedLimit($feedCount)
    {
        $limit = absint(apply_filters('custom_feed_for_tiktok/tiktok_feeds_limit', absint($feedCount)));
        $max   = defined('WPSOCIALREVIEWS_PRO')
            ? absint(apply_filters('custom_feed_for_tiktok/tiktok_feeds_max_limit', 200))
            : 10;

        return max(1, min($limit, max(1, $max)));
    }

    public function getAccountFeed($account, $apiSettings, $cache = false)
    {
        $accessToken = $this->protector->decrypt($account['access_token']) ?: $account['access_token'];
        $accountId = Arr::get($account, 'open_id');
        $feedType       = Arr::get($apiSettings, 'feed_type', 'user_feed');

        $totalFeed      = $this->resolveFeedLimit(Arr::get($apiSettings, 'feed_count'));

        if($totalFeed >= 20){
            $perPage = 20;
        } else {
            $perPage = $totalFeed;
        }

        $pages = (int)($totalFeed / $perPage);
        if(($totalFeed % $perPage) > 0){
            $pages++;
        }
        // Subtract 1 because the first page is fetched before the pagination loop
        $remainingPages = max(0, $pages - 1);


        $accountCacheName = '';
        if ($feedType === 'user_feed') {
            $accountCacheName  = $feedType.'_id_'.$accountId.'_num_'.$totalFeed;
        } else if ($feedType === 'single_video_feed') {
            $apiSpecificVideos = Arr::get($apiSettings, 'single_video_feed_ids', '');
            $video_ids = array_map('trim', explode(',', $apiSpecificVideos));
            $accountCacheName = 'single_video_feed_id_' . $accountId .'_template_'.$this->postId. '_num_' . count($video_ids);
        }

        $feeds = [];
        if(!$cache && $accountCacheName) {
            $feeds = $this->cacheHandler->getFeedCache($accountCacheName);
        }
        $fetchUrl = '';

        if(!$feeds) {
            $request_data = '';
            $fields = '';

            $body_args = [];

            if($feedType === 'user_feed') {
                $fields = 'video/list/?fields=id,title,video_description,duration,cover_image_url,embed_link,create_time,share_url';
                $fields = apply_filters('custom_feed_for_tiktok/tiktok_video_api_details', $fields);
                $fetchUrl = $this->remoteFetchUrl . $fields ;
                $body_args = [
                    'max_count' => $perPage
                ];
            } elseif ($feedType === 'single_video_feed') {
                $fields = apply_filters('custom_feed_for_tiktok/tiktok_specific_video_api_details', '');
                $fetchUrl = $this->remoteFetchUrl . $fields;

                $video_ids = apply_filters('custom_feed_for_tiktok/tiktok_specific_video_ids', $apiSettings);
                if (empty($video_ids)) {
                    return [
                        'error_message' => __('Please enter at least one video id', 'custom-feed-for-tiktok')
                    ];
                }

                $body_args = [
                    "filters" => [
                        "video_ids" => $video_ids
                    ],
                ];
            }

            // Only after the cache read: a render that has a cached feed must not wait on a refresh.
            $accessToken = $this->maybeRefreshToken([
                'access_token' => $accessToken,
                'open_id' => $accountId
            ]);

            if (false === $accessToken) {
                $pendingError = [
                    'error_message' => __('The TikTok access token is being renewed. Reload the page in a moment.', 'custom-feed-for-tiktok'),
                    'error_code'    => 'token_refresh_pending',
                ];
                return ['error' => $pendingError];
            }

            $account_data = $this->makeRequest($fetchUrl, $accessToken, $body_args);

            do_action( 'wpsocialreviews/tiktok_feed_api_connect_response', $account_data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

            if(is_wp_error($account_data)) {
                $errorMessage = ['error_message' => $account_data->get_error_message()];
                return $errorMessage;
            }

            if(Arr::get($account_data, 'response.code') !== 200) {
                $errorMessage = $this->getErrorMessage($account_data);
                $pages_response_data = json_decode(wp_remote_retrieve_body($account_data), true);
                $errorCode = Arr::get($account_data, 'response.code');
                $pages_response_data['error']['code'] = $errorCode;

                if(Arr::get($pages_response_data, 'error.code') && (new PlatformData('tiktok'))->isAppPermissionError($pages_response_data)){
                    do_action( 'wpsocialreviews/tiktok_feed_app_permission_revoked' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                }

                $data = [
                    'error_message'  => $errorMessage,
                    'error_code'     => $errorCode,
                ];

                return ['error' => $data];
            }

            if (Arr::get($account_data, 'response.code') === 200) {

                $account_feeds = json_decode(wp_remote_retrieve_body($account_data), true);
                
                if (isset($account_feeds['data']) && !empty($account_feeds['data'])) {
                    $this->feedData = $account_feeds['data']['videos'];

                    if (isset($account_feeds['data']['has_more']) && !empty($account_feeds['data']['has_more']) && isset($account_feeds['data']['cursor']) && ($account_feeds['data']['cursor']) !== 0) {
                        $x = 0;
                        while ($x < $remainingPages) {
                            $cursorIs = $account_feeds['data']['cursor'];
                            $fetchUrl = $this->remoteFetchUrl . $fields;
                            $body_args = [
                                'max_count' => 20,
                                'cursor' => $cursorIs,
                            ];
                            $account_data = $this->makeRequest($fetchUrl, $accessToken, $body_args);

                            $account_feeds = json_decode(wp_remote_retrieve_body($account_data), true);
                            $new_data = $account_feeds['data']['videos'];
                            $this->feedData = array_merge($this->feedData, $new_data);
                            $x++;

                            if (isset($account_feeds['data']['has_more']) && $account_feeds['data']['has_more'] === false) {
                                break;
                            }
                        }
                    }

                    $this->feedData = array_slice($this->feedData, 0, $totalFeed);

                    $account_feeds['data']['videos'] = $this->feedData;

                    if (!empty($account_feeds['data']['videos'])) {
                        // Every video has the same author, so look the header up once, not once per video.
                        $accountDetails = $this->getAccountDetails($accountId, $accessToken);
                        foreach ($account_feeds['data']['videos'] as &$feed) {
                            $feed['from']['avatar_url'] = Arr::get($accountDetails, 'data.user.avatar_url', '');
                            $feed['from']['display_name'] = Arr::get($accountDetails, 'data.user.display_name', '');
                            $feed['from']['profile_url'] = Arr::get($accountDetails, 'data.user.profile_deep_link', '');
                            $feed['from']['id'] = Arr::get($accountDetails, 'data.user.open_id', '');
                        }
                    }

                    $dataFormatted = $this->formatData($account_feeds['data']);
                    $account_feeds['data'] = $dataFormatted;
                    $this->cacheHandler->createCache($accountCacheName, $dataFormatted);
                    $this->storedNewData = true;

                    $connectedSources = $this->getConnectedSourceList();
                    $errorMessage = Arr::get($connectedSources, $accountId.'.error_message', '');

                    if(!empty($errorMessage)){
                        $this->updateConnectedSourcesStatus($this->getFreshConnectedSourceList(), $accountId);
                    }
                }
                $feeds = Arr::get($account_feeds, 'data', []);
            }
        }

        if(!$feeds || empty($feeds)) {
            return [];
        }

        return $feeds;
    }

    public function updateConnectedSourcesStatus($connectedSources, $id)
    {
        if(is_array($connectedSources) && !empty($connectedSources[$id])){
            $connectedSources[$id]['error_message'] = '';
            $connectedSources[$id]['error_code'] = null;
            $connectedSources[$id]['status'] = '';
            $connectedSources[$id]['has_critical_error'] = false;
            $connectedSources[$id]['has_app_permission_error'] = false;
            $connectedSources[$id]['encryption_error'] = false;
            update_option('wpsr_tiktok_connected_sources_config', array('sources' => $connectedSources));

            // Also clear from error manager
            $accountArgs = [
                'user_id' => $id,
                'username' => $id,
            ];
            $this->errorManager->removeErrors('connection', $accountArgs);
        }
    }

    public function makeRequest($url, $accessToken, $bodyArgs)
    {
        $args = [
            'headers' => [
                'Authorization' => "Bearer " . $accessToken,
                'Content-Type' => 'application/json',
            ],
            'timeout' => 60,
        ];

        if ($bodyArgs) {
            $args['body'] = json_encode($bodyArgs);
        }

        return wp_remote_post($url, $args);
    }

    public function getFormattedUser($user)
    {
        $curUser = [];
        $curUser["name"] = Arr::get($user, 'display_name', '');
		$curUser["profile_image_url"] = Arr::get($user, 'avatar_url', '');
        $curUser["profile_url"] = Arr::get($user, 'profile_url', '');
        $curUser["id"] = Arr::get($user, 'open_id', '');
        return $curUser;
    }

    public function getFormattedStatistics($video)
    {
        $curStatistics = [];
        $curStatistics['like_count'] = Arr::get($video, 'like_count', 0);
        $curStatistics['view_count'] = Arr::get($video, 'view_count', 0);
        $curStatistics['comment_count'] = Arr::get($video, 'comment_count', 0);
        $curStatistics['share_count'] = Arr::get($video, 'share_count', 0);

        return $curStatistics;
    }

    public function getFormattedMedia($video)
    {
        $curMedia = [];
        $curMedia['url'] = Arr::get($video, 'embed_link', '');
        $curMedia['preview_image_url'] = Arr::get($video, 'cover_image_url', '');
        $curMedia['duration'] = Arr::get($video, 'duration', 0);

        return $curMedia;
    }

    /**
     * The post's link on tiktok.com, as the API sends it, or '' when it is missing or not an https tiktok.com link.
     *
     * @param string $url share_url from the video list or video query.
     * @return string
     */
    public static function formatShareUrl($url)
    {
        if (!is_string($url) || $url === '') {
            return '';
        }

        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($scheme !== 'https' || ($host !== 'tiktok.com' && substr($host, -11) !== '.tiktok.com')) {
            return '';
        }

        return esc_url_raw($url, ['https']);
    }

//    public function getAppCredentials()
//    {
//        $settings = get_option('wpsr_' . $this->platform . '_global_settings');
//        $enableApp = Arr::get($settings, 'app_settings.enable_app', 'false');
//        $client_id = Arr::get($settings, 'app_settings.client_id', '');
//        $client_secret = Arr::get($settings, 'app_settings.client_secret', '');
//        $redirect_uri = Arr::get($settings, 'app_settings.redirect_uri', '');
//
//        return [
//            'enable_app' => $enableApp,
//            'client_id' => $this->protector->maybe_decrypt($client_id),
//            'client_secret' => $client_secret,
//            'redirect_uri' => $redirect_uri,
//        ];
//    }

    public function formatData($data = [])
    {
        $allData = $data;
        $videos = Arr::get($data, 'videos', []);

        $formattedVideos = [];
        foreach ($videos as $index => $video) {
            $title = Arr::get($video, 'title', '');
            $video_description = Arr::get($video, 'video_description', '');
            if(method_exists(Helper::class, 'sanitizeForStorage')){
                $title = Helper::sanitizeForStorage($title);
                $video_description = Helper::sanitizeForStorage($video_description);
            }
            $user = Arr::get($video, 'from', []);
            $formattedUser = $this->getFormattedUser($user);
            $formattedVideos[$index]['id'] = Arr::get($video, 'id', '');
            $formattedVideos[$index]['user'] = $formattedUser;
            $formattedVideos[$index]['share_url'] = static::formatShareUrl(Arr::get($video, 'share_url', ''));

            $formattedStatistics = $this->getFormattedStatistics($video);
            $formattedVideos[$index]['statistics'] = $formattedStatistics;

            $formattedMedia = $this->getFormattedMedia($video);
            $formattedVideos[$index]['media'] = $formattedMedia;

            $formattedVideos[$index]['created_at'] = Arr::get($video, 'create_time', '');
            $formattedVideos[$index]['title'] = $title;
            $formattedVideos[$index]['text'] = $video_description;
        }

        $allData['videos'] = $formattedVideos;

        return $allData;
    }

    public function getAccountDetails($account, $accessToken)
    {
        $connectedAccounts = $this->getConnectedSourceList();
        $accountDetails = [];
        if (isset($connectedAccounts[$account])) {
            $accountInfo = $connectedAccounts[$account];
            $accountDetails  = $this->getHeaderDetails($accountInfo, false, $accessToken);
        }
        return $accountDetails;
    }

    public function getHeaderDetails($account, $cacheFetch = false, $accessToken = '')
    {
        $accountId = Arr::get($account, 'open_id');
        $accountCacheName = 'user_account_header_'.$accountId;

        $accountData = [];
        if(!$cacheFetch) {
            $accountData = $this->cacheHandler->getFeedCache($accountCacheName);
        }

        if(empty($accountData) || $cacheFetch) {
            // A cached feed skips its own refresh, so the caller's token can be expired here.
            $accessToken = $this->maybeRefreshToken([
                'access_token' => $accessToken ? $accessToken : $account['access_token'],
                'open_id'      => $accountId,
            ]);

            if (false === $accessToken) {
                return [];
            }

            $fetchUrl = $this->remoteFetchUrl . 'user/info/?fields=open_id,union_id,avatar_url,profile_deep_link,display_name,bio_description,is_verified,follower_count,following_count,likes_count,video_count';
            $args = array(
                'headers' => [
                    'Authorization' => "Bearer ". $accessToken,
                    'Content-Type' => 'application/json'
                ],
            );
            $accountData = wp_remote_get($fetchUrl , $args);

            do_action( 'wpsocialreviews/tiktok_feed_api_connect_response', $accountData); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

            if(is_wp_error($accountData)) {
                $errors = [
                    'error_message' => $accountData->get_error_message()
                ];
                return ['error' => $errors];
            }

            if(Arr::get($accountData, 'error.code') && (new PlatformData('tiktok'))->isAppPermissionError($accountData)){
                do_action( 'wpsocialreviews/tiktok_feed_app_permission_revoked' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            }

            if(Arr::get($accountData, 'response.code') !== 200) {
                $errorCode = Arr::get($accountData, 'response.code');
                $errorMessage = $this->getErrorMessage($accountData);
                $accountData = json_decode(wp_remote_retrieve_body($accountData), true);
                $accountData['error']['code'] = $errorCode;
                $accountData['error']['error_message'] = $errorMessage;
            }

            if(Arr::get($accountData, 'response.code') === 200) {
                $header = json_decode(wp_remote_retrieve_body($accountData), true);
                // A 200 without a profile, such as a proxy's HTML page, must not replace the stored header.
                if (!is_array($header) || empty(Arr::get($header, 'data.user'))) {
                    return ['error' => [
                        'code'    => 200,
                        'message' => __('TikTok sent an unreadable reply for this account\'s profile. The next update will try again.', 'custom-feed-for-tiktok'),
                    ]];
                }

                $accountData = $header;
                $this->updateConnectedSourcesStatus($this->getFreshConnectedSourceList(), $accountId);
                $this->cacheHandler->createCache($accountCacheName, $accountData);
                $this->storedNewData = true;
            }
        }

        return $accountData;
    }

    public function getErrorMessage($response = [])
    {
        $userProfileErrors = json_decode(wp_remote_retrieve_body($response), true);

        $message = Arr::get($response, 'response.message');
        if (Arr::get($userProfileErrors, 'error')) {
            if(Arr::get($userProfileErrors, 'error.message')) {
                $error = Arr::get($userProfileErrors, 'error.message');
            }else {
                $error = Arr::get( $userProfileErrors, 'error.error_user_msg', '' );
            }
        } else if (Arr::get($response, 'response.error')) {
            $error = Arr::get($response, 'response.error.message');
        } else if ($message) {
            $error = $message;
        } else {
            $error = __('Something went wrong', 'custom-feed-for-tiktok');
        }
        return $error;
    }

    public function setGlobalSettings()
    {
        $option_name    = 'wpsr_' . $this->platform . '_global_settings';
        $existsSettings = get_option($option_name);
        if (!$existsSettings) {
            $args = array(
                'global_settings' => array(
                    'expiration'       => 60*60*6,
                    'caching_type'     => 'background',
                    'optimized_images' => 'true'
                )
            );
            update_option($option_name, $args);
        }
    }

    public function updateCachedFeeds($caches)
    {
        $this->storedNewData = false;
        $headerResponses = [];
        foreach ($caches as $index => $cache) {
            $optionName = $cache['option_name'];
            $feed_type = '';
            $sourceId = '';
            $specificVideos = [];
            $total = 0;

            // Extract feed type and source ID
            if (strpos($optionName, 'user_feed_id_') !== false) {
                $feed_type = 'user_feed';
                $accountIdStart = strpos($optionName, 'user_feed_id_') + strlen('user_feed_id_');
                if (strpos($optionName, '_num_') !== false) {
                    $numPosition = strpos($optionName, '_num_');
                    $sourceId = substr($optionName, $accountIdStart, $numPosition - $accountIdStart);
                    $total = substr($optionName, $numPosition + strlen('_num_'));
                }
            } elseif (strpos($optionName, 'single_video_feed_id_') !== false) {
                $feed_type = 'single_video_feed';
                $accountIdStart = strpos($optionName, 'single_video_feed_id_') + strlen('single_video_feed_id_');

                if (strpos($optionName, '_template_') !== false) {
                    $numPosition = strpos($optionName, '_num_');
                    $templatePosition = strpos($optionName, '_template_');

                    $sourceId = substr($optionName, $accountIdStart, $templatePosition - $accountIdStart);
                    $total = substr($optionName, $numPosition + strlen('_num_'));
                }

                // get post ID from the option name
                $postIdPosition = strpos($optionName, '_template_');
                if ($postIdPosition !== false) {
                    $templatePos = strpos($optionName, '_template_') + strlen('_template_');
                    $numPos = strpos($optionName, '_num_');
                    $postId = substr($optionName, $templatePos, $numPos - $templatePos);
                    $this->postId = $postId; // Set post ID for later use
                } else {
                    $this->postId = null;
                }

                $videos = Arr::get($cache, 'option_value.videos', []);
                
                foreach ($videos as $key => $value) {
                    $specificVideos[] = Arr::get($value, 'id', '');
                }
                $specificVideos = implode(',', $specificVideos);

            } elseif (strpos($optionName, 'user_account_header_') !== false) {
                $feed_type = 'header';
                $sourceId = substr($optionName, strlen('user_account_header_'));
            }

            $apiSettings = [];

            if ($feed_type === 'user_feed') {
                $apiSettings = [
                    'feed_type' => $feed_type,
                    'feed_count' => $total
                ];
            } elseif ($feed_type === 'single_video_feed') {
                $apiSettings = [
                    'feed_type' => $feed_type,
                    'feed_count' => $total,
                    'single_video_feed_ids' => $specificVideos
                ];
            }

            $connectedSources = $this->getConnectedSourceList();
            if (!empty($sourceId) && isset($connectedSources[$sourceId])) {
                // One header request per account, before its feeds: they copy the stored header into every video.
                if (!array_key_exists($sourceId, $headerResponses)) {
                    $headerResponses[$sourceId] = $this->getHeaderDetails($connectedSources[$sourceId], true);
                    // The header request may have refreshed and rotated the tokens: read the account again.
                    $connectedSources = $this->getConnectedSourceList();
                }

                if ($feed_type !== 'header' && isset($connectedSources[$sourceId])) {
                    $accountFeed = $this->getAccountFeed($connectedSources[$sourceId], $apiSettings, true);
                    $this->handleApiError($accountFeed, $sourceId);
                }
            }
        }

        // Header errors go last: a successful feed clears the account's errors, so one recorded earlier would be lost.
        foreach ($headerResponses as $sourceId => $headerResponse) {
            $this->handleApiError($headerResponse, $sourceId);
        }

        // After the new data is stored, or a page cached in between keeps the old feed.
        if ($this->storedNewData) {
            $this->cacheHandler->clearPageCaches($this->platform);
        }
    }

    private function handleApiError($response, $sourceId)
    {
        $hasApiError = Arr::get($response, 'error.message', '');
        if (!$hasApiError) {
            return;
        }

        // Read the sources now, never an earlier copy: that copy can hold tokens a refresh already replaced.
        $connectedSources = $this->getFreshConnectedSourceList();
        if (empty($sourceId) || !isset($connectedSources[$sourceId])) {
            return;
        }

        $account = $connectedSources[$sourceId];
        $account['username'] = Arr::get($response, 'data.user.display_name', '');
        $connectedSources = $this->addPlatformApiErrors($response, $connectedSources, $account);
        update_option('wpsr_tiktok_connected_sources_config', array('sources' => $connectedSources));
    }

    public function clearCache()
    {
        $this->cacheHandler->clearPageCaches($this->platform);
        $this->cacheHandler->clearCache();
        wp_send_json_success([
            'message' => __('Cache cleared successfully!', 'custom-feed-for-tiktok'),
        ], 200);
    }

    private function hasEncryptionError($accessToken)
    {
        if($accessToken){
            return strpos($accessToken, 'act') === false && !$this->protector->decrypt($accessToken);
        }
        return false;
    }

    public function addPlatformApiErrors($response, $connectedAccounts, $accountDetails)
    {
        $critical_codes = array(
            401, // app permissions or scopes
        );

        $responseErrorCode = Arr::get($response, 'error.code', '');
        $userId   =  Arr::get($accountDetails, 'open_id', '');
        $userName   =  Arr::get($accountDetails, 'display_name', '');
        $accessToken   =  Arr::get($accountDetails, 'access_token', '');

        if(!empty($responseErrorCode) && !$this->hasEncryptionError($accessToken)){
            if($responseErrorCode === 401){
                // translators: %s: Account username or display name
                $response['error']['message'] = sprintf(__('There has been a problem with your account (%s). The user has not authorized application or revoked permission. Please reconnect your account.', 'custom-feed-for-tiktok'), $userName);
            }

            $connectedAccounts[$userId]['error_message'] = Arr::get($response, 'error.message', '');
            $connectedAccounts[$userId]['error_code'] = $responseErrorCode;
            $connectedAccounts[$userId]['has_critical_error'] = in_array( $responseErrorCode, $critical_codes, true );
            $connectedAccounts[$userId]['has_app_permission_error'] = $this->platfromData->isAppPermissionError($response);
        }
        $connectedAccounts[$userId]['status'] = 'error';

        $accountDetails['user_id'] = $userId;
        $accountDetails['username'] = $userId;

        if($this->hasEncryptionError($accessToken)){
            $connectedAccounts[$userId]['encryption_error'] = true;
            $connectedAccounts[$userId]['error_code'] = 999;
            if(method_exists(Helper::class, 'getEncryptionErrorData')){
                $encryptionError = Helper::getEncryptionErrorData();
                $response['error']['message'] = Arr::get($encryptionError, 'message');
                $response['error']['code'] =  Arr::get($encryptionError, 'code');
            }
        }

        $this->errorManager->addError('api', $response, $accountDetails);
        return $connectedAccounts;
    }

    public function maybeSendFeedIssueEmail()
    {
        if( !$this->errorManager->hasCriticalError($this->platform) ){
            return;
        }
        $this->platfromData->sendScheduleEmailReport();
    }

    private function shouldRefreshToken($account, $refreshAhead = self::TOKEN_REFRESH_BUFFER)
    {
        $expirationTime = (int) Arr::get($account, 'expiration_time', 0);

        return ($expirationTime - $refreshAhead) < time();
    }
}
