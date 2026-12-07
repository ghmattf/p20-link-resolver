# Outstanding items

The single running list of open work. Rules for maintaining it are in `AGENTS.md`
("Outstanding items"). Statuses: `Planned` (user picked it), `On hold`, `Open` (awaiting triage).

## Open

### 1. Direct input in the search box (feed URL, Apple id, podcast guid)
- **Status:** Open (app share URLs shipped in 0.1.11; plain feed URL / bare Apple id / raw guid input still open)
- **What:** the search box only does a title search (`search/byterm`) for plain queries; people often have a feed URL or an Apple Podcasts id instead. **Done so far:** (a) a pasted Fountain share link (`fountain.fm/show/...` or `fountain.fm/episode/...`, any scheme/www/query-string variant) is recognised, matched against the cache row's remembered `fountain_url` first, then reverse-resolved through `GET api.fountain.fm/v1/content/{type}:id:{id}` (guids cached in `p20l_frv_*`) - shipped in 0.1.10; (b) a pasted share link for any other target app (CurioCaster, Podcast Index, Castamatic, TrueFans, BoostMeBuddy, Podverse - incl. the `api.podverse.fm/.../podcastindex/{id}` form our own links emit - plus the Apple-id keyed Podfriend and Podcast Guru) is recognised by `search_direct_link()`: guid/feed-id shapes resolve with **no HTTP**, Apple-id shapes need one PI `podcasts/byitunesid` call (`p20l_aid_*`), Podverse web ids reverse through Podverse's own API (`p20l_pvr_*`, live-verified 2026-11-18); the UI jumps straight to `?show=&episode=`. Episode-bearing URLs (Fountain, Podverse, Podfriend, BoostMeBuddy) carry the episode guid through.
- **Where:** `ajax_search()` detection block; `search_direct_link()` / `search_app_link()` / `apple_ref()` / `podverse_reverse_ref()`; the Fountain half in `search_fountain_link()` / `fountain_reverse()` / `cache_row_by_fountain_url()`; `inline_js()` search handler.
- **Plan (remaining):** plain feed URL (`podcasts/byfeedurl`), bare or `id`-prefixed Apple id, and a typed UUID as raw query text -> the same null / direct / miss shape. Deliberately deferred this round: bare numeric text is ambiguous with ordinary title searches (and a typed guid could be anything), so agree a disambiguation rule with Matt before building it.

### 2. Cache tab: per-row editing
- **Status:** Open
- **What:** the music plugin lets an admin hand-correct a cached link/artwork URL; here the Cache tab only deletes rows. Fountain now stores a derived URL per row (`fountain_url`), so there is at least one column worth hand-editing (bumping `fountain_date` would force a re-derive).
- **Where:** `render_cache_tab()`; add an `admin-post` handler like `handle_delete_cache_row()` with validation (https, app's own domain for links).
- **Plan:** a Fountain URL/date editor on the Cache tab; the other apps' links stay formulaic.

### 3. `uninstall.php`
- **Status:** Open
- **What:** uninstalling leaves the two tables and all `p20link_*` options behind.
- **Plan:** `uninstall.php` that drops `{prefix}p20link_cache` / `{prefix}p20link_log` and deletes the options and `p20l_*` transients. Confirm with the user first (the log is usage data).

### 4. Document-title and canonical-URL overrides for shared links
- **Status:** Open
- **What:** the music plugin rewrites `<title>` and the canonical URL for guid'd URLs; this plugin only adds Open Graph / Twitter tags (`output_social_preview_meta()`), so an SEO plugin may emit its own title/canonical for `?show=` pages.
- **Plan:** port `override_document_title` / canonical fix from `ghmattf/v4v-musiclink-pro`, behind the existing social-preview setting. Needs the harness extended with a few more WordPress stubs.

### 5. Internationalisation
- **Status:** Open
- **What:** strings use the `p20-link` text domain but there is no `.pot` file or `load_plugin_textdomain()` call.
- **Plan:** generate a `.pot` (`wp i18n make-pot`) and load the domain on `init`.

### 6. Custom date range in Reports
- **Status:** Open
- **What:** `render_reports_tab()` offers only 7 / 30 / 90 days and all time; the music plugin also has custom ranges and an artist filter (here: a show filter).

### 7. Music plugin: consider the official Fountain API
- **Status:** Cross-repo - **now tracked as O28 in BOTH music repos** (`ghmattf/v4v-musiclink` and `ghmattf/v4v-musiclink-pro`, added 2026-11-21 at the user's request; that item carries the full plan). Nothing left to do here.
- **What:** Fountain now has a documented public API (`api.fountain.fm/v1`, see `fountain.fm/docs.md`) - verified working 2026-11-12. This repo switched `fountain_id()` to it; the music plugin still uses the unofficial Next.js server-action (`fountain_try_resolve()`) with a self-healing `next-action` fingerprint that breaks on every Fountain redeploy (Pro) or resolves nothing at all (standard). `POST /v1/search/content` (query + `types`) might replace it for TRACK/ALBUM if its hits' `_guid` values match Music Index guids - unverified for music.
- **Plan (music repo only):** probe `/v1/search/content` against a known music guid; if it matches, port `fountain_resolve()` to it, keeping the search-URL fallback. Implement only that repo's half there.

### 8. Document hardcoded shortcode attributes in the plugin description
- **Status:** Open
- **What:** `[p20link show="..." episode="..."]` hardcoding works and is documented in the file's USAGE comment block and README ("Inline placements"), but the plugin header `Description:` - what WordPress shows on the admin Plugins screen - only says "Shortcode: [p20link]" with no attribute hint.
- **Where:** `p20-link-resolver.php` plugin header `Description:` (line 4).
- **Plan:** append a compact example to the Description, e.g. `Shortcode: [p20link] or [p20link show="guid" episode="guid"]` (watch overall length - WP truncates long descriptions in the list view), and keep README in sync if the wording changes.

### 9. Telegram preview not showing (reported 2026-11-12)
- **Status:** Open (dedupe shipped in 0.1.4; page verified serving a single clean og set on 2026-11-16 - the @WebpageBot retest is still outstanding)
- **What:** Matt tested a link with Telegram's Webpage Bot and got no OG image/text. Verified live 2026-11-12: the plugin emits full OG tags (title/description/image, `summary_large_image`) on `https://phafe.com/podcastlink/?show=…&episode=…`, fetched with the `TelegramBot` UA (200; robots.txt doesn't block Telegram; og:image is a reachable 1000×1000 2.4 MB gif, under Telegram's 5 MB limit). Likely causes: (a) the tested URL was the old `/podcast2-0linker/…` slug, which now 404s (page renamed) - Telegram shows nothing for 404s; (b) the bare `/podcastlink/` URL without `?show=` params, where the plugin early-returns and only the theme's tags remain (its `og:description` is a single space, no `og:image`); (c) theme duplicate og tags print before the plugin's - if Telegram reads the first `og:description` it gets the blank one. **Cause (c) addressed in 0.1.4:** `og_buffer_start()` / `og_buffer_end()` now buffer `wp_head`, strip every theme/SEO `og:`/`twitter:` meta, and append the plugin's own set (failed resolve leaves existing tags alone). **Retest 2026-11-16:** fetched the live param'd URL with the `TelegramBot` UA - the page now serves exactly one og set (`og:type`/`title`/`description`/`url`/`site_name` + `twitter:card`/`title`/`description`/`image`), all plugin-owned with real content, so the dedupe is deployed and cause (c) is gone. If @WebpageBot still shows nothing, the remaining suspects are Telegram's own preview cache of the old blank snapshot, and the og:image being a 2.4 MB GIF (Telegram link previews may skip GIFs - a jpg would be safer).
- **Update 0.2.0:** the preview image is now a composed 1200x630 JPEG (not the feed's gif), so the "gif may be skipped" suspect no longer applies once 0.2.0 is deployed - retest in @WebpageBot then.
- **Where:** `output_social_preview_meta()`, `og_buffer_start()`, `og_buffer_end()`; phafe.com theme og output; feed artwork (gif, feed-side).
- **Plan:** re-send the full param'd `/podcastlink/` URL to @WebpageBot (the crawler's cache of the old snapshot may need to expire first); if text/image is still blank, swap the feed artwork gif for a jpg as og:image (feed-side, outside this repo).

### 11. Reverse slug-canonical and md5 share links in search
- **Status:** Open (identified 2026-11-20)
- **What:** pasted Podfriend slug-canonical shares (`podfriend.com/podcast/{slug}`) and Podcast Guru canonical shares (`app.podcastguru.io/podcast/{slug}-{md5(feed URL)}` or the bare md5) fall back to the plain title search - `search_app_link()` returns `null` for them (a slug can't be reversed offline; an md5 can only be matched against data we hold).
- **Where:** `search_app_link()` in `p20-link-resolver.php` (podfriend.com / app.podcastguru.io cases).
- **Plan:** for the md5 form, scan cached rows and compare `md5(feed_url)` (the column exists since `TABLE_VERSION` 3); for slugs there is no offline path - either leave them on byterm or accept a "no exact match" hint. Confirm with the user which UX they want before building.

### 12. Short share links (port of music Pro O30, second half)
- **Status:** Done in 0.3.0 (branch `short-codes`) - delete this item once 0.3.0 is released and checked live.
- **Check live:** a Share click on a `?show=` page, the short URL it returns, an unknown code, an old `?show=` link, and the short URL's preview in a link debugger.

### 13. phafe.com Mod_Security 406s query strings that carry a URL value (episode guid that IS a URL)
- **Status:** Open (plugin-side mitigation shipped in 0.4.1, 2026-12-07; the server-side Mod_Security exclusion on phafe.com remains - host config outside this repo)
- **What:** reported live bug - `https://phafe.com/podcastlink/?show=…&episode=https%3A%2F%2Fapi.spreaker.com%2Fepisode%2F76836589` returned HTTP 406 "Not Acceptable" from **Mod_Security** before WordPress ever ran. Verified from the sandbox: any GET whose query string has `http://` / `https://` as a *value* 406s on phafe.com (also `example.com/?x=https://…`-style params on other paths, and single-encoded values); plain guids, `www.` domains, `mailto:` and bare `example.com` values pass; `admin-ajax.php` POSTs pass once sent with a full browser header set (bare-curl probes 406 on missing headers - do not misread those as a block). The plugin itself handles URL guids correctly: `guard_episode()` accepts them, `api_get()` `rawurlencode`s them into the PI query, so resolution works the moment the request reaches WordPress.
- **Where / plugin-side fix:** `render_search_ui()` now carries `data-post="{page id}"`; `inline_js()`'s `go()` mints the short link (`p20link_mint_link`, same path the Share button uses) before navigating, falling back to `?show=&episode=` on every failure (no pretty permalinks, page id 0, no nonce, unknown episode, rate limit, blocked request). A `/page/{code}/` URL has no query string, so a URL guid never travels in one. Harness: `data-post` render check + 7 checks over `inline_js()`'s mint/fallback wiring.
- **Remaining (host config):** hand-built or legacy long `?show=&episode=<url>` links still 406 before WordPress - a Mod_Security rule exclusion for the plugin's query params on phafe.com is needed there, not here. (README's Usage section now carries a WAF note pointing this out.)

## Closed decisions

- **One edition only** (no standard/Pro split): decided by the user, 2026-11-11.
- **Apps limited to Podcasting 2.0 apps** (Fountain, CurioCaster, Podverse, Podfriend, BoostMeBuddy, Castamatic, TrueFans, Podcast Index, Podcast Guru, Breez); no Apple/Spotify-style mainstream targets.
- **Link level is show + episode** (not show-only).
- **Fountain always renders a button**, degrading episode → show → `fountain.fm/discover` (user decision 2026-11-12); supersedes 0.1.2's "omit the button on an unreliable lookup" policy.
- **Podfans**: dropped by the user 2026-11-16 - no documented URL pattern, site unreachable from the sandbox.
- **CurioCaster episode links**: concluded 2026-11-16 - no episode route exists (client route list verified live); nothing to build until the guide gains a pattern.
- **Podfriend episode links**: concluded 2026-11-20 - every `/podcast/{base}/{episode guid}` form 404s (live, real guid) and Podfriend's own episode URLs need internal ids; the button opens the show.
