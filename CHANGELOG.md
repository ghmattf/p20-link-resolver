# Changelog

## [0.4.3] - 2026-12-15

- **Link previews** (reported: two short links not previewing in Telegram):
  - Link pages now carry their own canonical URL and `<title>` instead of the search page's.
  - The `og:` / `twitter:` tags print ahead of everything else in `wp_head`.
  - A failed Podcast Index lookup now emits generic tags (page title, site logo) instead of none.
  - Emoji no longer stop the preview card being drawn, and source artwork up to 10 MB is accepted.
- Not live-tested: checked against the offline harness only; the Telegram preview has not been retried.

## [0.4.2] - 2026-12-08

- **Shortcode usage instructions on the settings page**: a "How to use" section now sits at the top of Settings → Podcast 2.0 Link, above "Podcast Index API" - the three shortcode forms (`[p20link]`, `[p20link show="PODCAST_GUID"]`, `[p20link show="PODCAST_GUID" episode="EPISODE_GUID"]`) with a one-line explanation each, plus a note on where the guids come from (the show's RSS feed), that attributes beat `?show=` / `?episode=` in the page URL, and that `header="false"` hides the show header. Purely informational; no settings behaviour changed.

## [0.4.1] - 2026-12-07

- **A search pick now lands on the short link** (`/{page}/{code}/`) instead of `?show=&episode=`, minting the code on the pick through the same `p20link_mint_link` endpoint the Share button uses (show picks, episode picks and pasted share links all go through the same path). Every failure - no pretty permalinks, no page id on the search root, no mint nonce, an episode that doesn't resolve, the rate limit, a blocked request - falls back to the long URL exactly as before. The search root now carries `data-post="{page id}"` because the search page has no Share button for the script to read it from.
- Why this matters beyond a tidier URL: an episode guid can itself be a URL (Spreaker-style `https://api.spreaker.com/episode/…`), and phafe.com's Mod_Security answers any GET whose query string carries a URL value with HTTP 406 **before WordPress runs** - that was the reported "episode fails to resolve" bug, not a plugin fault (the plugin handles URL guids fine: `guard_episode()` accepts them and `api_get()` `rawurlencode`s them into the Podcast Index query). A `/page/{code}/` URL has no query string at all, so a URL guid never travels in one, and the mint travels over `admin-ajax.php`, which the WAF does not block. Hand-built/legacy long links with a URL guid still need a Mod_Security exclusion on the host (see README's WAF note and OUTSTANDING #13).
- Not live-tested: the mint-on-pick wiring was exercised against the harness (rendered `data-post`, the JS mint/fallback chain); the mint itself against a real WordPress + MySQL was not.

## [0.4.0] - 2026-12-07

- **"Show details" toggle with the show's (or episode's) description**, ported from the music plugin (Pro). A second button now sits at the right-hand edge of the Share row, directly under the cover art. When the target has a description, clicking it expands a panel - rendered above the "Listen to this podcast/episode:" heading - holding that description, and the button label flips to "Hide details". The panel ships hidden, wired with `aria-expanded` / `aria-controls`, and both labels travel as `data-show` / `data-hide`. With no description there is no button and no panel at all.
- **The blurb comes from the Podcast Index** (`feed.description` / `episode.description`, where the music plugin reads Music Index): an episode page shows the episode's own description, a show page the show's. An episode without one of its own gets no toggle - same as the music plugin.
- **The panel prints the description through a prose-only HTML allowlist** (`DETAILS_ALLOWED_HTML`: paragraphs, line breaks, emphasis, lists, blockquote/cite and links carrying `href` only - no global attributes). `wp_kses_post()` would have been the lazy choice, but core runs `_wp_add_global_attributes()` over every allowed tag, so `class`, `id`, `style`, `data-*` and `aria-*` would survive on `<span>`, `<div>` and `<a>` - and the panel renders above the app list, so third-party RSS HTML could inject an element matching this plugin's own first-match selectors (`.p20link-share-btn`, the launch logger). Not a script-injection fix: kses already blocks event handlers and bad URL protocols; this closes the DOM-clobbering/integrity hole.
- **The caret is a drawn chevron, not a text glyph**, sitting in the same 1.25em icon slot Share gives its link emoji, stroked in that emoji's light blue-grey tone (`#6f8fb8`), and rotated 180° off `aria-expanded` in CSS - the toggle script never touches it, so caret, label and panel can never disagree.
- New `description` column on `{prefix}p20link_cache` (`TABLE_VERSION` 4). Rows cached before the upgrade pick theirs up on their next background refresh (12 h default); until then a pre-upgrade row simply renders no toggle.
- Not browser-tested: the toggle, panel and caret were exercised offline against the harness (including a hostile-description panel and a pre-upgrade row); the rendered layout itself has not been clicked through in a browser yet.

## [0.3.0] - 2026-11-30

- Short share links, ported from the music plugin (Pro 1.20.40). The Share button now gives `/{page}/k3x9q2/` instead of `?show=&episode=`. A code is 6 characters from `abcdefghjkmnpqrstuvwxyz23456789` (no 0, o, 1, l, i), is created the first time someone clicks Share on a link (never on a plain page view) and is the same code for that show/episode from then on. Codes live in a new `{prefix}p20link_links` table (unique code, unique show|episode hash, hit count, last hit) created by a load-time version check, so Clear-cache never breaks a shared link.
- Served from `parse_request` - no rewrite rule and no permalink flush, works under any page slug. Only a code-shaped last segment under a published page holding `[p20link]` is handled, and a real child page with that slug always wins. The short URL is its own canonical / `og:url` (and carries the composed preview card); `redirect_canonical` leaves it alone.
- Unknown code: the page loads with the search UI and "That link wasn't found. Search for the podcast below." - HTTP 200, `noindex` - instead of a 404.
- The Share button asks `admin-ajax` for the short URL (nonce, 20 per minute per IP; the show - and episode, if any - must resolve in Podcast Index; pretty permalinks and a published page holding the shortcode required). Any failure falls back to the long URL as before. After the first click the button remembers the short link; sharing falls back to copy, then a copy prompt, when the browser drops the click's permission during the fetch (some iOS/Safari versions).
- Legacy `?show=` / `&episode=` links are unchanged and keep working; hardcoded `[p20link show=...]` placements still share the page URL.
- Not live-tested: minting, routing and the unknown-code fallback were exercised against stubs and a fake database; real MySQL (`dbDelta`, `INSERT IGNORE`) and WordPress's own request handling were not. Hit counts are stored but not shown in the admin yet.

## [0.2.0] - 2026-11-30

- Link previews, ported from the music plugin (Pro 1.20.38 and 1.20.39). Open Graph / Twitter text: the title is now the episode (or show) title alone - the show moves into the description, which reads "{episode} from {show}. Listen with your favorite podcast app." or "{show} by {author}. Listen with your favorite podcast app." (pieces Podcast Index doesn't supply are dropped, not left as gaps). `og:image:alt` / `twitter:image:alt` ("Artwork for ...") are added.
- Composed preview card: the preview image is now a 1200x630 JPEG (artwork left, title / "from {show}" or author / call to action / page address right, no black bars) with a 1200x1200 square variant as a second `og:image`, and `og:image:width` / `height` / `type` are declared so scrapers don't have to download the image to size it. Drawn once per link with PHP GD + FreeType from an embedded Inter font subset (SIL OFL 1.1, licence text in the file), cached under `uploads/p20-link-resolver/cards/` by a hash of everything on the card, pruned after 90 days, budgeted at 12 new cards per IP per minute with a one-hour failure memory. Titles with characters the font lacks (Cyrillic, CJK, ...), a missing GD/FreeType, a failed artwork download or the new Settings > Preview image = "Plain artwork only" fall back to the plain artwork as before.
- Not live-tested: the cards were rendered and the tags checked offline against stubs only; check a shared link in your preview debuggers after deploying.

## [0.1.15] - 2026-11-20

- New target app: Breez (Lightning wallet with a podcast player). Show links are `breez.link/p?feedURL={feed URL}` and episode links add `&episodeID={episode guid}` (platform-links guide), both built from the feed URL stored on the cache row - so a row cached before the `feed_url` column was added picks Breez up on its next background refresh, and a show with no feed URL gets no Breez button. The URL pattern is documented-only for now: `breez.link` returns its marketing shell for a bogus feed URL too, so a correct target can't be confirmed from here. Its icon defaults to the PNG Breez's own page points at, because `breez.link/favicon.ico` is HTML.

## [0.1.14] - 2026-11-20

- Podfriend and Podcast Guru icons: 0.1.13 pointed them at their real icon files, which `curl` happily downloads (200, cross-site referer) but a browser refuses to draw - both sites send a `Cross-Origin-Resource-Policy` (`same-site` / `same-origin`) that browsers enforce on cross-origin `<img>` loads. Both now use the same referer-safe DuckDuckGo mirror as TrueFans and Podcast Index; loaded in Firefox from a cross-origin page to confirm (direct URLs show the broken-image marker, mirrors render).

## [0.1.13] - 2026-11-20

- Icons: Podfriend, Podcast Guru and Podcast Index showed no icon on the Settings tab (their `https://{domain}/favicon.ico` default is 404, 404 and a site-wide 403 - live 2026-11-20). Each app now carries its real icon in the registry instead: Podfriend's `favicon-192.png`, Podcast Guru's `favicons/android-icon-192x192.png`, and a referer-safe mirror for Podcast Index. Applies to the settings previews and the buttons on link pages alike.

## [0.1.12] - 2026-11-20

- Podfriend: the button now appears for every resolved show. Podfriend's guide-listed Apple-id route is gone (410, live 2026-11-20) - links are built on the Podcast Index feed id (or the `podcast:guid`), which Podfriend's site accepts (live 2026-11-20). Its episode URLs need Podfriend-internal ids (every `{base}/{episode guid}` form 404s), so an episode request opens the show.
- Podcast Guru: shows listed only in the Podcast Index (no Apple id) now get a button too - the link falls back to the site's `md5(feed URL)` addressing (live 2026-11-20). This stores the feed URL on the cache row (new `feed_url` column); rows cached before this release pick it up on their next background refresh (12 h default).
- TrueFans icon: `truefans.fm` refuses cross-site image requests (403), so the default icon is now a referer-safe mirror of the same favicon instead of a broken image.

## [0.1.11] - 2026-11-20

- Search: paste a share link for any target app - CurioCaster, Podcast Index, Castamatic, TrueFans, BoostMeBuddy, Podverse or the Apple-id keyed Podfriend and Podcast Guru - and jump straight to that show (or episode where the link carries one). Guid/feed-id links resolve with no upstream call, Apple-id links need one Podcast Index lookup, and Podverse web ids reverse through Podverse's own API (live-verified 2026-11-18); results are cached, a dead link shows "no results".

## [0.1.10] - 2026-11-18

- Podverse episode links: an episode request now opens the episode on Podverse when possible. The Podverse id is resolved from the Podcast Index feed id + episode guid through Podverse's public url-resolver (`GET api.podverse.fm/api/v1/url-resolver/episode`, live-verified 2026-11-16) and cached; a miss or lookup failure still opens the show as before.
- Search: paste a Fountain share link (`fountain.fm/show/...` or `fountain.fm/episode/...`) into the search box and jump straight to that page. The link is matched against the cache row's remembered Fountain URL first (no upstream call), then reverse-resolved to guids through Fountain's content API (`GET api.fountain.fm/v1/content/{type}:id:{id}`, live-verified 2026-11-16); results are cached, a dead link shows "no results".

## [0.1.9] - 2026-11-16

- New target app: Podcast Guru (`app.podcastguru.io/podcast/{Apple id}`) - show links keyed on the Apple Podcasts id; an episode request opens the show, since episode URLs need Podcast Guru's internal id. Pattern from the platform-links guide, not yet verified live.
- Fixed: `app_link()`'s note now reaches the rendered HTML, so Fountain's "(opens Fountain)" note appears on episode pages where Fountain can only link the show (previously it always said "(opens the show)").
- Settings: each app's Icon URL field now shows a preview of the icon the buttons will use - the override if set, otherwise the app's default favicon; a broken URL hides the preview.

## [0.1.8] - 2026-11-15

- New target apps: Castamatic (`castamatic.com/guid/{podcast:guid}`), TrueFans (`truefans.fm/{podcast:guid}`) and Podcast Index (`podcastindex.org/podcast/{podcast:guid}`, PI feed id accepted as fallback) - show links only; an episode request opens the show for these three, since their episode URLs need app-internal ids. Patterns from the platform-links guide, not yet verified live.

## [0.1.7] - 2026-11-15

- Search screen H1 renamed to "PodcastLink" (was "PodcastLinker"), matching the footer promo.

## [0.1.6] - 2026-11-15

- Footer promo renamed: "Share a show with PodcastLink", linking to `https://phafe.com/podcastlink` (page moved from `/podcastlinker`).

## [0.1.5] - 2026-11-14

- Fountain: definitive lookup misses are now remembered for 30 minutes instead of an hour (`FOUNTAIN_FAIL_TTL`); unreliable answers stay at 30 seconds.
- Fountain: the derived show/episode URL is now remembered on the cache row (`fountain_url` / `fountain_date`, valid 30 days). A fresh entry is served with no Fountain call at all; a stale one is re-derived, and when re-derivation fails the stale URL is served silently instead of degrading to discover (discover only appears when nothing was ever cached). `TABLE_VERSION` bumped to 2 - the new columns are added on the next admin page load.

## [0.1.4] - 2026-11-13

- Social previews: on `?show=` pages the `wp_head` output is now buffered so the theme's (or an SEO plugin's) competing `og:` / `twitter:` meta tags are stripped before the plugin's own set is emitted. Scrapers that read the first `og:description` (e.g. Telegram's Webpage Bot) were getting the theme's blank one. A failed resolve leaves existing tags alone rather than blanking the preview.

## [0.1.3] - 2026-11-12

- Fountain links always render a button now, degrading episode → show → `fountain.fm/discover`; the note says "(opens the show)" or "(opens Fountain)". Supersedes 0.1.2's "omit the button on an unreliable lookup" policy.
- New footer line above "Powered by Podcast Index": "Share a show with PodcastLinker", linking to `https://phafe.com/podcastlinker`.

## [0.1.2] - 2026-11-12

- Fountain: an unreliable episode lookup (transport error, 5xx, spent rate-limit budget) now omits the button instead of falling back to the show; only a definitive miss (HTTP 200/404 - Fountain genuinely lacks it) degrades to the show link. Soft misses are cached under a sentinel so they can never read as definitive.
- New target app: BoostMeBuddy - show and episode links via the app's own `?podcast={guid}` / `?podcast={guid}&episode={guid}` query params (both URLs verified live 2026-11-12). Its icon defaults to the site's SVG favicon because it serves no `/favicon.ico`.

## [0.1.1] - 2026-11-12

- Fountain links fixed (show and episode): Fountain's public URLs use opaque ids, not the platform-links guide's dead numeric patterns (verified live 2026-11-12). Ids are now resolved from the `podcast:guid` / episode guid through Fountain's public lookup API (`api.fountain.fm`, no key required) and cached in transients; an unknown episode opens the show, an unknown show omits the button.
- Docs: README verification section split into verified-live (Fountain) vs documentation-only; agent docs and contributing notes updated.

## [0.1.0] - 2026-11-11

- Initial release: `[p20link]` shortcode, `?show=` / `?episode=` URL mode, search UI with episode picker.
- Target apps: Fountain, CurioCaster, Podverse, Podfriend (link patterns from the Podcast Index platform-links guide).
- Podcast Index API lookups with cache table, stale-while-revalidate refresh and negative caching.
- Usage log, reports and cache admin tabs; Open Graph / Twitter Card previews; per-IP rate limits.
