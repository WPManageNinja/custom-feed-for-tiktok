# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A free WordPress plugin ("Custom Feed for TikTok", text domain `custom-feed-for-tiktok`) that is an **add-on to WP Social Ninja** (`wp-social-reviews`, sibling directory `../wp-social-reviews`). It cannot run on its own: it boots on core's `wp_social_reviews_loaded_v2` action and builds on core's classes (`BaseFeed`, `CacheHandler`, `PlatformErrorManager`, `DataProtector`, `FeedFilters`, `ImageOptimizationHandler`, the core `ShortcodeHandler`). Pro TikTok templates (`template2`+) live in `../wp-social-ninja-pro`; the Vue admin editor and all SCSS live in core. A TikTok change often spans all three repos, so read the core code instead of guessing how a core class behaves.

## Commands

There is no build step, package manager, or test suite in this repo: it is plain PHP served from a local WordPress install (`/Volumes/Projects/wpsn`).

- Syntax check: `php -l path/to/file.php` (or `find app -name '*.php' -exec php -l {} \;`)
- Coding standards: `phpcs` is installed globally; no ruleset is committed in this repo.
- Cron/cache debugging (needs WP-CLI in the site root): `wp cron event list | grep tiktok`

**PHP 7.4 is the minimum** (`readme.txt`). Do not use PHP 8-only features (`str_contains`, `str_starts_with`, `match`, named arguments, nullsafe `?->`, etc.); this has broken production before.

## Architecture

**Boot chain:** `custom-feed-for-tiktok.php` → `custom-feed-for-tiktok-boot.php` (constants, SPL autoloader, missing/outdated-core admin notices against `CUSTOM_FEED_FOR_TIKTOK_MIN_WPSR_VERSION`) → on `wp_social_reviews_loaded_v2`, `new Application($app)` where `$app` is **core's** framework app → requires `app/Hooks/actions.php`, `app/Hooks/filters.php`, `app/Http/Routes/api.php` (intentionally empty; no REST routes of its own).

**Namespace:** `CustomFeedForTiktok\Application\…` maps to `app/…` (the autoloader rewrites `\Application\` to `app/`).

**Hook registration** goes through core's `$app->addAction/addFilter` with `'Fully\Qualified\Class@method'` strings, resolved by core's container. A bare `'ShortcodeHandler@…'` resolves to **core's** handler, not this plugin's. `actions.php` and `filters.php` are the authoritative list of hooks.

**Integration direction:** core fires `wpsocialreviews/*` filters (`render_tiktok_template`, `get_template_meta`, `format_tiktok_config`, `get_paginated_feed_html`, `get_connected_source_list`, `dashboard_notices`) and this plugin answers them. This plugin fires its own `custom_feed_for_tiktok/*` hooks (template elements, `add_tiktok_feed_template`) for Pro to extend. `PlatformHandler` registers `TiktokFeed`'s hooks with core (credentials, cache clearing, editor settings, scheduled updates).

**Core logic** is in `app/Services/Platforms/Feeds/Tiktok/`:
- `TiktokFeed.php`: OAuth credential handling, token refresh, TikTok Open API v2 calls (`video/list`, `user/info`), feed/header caching via core `CacheHandler`, image optimization, `formatData()` normalization, `getTemplateMeta()`.
- `Config.php`: `formatTiktokConfig()` normalizes saved template settings. Each output key must read from its own matching input key (copy-paste mismaps have shipped before).
- `Helper.php`: static lookups of connected sources.

**Rendering:** `[wp_social_ninja id="X" platform="tiktok"]` → core shortcode → `wpsocialreviews/render_tiktok_template` → `Hooks/Handlers/ShortcodeHandler::renderTiktokTemplate()`, which leans on core's `ShortcodeHandler` for meta, settings, popup and scripts, then concatenates `Views/public/feeds-templates/tiktok/header.php` (opens wrapper divs) + `template1.php` (or Pro's template through the filter) + `footer.php` (closes them). Per-item pieces are `custom_feed_for_tiktok/tiktok_feed_*` actions handled by `TiktokTemplateHandler`, which loads `elements/*.php`. Page-builder widgets (Elementor, Oxygen, Beaver) in `app/Services/Widgets/` register only when that builder is active and just output the shortcode.

**Storage:** connected accounts in the option `wpsr_tiktok_connected_sources_config` (keyed by `open_id`, `access_token` encrypted with `DataProtector`), global settings in `wpsr_tiktok_global_settings`, per-template config in post meta `_wpsr_template_config`.

**OAuth:** connecting an account and refreshing tokens both go through core's `RemoteAuth` (the wpsn-auth bridge, which holds the TikTok app secret): `persistAuthResult()` stores a new connection, `refreshAccessToken()` calls `RemoteAuth::refreshAuth()` and must persist the rotated refresh token. Never add a client secret to the plugin or store one in an option.

**GDPR:** when GDPR mode is on, TikTok CDN URLs must not reach the browser; feeds, avatars and media depend on locally optimized images. Don't relax these checks to "fix" a missing feed.

## Deeper docs

`.claude/skills/` has TikTok-specific guides (`workflow-tiktok-api.md`, `-feed.md`, `-templates.md`, `-bugfix.md` with known pitfalls and fixed bugs not to reintroduce). They defer to core's guides in `../wp-social-reviews/.claude/skills/` (caching, feeds, templates, error handling, `add-tiktok-template.md` for the three-repo template checklist). Where a guide and the code disagree, the code wins; fix the guide.

## Workflow conventions

- Branch from and open PRs against `develop`; branch names like `fix/…`, `perf/…`.
- Commit subjects are plain-English sentences describing the user-visible effect (e.g. "End the TikTok cache before its image links stop working"), no type prefixes.
- PR bodies follow `.github/pull_request_template.md`; the `/pr-description` skill writes one to `dev-works/pr-description.md` (gitignored).
- `.distignore` defines what ships to wordpress.org; `readme.txt` holds the stable tag and changelog. A version bump touches `custom-feed-for-tiktok.php`, `CUSTOM_FEED_FOR_TIKTOK_VERSION` in the boot file, and `readme.txt`.

## Code Comments

- Do not add inline comments that restate what the code does or describe the edit history (e.g., "updated", "fixed", "now uses").
- Only add a comment when explaining a non-obvious *why* or a constraint that isn't clear from the code, types, or tests.
- Remove unused or leftover comments in lines you touch.
- This rule does not apply to required comments: `translators:` comments for strings with placeholders, and tool directives such as `phpcs:ignore` or `eslint-disable`. Add and keep them.
