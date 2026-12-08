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
- **Status:** On hold (user deferred 2026-12-08; see the live evidence below for when it's picked up)
- **What:** the music plugin rewrites `<title>` and the canonical URL for guid'd URLs; this plugin only adds Open Graph / Twitter tags (`output_social_preview_meta()`), so an SEO plugin may emit its own title/canonical for `?show=` pages.
- **Plan:** port `override_document_title` / canonical fix from `ghmattf/v4v-musiclink-pro`, behind the existing social-preview setting. Needs the harness extended with a few more WordPress stubs.
- **Live evidence 2026-12-08 (phafe.com):** every link page - `?show=`, both short URLs (`/vv22hq/`, `/2v97p7/`), the unknown-code page - serves exactly ONE `<link rel="canonical" href="https://phafe.com/podcastlink/">` pointing at the bare search page; `<title>` is `PodcastLink - Ph@fe` everywhere. The plugin emits no `rel=canonical` of its own (its "own canonical" in 0.3.0 means og:url + `redirect_canonical` suppression, both verified correct), so the site component's tag would consolidate every link page into the search page for indexing. Social previews are unaffected - og:url / og:title / og:description / og:image were verified correct on both short URLs the same day. The port must REPLACE the existing canonical tag (exactly one is served today), not add a second one.

### 5. Internationalisation
- **Status:** Open
- **What:** strings use the `p20-link` text domain but there is no `.pot` file or `load_plugin_textdomain()` call.
- **Plan:** generate a `.pot` (`wp i18n make-pot`) and load the domain on `init`.

### 6. Custom date range in Reports
- **Status:** Open
- **What:** `render_reports_tab()` offers only 7 / 30 / 90 days and all time; the music plugin also has custom ranges and an artist filter (here: a show filter).

### 8. Document hardcoded shortcode attributes in the plugin description
- **Status:** Open
- **What:** `[p20link show="..." episode="..."]` hardcoding works and is documented in the file's USAGE comment block and README ("Inline placements"), but the plugin header `Description:` - what WordPress shows on the admin Plugins screen - only says "Shortcode: [p20link]" with no attribute hint.
- **Where:** `p20-link-resolver.php` plugin header `Description:` (line 4).
- **Plan:** append a compact example to the Description, e.g. `Shortcode: [p20link] or [p20link show="guid" episode="guid"]` (watch overall length - WP truncates long descriptions in the list view), and keep README in sync if the wording changes.

### 11. Reverse slug-canonical and md5 share links in search
- **Status:** Open (identified 2026-11-20)
- **What:** pasted Podfriend slug-canonical shares (`podfriend.com/podcast/{slug}`) and Podcast Guru canonical shares (`app.podcastguru.io/podcast/{slug}-{md5(feed URL)}` or the bare md5) fall back to the plain title search - `search_app_link()` returns `null` for them (a slug can't be reversed offline; an md5 can only be matched against data we hold).
- **Where:** `search_app_link()` in `p20-link-resolver.php` (podfriend.com / app.podcastguru.io cases).
- **Plan:** for the md5 form, scan cached rows and compare `md5(feed_url)` (the column exists since `TABLE_VERSION` 3); for slugs there is no offline path - either leave them on byterm or accept a "no exact match" hint. Confirm with the user which UX they want before building.

### 13. phafe.com Mod_Security 406s query strings that carry a URL value (episode guid that IS a URL)
- **Status:** Open (plugin-side mitigation shipped in 0.4.1, 2026-12-07; the server-side Mod_Security exclusion on phafe.com remains - host config outside this repo)
- **What:** reported live bug - `https://phafe.com/podcastlink/?show=…&episode=https%3A%2F%2Fapi.spreaker.com%2Fepisode%2F76836589` returned HTTP 406 "Not Acceptable" from **Mod_Security** before WordPress ever ran. Verified from the sandbox: any GET whose query string has `http://` / `https://` as a *value* 406s on phafe.com (also `example.com/?x=https://…`-style params on other paths, and single-encoded values); plain guids, `www.` domains, `mailto:` and bare `example.com` values pass; `admin-ajax.php` POSTs pass once sent with a full browser header set (bare-curl probes 406 on missing headers - do not misread those as a block). The plugin itself handles URL guids correctly: `guard_episode()` accepts them, `api_get()` `rawurlencode`s them into the PI query, so resolution works the moment the request reaches WordPress.
- **Where / plugin-side fix:** `render_search_ui()` now carries `data-post="{page id}"`; `inline_js()`'s `go()` mints the short link (`p20link_mint_link`, same path the Share button uses) before navigating, falling back to `?show=&episode=` on every failure (no pretty permalinks, page id 0, no nonce, unknown episode, rate limit, blocked request). A `/page/{code}/` URL has no query string, so a URL guid never travels in one. Harness: `data-post` render check + 7 checks over `inline_js()`'s mint/fallback wiring.
- **Remaining (host config):** hand-built or legacy long `?show=&episode=<url>` links still 406 before WordPress - a Mod_Security rule exclusion for the plugin's query params on phafe.com is needed there, not here. (README's Usage section now carries a WAF note pointing this out.)

### 14. Unknown short-code page isn't noindex on phafe.com (site component owns robots)
- **Status:** On hold (user deferred 2026-12-08; found during the short-link live check - fix options (a)/(b) below still stand)
- **What:** the plugin promises an unknown code renders HTTP 200 + `noindex` (0.3.0 CHANGELOG; `robots_for_unknown_link()` sets `$robots['noindex'] = true` and unsets `index` on the `wp_robots` filter, and the flag IS set on the live request - the "That link wasn't found" notice on `/podcastlink/zzzzzz/` proves it). Live 2026-12-08: that page serves `<meta name='robots' content='index, max-snippet:-1, max-image-preview:large, max-video-preview:-1, follow'>` - the site default, no noindex. Root cause: phafe.com has an unidentified component (theme or SEO plugin - no known fingerprint in the HTML) that owns the robots output: it serves that same array on every normal page (including both short URLs), exactly `noindex` on `?s=` searches (with no `follow`/`max-*` that core's own callbacks would have added), and NO meta at all on a real 404 - so it rebuilds the `wp_robots` array (or prints its own tag after stripping core's) at a point where the plugin's contribution is lost. Confirmed not core's output: WP 7.1's `wp_robots()` (`wp-includes/robots-template.php`) starts from an empty array and `default-filters.php` attaches only `wp_robots_noindex`, `..._embeds`, `..._search`, `..._max_image_preview_large` - none adds `index` / `max-snippet` / `max-video-preview`, all of which the served meta carries.
- **Where:** `robots_for_unknown_link()` (hooked `add_filter( 'wp_robots', ... )`, priority 10); the unidentified site-side robots component.
- **Plan (pick one):** (a) cheap - re-apply the same transform at a late priority (e.g. `add_filter( 'wp_robots', ..., 100 )`) so it runs after the site's rebuild; one line plus a harness check, then re-check live from here; (b) robust - when `link_not_found`, strip any existing `<meta name="robots">` from the `wp_head` buffer and print `noindex, follow` ourselves, the same pattern `og_buffer_start()` / `og_buffer_end()` already use for og: tags. The outside evidence cannot distinguish "rebuilds the array" from "prints its own tag", so (a) may be worthless on this site - (b) is the safe pick, (a) the cheap experiment.

## Closed decisions

- **Telegram preview retest (old item 9)** - declined by the user 2026-12-08; the og dedupe (0.1.4) and the JPEG preview card (0.2.0) shipped, and the live page was verified serving exactly one clean og set on 2026-11-16. Don't re-propose the @WebpageBot retest.
- **Music plugin's Fountain API migration (old item 7)** - removed from this repo 2026-12-08 at the user's request; it stays tracked as O28 in both music repos (`v4v-musiclink`, `v4v-musiclink-pro`). Nothing to do here.

- **0.3.0 short-link live check (old item 12)** - completed 2026-12-08: the mint endpoint (page nonce + `data-post`), the returned short URLs, their OG preview payload, the unknown-code notice page and legacy `?show=` links were all verified live (codes `vv22hq` / `2v97p7` minted during the check, both still valid to click); the Spreaker URL-guid episode renders fully via `/2v97p7/`. The one defect it found is tracked as item 14 (noindex), the canonical/title gap as item 4.

- **One edition only** (no standard/Pro split): decided by the user, 2026-11-11.
- **Apps limited to Podcasting 2.0 apps** (Fountain, CurioCaster, Podverse, Podfriend, BoostMeBuddy, Castamatic, TrueFans, Podcast Index, Podcast Guru, Breez); no Apple/Spotify-style mainstream targets.
- **Link level is show + episode** (not show-only).
- **Fountain always renders a button**, degrading episode → show → `fountain.fm/discover` (user decision 2026-11-12); supersedes 0.1.2's "omit the button on an unreliable lookup" policy.
- **Podfans**: dropped by the user 2026-11-16 - no documented URL pattern, site unreachable from the sandbox.
- **CurioCaster episode links**: concluded 2026-11-16 - no episode route exists (client route list verified live); nothing to build until the guide gains a pattern.
- **Podfriend episode links**: concluded 2026-11-20 - every `/podcast/{base}/{episode guid}` form 404s (live, real guid) and Podfriend's own episode URLs need internal ids; the button opens the show.
