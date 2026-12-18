# Workflow: TikTok API & OAuth

Read this when working on TikTok API integration — OAuth flow, token management, endpoint calls, field selectors, rate limits, and error handling.

## Key Files

| File | Purpose |
|------|---------|
| `app/Services/Platforms/Feeds/Tiktok/TiktokFeed.php` | All API logic — OAuth, token refresh, video fetch, user info |
| `app/Services/Platforms/Feeds/Tiktok/Helper.php` | Static helpers: `getConnectedSourceList()`, credential lookup |
| `app/Hooks/Handlers/PlatformHandler.php` | Registers credential hooks with core plugin |

## TikTok Open API v2 Endpoints

| Endpoint | Method | Purpose |
|----------|--------|---------|
| `https://open.tiktokapis.com/v2/oauth/token/` | POST | Legacy auth-code exchange only (refresh goes through the bridge) |
| `https://open.tiktokapis.com/v2/user/info/` | GET | Fetch account info (name, avatar, stats) |
| `https://open.tiktokapis.com/v2/video/list/` | POST | Fetch paginated user video feed |

All requests use `Authorization: Bearer {access_token}` header. Base URL stored in `TiktokFeed::$remoteFetchUrl`.

## OAuth Architecture — wpsn-auth Bridge

The plugin holds **no TikTok client secret**. Both connecting an account and refreshing its token go through WP Social Ninja's auth bridge, reached via core's `WPSocialReviews\App\Services\Platforms\RemoteAuth` (requires core >= `CUSTOM_FEED_FOR_TIKTOK_MIN_WPSR_VERSION`).

```
Admin clicks "Connect TikTok Account"  (core admin UI)
  │
  ▼
wpsn-auth bridge runs the TikTok OAuth flow (holds client_key + client_secret)
  │
  ▼
Back on WordPress: core BaseFeed::consumeAuth → RemoteAuth::consumeAuth
  │   (decrypts/claims the token from the bridge)
  ▼
TiktokFeed::persistAuthResult($result)
  ├─ Rejects a result for another platform
  └─ persistTokenConfig($token)
       ├─ GET user/info/ with the new access_token
       └─ Stores the account in wpsr_tiktok_connected_sources_config
```

`persistTokenConfig()` is shared with the legacy access-code path (`handleCredential()` → `saveVerificationConfigs()` → `getAccessToken()`). That legacy path still posts `client_key`/`client_secret` from class properties that are now empty strings, so it can't exchange a code anymore. **Do not put a secret back into the plugin or into a WordPress option**; new auth work goes through `RemoteAuth`.

## Token Storage

Credentials stored in `wpsr_tiktok_connected_sources_config` option:

```php
[
    'sources' => [
        'open_id_abc123' => [
            'display_name'             => 'TikTok Username',
            'avatar_url'               => 'https://p16-sign.tiktokcdn.com/...',
            'profile_url'              => 'https://www.tiktok.com/@username',
            'open_id'                  => 'open_id_abc123',
            'access_token'             => 'ENCRYPTED_via_DataProtector',  // encrypted
            'refresh_token'            => 'PLAINTEXT_TOKEN',               // NOT encrypted — known issue
            'expiration_time'          => 1735689600,   // Unix timestamp
            'refresh_expires_in'       => 31536000,     // seconds (1 year for refresh token)
            'error_message'            => '',
            'error_code'               => null,
            'has_app_permission_error' => false,
            'has_critical_error'       => false,
            'encryption_error'         => false,
        ],
    ],
]
```

**Reading credentials:**
```php
// Always decrypt access_token before API use
$allSources = get_option('wpsr_tiktok_connected_sources_config', []);
$account = $allSources['sources'][$openId] ?? [];
$accessToken = DataProtector::decrypt($account['access_token']);
```

**Writing credentials:** Always use `DataProtector::encrypt()` for `access_token`, and read the list again just before the save (see "Saving the account list" below):
```php
$sources = $this->getFreshConnectedSourceList();
$sources[$openId]['access_token'] = $this->protector->encrypt($newToken);
update_option('wpsr_tiktok_connected_sources_config', ['sources' => $sources]);
```

**Known issue — refresh_token unencrypted:** `refresh_token` is stored plaintext. The fix is to wrap it with `DataProtector::encrypt()` on save and `DataProtector::decrypt()` on read. Until fixed, never log or expose `refresh_token` values.

## Token Lifecycle

```
OAuth callback received → access_token (expires in ~24h) + refresh_token (expires in ~1 year)
  │
  ▼
TiktokFeed::persistTokenConfig()
  ├─ Stores encrypted access_token
  ├─ Stores expiration_time = time() + expires_in
  └─ Stores refresh_expires_in

Hourly cron (wpsr_tiktok_feed_update) → TiktokFeed::doCronEvent()
  ├─ refreshTokensDueSoon(): maybeRefreshToken($account, TOKEN_REFRESH_AHEAD) for every account (2 h window)
  └─ parent::doCronEvent(): refetch the expired caches (updateCachedFeeds)

A TikTok API call → TiktokFeed::maybeRefreshToken($account, $refreshAhead = TOKEN_REFRESH_BUFFER)   (5 min)
  ├─ The stored token wins over the caller's copy (it may predate a refresh)
  ├─ Not due → return the current decrypted access_token. Not due means: no refresh_token,
  │   or a failed refresh less than TOKEN_REFRESH_BACKOFF (15 min) ago, or expiry further than $refreshAhead.
  │   The back-off applies only while the token still works. An expired token is due again in the next request,
  │   but one TiktokFeed object tries a failed refresh only once per account ($failedRefreshes).
  ├─ Lock held by another request (option row wpsr_tiktok_token_refresh_lock_{md5(open_id)}) → current token,
  │   or FALSE when that token has expired (the caller must not call TikTok then)
  ├─ Under the lock: read the source again past the option cache; if another request refreshed, use its token
  ├─ refreshAccessToken($refreshToken, $openId)
  │   ├─ RemoteAuth::refreshAuth('tiktok', 'feed', $refreshToken)   // bridge does the grant
  │   ├─ WP_Error → store error_message/error_code on the source, only when the token has expired
  │   ├─ Success → encrypted access_token, ROTATED refresh_token (TikTok issues a new one
  │   │            each refresh; always persist it), expiration_time = bridge created_at + expires_in,
  │   │            token_refresh_failed_at = 0
  │   └─ Returns the new plain access_token string
  ├─ Failure → store token_refresh_failed_at = time() and return the current token
  └─ Returns a STRING (FALSE only in the expired + lock-held case above), and releases the lock
```

**Saving the account list:** every save writes the whole `wpsr_tiktok_connected_sources_config` option. Read the list with `getFreshConnectedSourceList()` just before the save. An older copy puts back a refresh token that TikTok has already replaced, and the owner must reconnect. The result of a refresh goes through `updateRefreshedSource()`, which writes nothing when the account was reconnected or disconnected during the bridge call.

**Render path:** `getAccountFeed()` and `getHeaderDetails()` each read their own cache first and call `maybeRefreshToken()` only on a cache miss. Each one needs its own call: a cached feed skips the refresh, and the header can still be missing. A render with a cached feed and a cached header never calls the bridge, at any token age. Do not move a token call above a cache read.

**Refresh token expiry:** Refresh tokens last ~1 year. When a refresh fails (e.g. the refresh token expired), `refreshAccessToken()` stores the bridge's `error_message`/`error_code` on the source once the access token has expired, and `maybeRefreshToken()` falls back to the current token; the account must be reconnected manually.

## API Call Pattern

Modeled on `TiktokFeed::getAccountFeed()`. There is no `getAccountById()`: read the account from the connected sources option.

```php
// Step 1: Get the account and a usable access token
$sources = Arr::get(get_option('wpsr_tiktok_connected_sources_config', []), 'sources', []);
$account = Arr::get($sources, $openId, []);

// Read the cache first. Call maybeRefreshToken() only when you must call TikTok.
// It takes ['access_token' => …, 'open_id' => …] and returns the plain (decrypted) access token STRING.
// It returns FALSE when the token has expired and another request is renewing it. Then do not call
// TikTok: its 401 for an expired token reads as a revoked app and emails the owner about data deletion.
$accessToken = $this->maybeRefreshToken([
    'access_token' => Arr::get($account, 'access_token'),   // encrypted or plain; both are handled
    'open_id'      => $openId,
]);

if (false === $accessToken) {
    return ['error' => ['error_message' => __('…', 'custom-feed-for-tiktok'), 'error_code' => 'token_refresh_pending']];
}

// Step 2: Make the request (makeRequest() adds the Bearer header and JSON-encodes the body)
$fetchUrl = $this->remoteFetchUrl . 'video/list/?fields=id,title,video_description,duration,cover_image_url,embed_link,create_time';
$response = $this->makeRequest($fetchUrl, $accessToken, ['max_count' => $perPage]);

do_action('wpsocialreviews/tiktok_feed_api_connect_response', $response);

// Step 3: Network failure
if (is_wp_error($response)) {
    return ['error_message' => $response->get_error_message()];
}

// Step 4: TikTok error (non-200 HTTP status)
if (Arr::get($response, 'response.code') !== 200) {
    $errorCode = Arr::get($response, 'response.code');
    $body = json_decode(wp_remote_retrieve_body($response), true);
    $body['error']['code'] = $errorCode;

    if ((new PlatformData('tiktok'))->isAppPermissionError($body)) {
        do_action('wpsocialreviews/tiktok_feed_app_permission_revoked');
    }

    return ['error' => [
        'error_message' => $this->getErrorMessage($response),
        'error_code'    => $errorCode,
    ]];
}

// Step 5: Success
$data = json_decode(wp_remote_retrieve_body($response), true);
$videos = Arr::get($data, 'data.videos', []);
// Paginate with data.cursor while data.has_more is true.
```

Account-level errors are written to the source by `addPlatformApiErrors($response, $connectedAccounts, $accountDetails)` (sets `error_message`, `error_code`, `has_critical_error` for 401, `has_app_permission_error`).

## TikTok Error Response Format

TikTok uses a non-standard error format (different from typical HTTP status codes):

```json
{
    "error": {
        "code": "access_token_invalid",
        "message": "The access token is invalid.",
        "log_id": "...",
        "error_user_msg": "User-facing error message"
    },
    "data": {}
}
```

`TiktokFeed::getErrorMessage($response)` extracts the message in priority order:
1. `$response['error']['error_user_msg']` — user-facing message from TikTok
2. `$response['error']['message']` — technical message
3. `$response['message']` — top-level fallback
4. Generic "Unknown error" string

**Common TikTok error codes:**

| Code | Meaning | Action |
|------|---------|--------|
| `ok` | Success (not an error) | Continue |
| `access_token_invalid` | Token expired or revoked | Set `has_critical_error`, trigger reconnect |
| `spam_risk_too_many_requests` | Rate limited | Backoff, save rate limit timestamp |
| `app_permission_revoked` | User removed app permission | Set `has_app_permission_error`, trigger 7-day delete window |
| `scope_not_authorized` | Token missing required scope | User must reconnect with correct permissions |

## App Permission Revocation

When TikTok revokes app permission (user removes app in TikTok settings), there is no dedicated handler method. Each call site (`persistTokenConfig()`, `getTemplateMeta()`, `getAccountFeed()`, `getAccountDetails()`) checks the decoded error itself:

```php
if (Arr::get($body, 'error.code') && (new PlatformData('tiktok'))->isAppPermissionError($body)) {
    do_action('wpsocialreviews/tiktok_feed_app_permission_revoked');
    // core's PlatformData picks this up to start the GDPR deletion window
}
```

The flags on the stored source (`has_app_permission_error`, `has_critical_error` for HTTP 401, `error_message`, `error_code`) are written by `addPlatformApiErrors()`.

## Video List API — Field Selectors

The video list endpoint requires explicit field selection via query parameter. The fields are filterable:

```php
// Default fields (free plugin)
$defaultFields = 'id,title,duration,cover_image_url,embed_link,create_time';

// Pro fields (extended via filter)
$fields = apply_filters(
    'custom_feed_for_tiktok/tiktok_video_api_details',
    $defaultFields
);
// For single video feed:
$fields = apply_filters(
    'custom_feed_for_tiktok/tiktok_specific_video_api_details',
    $defaultFields
);
```

**Available TikTok v2 video fields:** `id`, `title`, `video_description`, `duration`, `cover_image_url`, `embed_link`, `embed_html`, `share_url`, `create_time`, `like_count`, `comment_count`, `share_count`, `view_count`

**Adding fields in Pro:** Hook `custom_feed_for_tiktok/tiktok_video_api_details` and append needed fields. Match the field to `formatData()` normalization.

## User Info API — Field Selectors

```php
$userFields = 'avatar_url,display_name,profile_deep_link,bio_description,open_id,union_id,'
            . 'is_verified,follower_count,following_count,likes_count,video_count';

// GET https://open.tiktokapis.com/v2/user/info/?fields={$userFields}
```

## Video List Pagination

TikTok's video list API uses cursor-based pagination:

```php
$cursor = 0;
$hasMore = true;
$allVideos = [];

while ($hasMore && count($allVideos) < $totalFeed) {
    $body = ['max_count' => min(20, $totalFeed - count($allVideos)), 'cursor' => $cursor];
    $response = $this->callVideoListApi($accessToken, $fields, $body);

    $allVideos = array_merge($allVideos, $response['data']['videos'] ?? []);
    $hasMore   = $response['data']['has_more'] ?? false;
    $cursor    = $response['data']['cursor'] ?? 0;
}

// Trim to exact requested count
$allVideos = array_slice($allVideos, 0, $totalFeed);
```

**Rate limit context:** TikTok enforces per-user, per-app rate limits. `max_count` per request is capped at 20 by the API. Requesting 100 videos = minimum 5 API calls. Use cache aggressively.

## Debugging API Issues

1. **Feed returns empty, no error shown:**
   - Check `wpsr_tiktok_connected_sources_config` → is `access_token` set for the account?
   - Run `DataProtector::decrypt($account['access_token'])` — does it return a valid string or empty?
   - Check `expiration_time` — is it in the past? Token may have expired AND refresh failed.
   - Check `(new PlatformErrorManager('tiktok'))->getErrors('tiktok')` for stored error

2. **`encryption_error: true` on account:**
   - `DataProtector::decrypt()` returned false on the stored token
   - Usually means the WordPress `AUTH_KEY`/`SECURE_AUTH_KEY` salts changed (migration)
   - Fix: admin must reconnect the account; tokens encrypted with old keys can't be recovered

3. **Token refresh failing repeatedly:**
   - Check `refresh_token` in option — is it non-empty?
   - Check the source's stored `error_code`/`error_message` (written by `refreshAccessToken()` from the bridge's `WP_Error`)
   - Confirm core has `RemoteAuth` (older core returns "Token refresh unavailable") and the bridge is reachable
   - Check `refresh_expires_in` — if 1-year refresh token expired, reconnect required

4. **OAuth callback not completing:**
   - Check if `CUSTOM_FEED_FOR_TIKTOK_MAIN_FILE` is defined (plugin loaded)
   - Verify `wp_social_reviews_loaded_v2` has fired before core's `consumeAuth` reaches `persistAuthResult()`
   - Check `persistTokenConfig()` didn't throw (missing access_token, failed `user/info/` call)
