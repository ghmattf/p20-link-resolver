<?php
/**
 * Plugin Name: Podcast 2.0 Link Resolver
 * Description: pod.link-style smart links for podcasts, limited to Podcasting 2.0 apps (Fountain, CurioCaster, Podverse, Podfriend, BoostMeBuddy, Castamatic, TrueFans, Podcast Index, Podcast Guru). Link to a show or a single episode by its podcast:guid / episode guid; metadata comes from the Podcast Index API. Shortcode: [p20link].
 * Version: 0.4.2
 * Requires at least: 5.3
 * Requires PHP: 7.4
 * Author: Matt Finlay
 * License: GPL-2.0-or-later
 * Text Domain: p20-link
 *
 * USAGE:
 * 1. Install and activate. Get a free API key + secret at https://api.podcastindex.org
 *    and enter them under Settings > Podcast 2.0 Link (or define P20LINK_API_KEY /
 *    P20LINK_API_SECRET in wp-config.php, which takes priority).
 * 2. Create a Page (e.g. slug "podlink") containing the shortcode: [p20link]
 *    Link to it as:
 *      https://example.com/podlink                                  (search box)
 *      https://example.com/podlink?show={podcast-guid}
 *      https://example.com/podlink?show={podcast-guid}&episode={episode-guid}
 *    `show` may also be a numeric Podcast Index feed id.
 *    Or hardcode a placement inline in any post/page:
 *      [p20link show="{podcast-guid}"]
 *      [p20link show="{podcast-guid}" episode="{episode-guid}"]
 *      [p20link show="{podcast-guid}" header="false"]
 *
 * TARGET APPS: CurioCaster / Podverse / Podfriend / Castamatic / TrueFans /
 * Podcast Index / Podcast Guru follow the Podcast Index
 * "podcast-platform-links" guide (show links only for the last four - their
 * episode links need app-internal ids).
 * Fountain is the exception: its public URLs use opaque Fountain ids, so show
 * and episode links are resolved from the podcast:guid / episode guid through
 * Fountain's public lookup API (api.fountain.fm, no key required), cached in
 * transients and remembered on the cache row as a derived URL for 30 days.
 * Links degrade episode -> show -> fountain.fm/discover, so
 * the Fountain button always appears and never opens the wrong episode; the
 * UI note says what it opens when it can't open the requested episode.
 *
 * CACHING: one row per show/episode in {prefix}p20link_cache. Stale rows keep
 * serving while a refresh runs on the shutdown hook, so a Podcast Index outage
 * never blanks an already-seen release. Misses are remembered in short
 * transients (Podcast Index definitive: 1 hour, unreliable: 30 seconds;
 * Fountain definitive: 30 minutes, unreliable: 30 seconds).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

class P20_Link_Resolver {

	const VERSION             = '0.4.2';
	const PI_API              = 'https://api.podcastindex.org/api/1.0';
	const REFRESH_DEFAULT     = 12;       // Hours between background refreshes.
	const FAIL_TTL            = HOUR_IN_SECONDS;
	const SOFT_FAIL_TTL       = 30;
	const NEG_SCHEMA          = 1;        // Bump to invalidate remembered misses.
	const TABLE_VERSION       = 4;        // Bump when a CREATE TABLE changes (4: +description, 3: +feed_url).

	/**
	 * The HTML the "Show details" panel may print for a show's or episode's
	 * description (ported from v4v-musiclink-pro, security review 2026-12-06
	 * O31: Podcast Index descriptions are third-party RSS HTML).
	 *
	 * wp_kses_post() would have been the lazy choice, but kses runs every
	 * entry in $allowedposttags through _wp_add_global_attributes(), which
	 * adds class, id, style, data-*, aria-*, role, hidden and title to
	 * every allowed element - and the panel prints above the app list, so
	 * an injected <span class="p20link-share-btn"> could have won this
	 * plugin's own document-level JS lookups. Descriptions are plain RSS
	 * text in practice, so prose tags with NO global attributes are enough;
	 * the inline JS scopes its launch-logging selector to the app list as
	 * the second layer.
	 */
	const DETAILS_ALLOWED_HTML = array(
		'p'          => array(),
		'br'         => array(),
		'b'          => array(),
		'strong'     => array(),
		'i'          => array(),
		'em'         => array(),
		'u'          => array(),
		's'          => array(),
		'small'      => array(),
		'sub'        => array(),
		'sup'        => array(),
		'ul'         => array(),
		'ol'         => array(),
		'li'         => array(),
		'blockquote' => array(),
		'cite'       => array(),
		'a'          => array( 'href' => true ),
	);
	const FOUNTAIN_FAIL_TTL   = 30 * MINUTE_IN_SECONDS; // Fountain definitive misses (shorter than neg_ttl()'s hour).
	const DERIVED_URL_TTL     = 30 * DAY_IN_SECONDS;    // Fountain URL cached on the row before re-deriving.
	const SEARCH_MAX          = 40;
	const SEARCH_CACHE_TTL    = HOUR_IN_SECONDS;
	const SEARCH_CACHE_SCHEMA = 1;
	const EPISODES_MAX        = 25;
	const RESOLVE_RATE_MAX    = 60;       // Upstream resolves per IP per minute.
	const SEARCH_RATE_MAX     = 30;       // Search relay calls per IP per minute.
	const FOUNTAIN_API        = 'https://api.fountain.fm/v1';
	const FOUNTAIN_HIT_TTL    = 30 * DAY_IN_SECONDS; // Fountain ids are permanent.
	const FOUNTAIN_SCHEMA     = 1;        // Bump to invalidate remembered Fountain lookups.
	const PODVERSE_API        = 'https://api.podverse.fm/api/v1';
	const PODVERSE_HIT_TTL    = 30 * DAY_IN_SECONDS; // Podverse episode URLs are stable.
	const PODVERSE_FAIL_TTL   = HOUR_IN_SECONDS;     // Definitive Podverse misses (PI neg_ttl policy).
	const DIRECT_HIT_TTL      = 30 * DAY_IN_SECONDS; // Direct-input lookups (Apple id, Podverse web ids) are stable.
	const DIRECT_SCHEMA       = 1;        // Bump to invalidate remembered direct-input lookups.
	const CARD_RATE_MAX       = 12;       // Preview cards drawn per IP per minute.
	const LINK_ALPHABET       = 'abcdefghjkmnpqrstuvwxyz23456789'; // Short-code characters: no 0/o/1/l/i.
	const LINKS_TABLE_VERSION = 1;        // Bump when the short-links CREATE TABLE changes.
	const MINT_RATE_MAX       = 20;       // Short codes minted per IP per minute.

	/** HTTP status of the last Podcast Index call (0 = transport/undecodable). */
	private $last_status = 0;

	/** HTTP status of the last Fountain lookup (0 = transport/undecodable). */
	private $fountain_status = 0;

	/** HTTP status of the last Podverse url-resolver call (0 = transport/undecodable). */
	private $podverse_status = 0;

	/** True only while rendering a page: allows queueing background refreshes. */
	private $refresh_allowed = false;

	/** True while handling visitor-supplied ids: upstream calls spend a per-IP budget. */
	private $resolve_budgeted = false;

	/** hash => array( show, episode ) queued for refresh on shutdown. */
	private $refresh_pending = array();

	/** Per-request memo of cache-row reads. */
	private $row_memo = array();

	/** True while our own wp_head output buffer is open. */
	private $og_buffered = false;

	/** The short link being served, or null: array( show, episode, code, url ). */
	private $active_link = null;

	/** True when /{page}/{code}/ was requested but the code is unknown. */
	private $link_not_found = false;

	/** Per-request memo of code lookups (code => row or false). */
	private $link_memo = array();

	/** Per-request memo of composed cards (hash => urls or null). */
	private $card_memo = array();

	/** Our og/twitter meta HTML, held until the buffer closes (or emitted directly). */
	private $og_meta_html = '';

	/** Preview fields worked out on template_redirect, reused by wp_head. */
	private $preview = null;

	public function __construct() {
		add_shortcode( 'p20link', array( $this, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'parse_request', array( $this, 'maybe_resolve_short_link' ) );
		add_filter( 'redirect_canonical', array( $this, 'keep_short_link_url' ) );
		add_filter( 'wp_robots', array( $this, 'robots_for_unknown_link' ) );
		add_action( 'wp_ajax_p20link_mint_link', array( $this, 'ajax_mint_link' ) );
		add_action( 'wp_ajax_nopriv_p20link_mint_link', array( $this, 'ajax_mint_link' ) );
		add_action( 'template_redirect', array( $this, 'maybe_buffer_page' ) );
		add_filter( 'get_canonical_url', array( $this, 'fix_canonical_url' ), PHP_INT_MAX );
		add_filter( 'pre_get_document_title', array( $this, 'override_document_title' ), PHP_INT_MAX );
		add_action( 'wp_head', array( $this, 'og_buffer_start' ), 0 );
		add_action( 'wp_head', array( $this, 'output_social_preview_meta' ) );
		add_action( 'wp_head', array( $this, 'og_buffer_end' ), 999 );
		add_action( 'wp_ajax_p20link_search', array( $this, 'ajax_search' ) );
		add_action( 'wp_ajax_nopriv_p20link_search', array( $this, 'ajax_search' ) );
		add_action( 'wp_ajax_p20link_log_open', array( $this, 'ajax_log_open' ) );
		add_action( 'wp_ajax_nopriv_p20link_log_open', array( $this, 'ajax_log_open' ) );
		add_action( 'wp_ajax_p20link_log_app', array( $this, 'ajax_log_app' ) );
		add_action( 'wp_ajax_nopriv_p20link_log_app', array( $this, 'ajax_log_app' ) );
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_create_tables' ) );
		add_action( 'admin_post_p20link_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_p20link_delete_cache_row', array( $this, 'handle_delete_cache_row' ) );
		add_action( 'admin_post_p20link_clear_cache', array( $this, 'handle_clear_cache' ) );
		add_action( 'shutdown', array( $this, 'run_queued_refresh' ) );
		$this->maybe_create_links_table();
	}

	/* ------------------------------------------------------------------ *
	 * Options / credentials
	 * ------------------------------------------------------------------ */

	private function opt( $name, $default = '' ) {
		return get_option( 'p20link_' . $name, $default );
	}

	private function credentials() {
		$key    = defined( 'P20LINK_API_KEY' ) ? (string) P20LINK_API_KEY : (string) $this->opt( 'api_key' );
		$secret = defined( 'P20LINK_API_SECRET' ) ? (string) P20LINK_API_SECRET : (string) $this->opt( 'api_secret' );
		return array( trim( $key ), trim( $secret ) );
	}

	private function has_credentials() {
		list( $key, $secret ) = $this->credentials();
		return '' !== $key && '' !== $secret;
	}

	/* ------------------------------------------------------------------ *
	 * Identifier guards
	 * ------------------------------------------------------------------ */

	/** A show reference: podcast:guid (UUID-ish) or a numeric Podcast Index feed id. */
	private function guard_show( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^[A-Za-z0-9-]{1,64}$/', $value ) ? strtolower( $value ) : '';
	}

	/** Episode guids are arbitrary strings: strip control characters, cap the length. */
	private function guard_episode( $value ) {
		$value = preg_replace( '/[\x00-\x1F\x7F]/u', '', (string) $value );
		$value = trim( (string) $value );
		return ( '' !== $value && strlen( $value ) <= 512 ) ? $value : '';
	}

	private function is_feed_id( $show ) {
		return '' !== $show && ctype_digit( $show );
	}

	private function get_arg( $key ) {
		if ( ! isset( $_GET[ $key ] ) || is_array( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '';
		}
		$raw = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		return 'show' === $key ? $this->guard_show( $raw ) : $this->guard_episode( $raw );
	}

	/** The show/episode a request names: a known short link, else the query string. */
	private function request_arg( $key ) {
		if ( null !== $this->active_link ) {
			return 'show' === $key || 'episode' === $key ? $this->active_link[ $key ] : '';
		}
		return $this->get_arg( $key );
	}

	private static function encode_uri_component( $value ) {
		return strtr( rawurlencode( (string) $value ), array(
			'%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')',
		) );
	}

	/* ------------------------------------------------------------------ *
	 * Database
	 * ------------------------------------------------------------------ */

	private function cache_table() {
		global $wpdb;
		return $wpdb->prefix . 'p20link_cache';
	}

	private function log_table() {
		global $wpdb;
		return $wpdb->prefix . 'p20link_log';
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$cache   = $wpdb->prefix . 'p20link_cache';
		$log     = $wpdb->prefix . 'p20link_log';

		dbDelta( "CREATE TABLE {$cache} (
			lookup_hash char(32) NOT NULL,
			show_ref varchar(64) NOT NULL DEFAULT '',
			episode_guid varchar(512) NOT NULL DEFAULT '',
			feed_id bigint(20) unsigned NOT NULL DEFAULT 0,
			podcast_guid varchar(64) NOT NULL DEFAULT '',
			itunes_id bigint(20) unsigned NOT NULL DEFAULT 0,
			feed_url text NOT NULL,
			show_title text NOT NULL,
			author text NOT NULL,
			image_url text NOT NULL,
			pi_episode_id bigint(20) unsigned NOT NULL DEFAULT 0,
			episode_title text NOT NULL,
			episode_image text NOT NULL,
			description text NOT NULL,
			fountain_url varchar(512) NOT NULL DEFAULT '',
			fountain_date datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at datetime NOT NULL,
			PRIMARY KEY  (lookup_hash)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			logged_at datetime NOT NULL,
			show_title text NOT NULL,
			episode_title text NOT NULL,
			app varchar(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY logged_at (logged_at)
		) {$charset};" );

		update_option( 'p20link_table_version', self::TABLE_VERSION );
	}

	/** Activation hooks never fire on direct file overwrite, so check on admin load too. */
	public function maybe_create_tables() {
		if ( (int) get_option( 'p20link_table_version', 0 ) < self::TABLE_VERSION ) {
			self::create_tables();
		}
	}

	private function row_hash( $show, $episode ) {
		return md5( strtolower( $show ) . '|' . $episode );
	}

	private function cache_get_row( $hash ) {
		global $wpdb;
		if ( array_key_exists( $hash, $this->row_memo ) ) {
			return $this->row_memo[ $hash ];
		}
		$table = $this->cache_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE lookup_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->row_memo[ $hash ] = $row ? $row : false;
		return $this->row_memo[ $hash ];
	}

	private function cache_store( $show, $episode, $d ) {
		global $wpdb;
		$hash = $this->row_hash( $show, $episode );
		// REPLACE overwrites the whole row: carry the derived Fountain URL
		// across so a metadata refresh never drops it.
		$prev   = $this->cache_get_row( $hash );
		$f_url  = ( $prev && isset( $prev->fountain_url ) ) ? (string) $prev->fountain_url : '';
		$f_date = ( $prev && isset( $prev->fountain_date ) && '' !== $prev->fountain_date ) ? (string) $prev->fountain_date : '1970-01-01 00:00:00';
		// A show row carries the show's blurb, an episode row the episode's
		// (the "Show details" panel prints whichever one this row holds).
		$desc   = isset( $d['description'] ) ? (string) $d['description'] : '';
		$wpdb->replace(
			$this->cache_table(),
			array(
				'lookup_hash'   => $hash,
				'show_ref'      => $show,
				'episode_guid'  => $episode,
				'feed_id'       => (int) $d['feed_id'],
				'podcast_guid'  => (string) $d['podcast_guid'],
				'itunes_id'     => (int) $d['itunes_id'],
				'feed_url'      => isset( $d['feed_url'] ) ? (string) $d['feed_url'] : '',
				'show_title'    => (string) $d['show_title'],
				'author'        => (string) $d['author'],
				'image_url'     => (string) $d['image'],
				'pi_episode_id' => (int) $d['pi_episode_id'],
				'episode_title' => (string) $d['episode_title'],
				'episode_image' => (string) $d['episode_image'],
				'description'   => $desc,
				'fountain_url'  => $f_url,
				'fountain_date' => $f_date,
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		unset( $this->row_memo[ $hash ] );
	}

	/** Remember a derived Fountain URL on its cache row (row must already exist). */
	private function cache_set_fountain_url( $hash, $url ) {
		global $wpdb;
		$url  = (string) $url;
		$when = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update(
			$this->cache_table(),
			array(
				'fountain_url'  => $url,
				'fountain_date' => $when,
			),
			array( 'lookup_hash' => $hash ),
			array( '%s', '%s' ),
			array( '%s' )
		);
		if ( isset( $this->row_memo[ $hash ] ) && is_object( $this->row_memo[ $hash ] ) ) {
			$this->row_memo[ $hash ]->fountain_url  = $url;
			$this->row_memo[ $hash ]->fountain_date = $when;
		}
	}

	private function refresh_interval() {
		$hours = (int) $this->opt( 'refresh_hours', self::REFRESH_DEFAULT );
		return max( 1, min( 720, $hours ) ) * HOUR_IN_SECONDS;
	}

	private function row_is_stale( $row ) {
		$ts = strtotime( $row->updated_at . ' UTC' );
		return ! $ts || ( time() - $ts ) > $this->refresh_interval();
	}

	/* ------------------------------------------------------------------ *
	 * Podcast Index API
	 * ------------------------------------------------------------------ */

	/** Auth headers per the Podcast Index docs: Authorization = sha1( key . secret . unixtime ). */
	private function api_headers( $time = null ) {
		list( $key, $secret ) = $this->credentials();
		$time                 = null === $time ? time() : (int) $time;
		return array(
			'User-Agent'    => 'P20LinkResolver/' . self::VERSION . ' (' . home_url() . ')',
			'X-Auth-Key'    => $key,
			'X-Auth-Date'   => (string) $time,
			'Authorization' => sha1( $key . $secret . $time ),
		);
	}

	private function api_get( $path, $query ) {
		if ( ! $this->has_credentials() ) {
			$this->last_status = 0;
			return null;
		}
		$url = add_query_arg( array_map( 'rawurlencode', $query ), self::PI_API . $path );

		// redirection => 0: never follow a remote redirect (SSRF hardening).
		$response = wp_remote_get( $url, array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => $this->api_headers(),
		) );

		if ( is_wp_error( $response ) ) {
			$this->last_status = 0;
			return null;
		}
		$this->last_status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $this->last_status ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			$this->last_status = 0; // An undecodable 200 proves nothing.
			return null;
		}
		return $body;
	}

	private function neg_ttl() {
		return ( 200 === $this->last_status || 404 === $this->last_status ) ? self::FAIL_TTL : self::SOFT_FAIL_TTL;
	}

	private function neg_key( $kind, $show, $episode = '' ) {
		return 'p20l_neg_' . self::NEG_SCHEMA . '_' . md5( $kind . '|' . $show . '|' . $episode );
	}

	/** Per-IP fixed-window counter on REMOTE_ADDR only (never a spoofable header). */
	private function is_rate_limited( $bucket, $max, $window ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'p20l_rl_' . md5( $bucket . '|' . $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, $window );
		return false;
	}

	/** False when this request must not make another upstream call. */
	private function may_call_upstream() {
		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return false;
		}
		return true;
	}

	private function fetch_show( $show ) {
		$body = $this->is_feed_id( $show )
			? $this->api_get( '/podcasts/byfeedid', array( 'id' => $show ) )
			: $this->api_get( '/podcasts/byguid', array( 'guid' => $show ) );

		if ( null === $body ) {
			return null;
		}
		$feed = isset( $body['feed'] ) && is_array( $body['feed'] ) ? $body['feed'] : array();
		if ( empty( $feed['id'] ) ) {
			return null; // 200 with an empty feed = definitive "unknown show".
		}
		$image = ! empty( $feed['artwork'] ) ? $feed['artwork'] : ( isset( $feed['image'] ) ? $feed['image'] : '' );

		return array(
			'feed_id'       => (int) $feed['id'],
			'podcast_guid'  => isset( $feed['podcastGuid'] ) ? (string) $feed['podcastGuid'] : '',
			'itunes_id'     => isset( $feed['itunesId'] ) ? (int) $feed['itunesId'] : 0,
			'feed_url'      => isset( $feed['url'] ) ? (string) $feed['url'] : '',
			'show_title'    => isset( $feed['title'] ) ? (string) $feed['title'] : '',
			'author'        => ! empty( $feed['author'] ) ? (string) $feed['author'] : ( isset( $feed['ownerName'] ) ? (string) $feed['ownerName'] : '' ),
			'image'         => (string) $image,
			// The feed's own blurb (RSS description) - what the "Show
			// details" toggle expands. Plain text more often than not, but
			// sometimes markup - never printed raw, see render_html().
			'description'   => isset( $feed['description'] ) ? (string) $feed['description'] : '',
			'pi_episode_id' => 0,
			'episode_title' => '',
			'episode_image' => '',
		);
	}

	private function fetch_episode( $feed_id, $episode_guid ) {
		$body = $this->api_get( '/episodes/byguid', array( 'guid' => $episode_guid, 'feedid' => (string) $feed_id ) );
		if ( null === $body ) {
			return null;
		}
		$ep = isset( $body['episode'] ) && is_array( $body['episode'] ) ? $body['episode'] : array();
		if ( empty( $ep['id'] ) ) {
			return null;
		}
		return array(
			'pi_episode_id' => (int) $ep['id'],
			'episode_title' => isset( $ep['title'] ) ? (string) $ep['title'] : '',
			'episode_image' => isset( $ep['image'] ) ? (string) $ep['image'] : '',
			// The item's own blurb: an episode page shows this, not the
			// feed's. An episode without one overwrites the feed's blurb
			// with '' on the merge in resolve_release(), so its page shows
			// no toggle at all - the music plugin behaves the same way.
			'description'   => isset( $ep['description'] ) ? (string) $ep['description'] : '',
		);
	}

	/* ------------------------------------------------------------------ *
	 * Fountain lookup API
	 * ------------------------------------------------------------------ */

	/**
	 * Fountain's public URL ids are opaque tokens, not Podcast Index ids:
	 * the platform-links guide's fountain.fm/show|episode/{PI id} patterns
	 * render Fountain's client-side 404 (verified live 2026-11-12), as do
	 * all numeric ids. Resolve guid -> Fountain id through Fountain's
	 * documented lookup endpoint (no key required), cached in transients:
	 * hits are remembered long (ids are permanent); definitive misses for
	 * 30 minutes, unreliable answers for 30 seconds (see fountain_ttl()).
	 *
	 * @param string $kind   'show' or 'episode'.
	 * @param string $guid   podcast:guid (show) or RSS item guid (episode).
	 * @param string $parent podcast:guid of the feed; required for episodes.
	 * @return string|null Fountain id; '' = definitive miss (Fountain doesn't
	 *                      have it); null = unreliable answer (soft failure or
	 *                      spent budget) - callers must never treat null as
	 *                      "Fountain doesn't have it".
	 */
	private function fountain_id( $kind, $guid, $parent = '' ) {
		$guid   = (string) $guid;
		$parent = (string) $parent;
		if ( ( 'show' !== $kind && 'episode' !== $kind ) || '' === $guid ) {
			return '';
		}
		if ( 'episode' === $kind && '' === $parent ) {
			return ''; // Item lookups require the parent feed guid.
		}
		$key = 'p20l_fnt_' . self::FOUNTAIN_SCHEMA . '_' . md5( $kind . '|' . $guid . '|' . $parent );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return '~' === $cached ? null : (string) $cached;
		}
		// Budget rejection happens before any HTTP and remembers nothing, so
		// the window - not the cache - is what limits a burst (same policy
		// as the Podcast Index resolves in resolve_release()).
		if ( ! $this->may_call_upstream() ) {
			return null;
		}
		$id = $this->fountain_lookup( $kind, $guid, $parent );
		if ( is_string( $id ) ) {
			set_transient( $key, $id, '' !== $id ? self::FOUNTAIN_HIT_TTL : $this->fountain_ttl() );
			return $id;
		}
		// Unreliable answer: remember briefly under a value outside the id
		// alphabet ('~' is not in [A-Za-z0-9_-]) so a soft miss can never be
		// read back as a definitive one and pin the fallback for a full
		// FOUNTAIN_FAIL_TTL instead of retrying in 30 s.
		set_transient( $key, '~', $this->fountain_ttl() );
		return null;
	}

	/**
	 * One POST to Fountain's public guid lookup. Returns the Fountain id,
	 * '' for a definitive miss (200 without a matching hit, 404), or null
	 * for an unreliable answer (transport error, 5xx, undecodable body) -
	 * mirroring api_get()'s contract so fountain_ttl() can apply a
	 * 30-minute / 30-second remembered-miss policy (shorter than neg_ttl()'s
	 * hour: one Fountain lookup is cheap to retry).
	 */
	private function fountain_lookup( $kind, $guid, $parent ) {
		$payload = array( 'id' => ( 'show' === $kind ? 'podcast:guid:' : 'podcast:item:guid:' ) . $guid );
		if ( 'episode' === $kind ) {
			$payload['parent'] = 'podcast:guid:' . $parent;
		}

		// redirection => 0: never follow a remote redirect (SSRF hardening).
		$response = wp_remote_post( self::FOUNTAIN_API . '/search/lookup', array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
				'User-Agent'   => 'P20LinkResolver/' . self::VERSION . ' (' . home_url() . ')',
			),
			'body'        => json_encode( $payload ),
		) );

		if ( is_wp_error( $response ) ) {
			$this->fountain_status = 0;
			return null;
		}
		$this->fountain_status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $this->fountain_status ) {
			return 404 === $this->fountain_status ? '' : null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['hits'] ) || ! is_array( $body['hits'] ) ) {
			$this->fountain_status = 0; // An undecodable 200 proves nothing.
			return null;
		}
		$want = 'show' === $kind ? 'SHOW' : 'EPISODE';
		foreach ( $body['hits'] as $hit ) {
			if ( ! is_array( $hit ) || ! isset( $hit['_id'], $hit['_type'] ) ) {
				continue;
			}
			if ( $want !== strtoupper( (string) $hit['_type'] ) ) {
				continue;
			}
			// The docs describe ContentIDs as "{type}:id:{id}"; the live
			// response has carried the bare id. Accept both, and refuse
			// anything outside Fountain's opaque id alphabet so a
			// surprising payload can never reach a URL.
			$id = preg_replace( '/^(show|episode):id:/', '', (string) $hit['_id'] );
			return preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $id ) ? $id : null;
		}
		return ''; // Readable hits without a match: Fountain doesn't know it (yet).
	}

	/** TTL for a remembered Fountain miss: definitive misses retry sooner than neg_ttl()'s. */
	private function fountain_ttl() {
		return ( 200 === $this->fountain_status || 404 === $this->fountain_status ) ? self::FOUNTAIN_FAIL_TTL : self::SOFT_FAIL_TTL;
	}

	/**
	 * Resolve a pasted Fountain share link (…/show/{id} or …/episode/{id})
	 * into the guids a resolver page needs.
	 *
	 * Returns null when $q is not a Fountain share link, array('ref' => …,
	 * 'episode' => …) when resolved, array() for a definitive miss and
	 * false for an unreliable answer - ajax_search() turns those into empty
	 * results and a 502 respectively.
	 */
	private function search_fountain_link( $q ) {
		$q = trim( (string) $q );
		if ( ! preg_match( '~^(?:https?://)?(?:www\.)?fountain\.fm/(show|episode)/([A-Za-z0-9_-]{1,64})(?:[/?#].*)?$~i', $q, $m ) ) {
			return null;
		}
		$kind  = strtolower( $m[1] );
		$id    = $m[2];
		$canon = 'https://fountain.fm/' . $kind . '/' . $id;

		// The derived URL is remembered on the cache row (fountain_url):
		// matching it recovers the guids with no upstream call at all.
		$row = $this->cache_row_by_fountain_url( $canon );
		if ( $row && ! empty( $row->show_ref ) ) {
			$ref = $this->guard_show( $row->show_ref );
			if ( '' !== $ref ) {
				$ep = ( 'episode' === $kind && ! empty( $row->episode_guid ) ) ? $this->guard_episode( $row->episode_guid ) : '';
				if ( 'show' === $kind || '' !== $ep ) {
					return array( 'ref' => $ref, 'episode' => $ep );
				}
			}
		}

		// Not cached: ask Fountain's content API for the guids behind the id.
		$key    = 'p20l_frv_' . self::FOUNTAIN_SCHEMA . '_' . md5( $kind . '|' . $id );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			if ( '~' === $cached ) {
				return false;
			}
			if ( '' === $cached ) {
				return array();
			}
			return is_array( $cached ) ? $cached : array();
		}
		$found = $this->fountain_reverse( $kind, $id );
		if ( is_array( $found ) ) {
			set_transient( $key, $found, self::FOUNTAIN_HIT_TTL );
			return $found;
		}
		if ( '' === $found ) {
			set_transient( $key, '', self::FOUNTAIN_FAIL_TTL );
			return array();
		}
		set_transient( $key, '~', self::SOFT_FAIL_TTL );
		return false;
	}

	/**
	 * One GET to Fountain's content endpoint ({type}:id:{fountain id}) -
	 * the reverse of fountain_id(). Returns array('ref' => podcast guid,
	 * 'episode' => episode guid or ''), '' for a definitive miss (404, or
	 * a readable hit without usable guids), or null for an unreliable
	 * answer (transport, 5xx, undecodable body).
	 */
	private function fountain_reverse( $kind, $fountain_id ) {
		// redirection => 0: never follow a remote redirect (SSRF hardening).
		$response = wp_remote_get( self::FOUNTAIN_API . '/content/' . $kind . ':id:' . $fountain_id, array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'P20LinkResolver/' . self::VERSION . ' (' . home_url() . ')',
			),
		) );

		if ( is_wp_error( $response ) ) {
			$this->fountain_status = 0;
			return null;
		}
		$this->fountain_status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $this->fountain_status ) {
			return 404 === $this->fountain_status ? '' : null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['hit'] ) || ! is_array( $body['hit'] ) ) {
			$this->fountain_status = 0; // An undecodable 200 proves nothing.
			return null;
		}
		$hit  = $body['hit'];
		$type = isset( $hit['_type'] ) ? strtoupper( (string) $hit['_type'] ) : '';
		$want = 'show' === $kind ? 'SHOW' : 'EPISODE';
		if ( $want !== $type ) {
			$this->fountain_status = 0;
			return null;
		}
		if ( 'show' === $kind ) {
			$ref = $this->guard_show( isset( $hit['_guid'] ) ? $hit['_guid'] : '' );
			return '' !== $ref ? array( 'ref' => $ref, 'episode' => '' ) : '';
		}
		$episode = $this->guard_episode( isset( $hit['_guid'] ) ? $hit['_guid'] : '' );
		$parent  = '';
		if ( isset( $body['parent'] ) && is_array( $body['parent'] ) ) {
			$parent = $this->guard_show( isset( $body['parent']['_guid'] ) ? $body['parent']['_guid'] : '' );
		}
		if ( '' === $parent && isset( $hit['links'] ) && is_array( $hit['links'] ) ) {
			foreach ( $hit['links'] as $link ) {
				if ( is_string( $link ) && 0 === strpos( $link, 'show:guid:' ) ) {
					$parent = $this->guard_show( substr( $link, 10 ) );
					if ( '' !== $parent ) {
						break;
					}
				}
			}
		}
		return ( '' !== $episode && '' !== $parent ) ? array( 'ref' => $parent, 'episode' => $episode ) : '';
	}

	/**
	 * Find a cache row by its remembered Fountain URL (reverse of the
	 * derived link). fountain_url is unindexed, but this only runs for a
	 * pasted Fountain link and the cache table is one row per
	 * show/episode, so the scan stays cheap.
	 */
	private function cache_row_by_fountain_url( $url ) {
		global $wpdb;
		$table = $this->cache_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE fountain_url = %s LIMIT 1", (string) $url ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Any recognised share link -> direct payload: Fountain first, then
	 * the other target apps' URL shapes (search_app_link()). Same contract
	 * as search_fountain_link() throughout: null / array() / false.
	 */
	private function search_direct_link( $q ) {
		$link = $this->search_fountain_link( $q );
		if ( null !== $link ) {
			return $link;
		}
		return $this->search_app_link( $q );
	}

	/**
	 * Resolve another target app's share URL (the README app table) into
	 * array('ref' => …, 'episode' => …). Show links carrying a
	 * podcast:guid or PI feed id resolve with no HTTP at all; the
	 * Apple-id keyed apps (Podfriend, Podcast Guru) need one PI
	 * byitunesid call; Podverse web ids need one reverse lookup on
	 * Podverse's own API (verified live 2026-11-18).
	 *
	 * Contract as search_fountain_link(): null when $q is not one of
	 * these URLs, array() for a definitive miss, false for unreliable.
	 */
	private function search_app_link( $q ) {
		$q = trim( (string) $q );
		if ( ! preg_match( '~^[A-Za-z][A-Za-z0-9+.\-]*://~', $q ) ) {
			$q = 'https://' . $q; // Bare domain pastes still parse.
		}
		$parts = parse_url( $q );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( preg_replace( '/^www\./i', '', (string) $parts['host'] ) );
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}

		switch ( $host ) {
			case 'curiocaster.com':
				// curiocaster.com/podcast/pi{PI feed id}
				if ( ! preg_match( '#^/podcast/pi(\d{1,12})/?$#', $path, $m ) ) {
					return null;
				}
				return array( 'ref' => $m[1], 'episode' => '' );

			case 'podcastindex.org':
				// podcastindex.org/podcast/{podcast:guid or PI feed id}
				if ( ! preg_match( '#^/podcast/([A-Za-z0-9\-]{1,64})/?$#', $path, $m ) ) {
					return null;
				}
				$ref = $this->guard_show( $m[1] );
				return '' !== $ref ? array( 'ref' => $ref, 'episode' => '' ) : array();

			case 'castamatic.com':
				// castamatic.com/guid/{podcast:guid}
				if ( ! preg_match( '#^/guid/([A-Za-z0-9\-]{1,64})/?$#', $path, $m ) ) {
					return null;
				}
				$ref = $this->guard_show( $m[1] );
				return '' !== $ref ? array( 'ref' => $ref, 'episode' => '' ) : array();

			case 'truefans.fm':
				// truefans.fm/{podcast:guid}
				if ( ! preg_match( '#^/([A-Za-z0-9\-]{1,64})/?$#', $path, $m ) ) {
					return null;
				}
				$ref = $this->guard_show( $m[1] );
				return '' !== $ref ? array( 'ref' => $ref, 'episode' => '' ) : array();

			case 'boostmebuddy.com':
				// www.boostmebuddy.com/?podcast={guid}[&episode={guid}]
				if ( '' !== $path && '/' !== $path ) {
					return null;
				}
				if ( ! array_key_exists( 'podcast', $query ) ) {
					return null;
				}
				$raw_podcast = is_scalar( $query['podcast'] ) ? (string) $query['podcast'] : '';
				$ref         = $this->guard_show( $raw_podcast );
				if ( '' === $ref ) {
					return array();
				}
				$raw_episode = ( isset( $query['episode'] ) && is_scalar( $query['episode'] ) ) ? (string) $query['episode'] : '';
				return array( 'ref' => $ref, 'episode' => '' !== $raw_episode ? $this->guard_episode( $raw_episode ) : '' );

			case 'podfriend.com':
				// podfriend.com/podcast/{PI feed id|podcast:guid}[/{episode
				// guid}] - the Apple-id route is 410 (live 2026-11-20), so
				// digits go to byfeedid first and only fall back to
				// byitunesid for legacy Apple-id pastes; a podcast:guid
				// pastes straight through; slug-canonical shares can't be
				// reversed offline.
				if ( ! preg_match( '~^/podcast/([A-Za-z0-9\-]{1,64})(?:/([^/?#]+))?/?$~', $path, $m ) ) {
					return null;
				}
				$ep   = isset( $m[2] ) && '' !== $m[2] ? $this->guard_episode( rawurldecode( $m[2] ) ) : '';
				$base = $m[1];
				if ( ctype_digit( $base ) ) {
					$ref = $this->feedid_ref( $base );
					if ( null === $ref ) {
						return false;
					}
					if ( '' === $ref ) {
						$ref = $this->apple_ref( $base ); // Legacy Apple-id paste.
					}
				} elseif ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $base ) ) {
					$ref = $this->guard_show( $base );
				} else {
					return null;
				}
				if ( null === $ref ) {
					return false;
				}
				return '' !== $ref ? array( 'ref' => $ref, 'episode' => $ep ) : array();

			case 'app.podcastguru.io':
				// app.podcastguru.io/podcast/{Apple id}
				if ( ! preg_match( '#^/podcast/(\d{1,12})/?$#', $path, $m ) ) {
					return null;
				}
				$ref = $this->apple_ref( $m[1] );
				if ( null === $ref ) {
					return false;
				}
				return '' !== $ref ? array( 'ref' => $ref, 'episode' => '' ) : array();

			case 'podverse.fm':
				// podverse.fm/podcast|episode/{Podverse web id} - reversed
				// through Podverse's own API (podverse_reverse_ref()).
				if ( preg_match( '#^/podcast/([A-Za-z0-9_\-]{1,64})/?$#', $path, $m ) ) {
					return $this->podverse_reverse_ref( 'podcast', $m[1] );
				}
				if ( preg_match( '#^/episode/([A-Za-z0-9_\-]{1,64})/?$#', $path, $m ) ) {
					return $this->podverse_reverse_ref( 'episode', $m[1] );
				}
				return null;

			case 'api.podverse.fm':
				// The show pattern our own links emit: PI feed id in the path.
				if ( ! preg_match( '#^/api/v1/podcast/podcastindex/(\d{1,12})/?$#', $path, $m ) ) {
					return null;
				}
				return array( 'ref' => $m[1], 'episode' => '' );
		}
		return null;
	}

	/**
	 * PI feed reference (podcast:guid, else feed id) from a byitunesid or
	 * byfeedid response body. '' = the API knows no such feed.
	 */
	private function ref_from_feed_body( $body ) {
		$feed = isset( $body['feed'] ) && is_array( $body['feed'] ) ? $body['feed'] : array();
		if ( empty( $feed['id'] ) ) {
			return '';
		}
		$ref = ! empty( $feed['podcastGuid'] ) ? $this->guard_show( $feed['podcastGuid'] ) : '';
		return '' !== $ref ? $ref : $this->guard_show( (string) (int) $feed['id'] );
	}

	/**
	 * Shared cache/read for the two PI id lookups (apple_ref, feedid_ref):
	 * '' = definitive miss, null = unreliable, remembered in p20l_{kind}_*
	 * transients keyed on the raw id.
	 */
	private function pi_id_ref( $kind, $path, $query, $id ) {
		$key    = 'p20l_' . $kind . '_' . self::DIRECT_SCHEMA . '_' . md5( $id );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return '~' === $cached ? null : (string) $cached;
		}
		$body = $this->api_get( $path, $query );
		if ( ! is_array( $body ) ) {
			// 404 is definitive; transport / 5xx / undecodable is not.
			$def = 404 === $this->last_status;
			set_transient( $key, $def ? '' : '~', $this->neg_ttl() );
			return $def ? '' : null;
		}
		$ref = $this->ref_from_feed_body( $body );
		set_transient( $key, $ref, '' !== $ref ? self::DIRECT_HIT_TTL : $this->neg_ttl() );
		return $ref;
	}

	/**
	 * PI feed reference for an Apple Podcasts id via podcasts/byitunesid.
	 * Returns the ref, '' for a definitive miss or null for an unreliable
	 * answer; remembered in p20l_aid_* transients.
	 */
	private function apple_ref( $apple_id ) {
		$apple_id = preg_replace( '/\D/', '', (string) $apple_id );
		if ( '' === $apple_id ) {
			return '';
		}
		return $this->pi_id_ref( 'aid', '/podcasts/byitunesid', array( 'id' => $apple_id ), $apple_id );
	}

	/**
	 * PI feed reference for a numeric PI feed id via podcasts/byfeedid -
	 * Podfriend's current show URL space (live 2026-11-20), so pasted
	 * Podfriend links (and our own) resolve without guessing whether the
	 * digits are an Apple id. Same contract as apple_ref(); remembered in
	 * p20l_fid_* transients.
	 */
	private function feedid_ref( $feed_id ) {
		$feed_id = preg_replace( '/\D/', '', (string) $feed_id );
		if ( '' === $feed_id || '0' === $feed_id ) {
			return '';
		}
		return $this->pi_id_ref( 'fid', '/podcasts/byfeedid', array( 'id' => $feed_id ), $feed_id );
	}

	/**
	 * One GET to Podverse's own API for the guids behind a podverse.fm
	 * share URL (verified live 2026-11-18): /podcast/{id} -> podcastGuid
	 * (or podcastIndexId), /episode/{id} -> RSS guid + the parent
	 * podcastGuid. Contract as search_fountain_link(); remembered in
	 * p20l_pvr_* transients. An episode that resolves but carries no
	 * usable guid degrades to its show rather than to nothing.
	 */
	private function podverse_reverse_ref( $kind, $pv_id ) {
		$key    = 'p20l_pvr_' . self::DIRECT_SCHEMA . '_' . md5( $kind . '|' . $pv_id );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			if ( '~' === $cached ) {
				return false;
			}
			if ( '' === $cached ) {
				return array();
			}
			return is_array( $cached ) ? $cached : array();
		}

		// redirection => 0: never follow a remote redirect (SSRF hardening).
		$response = wp_remote_get( self::PODVERSE_API . '/' . ( 'episode' === $kind ? 'episode' : 'podcast' ) . '/' . rawurlencode( $pv_id ), array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'P20LinkResolver/' . self::VERSION . ' (' . home_url() . ')',
			),
		) );

		if ( is_wp_error( $response ) ) {
			$this->podverse_status = 0;
			set_transient( $key, '~', self::SOFT_FAIL_TTL );
			return false;
		}
		$this->podverse_status = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $this->podverse_status ) { // Podverse doesn't know it.
			set_transient( $key, '', $this->podverse_ttl() );
			return array();
		}
		if ( 200 !== $this->podverse_status ) {
			set_transient( $key, '~', self::SOFT_FAIL_TTL );
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			$this->podverse_status = 0; // An undecodable 200 proves nothing.
			set_transient( $key, '~', self::SOFT_FAIL_TTL );
			return false;
		}

		// The show response is the podcast object itself; the episode
		// response nests it under 'podcast'.
		$parent = 'episode' === $kind
			? ( isset( $body['podcast'] ) && is_array( $body['podcast'] ) ? $body['podcast'] : array() )
			: $body;
		$ref    = ! empty( $parent['podcastGuid'] ) ? $this->guard_show( $parent['podcastGuid'] ) : '';
		if ( '' === $ref ) {
			$pid = isset( $parent['podcastIndexId'] ) ? trim( (string) $parent['podcastIndexId'] ) : '';
			if ( '' !== $pid && '0' !== $pid ) {
				$ref = $this->guard_show( $pid );
			}
		}
		if ( 'episode' === $kind ) {
			$ep = ! empty( $body['guid'] ) ? $this->guard_episode( $body['guid'] ) : '';
			if ( '' !== $ep && '' !== $ref ) {
				$found = array( 'ref' => $ref, 'episode' => $ep );
				set_transient( $key, $found, self::DIRECT_HIT_TTL );
				return $found;
			}
			if ( '' !== $ref ) { // Readable payload without a usable guid: open the show.
				$found = array( 'ref' => $ref, 'episode' => '' );
				set_transient( $key, $found, self::DIRECT_HIT_TTL );
				return $found;
			}
		} elseif ( '' !== $ref ) {
			$found = array( 'ref' => $ref, 'episode' => '' );
			set_transient( $key, $found, self::DIRECT_HIT_TTL );
			return $found;
		}
		// Readable payload but nothing usable: definitive, remember as a miss.
		set_transient( $key, '', self::PODVERSE_FAIL_TTL );
		return array();
	}

	/**
	 * Podverse episode URL: PI feed id + episode guid -> podverse.fm/episode/{id}
	 * through Podverse's public url-resolver (verified live 2026-11-16).
	 * Returns the URL, '' for a definitive miss (404), or null for an
	 * unreliable answer (transport, 5xx, undecodable body) or a spent
	 * resolve budget - mirroring fountain_id()'s contract and cache shape.
	 */
	private function podverse_episode_url( $feed_id, $episode_guid ) {
		$feed_id      = (int) $feed_id;
		$episode_guid = (string) $episode_guid;
		if ( $feed_id <= 0 || '' === $episode_guid ) {
			return '';
		}
		$key    = 'p20l_pve_' . md5( $feed_id . '|' . $episode_guid );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return '~' === $cached ? null : (string) $cached;
		}
		// Budget rejection happens before any HTTP and remembers nothing
		// (same policy as fountain_id() and resolve_release()).
		if ( ! $this->may_call_upstream() ) {
			return null;
		}
		$url = $this->podverse_lookup( $feed_id, $episode_guid );
		if ( is_string( $url ) ) {
			set_transient( $key, $url, '' !== $url ? self::PODVERSE_HIT_TTL : $this->podverse_ttl() );
			return $url;
		}
		// Unreliable answer: remember briefly under a value outside the
		// accepted URL shape so a soft miss can never be read back as a
		// definitive one ('https://' never starts with '~').
		set_transient( $key, '~', $this->podverse_ttl() );
		return null;
	}

	/**
	 * One GET to Podverse's url-resolver. Returns the full episode URL,
	 * '' for a definitive miss (404), or null for an unreliable answer
	 * (transport error, 5xx, undecodable 200). Only the exact guide
	 * shape https://podverse.fm/episode/{id} is accepted, so a
	 * surprising payload can never reach the rendered link.
	 */
	private function podverse_lookup( $feed_id, $episode_guid ) {
		$url = self::PODVERSE_API . '/url-resolver/episode?' . http_build_query(
			array(
				'podcastIndexId' => $feed_id,
				'episodeGuid'    => $episode_guid,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		// redirection => 0: never follow a remote redirect (SSRF hardening).
		$response = wp_remote_get( $url, array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'P20LinkResolver/' . self::VERSION . ' (' . home_url() . ')',
			),
		) );

		if ( is_wp_error( $response ) ) {
			$this->podverse_status = 0;
			return null;
		}
		$this->podverse_status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $this->podverse_status ) {
			return 404 === $this->podverse_status ? '' : null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['webUrl'] ) ) {
			$this->podverse_status = 0; // An undecodable 200 proves nothing.
			return null;
		}
		$found = (string) $body['webUrl'];
		if ( ! preg_match( '#^https://podverse\.fm/episode/[A-Za-z0-9_-]{1,128}$#', $found ) ) {
			$this->podverse_status = 0; // Not the guide's shape: refuse it.
			return null;
		}
		return $found;
	}

	/** TTL for a remembered Podverse miss: 404 is definitive, everything else retries in 30 s. */
	private function podverse_ttl() {
		return 404 === $this->podverse_status ? self::PODVERSE_FAIL_TTL : self::SOFT_FAIL_TTL;
	}

	/* ------------------------------------------------------------------ *
	 * Release resolution (cache-first)
	 * ------------------------------------------------------------------ */

	private function release_from_row( $row, $episode ) {
		return array(
			'show_ref'        => $row->show_ref,
			'feed_id'         => (int) $row->feed_id,
			'podcast_guid'    => $row->podcast_guid,
			'itunes_id'       => (int) $row->itunes_id,
			'feed_url'        => isset( $row->feed_url ) ? (string) $row->feed_url : '',
			'show_title'      => $row->show_title,
			'author'          => $row->author,
			'image'           => $row->image_url,
			'episode_guid'    => $row->episode_guid,
			'pi_episode_id'   => (int) $row->pi_episode_id,
			'episode_title'   => $row->episode_title,
			'episode_image'   => $row->episode_image,
			'description'     => isset( $row->description ) ? (string) $row->description : '',
			'episode_wanted'  => '' !== $episode,
			'episode_missing' => false,
		);
	}

	private function release_from_data( $show, $d, $episode, $missing ) {
		return array(
			'show_ref'        => $show,
			'feed_id'         => (int) $d['feed_id'],
			'podcast_guid'    => $d['podcast_guid'],
			'itunes_id'       => (int) $d['itunes_id'],
			'feed_url'        => isset( $d['feed_url'] ) ? (string) $d['feed_url'] : '',
			'show_title'      => $d['show_title'],
			'author'          => $d['author'],
			'image'           => $d['image'],
			'episode_guid'    => ( '' !== $episode && ! $missing ) ? $episode : '',
			'pi_episode_id'   => (int) $d['pi_episode_id'],
			'episode_title'   => $d['episode_title'],
			'episode_image'   => $d['episode_image'],
			'description'     => isset( $d['description'] ) ? (string) $d['description'] : '',
			'episode_wanted'  => '' !== $episode,
			'episode_missing' => $missing,
		);
	}

	private function row_to_data( $row ) {
		return array(
			'feed_id'       => (int) $row->feed_id,
			'podcast_guid'  => $row->podcast_guid,
			'itunes_id'     => (int) $row->itunes_id,
			'feed_url'      => isset( $row->feed_url ) ? (string) $row->feed_url : '',
			'show_title'    => $row->show_title,
			'author'        => $row->author,
			'image'         => $row->image_url,
			// The show row's blurb: the seed value of $data that the
			// episode fetch merges over in resolve_release().
			'description'   => isset( $row->description ) ? (string) $row->description : '',
			'pi_episode_id' => 0,
			'episode_title' => '',
			'episode_image' => '',
		);
	}

	/**
	 * Show (and optionally one episode) metadata. Returns the release array,
	 * or null when the show cannot be resolved. An unknown episode still
	 * returns the show, flagged episode_missing.
	 */
	private function resolve_release( $show, $episode ) {
		$row = $this->cache_get_row( $this->row_hash( $show, $episode ) );
		if ( $row ) {
			if ( $this->refresh_allowed && $this->row_is_stale( $row ) ) {
				$this->refresh_pending[ $row->lookup_hash ] = array( $show, $episode );
			}
			return $this->release_from_row( $row, $episode );
		}

		// Show level: a stored show row, else one upstream fetch.
		$base = '' !== $episode ? $this->cache_get_row( $this->row_hash( $show, '' ) ) : false;
		if ( $base ) {
			$data = $this->row_to_data( $base );
		} else {
			if ( get_transient( $this->neg_key( 'show', $show ) ) || ! $this->may_call_upstream() ) {
				return null;
			}
			$data = $this->fetch_show( $show );
			if ( ! $data ) {
				set_transient( $this->neg_key( 'show', $show ), 1, $this->neg_ttl() );
				return null;
			}
			$this->cache_store( $show, '', $data );
		}

		if ( '' === $episode ) {
			return $this->release_from_data( $show, $data, '', false );
		}

		// Episode level.
		if ( get_transient( $this->neg_key( 'episode', $show, $episode ) ) || ! $this->may_call_upstream() ) {
			return $this->release_from_data( $show, $data, $episode, true );
		}
		$ep = $this->fetch_episode( $data['feed_id'], $episode );
		if ( ! $ep ) {
			set_transient( $this->neg_key( 'episode', $show, $episode ), 1, $this->neg_ttl() );
			return $this->release_from_data( $show, $data, $episode, true );
		}
		$data = array_merge( $data, $ep );
		$this->cache_store( $show, $episode, $data );
		return $this->release_from_data( $show, $data, $episode, false );
	}

	/** Shutdown hook: refresh stale rows after the page has been sent. */
	public function run_queued_refresh() {
		if ( empty( $this->refresh_pending ) ) {
			return;
		}
		$this->resolve_budgeted = false;
		$pending                = $this->refresh_pending;
		$this->refresh_pending  = array();

		foreach ( $pending as list( $show, $episode ) ) {
			$data = $this->fetch_show( $show );
			if ( ! $data ) {
				continue; // Keep serving the old row.
			}
			if ( '' !== $episode ) {
				$ep = $this->fetch_episode( $data['feed_id'], $episode );
				if ( ! $ep ) {
					continue;
				}
				$data = array_merge( $data, $ep );
			}
			$this->cache_store( $show, $episode, $data );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Apps
	 * ------------------------------------------------------------------ */

	private function app_registry() {
		return array(
			'fountain'     => array( 'label' => 'Fountain', 'domain' => 'fountain.fm' ),
			'curiocaster'  => array( 'label' => 'CurioCaster', 'domain' => 'curiocaster.com' ),
			'podverse'     => array( 'label' => 'Podverse', 'domain' => 'podverse.fm' ),
			// Registry 'icon' is needed where /favicon.ico is missing, blocked or
			// refused cross-origin: Podfriend and Podcast Guru serve no favicon.ico
			// (and both send a Cross-Origin-Resource-Policy the browser enforces on
			// <img>), Podcast Index 403s every asset, TrueFans hotlink-blocks.
			'podfriend'    => array( 'label' => 'Podfriend', 'domain' => 'podfriend.com', 'icon' => 'https://icons.duckduckgo.com/ip3/podfriend.com.ico' ),
			'boostmebuddy' => array( 'label' => 'BoostMeBuddy', 'domain' => 'boostmebuddy.com', 'icon' => 'https://www.boostmebuddy.com/icons/buddy/favicon.svg' ),
			'castamatic'   => array( 'label' => 'Castamatic', 'domain' => 'castamatic.com' ),
			'truefans'     => array( 'label' => 'TrueFans', 'domain' => 'truefans.fm', 'icon' => 'https://icons.duckduckgo.com/ip3/truefans.fm.ico' ),
			'podcastindex' => array( 'label' => 'Podcast Index', 'domain' => 'podcastindex.org', 'icon' => 'https://icons.duckduckgo.com/ip3/podcastindex.org.ico' ),
			'podcastguru'  => array( 'label' => 'Podcast Guru', 'domain' => 'app.podcastguru.io', 'icon' => 'https://icons.duckduckgo.com/ip3/app.podcastguru.io.ico' ),
			// breez.link serves an HTML shell at /favicon.ico; the site's real
			// icon is the PNG its own <link rel="icon"> points at (200, no
			// Cross-Origin-Resource-Policy).
			'breez'        => array( 'label' => 'Breez', 'domain' => 'breez.link', 'icon' => 'https://breez.technology/oim/favicon-32x32.png' ),
		);
	}

	/**
	 * Run the Fountain degradation chain (episode -> show) for one release.
	 * Returns array( 'url', 'episode' ) for a real Fountain id, or null when
	 * no id can be produced (no guid, definitive miss, unreliable answer).
	 * The fountain.fm/discover last resort lives in app_link() so a stale
	 * derived URL can win over it.
	 */
	private function fountain_derive( $pguid, $has_ep, $ep_guid ) {
		if ( '' === $pguid ) {
			return null;
		}
		if ( $has_ep ) {
			$ep_f = $this->fountain_id( 'episode', $ep_guid, $pguid );
			if ( is_string( $ep_f ) && '' !== $ep_f ) {
				return array( 'url' => 'https://fountain.fm/episode/' . $ep_f, 'episode' => true );
			}
			// Definitive miss or unreliable answer: show next.
		}
		$show_f = $this->fountain_id( 'show', $pguid );
		if ( is_string( $show_f ) && '' !== $show_f ) {
			return array( 'url' => 'https://fountain.fm/show/' . $show_f, 'episode' => false );
		}
		return null;
	}

	/**
	 * URL for one app, or null when it cannot be built from what we know.
	 * 'episode' says whether the URL points at the episode (true) or at the
	 * show (false). Patterns: Podcast Index "podcast-platform-links", except
	 * Fountain (opaque ids, see fountain_id()) and BoostMeBuddy (the app's
	 * own guid query params). Fountain additionally serves a derived URL
	 * remembered on the cache row (see fountain_derive()).
	 */
	private function app_link( $slug, $r ) {
		$feed_id  = (int) $r['feed_id'];
		$ep_guid  = (string) $r['episode_guid'];
		$pguid    = (string) $r['podcast_guid'];
		$has_ep   = $r['episode_wanted'] && ! $r['episode_missing'] && '' !== $ep_guid;

		switch ( $slug ) {
			case 'fountain':
				// Opaque Fountain ids must be looked up from the guids
				// (see fountain_id()); the platform-links guide's numeric
				// patterns 404. Degradation chain (user decision
				// 2026-11-12): episode -> show -> fountain.fm/discover, so
				// the button always appears and never opens the wrong
				// episode; the UI note says what it opens instead.
				//
				// Derived URLs are remembered on the cache row for 30 days:
				// a fresh one is served with no Fountain call at all, a
				// stale one is re-derived, and when re-derivation cannot
				// produce a real id the stale URL is served silently rather
				// than degrading to discover.
				$hash   = $this->row_hash( $r['show_ref'], $has_ep ? $ep_guid : '' );
				$row    = $this->cache_get_row( $hash );
				$cached = ( $row && isset( $row->fountain_url ) ) ? (string) $row->fountain_url : '';
				$ts     = ( $row && isset( $row->fountain_date ) ) ? strtotime( $row->fountain_date . ' UTC' ) : 0;
				if ( $cached && $ts && ( time() - $ts ) < self::DERIVED_URL_TTL ) {
					return array(
						'url'     => $cached,
						'episode' => false !== strpos( $cached, 'fountain.fm/episode/' ),
					);
				}
				$link = $this->fountain_derive( $pguid, $has_ep, $ep_guid );
				if ( $link ) {
					$this->cache_set_fountain_url( $hash, $link['url'] );
					return $link;
				}
				if ( $cached ) {
					return array(
						'url'     => $cached,
						'episode' => false !== strpos( $cached, 'fountain.fm/episode/' ),
					);
				}
				return array( 'url' => 'https://fountain.fm/discover', 'episode' => false, 'note' => 'discover' );

			case 'curiocaster':
				// No episode pattern is documented for CurioCaster.
				return $feed_id > 0 ? array( 'url' => 'https://curiocaster.com/podcast/pi' . $feed_id, 'episode' => false ) : null;

			case 'podverse':
				if ( $feed_id <= 0 ) {
					return null;
				}
				// Episode links resolve the Podverse id from the PI feed id +
				// episode guid via Podverse's public url-resolver (live-verified
				// 2026-11-16); a miss or lookup failure degrades to the show.
				if ( $has_ep ) {
					$url = $this->podverse_episode_url( $feed_id, $ep_guid );
					if ( is_string( $url ) && '' !== $url ) {
						return array( 'url' => $url, 'episode' => true );
					}
				}
				return array( 'url' => 'https://api.podverse.fm/api/v1/podcast/podcastindex/' . $feed_id, 'episode' => false );

			case 'podfriend':
				// The guide's Apple-id route is dead (410, live 2026-11-20);
				// Podfriend's show pages key on the PI feed id (301 to the
				// slug-canonical) or the podcast:guid (200). Every
				// /podcast/{base}/{episode guid} form 404s, so an episode
				// request opens the show.
				if ( $feed_id > 0 ) {
					return array( 'url' => 'https://podfriend.com/podcast/' . $feed_id, 'episode' => false );
				}
				if ( '' !== $pguid ) {
					return array( 'url' => 'https://podfriend.com/podcast/' . rawurlencode( $pguid ), 'episode' => false );
				}
				return null;

			case 'boostmebuddy':
				// The app's own query-param pattern, keyed on the guids
				// (not in the platform-links guide; verified live 2026-11-12).
				if ( '' === $pguid ) {
					return null;
				}
				$url = 'https://www.boostmebuddy.com/?podcast=' . rawurlencode( $pguid );
				if ( $has_ep ) {
					$url .= '&episode=' . rawurlencode( $ep_guid );
				}
				return array( 'url' => $url, 'episode' => $has_ep );

			case 'castamatic':
				// Guide pattern (show podcast:guid); the episode URL needs a
				// Castamatic-internal id, so an episode request opens the show.
				return '' !== $pguid ? array( 'url' => 'https://castamatic.com/guid/' . rawurlencode( $pguid ), 'episode' => false ) : null;

			case 'truefans':
				// Guide pattern (show podcast:guid); the episode URL needs a
				// TrueFans-internal id, so an episode request opens the show.
				return '' !== $pguid ? array( 'url' => 'https://truefans.fm/' . rawurlencode( $pguid ), 'episode' => false ) : null;

			case 'podcastindex':
				// Guide pattern: the directory accepts either the podcast:guid
				// or the PI feed id; no episode permalink is documented, so an
				// episode request opens the show.
				if ( '' !== $pguid ) {
					return array( 'url' => 'https://podcastindex.org/podcast/' . rawurlencode( $pguid ), 'episode' => false );
				}
				return $feed_id > 0 ? array( 'url' => 'https://podcastindex.org/podcast/' . $feed_id, 'episode' => false ) : null;

			case 'podcastguru':
				// Guide pattern keyed on the Apple Podcasts id. Shows with
				// no Apple id (listed only in the Podcast Index) use the
				// site's other addressing: the show id is md5(feed URL)
				// (verified live 2026-11-20 - the bare hex route renders).
				// Episode URLs need Podcast Guru's internal ids, so an
				// episode request opens the show.
				$apple = (int) $r['itunes_id'];
				if ( $apple > 0 ) {
					return array( 'url' => 'https://app.podcastguru.io/podcast/' . $apple, 'episode' => false );
				}
				$feed_url = isset( $r['feed_url'] ) ? trim( (string) $r['feed_url'] ) : '';
				if ( '' !== $feed_url ) {
					return array( 'url' => 'https://app.podcastguru.io/podcast/' . md5( $feed_url ), 'episode' => false );
				}
				return null;

			case 'breez':
				// Guide pattern keyed on the feed URL: the show is
				// ?feedURL=..., an episode appends &episodeID={episode guid}.
				// Both need feedURL, so a row with no feed URL gets no button.
				$feed_url = isset( $r['feed_url'] ) ? trim( (string) $r['feed_url'] ) : '';
				if ( '' === $feed_url ) {
					return null;
				}
				$url = 'https://breez.link/p?feedURL=' . self::encode_uri_component( $feed_url );
				if ( $has_ep ) {
					$url .= '&episodeID=' . self::encode_uri_component( $ep_guid );
				}
				return array( 'url' => $url, 'episode' => $has_ep );
		}
		return null;
	}

	private function get_app_config( $slug ) {
		$all      = get_option( 'p20link_apps', array() );
		$defaults = array( 'enabled' => true, 'icon_url' => '', 'icon_bg' => '' );
		return isset( $all[ $slug ] ) && is_array( $all[ $slug ] ) ? wp_parse_args( $all[ $slug ], $defaults ) : $defaults;
	}

	private function is_app_enabled( $slug ) {
		return (bool) $this->get_app_config( $slug )['enabled'];
	}

	private function app_icon( $slug, $reg ) {
		$cfg = $this->get_app_config( $slug );
		if ( ! empty( $cfg['icon_url'] ) ) {
			return $cfg['icon_url'];
		}
		// Registry 'icon' overrides the generic favicon (apps without one).
		return ! empty( $reg['icon'] ) ? $reg['icon'] : 'https://' . $reg['domain'] . '/favicon.ico';
	}

	private function app_icon_bg( $slug ) {
		$cfg   = $this->get_app_config( $slug );
		$color = isset( $cfg['icon_bg'] ) ? (string) $cfg['icon_bg'] : '';
		return preg_match( '/^#([0-9a-fA-F]{3}){1,2}$/', $color ) ? strtolower( $color ) : '';
	}

	private static function sort_slugs_by_order( $slugs, $orders ) {
		$registry_order = array_flip( $slugs );
		$sorted         = $slugs;
		usort( $sorted, function ( $a, $b ) use ( $registry_order, $orders ) {
			$pa = isset( $orders[ $a ] ) ? (int) $orders[ $a ] : $registry_order[ $a ];
			$pb = isset( $orders[ $b ] ) ? (int) $orders[ $b ] : $registry_order[ $b ];
			return $pa === $pb ? $registry_order[ $a ] - $registry_order[ $b ] : $pa - $pb;
		} );
		return $sorted;
	}

	private function ordered_slugs() {
		$all    = get_option( 'p20link_apps', array() );
		$orders = array();
		foreach ( array_keys( $this->app_registry() ) as $slug ) {
			if ( isset( $all[ $slug ]['order'] ) && '' !== $all[ $slug ]['order'] ) {
				$orders[ $slug ] = $all[ $slug ]['order'];
			}
		}
		return self::sort_slugs_by_order( array_keys( $this->app_registry() ), $orders );
	}

	public function sanitize_apps_settings( $value ) {
		$slugs  = array_keys( $this->app_registry() );
		$orders = array();
		$clean  = array();
		foreach ( $slugs as $slug ) {
			$row = isset( $value[ $slug ] ) && is_array( $value[ $slug ] ) ? $value[ $slug ] : array();
			if ( isset( $row['order'] ) && '' !== $row['order'] ) {
				$orders[ $slug ] = $row['order'];
			}
			$icon_bg = '';
			if ( empty( $row['icon_bg_none'] ) && isset( $row['icon_bg'] ) ) {
				$color   = sanitize_hex_color( $row['icon_bg'] );
				$icon_bg = $color ? $color : '';
			}
			$clean[ $slug ] = array(
				'enabled'  => ! empty( $row['enabled'] ),
				'icon_url' => ! empty( $row['icon_url'] ) ? esc_url_raw( trim( $row['icon_url'] ) ) : '',
				'icon_bg'  => $icon_bg,
			);
		}
		foreach ( self::sort_slugs_by_order( $slugs, $orders ) as $position => $slug ) {
			$clean[ $slug ]['order'] = $position;
		}
		return $clean;
	}

	/* ------------------------------------------------------------------ *
	 * Short share links: /{page}/{code}/
	 * ------------------------------------------------------------------ */

	private function links_table() {
		global $wpdb;
		return $wpdb->prefix . 'p20link_links';
	}

	/** Creates the short-links table on first load after a file overwrite (activation hooks never fire). */
	private function maybe_create_links_table() {
		if ( self::LINKS_TABLE_VERSION === (int) get_option( 'p20link_links_table_version' ) ) {
			return;
		}
		global $wpdb;
		$table   = $this->links_table();
		$charset = $wpdb->get_charset_collate();

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code char(6) NOT NULL DEFAULT '',
			lookup_hash char(32) NOT NULL DEFAULT '',
			show_ref varchar(64) NOT NULL DEFAULT '',
			episode_guid varchar(512) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			last_hit_at datetime NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			UNIQUE KEY lookup_hash (lookup_hash)
		) {$charset};" );

		update_option( 'p20link_links_table_version', self::LINKS_TABLE_VERSION );
	}

	/** The row for a short code, or false. Memoized per request. */
	private function link_get_by_code( $code ) {
		global $wpdb;
		if ( array_key_exists( $code, $this->link_memo ) ) {
			return $this->link_memo[ $code ];
		}
		$table = $this->links_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT show_ref, episode_guid FROM {$table} WHERE code = %s", $code ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->link_memo[ $code ] = $row ? $row : false;
		return $this->link_memo[ $code ];
	}

	private function link_count_hit( $code ) {
		global $wpdb;
		$table = $this->links_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET hits = hits + 1, last_hit_at = %s WHERE code = %s", current_time( 'mysql' ), $code ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The short code for a show/episode pair, minting one if it has none. One
	 * code per link, forever: the pair's hash is unique, so concurrent first
	 * shares converge on a single row. Returns '' when none could be stored.
	 */
	private function link_mint( $show, $episode ) {
		global $wpdb;
		$table = $this->links_table();
		$hash  = $this->row_hash( $show, $episode );

		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT code FROM {$table} WHERE lookup_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing ) {
			return (string) $existing;
		}

		$alphabet = self::LINK_ALPHABET;
		$max      = strlen( $alphabet ) - 1;
		for ( $attempt = 0; $attempt < 8; $attempt++ ) {
			$code = '';
			for ( $i = 0; $i < 6; $i++ ) {
				$code .= $alphabet[ wp_rand( 0, $max ) ];
			}
			// INSERT IGNORE: a clash on the code (retry with another) or on the
			// hash (someone minted this link first) inserts nothing instead of erroring.
			$inserted = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"INSERT IGNORE INTO {$table} (code, lookup_hash, show_ref, episode_guid, created_at, hits) VALUES (%s, %s, %s, %s, %s, 0)",
				$code,
				$hash,
				strtolower( $show ),
				$episode,
				current_time( 'mysql' )
			) );
			if ( $inserted ) {
				return $code;
			}
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT code FROM {$table} WHERE lookup_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $existing ) {
				return (string) $existing;
			}
		}
		return '';
	}

	/**
	 * Serves /{page}/{code}/. Runs on parse_request, after WordPress matched
	 * the path (to a page that does not exist, so it would 404) and before it
	 * queries, so no rewrite rule or flush is needed and it works under any
	 * page slug.
	 *
	 * Only a path whose last segment is shaped like a code AND whose parent is
	 * a published page holding [p20link] is touched, and a real child page with
	 * that slug always wins. A known code makes the request the parent page
	 * with the code's show/episode; an unknown one makes it the parent page too
	 * - HTTP 200, the search UI and a "not found" notice, noindex.
	 */
	public function maybe_resolve_short_link( $wp ) {
		if ( is_admin() || ! is_object( $wp ) || empty( $wp->request ) ) {
			return;
		}
		$request = trim( (string) $wp->request, '/' );
		if ( false === strpos( $request, '/' ) ) {
			return;
		}
		$parts = explode( '/', $request );
		$code  = array_pop( $parts );
		if ( 1 !== preg_match( '/^[' . self::LINK_ALPHABET . ']{6}$/', $code ) ) {
			return;
		}

		$parent = get_page_by_path( implode( '/', $parts ) );
		if ( ! $parent || 'publish' !== $parent->post_status || ! has_shortcode( $parent->post_content, 'p20link' ) ) {
			return;
		}
		if ( get_page_by_path( $request ) ) {
			return;
		}

		$wp->query_vars = array( 'page_id' => (int) $parent->ID );

		$row = $this->link_get_by_code( $code );
		if ( ! $row ) {
			$this->link_not_found = true;
			return;
		}

		$this->active_link = array(
			'show'    => $row->show_ref,
			'episode' => $row->episode_guid,
			'code'    => $code,
			'url'     => trailingslashit( get_permalink( $parent ) ) . $code . '/',
		);
		$this->link_count_hit( $code );
	}

	/** WordPress would "correct" /{page}/{code}/ to the bare page URL, losing the code - leave it alone. */
	public function keep_short_link_url( $redirect_url ) {
		return ( null !== $this->active_link || $this->link_not_found ) ? false : $redirect_url;
	}

	/** An unknown code's page is a "not found" notice, not content to index. */
	public function robots_for_unknown_link( $robots ) {
		if ( $this->link_not_found ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'], $robots['max-image-preview'] );
		}
		return $robots;
	}

	/**
	 * AJAX behind the Share button: returns the short URL for the link on
	 * screen, minting its code on first use (only ever on a Share click). The
	 * ids must resolve to a real show (and episode) - so the table cannot be
	 * filled with junk - and the page must be a published page holding the
	 * shortcode. The client falls back to the long URL on any error.
	 */
	public function ajax_mint_link() {
		check_ajax_referer( 'p20link_mint', 'nonce' );

		if ( $this->is_rate_limited( 'mint', self::MINT_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( null, 429 );
		}
		// Short paths need pretty permalinks (/page/code/); plain ?page_id= sites keep the long URL.
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			wp_send_json_error( null, 400 );
		}

		$show    = isset( $_POST['show'] ) && ! is_array( $_POST['show'] ) ? $this->guard_show( sanitize_text_field( wp_unslash( $_POST['show'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$episode = isset( $_POST['episode'] ) && ! is_array( $_POST['episode'] ) ? $this->guard_episode( sanitize_text_field( wp_unslash( $_POST['episode'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$post_id = isset( $_POST['post'] ) ? absint( wp_unslash( $_POST['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$page    = $post_id ? get_post( $post_id ) : null;

		if ( '' === $show || ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || ! has_shortcode( $page->post_content, 'p20link' ) ) {
			wp_send_json_error( null, 400 );
		}
		if ( ! $this->has_credentials() ) {
			wp_send_json_error( null, 400 );
		}

		$this->resolve_budgeted = true;
		$release                = $this->resolve_release( $show, $episode );
		if ( ! $release || ( '' !== $episode && $release['episode_missing'] ) ) {
			wp_send_json_error( null, 404 );
		}

		$code = $this->link_mint( $show, $episode );
		if ( '' === $code ) {
			wp_send_json_error( null, 500 );
		}

		wp_send_json_success( array( 'url' => trailingslashit( get_permalink( $page ) ) . $code . '/' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Front end: shortcode
	 * ------------------------------------------------------------------ */

	public function render( $atts ) {
		$this->refresh_allowed  = true;
		$this->resolve_budgeted = true;

		$atts = shortcode_atts( array(
			'show'    => '',
			'episode' => '',
			'header'  => '',
		), $atts, 'p20link' );

		// Explicit attributes win over the query string.
		$from_url = false;
		$show     = $atts['show'] ? $this->guard_show( sanitize_text_field( $atts['show'] ) ) : '';
		if ( '' === $show ) {
			$show     = $this->request_arg( 'show' );
			$from_url = '' !== $show;
		}
		$episode = '';
		if ( '' !== $show ) {
			$episode = $atts['episode'] && ! $from_url
				? $this->guard_episode( sanitize_text_field( $atts['episode'] ) )
				: ( $from_url ? $this->request_arg( 'episode' ) : '' );
		}

		if ( ! $this->has_credentials() ) {
			$msg = current_user_can( 'manage_options' )
				? __( 'Podcast 2.0 Link: add your Podcast Index API key and secret under Settings > Podcast 2.0 Link.', 'p20-link' )
				: __( 'This link page is not available right now.', 'p20-link' );
			return '<p class="p20link-error">' . esc_html( $msg ) . '</p>';
		}

		if ( '' === $show ) {
			return $this->render_search_ui( $this->link_not_found ? __( "That link wasn't found. Search for the podcast below.", 'p20-link' ) : '' );
		}

		$release = $this->resolve_release( $show, $episode );
		if ( ! $release ) {
			return $this->render_search_ui( __( 'Podcast not found', 'p20-link' ) );
		}

		$links = array();
		foreach ( $this->ordered_slugs() as $slug ) {
			if ( ! $this->is_app_enabled( $slug ) ) {
				continue;
			}
			$link = $this->app_link( $slug, $release );
			if ( ! $link ) {
				continue;
			}
			$reg                = $this->app_registry()[ $slug ];
			$links[ $slug ]     = array(
				'url'      => $link['url'],
				'label'    => $reg['label'],
				'episode'  => $link['episode'],
				'icon_url' => $this->app_icon( $slug, $reg ),
				'note'     => isset( $link['note'] ) ? $link['note'] : '',
			);
		}

		// A short link shares itself; a ?show= request shares the long URL until the
		// Share button swaps in a minted short one (data-post); a hardcoded
		// [p20link show=...] placement shares the page.
		$share_url = $from_url ? $this->page_url( $show, $episode ) : (string) get_permalink();
		$mint_post = ( $from_url && null === $this->active_link ) ? (int) get_the_ID() : 0;

		return $this->render_html( $links, $release, $this->resolve_show_header( $atts['header'] ), $show, $episode, $share_url, $mint_post );
	}

	private function page_url( $show, $episode ) {
		// A short link is its own canonical: og:url and Share agree on /{page}/{code}/.
		if ( null !== $this->active_link ) {
			return $this->active_link['url'];
		}
		$args = array( 'show' => $show );
		if ( '' !== $episode ) {
			$args['episode'] = $episode;
		}
		$base = get_permalink();
		return $base ? add_query_arg( array_map( 'rawurlencode', $args ), $base ) : '';
	}

	private function resolve_show_header( $raw ) {
		$default = (bool) $this->opt( 'show_header', true );
		$raw     = strtolower( trim( (string) $raw ) );
		if ( in_array( $raw, array( 'true', '1', 'yes' ), true ) ) {
			return true;
		}
		if ( in_array( $raw, array( 'false', '0', 'no' ), true ) ) {
			return false;
		}
		return $default;
	}

	private function render_html( $links, $r, $show_header, $show, $episode, $share_url, $mint_post = 0 ) {
		$has_ep     = $r['episode_wanted'] && ! $r['episode_missing'] && '' !== $r['episode_title'];
		$title_line = $has_ep ? $r['episode_title'] : $r['show_title'];
		$sub_line   = $has_ep ? $r['show_title'] : $r['author'];
		$art        = $has_ep && $r['episode_image'] ? $r['episode_image'] : $r['image'];
		$heading    = $has_ep ? __( 'Listen to this episode:', 'p20-link' ) : __( 'Listen to this podcast:', 'p20-link' );
		$random     = (bool) $this->opt( 'random_app_order', false ) && count( $links ) > 1;

		ob_start();
		?>
		<div class="p20link" data-show="<?php echo esc_attr( $show ); ?>" data-episode="<?php echo esc_attr( $episode ); ?>">
			<?php if ( $show_header && ( $title_line || $art ) ) : ?>
				<div class="p20link-header">
					<div class="p20link-info">
						<?php if ( $title_line ) : ?>
							<h2 class="p20link-title"><?php echo esc_html( $title_line ); ?></h2>
						<?php endif; ?>
						<?php if ( $sub_line ) : ?>
							<p class="p20link-sub"><?php echo esc_html( $has_ep ? sprintf( /* translators: %s: podcast name. */ __( 'from %s', 'p20-link' ), $sub_line ) : sprintf( /* translators: %s: author name. */ __( 'by %s', 'p20-link' ), $sub_line ) ); ?></p>
						<?php endif; ?>
					</div>
					<?php if ( $art ) : ?>
						<img class="p20link-art" src="<?php echo esc_url( $art ); ?>" alt="<?php echo esc_attr( $title_line ); ?>" loading="lazy" />
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( $r['episode_wanted'] && $r['episode_missing'] ) : ?>
				<p class="p20link-notice"><?php esc_html_e( 'That episode is not in the Podcast Index yet, so these links open the show instead.', 'p20-link' ); ?></p>
			<?php endif; ?>

			<?php
			// The show's (or episode's) own description, hidden behind the
			// toggle button that sits beside Share. No description means no
			// button and no panel at all - there would be nothing to reveal.
			$details_text = isset( $r['description'] ) ? trim( (string) $r['description'] ) : '';
			$has_details  = '' !== $details_text;
			$details_id   = 'p20link-details-' . substr( md5( $show . '|' . $episode ), 0, 8 );
			?>
			<?php if ( $share_url || $has_details ) : ?>
				<p class="p20link-share">
					<?php if ( $share_url ) : ?>
						<button type="button" class="p20link-share-btn" data-url="<?php echo esc_url( $share_url ); ?>"<?php echo $mint_post ? ' data-post="' . esc_attr( (string) $mint_post ) . '"' : ''; ?>>
							<span aria-hidden="true">🔗</span>
							<span class="p20link-share-label"><?php esc_html_e( 'Share', 'p20-link' ); ?></span>
						</button>
					<?php endif; ?>
					<?php if ( $has_details ) : ?>
						<button
							type="button"
							class="p20link-details-btn"
							aria-expanded="false"
							aria-controls="<?php echo esc_attr( $details_id ); ?>"
							data-show="<?php esc_attr_e( 'Show details', 'p20-link' ); ?>"
							data-hide="<?php esc_attr_e( 'Hide details', 'p20-link' ); ?>"
						>
							<span class="p20link-details-label"><?php esc_html_e( 'Show details', 'p20-link' ); ?></span>
							<span class="p20link-details-arrow" aria-hidden="true"><svg viewBox="0 0 12 8" focusable="false"><path d="M1 1.5 L6 6.5 L11 1.5" /></svg></span>
						</button>
					<?php endif; ?>
				</p>
			<?php endif; ?>

			<?php if ( $has_details ) : ?>
				<div class="p20link-details" id="<?php echo esc_attr( $details_id ); ?>" hidden>
					<?php echo wp_kses( wpautop( $details_text ), self::DETAILS_ALLOWED_HTML ); ?>
				</div>
			<?php endif; ?>

			<p class="p20link-heading"><?php echo esc_html( $heading ); ?></p>
			<?php if ( empty( $links ) ) : ?>
				<p class="p20link-error"><?php esc_html_e( 'No podcast apps are available for this show.', 'p20-link' ); ?></p>
			<?php else : ?>
				<ul class="p20link-list"<?php echo $random ? ' data-p20-shuffle="1"' : ''; ?>>
					<?php foreach ( $links as $slug => $link ) : ?>
						<?php $bg = $this->app_icon_bg( $slug ); ?>
						<li class="p20link-item p20link-<?php echo esc_attr( $slug ); ?>" data-app="<?php echo esc_attr( $slug ); ?>">
							<a href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer">
								<img class="p20link-icon" src="<?php echo esc_url( $link['icon_url'] ); ?>" alt="" width="40" height="40" loading="lazy"<?php echo '' !== $bg ? ' style="background-color:' . esc_attr( $bg ) . '"' : ''; ?> />
								<span class="p20link-app-label"><?php echo esc_html( $link['label'] ); ?></span>
								<?php if ( $r['episode_wanted'] && ! $link['episode'] ) : ?>
									<span class="p20link-app-note"><?php echo esc_html( isset( $link['note'] ) && 'discover' === $link['note'] ? __( '(opens Fountain)', 'p20-link' ) : __( '(opens the show)', 'p20-link' ) ); ?></span>
								<?php endif; ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<p class="p20link-footer">
				<?php esc_html_e( 'Share a show with', 'p20-link' ); ?>
				<a href="https://phafe.com/podcastlink" target="_blank" rel="noopener noreferrer">PodcastLink</a>
			</p>
			<p class="p20link-footer">
				<?php esc_html_e( 'Powered by', 'p20-link' ); ?>
				<a href="https://podcastindex.org" target="_blank" rel="noopener noreferrer">Podcast Index</a>
			</p>
		</div>
		<?php
		return ob_get_clean();
	}

	private function render_search_ui( $message = '' ) {
		// data-post feeds the search pick's short-link mint: this page has
		// no Share button for the JS to read the page id from, and the mint
		// endpoint needs a published page holding the shortcode. 0 = no post
		// context, which the JS treats as "long URL only".
		ob_start();
		?>
		<div class="p20link-search" data-post="<?php echo esc_attr( (string) (int) get_the_ID() ); ?>">
			<h1 class="p20link-search-h1">PodcastLink</h1>
			<h2 class="p20link-search-title"><?php esc_html_e( 'Find a podcast', 'p20-link' ); ?></h2>
			<p class="p20link-search-subtitle"><?php esc_html_e( 'Search, pick a show (or one of its episodes) and get a link that opens it in Podcasting 2.0 apps.', 'p20-link' ); ?></p>
			<?php if ( $message ) : ?>
				<p class="p20link-error"><?php echo esc_html( $message ); ?></p>
			<?php endif; ?>
			<form class="p20link-search-row" role="search">
				<input type="search" class="p20link-search-input" placeholder="<?php esc_attr_e( 'Podcast name…', 'p20-link' ); ?>" maxlength="100" aria-label="<?php esc_attr_e( 'Search podcasts', 'p20-link' ); ?>" />
				<button type="submit" class="p20link-search-btn"><?php esc_html_e( 'Search', 'p20-link' ); ?></button>
			</form>
			<div class="p20link-search-status" aria-live="polite"></div>
			<button type="button" class="p20link-back" hidden></button>
			<ul class="p20link-results"></ul>
			<div class="p20link-pager" hidden>
				<button type="button" class="p20link-pager-btn p20link-pager-prev"></button>
				<span class="p20link-pager-label"></span>
				<button type="button" class="p20link-pager-btn p20link-pager-next"></button>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------ *
	 * Social previews (Open Graph / Twitter Card)
	 * ------------------------------------------------------------------ */

	/** True when this request should own the page's social tags. */
	private function wants_preview() {
		if ( 'on' !== $this->opt( 'social_preview', 'on' ) || ! is_singular() || ! $this->has_credentials() ) {
			return false;
		}
		$post = get_post();
		if ( ! $post || ! has_shortcode( $post->post_content, 'p20link' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Open a wp_head buffer when we are going to emit tags, so the theme's
	 * (or an SEO plugin's) competing og:/twitter: metas can be dropped before
	 * ours go out - scrapers that read the first og:description were getting
	 * a blank theme one (Telegram report, OUTSTANDING #11).
	 */
	public function og_buffer_start() {
		if ( ! $this->wants_preview() || '' === $this->request_arg( 'show' ) ) {
			return;
		}
		ob_start();
		$this->og_buffered  = true;
		$this->og_meta_html = '';
	}

	/**
	 * Close the buffer: strip every og:/twitter: meta the head accumulated,
	 * then print our own set AHEAD of everything else wp_head produced, so a
	 * scraper meets them before the theme's scripts and styles.
	 */
	public function og_buffer_end() {
		if ( ! $this->og_buffered ) {
			return;
		}
		$this->og_buffered = false;
		$html              = (string) ob_get_clean();
		$ours              = $this->og_meta_html;
		$this->og_meta_html = '';
		if ( '' === $ours ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput
			return;
		}
		$html = (string) preg_replace(
			'#<meta\b[^>]*\b(?:property|name)\s*=\s*["\'](?:og|twitter):[^"\']*["\'][^>]*>\s*#i',
			'',
			$html
		);
		echo $ours . $html; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** True on a link page: previews on, shortcode page, a show named by the request. */
	private function is_link_preview_request() {
		return $this->wants_preview() && '' !== $this->request_arg( 'show' );
	}

	/**
	 * Title, description, image and URL for this request's preview. A failed
	 * lookup still returns a generic set ('resolved' false), so a crawler never
	 * gets a link page with no preview at all.
	 */
	private function preview_fields() {
		$show    = $this->request_arg( 'show' );
		$post    = get_post();
		$episode = $this->request_arg( 'episode' );

		$this->resolve_budgeted = true;
		$r                      = $this->resolve_release( $show, $episode ); // Never queues a refresh (refresh_allowed is render-only).
		$url                    = $this->page_url( $show, $episode );

		if ( ! $r ) {
			$title = (string) get_the_title( $post );
			return array(
				'resolved' => false,
				'title'    => $title,
				'desc'     => __( 'Listen with your favorite podcast app.', 'p20-link' ),
				'image'    => $this->site_image_url(),
				'alt'      => '',
				'url'      => $url,
				'extra'    => array(),
			);
		}
		$has_ep = $r['episode_wanted'] && ! $r['episode_missing'] && '' !== $r['episode_title'];
		// An episode's title stands alone: the show moves into the description,
		// so the two never repeat each other.
		$title  = $has_ep ? $r['episode_title'] : $r['show_title'];
		$desc   = $this->preview_description( $r, $has_ep );
		$image  = $has_ep && $r['episode_image'] ? $r['episode_image'] : $r['image'];
		$alt    = $image ? sprintf( /* translators: %s: show or episode title. */ __( 'Artwork for %s', 'p20-link' ), $title ) : '';
		$extra  = array();

		$cards = $image ? $this->maybe_compose_cards( array(
			'label'  => (string) get_the_title( $post ),
			'title'  => (string) $title,
			'artist' => $has_ep ? '' : (string) $r['author'],
			'from'   => __( 'from', 'p20-link' ),
			'album'  => $has_ep ? (string) $r['show_title'] : '',
			'cta'    => __( 'Listen with your favorite podcast app.', 'p20-link' ),
			'url'    => preg_replace( '#^https?://#i', '', untrailingslashit( (string) get_permalink( $post ) ) ),
		), $image ) : null;
		if ( $cards ) {
			$image = $cards['wide'];
			$extra = array(
				'width'  => P20_Link_Resolver_Card::WIDE_W,
				'height' => P20_Link_Resolver_Card::WIDE_H,
				'type'   => 'image/jpeg',
				'square' => $cards['square'],
			);
		}

		return array(
			'resolved' => true,
			'title'    => (string) $title,
			'desc'     => $desc,
			'image'    => (string) $image,
			'alt'      => $alt,
			'url'      => $url,
			'extra'    => $extra,
		);
	}

	/** The theme's logo, else the site icon, else nothing. */
	private function site_image_url() {
		$logo_id = get_theme_mod( 'custom_logo' );
		$logo    = $logo_id ? wp_get_attachment_image_url( $logo_id, 'full' ) : '';
		return $logo ? (string) $logo : (string) get_site_icon_url( 512 );
	}

	/**
	 * Buffers a link page so its canonical tag and <title> can be corrected
	 * whichever theme or SEO component printed them. The fields are worked out
	 * here, not inside the output handler: drawing a card uses output
	 * buffering, which PHP forbids in a handler.
	 */
	public function maybe_buffer_page() {
		if ( ! $this->is_link_preview_request() ) {
			return;
		}
		$this->preview = $this->preview_fields();
		ob_start( array( $this, 'rewrite_head' ) );
	}

	public function rewrite_head( $html ) {
		$end = stripos( $html, '</head>' );
		if ( null === $this->preview || false === $end ) {
			return $html;
		}
		$head = substr( $html, 0, $end );
		$rest = substr( $html, $end );

		// Callbacks, so a "$1" in a URL or title is never read as a backreference.
		$link = '<link rel="canonical" href="' . esc_url( $this->preview['url'] ) . '" />';
		$head = (string) preg_replace_callback(
			'#<link\b[^>]*\brel\s*=\s*["\']canonical["\'][^>]*>#i',
			function () use ( $link ) {
				return $link;
			},
			$head
		);
		if ( $this->preview['resolved'] ) {
			$title = '<title>' . esc_html( $this->preview['title'] ) . '</title>';
			$head  = (string) preg_replace_callback(
				'#<title\b[^>]*>.*?</title>#is',
				function () use ( $title ) {
					return $title;
				},
				$head,
				1
			);
		}
		return $head . $rest;
	}

	/** Core's canonical tag: the link's own URL, not the bare search page. */
	public function fix_canonical_url( $url ) {
		return null !== $this->preview && '' !== $this->preview['url'] ? $this->preview['url'] : $url;
	}

	/** Core echoes this value as it is, and titles come from the Podcast Index: escape here. */
	public function override_document_title( $title ) {
		return null !== $this->preview && $this->preview['resolved'] ? esc_html( $this->preview['title'] ) : $title;
	}

	public function output_social_preview_meta() {
		$this->og_meta_html = '';
		if ( ! $this->is_link_preview_request() ) {
			return;
		}
		$fields = null !== $this->preview ? $this->preview : $this->preview_fields();
		$title  = $fields['title'];
		$desc   = $fields['desc'];
		$image  = $fields['image'];
		$alt    = $fields['alt'];
		$url    = $fields['url'];
		$extra  = $fields['extra'];

		$meta = array(
			array( 'property', 'og:type', 'website' ),
			array( 'property', 'og:title', $title ),
			array( 'property', 'og:description', $desc ),
			array( 'property', 'og:url', $url ),
			array( 'property', 'og:site_name', get_bloginfo( 'name' ) ),
			array( 'name', 'twitter:card', $image ? 'summary_large_image' : 'summary' ),
			array( 'name', 'twitter:title', $title ),
			array( 'name', 'twitter:description', $desc ),
		);
		if ( $image ) {
			$meta[] = array( 'property', 'og:image', $image );
			if ( ! empty( $extra['width'] ) && ! empty( $extra['height'] ) ) {
				$meta[] = array( 'property', 'og:image:width', (string) (int) $extra['width'] );
				$meta[] = array( 'property', 'og:image:height', (string) (int) $extra['height'] );
			}
			if ( ! empty( $extra['type'] ) ) {
				$meta[] = array( 'property', 'og:image:type', $extra['type'] );
			}
			if ( $alt ) {
				$meta[] = array( 'property', 'og:image:alt', $alt );
			}
			if ( ! empty( $extra['square'] ) ) {
				$meta[] = array( 'property', 'og:image', $extra['square'] );
				$meta[] = array( 'property', 'og:image:width', (string) P20_Link_Resolver_Card::SQUARE_S );
				$meta[] = array( 'property', 'og:image:height', (string) P20_Link_Resolver_Card::SQUARE_S );
				$meta[] = array( 'property', 'og:image:type', 'image/jpeg' );
				if ( $alt ) {
					$meta[] = array( 'property', 'og:image:alt', $alt );
				}
			}
			$meta[] = array( 'name', 'twitter:image', $image );
			if ( $alt ) {
				$meta[] = array( 'name', 'twitter:image:alt', $alt );
			}
		}
		$html = '';
		foreach ( $meta as $m ) {
			$value = in_array( $m[1], array( 'og:url', 'og:image', 'twitter:image' ), true ) ? esc_url( $m[2] ) : esc_attr( $m[2] );
			$html .= sprintf( "<meta %s=\"%s\" content=\"%s\" />\n", esc_attr( $m[0] ), esc_attr( $m[1] ), $value ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		$this->og_meta_html = $html;
		if ( ! $this->og_buffered ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/**
	 * The social-preview description for a resolved release:
	 *   show:    "{show} by {author}. Listen with your favorite podcast app."
	 *   episode: "{episode} from {show}. Listen with your favorite podcast app."
	 * Pieces the Podcast Index did not supply are dropped rather than left as
	 * gaps, so a show with no author still reads as a sentence.
	 */
	private function preview_description( $r, $has_ep ) {
		$cta = __( 'Listen with your favorite podcast app.', 'p20-link' );
		if ( $has_ep ) {
			$lead = $r['show_title']
				/* translators: 1: episode title, 2: podcast name */
				? sprintf( __( '%1$s from %2$s', 'p20-link' ), $r['episode_title'], $r['show_title'] )
				: $r['episode_title'];
		} else {
			$lead = $r['author']
				/* translators: 1: podcast name, 2: author */
				? sprintf( __( '%1$s by %2$s', 'p20-link' ), $r['show_title'], $r['author'] )
				: $r['show_title'];
		}
		return $lead . '. ' . $cta;
	}

	/**
	 * Composed link-preview cards: returns array( 'wide' => url, 'square' => url )
	 * for the 1200x630 and 1200x1200 JPEGs of this link, drawing and caching
	 * them on first use, or null when the plain artwork should be used instead
	 * (feature off, no GD/FreeType, a character the embedded font lacks, over
	 * budget, or any failure).
	 *
	 * Cards are content-addressed - the file name is a hash of everything on
	 * the card - so an unchanged link is a pair of is_file() checks and a
	 * changed one simply draws a new pair. A per-IP budget and a one-hour
	 * failure memory keep a crawler or visitor from forcing repeated work.
	 */
	private function maybe_compose_cards( $spec, $art_url ) {
		$memo = &$this->card_memo;

		if ( ! get_option( 'p20link_card_enabled', true ) || 'on' !== $this->opt( 'social_preview', 'on' ) ) {
			return null;
		}
		if ( ! P20_Link_Resolver_Card::available() || ! preg_match( '#^https?://#i', $art_url ) ) {
			return null;
		}
		foreach ( array( 'label', 'title', 'artist', 'from', 'album', 'cta', 'url' ) as $key ) {
			$spec[ $key ] = $this->card_text( $spec[ $key ] );
			if ( ! P20_Link_Resolver_Card::text_supported( $spec[ $key ] ) ) {
				return null;
			}
		}

		$hash = sha1( P20_Link_Resolver_Card::CARD_SCHEMA . "\n" . $art_url . "\n" . implode( "\n", array( $spec['label'], $spec['title'], $spec['artist'], $spec['from'], $spec['album'], $spec['cta'], $spec['url'] ) ) );
		if ( array_key_exists( $hash, $memo ) ) {
			return $memo[ $hash ];
		}
		$memo[ $hash ] = null;

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}
		$root = trailingslashit( $uploads['basedir'] ) . 'p20-link-resolver';
		$dir  = $root . '/cards';
		$wide = $dir . '/' . $hash . '-wide.jpg';
		$sq   = $dir . '/' . $hash . '-square.jpg';
		$base = trailingslashit( set_url_scheme( $uploads['baseurl'] ) ) . 'p20-link-resolver/cards/' . $hash;
		$urls = array(
			'wide'   => $base . '-wide.jpg',
			'square' => $base . '-square.jpg',
		);

		if ( is_file( $wide ) && is_file( $sq ) ) {
			$memo[ $hash ] = $urls;
			return $urls;
		}

		$fail_key = 'p20l_card_fail_' . $hash;
		if ( false !== get_transient( $fail_key ) ) {
			return null;
		}
		// Over budget: nothing remembered, so a retry draws once the window frees.
		if ( $this->is_rate_limited( 'card', self::CARD_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		if ( ! $this->build_cards( $art_url, $spec, $root, $dir, $wide, $sq ) ) {
			set_transient( $fail_key, 1, HOUR_IN_SECONDS );
			return null;
		}

		$memo[ $hash ] = $urls;
		return $urls;
	}

	/**
	 * Card text without emoji and other pictographs, which the embedded font
	 * lacks. Letters it lacks (Cyrillic, CJK) stay, and still mean no card.
	 */
	private function card_text( $text ) {
		if ( P20_Link_Resolver_Card::text_supported( $text ) ) {
			return (string) $text;
		}
		$clean = preg_replace( '/(?![\x{2122}])[\p{So}\x{200D}\x{20E3}\x{FE0E}\x{FE0F}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]/u', '', (string) $text );
		return trim( (string) preg_replace( '/\s{2,}/u', ' ', (string) $clean ) );
	}

	/**
	 * Downloads the artwork (public hosts only via wp_safe_remote_get, no
	 * redirect followed beyond 3, 8 s, 10 MB, real image types only, bounded
	 * pixel count) and draws both cards, each written atomically. True only
	 * when both exist.
	 */
	private function build_cards( $art_url, $spec, $root, $dir, $wide_file, $square_file ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! is_file( $root . '/index.php' ) ) {
			@file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		$response = wp_safe_remote_get( $art_url, array(
			'timeout'             => 8,
			'redirection'         => 3,
			'limit_response_size' => 10 * MB_IN_BYTES + 1, // One over, so a cut-off file is detected.
			'user-agent'          => 'P20-Link-Resolver/' . self::VERSION . '; ' . home_url(),
		) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$bytes = (string) wp_remote_retrieve_body( $response );
		if ( '' === $bytes || strlen( $bytes ) > 10 * MB_IN_BYTES ) {
			return false;
		}

		$info = @getimagesizefromstring( $bytes );
		if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP ), true ) ) {
			return false;
		}
		// Decoding allocates ~4 bytes per pixel, so bound the pixel count.
		if ( $info[0] < 32 || $info[1] < 32 || $info[0] > 6000 || $info[1] > 6000 || $info[0] * $info[1] > 16000000 ) {
			return false;
		}

		$cover = @imagecreatefromstring( $bytes );
		unset( $bytes, $response );
		if ( ! $cover ) {
			return false;
		}

		$fonts = array(
			'regular' => P20_Link_Resolver_Card::font_file( $root, 'regular' ),
			'bold'    => P20_Link_Resolver_Card::font_file( $root, 'bold' ),
		);
		if ( '' === $fonts['regular'] || '' === $fonts['bold'] ) {
			imagedestroy( $cover );
			return false;
		}

		$ok = true;
		foreach ( array( 'wide' => $wide_file, 'square' => $square_file ) as $layout => $file ) {
			$jpeg = P20_Link_Resolver_Card::render( $cover, $spec, $layout, $fonts );
			$tmp  = $file . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
			if ( '' === $jpeg || false === @file_put_contents( $tmp, $jpeg ) || ! @rename( $tmp, $file ) ) {
				@unlink( $tmp );
				$ok = false;
				break;
			}
		}
		imagedestroy( $cover );

		if ( $ok && 1 === wp_rand( 1, 20 ) ) {
			$this->prune_cards( $dir );
		}

		return $ok;
	}

	/** Deletes cards not drawn for 90 days (a changed show leaves its old pair behind). */
	private function prune_cards( $dir ) {
		$files = glob( $dir . '/*.jpg' );
		if ( ! is_array( $files ) ) {
			return;
		}
		$cutoff = time() - 90 * DAY_IN_SECONDS;
		foreach ( array_slice( $files, 0, 2000 ) as $file ) {
			if ( filemtime( $file ) < $cutoff ) {
				@unlink( $file );
			}
		}
	}

	/* ------------------------------------------------------------------ *
	 * AJAX: search relay
	 * ------------------------------------------------------------------ */

	public function ajax_search() {
		if ( ! check_ajax_referer( 'p20link_search', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'bad nonce' ), 403 );
		}
		if ( $this->is_rate_limited( 'search', self::SEARCH_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( array( 'message' => 'rate limited' ), 429 );
		}
		if ( ! $this->has_credentials() ) {
			wp_send_json_error( array( 'message' => 'not configured' ), 503 );
		}

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'shows';

		if ( 'episodes' === $type ) {
			$feed_id = isset( $_POST['feed'] ) ? preg_replace( '/\D/', '', wp_unslash( $_POST['feed'] ) ) : '';
			if ( '' === $feed_id || strlen( $feed_id ) > 12 ) {
				wp_send_json_error( array( 'message' => 'bad feed' ), 400 );
			}
			$ck  = 'p20l_s_' . self::SEARCH_CACHE_SCHEMA . '_ep_' . $feed_id;
			$out = get_transient( $ck );
			if ( false === $out ) {
				$body = $this->api_get( '/episodes/byfeedid', array( 'id' => $feed_id, 'max' => (string) self::EPISODES_MAX ) );
				if ( null === $body ) {
					wp_send_json_error( array( 'message' => 'upstream' ), 502 );
				}
				$out = array();
				foreach ( isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array() as $item ) {
					if ( empty( $item['guid'] ) ) {
						continue;
					}
					$out[] = array(
						'guid'  => (string) $item['guid'],
						'title' => isset( $item['title'] ) ? (string) $item['title'] : '',
						'date'  => ! empty( $item['datePublished'] ) ? wp_date( get_option( 'date_format' ), (int) $item['datePublished'] ) : '',
					);
				}
				set_transient( $ck, $out, self::SEARCH_CACHE_TTL );
			}
			wp_send_json_success( array( 'episodes' => $out ) );
		}

		$q = isset( $_POST['q'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['q'] ) ) ) : '';
		if ( '' === $q ) {
			wp_send_json_error( array( 'message' => 'bad query' ), 400 );
		}

		// A pasted share link (Fountain first, then the other target apps'
		// URL shapes) resolves to guids and jumps straight to that page.
		// Checked before the length cap so long share URLs (utm params
		// etc.) still work.
		$direct = $this->search_direct_link( $q );
		if ( null !== $direct ) {
			if ( false === $direct ) {
				wp_send_json_error( array( 'message' => 'upstream' ), 502 );
			}
			if ( array() === $direct ) {
				wp_send_json_success( array( 'shows' => array() ) );
			}
			wp_send_json_success( array( 'direct' => $direct ) );
		}

		if ( mb_strlen( $q ) > 100 ) {
			wp_send_json_error( array( 'message' => 'bad query' ), 400 );
		}
		$ck  = 'p20l_s_' . self::SEARCH_CACHE_SCHEMA . '_q_' . md5( strtolower( $q ) );
		$out = get_transient( $ck );
		if ( false === $out ) {
			$body = $this->api_get( '/search/byterm', array( 'q' => $q, 'max' => (string) self::SEARCH_MAX ) );
			if ( null === $body ) {
				wp_send_json_error( array( 'message' => 'upstream' ), 502 );
			}
			$out = array();
			foreach ( isset( $body['feeds'] ) && is_array( $body['feeds'] ) ? $body['feeds'] : array() as $feed ) {
				if ( empty( $feed['id'] ) || ! empty( $feed['dead'] ) ) {
					continue;
				}
				$ref = ! empty( $feed['podcastGuid'] ) ? $this->guard_show( $feed['podcastGuid'] ) : '';
				$out[] = array(
					'ref'    => '' !== $ref ? $ref : (string) (int) $feed['id'],
					'feed'   => (int) $feed['id'],
					'title'  => isset( $feed['title'] ) ? (string) $feed['title'] : '',
					'author' => isset( $feed['author'] ) ? (string) $feed['author'] : '',
				);
			}
			set_transient( $ck, $out, self::SEARCH_CACHE_TTL );
		}
		wp_send_json_success( array( 'shows' => $out ) );
	}

	/* ------------------------------------------------------------------ *
	 * AJAX: usage logging
	 * ------------------------------------------------------------------ */

	private function logging_enabled() {
		return (bool) $this->opt( 'log_enabled', true );
	}

	private function log_rate_max() {
		return max( 1, min( 600, (int) $this->opt( 'log_rate', 30 ) ) );
	}

	private function log_max_rows() {
		return max( 1000, min( 5000000, (int) $this->opt( 'log_max_rows', 100000 ) ) );
	}

	private function log_beacon_args() {
		if ( ! check_ajax_referer( 'p20link_log', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'bad nonce' ), 403 );
		}
		if ( $this->is_rate_limited( 'log', $this->log_rate_max(), MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( array( 'message' => 'rate limited' ), 429 );
		}
		if ( ! $this->logging_enabled() ) {
			wp_send_json_success();
		}
		$show    = isset( $_POST['show'] ) ? $this->guard_show( sanitize_text_field( wp_unslash( $_POST['show'] ) ) ) : '';
		$episode = isset( $_POST['episode'] ) ? $this->guard_episode( sanitize_text_field( wp_unslash( $_POST['episode'] ) ) ) : '';
		if ( '' === $show ) {
			wp_send_json_error( array( 'message' => 'bad show' ), 400 );
		}
		return array( $show, $episode );
	}

	public function ajax_log_open() {
		list( $show, $episode ) = $this->log_beacon_args();
		$this->resolve_budgeted = true;
		$r                      = $this->resolve_release( $show, $episode );
		if ( $r ) {
			$this->log_row( $r, '' );
		}
		wp_send_json_success();
	}

	public function ajax_log_app() {
		list( $show, $episode ) = $this->log_beacon_args();
		$app = isset( $_POST['app'] ) ? sanitize_key( wp_unslash( $_POST['app'] ) ) : '';
		if ( ! isset( $this->app_registry()[ $app ] ) ) {
			wp_send_json_error( array( 'message' => 'bad app' ), 400 );
		}
		$this->resolve_budgeted = true;
		$r                      = $this->resolve_release( $show, $episode );
		if ( $r ) {
			$this->log_row( $r, $app );
		}
		wp_send_json_success();
	}

	/** Only resolved titles are stored - never raw guids. */
	private function log_row( $r, $app ) {
		global $wpdb;
		$wpdb->insert(
			$this->log_table(),
			array(
				'logged_at'     => gmdate( 'Y-m-d H:i:s' ),
				'show_title'    => $r['show_title'],
				'episode_title' => ( $r['episode_wanted'] && ! $r['episode_missing'] ) ? $r['episode_title'] : '',
				'app'           => $app,
			),
			array( '%s', '%s', '%s', '%s' )
		);
		$this->prune_log();
	}

	/** Trim to the newest N rows, at most once an hour. */
	private function prune_log() {
		if ( get_transient( 'p20l_prune_gate' ) ) {
			return;
		}
		set_transient( 'p20l_prune_gate', 1, HOUR_IN_SECONDS );
		global $wpdb;
		$table  = $this->log_table();
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", $this->log_max_rows() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $cutoff ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", (int) $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/* ------------------------------------------------------------------ *
	 * Assets
	 * ------------------------------------------------------------------ */

	public function enqueue_assets() {
		wp_register_style( 'p20-link', false, array(), self::VERSION );
		wp_enqueue_style( 'p20-link' );
		wp_add_inline_style( 'p20-link', $this->inline_css() );

		wp_register_script( 'p20-link', false, array(), self::VERSION, true );
		wp_enqueue_script( 'p20-link' );
		wp_localize_script( 'p20-link', 'p20Link', array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'p20link_search' ),
			'logNonce' => wp_create_nonce( 'p20link_log' ),
			'mintNonce' => wp_create_nonce( 'p20link_mint' ),
			'perPage'  => 8,
			'i18n'     => array(
				'searching'   => __( 'Searching…', 'p20-link' ),
				'noResults'   => __( 'No results found.', 'p20-link' ),
				'error'       => __( 'Something went wrong - please try again.', 'p20-link' ),
				'copied'      => __( 'Link copied!', 'p20-link' ),
				'copyPrompt'  => __( 'Copy this link:', 'p20-link' ),
				'prev'        => __( '‹ Previous', 'p20-link' ),
				'next'        => __( 'Next ›', 'p20-link' ),
				'page'        => __( 'Page', 'p20-link' ),
				'loadingEps'  => __( 'Loading episodes…', 'p20-link' ),
				'wholeShow'   => __( 'Link to the whole show', 'p20-link' ),
				'pickHint'    => __( 'Or pick an episode:', 'p20-link' ),
				'back'        => __( '‹ Back to results', 'p20-link' ),
				'noEpisodes'  => __( 'No episodes found for this show.', 'p20-link' ),
			),
		) );
		wp_add_inline_script( 'p20-link', $this->inline_js() );
	}

	private function inline_css() {
		return '
			.p20link, .p20link-search { max-width: 480px; margin: 1.5em 0; }
			.p20link-header { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 1.2em; margin-bottom: 0.75em; }
			.p20link-info { flex: 1 1 220px; min-width: 0; }
			.p20link-title { font-weight: 700; font-size: 1.8em; line-height: 1.2; margin: 0 0 0.2em; }
			.p20link-sub { font-weight: 600; font-size: 1.05em; margin: 0; }
			.p20link-art { width: 200px; height: 200px; object-fit: cover; border-radius: 8px; flex: 0 0 200px; order: 2; }
			.p20link-notice { margin: 0 0 1em; padding: 0.6em 0.9em; border-left: 4px solid #dba617; background: #fcf9e8; }
			.p20link-share { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5em; margin: 0 0 1.1em; }
			.p20link-share-btn,
			.p20link-details-btn { display: inline-flex; align-items: center; gap: 0.4em; padding: 0.5em 0.9em; border: 1px solid #ddd; border-radius: 6px; background: #fafafa; cursor: pointer; font-size: 0.95em; }
			.p20link-share-btn:hover,
			.p20link-details-btn:hover { background-color: #f0f0f0; }
			/* The caret sits in the icon slot the Share button gives its
			   link glyph: a drawn chevron in a 1.25em box (the optical
			   size of that emoji) rather than a 0.8em text character. It
			   is stroked in a light blue-grey instead of the near-black
			   text colour of the button, so it reads as light as the
			   chain-link emoji to its left; that glyph takes its colour
			   from the emoji font of each visitor, which CSS cannot
			   read, so this is the matching CSS tone rather than a
			   sample of it. It points down while collapsed and is
			   rotated 180deg to point up while expanded - driven off
			   aria-expanded in CSS, so the arrow can never desync from
			   the label. */
			.p20link-details-arrow {
				display: inline-flex; align-items: center; justify-content: center;
				width: 1.25em; height: 1.25em; line-height: 1;
				transition: transform 0.15s ease-out;
			}
			.p20link-details-arrow svg { display: block; width: 100%; height: 100%; }
			.p20link-details-arrow path {
				fill: none; stroke: #6f8fb8; stroke-width: 2;
				stroke-linecap: round; stroke-linejoin: round;
			}
			.p20link-details-btn[aria-expanded="true"] .p20link-details-arrow {
				transform: rotate(180deg);
			}
			/* The toggle sits at the right edge of the card, directly
			   under the artwork (the right-hand element of the header
			   row); Share stays where it was, on the left. */
			.p20link-details-btn { margin-left: auto; }
			/* Pulled up under the bottom margin of the Share row, so the
			   two sit close together and the heading below keeps its
			   spacing whether or not a description is showing. */
			.p20link-details {
				margin: -0.7em 0 1.1em; padding: 0.75em 0.9em;
				background: #fafafa; border: 1px solid #eee; border-radius: 6px;
				font-size: 0.95em; line-height: 1.55;
			}
			.p20link-details[hidden] { display: none; }
			.p20link-details p { margin: 0 0 0.6em; }
			.p20link-details p:last-child { margin-bottom: 0; }
			.p20link-heading { font-weight: 600; margin-bottom: 0.75em; }
			.p20link-list, .p20link-results { list-style: none; margin: 0; padding: 0; }
			.p20link-item { margin-bottom: 0.5em; }
			.p20link-item a { display: flex; align-items: center; gap: 0.6em; padding: 0.75em 1em; border: 2px solid #ddd; border-radius: 6px; text-decoration: none; transition: background-color 0.15s ease; }
			.p20link-item a:hover { background-color: #f5f5f5; }
			.p20link-icon { width: 40px; height: 40px; flex: 0 0 40px; border-radius: 6px; }
			.p20link-app-note { color: #666; font-size: 0.85em; }
			.p20link-error { color: #a00; }
			.p20link-footer { margin-top: 1.25em; font-size: 0.85em; color: #444; }
			.p20link-footer + .p20link-footer { margin-top: 0.3em; }
			.p20link-footer a { color: inherit; text-decoration: underline; }
			.p20link-search-h1 { font-weight: 700; font-size: 2em; line-height: 1.2; margin: 0 0 0.25em; }
			.p20link-search-title { font-weight: 700; font-size: 1.8em; line-height: 1.2; margin: 0 0 0.2em; }
			.p20link-search-subtitle { color: #666; margin: 0 0 1.1em; }
			.p20link-search-row { display: flex; gap: 0.5em; margin-bottom: 1em; }
			.p20link-search-input { flex: 1 1 auto; padding: 0.65em 0.9em; border: 1px solid #ccc; border-radius: 6px; font-size: 1em; }
			.p20link-search-btn { flex: 0 0 auto; padding: 0.65em 1.2em; border: 1px solid #333; border-radius: 6px; background: #333; color: #fff; cursor: pointer; font-size: 1em; }
			.p20link-search-btn:hover { background: #111; }
			.p20link-search-status { color: #666; margin-bottom: 0.75em; }
			.p20link-back { margin: 0 0 0.75em; padding: 0.4em 0.8em; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; font: inherit; }
			.p20link-back[hidden] { display: none; }
			.p20link-result { margin-bottom: 0.5em; }
			.p20link-result button { display: block; width: 100%; text-align: left; padding: 0.7em 1em; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; font: inherit; }
			.p20link-result button:hover { background-color: #f5f5f5; }
			.p20link-result-hint { color: #666; font-weight: 600; margin: 0.9em 0 0.5em; list-style: none; }
			.p20link-result-title { font-weight: 600; }
			.p20link-result-sub { color: #666; font-size: 0.9em; }
			.p20link-pager { display: flex; align-items: center; gap: 0.6em; margin-top: 0.9em; }
			.p20link-pager[hidden] { display: none; }
			.p20link-pager-btn { padding: 0.45em 0.9em; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; font: inherit; font-size: 0.95em; }
			.p20link-pager-btn:disabled { opacity: 0.45; cursor: default; }
			.p20link-pager-label { color: #666; font-size: 0.9em; }
		';
	}

	private function inline_js() {
		return <<<'JS'
		(function () {
			var cfg = window.p20Link || {};
			var t = cfg.i18n || {};

			function post(data) {
				var body = new URLSearchParams();
				Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
				return fetch(cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true })
					.then(function (r) { return r.json(); });
			}

			function beacon(action, extra) {
				var d = { action: action, nonce: cfg.logNonce };
				Object.keys(extra).forEach(function (k) { d[k] = extra[k]; });
				try { post(d).catch(function () {}); } catch (e) {}
			}

			function el(tag, cls, text) {
				var n = document.createElement(tag);
				if (cls) { n.className = cls; }
				if (text) { n.textContent = text; }
				return n;
			}

			function ready(fn) {
				if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); }
			}

			ready(function () {
				// Share buttons: ask the server for the short link (minted on first
				// share), then share/copy it; any failure shares the long URL.
				document.querySelectorAll('.p20link-share-btn').forEach(function (btn) {
					btn.addEventListener('click', function () {
						var longUrl = btn.getAttribute('data-url');
						var label = btn.querySelector('.p20link-share-label');
						var old = label ? label.textContent : '';
						function done() { if (label) { label.textContent = t.copied; setTimeout(function () { label.textContent = old; }, 1800); } }
						function copy(url) {
							if (navigator.clipboard && navigator.clipboard.writeText) {
								navigator.clipboard.writeText(url).then(done, function () { window.prompt(t.copyPrompt, url); });
							} else { window.prompt(t.copyPrompt, url); }
						}
						function finish(url) {
							if (navigator.share) {
								navigator.share({ url: url }).catch(function (err) {
									// A dismissed share sheet is not an error; anything else
									// (e.g. the click's permission lapsing during the fetch) copies.
									if (!err || 'AbortError' !== err.name) { copy(url); }
								});
								return;
							}
							copy(url);
						}

						var cached = btn.getAttribute('data-short');
						if (cached) { finish(cached); return; }
						var box = btn.closest('.p20link');
						var post = btn.getAttribute('data-post');
						if (!box || !post || !cfg.mintNonce) { finish(longUrl); return; }

						var body = new FormData();
						body.append('action', 'p20link_mint_link');
						body.append('nonce', cfg.mintNonce);
						body.append('show', box.getAttribute('data-show') || '');
						body.append('episode', box.getAttribute('data-episode') || '');
						body.append('post', post);
						fetch(cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
							.then(function (r) { return r.json(); })
							.then(function (j) {
								if (j && j.success && j.data && j.data.url) {
									btn.setAttribute('data-short', j.data.url);
									finish(j.data.url);
								} else { finish(longUrl); }
							})
							.catch(function () { finish(longUrl); });
					});
				});

				// Details toggle: shows/hides the show's or episode's
				// description panel that sits above the app list, and flips
				// its own label (Show details <-> Hide details) and caret
				// (down <-> up) to match. The panel is rendered hidden;
				// aria-expanded tracks the state for screen readers.
				document.querySelectorAll('.p20link-details-btn').forEach(function (btn) {
					btn.addEventListener('click', function () {
						var panel = document.getElementById(btn.getAttribute('aria-controls'));
						if (!panel) { return; }

						var open = !panel.hasAttribute('hidden');
						if (open) { panel.setAttribute('hidden', ''); } else { panel.removeAttribute('hidden'); }
						btn.setAttribute('aria-expanded', open ? 'false' : 'true');

						var label = btn.querySelector('.p20link-details-label');
						if (label) { label.textContent = open ? btn.getAttribute('data-show') : btn.getAttribute('data-hide'); }

						// The caret needs no script here: aria-expanded (set
						// above) is what rotates the chevron in CSS, so it
						// always matches the label and the panel state.
					});
				});

				// Launch logging.
				document.querySelectorAll('.p20link').forEach(function (box) {
					box.querySelectorAll('.p20link-item a').forEach(function (a) {
						a.addEventListener('click', function () {
							var li = a.closest('.p20link-item');
							beacon('p20link_log_app', {
								app: li ? li.getAttribute('data-app') : '',
								show: box.getAttribute('data-show') || '',
								episode: box.getAttribute('data-episode') || ''
							});
						});
					});
				});

				// Optional random button order.
				document.querySelectorAll('[data-p20-shuffle="1"]').forEach(function (ul) {
					var items = Array.prototype.slice.call(ul.children);
					for (var j = items.length - 1; j > 0; j--) {
						var k = Math.floor(Math.random() * (j + 1));
						var tmp = items[j]; items[j] = items[k]; items[k] = tmp;
					}
					items.forEach(function (li) { ul.appendChild(li); });
				});

				// Search UI.
				document.querySelectorAll('.p20link-search').forEach(function (root) {
					var form = root.querySelector('.p20link-search-row');
					var input = root.querySelector('.p20link-search-input');
					var status = root.querySelector('.p20link-search-status');
					var list = root.querySelector('.p20link-results');
					var pager = root.querySelector('.p20link-pager');
					var prev = root.querySelector('.p20link-pager-prev');
					var next = root.querySelector('.p20link-pager-next');
					var plabel = root.querySelector('.p20link-pager-label');
					var back = root.querySelector('.p20link-back');
					var shows = [], page = 0, per = cfg.perPage || 8;

					prev.textContent = t.prev; next.textContent = t.next; back.textContent = t.back;

					function go(ref, episode) {
						var extra = { show: ref, episode: episode || '' };
						beacon('p20link_log_open', extra);
						var u = new URLSearchParams();
						u.set('show', ref);
						if (episode) { u.set('episode', episode); }
						var longUrl = window.location.pathname + '?' + u.toString();
						function leave(url) {
							// Give the beacon a moment to leave before navigating.
							setTimeout(function () { window.location.href = url; }, 150);
						}

						// Land on the short link the way the Share button does:
						// /{page}/{code}/ carries no query string at all, so an
						// episode guid that IS a url never has to travel in one
						// (and a WAF that 406s urls in query strings - phafe.com's
						// Mod_Security does - never sees one). Any failure of the
						// mint (no pretty permalinks, no page id, unknown episode,
						// rate limit, a blocked request) falls back to the long URL.
						var post = root.getAttribute('data-post');
						if (!post || '0' === post || !cfg.mintNonce) { leave(longUrl); return; }

						var body = new FormData();
						body.append('action', 'p20link_mint_link');
						body.append('nonce', cfg.mintNonce);
						body.append('show', ref);
						body.append('episode', episode || '');
						body.append('post', post);
						fetch(cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
							.then(function (r) { return r.json(); })
							.then(function (j) {
								leave(j && j.success && j.data && j.data.url ? j.data.url : longUrl);
							})
							.catch(function () { leave(longUrl); });
					}

					function renderShows() {
						list.innerHTML = '';
						back.hidden = true;
						var start = page * per, slice = shows.slice(start, start + per);
						slice.forEach(function (s) {
							var li = el('li', 'p20link-result');
							var b = el('button');
							b.type = 'button';
							b.appendChild(el('div', 'p20link-result-title', s.title));
							if (s.author) { b.appendChild(el('div', 'p20link-result-sub', s.author)); }
							b.addEventListener('click', function () { showEpisodes(s); });
							li.appendChild(b);
							list.appendChild(li);
						});
						var pages = Math.ceil(shows.length / per);
						pager.hidden = pages <= 1;
						prev.disabled = page === 0;
						next.disabled = page >= pages - 1;
						plabel.textContent = t.page + ' ' + (page + 1) + ' / ' + pages;
					}

					function showEpisodes(s) {
						pager.hidden = true;
						list.innerHTML = '';
						status.textContent = t.loadingEps;
						back.hidden = false;
						post({ action: 'p20link_search', nonce: cfg.nonce, type: 'episodes', feed: s.feed }).then(function (res) {
							status.textContent = '';
							var li = el('li', 'p20link-result');
							var b = el('button');
							b.type = 'button';
							b.appendChild(el('div', 'p20link-result-title', t.wholeShow));
							b.appendChild(el('div', 'p20link-result-sub', s.title));
							b.addEventListener('click', function () { go(s.ref, ''); });
							li.appendChild(b);
							list.appendChild(li);
							var eps = (res && res.success && res.data.episodes) || [];
							if (!eps.length) { status.textContent = t.noEpisodes; return; }
							list.appendChild(el('li', 'p20link-result-hint', t.pickHint));
							eps.forEach(function (e) {
								var li2 = el('li', 'p20link-result');
								var b2 = el('button');
								b2.type = 'button';
								b2.appendChild(el('div', 'p20link-result-title', e.title || e.guid));
								if (e.date) { b2.appendChild(el('div', 'p20link-result-sub', e.date)); }
								b2.addEventListener('click', function () { go(s.ref, e.guid); });
								li2.appendChild(b2);
								list.appendChild(li2);
							});
						}).catch(function () { status.textContent = t.error; });
					}

					back.addEventListener('click', function () { status.textContent = ''; renderShows(); });
					prev.addEventListener('click', function () { if (page > 0) { page--; renderShows(); } });
					next.addEventListener('click', function () { page++; renderShows(); });

					form.addEventListener('submit', function (ev) {
						ev.preventDefault();
						var q = input.value.trim();
						if (!q) { return; }
						status.textContent = t.searching;
						list.innerHTML = ''; pager.hidden = true; back.hidden = true;
						post({ action: 'p20link_search', nonce: cfg.nonce, type: 'shows', q: q }).then(function (res) {
							if (!res || !res.success) { status.textContent = t.error; return; }
							if (res.data.direct) { go(res.data.direct.ref, res.data.direct.episode || ''); return; }
							shows = res.data.shows || [];
							page = 0;
							status.textContent = shows.length ? '' : t.noResults;
							renderShows();
						}).catch(function () { status.textContent = t.error; });
					});
				});
			});
		})();
JS;
	}

	/* ------------------------------------------------------------------ *
	 * Admin
	 * ------------------------------------------------------------------ */

	public function register_settings_page() {
		add_options_page(
			__( 'Podcast 2.0 Link', 'p20-link' ),
			__( 'Podcast 2.0 Link', 'p20-link' ),
			'manage_options',
			'p20-link',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		$group = 'p20link_settings';
		register_setting( $group, 'p20link_api_key', array( 'sanitize_callback' => array( $this, 'sanitize_text_setting' ) ) );
		register_setting( $group, 'p20link_api_secret', array( 'sanitize_callback' => array( $this, 'sanitize_secret' ) ) );
		register_setting( $group, 'p20link_apps', array( 'sanitize_callback' => array( $this, 'sanitize_apps_settings' ) ) );
		register_setting( $group, 'p20link_show_header', array( 'sanitize_callback' => array( $this, 'sanitize_bool' ), 'default' => true ) );
		register_setting( $group, 'p20link_random_app_order', array( 'sanitize_callback' => array( $this, 'sanitize_bool' ), 'default' => false ) );
		register_setting( $group, 'p20link_social_preview', array( 'sanitize_callback' => array( $this, 'sanitize_social_mode' ), 'default' => 'on' ) );
		register_setting( $group, 'p20link_card_enabled', array( 'sanitize_callback' => array( $this, 'sanitize_bool' ), 'default' => true ) );
		register_setting( $group, 'p20link_refresh_hours', array( 'sanitize_callback' => array( $this, 'sanitize_refresh_hours' ), 'default' => self::REFRESH_DEFAULT ) );
		register_setting( $group, 'p20link_log_enabled', array( 'sanitize_callback' => array( $this, 'sanitize_bool' ), 'default' => true ) );
		register_setting( $group, 'p20link_log_rate', array( 'sanitize_callback' => array( $this, 'sanitize_log_rate' ), 'default' => 30 ) );
		register_setting( $group, 'p20link_log_max_rows', array( 'sanitize_callback' => array( $this, 'sanitize_log_max_rows' ), 'default' => 100000 ) );
	}

	public function sanitize_text_setting( $v ) {
		return sanitize_text_field( (string) $v );
	}

	/** A blank secret field keeps the stored secret instead of wiping it. */
	public function sanitize_secret( $v ) {
		$v = trim( sanitize_text_field( (string) $v ) );
		return '' === $v ? (string) get_option( 'p20link_api_secret', '' ) : $v;
	}

	public function sanitize_bool( $v ) {
		return $v ? 1 : 0;
	}

	public function sanitize_social_mode( $v ) {
		return 'off' === $v ? 'off' : 'on';
	}

	public function sanitize_refresh_hours( $v ) {
		return max( 1, min( 720, (int) $v ) );
	}

	public function sanitize_log_rate( $v ) {
		return max( 1, min( 600, (int) $v ) );
	}

	public function sanitize_log_max_rows( $v ) {
		return max( 1000, min( 5000000, (int) $v ) );
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = array(
			'settings' => __( 'Settings', 'p20-link' ),
			'log'      => __( 'View Log', 'p20-link' ),
			'reports'  => __( 'Reports', 'p20-link' ),
			'cache'    => __( 'Cache', 'p20-link' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Podcast 2.0 Link', 'p20-link' ) . ' <span class="description" style="font-size:14px;font-weight:400;">' . esc_html( self::VERSION ) . '</span></h1>';
		if ( isset( $_GET['p20msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['p20msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( add_query_arg( array( 'page' => 'p20-link', 'tab' => $slug ), admin_url( 'options-general.php' ) ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</h2>';
		switch ( $tab ) {
			case 'log':
				$this->render_log_tab();
				break;
			case 'reports':
				$this->render_reports_tab();
				break;
			case 'cache':
				$this->render_cache_tab();
				break;
			default:
				$this->render_settings_tab();
		}
		echo '</div>';
	}

	private function render_settings_tab() {
		list( $key, ) = $this->credentials();
		$const        = defined( 'P20LINK_API_KEY' ) || defined( 'P20LINK_API_SECRET' );
		$apps         = $this->app_registry();
		$order        = $this->ordered_slugs();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'p20link_settings' ); ?>

			<h2><?php esc_html_e( 'How to use', 'p20-link' ); ?></h2>
			<p><?php esc_html_e( 'Drop the shortcode on any page or post - either a plain search box, or one show / episode hardcoded by its guid:', 'p20-link' ); ?></p>
			<ul style="list-style:disc;padding-left:1.2em">
				<li><code>[p20link]</code> - <?php esc_html_e( 'a search box; visitors search, pick a show or episode and get a shareable link', 'p20-link' ); ?></li>
				<li><code>[p20link show="PODCAST_GUID"]</code> - <?php esc_html_e( 'links for one show: its podcast:guid from the feed, or its numeric Podcast Index feed id', 'p20-link' ); ?></li>
				<li><code>[p20link show="PODCAST_GUID" episode="EPISODE_GUID"]</code> - <?php esc_html_e( 'links for one episode: the episode guid from the same RSS feed', 'p20-link' ); ?></li>
			</ul>
			<p><em><?php esc_html_e( 'Guids come from the show\'s RSS feed (view its source); shortcode attributes beat ?show= / ?episode= in the page URL, and header="false" hides the show title and artwork.', 'p20-link' ); ?></em></p>

			<h2><?php esc_html_e( 'Podcast Index API', 'p20-link' ); ?></h2>
			<p><?php
			printf(
				/* translators: %s: link to the Podcast Index API signup page. */
				esc_html__( 'Free credentials from %s. Used for show/episode lookups and search.', 'p20-link' ),
				'<a href="https://api.podcastindex.org" target="_blank" rel="noopener noreferrer">api.podcastindex.org</a>'
			);
			?></p>
			<?php if ( $const ) : ?>
				<p><em><?php esc_html_e( 'Credentials are defined in wp-config.php (P20LINK_API_KEY / P20LINK_API_SECRET) and take priority over the fields below.', 'p20-link' ); ?></em></p>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="p20link_api_key"><?php esc_html_e( 'API key', 'p20-link' ); ?></label></th>
					<td><input type="text" id="p20link_api_key" name="p20link_api_key" class="regular-text" value="<?php echo esc_attr( (string) $this->opt( 'api_key' ) ); ?>" autocomplete="off" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="p20link_api_secret"><?php esc_html_e( 'API secret', 'p20-link' ); ?></label></th>
					<td>
						<input type="password" id="p20link_api_secret" name="p20link_api_secret" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo $this->opt( 'api_secret' ) ? esc_attr__( '(saved - leave blank to keep)', 'p20-link' ) : ''; ?>" />
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Apps', 'p20-link' ); ?></h2>
			<p><?php esc_html_e( 'Lower order numbers are listed first. Podfriend and Podcast Guru only appear for shows that have an Apple Podcasts id; Castamatic, TrueFans and Podcast Index need the podcast:guid (Podcast Index also accepts the feed id).', 'p20-link' ); ?></p>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr>
					<th><?php esc_html_e( 'App', 'p20-link' ); ?></th>
					<th><?php esc_html_e( 'Enabled', 'p20-link' ); ?></th>
					<th><?php esc_html_e( 'Order', 'p20-link' ); ?></th>
					<th><?php esc_html_e( 'Icon URL (blank = app favicon)', 'p20-link' ); ?></th>
					<th><?php esc_html_e( 'Icon background', 'p20-link' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $order as $position => $slug ) :
					$cfg = $this->get_app_config( $slug );
					$n   = 'p20link_apps[' . $slug . ']';
					?>
					<tr>
						<td><strong><?php echo esc_html( $apps[ $slug ]['label'] ); ?></strong><br /><small><?php echo esc_html( $apps[ $slug ]['domain'] ); ?></small></td>
						<td><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[enabled]" value="1" <?php checked( $cfg['enabled'] ); ?> /></td>
						<td><input type="number" min="0" max="99" style="width:4em" name="<?php echo esc_attr( $n ); ?>[order]" value="<?php echo esc_attr( (string) $position ); ?>" /></td>
						<td>
							<input type="url" class="regular-text" name="<?php echo esc_attr( $n ); ?>[icon_url]" value="<?php echo esc_attr( $cfg['icon_url'] ); ?>" />
							<?php
							$preview_bg = $this->app_icon_bg( $slug );
							?>
							<img class="p20link-icon-preview" src="<?php echo esc_url( $this->app_icon( $slug, $apps[ $slug ] ) ); ?>" alt="" width="24" height="24" style="vertical-align:middle;margin-left:6px;border:1px solid #ccd0d4;border-radius:4px;<?php echo '' !== $preview_bg ? 'background-color:' . esc_attr( $preview_bg ) . ';' : ''; ?>" onerror="this.style.display='none'" />
						</td>
						<td>
							<input type="color" name="<?php echo esc_attr( $n ); ?>[icon_bg]" value="<?php echo esc_attr( $this->app_icon_bg( $slug ) ? $this->app_icon_bg( $slug ) : '#ffffff' ); ?>" />
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[icon_bg_none]" value="1" <?php checked( '' === $this->app_icon_bg( $slug ) ); ?> /> <?php esc_html_e( 'None', 'p20-link' ); ?></label>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Display', 'p20-link' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Header', 'p20-link' ); ?></th>
					<td><label><input type="checkbox" name="p20link_show_header" value="1" <?php checked( (bool) $this->opt( 'show_header', true ) ); ?> /> <?php esc_html_e( 'Show title, author and artwork above the buttons (override per placement with header="false")', 'p20-link' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Button order', 'p20-link' ); ?></th>
					<td><label><input type="checkbox" name="p20link_random_app_order" value="1" <?php checked( (bool) $this->opt( 'random_app_order', false ) ); ?> /> <?php esc_html_e( 'Randomise the order on every page load', 'p20-link' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="p20link_social_preview"><?php esc_html_e( 'Social previews', 'p20-link' ); ?></label></th>
					<td>
						<select id="p20link_social_preview" name="p20link_social_preview">
							<option value="on" <?php selected( $this->opt( 'social_preview', 'on' ), 'on' ); ?>><?php esc_html_e( 'On (Open Graph / Twitter Card tags on link pages)', 'p20-link' ); ?></option>
							<option value="off" <?php selected( $this->opt( 'social_preview', 'on' ), 'off' ); ?>><?php esc_html_e( 'Off', 'p20-link' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'If an SEO plugin already outputs tags on the same page you may get two sets; turn this off in that case.', 'p20-link' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="p20link_card_enabled"><?php esc_html_e( 'Preview image', 'p20-link' ); ?></label></th>
					<td>
						<?php $card_value = get_option( 'p20link_card_enabled', true ) ? '1' : '0'; ?>
						<select id="p20link_card_enabled" name="p20link_card_enabled">
							<option value="1" <?php selected( $card_value, '1' ); ?>><?php esc_html_e( 'Composed card (artwork, title and show name)', 'p20-link' ); ?></option>
							<option value="0" <?php selected( $card_value, '0' ); ?>><?php esc_html_e( 'Plain artwork only', 'p20-link' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'The composed card is drawn once per link and saved under uploads/p20-link-resolver/cards. It needs PHP with GD and FreeType; titles in scripts the built-in font lacks (for example Cyrillic or CJK) fall back to the plain artwork. Only used when Social previews is on.', 'p20-link' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="p20link_refresh_hours"><?php esc_html_e( 'Podcast Index refresh', 'p20-link' ); ?></label></th>
					<td><input type="number" min="1" max="720" id="p20link_refresh_hours" name="p20link_refresh_hours" value="<?php echo esc_attr( (string) (int) $this->opt( 'refresh_hours', self::REFRESH_DEFAULT ) ); ?>" /> <?php esc_html_e( 'hours before cached metadata is refreshed in the background (1-720)', 'p20-link' ); ?></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Usage logging', 'p20-link' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Log usage', 'p20-link' ); ?></th>
					<td><label><input type="checkbox" name="p20link_log_enabled" value="1" <?php checked( $this->logging_enabled() ); ?> /> <?php esc_html_e( 'Record search picks and app-button clicks (titles only, never raw ids; page views are not logged)', 'p20-link' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="p20link_log_rate"><?php esc_html_e( 'Beacon rate limit', 'p20-link' ); ?></label></th>
					<td><input type="number" min="1" max="600" id="p20link_log_rate" name="p20link_log_rate" value="<?php echo esc_attr( (string) $this->log_rate_max() ); ?>" /> <?php esc_html_e( 'requests per minute per IP', 'p20-link' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="p20link_log_max_rows"><?php esc_html_e( 'Keep newest rows', 'p20-link' ); ?></label></th>
					<td><input type="number" min="1000" max="5000000" id="p20link_log_max_rows" name="p20link_log_max_rows" value="<?php echo esc_attr( (string) $this->log_max_rows() ); ?>" /></td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	private function render_log_tab() {
		global $wpdb;
		$table = $this->log_table();
		$rows  = $wpdb->get_results( "SELECT logged_at, show_title, episode_title, app FROM {$table} ORDER BY id DESC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<p><?php esc_html_e( 'Newest 200 rows. "Pick" = a visitor chose a result in the search box; otherwise the app that was launched.', 'p20-link' ); ?></p>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'When (UTC)', 'p20-link' ); ?></th><th><?php esc_html_e( 'Show', 'p20-link' ); ?></th><th><?php esc_html_e( 'Episode', 'p20-link' ); ?></th><th><?php esc_html_e( 'Event', 'p20-link' ); ?></th></tr></thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<tr><td colspan="4"><?php esc_html_e( 'Nothing logged yet.', 'p20-link' ); ?></td></tr>
			<?php else : foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row->logged_at ); ?></td>
					<td><?php echo esc_html( $row->show_title ); ?></td>
					<td><?php echo esc_html( $row->episode_title ); ?></td>
					<td><?php echo esc_html( '' === $row->app ? __( 'Pick', 'p20-link' ) : ( isset( $this->app_registry()[ $row->app ] ) ? $this->app_registry()[ $row->app ]['label'] : $row->app ) ); ?></td>
				</tr>
			<?php endforeach; endif; ?>
			</tbody>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em" onsubmit="return confirm('<?php echo esc_js( __( 'Delete every log row?', 'p20-link' ) ); ?>');">
			<input type="hidden" name="action" value="p20link_clear_log" />
			<?php wp_nonce_field( 'p20link_clear_log' ); ?>
			<?php submit_button( __( 'Clear log', 'p20-link' ), 'delete', 'submit', false ); ?>
		</form>
		<?php
	}

	private function render_reports_tab() {
		global $wpdb;
		$table  = $this->log_table();
		$ranges = array( '7' => __( 'Last 7 days', 'p20-link' ), '30' => __( 'Last 30 days', 'p20-link' ), '90' => __( 'Last 90 days', 'p20-link' ), 'all' => __( 'All time', 'p20-link' ) );
		$range  = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '30'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $ranges[ $range ] ) ) {
			$range = '30';
		}
		$since = 'all' === $range ? '1970-01-01 00:00:00' : gmdate( 'Y-m-d H:i:s', time() - ( (int) $range * DAY_IN_SECONDS ) );

		$by_show = $wpdb->get_results( $wpdb->prepare( "SELECT show_title, episode_title, COUNT(*) AS c FROM {$table} WHERE app = '' AND logged_at >= %s GROUP BY show_title, episode_title ORDER BY c DESC LIMIT 100", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_app  = $wpdb->get_results( $wpdb->prepare( "SELECT app, COUNT(*) AS c FROM {$table} WHERE app <> '' AND logged_at >= %s GROUP BY app ORDER BY c DESC", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<form method="get" style="margin:1em 0">
			<input type="hidden" name="page" value="p20-link" /><input type="hidden" name="tab" value="reports" />
			<select name="range" onchange="this.form.submit()">
				<?php foreach ( $ranges as $k => $label ) : ?>
					<option value="<?php echo esc_attr( (string) $k ); ?>" <?php selected( $range, (string) $k ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</form>
		<h2><?php esc_html_e( 'Picks by show / episode', 'p20-link' ); ?></h2>
		<table class="widefat striped" style="max-width:800px">
			<thead><tr><th><?php esc_html_e( 'Show', 'p20-link' ); ?></th><th><?php esc_html_e( 'Episode', 'p20-link' ); ?></th><th><?php esc_html_e( 'Count', 'p20-link' ); ?></th></tr></thead>
			<tbody>
			<?php if ( empty( $by_show ) ) : ?>
				<tr><td colspan="3"><?php esc_html_e( 'No data in this range.', 'p20-link' ); ?></td></tr>
			<?php else : foreach ( $by_show as $row ) : ?>
				<tr><td><?php echo esc_html( $row->show_title ); ?></td><td><?php echo esc_html( $row->episode_title ); ?></td><td><?php echo esc_html( (string) $row->c ); ?></td></tr>
			<?php endforeach; endif; ?>
			</tbody>
		</table>
		<h2><?php esc_html_e( 'Launches by app', 'p20-link' ); ?></h2>
		<table class="widefat striped" style="max-width:400px">
			<thead><tr><th><?php esc_html_e( 'App', 'p20-link' ); ?></th><th><?php esc_html_e( 'Count', 'p20-link' ); ?></th></tr></thead>
			<tbody>
			<?php if ( empty( $by_app ) ) : ?>
				<tr><td colspan="2"><?php esc_html_e( 'No data in this range.', 'p20-link' ); ?></td></tr>
			<?php else : foreach ( $by_app as $row ) : ?>
				<tr><td><?php echo esc_html( isset( $this->app_registry()[ $row->app ] ) ? $this->app_registry()[ $row->app ]['label'] : $row->app ); ?></td><td><?php echo esc_html( (string) $row->c ); ?></td></tr>
			<?php endforeach; endif; ?>
			</tbody>
		</table>
		<?php
	}

	private function render_cache_tab() {
		global $wpdb;
		$table = $this->cache_table();
		$rows  = $wpdb->get_results( "SELECT lookup_hash, show_title, episode_title, feed_id, itunes_id, pi_episode_id, updated_at FROM {$table} ORDER BY updated_at DESC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<p><?php esc_html_e( 'Cached Podcast Index metadata (newest 200). Deleting a row just forces a fresh lookup on its next view.', 'p20-link' ); ?></p>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Show', 'p20-link' ); ?></th><th><?php esc_html_e( 'Episode', 'p20-link' ); ?></th>
				<th><?php esc_html_e( 'Feed id', 'p20-link' ); ?></th><th><?php esc_html_e( 'Apple id', 'p20-link' ); ?></th><th><?php esc_html_e( 'Episode id', 'p20-link' ); ?></th>
				<th><?php esc_html_e( 'Fetched (UTC)', 'p20-link' ); ?></th><th></th>
			</tr></thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'Cache is empty.', 'p20-link' ); ?></td></tr>
			<?php else : foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row->show_title ); ?></td>
					<td><?php echo esc_html( $row->episode_title ); ?></td>
					<td><?php echo esc_html( (string) $row->feed_id ); ?></td>
					<td><?php echo $row->itunes_id ? esc_html( (string) $row->itunes_id ) : '&ndash;'; ?></td>
					<td><?php echo $row->pi_episode_id ? esc_html( (string) $row->pi_episode_id ) : '&ndash;'; ?></td>
					<td><?php echo esc_html( $row->updated_at ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="p20link_delete_cache_row" />
							<input type="hidden" name="hash" value="<?php echo esc_attr( $row->lookup_hash ); ?>" />
							<?php wp_nonce_field( 'p20link_delete_cache_row' ); ?>
							<button class="button button-small"><?php esc_html_e( 'Delete', 'p20-link' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; endif; ?>
			</tbody>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em" onsubmit="return confirm('<?php echo esc_js( __( 'Clear the whole cache?', 'p20-link' ) ); ?>');">
			<input type="hidden" name="action" value="p20link_clear_cache" />
			<?php wp_nonce_field( 'p20link_clear_cache' ); ?>
			<?php submit_button( __( 'Clear cache', 'p20-link' ), 'delete', 'submit', false ); ?>
		</form>
		<?php
	}

	private function admin_redirect( $tab, $msg ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'p20-link', 'tab' => $tab, 'p20msg' => rawurlencode( $msg ) ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	private function admin_guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'p20-link' ), 403 );
		}
		check_admin_referer( $action );
	}

	public function handle_clear_log() {
		$this->admin_guard( 'p20link_clear_log' );
		global $wpdb;
		$table = $this->log_table();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->admin_redirect( 'log', __( 'Log cleared.', 'p20-link' ) );
	}

	public function handle_delete_cache_row() {
		$this->admin_guard( 'p20link_delete_cache_row' );
		global $wpdb;
		$hash = isset( $_POST['hash'] ) ? sanitize_text_field( wp_unslash( $_POST['hash'] ) ) : '';
		if ( preg_match( '/^[0-9a-f]{32}$/', $hash ) ) {
			$wpdb->delete( $this->cache_table(), array( 'lookup_hash' => $hash ), array( '%s' ) );
		}
		$this->admin_redirect( 'cache', __( 'Row deleted.', 'p20-link' ) );
	}

	public function handle_clear_cache() {
		$this->admin_guard( 'p20link_clear_cache' );
		global $wpdb;
		$table = $this->cache_table();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->admin_redirect( 'cache', __( 'Cache cleared.', 'p20-link' ) );
	}
}

/**
 * Draws the composed link-preview cards : a 1200x630 wide card
 * (cover left, title/byline/show/call-to-action/address right) and a
 * 1200x1200 square variant (cover on top, text below), as JPEG bytes (about
 * 120-150 KB; PNG of the blurred art ran 300-440 KB, over what some messaging
 * apps will fetch for a preview).
 *
 * Pure GD - no WordPress calls - so it can be exercised on its own. The
 * caller (P20_Link_Resolver::maybe_compose_cards()) owns fetching
 * the cover, the upload directory, caching, budgets and failure memory.
 *
 * Text is drawn with an embedded, subset copy of the Inter typeface (below)
 * written to a file on first use, because GD can only draw text from a font
 * FILE and this plugin is a single file that cannot rely on a download. The
 * subset holds Basic Latin, Latin-1, Latin Extended-A and common punctuation
 * only: text_supported() reports whether every character is covered, and the
 * caller falls back to the plain cover image when it is not, rather than
 * ever drawing empty "missing glyph" boxes.
 *
 * Inter font software:
 * Copyright 2016-2023 The Inter Project Authors (https://github.com/rsms/inter)
 * Licensed under the SIL Open Font License, Version 1.1 (OFL-1.1), reproduced
 * in full at the end of this class. The embedded files are an unmodified-outline
 * subset (glyphs removed only) and use the original family name, which the
 * license does not reserve.
 */
class P20_Link_Resolver_Card {

	/** Bump to regenerate every cached card (layout or wording change). */
	const CARD_SCHEMA = 1;

	const WIDE_W   = 1200;
	const WIDE_H   = 630;
	const SQUARE_S = 1200;

	/**
	 * Whether this PHP's GD can draw the cards at all (FreeType text plus a
	 * JPEG encoder and an image decoder).
	 */
	public static function available() {
		return function_exists( 'imagecreatetruecolor' )
			&& function_exists( 'imagettftext' )
			&& function_exists( 'imagettfbbox' )
			&& function_exists( 'imagecreatefromstring' )
			&& function_exists( 'imagejpeg' );
	}

	/**
	 * True when every character of $text is in the embedded font subset.
	 */
	public static function text_supported( $text ) {
		return 1 === preg_match( '/^[\x{20}-\x{7E}\x{A0}-\x{17F}\x{2010}-\x{2015}\x{2018}-\x{201E}\x{2022}\x{2026}\x{20AC}\x{2122}]*$/u', (string) $text );
	}

	/**
	 * Path of the embedded font for $weight ('regular' or 'bold') inside
	 * $dir, writing it first when missing or the wrong size. Empty string
	 * when it cannot be written.
	 */
	public static function font_file( $dir, $weight ) {
		$weight = 'bold' === $weight ? 'bold' : 'regular';
		$path   = rtrim( $dir, '/\\' ) . '/inter-' . $weight . '-sub1.otf';
		$data   = base64_decode( preg_replace( '/\s+/', '', 'bold' === $weight ? self::font_bold_b64() : self::font_regular_b64() ) );

		if ( ! is_file( $path ) || filesize( $path ) !== strlen( $data ) ) {
			$tmp = $path . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
			if ( false === @file_put_contents( $tmp, $data ) ) {
				return '';
			}
			if ( ! @rename( $tmp, $path ) ) {
				@unlink( $tmp );
				return is_file( $path ) ? $path : '';
			}
		}

		return $path;
	}

	/**
	 * Renders one card.
	 *
	 * @param resource|GdImage $cover  Decoded cover art.
	 * @param array            $spec   label, title, artist, album (may be ''), cta, url.
	 * @param string           $layout 'wide' or 'square'.
	 * @param array            $fonts  'regular' and 'bold' font file paths.
	 * @return string JPEG bytes, or '' on failure.
	 */
	public static function render( $cover, $spec, $layout, $fonts ) {
		$src_w = imagesx( $cover );
		$src_h = imagesy( $cover );
		if ( $src_w < 1 || $src_h < 1 ) {
			return '';
		}

		$square = ( 'square' === $layout );
		$w      = $square ? self::SQUARE_S : self::WIDE_W;
		$h      = $square ? self::SQUARE_S : self::WIDE_H;

		$im = imagecreatetruecolor( $w, $h );
		if ( ! $im ) {
			return '';
		}
		imagealphablending( $im, true );
		imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 255, 255, 255 ) );

		$ink    = imagecolorallocate( $im, 25, 28, 31 );
		$body   = imagecolorallocate( $im, 70, 76, 82 );
		$muted  = imagecolorallocate( $im, 110, 118, 125 );
		$rule   = imagecolorallocate( $im, 208, 213, 217 );
		$reg    = $fonts['regular'];
		$bold   = $fonts['bold'];
		$native = min( $src_w, $src_h );

		// Art panel. Large covers fill the wide card's full height; small
		// ones are NOT blown up to full size (that just shows pixels): they
		// sit at most 2.5x on a blurred, darkened copy of themselves.
		if ( $square ) {
			$panel_w = $w;
			$panel_h = 700;
			$max_side = 620;
		} else {
			$panel_w = 630;
			$panel_h = 630;
			$max_side = 630;
		}

		if ( ! $square && $native >= 500 ) {
			self::paste_cover( $im, $cover, 0, 0, 630, 630 );
		} else {
			self::paint_backdrop( $im, $cover, $panel_w, $panel_h );
			$cap  = $square ? 520 : 460;
			$side = (int) min( $cap, max( 260, round( $native * 2.5 ) ) );
			if ( $native >= 500 ) {
				$side = $max_side;
			}
			self::paste_cover( $im, $cover, (int) round( ( $panel_w - $side ) / 2 ), (int) round( ( $panel_h - $side ) / 2 ), $side, $side );
		}

		// Text block geometry.
		if ( $square ) {
			$x      = 72;
			$text_w = $w - 144;
			$y      = $panel_h + 56;
			$title_max = 60;
			$title_lines = 2;
			$bottom = $h - 40;
		} else {
			$x      = 630 + 56;
			$text_w = $w - $x - 48;
			$y      = 56;
			$title_max = 52;
			$title_lines = 3;
			$bottom = $h - 40;
		}

		// Label (site / page name).
		$label = self::fit( self::upper( $spec['label'] ), $bold, 24, 18, $text_w, 1 );
		$y     = self::draw_lines( $im, $label, $bold, $muted, $x, $y, 34 );
		$y    += 14;

		// Title.
		$title = self::fit( $spec['title'], $bold, $title_max, 34, $text_w, $title_lines );
		$y     = self::draw_lines( $im, $title, $bold, $ink, $x, $y, (int) round( $title['size'] * 1.2 ) );
		$y    += 18;

		// Artist.
		if ( '' !== $spec['artist'] ) {
			$artist = self::fit( $spec['artist'], $reg, 34, 24, $text_w, 1 );
			$y      = self::draw_lines( $im, $artist, $reg, $body, $x, $y, 44 );
			$y     += 10;
		}

		// Album, on track cards.
		if ( '' !== $spec['album'] ) {
			$from = self::fit( $spec['from'], $reg, 24, 20, $text_w, 1 );
			$y    = self::draw_lines( $im, $from, $reg, $muted, $x, $y, 32 );
			$alb  = self::fit( $spec['album'], $reg, 28, 22, $text_w, 2 );
			$y    = self::draw_lines( $im, $alb, $reg, $body, $x, $y, 36 );
			$y   += 6;
		}

		// Rule + call to action + address, anchored to the bottom.
		$url  = self::fit( $spec['url'], $bold, 24, 18, $text_w, 1 );
		$url_y = $bottom - 4;
		$cta  = self::fit( $spec['cta'], $reg, 26, 20, $text_w, 2 );
		$cta_h = count( $cta['lines'] ) * 34;
		$cta_top = $url_y - 24 - 22 - $cta_h;
		if ( $cta_top < $y + 20 ) {
			$cta_top = $y + 20;
		}
		imagefilledrectangle( $im, $x, $cta_top - 22, $x + $text_w, $cta_top - 21, $rule );
		self::draw_lines( $im, $cta, $reg, $body, $x, $cta_top, 34 );
		self::draw_lines( $im, $url, $bold, $ink, $x, $url_y - 24, 30 );

		ob_start();
		imagejpeg( $im, null, 88 );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $im );

		return $jpeg;
	}

	/** Copies the whole cover, scaled, into a destination rectangle. */
	private static function paste_cover( $im, $cover, $dx, $dy, $dw, $dh ) {
		imagecopyresampled( $im, $cover, $dx, $dy, 0, 0, $dw, $dh, imagesx( $cover ), imagesy( $cover ) );
	}

	/**
	 * Fills the top-left $w x $h area with a heavily blurred, darkened,
	 * centre-cropped copy of the cover.
	 */
	private static function paint_backdrop( $im, $cover, $w, $h ) {
		$sw   = imagesx( $cover );
		$sh   = imagesy( $cover );
		$tiny = imagecreatetruecolor( 48, max( 1, (int) round( 48 * $h / $w ) ) );

		// Centre-crop the cover to the panel's aspect ratio.
		$want = $w / $h;
		if ( $sw / $sh > $want ) {
			$cw = (int) round( $sh * $want );
			$ch = $sh;
		} else {
			$cw = $sw;
			$ch = (int) round( $sw / $want );
		}
		$cx = (int) round( ( $sw - $cw ) / 2 );
		$cy = (int) round( ( $sh - $ch ) / 2 );

		imagecopyresampled( $tiny, $cover, 0, 0, $cx, $cy, imagesx( $tiny ), imagesy( $tiny ), $cw, $ch );
		for ( $i = 0; $i < 4; $i++ ) {
			imagefilter( $tiny, IMG_FILTER_GAUSSIAN_BLUR );
		}
		// Enlarge in two smoothed steps (a single big jump shows blocks), blurring
		// again after the first, then lay the result on the card.
		$mid = imagescale( $tiny, (int) round( $w / 4 ), (int) round( $h / 4 ), IMG_BICUBIC );
		imagedestroy( $tiny );
		if ( ! $mid ) {
			return;
		}
		for ( $i = 0; $i < 3; $i++ ) {
			imagefilter( $mid, IMG_FILTER_GAUSSIAN_BLUR );
		}
		$big = imagescale( $mid, $w, $h, IMG_BICUBIC );
		imagedestroy( $mid );
		if ( ! $big ) {
			return;
		}
		imagecopy( $im, $big, 0, 0, 0, 0, $w, $h );
		imagedestroy( $big );

		imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha( $im, 0, 0, 0, 72 ) );
	}

	private static function upper( $text ) {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
	}

	private static function text_width( $size, $font, $text ) {
		$box = imagettfbbox( $size, 0, $font, $text );
		if ( ! $box ) {
			return 0;
		}
		return abs( $box[2] - $box[0] );
	}

	/**
	 * Picks the largest size between $max and $min at which $text wraps into
	 * at most $max_lines lines of $width px; at $min anything left over is
	 * cut with an ellipsis. Returns array( 'size' => int, 'lines' => string[] ).
	 */
	private static function fit( $text, $font, $max, $min, $width, $max_lines ) {
		$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
		for ( $size = $max; $size >= $min; $size -= 2 ) {
			$lines = self::wrap( $text, $font, $size, $width );
			if ( count( $lines ) <= $max_lines ) {
				return array( 'size' => $size, 'lines' => $lines );
			}
		}

		$lines = self::wrap( $text, $font, $min, $width );
		$lines = array_slice( $lines, 0, $max_lines );
		$last  = (string) end( $lines );
		$key   = key( $lines );
		while ( '' !== $last && self::text_width( $min, $font, $last . "\u{2026}" ) > $width ) {
			$last = function_exists( 'mb_substr' ) ? mb_substr( $last, 0, -1, 'UTF-8' ) : substr( $last, 0, -1 );
			$last = rtrim( $last );
		}
		$lines[ $key ] = $last . "\u{2026}";

		return array( 'size' => $min, 'lines' => $lines );
	}

	/** Greedy word wrap that also breaks a single over-long word. */
	private static function wrap( $text, $font, $size, $width ) {
		if ( '' === $text ) {
			return array( '' );
		}
		$lines = array();
		$line  = '';
		foreach ( explode( ' ', $text ) as $word ) {
			$try = '' === $line ? $word : $line . ' ' . $word;
			if ( self::text_width( $size, $font, $try ) <= $width ) {
				$line = $try;
				continue;
			}
			if ( '' !== $line ) {
				$lines[] = $line;
				$line    = '';
			}
			// The word alone may still be too wide: break it by character.
			while ( self::text_width( $size, $font, $word ) > $width ) {
				$chars = preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY );
				$piece = '';
				foreach ( $chars as $ch ) {
					if ( '' !== $piece && self::text_width( $size, $font, $piece . $ch ) > $width ) {
						break;
					}
					$piece .= $ch;
				}
				$lines[] = $piece;
				$word    = substr( $word, strlen( $piece ) );
				if ( '' === $word ) {
					break;
				}
			}
			$line = $word;
		}
		if ( '' !== $line ) {
			$lines[] = $line;
		}

		return $lines;
	}

	/** Draws wrapped lines top-down and returns the y below the last one. */
	private static function draw_lines( $im, $fit, $font, $color, $x, $y, $line_height ) {
		foreach ( $fit['lines'] as $line ) {
			// imagettftext() takes the baseline, so drop by roughly the cap height.
			imagettftext( $im, $fit['size'], 0, $x, (int) round( $y + $fit['size'] * 0.95 ), $color, $font, $line );
			$y += $line_height;
		}

		return $y;
	}

	private static function font_regular_b64() {
		return <<<'B64'
T1RUTwAMAIAAAwBAQ0ZGIDAiEncAAADUAACOs0dERUYKrgsqAACaJAAAAFhHUE9TgttQ3QAAmnwA
AC80R1NVQrj6uPQAAMmwAAAAKk9TLzJw8ROKAACVIAAAAGBjbWFw9S/yrgAAlvgAAAMMaGVhZDDb
8nYAAI+IAAAANmhoZWEWhQw9AACU/AAAACRobXR4AYmYWAAAj8AAAAU6bWF4cAFPUAAAAADMAAAA
Bm5hbWUcGzU1AACVgAAAAXhwb3N0/qcAjAAAmgQAAAAgAABQAAFPAAABAAQCAAEBAQ5JbnRlci1S
ZWd1bGFyAAEBAUT4mgD4mwH4nAwA+J0C+J4D+/AMA/cgDAQeSIKMj4uLHkiCjI+LiwwHHPoX/Sgc
FKocCN0FHAV4D48dAACOrxIcCAERAIQCAAEACAAOABUAGwAmADAANgA8AEMASQBTAFoAYABrAHEA
ewCCAI0AkQCXAJ4ApACrALUAwADHAM0A1ADaAOAA5wDtAPAA9wD9AQoBEAEXAR0BIwEuATYBPQFD
AUkBUAFWAVsBaAFvAXoBhQGLAZUBmwGiAakBrwG6AcQBygHQAdYB3QHjAe0B9AH6Af8CCgIQAhoC
IQIlAjACNgI9AkMCSgJMAlcCXgJiAmgCbwJ1AngCfgKFAosCkgKYAqUCqwKyArgCvgLJAtEC1QLc
AuIC6ALvAvYC/AMBAw4DFQMgAysDMQM7Az8DRgNTA1sDYwNtA3QDegN8A4ADhAOQA5gDpQOoA9ID
+gQHBAxBbWFjcm9uQWJyZXZlQW9nb25la0NhY3V0ZUNjaXJjdW1mbGV4Q2RvdGFjY2VudENjYXJv
bkRjYXJvbkVtYWNyb25FYnJldmVFZG90YWNjZW50RW9nb25la0VjYXJvbkdjaXJjdW1mbGV4R2Jy
ZXZlR2RvdGFjY2VudHVuaTAxMjJIY2lyY3VtZmxleEhiYXJJdGlsZGVJbWFjcm9uSWJyZXZlSW9n
b25la0lkb3RhY2NlbnRKY2lyY3VtZmxleHVuaTAxMzZMYWN1dGV1bmkwMTNCTGNhcm9uTmFjdXRl
dW5pMDE0NU5jYXJvbkVuZ09tYWNyb25PYnJldmVPaHVuZ2FydW1sYXV0UmFjdXRldW5pMDE1NlJj
YXJvblNhY3V0ZVNjaXJjdW1mbGV4U2NlZGlsbGF1bmkwMjFBVGNhcm9uVXRpbGRlVW1hY3JvblVi
cmV2ZVVyaW5nVWh1bmdhcnVtbGF1dFVvZ29uZWtXY2lyY3VtZmxleFljaXJjdW1mbGV4WmFjdXRl
WmRvdGFjY2VudGFicmV2ZWFtYWNyb25hb2dvbmVrY2FjdXRlY2NpcmN1bWZsZXhjZG90YWNjZW50
Y2Nhcm9uZGNyb2F0ZGNhcm9uZW1hY3JvbmVicmV2ZWVkb3RhY2NlbnRlb2dvbmVrZWNhcm9ubG9u
Z3NnY2lyY3VtZmxleGdicmV2ZWdkb3RhY2NlbnR1bmkwMTIzaGJhcmhjaXJjdW1mbGV4aXRpbGRl
aW1hY3JvbmlicmV2ZWlvZ29uZWtpampjaXJjdW1mbGV4dW5pMDEzN2xkb3RsYWN1dGV1bmkwMTND
bGNhcm9uZW5nbmFjdXRldW5pMDE0Nm5jYXJvbm9tYWNyb25vYnJldmVvaHVuZ2FydW1sYXV0cmFj
dXRldW5pMDE1N3JjYXJvbnNhY3V0ZXNjaXJjdW1mbGV4c2NlZGlsbGF0YmFydW5pMDE2M3RjYXJv
bnV0aWxkZXVuaTAwQjV1bWFjcm9udWJyZXZldXJpbmd1aHVuZ2FydW1sYXV0dW9nb25la3djaXJj
dW1mbGV4eWNpcmN1bWZsZXh6YWN1dGV6ZG90YWNjZW50RXVyb3VuaTIwMTVxdW90ZXJldmVyc2Vk
b25lLnN1cHN0d28uc3Vwc3RocmVlLnN1cHN1bmkwMEEwRGNyb2F0SUpMZG90VGJhcmtncmVlbmxh
bmRpY2h5cGhlbl9faHlwaGVubm9icmVhazQuMEludGVyIFVJIGFuZCBJbnRlciBpcyBhIHRyYWRl
bWFyayBvZiByc21zLkNvcHlyaWdodCAyMDE2IFRoZSBJbnRlciBQcm9qZWN0IEF1dGhvcnNJbnRl
ciBSZWd1bGFySW50ZXIAAAEAIgAArQAAsAAArgAAqwEArwABhwIAigAAIwEAsQABigMAJQABjgAA
JgAAtQAAsgIBjwQAJwEBlAMAKQABmAEAKgAAuAEAtgEBmgQAKwABnwAALAABoAAALQABoQIAjAAA
LgEAugABpAMAMAAAvQAAvwAAjQAAvgAAuwEBqAIAjgAAMQIBqwIANAABrgIAwAAANQABsQEANgAA
xAAAwQIBswUANwEBuQAAOQEAxQABugAAxgAAOwABuwEAxwAAQgAAyAABvQAAyQIBvgEAzAEAkAAA
QwAAogAARAAAzgABwAMARQABxAEARgAA0QEAzwEBxgQARwABywAASAABzAMASQAB0AEASgAAkQAA
1QAB0gAA1gAA0wEB0wMASwAB1wAATAAB2AAATQAAkgAB2QMATgEA1wAB3QMAUAAA2gAA3AAAkwAA
2wAA2AEB4QIAlAAAUQIB5AIAVAAB5wIA3QAAlQAAVQAB6gIAVgAA4AAB7QEA4QAA3gEB7wQAVwEB
9AAAWQEA4wAA4gAB9QAAWwAB9gEA5AAAnQAApwAABQAAYQAAZAAAYgAB+AAAEQkABwAAAgAAYAAA
IAAAewAACQEAPAAAPgAAXAAAXgAAIQAABAAAZwAAEAAAXQAAoAAAPQAADgAAbwABOgAAiQAB+QAA
dAAAQQAACAAAaAAAAwAAaQAAdwAAdgAAdQAB+gAADQAADwAAeQAAGwEAcgAAagAAeAAAHQAAHwAA
HgAADAAAqAAAnwAAnAAAXwAAlwAAQAAAPwAACwAApQAAqgAAmQAAoQAAiwAAjwAAcwAAZgAB+wIA
mwAAngAAowAABgAAfQAAfAAAgwAAgAAAhQAAAQAB/gAAmgAB/wYBTwIAAQADAEkA0AFPAacB/wJs
AwMDWgPRBEMElwUVBXwGFgaPBx4Hpgg0CH4I7wkhCWUJqQoCCnUKuAsbC24L0AwoDFIMxQ1gDgQO
mA8dD1EPrBASECgQgBCpENIREBFfEYcRzhIQEkcSixL3EzoTkBOrE9cUBRQxFG8U4xU1FcAWJBaJ
FwEXghflGIoZJxnJGj4asxs+G7McRxzQHT0dih4SHnMe5h9aH+IgdSEaIdUimyNVI3oj1iQhJGwk
ySUmJZkmJiarJwgnhCggKJEpCylAKbgqVyqwKukrMyuSLAwsVCyvLRktiC4cLsEvhjBBMRcxvDJi
MyY0DDTaNbo2MjaqNwo3nTgPOJc5GDmfOhc6rzs5O6Q8UDzNPUo93D5XPvM/f0AhQLJBB0E8QdxC
o0NzRDNE8kU/RaxGIUZURmdGu0cHRytHT0eIR6xH70hVSNVJJEl6SbVKA0oZSk5KhUquStZK/kt6
S8ZMTEy+TR1Nek3tTktO60+DUBpQiVD4UX5R7lJ9UwBTwFQ1VKtU7FU/VZJV+VZ+VxVXwlh6WSZZ
tloJWnxbC1twW79cUFzZXTxdnV3+XnRe1V9VX/VgamDpYRhhkmIzYohi2mNuY9NkTWSAZMVlGmV0
ZctmbWcrZ6ZoE2igaUdpqWnQajNqzWsQa4RsFmw5bPVth25BbnZuqm8rb6xv6XAlcEpwcHDncVdy
PXLAc3tzknOoc8xz4nP2dAp0IHQ3dE50gXSVdKp0vnTjdQh1L3VWdWt1gHWVdbh2G3ZedpN2t3bx
dyl3T3d1d5h3yngIeF14oHjweQt5HnlDeZd6R3sJe157snw0fJZ8yn2hfcd+Hn6efyp/oYBygTyB
UoFogayBwYH/ggKCBYJtgtODK4Nng6qD5IP4hAzkDvcyv4sV916LBfck+DQF+PqLBfcp/DQF91yL
Bfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK+2y3+x6vJwj3APvCBQ73Mr+LFfdeiwX3JPg0
Bfj6iwX3Kfw0BfdciwX8uBwF0gX7cIsF+x3+IBX098IFq+e59yLK93AIyvtst/serycI9wD7wgX8
XfrXFcyLwMGLzAiLzFbASosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oI
i0rAVc2LCA73Mr+LFfdeiwX3JPg0Bfj6iwX3Kfw0BfdciwX8uBwF0gX7cIsF+x3+IBX098IFq+e5
9yLK93AIyvtst/serycI9wD7wgX7CPrjFe2Lxd2P9xII+w+LBYRRe3RqiwhIi0XgI4sIIItYM4f7
DAj3EosFjbKbs66LCL6L6DjuiwgO9zK/ixX3XosF9yT4NAX4+osF9yn8NAX3XIsF/LgcBdIF+3CL
Bfsd/iAV9PfCBavnufciyvdwCMr7bLf7Hq8nCPcA+8IF+9L6shX3KIsF+yD3ugX7XYsFDvcyv4sV
916LBfck+DQF+PqLBfcp/DQF91yLBfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK+2y3+x6v
Jwj3APvCBfva+rIV9yeLBfdW97oF+12LBQ73Mr+LFfdeiwX3JPg0Bfj6iwX3Kfw0BfdciwX8uBwF
0gX7cIsF+x3+IBX098IFq+e59yLK93AIyvtst/serycI9wD7wgX8G/rEFfck90MF9yL7QwX3R4sF
i5QF+4D3nwX7P4sF+3/7nwWLggUO9zK/ixX3XosF9yT4NAX4+osF9yn8NAX3XIsF/LgcBdIF+3CL
BfcFvhX3Jov3CfcEi/cfCIv3H/sJ9wP7JosI+yaL+wn7A4v7HwiL+x/3CfsE9yaLCPuO/lMV9PfC
BavnufciyvdwCMr7bLf7Hq8nCPcA+8IF+4v60RVGi1PCi9EIi9DCw9GLCNGLwlOLRgiLRVNURosI
Dvcyv4sV916LBfck+DQF+PqLBfcp/DQF91yLBfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK
+2y3+x6vJwj3APvCBakcBQEV/L6LBYv7IgX4vosFDvcyv4sV916LBfck+DQF+PqLBfcp/DQF91yL
Bfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK+2y3+x6vJwj3APvCBfuL+r0V9zeL9xP3EYv3
Mgj7GIsFizBJSy+LCC+LScuL5gj7GIsFi/sz9xT7EPc2iwgO9zK/ixX3XosF9yT4NAX4+osF9yn8
MwUvR1E4iy8Ii/sR9kb3FosI3IvHprOiCE/3FQVyfG1+ZosIU4twqYu8CIve18XmzAj8uBwF0gX7
cIsF+x3+IBX098IFq+e59yLK93AIyvtst/serycI9wD7wgUO+aC/ixX3ZYsF91b4NAX4rYsFi/w0
BfohiwWL9zwF/WuLBYv4ggX5MosFi/c8Bf0yiwWL+IAF+WCLBYv3PAX+9osF+4P+KBX4BvmtBeiL
BYv9rQUO4PdIixX4tYsF9/OL9yj3QIv3dQiL9377N/cU+x+UCIuZBfcWrvcG4ov3UwiL9277J/dF
+8uLCPykiwX3Uhz61hWL+JAF9/yLBfdTi/cM+xSL+ykIi/sVMiX7fIsI+/L5MBWL+HoF9+KLBfdV
i+Ili/sVCIv7LvsSJvs0iwgO94X5o3cV98WL94j3Tr/3wwj7UosFYftf+0L7AvtXiwj7n4v7Zfdj
i/gRCIv4Evdk92T3oIsI91aL90P7AbX7YAj3UosFVvfH+4r3SvvCiwj8Eov7q/u5i/xtCIv8bPer
+7j4EosIDveF+TP8QRX3C4sF9zSL0r+L9woIi/cAULz7FpAIi9oF966d93H3Srz3swj7UosFYftf
+0L7AvtXiwj7n4v7Zfdji/gRCIv4Evdk92T3oIsI91aL90P7AbX7YAj3UosFVvfH+4r3SvvCiwj8
Eov7q/u5i/xtCIv8VveR+7L393EIdPtDBd2LBdSLpHuLWgiLWnJ6QosI+wqLBQ73hfmjdxX3xYv3
iPdOv/fDCPtSiwVh+1/7QvsC+1eLCPufi/tl92OL+BEIi/gS92T3ZPegiwj3Vov3Q/sBtftgCPdS
iwVW98f7ivdK+8KLCPwSi/ur+7mL/G0Ii/xs96v7uPgSiwg8HAZ4FfcniwX3Vve6BftdiwUO94X5
o3cV98WL94j3Tr/3wwj7UosFYftf+0L7AvtXiwj7n4v7Zfdji/gRCIv4Evdk92T3oIsI91aL90P7
AbX7YAj3UosFVvfH+4r3SvvCiwj8Eov7q/u5i/xtCIv8bPer+7j4EosI+yQcBooV9yT3QwX3IvtD
BfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ73hfmjdxX3xYv3iPdOv/fDCPtSiwVh+1/7QvsC+1eL
CPufi/tl92OL+BEIi/gS92T3ZPegiwj3Vov3Q/sBtftgCPdSiwVW98f7ivdK+8KLCPwSi/ur+7mL
/G0Ii/xs96v7uPgSiwiLHAadFdCLxMCLzQiLzVLARosIR4tSVotJCItJxFbPiwgO94X5o3cV98WL
94j3Tr/3wwj7UosFYftf+0L7AvtXiwj7n4v7Zfdji/gRCIv4Evdk92T3oIsI91aL90P7AbX7YAj3
UosFVvfH+4r3SvvCiwj8Eov7q/u5i/xtCIv8bPer+7j4EosI+yQcB54V+0WLBYuCBfd/+58F9z+L
BfeA958Fi5QF+0eLBfsi+0MFDvdz+RmLFfhai/eV966L+GYIi/hi+5X3rPxHiwj8eIsFixz6LgX3
Uvc8FYscBIIF962LBffti/dE+2yL+/oIi/v++0T7bvv/iwgO93P5GYsV+FqL95X3rov4ZgiL+GL7
lfes/EeLCPx4iwWLHPouBfdS9zwVixwEggX3rYsF9+2L90T7bIv7+giL+/77RPtu+/+LCPsyHAbi
FftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ5z90iLFfopiwWL9zwF/WuLBYv4iAX5
MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX+IIsFDnP3SIsV+imLBYv3PAX9a4sFi/iIBfkxiwWL9zwF
/TGLBYv4egX5YosFi/c8Bf4giwX4GPcmFfcoiwX7IPe6BftdiwUOc/dIixX6KYsFi/c8Bf1riwWL
+IgF+TGLBYv3PAX9MYsFi/h6BfliiwWL9zwF/iCLBfgQ9yYV9yeLBfdW97oF+12LBQ5z90iLFfop
iwWL9zwF/WuLBYv4iAX5MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX+IIsF98/3OBX3JPdDBfci+0MF
90eLBYuUBfuA958F+z+LBft/+58Fi4IFDnP3SIsV+imLBYv3PAX9a4sFi/iIBfkxiwWL9zwF/TGL
BYv4egX5YosFi/c8Bf4giwX3jfdLFcyLwMGLzAiLzFbASosISYtWVotKCItKwFXNiwj4OYsVzIvA
wYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA5z90iLFfopiwWL9zwF/WuLBYv4iAX5MYsFi/c8Bf0x
iwWL+HoF+WKLBYv3PAX+IIsF+XT4CRX8vosFi/siBfi+iwUOc/dIixX6KYsFi/c8Bf1riwWL+IgF
+TGLBYv3PAX9MYsFi/h6BfliiwWL9zwF/iCLBfhf9zEV9zeL9xP3EYv3Mgj7GIsFizBJSy+LCC+L
ScuL5gj7GIsFi/sz9xT7EPc2iwgOc/dIixX6KYsFi/c8Bf1riwWL+IgF+TGLBYv3PAX9MYsFi/h6
BfliiwWL9zwF/iCLBfhf90sV0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA5z90iLFflgiwUs
RVY3izMIi/sR9Eb3FosI3YvGprOiCFD3FQVyfGx+ZosIU4twqYu8CIvf28fjyQiL9zwF/WuLBYv4
iAX5MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX+IIsFDnP3SIsV+imLBYv3PAX9a4sFi/iIBfkxiwWL
9zwF/TGLBYv4egX5YosFi/c8Bf4giwX3z/hMFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7
IvtDBQ5d90iLFfdSiwWL+RgF+ReLBYv3PAX9F4sFi/iSBflbiwWL9zwF/hmLBQ73pfmpdxX394v3
lPeAi/gGCIv3NwX80IsFi/s6BfgWiwWG+5r7P/s5+42LCPumi/tk92SL+BAIi/gT92X3Y/eaiwj3
Z4v3I/sMyPtTCPdYiwVV97X7h/da+8+LCPwSi/ul+7mL/G0Ii/xr96H7ufgiiwgO96X5qXcV9/eL
95T3gIv4BgiL9zcF/NCLBYv7OgX4FosFhvua+z/7OfuNiwj7pov7ZPdki/gQCIv4E/dl92P3mosI
92eL9yP7DMj7Uwj3WIsFVfe1+4f3WvvPiwj8Eov7pfu5i/xtCIv8a/eh+7n4IosI+zAcBooV9yT3
QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ73pfmpdxX394v3lPeAi/gGCIv3NwX80IsF
i/s6BfgWiwWG+5r7P/s5+42LCPumi/tk92SL+BAIi/gT92X3Y/eaiwj3Z4v3I/sMyPtTCPdYiwVV
97X7h/da+8+LCPwSi/ul+7mL/G0Ii/xr96H7ufgiiwh/HAaDFfc3i/cT9xGL9zII+xiLBYswSUsv
iwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDvel+al3Fff3i/eU94CL+AYIi/c3BfzQiwWL+zoF+BaL
BYb7mvs/+zn7jYsI+6aL+2T3ZIv4EAiL+BP3Zfdj95qLCPdni/cj+wzI+1MI91iLBVX3tfuH91r7
z4sI/BKL+6X7uYv8bQiL/Gv3ofu5+CKLCH8cBp0V0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+L
CA73pfmpdxX394v3lPeAi/gGCIv3NwX80IsFi/s6BfgWiwWG+5r7P/s5+42LCPumi/tk92SL+BAI
i/gT92X3Y/eaiwj3Z4v3I/sMyPtTCPdYiwVV97X7h/da+8+LCPwSi/ul+7mL/G0Ii/xr96H7ufgi
iwj7U/xtFfceiwX3E/gLBftMiwUO95/3SIsV91KLBYv5OgX5oosFi/06BfdSiwWLHAXSBftSiwWL
/RgF/aKLBYv5GAX7UosFDvef90iLFfdSiwWL+ToF+aKLBYv9OgX3UosFixwF0gX7UosFi/0YBf2i
iwWL+RgF+1KLBfhI9zgV9yT3QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ734xwF1BwE
mBX7BIsFi/fOBftSiwWL+84F/aKLBYv3zgX7UosFi/vOBfsMiwWL+ywF9wyLBYv+lAX3UosFi/k6
BfmiiwWL/ToF91KLBYv6lAX3BIsF+8KLFYv7RgX9oosFi/dGBQ79VfgGHAXSFftSiwWLHPouBfdS
iwUO/VX4BhwF0hX7UosFixz6LgX3UosF+8UcBokVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2L
CPg5ixXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsIDv1V+AYcBdIV+1KLBYsc+i4F91KLBfs6
HAZkFfcoiwX7IPe6BftdiwUO/VX4BhwF0hX7UosFixz6LgX3UosF+0IcBmQV9yeLBfdW97oF+12L
BQ79VfgGHAXSFftSiwWLHPouBfdSiwX7gxwGdhX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/
+58Fi4IFDv1V+AYcBdIV+1KLBYsc+i4F91KLBa8cBpUV7YvF3Y/3Egj7D4sFhFF7dGqLCEiLReAj
iwggi1gzh/sMCPcSiwWNspuzrosIvovoOO6LCA79VfgGHAXSFftSiwWLHPouBfdSiwX3ShwHRxX8
vosFi/siBfi+iwUO/VX4BhwF0hX7UosFixz6LgX3UosFLBwGbxX3N4v3E/cRi/cyCPsYiwWLMElL
L4sIL4tJy4vmCPsYiwWL+zP3FPsQ9zaLCA79VfgGHAXSFftSiwWLHPo2BSVDUjSLMAiL+xH0RvcW
iwjdi8ams6IIUPcVBXJ8bH5miwhTi3Cpi7wIi9/bx+PJCA79VfgGHAXSFftSiwWLHPouBfdSiwUs
HAaJFdCLxMCLzQiLzVLARosIR4tSVotJCItJxFbPiwgONfi1dxX3m4v3Sfc0i/eyCIv6vAX7UosF
i/68BYv7SiUq+yyLCPstiyXsi/dKCIvbBftSiwWLOwWL+7L3Svs095uLCA41+LV3Ffebi/dJ9zSL
97IIi/q8BftSiwWL/rwFi/tKJSr7LIsI+y2LJeyL90oIi9sF+1KLBYs7BYv7svdK+zT3m4sI92Ec
BooV9yT3QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ73DfdIixX3UosFi/h9Bfdr93cF
+JH9YAX3dYsF/O/54QX47vkZBfuNiwX8Ufx1BTApOCk4IAiO96YFi/iSBftSiwUO9w33SIsV91KL
BYv4fQX3a/d3BfiR/WAF93WLBfzv+eEF+O75GQX7jYsF/FH8dQUwKTgpOCAIjvemBYv4kgX7UosF
9/Ec+EEV9x6LBfcT+AsF+0yLBQ4q90iLFfoEiwWL9zwF/UaLBYscBSoF+1KLBQ4q90iLFfoEiwWL
9zwF/UaLBYscBSoF+1KLBZv3JhX3J4sF91b3ugX7XYsFDir3SIsV+gSLBYv3PAX9RosFixwFKgX7
UosF95wc+EEV9x6LBfcT+AsF+0yLBQ4q90iLFfoEiwWL9zwF/UaLBYscBSoF+1KLBfhO+8gV9xSL
Bb/4DgX7SIsFDmb3hIsV+gSLBYv3PAX9RosFi/jGBfgB92cFi/dRBfwB+2cFi/jPBftSiwWL/TwF
+1L7AgWL+1EF91L3AgUO+Of3SIsV90mLBYv55wWL9weH90SI9yIIxvtDxftCrDcI9+b95wX3OYsF
9+H55wWt4sn3R8H3PgiH+y+I+z+L+wIIi/3nBfdPiwWLHAXSBfujiwX7/v5ABW5AXfsnaPsJCGj3
DVz3Jm/TCPwD+kAF+6KLBQ73tPdIixX3U4sFi/nmBYvThPcpg/dTCPcI+2PEJ88gCPiw/eQF93aL
BYscBdIF+1KLBYv+JgWLO4z7E5f7JAhH9xtH9wZjygj88vpNBft0iwUO97T3SIsV91OLBYv55gWL
04T3KYP3Uwj3CPtjxCfPIAj4sP3kBfd2iwWLHAXSBftSiwWL/iYFizuM+xOX+yQIR/cbR/cGY8oI
/PL6TQX7dIsF+Wf3VxXti8Xdj/cSCPsPiwWEUXt0aosISItF4COLCCCLWDOH+wwI9xKLBY2ym7Ou
iwi+i+g47osIDve090iLFfdTiwWL+eYFi9OE9ymD91MI9wj7Y8QnzyAI+LD95AX3dosFixwF0gX7
UosFi/4mBYs7jPsTl/skCEf3G0f3BmPKCPzy+k0F+3SLBfiV9yYV9yeLBfdW97oF+12LBQ73tPdI
ixX3U4sFi/nmBYvThPcpg/dTCPcI+2PEJ88gCPiw/eQF93aLBYscBdIF+1KLBYv+JgWLO4z7E5f7
JAhH9xtH9wZjygj88vpNBft0iwX4NRz4QRX3HosF9xP4CwX7TIsFDve090iLFfdTiwWL+eYFi9OE
9ymD91MI9wj7Y8QnzyAI+LD95AX3dosFixwF0gX7UosFi/4mBYs7jPsTl/skCEf3G0f3BmPKCPzy
+k0F+3SLBfhU+EwV+0WLBYuCBfd/+58F9z+LBfeA958Fi5QF+0eLBfsi+0MFDve0+mf8NhWfhrSH
tosI91KL8OWL9zoIi/e/BYCLBYscBVIF+1KLBYv+JgWLO4z7E5f7JAhH9xtH9wZjygj88vpNBft0
iwWLHPouBfdTiwWL+eYFi9OE9ymD91MI9wj7Y8QnzyAI+LD95AW6iwWL+zcFi0Zoa/sDiwh8i3WM
dY8IDvfL+aR3FfgSi/eq97iL+GwIi/ht+6r3ufwSiwj8Eov7rPu5i/xtCIv8bPes+7j4EosIi/dE
Ffugi/tl92SL+BAIi/gS92X3ZPegiwj3nov3Zftji/wTCIv8Eftl+2P7nosIDvfL+aR3FfgSi/eq
97iL+GwIi/ht+6r3ufwSiwj8Eov7rPu5i/xtCIv8bPes+7j4EosIi/dEFfugi/tl92SL+BAIi/gS
92X3ZPegiwj3nov3Zftji/wTCIv8Eftl+2P7nosI+2YcBe0VzIvAwYvMCIvMVsBKiwhJi1ZWi0oI
i0rAVc2LCPg5ixXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsIDvfL+aR3FfgSi/eq97iL+GwI
i/ht+6r3ufwSiwj8Eov7rPu5i/xtCIv8bPes+7j4EosIi/dEFfugi/tl92SL+BAIi/gS92X3ZPeg
iwj3nov3Zftji/wTCIv8Eftl+2P7nosI9xccBfkV7YvF3Y/3Egj7D4sFhFF7dGqLCEiLReAjiwgg
i1gzh/sMCPcSiwWNspuzrosIvovoOO6LCA73y/mkdxX4Eov3qve4i/hsCIv3fEj3UfsF9xgI8/cp
BfsW5QUv+xkFJdH7ELD7HIsI/BKL+6z7uYv8bQiL+3zO+1D3BvsYCCT7KAX3FjEF5/cYBfFG9xBm
9xyLCPwH+AYVSOxk9xiL9zkIi/gS92X3ZPegiwjri+Nw1VcI+5b+3xUrizKmQb8I+Qn6HAXNKrL7
GYv7OQiL/BH7Zftj+56LCA73y/mkdxX4Eov3qve4i/hsCIv4bfuq97n8EosI/BKL+6z7uYv8bQiL
/Gz3rPu4+BKLCIv3RBX7oIv7Zfdki/gQCIv4Evdl92T3oIsI956L92X7Y4v8EwiL/BH7Zftj+56L
CEQcBcgV9yiLBfsg97oF+12LBQ73y/mkdxX4Eov3qve4i/hsCIv4bfuq97n8EosI/BKL+6z7uYv8
bQiL/Gz3rPu4+BKLCIv3RBX7oIv7Zfdki/gQCIv4Evdl92T3oIsI956L92X7Y4v8EwiL/BH7Zftj
+56LCDwcBcgV9yeLBfdW97oF+12LBQ73y/mkdxX4Eov3qve4i/hsCIv4bfuq97n8EosI/BKL+6z7
uYv8bQiL/Gz3rPu4+BKLCIv3RBX7oIv7Zfdki/gQCIv4Evdl92T3oIsI956L92X7Y4v8EwiL/BH7
Zftj+56LCPskHAXaFfck90MF9yL7QwX3R4sFi5QF+4D3nwX7P4sF+3/7nwWLggUO98v5pHcV+BKL
96r3uIv4bAiL+G37qve5/BKLCPwSi/us+7mL/G0Ii/xs96z7uPgSiwiL90QV+6CL+2X3ZIv4EAiL
+BL3Zfdk96CLCPeei/dl+2OL/BMIi/wR+2X7Y/ueiwj3qRwGqxX8vosFi/siBfi+iwUO98v5pHcV
+BKL96r3uIv4bAiL+G37qve5/BKLCPwSi/us+7mL/G0Ii/xs96z7uPgSiwiL90QV+6CL+2X3ZIv4
EAiL+BL3Zfdk96CLCPeei/dl+2OL/BMIi/wR+2X7Y/ueiwiLHAXTFfc3i/cT9xGL9zII+xiLBYsw
SUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDvfL+aR3FfgSi/eq97iL+GwIi/ht+6r3ufwSiwj8
Eov7rPu5i/xtCIv8bPes+7j4EosIi/dEFfugi/tl92SL+BAIi/gS92X3ZPegiwj3nov3Zftji/wT
CIv8Eftl+2P7nosI94EcBcgV93H3ugX7XYsF+zz7ugX7SIsV9z73ugX7XIsF+wn7ugUO+bf5q4sV
HARtiwWL9zwF/WuLBYv4iAX5MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX++IsF/B2L+6j7vYv8VQiL
/FD3qPvA+B2LCPds9zwV+2yLBfu0i/tY93iL9/AIi/f191j3dfe0iwj3bIsFDsD3SIsV91KLBYv4
rwX31YsF9++L9zT3Z4v3ngiL9537NPdl+/CLCPySiwX3Uv2kFYv4/QX3yosF94KL5vsXi/tECIv7
RTD7GfuAiwgO98v5pHcV64vknduuCPcV+0EF91qLBftU95MF9zX3Fu73bYv3rgiL+G37qve5/BKL
CPwSi/us+7mL/G0Ii/xs96z7uPgSiwhN+HoV92z7sQVbe1eCVYsI+6CL+2X3ZIv4EAiL+BL3Zfdk
96CLCPeei/dl+2OL/BMIi/tyRPs3+wQpCPsw92EFDsr3SIsV91KLBYv41gX31YsFl4uWi5eMCPfK
/NcF93CLBfvi+PkF91DN4/cti/daCIv3nvs091b78IsI/JKLBfdS/XsVi/jUBffKiwX3gYvn+wiL
+0UIi/tDL/sA+3+LCA7K90iLFfdSiwWL+NYF99WLBZeLlouXjAj3yvzXBfdwiwX74vj5BfdQzeP3
LYv3WgiL9577NPdW+/CLCPySiwX3Uv17FYv41AX3yosF94GL5/sIi/tFCIv7Qy/7APt/iwj7AvoN
FfcniwX3Vve6BftdiwUOyvdIixX3UosFi/jWBffViwWXi5aLl4wI98r81wX3cIsF++L4+QX3UM3j
9y2L91oIi/ee+zT3Vvvwiwj8kosF91L9exWL+NQF98qLBfeBi+f7CIv7RQiL+0Mv+wD7f4sI+0gc
+ygV9x6LBfcT+AsF+0yLBQ7K90iLFfdSiwWL+NYF99WLBZeLlouXjAj3yvzXBfdwiwX74vj5BfdQ
zeP3LYv3WgiL9577NPdW+/CLCPySiwX3Uv17FYv41AX3yosF94GL5/sIi/tFCIv7Qy/7APt/iwj7
QxwEnxX7RYsFi4IF93/7nwX3P4sF94D3nwWLlAX7R4sF+yL7QwUOxvklcRX37Iv3WfdQi/eICIv3
qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3IPcU8fdViwj3RYv3Gjic+yUI906LBYL3dfth9z/7uosI
+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdIWAX3M173HFaL+yQIi/sz+y4h+16LCPtDi/sw2Hz3PQj7
V4sFnPuO9137OvfXiwgOxvklcRX37Iv3WfdQi/eICIv3qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3
IPcU8fdViwj3RYv3Gjic+yUI906LBYL3dfth9z/7uosI+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdI
WAX3M173HFaL+yQIi/sz+y4h+16LCPtDi/sw2Hz3PQj7V4sFnPuO9137OvfXiwg7HAZ+FfcniwX3
Vve6BftdiwUOxvklcRX37Iv3WfdQi/eICIv3qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3IPcU8fdV
iwj3RYv3Gjic+yUI906LBYL3dfth9z/7uosI+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdIWAX3M173
HFaL+yQIi/sz+y4h+16LCPtDi/sw2Hz3PQj7V4sFnPuO9137OvfXiwj7JRwGkBX3JPdDBfci+0MF
90eLBYuUBfuA958F+z+LBft/+58Fi4IFDsb4t/w2FfcLiwX3NIvSv4v3CgiL9wBQvPsWkAiLyAX3
zJ33RvdJi/d8CIv3qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3IPcU8fdViwj3RYv3Gjic+yUI906L
BYL3dfth9z/7uosI+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdIWAX3M173HFaL+yQIi/sz+y4h+16L
CPtDi/sw2Hz3PQj7V4sFm/uA90j7Nfe4egh2+zIF3YsF1Iuke4taCItacnpCiwj7CosFDsb5JXEV
9+yL91n3UIv3iAiL96r7muX7NLcI+ym0BfsBqftDwov3MAiL9yD3FPH3VYsI90WL9xo4nPslCPdO
iwWC93X7Yfc/+7qLCPu0i/t0+zuL+5AIi/ta9yD7D/eERwj3SFgF9zNe9xxWi/skCIv7M/suIfte
iwj7Q4v7MNh89z0I+1eLBZz7jvdd+zr314sI+yUcB6QV+0WLBYuCBfd/+58F9z+LBfeA958Fi5QF
+0eLBfsi+0MFDs7tHAUqFfhpiwWLHPrWBfdSiwWLHAUqBfhniwWL9zwF/vqLBQ7O7RwFKhX4aYsF
ixz61gW4iwVz+0oF3YsF1Iuke4taCItacnpCiwj7CosFiyIF9wuLBfc0i9K/i/cKCIv3AFC8+xaQ
CIvhBbeLBYscBSoF+GeLBYv3PAX++osFDs7tHAUqFfhpiwWLHPrWBfdSiwWLHAUqBfhniwWL9zwF
/vqLBfg4+EwV+0WLBYuCBfd/+58F9z+LBfeA958Fi5QF+0eLBfsi+0MFDveh+Y9zFffzi/d693SL
98cIi/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T3
9YsIDveh+Y9zFffzi/d693SL98cIi/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6
XAX7UosFi/5rBYv7x/d6+3T39YsIRBwGfBX3KIsF+yD3ugX7XYsFDveh+Y9zFffzi/d693SL98cI
i/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T39YsI
PBwGfBX3J4sF91b3ugX7XYsFDveh+Y9zFffzi/d693SL98cIi/prBftSiwWL/lwFi/tq+yj7MPuH
iwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T39YsI+yQcBo4V9yT3QwX3IvtDBfdHiwWL
lAX7gPefBfs/iwX7f/ufBYuCBQ73ofmPcxX384v3evd0i/fHCIv6awX7UosFi/5cBYv7avso+zD7
h4sI+4iL+yn3MIv3agiL+lwF+1KLBYv+awWL+8f3evt09/WLCPtmHAahFcyLwMGLzAiLzFbASosI
SYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA73ofmPcxX384v3
evd0i/fHCIv6awX7UosFi/5cBYv7avso+zD7h4sI+4iL+yn3MIv3agiL+lwF+1KLBYv+awWL+8f3
evt09/WLCPcXHAatFe2Lxd2P9xII+w+LBYRRe3RqiwhIi0XgI4sIIItYM4f7DAj3EosFjbKbs66L
CL6L6DjuiwgO96H5j3MV9/OL93r3dIv3xwiL+msF+1KLBYv+XAWL+2r7KPsw+4eLCPuIi/sp9zCL
92oIi/pcBftSiwWL/msFi/vH93r7dPf1iwj3qRwHXxX8vosFi/siBfi+iwUO96H5j3MV9/OL93r3
dIv3xwiL+msF+1KLBYv+XAWL+2r7KPsw+4eLCPuIi/sp9zCL92oIi/pcBftSiwWL/msFi/vH93r7
dPf1iwiLHAaHFfc3i/cT9xGL9zII+xiLBYswSUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDveh
+Y9zFffzi/d693SL98cIi/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosF
i/5rBYv7x/d6+3T39YsIixwGHRX3Jov3CfcEi/cfCIv3H/sJ9wP7JosI+yaL+wn7A4v7HwiL+x/3
CfsE9yaLCIv3EhVGi1PCi9EIi9DCw9GLCNGLwlOLRgiLRVNURosIDveh+Y9zFffzi/d693SL98cI
i/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T39YsI
94EcBnwV93H3ugX7XYsF+zz7ugX7SIsV9z73ugX7XIsF+wn7ugUO96H5j3MVjIuMi4uLCCdRP02L
KQiL+xH0RvcWiwjdi8ams6IIUPcVBXJ8bH5miwhTi3Cpi7wIi/dk+NJ4i/igCIv6awX7UosFi/5c
BYv7avso+zD7h4sI+4iL+yn3MIv3agiL+lwF+1KLBYv+awWL+8f3evt09/WLCA73MvjsixX3b4sF
+LIcBdIF+16LBfvH/ggFay9c+yJM+24ITfdpW/cnaucI+8/6CAX7XIsFDvmP+F6LFfdyiwX3k/pE
Baj3AKHwofcOCKL7F6MipSwI95T+RAX3cYsF+CwcBdIF+1iLBft//iYFa/sSbfsVcfseCG/3Hm33
FWr3Egj7g/omBftsiwX7hf4mBWn7FG77F3D7IAhw9yBu9xdr9xQI+4D6JgX7VosFDvmP+F6LFfdy
iwX3k/pEBaj3AKHwofcOCKL7F6MipSwI95T+RAX3cYsF+CwcBdIF+1iLBft//iYFa/sSbfsVcfse
CG/3Hm33FWr3Egj7g/omBftsiwX7hf4mBWn7FG77F3D7IAhw9yBu9xdr9xQI+4D6JgX7VosF+cH3
OBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDvcixIsV92yLBfeb+A4F2PcCsMW8
6Qi9Ka9U1vsBCPeZ/A4F92+LBfyl+ZYF+In5ZAX7a4sF+2/70AUz+xNnUVYjCFX0aMM09xQI+2v3
0AX7cIsF+In9awUO9xv47IsV91KLBYv49gX4uPoEBftviwX7uvx1BVs8Y0djKwhj6GPPWd0I+7v4
dQX7cIsF+Lj+BAUO9xv47IsV91KLBYv49gX4uPoEBftviwX7uvx1BVs8Y0djKwhj6GPPWd0I+7v4
dQX7cIsF+Lj+BAWb+pYV9yeLBfdW97oF+12LBQ73G/jsixX3UosFi/j2Bfi4+gQF+2+LBfu6/HUF
WzxjR2MrCGPoY89Z3Qj7u/h1BftwiwX4uP4EBVr6qBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+L
Bft/+58Fi4IFDvcb+OyLFfdSiwWL+PYF+Lj6BAX7b4sF+7r8dQVbPGNHYysIY+hjz1ndCPu7+HUF
+3CLBfi4/gQF+wf6uxXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiLzFbA
SosISYtWVotKCItKwFXNiwgOrPcWixX6oIsFi/c8BfyiiwUoiymKKYcIwdLB1LzTCPkk+mMFi/cc
Bf6giwWL+zwF+J+LBe6L74zujwhYSFhHXkgI/S7+cwUOrPcWixX6oIsFi/c8BfyiiwUoiymKKYcI
wdLB1LzTCPkk+mMFi/ccBf6giwWL+zwF+J+LBe6L74zujwhYSFhHXkgI/S7+cwX4RxwF3hX3J4sF
91b3ugX7XYsFDqz3FosV+qCLBYv3PAX8oosFKIspiimHCMHSwdS80wj5JPpjBYv3HAX+oIsFi/s8
BfifiwXui++M7o8IWEhYR15ICP0u/nMF+JYcBgMV0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+L
CA6s9xaLFfqgiwWL9zwF/KKLBSiLKYophwjB0sHUvNMI+ST6YwWL9xwF/qCLBYv7PAX4n4sF7ovv
jO6PCFhIWEdeSAj9Lv5zBfgGHAcEFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ4i
+GtxFfdRi/TusdoIl4sFi/ssBfdFiwWL+XUFi/fx+6G5+yqLCPtBi/tUTTX7Xwj3QVIFrtni4fc1
iwj3L4vaO4v7HwiLhQWLODOR+1tyCPtjcft4XIv7lAiL+3D3PfsQ92iLCKr3MxX7Gosqx4v3CAiL
9xP3B7X3F5wI0JT3WJ+prgiL+y8Fi/sd+wP7GvtbiwgOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsF
i/l1BYv38fuhufsqiwj7QYv7VE01+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7
Y3H7eFyL+5QIi/tw9z37EPdoiwiq9zMV+xqLKseL9wgIi/cT9we19xecCNCU91ifqa4Ii/svBYv7
HfsD+xr7W4sIdPr/FfcniwX3Vve6BftdiwUOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsFi/l1BYv3
8fuhufsqiwj7QYv7VE01+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7Y3H7eFyL
+5QIi/tw9z37EPdoiwiq9zMV+xqLKseL9wgIi/cT9we19xecCNCU91ifqa4Ii/svBYv7HfsD+xr7
W4sIwxwEdhX3N4v3E/cRi/cyCPsYiwWLMElLL4sIL4tJy4vmCPsYiwWL+zP3FPsQ9zaLCA4i+Gtx
FfdRi/TusdoIl4sFi/ssBfdFiwWL+XUFi/fx+6G5+yqLCPtBi/tUTTX7Xwj3QVIFrtni4fc1iwj3
L4vaO4v7HwiLhQWLODOR+1tyCPtjcft4XIv7lAiL+3D3PfsQ92iLCKr3MxX7Gosqx4v3CAiL9xP3
B7X3F5wI0JT3WJ+prgiL+y8Fi/sd+wP7GvtbiwgzHAR9Ffck90MF9yL7QwX3R4sFi5QF+4D3nwX7
P4sF+3/7nwWLggUOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsFi/l1BYv38fuhufsqiwj7QYv7VE01
+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7Y3H7eFyL+5QIi/tw9z37EPdoiwiq
9zMV+xqLKseL9wgIi/cT9we19xecCNCU91ifqa4Ii/svBYv7HfsD+xr7W4sI+y4cBJAVzIvAwYvM
CIvMVsBKiwhJi1ZWi0oIi0rAVc2LCPg5ixXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsIDiL4
a3EV91GL9O6x2giXiwWL+ywF90WLBYv5dQWL9/H7obn7KosI+0GL+1RNNftfCPdBUgWu2eLh9zWL
CPcvi9o7i/sfCIuFBYs4M5H7W3II+2Nx+3hci/uUCIv7cPc9+xD3aIsIqvczFfsaiyrHi/cICIv3
E/cHtfcXnAjQlPdYn6muCIv7LwWL+x37A/sa+1uLCHz6/xX3KIsF+yD3ugX7XYsFDiL4a3EV91GL
9O6x2giXiwWL+ywF90WLBYv5dQWL9/H7obn7KosI+0GL+1RNNftfCPdBUgWu2eLh9zWLCPcvi9o7
i/sfCIuFBYs4M5H7W3II+2Nx+3hci/uUCIv7cPc9+xD3aIsIqvczFfsaiyrHi/cICIv3E/cHtfcX
nAjQlPdYn6muCIv7LwWL+x37A/sa+1uLCPfhHAVOFfy+iwWL+yIF+L6LBQ4i+GtxFfdRi/TusdoI
l4sFi/scBYqLBfsCQU47iy0Ii/sR9Eb3FosI3YvGprOiCFD3FAV2f2t8Y4sIU4twqYu7CIvf2bzl
ywiL+XUFi/fx+6G5+yqLCPtBi/tUTTX7Xwj3QVIFrtni4fc1iwj3L4vaO4v7HwiLhQWLODOR+1ty
CPtjcft4XIv7lAiL+3D3PfsQ92iLCKr3MxX7Gosqx4v3CAiL9xP3B7X3F5wI0JT3WJ+prgiL+y8F
i/sd+wP7GvtbiwgOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsFi/l1BYv38fuhufsqiwj7QYv7VE01
+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7Y3H7eFyL+5QIi/tw9z37EPdoiwji
HAS/Ffcli/cK9wSL9yAIi/cf+wr3BPsliwj7JYv7CvsEi/sfCIv7IPcK+wT3JYsIU/60FfsaiyrH
i/cICIv3E/cHtfcXnAjQlPdYn6muCIv7LwWL+x37A/sa+1uLCMMcBJ4VRotTw4vRCIvQwsPRiwjR
i8NTi0YIi0VTU0WLCA4i+GtxFfdRi/TusdoIl4sFi/ssBfdFiwWL+XUFi/fx+6G5+yqLCPtBi/tU
TTX7Xwj3QVIFrtni4fc1iwj3L4vaO4v7HwiLhQWLODOR+1tyCPtjcft4XIv7lAiL+3D3PfsQ92iL
CKr3MxX7Gosqx4v3CAiL9xP3B7X3F5wI0JT3WJ+prgiL+y8Fi/sd+wP7Gvtbiwj3TxwEnBXti8Xd
j/cSCPsPiwWEUXt0aosISItF4COLCCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDvkE+GxxFfdQ
i/dI68D3DAjV+xf3KTj3V4sI93yL9zr3Cb/3Pgj7Q7gFYPsGKFH7GYsI+1eL+x33FYL3fQj5vYsF
i9YFi/gx+4v3JvuBiwj7OYv7D0Y8+wgIPPcx+zWn+weLCPtBi/tUTTX7Xwj3QVIFrtnj4fc0iwj3
L4vYOov7HgiLIgX7iIsF+2+L+5U+i/uTCIv7cPc9+xD3aYsI9+b4oBWLLQWL+x37Afsa+1uLCPsa
iyrHi/cICIv3FPcfyPcyiwj4J/csFZb3PvcM9yz3VYsI90mL9wn7HIz7TggOivk5cxX3q4v3Vvd0
i/f4CIv39vtX93L7q4sI+26LRvsaZlAIfYsFi/i7BftIiwWLHPouBfdCiwWL90EFn4sFsE3W+xv3
aYsIcPc1Fftfi/sD90CL940Ii/eL9wD3Ovdiiwj3aIv0+0mL+3wIi/t/+wD7TvtliwgOivk5cxX3
q4v3Vvd0i/f4CIv39vtX93L7q4sI+26LRvsaZlAIfYsFi/i7BftIiwWLHPiMBfdIiwWL+OMFmYsF
sE3W+xv3aYsIcPc1Fftfi/sD90CL940Ii/eL9wD3Ovdiiwj3aIv0+0mL+3wIi/t/+wD7TvtliwgO
Nvj5cxX3b4v3RvcLx/dbCPtAvAVq+w0lNvsqiwj7c4sk91eL93AIi/dz8vdY93OLCPcni+85rPsH
CPdBvAVO91f7RPcG+2yLCPvEi/th+3qL+/IIi/vt92H7e/fEiwgONviK/DYV9wuLBfc0i9K/i/cK
CIv3AFC8+xaQCIvLBfdYnPcw9wfC90wI+0C8BWr7DSU2+yqLCPtziyT3V4v3cAiL93Py91j3c4sI
9yeL7zms+wcI90G8BU73V/tE9wb7bIsI+8SL+2H7eov78giL+9j3Sft096ZyCHb7NQXdiwXUi6R7
i1oIi1pyekKLCPsKiwUONvj5cxX3b4v3RvcLx/dbCPtAvAVq+w0lNvsqiwj7c4sk91eL93AIi/dz
8vdY93OLCPcni+85rPsHCPdBvAVO91f7RPcG+2yLCPvEi/th+3qL+/IIi/vt92H7e/fEiwg8HAUI
FfcniwX3Vve6BftdiwUONvj5cxX3b4v3RvcLx/dbCPtAvAVq+w0lNvsqiwj7c4sk91eL93AIi/dz
8vdY93OLCPcni+85rPsHCPdBvAVO91f7RPcG+2yLCPvEi/th+3qL+/IIi/vt92H7e/fEiwj7JBwF
GhX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDjb4+XMV92+L90b3C8f3Wwj7QLwF
avsNJTb7KosI+3OLJPdXi/dwCIv3c/L3WPdziwj3J4vvOaz7Bwj3QbwFTvdX+0T3Bvtsiwj7xIv7
Yft6i/vyCIv77fdh+3v3xIsIixwFLRXQi8TAi80Ii81SwEaLCEeLUlaLSQiLScRWz4sIDjb4+XMV
92+L90b3C8f3Wwj7QLwFavsNJTb7KosI+3OLJPdXi/dwCIv3c/L3WPdziwj3J4vvOaz7Bwj3QbwF
TvdX+0T3Bvtsiwj7xIv7Yft6i/vyCIv77fdh+3v3xIsI+yQcBi4V+0WLBYuCBfd/+58F9z+LBfeA
958Fi5QF+0eLBfsi+0MFDor41XMV92mL1vcbsMkIn4sFi/tBBfdCiwWLHAXSBftIiwWL/LsFfYsF
ZsZG9xr7bosI+6uL+1f7cov79giL+/j3Vvt096uLCKb3NRX7ZYv7APdOi/d/CIv3fPT3Sfdoiwj3
Yov3APs6i/uLCIv7jfsD+0D7X4sIDor41XMV92mL1vcbsMkIn4sFi/tBBfdCiwWLHATTBfcoiwWL
9x4F+yiLBYv3CQX7SIsFi/sJBfvSiwWL+x4F99KLBYv7vAV9iwVmxkb3Gvtuiwj7q4v7V/tyi/v2
CIv7+PdW+3T3q4sIpvc1Fftli/sA906L938Ii/d89PdJ92iLCPdii/cA+zqL+4sIi/uN+wP7QPtf
iwgO91v41XMV92mL1vcbsMkIn4sFi/tBBfdCiwWLHAXSBftIiwWL/LsFfYsFZsZG9xr7bosI+6uL
+1f7cov79giL+/j3Vvt096uLCKb3NRX7ZYv7APdOi/d/CIv3fPT3Sfdoiwj3Yov3APs6i/uLCIv7
jfsD+0D7X4sI+Qj6qRX3FIsFv/gOBftIiwUOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7
Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3
P/cJ9yv3VIsI90yL8vsYnPtSCA5O+QhzFfd5i/c79we/9z0I+0K7BWH7BihR+xiLCPtai/sc9xSC
934I+byLBYvWBYv4MfuO9yb7gYsI+8WL+1r7g4v76wiL++z3XPt699iLCPvp+TYVlvc/9wn3K/dU
iwj3TIvy+xic+1II/Jr5HxXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiL
zFbASosISYtWVotKCItKwFXNiwgOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7Wov7HPcU
gvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3P/cJ9yv3
VIsI90yL8vsYnPtSCPwP+PoV9yiLBfsg97oF+12LBQ5O+QhzFfd5i/c79we/9z0I+0K7BWH7BihR
+xiLCPtai/sc9xSC934I+byLBYvWBYv4MfuO9yb7gYsI+8WL+1r7g4v76wiL++z3XPt699iLCPvp
+TYVlvc/9wn3K/dUiwj3TIvy+xic+1II/Bf4+hX3J4sF91b3ugX7XYsFDk75CHMV93mL9zv3B7/3
PQj7QrsFYfsGKFH7GIsI+1qL+xz3FIL3fgj5vIsFi9YFi/gx+473JvuBiwj7xYv7WvuDi/vrCIv7
7Pdc+3r32IsI++n5NhWW9z/3Cfcr91SLCPdMi/L7GJz7Ugj8WPkMFfck90MF9yL7QwX3R4sFi5QF
+4D3nwX7P4sF+3/7nwWLggUOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7Wov7HPcUgvd+
CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3P/cJ9yv3VIsI
90yL8vsYnPtSCGz53RX8vosFi/siBfi+iwUOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7
Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3
P/cJ9yv3VIsI90yL8vsYnPtSCPvI+QUV9zeL9xP3EYv3Mgj7GIsFizBJSy+LCC+LScuL5gj7GIsF
i/sz9xT7EPc2iwgOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7Wov7HPcUgvd+CPm8iwWL
1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3P/cJ9yv3VIsI90yL8vsY
nPtSCPvI+R8V0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA5O+QhzFbWLtI+xkghQOmVDiz8I
i/sR9Eb3FosI3YvGprOiCFD3FQVyfGx+ZosIU4twqYu8CIv3Avcz9wnZ93EIjZGNkY2RCPtCuwVh
+wYoUfsYiwj7Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfY
iwj76fk2FZb3P/cJ9yv3VIsI90yL8vsYnPtSCA5O+QhzFfd5i/c79we/9z0I+0K7BWH7BihR+xiL
CPtai/sc9xSC934I+byLBYvWBYv4MfuO9yb7gYsI+8WL+1r7g4v76wiL++z3XPt699iLCPvp+TYV
lvc/9wn3K/dUiwj3TIvy+xic+1II/Fj6IBX7RYsFi4IF93/7nwX3P4sF94D3nwWLlAX7R4sF+yL7
QwUO/IX5OvryFfuWiwWL9wEFi/cAu8X3A4sIvYungJ6FCL33LgVwl1OdNosI+zeL+y8oi/tWCIv7
KQX7cIsFi/suBfdwiwWL/lgF90iLBYv6WAX3losFDvz39zKLFfdIiwWLHATLBYv3ALvF9wOLCL2L
p4CehQi99y4FcJdTnTaLCPs3i/svKIv7VggOjPj3/E4V96SL92v3EIv3tQiLHAR7BftDiwWL+0cF
eosFZcdD9xn7bIsI+6uL+1n7cov77giL+/P3YPtX96CLCPdsi9L3D7HLCJyLBYv7dAWL+0z7FTn7
RosI+1mLRe9czAj7Ji0F0PsP9yMi94yLCIb5ABX7Zov7Afc0i/d6CIv3c/X3SPdpiwj3Yov3APs6
i/uBCIv7iPsD+yb7X4sIDoz49/xOFfeki/dr9xCL97UIixwEewX7Q4sFi/tHBXqLBWXHQ/cZ+2yL
CPuri/tZ+3KL++4Ii/vz92D7V/egiwj3bIvS9w+xywiciwWL+3QFi/tM+xU5+0aLCPtZi0XvXMwI
+yYtBdD7D/cjIveMiwiG+QAV+2aL+wH3NIv3egiL93P190j3aYsI92KL9wD7Oov7gQiL+4j7A/sm
+1+LCPsl+uQV9yT3QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ6M+Pf8ThX3pIv3a/cQ
i/e1CIscBHsF+0OLBYv7RwV6iwVlx0P3Gftsiwj7q4v7Wftyi/vuCIv78/dg+1f3oIsI92yL0vcP
scsInIsFi/t0BYv7TPsVOftGiwj7WYtF71zMCPsmLQXQ+w/3IyL3jIsIhvkAFftmi/sB9zSL93oI
i/dz9fdI92mLCPdii/cA+zqL+4EIi/uI+wP7JvtfiwiK+t0V9zeL9xP3EYv3Mgj7GIsFizBJSy+L
CC+LScuL5gj7GIsFi/sz9xT7EPc2iwgOjPj3/E4V96SL92v3EIv3tQiLHAR7BftDiwWL+0cFeosF
ZcdD9xn7bIsI+6uL+1n7cov77giL+/P3YPtX96CLCPdsi9L3D7HLCJyLBYv7dAWL+0z7FTn7RosI
+1mLRe9czAj7Ji0F0PsP9yMi94yLCIb5ABX7Zov7Afc0i/d6CIv3c/X3SPdpiwj3Yov3APs6i/uB
CIv7iPsD+yb7X4sIivr3FdCLxMCLzQiLzVLARosIR4tSVotJCItJxFbPiwgOjPj3/E4V96SL92v3
EIv3tQiLHAR7BftDiwWL+0cFeosFZcdD9xn7bIsI+6uL+1n7cov77giL+/P3YPtX96CLCPdsi9L3
D7HLCJyLBYv7dAWL+0z7FTn7RosI+1mLRe9czAj7Ji0F0PsP9yMi94yLCIb5ABX7Zov7Afc0i/d6
CIv3c/X3SPdpiwj3Yov3APs6i/uBCIv7iPsD+yb7X4sIO/qyFfcyiwWL9wwFi+Grzr/bCPsB0QVP
TkIgi/sSCA5f9+b5MhWL91P3DfcB9zWLCPcwi+ski/tACIv9SwX3SYsFi/laBYv3r/st9x/7dosI
+yaL+wlQQvspCIv4ygX7SIsFixz6LgX3SIsFDl/35vkyFYv3U/cN9wH3NYsI9zCL6ySL+0AIi/1L
BfdJiwWL+VoFi/ev+y33H/t2iwj7Jov7CVBC+ykIi/fLBffRiwWL9x4F+9GLBYv3CQX7SIsFi/sJ
BfspiwWL+x4F9ymLBYsc+y0F90iLBQ5f9+b5MhWL91P3DfcB9zWLCPcwi+ski/tACIv9SwX3SYsF
i/laBYv3r/st9x/7dosI+yaL+wlQQvspCIv4ygX7SIsFixz6LgX3SIsF+34cBnYV9yT3QwX3IvtD
BfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ79i/cyixX3SIsFi/ryBftIiwXm90sV0IvEwIvNCIvN
UsBGiwhHi1JWi0kIi0nEVs+LCA79i/cyixX3SIsFi/ryBftIiwUO/Yv3MosV90iLBYv68gX7SIsF
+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
SIsFi/laBYv3r/ss9x/7dosI+yqL+wxMQ/syCIr3YwX7QYsFi/7yBfdIiwX3DxwGFhX7RYsFi4IF
93/7nwX3P4sF94D3nwWLlAX7R4sF+yL7QwUOcPj5cxX3xYv3Yvd7i/ftCIv38vti93r7xYsI+8SL
+2H7eov78giL++33Yft798SLCIv3NRX7c4sk91eL93AIi/dz8vdY93OLCPd2i/L7WYv7cgiL+3Ak
+1f7dosIDnD4+XMV98WL92L3e4v37QiL9/L7Yvd6+8WLCPvEi/th+3qL+/IIi/vt92H7e/fEiwiL
9zUV+3OLJPdXi/dwCIv3c/L3WPdziwj3dovy+1mL+3IIi/twJPtX+3aLCPtmHASMFcyLwMGLzAiL
zFbASosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA5w+Plz
FffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh+3v3xIsIi/c1FftziyT3V4v3
cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwj3FxwEmBXti8Xdj/cSCPsPiwWEUXt0aosI
SItF4COLCCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDnD4+XMV98WL92L3e4v37QiL9ypl9xRI
7Aj3EPcmBSHlBfsG+xkFOM0hr/sNiwj7xIv7Yft6i/vyCIv7Ja/7EMsrCPsN+yIF9jEF9wH3EwXe
R/cAZfcPiwiL9zUVNotIp1e6CPh8+NAFqUeaO4s3CIv7cCT7V/t2iwj7sfdXFW/MfteL2giL93Py
91j3c4sI3ovNcb5eCA5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh
+3v3xIsIi/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwhE+vsV9yiL
Bfsg97oF+12LBQ5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh+3v3
xIsIi/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwg8+vsV9yeLBfdW
97oF+12LBQ5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh+3v3xIsI
i/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwj7JBwEeRX3JPdDBfci
+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDnD4+XMV98WL92L3e4v37QiL9/L7Yvd6+8WLCPvE
i/th+3qL+/IIi/vt92H7e/fEiwiL9zUV+3OLJPdXi/dwCIv3c/L3WPdziwj3dovy+1mL+3IIi/tw
JPtX+3aLCPepHAVKFfy+iwWL+yIF+L6LBQ5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7
Yft6i/vyCIv77fdh+3v3xIsIi/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7
V/t2iwiLHARyFfc3i/cT9xGL9zII+xiLBYswSUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDnD4
+XMV98WL92L3e4v37QiL9/L7Yvd6+8WLCPvEi/th+3qL+/IIi/vt92H7e/fEiwiL9zUV+3OLJPdX
i/dwCIv3c/L3WPdziwj3dovy+1mL+3IIi/twJPtX+3aLCPeB+vsV93H3ugX7XYsF+zz7ugX7SIsV
9z73ugX7XIsF+wn7ugUO+az4+XMV91CL9yvj4/cpCOL7KfctM/ddiwj3eYv3O/cHv/c9CPtCuwVh
+wYoUfsYiwj7Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPtPi/snMTX7KQg09yv7K+P7UYsI
+8SL+2H7eov78giL++33Yft798SLCIv3NRX7c4sk91eL93AIi/dz8vdY93OLCPd2i/L7WYv7cgiL
+3Ak+1f7dosI+KP4lRWW9z/3Cfcr91SLCPdMi/L7GJz7UggOivcy/DYV90iLBYv44wWZiwWwTdb7
G/dpiwj3q4v3Vvd0i/f4CIv39vtX93L7q4sI+26LRvsaZlAId4sFi/dHBftCiwX4gP5pFftfi/sD
90CL940Ii/eL9wD3Ovdiiwj3aIv0+0mL+3wIi/t/+wD7TvtliwgOivrc/DYVixwGAAX7QosFi/tH
BXeLBWbGRvca+26LCPuri/tX+3KL+/YIi/v491b7dPeriwj3aYvW9xuwyQiZiwWL/OMF+8z4vxX7
ZYv7APdOi/d/CIv3fPT3Sfdoiwj3Yov3APs6i/uLCIv7jfsD+0D7X4sIDvx49zKLFfdIiwWL+VAF
i/cr9wr3Afc1iwi7i7yDlokIi/dJBXaMX41xiwj7GYv7CEBi+wUIf4sFi/dABftCiwUO/Hj3MosV
90iLBYv5UAWL9yv3CvcB9zWLCLuLvIOWiQiL90kFdoxfjXGLCPsZi/sIQGL7BQh/iwWL90AF+0KL
BfdS9yYV9yeLBfdW97oF+12LBQ78ePcyixX3SIsFi/lQBYv3K/cK9wH3NYsIu4u8g5aJCIv3SQV2
jF+NcYsI+xmL+whAYvsFCH+LBYv3QAX7QosFNRz5tRX3HosF9xP4CwX7TIsFDvx49zKLFfdIiwWL
+VAFi/cr9wr3Afc1iwi7i7yDlokIi/dJBXaMX41xiwj7GYv7CEBi+wUIf4sFi/dABftCiwX3EfhM
FftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ77QviucxX3mov3R/cji/dYCIv3LSzw
+1+7CPs9swX7F6pSuYveCIvo79D3GYsI9ySLyj2qOwj3N7UFWPcx+w33BPt6iwj7gov7RPsai/tU
CIv7Mewn919bCPdOXwX3AnHBWIs+CIsvJz77MIsI+xqLMMJr9w8I+z9iBbP7Vfc0Jfd6iwgO+0L4
rnMV95qL90f3I4v3WAiL9y0s8Ptfuwj7PbMF+xeqUrmL3giL6O/Q9xmLCPcki8o9qjsI9ze1BVj3
MfsN9wT7eosI+4KL+0T7Gov7VAiL+zHsJ/dfWwj3Tl8F9wJxwViLPgiLLyc++zCLCPsaizDCa/cP
CPs/YgWz+1X3NCX3eosISxwFCBX3J4sF91b3ugX7XYsFDvtC+K5zFfeai/dH9yOL91gIi/ctLPD7
X7sI+z2zBfsXqlK5i94Ii+jv0PcZiwj3JIvKPao7CPc3tQVY9zH7DfcE+3qLCPuCi/tE+xqL+1QI
i/sx7Cf3X1sI905fBfcCccFYiz4Iiy8nPvswiwj7Goswwmv3Dwj7P2IFs/tV9zQl93qLCPsVHAUa
Ffck90MF9yL7QwX3R4sFi5QF+4D3nwX7P4sF+3/7nwWLggUO+0L4S/w2FfcLiwX3NIvSv4v3CgiL
9wBQvPsWkAiLzAX3eKD3K/cbi/dICIv3LSzw+1+7CPs9swX7F6pSuYveCIvo79D3GYsI9ySLyj2q
Owj3N7UFWPcx+w33BPt6iwj7gov7RPsai/tUCIv7Mewn919bCPdOXwX3AnHBWIs+CIsvJz77MIsI
+xqLMMJr9w8I+z9iBbH7SfciJvdkfwh2+zMF3YsF1Iuke4taCItacnpCiwj7CosFDvtC+K5zFfea
i/dH9yOL91gIi/ctLPD7X7sI+z2zBfsXqlK5i94Ii+jv0PcZiwj3JIvKPao7CPc3tQVY9zH7DfcE
+3qLCPuCi/tE+xqL+1QIi/sx7Cf3X1sI905fBfcCccFYiz4Iiy8nPvswiwj7Goswwmv3Dwj7P2IF
s/tV9zQl93qLCPsVHAYuFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ6S90iLFfdK
iwWL+uQFi/ch9wHt9yqLCPcxi+z7AYv7HQiL+xgx+xD7JIsIMIsFi/s+BfcViwX3Q4v3AvsAi/sr
CIv7Iycl+y+LCPs5iwWL+zsF9zmLBfeci/dB90GL94EIi/dh+xb3IftVngiLmQX3Irzn9w2L9zoI
i/eD+1L3JvuPiwj7lIv7SPsti/uOCA783fjq+vIV+3qLBYv3ngX7SIsFi/ueBfs8iwWL+y4F9zyL
BYv9RAWL+0v3BiD3VYsIuYu+krCYCGb3LAVthWSFdIsILItmt4vvCIv5NgX3eosFDvzd+Or5hRX7
eosFi/dnBfd6iwWL9y4F+3qLBYv3ngX7SIsFi/ueBfs8iwWL+y4F9zyLBYv7ZwX7PIsFi/suBfc8
iwWL+9cFi/tL9wYg91WLCLmLvpKwmAhm9ywFbYVkhXSLCCyLZreL7wiL98kF93qLBQ783fdQHAVo
FYv7ngX7PIsFi/suBfc8iwWL/UQFi/sj0Sv3DmcIc/tLBd2LBdSLpHuLWgiLWnJ6QosI+wqLBYsi
BfcLiwX3NIvSv4v3CgiL9wBQvPsWkAiL0wWQi4+LkIsIuYu+krCYCGb3LAVthWSFdIsILItmt4vv
CIv5NgX3eosFi/cuBft6iwWL954FDvx591AcBWgVi/ueBfs8iwWL+y4F9zyLBYv9RAWL+0v3BiD3
VYsIuYu+krCYCGb3LAVthWSFdIsILItmt4vvCIv5NgX3eosFi/cuBft6iwWL954F9wj7FhX3FIsF
v/gOBftIiwUOX/itfRX3J4v3DsfU9zcIi/tlBfdCiwWL+vIF+0mLBYv9MgWL+1P7DfsB+zSLCPsw
iyryi/dACIv5SwX7SIsFi/1aBYv7r/ct+x/3dosIDl/4rX0V9yeL9w7H1Pc3CIv7ZQX3QosFi/ry
BftJiwWL/TIFi/tT+w37Afs0iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf93aLCPsiHAUj
FcyLwMGLzAiLzFbASosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rA
Vc2LCA5f+K19Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsFi/0yBYv7U/sN+wH7NIsI+zCLKvKL
90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwj3WxwFLxXti8Xdj/cSCPsPiwWEUXt0aosISItF4COL
CCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDlT3Mvw2FfdIiwWL+M0FyfsW9w5m4YsI5Yv3FbTG
9yMIp/sC5FH3K4sIr4sFi/cvBW6LBTuLb6SL1AiL+fUF+0iLBYv9OgWL+2T7BDL7LIsI+yuL+wzj
i/dlCIv5OgX7SIsFDl/4rX0V9yeL9w7H1Pc3CIv7ZQX3QosFi/ryBftJiwWL/TIFi/tT+w37Afs0
iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf93aLCIgcBP4V9yiLBfsg97oF+12LBQ5f+K19
Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsFi/0yBYv7U/sN+wH7NIsI+zCLKvKL90AIi/lLBftI
iwWL/VoFi/uv9y37H/d2iwiAHAT+FfcniwX3Vve6BftdiwUOX/itfRX3J4v3DsfU9zcIi/tlBfdC
iwWL+vIF+0mLBYv9MgWL+1P7DfsB+zSLCPswiyryi/dACIv5SwX7SIsFi/1aBYv7r/ct+x/3dosI
PxwFEBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDl/4rX0V9yeL9w7H1Pc3CIv7
ZQX3QosFi/ryBftJiwWL/TIFi/tT+w37Afs0iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf
93aLCPftHAXhFfy+iwWL+yIF+L6LBQ5f+K19Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsFi/0y
BYv7U/sN+wH7NIsI+zCLKvKL90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwjPHAUJFfc3i/cT9xGL
9zII+xiLBYswSUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDl/4rX0V9yeL9w7H1Pc3CIv7ZQX3
QosFi/ryBftJiwWL/TIFi/tT+w37Afs0iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf93aL
CM8cBLMV9yWL9wr3BIv3IAiL9x/7CvcE+yWLCPsli/sK+wSL+x8Ii/sg9wr7BPcliwiL9xIVRotT
w4vRCIvQwsPRiwjRi8NTi0YIi0VTU0WLCA5f+K19Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsF
i/0yBYv7U/sN+wH7NIsI+zCLKvKL90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwj3xRwE/hX3cfe6
BftdiwX7PPu6BftIixX3Pve6BftciwX7Cfu6BQ5f+K19Ffcni/cOx9T3NwiL+1UFh4sF+wFCTTGL
LAiL+xH0RvcWiwjdi8ams6IIUPcVBXJ8bH5miwhTi3Cpi7wIi9/bx+PJCIv68gX7SYsFi/0yBYv7
U/sN+wH7NIsI+zCLKvKL90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwgOI/h1ixX3UYsF+D/68gX7
WYsF+4L9KwVoKnEpci4Icehx7WjsCPuC+SsF+1mLBQ74OfgtixX3R4sF9yX4jgWv9xGu9yCt9yII
rfsjrfscsPsUCPcl/I4F90eLBffn+vIF+1OLBfsc/HwFafsOZvshZvs/CGj3QWf3Imv3Cwj7GPh8
BftUiwX7Gvx8BWn7EGf7I2f7Pghm90Zl9yJr9wkI+xz4fAX7U4sFDvg5+C2LFfdHiwX3JfiOBa/3
Ea73IK33Igit+yOt+xyw+xQI9yX8jgX3R4sF9+f68gX7U4sF+xz8fAVp+w5m+yFm+z8IaPdBZ/ci
a/cLCPsY+HwF+1SLBfsa/HwFafsQZ/sjZ/s+CGb3RmX3Imv3CQj7HPh8BftTiwX5BPc4Ffck90MF
9yL7QwX3R4sFi5QF+4D3nwX7P4sF+3/7nwWLggUO+x3MixX3ZIsF9zr3jwW9163PrcoIsEywR7w/
CPc4+48F92WLBfwc+MgF+Ar4vgX7YosF+yL7bQVXPGlDZ0gIZM5l01jaCPsf920F+2aLBfgG/LQF
DiP3IPwpFZ6CvH/Liwj3Mov3ANzP90YI+H8cBQUF+1iLBfuE/SsFaCpxKnIuCHHocuto7Qj7gvkr
BftZiwX4P/74BWsuBVT7NDxz+wKoCHiQBQ4j9yD8KRWegrx/y4sI9zKL9wDcz/dGCPh/HAUFBftY
iwX7hP0rBWgqcSpyLghx6HLraO0I+4L5KwX7WYsF+D/++AVrLgVU+zQ8c/sCqAh4kAX3SBwGDhXM
i8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiLzFbASosISYtWVotKCItKwFXN
iwgOI/cg/CkVnoK8f8uLCPcyi/cA3M/3Rgj4fxwFBQX7WIsF+4T9KwVoKnEqci4Icehy62jtCPuC
+SsF+1mLBfg//vgFay4FVPs0PHP7AqgIeJAF98scBekV9yeLBfdW97oF+12LBQ4j9yD8KRWegrx/
y4sI9zKL9wDcz/dGCPh/HAUFBftYiwX7hP0rBWgqcSpyLghx6HLraO0I+4L5KwX7WYsF+D/++AVr
LgVU+zQ8c/sCqAh4kAX3ihwF+xX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDvsQ
9xKLFfoDiwWL9zsF/QmLBYuWBfj1+bEFi/cjBf3biwWL+zsF+POLBYuABf0H/boFDvsQ9xKLFfoD
iwWL9zsF/QmLBYuWBfj1+bEFi/cjBf3biwWL+zsF+POLBYuABf0H/boF9/L6/hX3J4sF91b3ugX7
XYsFDvsQ9xKLFfoDiwWL9zsF/QmLBYuWBfj1+bEFi/cjBf3biwWL+zsF+POLBYuABf0H/boF+EEc
BI8V0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA77EPcSixX6A4sFi/c7Bf0JiwWLlgX49fmx
BYv3IwX924sFi/s7BfjziwWLgAX9B/26BfexHAWQFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftH
iwX7IvtDBQ669zwcBdIVixz6LgX3VIsFi/fZBfeviwX304v3RPdUi/eCCIv3gPtE91T704wI+6+M
BYv3xQWL/nsVi/ijBfeviwX3YIv3AySL+zgIi/s4+wMr+2CLCA5N+lscBYcVW/cCBfuM+wwFNNMv
xjC4CEL7EQXWZcxixWAI+2UmBbr7AgX3mvcTBfcg+xfY+yG2+wkIe4sFWuAk8Ps7iwj7jYv7Wvtw
i/vPCIv7zPdU+3T3wYsI97yL91j3aIv3/AiL99T7H/eY+033UQj7Oxz7YxX7cYsv90mL91gIi/di
8vdI92aLCPd0i+f7Zov7TwiL+2H7Afs1+2OLCA7G+On7bhX3DIsFi/dWBffHoPdC90iL93kIi/eq
+5rl+zS3CFCbBYv4jQX3Knz3Ajua+xYI906LBYL3aftL9zj7oZ0Ii/dbBfsMiwWL+14F+5By+0/7
NIv7egiL+1r3IPsP94RHCMZ6BYv8rgX7KZv7ENl+9ykI+1eLBZv7fvdF+zX3tHgI9wz3PxWL+IwF
jIsF9zNe9xxWi/skCIv7I/sQJ/tAeAj7DPllFfsAqvsmxov3IgiL9w/u6fcvoAgONvizixX3CosF
i/c8BfdZm/cw9wjD90wI+0C8BW77ADc8+xB7CIv50AX3DXvdP6glCPdBvAVT90j7L/cD+1abCIv3
PgX7CosFi/tABfudavtC+3GL+9YIi/vS90L7cfedagiL9zgV+0OwOvdDi/dYCIv3Wtz3RfdDsAgO
+xX3gxwF0hX7ZYsF+AX9fgX7lIsFi/scBffXiwWOhQWL+yYF+9qLBYv7HAX32osFi/vUBfdRiwWL
99QF99iLBYv3HAX72IsFi/cmBY6RBffViwWL9xwF+5KLBfgG+X4F+2aLBfvX/VgFh4sFDof3AosV
+ZaLBfdGi9zki/dFCIu6Bfs9iwWLTQWLT3RzTosI/MWLBdKvxsqI9giC970F+HKLBYv3KgX8d4sF
hPd/BYb3NuT3EvdTiwj3I4vlMaX7Iwj3QacFaPd1+z/3J/t3iwj7sIv7Rftbk/uZCJL7egX7KYsF
i/sqBfcuiwWU+8QFj/sWWkb7CosIDvcC+sL6VxX9CIsFxPeH9y/3FPdViwj3FIv1U+Q7CNT3MwX7
APD7Hr/7KosI+8CL+3f7YEj76wj7KIsFVvslBfdLiwWKc4pyi3IIi3OMc4xzCPsWiwVW+ycF912L
Bc776vd3+1/3wIsI9ymL9yK88OsIQPcxBTlGIVL7FYsI+1SL+y/3E1L3hgj4RYsFzvcnBfyeiwWK
ooqji6QIi6SMpIyjCPjZiwUOsPkadxX34Yv3U/eri/h5CIv4d/tW96/73osI+96L+1b7r4v8dwiL
/Hr3VPuq9+CLCIv3OhX7bov7D/dwi/gOCIv4D/cP93L3bosI926L9w/7cYv8EAiL/A77D/tw+26L
CA78OvkhHAXSFft9iwX72PuDBYv7YAX3/PefBZWLBYsc+t4F90+LBQ6F9y6LFfpJiwWL9zsF/UOL
BYuXBffa9+8F95v3rNT3E4v3NQiL9337UfdL+56LCPudi/tc+0eL+5wI90qLBYv3PPcA9wL3PosI
9zOL9w0qi/swCIv7HTcl+zn7Rwj8g/ytBQ6V+Q93Ffe4i/ds90mL94gIi/dQ+wP3HvtSqgiLlwX3
LLjq9w+L9zwIi/do+z73UPuqiwj7mov7avs1g/t+CPdLiwWR9yX3H+D3LIsI9zaL8yqL+ygIi/su
+wwn+0KLCPsNiwWL+zkF9w2LBfdxi/cR+wWL+zUIi/sv+xwi+0+LCPs+i/sa4oD3Igj7VIsFlfuA
92T7NPe4iwgOz/cM98MV+VGLBYv7wwX3SosFi/fDBfdeiwWL9zsF+16LBYv6kAX7e4sF/SD+nAX5
UpcV/IeLBYuXBfh7+ZYFl4sFDoH5BncV97OL92b3Zov3sgiL97T7Xfdn+6WLCCSLKGdOWAiDiwW+
+EcF+QSLBYv3OwX9pIsFM/12BfdGdQXGuPOs54sI90+L9xz7I4v7VAiL+1H7F/sd+0iLCPsqi/sO
63/3GQj7TIsFlft491j7PPeaiwgOmvkadxX3xIv3Wvdzi/eqCIv3tPto92H7k4sI+y+L+xhBO/sQ
CH+LBYv3+vce92T3eYsI9y+L6Cms+xUI906LBWf3fvtJ9zX7josI++aL+2X7vov8oAiL/Ln3p/sz
942LCIv3OxX7S4v7Gvcwi/dECIv3Qvch9zD3SYsI90iL9xn7Jov7SgiL+077H/so+0eLCA4r91yL
FfdciwX5KRwFIQWL90UF/leLBYv7OwX5kIsFi38FDpf5DXcV98CL92j3QYv3hwiL91D7Ffc0+zap
CIuTBfchsOn3HYv3MgiL93f7V/c9+5mLCPudi/tU+z2L+3cIi/sy5/sd9yVmCIuDBfs7bfsQ+zSL
+1AIi/uH92T7QffDiwiL9zkV+12L+w/yi/cyCIv3Ofcc9wr3UIsI90yL9x77Cov7OQiL+zL7EST7
WYsIi/lTFfs1i/sE8Iv3KwiL9yn3AOz3OYsI9zaL9wIqi/spCIv7K/sHJvsxiwgOmvjvdxX35Yv3
ZPe9i/ijCIv4uPun9y77iY8I+8aQ+1z7d4v7qgiL+7P3aPti95WLCPcwi/cX2Nv3DgiXiwWL+/37
IPtj+3eLCPsxiy7ubPcYCPtQiwWu+4L3Sfs195GLCJv5UxX7SIv7F/cli/dLCIv3TPcd9yj3SIsI
90uL9xv7MYv7PwiL+0P7I/sx+0mLCA7L+Nh3Ffcci/csuu7sCPL7EAX3bYsF+2T3kAXF1cn3EIv3
ZAj7QYsFiyV0MWVACPvT+BcF9wDbBfcI4d3xi/cdCIv3Rfse9yT7dIsI+3GL+yT7IIv7WQiL+xzQ
JvP7EQj7P/sS+w8mi/tRCIv7evdJ+0f3u4sI96v3pRU5QCRiIIsI+zmL+wXui/cnCIvnt9L3D+YI
vrEFqvd9FTzrVtWL5QiL9tfV9wWLCPcAi89HiywIiyI5TlVjCA79Lvdg+HMV90eLBZj6hwX7YIsF
8hz6IRXVi8fHi9UIi9ZPx0GLCECLT0+LQAiLQcdP1osIDv0u91X7/RX3YIsFf/qHBftHiwXj93MV
1ovHx4vWCIvVT8dAiwhBi09Pi0EIi0DHT9WLCA77ZPgT+FUV90mLBYuWBYv3Rby89xXaCPcV2tX3
BIv3NQiL93j7PPc5+5eLCPuAi/tS+ySB+48I91KLBZb3OvcJ0fcKiwj3G4v3ADOL+x8Ii/sIRzoz
Vgj7Hjg3UYv7pQjo/G0V1YvHx4vVCIvWT8dBiwhAi09Pi0AIi0HHT9aLCA77ZPks+TEV+0mLBYuA
BYv7RVpa+xU8CPsVPEH7BIv7NQiL+3j3PPs595eLCPeAi/dS9ySV948I+1KLBYD7OvsJRfsKiwj7
G4v7AOOL9x8Ii/cIz9zjwAj3Ht7fxYv3pQgu+G0VQYtPT4tBCItAx0/ViwjWi8fHi9YIi9VPx0CL
CA78kPdu+PMVi/u44/vF9z77tQj3Q4sF+0D39z33nov3nQiL97jq+AP3L/fPCPtDiwX7KvuL+wD8
Jov72QgO/JDr+6sV90OLBfc797Dm98WL970Ii/fY+wD4KPsq94oI+0OLBfcv+8/q/AOL+7gIi/uV
Qvuc+0X8AQgO/JD3dvurFfgiiwWL9y0F+3aLBYscBhIF93aLBYv3LQX8IosFDvyQ9w/7qxX4IosF
ixwHRAX8IosFi/stBfd2iwWLHPnuBft2iwUO/BL5gvurFYv3KQX7PotX14v3PQiL97AFi/cJZuX7
PK4Ii58F9zytsOSL9wkIi/eyBYv3PcDW9z2KCIv3KwX7sosl+wqL+6UIi/t6BYv7JltL+xyDCGmL
BYv7SgWsiwX3HYK7S4v7JwiL+3gFi/um8fsJ97KLCA78EvcP+6sV97GL8fcJi/emCIv3eAWL9zHC
yvc4jAiL90gFhIsF+zKNVciL9zAIi/d6BYv3pSX3CvuxiwiL+ysF9z6Lv0CL+zwIi/uyBYv7CbAy
9ztpCIt3Bfs7aGYwi/sICIv7sAWL+z1XP/s+iwgO+Wf6qPwfFfcri/dRtueyCGD3IAVQd/s4Uvsz
iwj8hIv7nveqi/iACIv4efei97X4XosI+GKL92771Yv73wiL+9po+yX7JosINYte0YvbCIv5JwX7
MosFizcFgYsFZ74zxPsUiwj7g4v7Qvtdi/ugCIv7rvcd+2z3nosI9yuL4tau4QiTiwWd+xD3Ll/z
iwj3yIuv99mL97EIi/gq+7H4HPy4iwj8yYv75Pvsi/zNCIv84Pfb++D454sIOfjdFftOi0b3PIv3
TQiL9zvr9yP3OIsI90KL50SL+4MIi/uBPfsI+1WLCA61+VuLFfctiwXO+C8F92+LBaT3KgX7b4sF
x/gCBfdyiwWi9ywF+3CLBc74LwX7K4sFR/wvBfwIiwXO+C8F+yuLBUj8LwX7b4sFcvssBfdviwVP
/AIF+3KLBXL7KgX3cosFSPwvBfcriwXO+C8F+AiLBfvv9yoVx/gCBfgIiwVP/AIFDvd5+XZ3Ffcj
i/cXvvLiCPcV+xkF9w73EAX7HvceBc/wsvcQi/ccCIv3ImD3FULzCPcn9ygF+w73EAX7I/snBSba
+xK6+xyLCPsbi/sPXic9CPsi9yQF+wr7EAX3IfslBUEjX/sWi/skCIv7HrP7Ec8lCPsX+xoF9wr7
EAX3FPcWBfE29xVZ9yGLCIv3NhX7g4v7Vvdni/eTCIv3lvdW92T3g4sI94OL91P7ZIv7lgiL+5P7
U/tn+4OLCA78mflIHAYYFfs6iwX8dBz5CAX3OosFDvzS+DccB7IV+zGLBYsc9m4F9zGLBQ79UvdU
+CcVi/0/Bfc9iwWL+T8Fi/rTFfs9iwWL/TsF9z2LBQ78mfii+3QV9zqLBfx0HAb4Bfs6iwUO+835
svljFf0iiwWL+zoF+SKLBQ77e/qU+WMV/pSLBYv7OgX6lIsFDtQcBMz5gBUc+5SLBYv7OgUcBGyL
BQ75rRwIAPljFRz4AIsFi/s6BRwIAIsFDvmtHAgA+WMVHPgAiwWL+zoFHAgAiwUOJPjU96YV90WL
9yP3I4v3RQiL90X7I/cj+0WLCPtFi/sj+yOL+0UIi/tF9yP7I/dFiwgO/WX3NPovFfdiiwXj+MsF
+x6LBQ79Zfc0+i8V9x6LBfcw+MsF+2KLBQ79Ffd8+i8V9yqLBaH4ywX7VosFDvvB93z6LxX3KosF
ofjLBftWiwX3/vzLFfcqiwWh+MsF+1aLBQ779fc0+i8V92KLBeP4ywX7HosF92j8yxX3YosF4/jL
BfseiwUO+/X3NPovFfceiwX3MPjLBftiiwX3rPzLFfceiwX3MPjLBftiiwUO/B33DPv7FfceiwX3
MPjLBftiiwX3rPzLFfceiwX3MPjLBftiiwUO/Y33DPv6FfceiwX3MPjLBftiiwUO/WX4CvovFTP4
ywX7YosF9zD8ywUO/S33FPv7FfceiwX3MPjLBftiiwUO/S33u34V1ovHx4vWCIvWT8dAiwhAi09P
i0AIi0DHT9aLCA74l/e7fhXWi8fHi9YIi9ZPx0CLCECLT0+LQAiLQMdP1osI+OKLFdaLx8eL1giL
1k/HQIsIQItPT4tACItAx0/Wiwj44osV1ovHx4vWCIvWT8dAiwhAi09Pi0AIi0DHT9aLCA79Lfe7
fhXWi8fHi9YIi9ZPx0CLCECLT0+LQAiLQMdP1osIi/m9FdaLx8eL1giL1k/HQIsIQItPT4tACItA
x0/WiwgO/RH3FPv7FfceiwX3MPjLBftiiwX2+OAV1ovHx4vWCIvWT8dAiwhAi09Pi0AIi0DHT9aL
CA79Lfe7+NEV1ovHx4vWCIvWT8dAiwhAi09Pi0AIi0DHT9aLCA5N+In3JBX3YosF/B74bAX4Hvhs
BftiiwX8JfxsBfm7/GwV92KLBfwe+GwF+B74bAX7YosF/CX8bAUOTdv3JBX3YosF+CX4bAX8Jfhs
BftiiwX4HvxsBZf8bBX3YosF+CX4bAX8JfhsBftiiwX4HvxsBQ7v90L4nBX6RPxwBYv3VgX9XPfm
BYuXBflc9+YFi/dYBf5E/HAFDu8cBJ34nBWL9xIF/kT4cAWL+1gF+Vz75gWLfwX9XPvmBYv7VgUO
7/d2968V+hyLBYv3OgX+HIsFi/egFfociwWL9zoF/hyLBQ7v+OXvFfc9iwWL+CgF+CKLBYv3MwX8
IosFi/gnBfs9iwWL/CcF/CKLBYv7MwX4IosFDu/6nvcEFfcI9wgF+/b39gX39vf2BfsI9woF+/b7
9wX79vf3BfsI+woF9/b79gX79vv2BfcI+wgF9/b39gUO7xwEe/kwFf49iwWL+z4F+j2LBfxq9+AV
1IvGxYvWCIvTUMdCiwhBi1BPi0MIi0DHUdSLCIv9ihXUi8bGi9UIi9NQxkKLCEKLT1CLQwiLQcdQ
1IsIDu/3YvkmFfgYiwWL+7oF9z2LBYv3ugX4F4sFi/c8BfwXiwWL97sF+z2LBYv7uwX8GIsFi/2J
FfpEiwWL9zwF/kSLBQ7v9zz4SxX3OIsFifcTxL3Ziwi9i6x1000I8jLUYPCLCPcni/cm6Ij3iwj7
OIsFi/sIWE45iwhYi2miRcgI+wDpRLIpiwj7KYv7JS6P+4wIDu/6D/fPFfc9iwWL+EIF/diLBYv7
MwX5L4sFDvvV+jqLFf46iwWL+zoF+jqLBQ77tt35whX3R4sF92v4awWYiwX3bfxrBfdFiwX7wfkJ
BftbiwUO+3n4TfkgFfckiwV/99EF95/7PwXT9xIF+673JgX3rvcmBUP3FAX7n/s/BZf30QX7JIsF
mPvRBfug9z8FQ/sUBfeu+yYF+677JgXT+xIF96D3PwUO9wv5QvfuFffWi/eY95mL99UIi/fV+5j3
mfvWiwj71Yv7mfuZi/vVCIv71feZ+5n31YsIi/chFfuHi/ta91mL94gIi/eI91r3WfeHiwj3iIv3
WftZi/uICIv7iPtZ+1n7iIsI+2H3RxX3DIsFi/dKBfcHiwXp+0oF9xiLBfsB92UFuqizwYvVCIv3
ByjCR4sI+6SLBfcM+50Vi/dGBfcCiwWoi7x4i0sIi0tcbGqLCA74/fo8dBX4PIv37Pfsi/g8CIv4
PPvs9+z8PIsI/DyL++z77Iv8PAiL/Dz37Pvs+DyLCIv3QhX73Iv7nveei/fcCIv33Pee95733IsI
99yL9577nov73AiL+9z7nvue+9yLCPw8+OUVi/uC91X7VveDiwj3Y4v3MvcmpvdWCPtEiwV3JzdF
+wSLCPsli/sL9wmL9yUIi/cm9wv3Cvcliwj3BIvvRJ8oCPdEiwVv91X7Qfcl+2OLCPuDi/tV+1WL
+4MIDof55/pOFb+LBfcx9/wFi/v8BeyLBYv4rAX7CYsF+zj8GwX7N/gbBfsIiwWL/KwF6osFi/f9
BfxU+/0V7IsFi/hYBfc2iwWL3wX8OYsFizcF9zaLBQ771vho+dEV90yL9yv3Kov3TQiL9077K/cs
+0yLCPtOi/ss+yyL+04Ii/tN9yz7KvdOiwiL9yoVI4s43ovxCIvy3t/ziwjxi943iyQIiyU4OCWL
CA774vji+ZwVj3KRdJJ1CPdEiwV3xoXFi8wIi/fOBYv3S/sI6PtDiwj7Uov7DiiL+xkI90B7BYvM
v67jiwjai7FeizgIi1kFJYsF+3uL+wY3i/soCIv7HeYw9zOLCO2LzbKzuAiE95gVi/sbBWhpTG5U
iwg7i2eri8MIi8W/v/cHiwgO++H3BvqoFYr7YfcZ+yf3bYsI92mL9xj3Jov3YgiL2QWL92P7GPcp
+2uLCPtpi/sb+yiM+2QI90KLFYv3CMXn9weLCPcHi8MxjPsKCIs9BYv7C1M0+waLCPsJi1Hji/cK
CA52+feLFfdPiwWLHAXSBfxXiwX70ov7Q/tdi/ufCIv7o/dD+1v30osI34sFi/mYBfdIiwUO+w76
OBwEcRWK92/7I/cu+3SLCPtmi/sr+xmL+0sIiyy1P8hNCIuGBfsGajT7C4r7AAiK+zf3Ayf0Twj3
rvs1BdFj31qLIAiLISxZIosI+xaLL9iL9x0I+0SLBYv7ffc7+yP3e4sI91mL90bwi/dtCIvsaNtG
yAiLjQX0rOb3AZHxCJb3U/so7z+3CPut9zcFRrMz0YvhCIvUx9z3E4sI9xiLyDKM+w4I8/0EFYr7
BfsNPEyvCPug9y0FQ7RFxI/rCJD3DPcCz8VqCPev+zUF02LKTIs6CA79DPiHHAauFftViwX7Y/sQ
BYv7LAX3b/cVBZOLBYv9LQX3QYsFDvvy9wr6FhX5O4sFi/cfBfxJiwWLkgX3LfcDBfdv9zOy24vk
CIv3H/sX7ftdiwj7VIv7GyiL+ywI9zqLBYvTzLjqiwjni9Jei0MIi09cYCs/CPvo+6EFDvvq+F76
DBX3Z4v3K+6L9x8Ii/I8z/sinAiLkQX3AprWy4vmCIv3FfsU8PtWiwj7UIv7KSuJ+yAI9zuLBY3H
17Poiwjmi8phi08Ii0tAXiWLCD+LBYv7DwXXiwX3DovYXYtKCItMQl0jiwgqizqxiMAI+0SLBY77
IfcvL/dZiwgO+HT3UYsV9z2LBfqUHAXSBfs9iwX7ERz6LhX4uosFi/cbBfvaiwWLlQX19wkF90L3
VK7Oi9YIi/cQ+wLw+zaLCPsti/sNMov7JQj3L4sFi8y6sc6LCMqLxmeLTAiLTWFZRT8I+6T7uwX9
HhwFZhX7XIsF+zf7EQWL+zQF91X3KQWUiwWL/TgF9zWLBQ74GPo59xEV+AaLBYv7EQX3LosFi/cR
Be6LBYv3GgUoiwWL+L0F+1yLBfvY/MIF/Xz7khX3PYsF+pQcBdIF+z2LBf2bixX7XIsF+zf7EQWL
+zQF91X3KQWUiwWL/TgF9zWLBfn4/DcV+2iLBYuWBfdd9/IFlosFDvi7+tz3ERX4BosFi/sRBfcu
iwWL9xEF7osFi/caBSiLBYv4vQX7XIsF+9j8wgX9fPuSFfc9iwX6lBwF0gX7PYsF/mX9yRX3RIv3
FO6L9xgIi/NU1PsGmQiLlQXenb/Ni+kIi/cCMPcC+z2LCPssi/sZOIT7Dgj3LosFkLrUpcSLCMyL
tGSLUQiLRlhdQosIN4sFi/sSBd+LBfGLuleLRgiLTU5iPosIS4tMooKtCPs3iwWU+wr3EED3OosI
+sL8LhX7aIsFi5YF91338gWWiwUO+YgcBdJuFfdRi/H3H4v3OAiL2QWL9zco9x/7VIsI+1CLIvse
i/s4CIs9BYv7OPH7H/dTiwj+W/nwFfdRi/H3H4v3OAiL2QWL9zco9x/7VIsI+1CLIvsei/s4CIs9
BYv7OPH7H/dTiwj7C/3TFfc9iwX6lBwF0gX7PYsFyRz6lBUki2bei+QIi9kFi+Oz3++LCPOLrTeL
MwiLPQWLMmY4JosI/lv58BUki2bei+QIi9kFi+Oz3++LCPOLrTeLMwiLPQWLMmY4JosIDvzm9zwc
BPAV9yeLBfdW97oF+12LBQ785vfrHATwFfcoiwX7IPe6BftdiwUOXvgfHAUVFcyLwMGLzAiLzFbA
SosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA77qfmSHAXT
Ffy+iwWL+yIF+L6LBQ79Vvcv/DYV9wuLBfc0i9K/i/cKCIv3AFC8+xaQCIv3GgUsiwVt+3oF3YsF
1Iuke4taCItacnpCiwj7CosFDv07Dv07DveO+TSLFfhai/eV966L+GYIi/hi+5X3rPxHiwj8eIsF
i/0wBftPiwWL+y4F90+LBYv9MAX3Uvc8FYv4iAX4SIsFi/cuBfxIiwWL+IgF962LBffti/dE+2yL
+/oIi/v++0T7bvv/iwgO93P5GYsV+FqL95X3rov4ZgiL+GL7lfes/EeLCPx4iwWL/TcFI4sFi/sg
BfOLBYv9NwX3Uvc8FYv4jwX414sFi/cgBfzXiwWL+I8F962LBffti/dE+2yL+/oIi/v++0T7bvv/
iwgO+GT623cV95uL90n3NIv3sgiL+rwF+1KLBYv+vAWL+0olKvssiwj7LYsl7Iv3SgiL2wX7UosF
izsFi/uy90r7NPebiwj9aRwF5hX7UosFixz6LgX3UosFDiT3SIsV+gSLBYv3PAX9RosFixwFKgX7
UosF+KX9iRXQi8TAi80Ii81SwEaLCEeLUlaLSQiLScRWz4sIDs7tHAUqFfhpiwWL/HYF+8uLBYv7
LgX3y4sFi/1CBfdSiwWL+UIF98yLBYv3LgX7zIsFi/h2BfhniwWL9zwF/vqLBQ77R/fm+vIV+0iL
BYv+8gX3SIsFi/iCBdiLBfgn/IIF93SLBfxt+L8F+HP4xwX7b4sF/CP8hAUviwUO/J35SvljFf0i
iwWL+zoF+SKLBQ78nflK+WMV/SKLBYv7OgX5IosFDhwE5xUAAAEAAAAEAACNY5fFXw889QADCAAA
AAAA4YBTjQAAAADhgFOo+hf9bBSqCN0AAAADAAIAAAAAAAAFQAFIBYUANAWFADQFhQA0BYUANAWF
ADQFhQA0BYUANAWFADQFhQA0BYUANAfzADQFPAC0BdgAegXYAHoF2AB6BdgAegXYAHoF2AB6BcYA
tAXGALQEzwC0BM8AtATPALQEzwC0BM8AtATPALQEzwC0BM8AtATPALQEzwC0BLkAtAX4AHoF+AB6
BfgAegX4AHoF+AB6BfIAtAXyALQGNgBiAiYAtAIm/8oCJgALAiYAtAIm/9ICJv/wAib//gIm//EC
JgAVAiYAlgSRAGQEkQBkBWAAtAVgALQEhgC0BIYAtASGALQEhgC0BMIAMgc6ALQGBwC0BgcAtAYH
ALQGBwC0BgcAtAYHALQGHgB6Bh4AegYeAHoGHgB6Bh4AegYeAHoGHgB6Bh4AegYeAHoGHgB6CAoA
egUcALQGHgB6BSYAtAUmALQFJgC0BSYAtAUiAHQFIgB0BSIAdAUiAHQFIgB0BSoAYgUqAGIFKgBi
BfQAtAX0ALQF9AC0BfQAtAX0ALQF9AC0BfQAtAX0ALQF9AC0BfQAtAX0ALQFhQA0B+IANAfiADQF
dQA5BW4ANAVuADQFbgA0BW4ANAUIAHoFCAB6BQgAegUIAHoEfgBaBH4AWgR+AFoEfgBaBH4AWgR+
AFoEfgBaBH4AWgR+AFoEfgBaB1cAWgTmAJ4E5gCeBJIAaASSAGgEkgBoBJIAaASSAGgEkgBoBOYA
aATmAGgFrgBoBKoAaASqAGgEqgBoBKoAaASqAGgEqgBoBKoAaASqAGgEqgBoBKoAaAL2ABQChACe
BOgAaAToAGgE6ABoBOgAaAToAGgEuwCeBLsACQS7/7cB8AB8AfAAngHw/7AB8P/WAfD/8QHwAJ4B
8P+4AfD/5AHw/9cB8P/1A+AAfAHw/+YB8P+3BGQAngRkAJ4B8ACeAfD/9ALgAJ4B8ACeAfAASAK4
AJ4HAgCeBLoAngS6AJ4EugCeBLoAngS6AJ4EugCeBMwAaATMAGgEzABoBMwAUwTMAGgEzABoBMwA
aATMAGgEzABoBMwAaAf/AGgE5gCeBOYAaAMDAJ4DAwCeAwMASAMDAGoEOQBsBDkAbAQ5AGwEOQBs
BDkAbATuALQCngAUAp4AFAKeABQDAgAUBLsAngS7AJ4EuwCeBLAAngS7AJ4EuwCeBLsAngS7AJ4E
uwCeBLsAngS7AJ4EuwCeBH8ANgaMAEYGjABGBF4AQQR/ADYEfwA2BH8ANgR/ADYEawB+BGsAfgRr
AH4EawB+BRYAqASpAGgFIgB0BJIAaARmAB4E4wBuBVUANAUMAHoDQQBgBOEAmgTxAH0FKwB4BN0A
ngT2AHoEhwBiBPMAegT2AHoFJwBoAk0AoAJNAKAEFwBSBBcAZgLrANoC6wBgAusA4gLrAHsDaQCQ
A2kAewe6AHoFEQAiBcwAeALiAC4CqQEGAikAwALiAC4DrgCQBAAAAAUwAGAIAAAACAAAAASAAQAC
FgCgAhYAoAJmANIDugDSA4YAoAOGAKADXgB4Ae4AeAIWAFACTgCAAk4AoAbqAKACTgCgAmoAgAJO
AKAEqQBkBKkAUAVLAK4FSwDtBUsA4gVLAMMFSwDSBUsA0gVLAM4FSwCoBUsA4AOmAAADxQBSBAIA
cgVeAGgHUACoBOMAUgOlAIIDmQCIA5oAcgTSAG4EbQBoAm8AYwOJAHADkQBnBscASwZrAEsHDgBk
B9sA5gKVAKgClQCWBLoBFAPSANQCJQCbAkAAAAJAAAAF4QAUBcYATAa3ALQEgAC0BSoAYgQ0AJ4C
3gAoACgAAAABAAAHwP4SAAAVdPoY92gUqgABAAAAAAAAAAAAAAAAAAABTgAEBSEBkAAFAAAFMwTN
AAAAmgUzBM0AAALNAIwCnwAAAgAFAwAAAAIABIAAAAcAAAAKAAAAAAAAAABSU01TAMAAICEiB8D+
EgAAB8AB7gAAAJMAAAAABF4F0gAAACAACAAAAAcAWgADAAEECQAAAFAAAAADAAEECQABAAoAUAAD
AAEECQACAA4AWgADAAEECQADAEwAaAADAAEECQAEABoAtAADAAEECQAFADYAzgADAAEECQAGABoB
BABDAG8AcAB5AHIAaQBnAGgAdAAgADIAMAAxADYAIABUAGgAZQAgAEkAbgB0AGUAcgAgAFAAcgBv
AGoAZQBjAHQAIABBAHUAdABoAG8AcgBzAEkAbgB0AGUAcgBSAGUAZwB1AGwAYQByADQALgAwADAA
MAA7AGcAaQB0AC0AYQA1ADIAMQAzADEANQA5ADUAOwBSAFMATQBTADsASQBuAHQAZQByAC0AUgBl
AGcAdQBsAGEAcgBJAG4AdABlAHIAIABSAGUAZwB1AGwAYQByAFYAZQByAHMAaQBvAG4AIAA0AC4A
MAAwADAAOwBnAGkAdAAtAGEANQAyADEAMwAxADUAOQA1AEkAbgB0AGUAcgAtAFIAZQBnAHUAbABh
AHIAAAACAAAAAwAAABQAAwABAAAAFAAEAvgAAAAaABAAAwAKAC8AOQB+AKwBSAF/IBUgHiAiICYg
rCEi//8AAAAgADAAOgCgAK4BSiAQIBggIiAmIKwhIv//AAAAwgAAAAAAAAAAAAAAAODx4PngReAR
AAEAGgAAADYAvgDWAgoCdAJ+AAAAAAAAAAAAAAFFAP0BFwEIAO0BPwD8ARYBAQECATABKAEdAQ4B
HgEKASABIQElAScBJgD/AQcAAQAMAA0AEwAVAB8AIAAlACgAMgA0ADYAOwA8AEIATQBOAE8AUwBY
AFsAZgBnAGkAagBuAQMBDQEEAS8BLgFBAHIAfQB/AIUAiACSAJQAmQCcAKcAqQCrALEAsgC4AMMA
xADFAMkAzwDTAN8A4ADiAOMA5wEFAQsBBgEsAUYA/gDuAPABCQDvAQwBOAFCATIBNQEjAS0BMQFD
ATQBKwE6ATsBQADWATcBIgFEATkBNgEkAT0BPAE+AQAABAAFAAYAAwACAAcACwAOABYAFwAYABkA
KgArACwAKQFHAD0ARgBHAEgARABDASkARQBcAF0AXgBfAGsA6wDOAHcAcwB1AHsAdgB6AHwAgACK
AIsAjACJAKAAoQCiAJ4A7ACzALwAvQC+ALoAuQEqALsA1wDYANkA1ADlAH4A5AAIAHgACQB0AAoA
eQAPAIEAEACCABEAgwASAIQAFACHAUgAhgAaAI0AGwCOABwAjwAdAJAAHgCRACEAlQAiAJYAIwCX
ACQAmAAmAJsAJwCaAC0AnwAuAKMALwCkADAApQAxAJ0BSQCmADMAqAA1AKoBTAA3AK4AOACvADkA
sAFKAK0AOgCsAD4AtQA/ALYAQAC3AEEAtABJAL8ASgDAAEsAwQBMAMIAUADGAFEAxwBSAMgAVADK
AFUAywBWAMwAVwDNAFkA0QBaANIBSwDQAGAA1QBhANoAYgDbAGMA3ABkAN0AZQDeAGgA4QBsAOYA
bQBvAOgAcADpAHEA6gCTAU0BTgEQAQ8BEQESARQBFQEbARwBGAEZARoAAwAAAAAAAP6kAIwAAAAA
AAAAAAAAAAAAAAAAAAAAAAABAAAADAAAAAAAAAACAAwAAQB9AAEAfwCmAAEAqQDNAAEAzwDVAAEA
1wDqAAEA7QDuAAEA8gDyAAEA9AD1AAEBAwEEAAEBOgE8AAEBPgE+AAEBRwFLAAEAAQAAAAoAJAAy
AAJERkxUAA5sYXRuAA4ABAAAAAD//wABAAAAAWtlcm4ACAAAAAEAAAABAAQACQAIAAIACgASAAEA
AgAAABAAAQACAAAMkgABAXgABAAAALcCTgJOAk4CTgJOAk4CTgJOAk4CTgv2C/YL9gv2C/YL9gv2
C/YCVAveC94L3gveC94L3gveC94ELAQsAmICYgKaAnACmgK4At4L3gveC94L3gveC94L3gv2C/YL
9gv2C/YL9gv2C/YL9gv2AwgL9gMWA1QD2gQsBCwELAQsBCwELAQsBCwELAQsBCwEMgRQBFAEXgRs
BGwEbARsBJIEkgSSBJIEnAveBK4F3AXiBoQGhAXsBf4GhAaEBooGNAZeBoQGhAaEBooMgAyAC94L
3gveC94L3gveCYAJgAmABpwGnAacBpwGpgawBrAGsAawBtAG0AbQBrYG0AbQBtAG0AbQBtAG0AbQ
BuILyAvIBuIG4gbiBuIG9AduB9IL3geMB54HuAfSB9gIRgv2C94IeAl2CLYIvAvIC8gItgi8CNYI
1gjWCOQJEgl2CWQJdgl2CYAJkgvOC84LyAv2C9gLzgvYC9gL3gvkC/YL/AwODIAAAgAjAAEACgAA
AA0AFAAKAB8AHwASACUAKAATACoAKwAXADAASwAZAE0ATgA1AFgAcQA3AHgAeABRAIUAhwBSAJIA
kgBVAJwAsABWALMAswBrALkAugBsAMUAyABuAM4A4QByAOMA5gCGAOsA6wCKAO8A7wCLAPIA8wCM
APcA+QCOAPsA/ACRAP4A/gCTAQcBBwCUAQsBCwCVAQ0BDgCWARQBGQCYAR0BHwCeASIBIgChASYB
JgCiASgBKgCjASwBNwCmAT8BPwCyAUcBRwCzAUoBTAC0AAEBS/+MAAMBHv+7AR//UgEu/7sAAwEi
/6MBJf91AS3/mAAKAQ7/mAEc/6MBIv+YASj/mAEq/5gBLP+jAS3/mAEv/6MBMP+jATT/owAHAQ7/
mAEc/6MBIv+AASz/rwEt/vUBMP+vATT/owAJAQ7/rwEc/6MBIv+vASj/rwEq/68BLP+7AS3/rwEw
/68BNP+jAAoBDv+YARX/uwEZ/7sBHP+jASL/gAEs/68BLf71AS//uwEw/7sBNP+7AAMA/P+7AR7/
uwEf/zsADwB2/68Ae/+vAIn/mAC5/5gAuv+YANT/mADV/68A1v8vAOT/uwD8/7sBCv+YAR//UgEi
/14BJf9eAS7/jAAhAHb/rwB7/68Aif+YALn/mAC6/5gA0/+7ANT/uwDV/7sA1v+7ANf/uwDY/7sA
2f+7ANr/uwDb/7sA3P+7AN3/uwDe/7sA5P+7AOf/uwDo/7sA6f+7AOr/uwD8/7sBCv+YAQ7/uwEf
/1IBIv+7ASX/XgEo/7sBKv+7ASz/uwEt/7sBLv+MABQAdv+vAHv/rwCJ/5gAuf+YALr/mADU/5gA
1f+vANb/LwDk/7sA/P+7AQr/mAEO/7sBH/9SASL/uwEl/14BKP+7ASr/uwEs/7sBLf+7AS7/jAAB
AS7/mAAHAHb/rwC6/6MA/P+YASL/rwEl/2kBLf+AAS7/XgADAPz/mAEi/7sBJf9pAAMBIv+jASX/
jAEt/5gACQB2/5wAeP+hAL//jAD8/4ABH/87ASL/mAEl/y8BKf+jAS3/mAACASL/uwEl/4AABABY
/2kAWf9pAFr/aQFL/2kASwAMAEUAEwBFABQARQAVAEUAFgBFABcARQAYAEUAGQBFABoARQAbAEUA
HABFAB0ARQAeAEUAHwBFACUARQAmAEUAJwBFACgARQAqAEUAKwBFADAARQAxAEUANABFADUARQA2
AEUANwBFADgARQA5AEUAOgBFADsARQA8AEUAPQBFAD4ARQA/AEUAQABFAEEARQBNAEUATwBFAFAA
RQBRAEUAUgBFAFgARQBZAEUAWgBFAH0ARQB+AEUAkwBFAJkARQCaAFEAmwBFAJwARQCdAEUAngBR
AJ8AUQCgAEUAoQBFAKIAUQCjAFEApABRAKUARQCmAEUApwBRAKgAUQCpAEUAqgBFAKsARQCsAEUA
rQBFAK4ARQCvAEUAsABFAM4ARQDrAEUBCwBFAUsARQABAKIARQACAKMAUQEu/+MABACgAEUAogBF
AKQARQCoAEUADQCcAFEAnQBRAJ4ARQCfAEUAoABRAKEAUQCiAFEAowBFAKQARQClAFEApgBRAKcA
RQCoAEUACgCcAFEAnQBRAKAAUQChAFEAogBRAKQARQClAFEApgBRAKcAUQCoAFEACQCcAFEAnQBR
AKAAUQChAFEAogBRAKQARQClAFEApgBRAKgARQABAJ8ARQAEAJ4ARQCfAFEAowBFAKQARQACASX/
rwEt/7sAAgEU/3UBGP91AAEBJf/GAAYAWv9pART/mAEY/5gBJf+vAS3/uwEu/7sABABa/2kBJf+v
AS3/uwEu/7sABABa/4ABH/9pASX/uwEu/14AHgAB/68AAv+vAAP/rwAE/68ABf+vAAb/rwAH/68A
CP+vAAn/rwAK/68AC/+vADL/rwAz/68AWP+MAFn/jABa/4wAZv+YAG7/rwBv/68AcP+vAHH/rwEN
/5gBFP+MARj/jAEa/wABG/8AAR3/LwEe/y8BH/8vAUv/jAAHAJwARQCdAEUAoABFAKEARQCiAEUA
pQBFAKYARQAEAR3/yQEe/8kBH//JATH/9QAGARr/owEb/6MBHf+7AR7/uwEf/7sBLv+jAAYA9//s
APv/7AD8/6MBCP+MASX/RgEu/rsAAQEu/6MAGwBY/4wAWf+MAFr/jABm/4AAZ/+vAGj/rwBq/2kA
a/9pAGz/aQBt/2kA3/+7AOD/uwDh/7sA4/+7AOT/uwDl/7sA5v+7AQ3/gAEU/0YBFv+7ARf/uwEY
/0YBMf/SATP/rwE1/68BNv+vAUv/jAAMAFj/dQBZ/3UAWv91AGb/uwBq/3UAa/91AGz/dQBt/3UB
Df+7ART/uwEY/7sBS/91AA8AWP+vAFn/rwBa/68AZv+cAN//mADj/5gA5P+YAOX/mADm/5gBDf+c
ART/qQEV/4wBGP+pARn/jAFL/68AAQD8/4AABgDW/6MA/P91AQj/AAEl/zsBLP+jAS7/rwADAPf/
4wD7//IBHP7pAAsAWP9eAFn/XgBa/14AZv+vAGn/owBq/5gAa/+YAGz/mABt/5gBDf+vAUv/XgAU
AFj/XgBZ/14AWv9eAGb/aQBn/2kAaP9pAGn/jABq/0YAa/9GAGz/RgBt/0YAbv+AAG//gABw/4AA
cf+AAPn/aQEN/2kBFP87ARj/OwFL/14ABABY/4wAWf+MAFr/jAFL/4wAAgBZ/7sAWv+7AAQAWP+Y
AFn/mABa/5gBS/+YAI0ADABFAA3/rwAO/68AD/+vABD/rwAR/68AEv+vABMARQAUAEUAFQBFABYA
RQAXAEUAGABFABkARQAaAEUAGwBFABwARQAdAEUAHgBFAB8ARQAg/68AIf+vACL/rwAj/68AJP+v
ACUARQAmAEUAJwBFACgARQAqAEUAKwBFADAARQAxAEUANABFADUARQA2AEUANwBFADgARQA5AEUA
OgBFADsARQA8AEUAPQBFAD4ARQA/AEUAQABFAEEARQBC/68AQ/+vAET/rwBF/68ARv+vAEf/rwBI
/68ASf+vAEr/rwBL/68ATP+vAE0ARQBO/68ATwBFAFAARQBRAEUAUgBFAFj/jABZ/4wAWv+MAFv/
rwBc/68AXf+vAF7/rwBf/68AYP+vAGH/rwBi/68AY/+vAGT/rwBl/68AZv9eAH0ARQB+AEUAkwBF
AJkARQCaAEUAmwBFAJwARQCdAEUAoABFAKEARQCiAEUApQBFAKYARQCnAMUAqADFAKkARQCqAEUA
qwBFAKwARQCtAEUArgBFAK8ARQCwAEUAsQBFALIARQCzAEUAtABFALUARQC2AEUAtwBFAMMARQDF
AEUAxgBFAMcARQDIAEUAzgBFAN//XgDj/14A5P9eAOX/XgDm/14A6wBFAPL/owDz/yMA9f+jAPb/
jAD3/6MA+P+jAPr/owD7/6MBB/+vAQsARQEN/14BFP+vARj/rwEv/3UBMP91ATL/rwE0/3UBN/+j
AUv/jAFMAEUAAQD8/7sAAgD8/7sBLv91AAEA/P+vAAEBSABFAAQBFP+AARX/dQEY/4ABGf91AAEB
Lv+vAAQAav+7AGv/uwBs/7sAbf+7ABwAAf+MAAL/jAAD/4wABP+MAAX/jAAG/4wAB/+MAAj/jAAJ
/4wACv+MAAv/jAAy/wwAM/8MAHb/rwB7/68Aif+YALn/mAC6/5gA1P+YANX/rwDW/y8A5P+7APz/
uwEK/5gBH/9SASL/XgEl/14BLv+MAAIBJf9SAS3/dQACHQIABAAAHWYf5gBBADkAAAAAAAAAAAAA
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
/5gAAAAAAAAAAP+vAAD/o/87AAAAAAAAAAD/mAAAAAAAAP91AAAAAP+7AAAAAP+AAAAAAAAAAAAA
AAAAAAAAAP+MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAEUAAAAAAAAA
AAAAAAAAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/7AAAAAAAAAAAAAAAAAAAAAAAAAAAAF0AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+IAAAAA
AAAAAP/2AAAAAAAAAAAAAP/PAAAAAAAAAAAAAAAAAAAAAP/eAAAAAAAAAAAAAAAAAF0AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+IAAAAA
AAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/68AAP+7
AAAAAAAA/7sAAP+vAAAAAAAAACD/I//s/7sAAAAA/7sAAAAAAAAAAAAAAAD/gAAAAK4AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAA/5gAAAAAAAAAAAAA/+IAAAAAAAAAAAAAAAAAAAAA/9IAAAAA
AAAAAAAAAAAAAAAAAAD/jAAAAAD/owAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAP+j/5gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/9gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/9QAAAAAAAAAAAAAAAAAAAAAAAAAAAEUAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAACgAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8YAAP+6
AAAAAP+MAAAAAAAAAAD/rwAAAAD/uv/s/5gAAAAA/6MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/ugAAAAD/2AAAAAAAAP+v/68AAAAAAAAAAAAA//IAAAAA/9gAAAAAAAAAAAAAAAAAAAAA
/9IAAAAAAAAAAAAAAAD/w//SAAAAAAAAAAD/9QAAAAAAAP/SAAAAAAAAAAAAAAAAAEUAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/G
AAD/0gAAAAAAAP91AAD/O/+7AAD/UgAAAAAAAAAA/7sAAP91AAAAAAAAAAAAAAAAAAAAAP87AAAA
AAAA/7AAAP9S/0YAAP71AAAAAAAA/4AAAP9M/6MAAAAA/1sAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/mAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAD/u/+jAAAAAAAAAAD/owAAAAAAAP+vAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+7
AAAAAAAAAAAAAAAAAAAAAAAAAAD/rwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAK4AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8QAAAAA
/7v/uv/gAAAAAAAA/9IAAAAUAAD/xgAAAAAAAAAA/9IAAAAAAAAAAAAAAAAAHgAAANH/jAAA/0b/
gP+wAAAAAAAAAAAAAAAAAAAAAP+A/68AAAAAAAAAAAAAAAAAAAAAAAD/xgAAAAAAAAAA/9sAAAAA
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
/14AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/WAAAAAD+
rwAAAAAAAAAAAAAAAAAAAAAAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/p
/14AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD+6QAAAAD/
OwAAAAAAAAAAAAAAAAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/3T/iAAA
AAD/xP+I/4gAAP+I/4gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/iP+IAAD/iAAAAAAAAAAAAAAA
AP/EAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+kAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAOgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAHgAAAAAAAAAAAAAAAP+7AAAAAAAAAAD/ugAAAAAAAP/sAAAAAAAAAAAAAAAAAAD/zAAA/5gA
AAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/2AAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAA
AAAAAAAAAAAAAAAAAP/YAAAAAAAAAAAAAP+w/9gAAAAA//UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAD/mP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAP+7AAD+9f9GAAAAAAAAAAD/rwAAAAAAAP+A/7sAAP+7AAD/u/+MAAAAAAAAAAAA
AAAAAAAAAP9SAAD/owAAAAAAAAAAAAAAAAAA/68AAAAAAAD/mAAA/7sAAP+YAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/dQAAAAAAAAAAAAAAAAAAAAAAAP9gAAAAAAAAAAAAAP9qAAAAAAAAAAAA
AAAA/7sAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8YAAP/1
/28AAP/pAAAAAAAA/+kAAP/vAAAAAAAAAAD/8gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/
bwAAAAAAAAAAAAAAAAAAAAAAAP+bAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAABFAAAARQAA
AAAAAAAAAAAAAAAAAAAAUQAAAFEAAAAAAAAAAAAAAAAARQAAAAAAAAAAAAAAAAAAAEUAAABRAAAA
AAAAAAAAAABFAEUAAAB0ALQAAAAAAAAAAAAAAF0AAAAAACIAXQAAAAAAAAAAAAAAAAAA/5j/mAAA
/yMAAP+jAAAAAAAA/68AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAALr/AAAA/t7/
OwAAAAD/4AAAAAD/3gAAAAAAAP+J/4AAAAAAAAAAAAAAAAAAKAAA/+MAAAAAAAAAAAAAAAAAAAAA
/84AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/rwAAAAD/
gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAP/gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAgAQAAEAhQAA
AIcAswCFALUA6gCyAOwA7gDoAPIA9gDrAPkA+wDwAP8BBwDzAQoBCwD8AQ0BDgD+ARMBGwEAAR0B
JAEJAScBLAERAS8BNwEXATkBOgEgAUcBRwEiAUsBTAEjAAIAagABAAoABQALAAsABwAMAAwAEQAN
ABIAFwATABQABAAVAB4ABwAfAB8ALAAgACQAGgApACkAGAAsAC8AGAAyADMACAA0ADUAFQA2ADoA
GwBCAEsABABMAEwABwBNAE0AIgBOAE4ABABPAFIAEwBTAFcAEgBYAFoADQBbAGUACABmAGYAJABn
AGgAIwBpAGkAGQBqAG0ADABuAHEAHgByAHsAAgB8AHwAJgB9AIQAAQCHAIcAPACIAJEAAQCSAJIA
HwCTAJMAMgCUAJgAHACZAJsAAgCcAJ0ACQCeAJ8AJQCgAKIACQCjAKQAJQClAKgACQCpAKoAFgCx
ALMAAgC1ALcAAgC4AMMAAQDEAMQAHADFAMgACgDJAM0ADgDOAM4AEQDPANIABgDTAN4AAwDfAN8A
CwDgAOEAIADiAOIAIQDjAOYACwDnAOoAFADsAOwAAQDtAO0AEgDuAO4AAQDyAPIANgD0APQAPwD1
APUAKgD2APYANwD5APkAPQD6APoAKgD7APsANgD/AP8ANQEAAQAAOgEBAQEAMwECAQIANAEDAQMA
MwEEAQQANAEFAQUAMwEGAQYANAEHAQcABAEKAQoAPgENAQ0ABQEOAQ4ADwETARMAHQEUARQALwEV
ARUALQEWARcAMAEYARgALwEZARkALQEaARsAKwEdAR8AKAEgASEAJwEiASIADwEjASMAOAEkASQA
OQEnAScAEAEoASgADwEpASkAHQEqASoADwErASsAEAEsASwADwEvATAAMQExATEAOwEyATIABAEz
ATMAKQE0ATQAMQE1ATYAKQE5ATkALgE6AToAQAFHAUcABAFLAUsADQFMAUwAFgACAGgAAQALAAUA
DAAMAAEADQASAAQAEwAfAAEAIAAkAAQAJQAoAAEAKQApABMAKgArAAEALAAvABMAMAAxAAEAMgAz
ACEANABBAAEAQgBMAAQATQBNAAEATgBOAAQATwBSAAEAUwBXABAAWABaAAwAWwBlAAkAZgBmABYA
ZwBoABwAaQBpABIAagBtAA0AbgBxABcAcgB8AAcAfQB+AAEAfwCRAAIAkgCSACIAkwCTAAEAlACY
AAIAmQCbAAEAnACdAA4AngCfAB0AoACiAA4AowCkAB0ApQCmAA4ApwCoABUAqQCwAAEAsQC3AAMA
uADCAAIAwwDDAAMAxADEAAIAxQDIAAMAyQDNAAsAzgDOAAEAzwDSAAYA0wDeAAgA3wDfAAoA4ADh
ABsA4gDiABkA4wDmAAoA5wDqABgA6wDrAAEA7ADsAAIA7QDtABAA7gDuAAIA8gDyACQA8wDzAC8A
9AD0ADcA9QD1ACcA9gD2ACsA+AD4ACQA+QD5ADMA+gD6ADUA/wD/ACoBAAEAADEBAgECACkBBAEE
ACkBBgEGACkBBwEHAAQBCgEKADYBCwELAAEBDQENABYBDgEOAA8BEwETABQBFAEUACUBFQEVACMB
FgEXACYBGAEYACUBGQEZACMBGgEbACABHQEfAB4BIAEhABoBIgEiAA8BIwEjACwBJAEkAC0BJwEn
ABEBKAEoAA8BKQEpABQBKgEqAA8BKwErABEBLAEtAA8BLwEwACgBMQExADIBMgEyAAQBMwEzAB8B
NAE0ACgBNQE2AB8BNwE3AC4BOQE5ADABOgE6ADgBRwFHADQBSwFLAAwBTAFMAAMAAQAAAAoAJgAo
AAJERkxUAA5sYXRuABgABAAAAAD//wAAAAAAAAAAAAAAAA==
B64;
	}

	private static function font_bold_b64() {
		return <<<'B64'
T1RUTwAMAIAAAwBAQ0ZGIH9XKuAAAADUAACNPkdERUYKrgsqAACYmAAAAFhHUE9TWWe37wAAmPAA
ADDMR1NVQrj6uPQAAMm8AAAAKk9TLzJyHRbIAACTrAAAAGBjbWFw9S/yrgAAlWwAAAMMaGVhZDB4
8pYAAI4UAAAANmhoZWEWIQrOAACTiAAAACRobXR4QfZ7rwAAjkwAAAU6bWF4cAFPUAAAAADMAAAA
Bm5hbWUZBDK6AACUDAAAAWBwb3N0/sAAvgAAmHgAAAAgAABQAAFPAAABAAQCAAEBAQtJbnRlci1C
b2xkAAEBAUf4mgD4mwH4nAwA+J0C+J4D+BQE+9cMA/dSDAQeSIKMj4uLHkiCjI+LiwwHHPmz/UEc
FKocCOcFHAV1D48dAACNOhIcB/4RAIQCAAEACAAOABUAGwAmADAANgA8AEMASQBTAFoAYABrAHEA
ewCCAI0AkQCXAJ4ApACrALUAwADHAM0A1ADaAOAA5wDtAPAA9wD9AQoBEAEXAR0BIwEuATYBPQFD
AUkBUAFWAVsBaAFvAXoBhQGLAZUBmwGiAakBrwG6AcQBygHQAdYB3QHjAe0B9AH6Af8CCgIQAhoC
IQIlAjACNgI9AkMCSgJMAlcCXgJiAmgCbwJ1AngCfgKFAosCkgKYAqUCqwKyArgCvgLJAtEC1QLc
AuIC6ALvAvYC/AMBAw4DFQMgAysDMQM7Az8DRgNTA1sDYwNtA3QDegN8A4ADhAOQA5gDpQOoA9ID
+gQEBAlBbWFjcm9uQWJyZXZlQW9nb25la0NhY3V0ZUNjaXJjdW1mbGV4Q2RvdGFjY2VudENjYXJv
bkRjYXJvbkVtYWNyb25FYnJldmVFZG90YWNjZW50RW9nb25la0VjYXJvbkdjaXJjdW1mbGV4R2Jy
ZXZlR2RvdGFjY2VudHVuaTAxMjJIY2lyY3VtZmxleEhiYXJJdGlsZGVJbWFjcm9uSWJyZXZlSW9n
b25la0lkb3RhY2NlbnRKY2lyY3VtZmxleHVuaTAxMzZMYWN1dGV1bmkwMTNCTGNhcm9uTmFjdXRl
dW5pMDE0NU5jYXJvbkVuZ09tYWNyb25PYnJldmVPaHVuZ2FydW1sYXV0UmFjdXRldW5pMDE1NlJj
YXJvblNhY3V0ZVNjaXJjdW1mbGV4U2NlZGlsbGF1bmkwMjFBVGNhcm9uVXRpbGRlVW1hY3JvblVi
cmV2ZVVyaW5nVWh1bmdhcnVtbGF1dFVvZ29uZWtXY2lyY3VtZmxleFljaXJjdW1mbGV4WmFjdXRl
WmRvdGFjY2VudGFicmV2ZWFtYWNyb25hb2dvbmVrY2FjdXRlY2NpcmN1bWZsZXhjZG90YWNjZW50
Y2Nhcm9uZGNyb2F0ZGNhcm9uZW1hY3JvbmVicmV2ZWVkb3RhY2NlbnRlb2dvbmVrZWNhcm9ubG9u
Z3NnY2lyY3VtZmxleGdicmV2ZWdkb3RhY2NlbnR1bmkwMTIzaGJhcmhjaXJjdW1mbGV4aXRpbGRl
aW1hY3JvbmlicmV2ZWlvZ29uZWtpampjaXJjdW1mbGV4dW5pMDEzN2xkb3RsYWN1dGV1bmkwMTND
bGNhcm9uZW5nbmFjdXRldW5pMDE0Nm5jYXJvbm9tYWNyb25vYnJldmVvaHVuZ2FydW1sYXV0cmFj
dXRldW5pMDE1N3JjYXJvbnNhY3V0ZXNjaXJjdW1mbGV4c2NlZGlsbGF0YmFydW5pMDE2M3RjYXJv
bnV0aWxkZXVuaTAwQjV1bWFjcm9udWJyZXZldXJpbmd1aHVuZ2FydW1sYXV0dW9nb25la3djaXJj
dW1mbGV4eWNpcmN1bWZsZXh6YWN1dGV6ZG90YWNjZW50RXVyb3VuaTIwMTVxdW90ZXJldmVyc2Vk
b25lLnN1cHN0d28uc3Vwc3RocmVlLnN1cHN1bmkwMEEwRGNyb2F0SUpMZG90VGJhcmtncmVlbmxh
bmRpY2h5cGhlbl9faHlwaGVubm9icmVhazQuMEludGVyIFVJIGFuZCBJbnRlciBpcyBhIHRyYWRl
bWFyayBvZiByc21zLkNvcHlyaWdodCAyMDE2IFRoZSBJbnRlciBQcm9qZWN0IEF1dGhvcnNJbnRl
ciBCb2xkSW50ZXIAAAEAIgAArQAAsAAArgAAqwEArwABhwIAigAAIwEAsQABigMAJQABjgAAJgAA
tQAAsgIBjwQAJwEBlAMAKQABmAEAKgAAuAEAtgEBmgQAKwABnwAALAABoAAALQABoQIAjAAALgEA
ugABpAMAMAAAvQAAvwAAjQAAvgAAuwEBqAIAjgAAMQIBqwIANAABrgIAwAAANQABsQEANgAAxAAA
wQIBswUANwEBuQAAOQEAxQABugAAxgAAOwABuwEAxwAAQgAAyAABvQAAyQIBvgEAzAEAkAAAQwAA
ogAARAAAzgABwAMARQABxAEARgAA0QEAzwEBxgQARwABywAASAABzAMASQAB0AEASgAAkQAA1QAB
0gAA1gAA0wEB0wMASwAB1wAATAAB2AAATQAAkgAB2QMATgEA1wAB3QMAUAAA2gAA3AAAkwAA2wAA
2AEB4QIAlAAAUQIB5AIAVAAB5wIA3QAAlQAAVQAB6gIAVgAA4AAB7QEA4QAA3gEB7wQAVwEB9AAA
WQEA4wAA4gAB9QAAWwAB9gEA5AAAnQAApwAABQAAYQAAZAAAYgAB+AAAEQkABwAAAgAAYAAAIAAA
ewAACQEAPAAAPgAAXAAAXgAAIQAABAAAZwAAEAAAXQAAoAAAPQAADgAAbwABOgAAiQAB+QAAdAAA
QQAACAAAaAAAAwAAaQAAdwAAdgAAdQAB+gAADQAADwAAeQAAGwEAcgAAagAAeAAAHQAAHwAAHgAA
DAAAqAAAnwAAnAAAXwAAlwAAQAAAPwAACwAApQAAqgAAmQAAoQAAiwAAjwAAcwAAZgAB+wIAmwAA
ngAAowAABgAAfQAAfAAAgwAAgAAAhQAAAQAB/gAAmgAB/wYBTwIAAQADAEkAzwFTAasCAwJwAwQD
WwPTBEkEnQUZBX4GFQaNBxoHoAgsCHUI5QkXCVsJnwn4CmsKrgsRC2QLxgweDEgMug1UDfcOig8O
D0IPnRADEBkQcBCZEMIRABFTEXsRwxIFEj0SgRLtEzETiBOjE88T/RQpFGcU2xUuFb4WIxaJFwIX
hBfnGIwZLRnNGkIauBtDG7gcTBzUHUIdjR4UHmwe1R9AH78gTiDwIaciaCMeI0QjoSPtJDgklSTz
JWYl8yZ8JtknVSftKF0o3ykWKZAqMSqGKr8rCStoK+EsKyyILPQtZS31LpYvWDAQMOExgjImMuUz
yDSXNWc13DZRNrE3Qze2OD44vzlGObs6TjrVOzk73jxUPMo9Vj3MPmE+5j95QARAVkCKQSVB50Ky
Q21EKUR0RN1FUEWERZdF6kY6Rl5Ggka7Rt9HI0eJSAhIVkiqSOJJLUlDSXhJr0nYSgBKKEqgSupL
ckvjTD9Mmk0KTWhOB06iTzpPqVAZUJ5RDlGcUh5S01NFU7lT91RHVJdU+1V9VhFWu1dvWBhYoVj1
WWlZ8VpXWqRbMlu9XBxce1zaXU5drV4sXstfPV+6X+lgXWD4YUphnWIyYphjE2NFY4lj3GQ1ZIpl
LGXdZlVmuGdEZ+toSmhxaNFpZ2mqah5qrmrRa4ZsFmzNbQNtOG2zbi9ua26mbstu8G9ob9hwwHFD
cf5yFXIrck9yZXJ5co1yo3K6ctFzBXMZcy5zQnNnc4xzs3Pac+90BHQZdDx0oHTkdRp1PnV4dbJ1
2XYAdiR2V3aVdut3L3eBd513sHfVeCl41XmReet6P3rBeyN7V3wlfEt8oH0ffal+IH70f8V/23/x
gDWASoCKgI2AkID4gWCBuYH1gjmCcoKGgpraDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfye
HAXSBfwkiwWa/h0VtvcaBbj3Krf3Rb33YQi/+1+6+0S7+y0IuPsaBQ73nLyLFffliwX3A/fuBfil
iwX3B/vuBffniwX8nhwF0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tfuvtEu/stCLj7GgWw+rcV
3YvOzYvbCIvbSMw5iwg4i0hKizsIizvOSd6LCPxPixXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J
3osIDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfyeHAXSBfwkiwX37Pc4FfcLi+Drj/c9CPs3
iwWHS3lqXosIRotQ8vsViwj7EIs6K4f7PQj3OYsFjsWgsrWLCMqLziT3E4sI+93+wRW29xoFuPcq
t/dFvfdhCL/7X7r7RLv7LQi4+xoFDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfyeHAXSBfwk
iwWa/h0VtvcaBbj3Krf3Rb33YQi/+1+6+0S7+y0IuPsaBfu0+qsV92eLBfsf98sF+6qLBQ73nLyL
FffliwX3A/fuBfiliwX3B/vuBffniwX8nhwF0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tfuvtE
u/stCLj7GgX7uvqrFfdniwX3Y/fLBfuriwUO95y8ixX35YsF9wP37gX4pYsF9wf77gX354sF/J4c
BdIF/CSLBcj3KhX3I/c+Bfci+z4F95qLBYuSBfu197wF+3qLBfu0+7wFi4QF92r+sxW29xoFuPcq
t/dFvfdhCL/7X7r7RLv7LQi4+xoFDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfyeHAXSBfwk
iwX3YMIV9zaL9wX2i/ceCIv3HvsF9fs2iwj7NYv7BiGL+x4Ii/se9wYg9zWLCPtR/lQVtvcaBbj3
Krf3Rb33YQi/+1+6+0S7+y0IuPsaBftN+tgVRotauovNCIvNvLrQiwjRi7tci0kIi0laXEaLCA73
nLyLFffliwX3A/fuBfiliwX3B/vuBffniwX8nhwF0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tf
uvtEu/stCLj7GgX0HAUUFfzXiwWL+1IF+NeLBQ73nLyLFffliwX3A/fuBfiliwX3B/vuBffniwX8
nhwF0gX8JIsF92D3HhX3WIv3Kfcdi/dCCPtEiwWLN0JMK4sIKotCyovfCPtDiwWL+0L3Kvsd91eL
CPtR/qcVtvcaBbj3Krf3Rb33YQi/+1+6+0S7+y0IuPsaBQ73nLyLFffliwX3A/fuBfiliwX3B/vu
BZKLBUZSXj+LOQiL+xr3DTn3MIsI3YvkorynCEr3MAV1fnGBbosIW4tzp4u5CIvRw8D2vQj8nhwF
0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tfuvtEu/stCLj7GgUO+dG8ixX35YsF9yb39gX4ZYsF
i/v2BfpwiwWL95EF/UqLBYv4CAX5E4sFi/eNBf0TiwWL9/8F+UeLBYv3kQUc+vaLBUb+KRX3v/ln
BdaLBYv9ZwUO5fcbixX5CYsF9+SL90T3Q4v3gAiL93H7MvcY+zyTCIuaBfctrfcH9wGL90UIi/dz
+zn3NPvbiwj844sF98Uc+ykVi/goBfekiwX3LYvsMYv7EQiL+wU8P/tHiwj7nPj5FYv4DQX3i4sF
9yOL2kGL+wEIi/sMKkH7F4sIDveO+aZ3FfgMi/d895Gt96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+
i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7lvdW++eLCPwdi/u/+6uL/HsIi/x497v7
rPghiwgO9475Ifw4FfcgiwX3O4vTvYv3DwiL9UPE+xKFCJDTBfftofdn94as95wI+8mLBW37NvsU
Kvs+iwj7eov7Mfc+i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7lvdW++eLCPwdi/u/
+6uL/HsIi/xb95j7pvf9awhw+zUF54sFy4ujeotfCItfc3lLiwj7E4sFDveO+aZ3FfgMi/d895Gt
96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7
lvdW++eLCPwdi/u/+6uL/HsIi/x497v7rPghiwj7ARwGdBX3ZosF92P3ywX7qosFDveO+aZ3FfgM
i/d895Gt96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJ
iwVf9+P7lvdW++eLCPwdi/u/+6uL/HsIi/x497v7rPghiwj7IxwGfBX3I/c+Bfci+z4F95mLBYuS
Bfu197wF+3mLBfu1+7wFi4QFDveO+aZ3FfgMi/d895Gt96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+
i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7lvdW++eLCPwdi/u/+6uL/HsIi/x497v7
rPghiwiLHAZ4FeWL1s+L4QiL4EDQMYsIMYtARos2CIs11kfliwgO9475pncV+AyL93z3ka33qQj7
yYsFbfs2+xQq+z6LCPt6i/sx9z6L99cIi/fQ9y/3R/d9iwj3Pov3FCun+zYI98mLBV/34/uW91b7
54sI/B2L+7/7q4v8ewiL/Hj3u/us+CGLCPsjHAerFfuZiwWLhAX3tfu8Bfd5iwX3tfe8BYuSBfuZ
iwX7Ivs+BQ73avknixX4WYv3pfesi/hmCIv4ZPul96z8VIsI/KWLBYsc+i4F98X3mxWL+lgF92KL
Bfexi/cq+yiL++EIi/vj+yr7KPuziwgO92r5J4sV+FmL96X3rIv4ZgiL+GT7pfes/FSLCPyliwWL
HPouBffF95sVi/pYBfdiiwX3sYv3Kvsoi/vhCIv74/sq+yj7s4sI+0kcBpAV+5mLBYuEBfe0+7wF
93qLBfe197wFi5IF+5mLBfsi+z4FDnb3G4sV+nuLBYv3kQX9SosFi/gLBfkUiwWL940F/RSLBYv3
/AX5SIsFi/eRBf55iwUOdvcbixX6e4sFi/eRBf1KiwWL+AsF+RSLBYv3jQX9FIsFi/f8BflIiwWL
95EF/nmLBfgi9yIV92eLBfsf98sF+6uLBQ529xuLFfp7iwWL95EF/UqLBYv4CwX5FIsFi/eNBf0U
iwWL9/wF+UiLBYv3kQX+eYsF+Bz3IhX3ZosF92P3ywX7qosFDnb3G4sV+nuLBYv3kQX9SosFi/gL
BfkUiwWL940F/RSLBYv3/AX5SIsFi/eRBf55iwX3+vcqFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7
eYsF+7X7vAWLhAUOdvcbixX6e4sFi/eRBf1KiwWL+AsF+RSLBYv3jQX9FIsFi/f8BflIiwWL95EF
/nmLBfer9y4V3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCPhQixXdi87Ni9sIi9tIzDmLCDiL
SEqLOwiLO85J3osIDnb3G4sV+nuLBYv3kQX9SosFi/gLBfkUiwWL940F/RSLBYv3/AX5SIsFi/eR
Bf55iwX5qvgfFfzXiwWL+1IF+NeLBQ529xuLFfp7iwWL95EF/UqLBYv4CwX5FIsFi/eNBf0UiwWL
9/wF+UiLBYv3kQX+eYsF+In3HhX3WIv3Kfcdi/dCCPtEiwWLN0JMK4sIKotCyovfCPtDiwWL+0L3
Kfsd91iLCA529xuLFfp7iwWL95EF/UqLBYv4CwX5FIsFi/eNBf0UiwWL9/wF+UiLBYv3kQX+eYsF
+In3JhXli9bPi+EIi+BA0DGLCDGLQEaLNgiLNdZH5YsIDnb3G4sV+UKLBUZQYT6LOAiL+xr2Pfcw
iwjdi9uivacISvcwBXV+cYFuiwhai3Sni7kIi9HEwvW7CIv3kQX9SosFi/gLBfkUiwWL940F/RSL
BYv3/AX5SIsFi/eRBf55iwUOdvcbixX6e4sFi/eRBf1KiwWL+AsF+RSLBYv3jQX9FIsFi/f8BflI
iwWL95EF/nmLBff6+FkV+5mLBYuEBfe1+7wF93mLBfe197wFi5IF+5mLBfsi+z4FDkz3G4sV98WL
BYv40AX49YsFi/eNBfz1iwWL+DQF+TeLBYv3kQX+aIsFDvek+a93FfgKi/eh94GL+BsIi/dOBf0A
iwWL+3wF99iLBYb7U/sU+wz7aIsI+4OL+y73R4v30AiL99D3M/dF93qLCPc6i/cENLX7Igj3yosF
Yfe6+5b3Yvvjiwj8HIv7wvuwi/x3CIv8a/ev+7j4NosIDvek+a93FfgKi/eh94GL+BsIi/dOBf0A
iwWL+3wF99iLBYb7U/sU+wz7aIsI+4OL+y73R4v30AiL99D3M/dF93qLCPc6i/cENLX7Igj3yosF
Yfe6+5b3Yvvjiwj8HIv7wvuwi/x3CIv8a/ev+7j4NosI+zAcBnwV9yP3PgX3Ivs+BfeZiwWLkgX7
tPe8Bft6iwX7tfu8BYuEBQ73pPmvdxX4Cov3ofeBi/gbCIv3TgX9AIsFi/t8BffYiwWG+1P7FPsM
+2iLCPuDi/su90eL99AIi/fQ9zP3Rfd6iwj3Oov3BDS1+yII98qLBWH3uvuW92L744sI/ByL+8L7
sIv8dwiL/Gv3r/u4+DaLCH4cBnAV91iL9yn3HYv3Qgj7RIsFizdCTCuLCCqLQsqL3wj7Q4sFi/tC
9yn7HfdYiwgO96T5r3cV+AqL96H3gYv4GwiL904F/QCLBYv7fAX32IsFhvtT+xT7DPtoiwj7g4v7
LvdHi/fQCIv30Pcz90X3eosI9zqL9wQ0tfsiCPfKiwVh97r7lvdi++OLCPwci/vC+7CL/HcIi/xr
96/7uPg2iwh+HAZ4FeWL1s+L4QiL4EDQMYsIMYtARos2CIs11kfliwgO96T5r3cV+AqL96H3gYv4
GwiL904F/QCLBYv7fAX32IsFhvtT+xT7DPtoiwj7g4v7LvdHi/fQCIv30Pcz90X3eosI9zqL9wQ0
tfsiCPfKiwVh97r7lvdi++OLCPwci/vC+7CL/HcIi/xr96/7uPg2iwj7ifxeFfdniwX3Mvf8Bfur
iwUO9533G4sV98WLBYv5DwX5HYsFi/0PBffGiwWLHAXSBfvGiwWL/O4F/R2LBYv47gX7xYsFDved
9xuLFffFiwWL+Q8F+R2LBYv9DwX3xosFixwF0gX7xosFi/zuBf0diwWL+O4F+8WLBfh69yoV9yP3
PgX3Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ74GBwGKRwEyhX7C4sFi/ecBfvGiwWL+5wF
/R2LBYv3nAX7xosFi/ucBfsOiwWL+0IF9w6LBYv+sAX3xosFi/kPBfkdiwWL/Q8F98aLBYv6sAX3
C4sF/D2LFYv7OAX9HYsFi/c4BQ79RvhMHAXSFfvFiwWLHPouBffFiwUO/Ub4TBwF0hX7xYsFixz6
LgX3xYsF0RwGbBXei87Ni9sIi9tIzDiLCDmLSEqLOwiLO85J3YsI/E+LFd2Lzs2L2wiL20jMOYsI
OItISos7CIs7zkneiwgO/Ub4TBwF0hX7xYsFixz6LgX3xYsF+5IcBmAV92aLBfsf98sF+6qLBQ79
RvhMHAXSFfvFiwWLHPouBffFiwX7mBwGYBX3ZosF92P3ywX7qosFDv1G+EwcBdIV+8WLBYsc+i4F
98WLBfu6HAZoFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7eosF+7T7vAWLhAUO/Ub4TBwF0hX7xYsF
ixz6LgX3xYsFgBwGdhX3Covh6473PQj7NosFhkt5al6LCEeLT/L7FYsI+w+LOiuH+z0I9zmLBY3F
obK0iwjLi80k9xSLCA79RvhMHAXSFfvFiwWLHPouBffFiwX3HhwHXRX814sFi/tSBfjXiwUO/Ub4
TBwF0hX7xYsFixz6LgX3xYsF+yscBlwV91eL9yr3HYv3Qgj7RYsFizdDTCuLCCqLQsqL3wj7RIsF
i/tC9yr7HfdYiwgO/Ub4TBwF0hX7xYsFixz6NAVBUF47izUIi/sa9j33MIsI3YvborynCEv3MAV1
fnGBbosIWot0p4u5CIvRxML1uwgO/Ub4TBwF0hX7xYsFixz6LgX3xYsF+yscBmQV5YvVz4vhCIvg
QdAxiwgwi0FGizYIizXVR+aLCA5H+Mt3FffHi/dQ9zyL98EIi/qlBfvCiwWL/qoFi/skQUH7C4sI
+wuLQNWL9yMIi+cF+8WLBYs0BYv7wPdR+zz3yosIDkf4y3cV98eL91D3PIv3wQiL+qUF+8KLBYv+
qgWL+yRBQfsLiwj7C4tA1Yv3IwiL5wX7xYsFizQFi/vA91H7PPfKiwj3XBwGfBX3I/c+Bfci+z4F
95qLBYuSBfu197wF+3qLBfu0+7wFi4QFDvdk9xuLFffFiwWL+D4F91r3bgX4O/0YBff9iwX80fnh
BfjB+RkF/AmLBfwB/EAFKPsMRi1KIwiQ9+cFi/grBfvFiwUO92T3G4sV98WLBYv4PgX3WvduBfg7
/RgF9/2LBfzR+eEF+MH5GQX8CYsF/AH8QAUo+wxGLUojCJD35wWL+CsF+8WLBfgCHPhQFfdniwX3
Mvf8BfuriwUOIPcbixX6SIsFi/eRBf0XiwWLHATVBfvFiwUOIPcbixX6SIsFi/eRBf0XiwWLHATV
BfvFiwW19yIV92aLBfdj98sF+6uLBQ4g9xuLFfpIiwWL95EF/ReLBYscBNUF+8WLBfeKHPhQFfdn
iwX3Mvf8BfusiwUOIPcbixX6SIsFi/eRBf0XiwWLHATVBfvFiwX4p/vIFfdFiwXA+BMF+3qLBQ5y
92yLFfpIiwWL95EF/RaLBYv4WAX38fddBYv3nAX78fteBYv4ngX7xosFi/1OBftV+wMFi/ucBfdV
9wQFDvkX9xuLFffDiwWL+VMFi/cEg/dviPdJCMD7XMf7Za4kCPeP/VMF95WLBfeL+VMFrvXK9229
910IiPtQg/t0i/sECIv9UwX3x4sFixwF0gX8aosF+4L9QAVtLF37W2n7NQho9zZd91tt6Qj7hvlA
BfxoiwUO97z3G4sV98yLBYv5QQWL44L3NID3SAjn+07C+wHe+xoI+ED9QAX36YsFixwF0gX7zIsF
i/1fBYspk/s0lvsmCEr3L0z3BVDsCPxr+YYF++iLBQ73vPcbixX3zIsFi/lBBYvjgvc0gPdICOf7
TsL7Ad77Ggj4QP1ABffpiwWLHAXSBfvMiwWL/V8FiymT+zSW+yYISvcvTPcFUOwI/Gv5hgX76IsF
+ab3OBX3Covh6473PQj7NosFh0t4al6LCEeLT/L7FYsI+w+LOiuH+z0I9zmLBY3FobK0iwjLi80k
9xSLCA73vPcbixX3zIsFi/lBBYvjgvc0gPdICOf7TsL7Ad77Ggj4QP1ABffpiwWLHAXSBfvMiwWL
/V8FiymT+zSW+yYISvcvTPcFUOwI/Gv5hgX76IsF+K33IhX3ZosF92P3ywX7qosFDve89xuLFffM
iwWL+UEFi+OC9zSA90gI5/tOwvsB3vsaCPhA/UAF9+mLBYscBdIF+8yLBYv9XwWLKZP7NJb7JghK
9y9M9wVQ7Aj8a/mGBfvoiwX4Nhz4UBX3Z4sF9zH3/AX7q4sFDve89xuLFffMiwWL+UEFi+OC9zSA
90gI5/tOwvsB3vsaCPhA/UAF9+mLBYscBdIF+8yLBYv9XwWLKZP7NJb7JghK9y9M9wVQ7Aj8a/mG
BfvoiwX4i/hZFfuZiwWLhAX3tPu8Bfd6iwX3tfe8BYuSBfuZiwX7Ivs+BQ73vPom/DUVtIDBhMaL
CPeEi/cP9wCL92UIi/eKBYaLBYscBVIF+8yLBYv9XwWLKZP7NJb7JghK9y9M9wVQ7Aj8a/mGBfvo
iwWLHPouBffMiwWL+UEFi+OC9zSA90gI5/tOwvsB3vsaCPhA/UAFtIsFiyYFi0ptci6LCG+LbY5s
jwgO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV
+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77Qvt7iwgO9835qXcV+B+L98D3
q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3
LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77Qvt7iwj7cRwFcRXdi87Ni9sIi9tIzDmLCDiLSEqLOwiL
O85J3osI+E+LFd2Lz82L2wiL20fMOYsIOItISos7CIs7zkneiwgO9835qXcV+B+L98D3q4v4eQiL
+Hv7wPer/B+LCPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uL
CPd7i/cu+0KL+9UIi/vT+y77Qvt7iwj3IRwFexX3Covh6473PQj7NosFhkt5al6LCEeLT/L7FYsI
+xCLOyuH+z0I9zmLBY3FobK0iwjKi84k9xSLCA73zfmpdxX4H4v3wPeri/h5CIv3g0P3UfsN9xYI
9PcoBfso8QUr+x0FI8n7EKz7G4sI/B+L+8D7q4v8ewiL+4LU+1H3DfsXCCL7KAX3KCYF6/cdBfRN
9w9r9xqLCPvV+GIVYdl18Iv3DwiL99T3LvdD93uLCNeLz3jDZwj7XP45FUCLSJ5Srwj4nfl4BbQ9
oSaL+w8Ii/vT+y77Qvt7iwgO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL/HsI
i/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77Qvt7
iwglHAVlFfdmiwX7H/fLBfuqiwUO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL
/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77
Qvt7iwj7ABwFZRX3ZosF92P3ywX7qosFDvfN+al3Ffgfi/fA96uL+HkIi/h7+8D3q/wfiwj8H4v7
wPuri/x7CIv8ePfA+6z4H4sIi/ejFft7i/su90KL99MIi/fU9y73Q/d7iwj3e4v3LvtCi/vVCIv7
0/su+0L7e4sI+yMcBW0V9yP3PgX3Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ73zfmpdxX4
H4v3wPeri/h5CIv4e/vA96v8H4sI/B+L+8D7q4v8ewiL/Hj3wPus+B+LCIv3oxX7e4v7LvdCi/fT
CIv31Pcu90P3e4sI93uL9y77Qov71QiL+9P7LvtC+3uLCPe2HAZiFfzXiwWL+1IF+NeLBQ73zfmp
dxX4H4v3wPeri/h5CIv4e/vA96v8H4sI/B+L+8D7q4v8ewiL/Hj3wPus+B+LCIv3oxX7e4v7LvdC
i/fTCIv31Pcu90P3e4sI93uL9y77Qov71QiL+9P7LvtC+3uLCIscBWEV91iL9yn3HYv3Qgj7RIsF
izdDTCqLCCuLQsqL3wj7RIsFi/tC9yr7HfdXiwgO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+L
CPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL
+9UIi/vT+y77Qvt7iwj3rRwFZRX3hffLBfuziwX7PfvLBfscixX3OffLBfugiwUg+8sFDvnH+bWL
FRwElosFi/eRBf1KiwWL+AsF+ROLBYv3jQX9E4sFi/f8BflIiwWL95EFHPtwiwX8QYv7rvu0i/xe
CIv8W/eu+7X4PYsI90L3mxX7OYsF+5CL+zT3LYv33AiL99/3NPcs95aLCPcziwUOyfcbixX3xYsF
i/h7BfehiwX364v3Wfdhi/e7CIv3uftW92b754sI/NmLBffF/YkVi/iNBfdviwX3T4vjJov7KgiL
+yozI/tOiwgO99r5qXcV7IvlnN2rCPcP+y0F97GLBftr96MF9yT3FuT3X4v3nAiL+Hv7wPer/B+L
CPwfi/vA+6uL/HsIi/x498D7rPgfiwgt+KgV91L7jgVthGuHaYsI+3uL+y73Qov30wiL99T3LvdD
93uLCPd7i/cu+0KL+9UIi/s3Y/sRRTgI+wD3HwUO2/cbixX3xYsFi/ioBfeEiwX3sPyoBffmiwX7
0fjZBfc+1On3J4v3YAiL97n7VvdU++eLCPzZiwX3xf1bFYv4XwX3b4sF90+L4ziL+yoIi/spMz77
TosIDtv3G4sV98WLBYv4qAX3hIsF97D8qAX35osF+9H42QX3PtTp9yeL92AIi/e5+1b3VPvniwj8
2YsF98X9WxWL+F8F92+LBfdPi+M4i/sqCIv7KTM++06LCCL56RX3ZosF92P3ywX7qosFDtv3G4sV
98WLBYv4qAX3hIsF97D8qAX35osF+9H42QX3PtTp9yeL92AIi/e5+1b3VPvniwj82YsF98X9WxWL
+F8F92+LBfdPi+M4i/sqCIv7KTM++06LCPtbHPsXFfdmiwX3Mvf8BfuriwUO2/cbixX3xYsFi/io
BfeEiwX3sPyoBffmiwX70fjZBfc+1On3J4v3YAiL97n7VvdU++eLCPzZiwX3xf1bFYv4XwX3b4sF
90+L4ziL+yoIi/spMz77TosI+x8cBIwV+5mLBYuEBfe0+7wF93qLBfe197wFi5IF+5qLBfsi+z4F
Dtf5PXUV9/6L92n3Q4v3owiL9477VvcU+4/FCPsbrAX7Eqn7BLqL9wMIi+/j0/cwiwj3LYvqRpb7
Cwj3u4sFhvea+2z3S/veiwj72Iv7gPtIi/uhCIv7bfcr+xP3kE4I9zhiBfc2Y+pciyUIi/sF+wA+
+zeLCPs5i/sN1oH3Kwj7vYsFlPvR93n7O/f6iwgO1/k9dRX3/ov3afdDi/ejCIv3jvtW9xT7j8UI
+xusBfsSqfsEuov3AwiL7+PT9zCLCPcti+pGlvsLCPe7iwWG95r7bPdL+96LCPvYi/uA+0iL+6EI
i/tt9yv7E/eQTgj3OGIF9zZj6lyLJQiL+wX7AD77N4sI+zmL+w3WgfcrCPu9iwWU+9H3efs79/qL
CPsLHAZ2FfdniwX3Y/fLBfuriwUO1/k9dRX3/ov3afdDi/ejCIv3jvtW9xT7j8UI+xusBfsSqfsE
uov3AwiL7+PT9zCLCPcti+pGlvsLCPe7iwWG95r7bPdL+96LCPvYi/uA+0iL+6EIi/tt9yv7E/eQ
Tgj3OGIF9zZj6lyLJQiL+wX7AD77N4sI+zmL+w3WgfcrCPu9iwWU+9H3efs79/qLCPstHAZ+Ffcj
9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAUO1/i1/DYV9yCLBfc7i9O9i/cPCIv1RMT7
E4UIkM4F9+Cb91X3Pov3lwiL9477VvcU+4/FCPsbrAX7Eqn7BLqL9wMIi+/j0/cwiwj3LYvqRpb7
Cwj3u4sFhvea+2z3S/veiwj72Iv7gPtIi/uhCIv7bfcr+xP3kE4I9zhiBfc2Y+pciyUIi/sF+wA+
+zeLCPs5i/sN1oH3Kwj7vYsFk/u691r7OffPdQhx+zIF54sFy4uje4tfCItfc3lLiwj7E4sFDtf5
PXUV9/6L92n3Q4v3owiL9477VvcU+4/FCPsbrAX7Eqn7BLqL9wMIi+/j0/cwiwj3LYvqRpb7Cwj3
u4sFhvea+2z3S/veiwj72Iv7gPtIi/uhCIv7bfcr+xP3kE4I9zhiBfc2Y+pciyUIi/sF+wA++zeL
CPs5i/sN1oH3Kwj7vYsFlPvR93n7O/f6iwj7LRwHrRX7mIsFi4QF97T7vAX3eosF97X3vAWLkgX7
mosF+yL7PgUO8dYcBNUV+FyLBYsc+ysF98aLBYscBNUF+FuLBYv3kQUc+z+LBQ7x1hwE1RX4XIsF
ixz7KwXmiwVt+0UF54sFy4uje4tfCItfc3lLiwj7E4sFi/sLBfcgiwX3O4vTvYv3DwiL9UTE+xOF
CJHjBeiLBYscBNUF+FuLBYv3kQUc+z+LBQ7x1hwE1RX4XIsFixz7KwX3xosFixwE1QX4W4sFi/eR
BRz7P4sF+Gb4WRX7mIsFi4QF97T7vAX3eosF97X3vAWLkgX7mosF+yL7PgUO9375gnYV+ASL94v3
bov32giL+lsF+8aLBYv+QgWL+0L7DvsR+0+LCPtPi/sP9xGL90IIi/pCBfvFiwWL/lsFi/va94j7
bvgHiwgO9375gnYV+ASL94v3bov32giL+lsF+8aLBYv+QgWL+0L7DvsR+0+LCPtPi/sP9xGL90II
i/pCBfvFiwWL/lsFi/va94j7bvgHiwgkHAZ1FfdmiwX7H/fLBfuqiwUO9375gnYV+ASL94v3bov3
2giL+lsF+8aLBYv+QgWL+0L7DvsR+0+LCPtPi/sP9xGL90IIi/pCBfvFiwWL/lsFi/va94j7bvgH
iwj7ARwGdRX3ZosF92P3ywX7qosFDvd++YJ2FfgEi/eL926L99oIi/pbBfvGiwWL/kIFi/tC+w77
EftPiwj7T4v7D/cRi/dCCIv6QgX7xYsFi/5bBYv72veI+274B4sI+yMcBn0V9yP3PgX3Ivs+BfeZ
iwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ73fvmCdhX4BIv3i/dui/faCIv6WwX7xosFi/5CBYv7QvsO
+xH7T4sI+0+L+w/3EYv3QgiL+kIF+8WLBYv+WwWL+9r3iPtu+AeLCPtyHAaBFd2Lzs2L2wiL20jM
OYsIOItISos7CIs7zkneiwj4T4sV3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCA73fvmCdhX4
BIv3i/dui/faCIv6WwX7xosFi/5CBYv7QvsO+xH7T4sI+0+L+w/3EYv3QgiL+kIF+8WLBYv+WwWL
+9r3iPtu+AeLCPcgHAaLFfcKi+Hrjvc9CPs2iwWGS3lqXosIR4tP8vsViwj7D4s6K4f7PQj3OYsF
jcWhsrSLCMuLzST3FIsIDvd++YJ2FfgEi/eL926L99oIi/pbBfvGiwWL/kIFi/tC+w77EftPiwj7
T4v7D/cRi/dCCIv6QgX7xYsFi/5bBYv72veI+274B4sI97UcB3IV/NeLBYv7UgX414sFDvd++YJ2
FfgEi/eL926L99oIi/pbBfvGiwWL/kIFi/tC+w77EftPiwj7T4v7D/cRi/dCCIv6QgX7xYsFi/5b
BYv72veI+274B4sIixwGcRX3V4v3Kvcdi/dCCPtFiwWLN0NMK4sIKotCyovfCPtEiwWL+0L3Kvsd
91iLCA73fvmCdhX4BIv3i/dui/faCIv6WwX7xosFi/5CBYv7QvsO+xH7T4sI+0+L+w/3EYv3QgiL
+kIF+8WLBYv+WwWL+9r3iPtu+AeLCIscBh4V9zWL9wX2i/ceCIv3HvsF9fs1iwj7Nov7BSGL+x4I
i/se9wUg9zaLCIv3GBVGi1q6i80Ii827utGLCNCLu1yLSQiLSVtcRosIDvd++YJ2FfgEi/eL926L
99oIi/pbBfvGiwWL/kIFi/tC+w77EftPiwj7T4v7D/cRi/dCCIv6QgX7xYsFi/5bBYv72veI+274
B4sI96wcBnUV94X3ywX7s4sF+z37ywX7G4sV9zj3ywX7oIsFIPvLBQ73fvnH/EMV3YvborynCEv3
MAV0fnKBbosIWotzp4u5CIv09zi39yjyCMGturavvQjG17Twi/cgCIv6WwX7xosFi/5CBYv7QvsO
+xH7T4sI+0+L+w/3EYv3QgiL+kIF+8WLBYv+WwWL+8X3avtn999yCEFYWU6LMgiL+xr2PfcwiwgO
95z4z4sV+COLBfiSHAXSBfvliwX7ev1jBV77Kl37QFn7XwhY911b90Jc9yoI+4L5YwX754sFDvnw
+FWLFffxiwX3WfmOBaj3BZ33C573EAig+xSf+w2mIAj3Wv2OBffwiwX4JRwF0gX74osF+0H9cQVt
+xxx+zRz+ywIcPcscPc0avccCPtJ+XEF+9GLBftK/XEFafsdcfs2cPstCHP3LXH3Nm33HQj7Qflx
BfvhiwUO+fD4VYsV9/GLBfdZ+Y4FqPcFnfcLnvcQCKD7FJ/7DaYgCPda/Y4F9/CLBfglHAXSBfvi
iwX7Qf1xBW37HHH7NHP7LAhw9yxw9zRq9xwI+0n5cQX70YsF+0r9cQVp+x1x+zZw+y0Ic/ctcfc2
bfcdCPtB+XEF++GLBfn79yoV9yL3PgX3Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ73i76L
Fff1iwX3avfMBdL0p8Sy0wiyQqdT0CII92P7zAX3/osF/KP5lwX4d/ljBfvuiwX7OvuOBUUgZz1j
Oghk3GjZRvYI+zf3jgX79osF+Hv9bAUO93z47YsV98SLBYv4xAX4s/o2Bfv4iwX7iPxkBWhIbk1u
PAht2W7JZc8I+5D4ZAX7+YsF+Lz+NgUO93z47YsV98SLBYv4xAX4s/o2Bfv4iwX7iPxkBWhIbk1u
PAht2W7JZc8I+5D4ZAX7+YsF+Lz+NgWy+sQV92aLBfdj98sF+6qLBQ73fPjtixX3xIsFi/jEBfiz
+jYF+/iLBfuI/GQFaEhuTW48CG3Zbsllzwj7kPhkBfv5iwX4vP42BZD6zBX3Ivc+Bfci+z4F95qL
BYuSBfu197wF+3qLBfu0+7wFi4QFDvd8+O2LFffEiwWL+MQF+LP6NgX7+IsF+4j8ZAVoSG5NbjwI
bdluyWXPCPuQ+GQF+/mLBfi8/jYFQfrQFd2Lzs2L2wiL20jMOYsIOItISos7CIs7zkneiwj4T4sV
3ovOzYvbCIvbSMw4iwg5i0dKizsIizvPSd2LCA7q9weLFRwEbYsFi/eRBfxqiwUmiyeLJoYIytTH
1cDUCPjl+doFi/dMBRz7k4sFi/uRBfh7iwXqi+qL6o8IUEdSRlpHCPzw/ekFDur3B4sVHARtiwWL
95EF/GqLBSaLJ4smhgjK1MfVwNQI+OX52gWL90wFHPuTiwWL+5EF+HuLBeqL6ovqjwhQR1JGWkcI
/PD96QX4XxwFqRX3ZosF92P3ywX7qosFDur3B4sVHARtiwWL95EF/GqLBSaLJ4smhgjK1MfVwNQI
+OX52gWL90wFHPuTiwWL+5EF+HuLBeqL6ovqjwhQR1JGWkcI/PD96QX4zBwFrRXli9bPi+EIi+BA
0DGLCDGLQEaLNgiLNdZH5YsIDur3B4sVHARtiwWL95EF/GqLBSaLJ4smhgjK1MfVwNQI+OX52gWL
90wFHPuTiwWL+5EF+HuLBeqL6ovqjwhQR1JGWkcI/PD96QX4PRwG4BX7mYsFi4QF97X7vAX3eosF
97X3vAWLkgX7mosF+yL7PgUOP/hMdRX3OYv3ANTB8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SL
CPuOi/tI+wNS+1YI96ddBaPT0sT3CIsI9wSLylWLLAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3
M/sG92mLCOD3ZxUoi0W4i+IIi+XVtvcDmwjNlPcLm7ClCIv7DQWL+wopLvsgiwgOP/hMdRX3OYv3
ANTB8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SLCPuOi/tI+wNS+1YI96ddBaPT0sT3CIsI9wSL
ylWLLAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3M/sG92mLCOD3ZxUoi0W4i+IIi+XVtvcDmwjN
lPcLm7ClCIv7DQWL+wopLvsgiwhf+sMV92aLBfdj98sF+6qLBQ4/+Ex1Ffc5i/cA1MHzCJWLBYv7
LwX3sIsFi/mFBYv3o/t+9wD7hIsI+46L+0j7A1L7Vgj3p10Fo9PSxPcIiwj3BIvKVYssCIuGBYtC
PIP7VHgI+3B2+15Di/uOCIv7cfcz+wb3aYsI9ykcBP4V91iL9yn3HYv3Qgj7RIsFizdDTCqLCCqL
QsqL3wj7Q4sFi/tC9yr7HfdXiwhL/r8VKItFuIviCIvl1bb3A5sIzZT3C5uwpQiL+w0Fi/sKKS77
IIsIDj/4THUV9zmL9wDUwfMIlYsFi/svBfewiwWL+YUFi/ej+373APuEiwj7jov7SPsDUvtWCPen
XQWj09LE9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7XkOL+44Ii/tx9zP7BvdpiwiRHAUKFfcj
9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAX35/7LFSiLRbiL4giL5dW29wObCM2U9wub
sKUIi/sNBYv7Ciku+yCLCA4/+Ex1Ffc5i/cA1MHzCJWLBYv7LwX3sIsFi/mFBYv3o/t+9wD7hIsI
+46L+0j7A1L7Vgj3p10Fo9PSxPcIiwj3BIvKVYssCIuGBYtCPIP7VHgI+3B2+15Di/uOCIv7cfcz
+wb3aYsI4PdnFSiLRbiL4giL5dW29wObCM2U9wubsKUIi/sNBYv7Ciku+yCLCPsx+s8V3YvOzYvb
CIvbSMw5iwg4i0hKizsIizvOSd6LCPhPixXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J3osIDj/4
THUV9zmL9wDUwfMIlYsFi/svBfewiwWL+YUFi/ej+373APuEiwj7jov7SPsDUvtWCPenXQWj09LE
9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7XkOL+44Ii/tx9zP7Bvdpiwjg92cVKItFuIviCIvl
1bb3A5sIzZT3C5uwpQiL+w0Fi/sKKS77IIsIZPrDFfdniwX7H/fLBfuqiwUOP/hMdRX3OYv3ANTB
8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SLCPuOi/tI+wNS+1YI96ddBaPT0sT3CIsI9wSLylWL
LAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3M/sG92mLCPhLHAX/FfzXiwWL+1IF+NeLBfv2HPuS
FSiLRbiL4giL5dW29wObCM2U9wubsKUIi/sNBYv7Ciku+yCLCA4/+Ex1Ffc5i/cA1MHzCJWLBYv7
HwWKiwU1TlY+iy4Ii/sa9j73MIsI3YvborynCEv3MAV3f3CAbYsIWotzp4u4CIvSxLz2vAiL+YUF
i/ej+373APuEiwj7jov7SPsDUvtWCPenXQWj09LE9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7
XkOL+44Ii/tx9zP7Bvdpiwjg92cVKItFuIviCIvl1bb3A5sIzZT3C5uwpQiL+w0Fi/sKKS77IIsI
Dj/4THUV9zmL9wDUwfMIlYsFi/svBfewiwWL+YUFi/ej+373APuEiwj7jov7SPsDUvtWCPenXQWj
09LE9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7XkOL+44Ii/tx9zP7Bvdpiwj3KRwEwBX3LIv3
D/cHi/cjCIv3IvsP9wf7LIsI+yuL+xD7B4v7IgiL+yP3EPsH9yuLCEv+gRUoi0W4i+IIi+XVtvcD
mwjNlPcLm7ClCIv7DQWL+wopLvsgiwjLHAR3FUmLVsCLzgiLzcDAzYsIzovAVotJCItIVlZIiwgO
P/hMdRX3OYv3ANTB8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SLCPuOi/tI+wNS+1YI96ddBaPT
0sT3CIsI9wSLylWLLAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3M/sG92mLCPe2HAUYFfcKi+Hr
jvc9CPs2iwWGS3lqXosIR4tP8vsViwj7EIs7K4f7PQj3OYsFjcWgsrWLCMqLziT3FIsI+2H+2RUo
i0W4i+IIi+XVtvcDmwjNlPcLm7ClCIv7DQWL+wopLvsgiwgO+Ov4XHUV9z+L9zjL1PcGCOH7A/ck
SPdLiwj3pov3SfcauPdfCPuqoAVqNTxdIYsI+yqLJeaE904I+ZGLBYvfBYv4Evt79037uIsI+yWL
+wpcNToIRuH7A7X7KIsI+46L+0j7A1L7Vgj3p10Fo9PTxPcHiwj3BIvLVIstCIsvBftXiwX7mIv7
gyWL+5IIi/tx9zP7Bvd5iwj3xviLFYs6BYv7Ciou+yCLCCiLRbiL5wiL5ODN9ymLCPhG91AVmPce
4e73I4sI9x+L4C6T+yQIDqX5hngV95aL91n3YIv4CAiL+BL7YfdV+4yLCPtSizP7BWIyCIKLBYv4
xAX7wIsFixz6LgX3u4sFi/dHBZmLBbUx5/sA90uLCC/3hRX7LYsz9xqL914Ii/df4vcX9y6LCPcx
i977Hov7WAiL+1k3+x/7MIsIDqX5hngV95aL91n3YIv4CAiL+BL7YfdV+4yLCPtSizP7BWIyCIKL
BYv4xAX7wIsFixz4jAX3wIsFi/jpBZSLBbUx5/sA90uLCC/3hRX7LYsz9xqL914Ii/df4vcX9y6L
CPcxi977Hov7WAiL+1k3+x/7MIsIDk/5CHUV96CL91H3JbX3fwj7q74Fc/sNPkH7CIsI+zSLN/ch
i/dcCIv3Xt/3H/c0iwj3CIvVQ6T7CAj3q78FYfd6+1L3Ivudiwj75Yv7Zvt8i/vuCIv77Pdm+3z3
5YsIDk/4h/w2FfcgiwX3O4vTvYv3DwiL9UTE+xKFCI/PBfeCn/c59yCy924I+6u+BXP7DT5B+wiL
CPs0izf3IYv3XAiL917f9x/3NIsI9wiL1UOk+wgI96u/BWH3evtS9yL7nYsI++WL+2b7fIv77giL
+9X3S/tz971uCHH7MgXmiwXLi6R7i18Ii19yeUuLCPsTiwUOT/kIdRX3oIv3Ufcltfd/CPurvgVz
+w0+QfsIiwj7NIs39yGL91wIi/de3/cf9zSLCPcIi9VDpPsICPervwVh93r7Uvci+52LCPvli/tm
+3yL++4Ii/vs92b7fPfliwj7ARwFAhX3ZosF92P3ywX7qosFDk/5CHUV96CL91H3JbX3fwj7q74F
c/sNPkH7CIsI+zSLN/chi/dcCIv3Xt/3H/c0iwj3CIvVQ6T7CAj3q78FYfd6+1L3Ivudiwj75Yv7
Zvt8i/vuCIv77Pdm+3z35YsI+yMcBQoV9yP3PgX3Ivs+BfeZiwWLkgX7tfe8Bft6iwX7tPu8BYuE
BQ5P+Qh1Ffegi/dR9yW1938I+6u+BXP7DT5B+wiLCPs0izf3IYv3XAiL917f9x/3NIsI9wiL1UOk
+wgI96u/BWH3evtS9yL7nYsI++WL+2b7fIv77giL++z3Zvt89+WLCIscBQYV5YvVz4vhCIvgQdAx
iwgwi0FGizYIizXVR+aLCA5P+Qh1Ffegi/dR9yW1938I+6u+BXP7DT5B+wiLCPs0izf3IYv3XAiL
917f9x/3NIsI9wiL1UOk+wgI96u/BWH3evtS9yL7nYsI++WL+2b7fIv77giL++z3Zvt89+WLCPsj
HAY5FfuZiwWLhAX3tPu8Bfd6iwX3tfe8BYuSBfuZiwX7Ivs+BQ6l+K14FfdKi+j3ALTlCJqLBYv7
RwX3u4sFixwF0gX7wIsFi/zEBYGLBWPkM/cF+1KLCPuMi/ti+1WL/BIIi/wI91r7YPeWiwjn94UV
+zCLN/cfi/dZCIv3WN33Hvcyiwj3Lovh+xeL+18Ii/teNPsa+y2LCA6l+K14FfdKi+j3ALTlCJqL
BYv7RwX3u4sFixwEvgX3EosFi/dIBfsSiwWL6wX7wIsFiysF+7mLBYv7SAX3uYsFi/uwBYGLBWPk
M/cF+1KLCPuMi/ti+1WL/BIIi/wI91r7YPeWiwjn94UV+zCLN/cfi/dZCIv3WN33Hvcyiwj3Lovh
+xeL+18Ii/teNPsa+y2LCA73rPiteBX3Sovo9wC05QiaiwWL+0cF97uLBYscBdIF+8CLBYv8xAWB
iwVj5DP3BftSiwj7jIv7YvtVi/wSCIv8CPda+2D3losI5/eFFfswizf3H4v3WQiL91jd9x73MosI
9y6L4fsXi/tfCIv7XjT7Gvstiwj5KPpUFfdFiwXA+BMF+3qLBQ5e+Q11FfeYi/dG9w3C904I+6S+
BWs1PF0iiwj7K4sl6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7Zvt+i/vtCIv79fdm+3L36osI
+5H5RxWX9x7h7vcjiwj3H4vaMJr7JggOXvkNdRX3mIv3RvcNwvdOCPukvgVrNTxdIosI+yuLJemE
90sI+ZGLBYvfBYv4Evt99037uIsI+9uL+2b7fov77QiL+/X3Zvty9+qLCPuR+UcVl/ce4e73I4sI
9x+L2jCa+yYI/GL47xXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J3osI+E+LFd2Lzs2L2wiL20jM
OYsIOItISos7CIs7zkneiwgOXvkNdRX3mIv3RvcNwvdOCPukvgVrNTxdIosI+yuLJemE90sI+ZGL
BYvfBYv4Evt99037uIsI+9uL+2b7fov77QiL+/X3Zvty9+qLCPuR+UcVl/ce4e73I4sI9x+L2jCa
+yYI++z44xX3Z4sF+x/3ywX7qosFDl75DXUV95iL90b3DcL3Tgj7pL4FazU8XSKLCPsriyXphPdL
CPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L++0Ii/v192b7cvfqiwj7kflHFZf3HuHu9yOLCPcf
i9owmvsmCPvx+OMV92aLBfdj98sF+6uLBQ5e+Q11FfeYi/dG9w3C904I+6S+BWs1PF0iiwj7K4sl
6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7Zvt+i/vtCIv79fdm+3L36osI+zccBQoV9yP3PgX3
Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBfc+/OsVl/ce4e73I4sI9x+L2jCa+yYIDl75DXUV
95iL90b3DcL3Tgj7pL4FazU8XSKLCPsriyXphPdLCPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L
++0Ii/v192b7cvfqiwj3ohwF/xX814sFi/tSBfjXiwX8n/0iFZf3HuHu9yOLCPcfi9owmvsmCA5e
+Q11FfeYi/dG9w3C904I+6S+BWs1PF0iiwj7K4sl6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7
Zvt+i/vtCIv79fdm+3L36osIdxwE/hX3WIv3Kfcdi/dCCPtEiwWLN0NMKosIKotCyovfCPtDiwWL
+0L3Kvsd91eLCPt9/N8Vl/ce4e73I4sI9x+L2jCa+yYIDl75DXUV95iL90b3DcL3Tgj7pL4FazU8
XSKLCPsriyXphPdLCPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L++0Ii/v192b7cvfqiwj7kflH
FZf3HuHu9yOLCPcfi9owmvsmCPuF+OcV5ovVz4vhCIvgQdAwiwgxi0FGizYIizXVR+WLCA5e+Q11
Fa2Lq42qjwhYSGtMi0IIi/sa9j33MIsI3YvborynCEv3MAVzfXOCbosIWot0p4u5CIvz9zH3Icj3
aQj7pL4FazU8XSKLCPsriyXphPdLCPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L++0Ii/v192b7
cvfqiwj7kflHFZf3HuHu9yOLCPcfi9owmvsmCA5e+Q11FfeYi/dG9w3C904I+6S+BWs1PF0iiwj7
K4sl6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7Zvt+i/vtCIv79fdm+3L36osI+zccBjkV+5iL
BYuEBfe0+7wF93qLBfe197wFi5IF+5qLBfsi+z4F+339cBWX9x7h7vcjiwj3H4vaMJr7JggO/Fb5
gvryFft+iwWL1wWL2a255osIsouvg6SECMH3dgVmljefLYsI+2OL+zD7Cov7ggiLNQX7WYsFi/t5
BfdZiwWL/g0F97+LBYv6DQX3fosFDvzD9xSLFfe/iwWLHASqBYvZrLnniwiyi6+Do4QIwvd2BWWW
OJ8siwj7Y4v7L/sKi/uCCA6o+QX8ThX3z4v3dvcoi/fDCIv66QX7u4sFi/tQBX6LBWLkL/cF+1CL
CPuMi/tk+1WL/A4Ii/wG91/7Q/eQiwj3SYvj57TlCKKLBYv7YgWL+ycuRvstiwj7JotGzG/KCPuW
QwW8+zT3QvsG96yLCJD5QhX7MIs29xCL91cIi/dU3vcd9zKLCPcui+H7F4v7WgiL+1w0+wv7LYsI
Dqj5BfxOFffPi/d29yiL98MIi/rpBfu7iwWL+1AFfosFYuQv9wX7UIsI+4yL+2T7VYv8DgiL/Ab3
X/tD95CLCPdJi+PntOUIoosFi/tiBYv7Jy5G+y2LCPsmi0bMb8oI+5ZDBbz7NPdC+wb3rIsIkPlC
Ffswizb3EIv3VwiL91Te9x33MosI9y6L4fsXi/taCIv7XDT7C/stiwj7I/qUFfcj9z4F9yL7PgX3
mYsFi5IF+7T3vAX7eosF+7X7vAWLhAUOqPkF/E4V98+L93b3KIv3wwiL+ukF+7uLBYv7UAV+iwVi
5C/3BftQiwj7jIv7ZPtVi/wOCIv8Bvdf+0P3kIsI90mL4+e05QiiiwWL+2IFi/snLkb7LYsI+yaL
Rsxvygj7lkMFvPs090L7BvesiwiQ+UIV+zCLNvcQi/dXCIv3VN73Hfcyiwj3Lovh+xeL+1oIi/tc
NPsL+y2LCIv6iBX3WIv3Kfcdi/dCCPtEiwWLN0JMK4sIKotCyovfCPtDiwWL+0L3Kfsd91iLCA6o
+QX8ThX3z4v3dvcoi/fDCIv66QX7u4sFi/tQBX6LBWLkL/cF+1CLCPuMi/tk+1WL/A4Ii/wG91/7
Q/eQiwj3SYvj57TlCKKLBYv7YgWL+ycuRvstiwj7JotGzG/KCPuWQwW8+zT3QvsG96yLCJD5QhX7
MIs29xCL91cIi/dU3vcd9zKLCPcui+H7F4v7WgiL+1w0+wv7LYsIi/qQFeWL1s+L4QiL4EDQMYsI
MYtARos2CIs11kfliwgOqPkF/E4V98+L93b3KIv3wwiL+ukF+7uLBYv7UAV+iwVi5C/3BftQiwj7
jIv7ZPtVi/wOCIv8Bvdf+0P3kIsI90mL4+e05QiiiwWL+2IFi/snLkb7LYsI+yaLRsxvygj7lkMF
vPs090L7BvesiwiQ+UIV+zCLNvcQi/dXCIv3VN73Hfcyiwj3Lovh+xeL+1oIi/tcNPsL+y2LCCD6
bxX3ZosFi/cSBYv3ArXmssYI+yrRBTxRTfsBi/srCA6V+ED5GxWL9yjk4fcUiwj3EovXOIv7HwiL
/ScF98GLBYv5WwWL95r7Lfcz+3yLCPs6i/sCOUr7JgiL+N4F+7qLBYsc+i4F98CLBQ6V+ED5GxWL
9yjk4fcUiwj3EovXOIv7HwiL/ScF98GLBYv5WwWL95r7Lfcz+3yLCPs6i/sCOUr7JgiL98oF97WL
BYv3SAX7tYsFi+sF+7qLBYsrBfsdiwWL+0gF9x2LBYsc+0IF98CLBQ6V+ED5GxWL9yjk4fcUiwj3
EovXOIv7HwiL/ScF98GLBYv5WwWL95r7Lfcz+3yLCPs6i/sCOUr7JgiL+N4F+7qLBYsc+i4F98CL
Bfu+HAZoFfcj9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAUO/Vr3FIsV98CLBYv68gX7
wIsF9yr3JhXli9bPi+EIi+BA0DGLCDCLQUaLNgiLNdVH5osIDv1a9xSLFffAiwWL+vIF+8CLBQ79
WvcUixX3wIsFi/ryBfvAiwVD9y4V3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCPhPixXei87N
i9sIi9tIzDiLCDmLSEqLOwiLO85J3YsIDv1a9xSLFffAiwWL+vIF+8CLBfe29zgV9wqL4euO9z0I
+zaLBYdLeGpeiwhHi0/y+xWLCPsPizorh/s9CPc5iwWNxaGytIsIy4vNJPcUiwgO/Vr3FIsV98CL
BYv68gX7wIsFuvciFfdmiwX7H/fLBfuqiwUO/Vr3FIsV98CLBYv68gX7wIsFtPciFfdmiwX3Y/fL
BfuqiwUO/Vr3FIsV98CLBYv68gX7wIsFkvcqFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7eosF+7T7
vAWLhAUO/Vr3FIsV98CLBYv68gX7wIsF+Ev4HxX814sFi/tSBfjXiwUO/Vr3FIsV98CLBYv68gX7
wIsF9yr3HhX3WIv3Kfcdi/dCCPtFiwWLN0NMK4sIKotCyovfCPtDiwWL+0L3Kfsd91iLCA79Wvef
/EMV3YvborynCEv3MAV0fnGBbosIW4tzp4u5CIvRxcL1uwiL+vIF+8CLBYv+5wU+T1s5izMIi/sa
9wA99zCLCJYcBp8V5YvWz4vhCIvgQNAxiwgwi0FGizYIizXVR+aLCA77Lvk/+vIVixz7bQWLNWZg
J4sIY4sFi/uABceLBfeXi/cz84r3lQiLHASXBf3r/vIV98CLBYv68gX7wIsF9yr3JhXli9bPi+EI
i+BA0DGLCDCLQUaLNgiLNdVH5osI+L+LFeaL1c+L4QiL4EHQMIsIMYtBRos2CIs11UfliwgO/Vr3
E/ryFYsc+20FizVmYCeLCGOLBYv7gAXIiwX3l4v3MvOL95UIixwElwX7KvcmFeWL1s+L4QiL4EDQ
MYsIMYtARos2CIs11kfliwgO/Vr3E/ryFYsc+20FizVmYCeLCGOLBYv7gAXIiwX3l4v3MvOL95UI
ixwElwX7ufcqFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7eYsF+7X7vAWLhAUOPvcUixX3wIsFi/f7
BeHsBffM/FwF9/WLBfxL+Q0F+Db4eQX774sF/AL8QgV6iwWL+bYF+8CLBQ4+9xSLFffAiwWL9/sF
4ewF98z8XAX39YsF/Ev5DQX4Nvh5BfvviwX8AvxCBXqLBYv5tgX7wIsF948c+FAV92aLBfcy9/wF
+6uLBQ79WvhAHAXSFfvAiwWLHPouBffAiwUO/Vr4QBwF0hX7wIsFi/z+BfsmNgWL+3kF9ybfBYv9
FgX3wIsFi/nDBfck3wWL93kF+yQ4BQ777fhAHAXSFfvAiwWLHPouBffAiwX3wfjRFe2L1taL7AiL
7EDWKYsIKYtAQIsqCIsq1kDtiwgO/Vr4QBwF0hX7wIsFixz6LgX3wIsF+5ccBmAV92aLBfdj98sF
+6qLBQ79WvhAHAXSFfvAiwWLHPouBffAiwX8D/xyFfdniwX3Mff8BfuriwUO/Fz4QBwF0hX7wIsF
ixz6LgX3wIsF9xQcBJ4V90WLBcD4EwX7eosFDvjw9xSLFffAiwWL+TgFi/ca3NX1iwjxi9NFi/sB
CIv9VQX3tosFi/lEBYv3CdHa9waLCPCL106L+xIIi/1NBffBiwWL+YYFi/eH+yz3Hvthiwj7Lov7
IjxM+0AIV/c+Ltz7I4sI+xqL+xFET/s3CH/3bQX7qosFDpX4QPkbFYv3KOTh9xSLCPcSi9c4i/sf
CIv9JwX3wIsFi/lbBYv3mvss9zP7fIsI+0CL+wUyTPswCIf3ewX7r4sFi/7yBffAiwUOlfhA+RsV
i/co5OH3FIsI9xKL1ziL+x8Ii/0nBffAiwWL+VsFi/ea+yz3M/t8iwj7QIv7BTJM+zAIh/d7Bfuv
iwWL/vIF98CLBffxHAUCFfcLi+Drj/c9CPs3iwWHS3lqXYsIR4tP8vsUiwj7EIs6K4f7PQj3OYsF
jsWgsrSLCMuLzST3FIsIDpX5Cvw1FbSAwYTHiwj3g4v3EPcAi/dlCIv3CgWKiwWL+VsFi/ea+yz3
M/t8iwj7QIv7BTJM+zAIh/d7BfuviwWL/vIF98CLBYv5GwWL9yjk4fcUiwj3EovXOIv7HwiL/YwF
i0ptci2LCHCLaY5rjwgOlfhA+RsVi/co5OH3FIsI9xKL1ziL+x8Ii/0nBffAiwWL+VsFi/ea+yz3
M/t8iwj7QIv7BTJM+zAIh/d7BfuviwWL/vIF98CLBe8cBOwV92aLBfdj98sF+6qLBQ6V+ED5GxWL
9yjk4fcUiwj3EovXOIv7HwiL/ScF98CLBYv5WwWL95r7LPcz+3yLCPtAi/sFMkz7MAiH93sF+6+L
BYv+8gX3wIsFePxyFfdniwX3Mvf8BfuriwUOlfhA+RsVi/co5OH3FIsI9xKL1ziL+x8Ii/0nBffA
iwWL+VsFi/ea+yz3M/t8iwj7QIv7BTJM+zAIh/d7BfuviwWL/vIF98CLBc0cBiMV+5mLBYuEBfe1
+7wF93qLBfe097wFi5IF+5mLBfsi+z4FDoL5CHUV9+SL92f3fIv37AiL9+77Z/d8++SLCPvli/tm
+3yL++4Ii/vs92b7fPfliwiL94AV+zSLOvcmi/dXCIv3Wtz3I/c0iwj3NIvd+ySL+1kIi/tXOfsm
+zSLCA6C+Qh1Fffki/dn93yL9+wIi/fu+2f3fPvkiwj75Yv7Zvt8i/vuCIv77Pdm+3z35YsIi/eA
Ffs0izr3Jov3VwiL91rc9yP3NIsI9zSL3fski/tZCIv7Vzn7Jvs0iwj7cvq2Fd6Lzs2L2wiL20jM
OIsIOYtHSos7CIs7z0ndiwj4T4sV3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCA6C+Qh1Fffk
i/dn93yL9+wIi/fu+2f3fPvkiwj75Yv7Zvt8i/vuCIv77Pdm+3z35YsIi/eAFfs0izr3Jov3VwiL
91rc9yP3NIsI9zSL3fski/tZCIv7Vzn7Jvs0iwj3IPrAFfcKi+Hrjvc9CPs2iwWHS3hqXosIR4tP
8vsViwj7D4s6K4f7PQj3OYsFjcWhsrSLCMuLzST3FIsIDoL5CHUV9+SL92f3fIv37AiL9y9h9xg+
7Qj3CvcZBSLnBfsF+xQFM8n7Aq37FosI++WL+2b7fIv77giL+yu0+xbVKQj7BvsVBfQvBfcB9w8F
40z3BGf3GIsIi/eAFUuLV6Nlswj4DfhABZdekliLVAiL+1c5+yb7NIsI+3T3WRWAtoW8i78Ii/da
3Pcj9zSLCMmLvnWxZQgOgvkIdRX35Iv3Z/d8i/fsCIv37vtn93z75IsI++WL+2b7fIv77giL++z3
Zvt89+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5+yb7NIsIJPqqFfdm
iwX7H/fLBfuqiwUOgvkIdRX35Iv3Z/d8i/fsCIv37vtn93z75IsI++WL+2b7fIv77giL++z3Zvt8
9+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5+yb7NIsI+wH6qhX3ZosF
92P3ywX7qosFDoL5CHUV9+SL92f3fIv37AiL9+77Z/d8++SLCPvli/tm+3yL++4Ii/vs92b7fPfl
iwiL94AV+zSLOvcmi/dXCIv3Wtz3I/c0iwj3NIvd+ySL+1kIi/tXOfsm+zSLCPsj+rIV9yP3PgX3
Ivs+BfeZiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ6C+Qh1Fffki/dn93yL9+wIi/fu+2f3fPvkiwj7
5Yv7Zvt8i/vuCIv77Pdm+3z35YsIi/eAFfs0izr3Jov3VwiL91rc9yP3NIsI9zSL3fski/tZCIv7
Vzn7Jvs0iwj3tRwFExX814sFi/tSBfjXiwUOgvkIdRX35Iv3Z/d8i/fsCIv37vtn93z75IsI++WL
+2b7fIv77giL++z3Zvt89+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5
+yb7NIsIi/qmFfdYi/cp9x2L90II+0WLBYs3Q0wriwgqi0LKi98I+0OLBYv7Qvcp+x33WIsIDoL5
CHUV9+SL92f3fIv37AiL9+77Z/d8++SLCPvli/tm+3yL++4Ii/vs92b7fPfliwiL94AV+zSLOvcm
i/dXCIv3Wtz3I/c0iwj3NIvd+ySL+1kIi/tXOfsm+zSLCPes+qoV94X3ywX7s4sF+z37ywX7G4sV
9zj3ywX7oIsFIPvLBQ75ivkIdRX3PYv3HMXq8AjqJfcgUvdCiwj3l4v3RvcNwvdOCPujvgVrNTxd
IosI+yyLJemE90sI+ZGLBYvfBYv4Evt99037t4sI+ziL+xtQLiUILPH7Hsb7PYsI++WL+2b7fIv7
7giL++z3Zvt89+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5+yb7NIsI
+L/4WxWY9x7g7vcjiwj3IIvaMJn7JggOpfcU/DYV98CLBYv46QWUiwW1Mef7APdLiwj3lov3Wfdg
i/gICIv4Evth91X7jIsI+1KLM/sFYjIIfYsFi/dQBfu7iwX4qv4UFfstizP3Gov3XgiL91/i9xf3
LosI9zGL3vsei/tYCIv7WTf7H/swiwgOpRwEi/w2FYscBgAF+7uLBYv7UAV8iwVj5DP3BftSiwj7
jIv7YvtVi/wSCIv8CPda+2D3losI90qL6PcAtOUIlYsFi/zpBft++RQV+zCLN/cfi/dZCIv3WN33
Hvcyiwj3Lovh+xeL+18Ii/teNPsa+y2LCA78Q/cUixX3wIsFi/kQBYv3H/Dq9x6LCLeLxoSmgwiL
96AFcJFkj2yLCPsSiyRDYvseCH+LBYv3VwX7tosFDvxD9xSLFffAiwWL+RAFi/cf8Or3HosIt4vG
hKaDCIv3oAVwkWSPbIsI+xKLJENi+x4If4sFi/dXBfu2iwX3cPciFfdmiwX3Y/fLBfuqiwUO/EP3
FIsV98CLBYv5EAWL9x/w6vceiwi3i8aEpoMIi/egBXCRZI9siwj7EoskQ2L7Hgh/iwWL91cF+7aL
BT4c+cQV92eLBfcy9/wF+6uLBQ78Q/cUixX3wIsFi/kQBYv3H/Dq9x6LCLeLxoSmgwiL96AFcJFk
j2yLCPsSiyRDYvseCH+LBYv3VwX7tosF9074WRX7mYsFi4QF97X7vAX3eYsF97X3vAWLkgX7mYsF
+yL7PgUO+wr40HUV97mL92P3J4v3cAiL9zMj7vtstwj7XbMFIaFlsovDCIvO17ntiwj3AYvKVaM/
CPeeugVh90r7M/cI+52LCPuvi/tP+xiL+2sIi/s79SH3bF8I91VjBe13uWeLUAiLSERb+waLCPsP
i0O+bvQI+6tbBbL7ZPdN+wz3oosIDvsK+NB1Ffe5i/dj9yeL93AIi/czI+77bLcI+12zBSGhZbKL
wwiLzte57YsI9wGLylWjPwj3nroFYfdK+zP3CPudiwj7r4v7T/sYi/trCIv7O/Uh92xfCPdVYwXt
d7lni1AIi0hEW/sGiwj7D4tDvm70CPurWwWy+2T3TfsM96KLCCMcBQIV92aLBfdj98sF+6qLBQ77
CvjQdRX3uYv3Y/cni/dwCIv3MyPu+2y3CPtdswUhoWWyi8MIi87Xue2LCPcBi8pVoz8I9566BWH3
Svsz9wj7nYsI+6+L+0/7GIv7awiL+zv1IfdsXwj3VWMF7Xe5Z4tQCItIRFv7BosI+w+LQ75u9Aj7
q1sFsvtk9037DPeiiwj7HhwFChX3I/c+Bfci+z4F95mLBYuSBfu197wF+3mLBfu1+7wFi4QFDvsK
+Fn8NhX3IIsF9zuL072L9w8Ii/VExPsShQiP0AX3laD3RPcgi/dfCIv3MyPu+2y3CPtdswUhoWWy
i8MIi87Xue2LCPcBi8pVoz8I9566BWH3Svsz9wj7nYsI+6+L+0/7GIv7awiL+zv1IfdsXwj3VWMF
7Xe5Z4tQCItIRFv7BosI+w+LQ75u9Aj7q1sFr/tV9zb7CfeCewhy+zEF5osFy4uke4tfCItfcnlL
iwj7E4sFDvsK+NB1Ffe5i/dj9yeL93AIi/czI+77bLcI+12zBSGhZbKLwwiLzte57YsI9wGLylWj
Pwj3nroFYfdK+zP3CPudiwj7r4v7T/sYi/trCIv7O/Uh92xfCPdVYwXtd7lni1AIi0hEW/sGiwj7
D4tDvm70CPurWwWy+2T3TfsM96KLCPseHAY5FfuZiwWLhAX3tfu8Bfd5iwX3tfe8BYuSBfuZiwX7
Ivs+BQ7c9xuLFffAiwWL+rIFi/cP4tv3FosI9xaL2DmL+wMIiyNFMyCLCDyLBYv7gAX3CYsF9ymL
6TyL+wsIi/sHNj77GYsI+yiLBYv7igX3V4sF962L91b3K4v3lwiL92T7Dvcq+1eZCIubBfcbst33
Cov3LQiL95v7gvcf+7OLCPvGi/td+zCL+5UIDvyX+T/68hX7ZYsFi/eeBfvAiwWL+54F+y6LBYv7
eQX3LosFi/zgBYv7YfcO+wT3dIsIx4vOks6fCGD3dQV1hVmEdIsIQoturIvSCIv4xgX3ZYsFDvyX
+T/5ahX7ZYsFi/c3BfdliwWL93kF+2WLBYv3ngX7wIsFi/ueBfsuiwWL+3kF9y6LBYv7NwX7LosF
i/tSBfcuiwWL+38Fi/th9w77BPd0iwjHi86Szp8IYPd1BXWFWYR0iwhCi26si9IIi/dlBfdliwUO
/Jf3QhwFaBWL+54F+y6LBYv7eQX3LosFi/zgBYv7Odoi9yhpCG/7QgXmiwXLi6R7i18Ii19yeUuL
CPsTiwWL+wsF9yCLBfc7i9O9i/cPCIv1RMT7EoUIkNMFxozNksyeCGD3dQV1hVmEdIsIQoturIvS
CIv4xgX3ZYsFi/d5BftliwWL954FDvv990IcBWgVi/ueBfsuiwWL+3kF9y6LBYv84AWL+2H3DvsE
93SLCMeLzpLOnwhg93UFdYVZhHSLCEKLbqyL0giL+MYF92WLBYv3eQX7ZYsFi/eeBfcP+xYV90WL
BcD4EwX7eosFDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKL
P96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwgOlfiVfRX3Pov3BuPK9zIIj/t8BfewiwWL+vIF
+8GLBYv9GwWL+ygxNfsTiwj7Eos/3ov3HwiL+ScF+8CLBYv9WwWL+5r3Lfsz93yLCCscBQYV3YvO
zYvbCIvbSMw5iwg4i0hKizsIizvOSd6LCPhPixXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J3osI
DpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKLP96L9x8Ii/kn
BfvAiwWL/VsFi/ua9y37M/d8iwj3nRwFEBX3C4vg64/3PQj7N4sFh0t5al2LCEeLUPL7FYsI+xCL
OiuH+z0I9zmLBY7FoLK1iwjKi84k9xOLCA6g9xT8NhX3v4sFi/jKBcEj5mnWiwjbi+yyvvcSCKz7
BuZO9yuLCPcSiwWL938FX4sFT4tzpIvDCIv5tgX7v4sFi/0pBYv7LjQ/+w+LCPsOizHXi/cuCIv5
KQX7v4sFDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKLP96L
9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwihHAT6FfdniwX7H/fLBfuqiwUOlfiVfRX3Pov3BuPK
9zIIj/t8BfewiwWL+vIF+8GLBYv9GwWL+ygxNfsTiwj7Eos/3ov3HwiL+ScF+8CLBYv9WwWL+5r3
Lfsz93yLCJscBPoV92aLBfdj98sF+6qLBQ6V+JV9Ffc+i/cG48r3MgiP+3wF97CLBYv68gX7wYsF
i/0bBYv7KDE1+xOLCPsSiz/ei/cfCIv5JwX7wIsFi/1bBYv7mvct+zP3fIsIeRwFAhX3I/c+Bfci
+z4F95qLBYuSBfu197wF+3qLBfu1+7wFi4QFDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvB
iwWL/RsFi/soMTX7E4sI+xKLP96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwj4MhwF9xX81osF
i/tSBfjWiwUOlfiVfRX3Pov3BuPK9zIIj/t8BfewiwWL+vIF+8GLBYv9GwWL+ygxNfsTiwj7Eos/
3ov3HwiL+ScF+8CLBYv9WwWL+5r3Lfsz93yLCPcRHAT2FfdYi/cp9x2L90II+0SLBYs3Qkwriwgq
i0LKi98I+0OLBYv7Qvcp+x33WIsIDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsF
i/soMTX7E4sI+xKLP96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwj3ERwEuBX3K4v3EPcHi/cj
CIv3IvsQ9wf7K4sI+yyL+w/7B4v7IgiL+yP3D/sH9yyLCIv3HhVJi1XAi84Ii83AwM6LCM6LwFaL
SQiLSFZWSIsIDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKL
P96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwj4KhwE+hX3hffLBfuziwX7PfvLBfscixX3OffL
BfugiwUg+8sFDpX4lX0V9z6L9wbjyvcyCI/7ZgWKiwU1TlU1iy0Ii/sa9wA99zCLCN2L26K8pwhK
9zAFdX5xgW6LCFuLc6eLuQiL0cXC9bsIi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKLP96L9x8Ii/kn
BfvAiwWL/VsFi/ua9y37M/d8iwgOZvhPixX36YsF+DH68gX7z4sF+0782AVsJnMndCMIc/Ny8Gzv
CPtQ+NgF+9OLBQ74cPf9ixX3xYsF9xD4QwWm6aX3FKX3Cgil+wml+xSnLAj3EPxDBffFiwX34Pry
BfvTiwUq/DEFbvsTbPshbvs5CGv3Omf3IW/3Eggn+DEF+6iLBSX8MQVt+xNn+yJs+zcIbfc6afch
cPcRCCr4MQX7z4sFDvhw9/2LFffFiwX3EPhDBabppfcUpfcKCKX7CaX7FKcsCPcQ/EMF98WLBffg
+vIF+9OLBSr8MQVu+xNs+yFu+zkIa/c6Z/chb/cSCCf4MQX7qIsFJfwxBW37E2f7Imz7Nwht9zpp
9yFw9xEIKvgxBfvPiwX5S/cqFfcj9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAUOPrWL
FffSiwX3EPdnBbTTrNOr0QisRa5DtUMI9xD7ZwX31osF+/34zgX37fi4BfvSiwUi+0QFYUFoQmpE
CGrSadRi1Qgm90QF+9iLBffm/LQFDmv3DPwgFbZ61X7aiwj3dIv3CvcFz/dJCPhvHATiBfvPiwX7
WPzYBWsrcSt0Jwh27nfrbewI+1D42AX704sF+Dj+9QWDTwV++wQ4ZvsNrAhmlAUOa/cM/CAVtnrV
ftqLCPd0i/cK9wXP90kI+G8cBOIF+8+LBftY/NgFaytxK3QnCHbud+tt7Aj7UPjYBfvTiwX4OP71
BYNPBX77BDhm+w2sCGaUBfkfHAWiFd6Lzs2L2wiL20jMOIsIOYtISos7CIs7zkndiwj8T4sV3ovO
zYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCA5r9wz8IBW2etV+2osI93SL9wr3Bc/3SQj4bxwE4gX7
z4sF+1j82AVrK3ErdCcIdu53623sCPtQ+NgF+9OLBfg4/vUFg08FfvsEOGb7DawIZpQF99UcBZYV
92aLBfdj98sF+6qLBQ5r9wz8IBW2etV+2osI93SL9wr3Bc/3SQj4bxwE4gX7z4sF+1j82AVrK3Er
dCcIdu53623sCPtQ+NgF+9OLBfg4/vUFg08FfvsEOGb7DawIZpQF97McBZ4V9yP3PgX3Ivs+BfeZ
iwWLkgX7tfe8Bft5iwX7tfu8BYuEBQ4v9wyLFfo5iwWL94YF/K+LBYuTBfic+TEFi/dbBf4ViwWL
+4YF+KqLBYuDBfy7/UIFDi/3DIsV+jmLBYv3hgX8r4sFi5MF+Jz5MQWL91sF/hWLBYv7hgX4qosF
i4MF/Lv9QgX39vrKFfdmiwX3Y/fLBfuqiwUOL/cMixX6OYsFi/eGBfyviwWLkwX4nPkxBYv3WwX+
FYsFi/uGBfiqiwWLgwX8u/1CBfhj+s4V5YvVz4vhCIvgQdAxiwgwi0FGizYIizXVR+aLCA4v9wyL
Ffo5iwWL94YF/K+LBYuTBfic+TEFi/dbBf4ViwWL+4YF+KqLBYuDBfy7/UIF99QcBW0V+5mLBYuE
Bfe0+7wF93qLBfe197wFi5IF+5mLBfsi+z4FDvT3FhwF0hWLHPouBffIiwWL98gF93KLBff4i/dX
91SL95kIi/eX+1f3Vfv4jAj7cowFi/enBYv+RhWL+EQF93KLBfdJi9ooi/sMCIv7Cjwt+0mKCA5l
+k4cBXwVdPceBfub+xoF+wjW+xTD+xWsCGn7NgXSbc9nymMI+2MiBaH7HwX3x/cwBfcHLOb7Ar77
BQh7iwVS0ivO+x+LCPugi/tN+3eL+70Ii/vS92b7bffSigj33oz3Y/d7i/f/CIv3z/so95P7Z/dG
CPs//usV+ziLOPcei/dLCIv3Sd33Gvc5iwj3QIvZ+yeL+0EIi/tQMPsU+zOLCA7X+QD7XRX3DIsF
i/dJBffanfdS9z6L95QIi/eO+1b3FPuPxQhEnAWL+AkF9wp71EqVIwj3u4sFhveL+1T3Rfu/ngiL
90sF+wyLBYv7SwX7tnT7YftBi/uPCIv7bfcr+xP3kE4I53QFi/weBfsamyzVgvcZCPu9iwWT+773
YPs699d5CPcM95gVi/f+BfcZZtdciy8Iiyk6RPsUegj7DPkwFSWqO7uL6QiL4MzN9wmcCA5P+MmL
FfcLiwWL9z4F94Ke9zr3ILL3bwj7q74FdyZSRjR4CIv5MgXgeMNJoCoI96u/BWT3afs69x77gJ4I
i/c+BfsLiwWL+z8F+8Bw+0z7dIv72AiL+9b3TPt098BwCIv3hhX7Ca1O9xSL9z4Ii/dAyPcT9wms
CA4q9+wcBdIV+86LBffg/WcF+4+LBYv7RQX304sFi/sDBfvTiwWL+0UF99OLBYv7wgX3wYsFi/fC
Bfe9iwWL90UF+72LBYv3AwX3vYsFi/dFBftziwX34/lnBfvQiwX7g/zaBQ626YsV+beLBfdpi/cD
9wCL910Ii8MF+6uLBYtTBYtlenpliwj8eIsF2q7Jx4f1CIX3VQX4FYsFi/dWBfwciwWF90UFhvcp
zuX3KIsI9waLzEif+w8I9623BWP3ivtT9y77kosI+72L+2r7VZ37zwiT+zYF+yeLBYv7VgX3MIsF
l/uCBZAkTVb7A4sIDvcd+uH6YxX8nYsFvPdI9wTd9yuLCPcWi+lMx2AI9wb3hwX7AuP7Grv7LosI
+82L+4H7V0L76Aj7LIsFUPsxBfdSiwWJc4pyi3EIi3OMc4x0CPsWiwVQ+zYF92eLBdT75veB+1T3
zYsI9yqL9x639OQI+wf3hQVUYi1O+xWLCPsri/sE21r3Rgj3xosF2Pc2BfwtiwWKooqii6QIi6WM
pI2jCPhviwUO9wj5RncV+A6L92/3rYv4dwiL+Hb7cfew/AyLCPwLi/tx+7CL/HYIi/x393D7rfgM
iwiL95EV+0yLJvdMi/fbCIv32/H3T/dLiwj3TIvx+06L+9wIi/vbJftM+0yLCA78EvmBHAXSFfvb
iwX73ft7BYv7qwX36feFBZWLBYsc+zsF98WLBQ6k9xCLFfqyiwWL948F/QqLBYuWBfd193IF98X3
rdv3Hov3OwiL95b7ZvdK+8+LCPvJi/tq+0+L+7YI97iLBYv3JeXj9x+LCPcZi+05i/sZCIv7DEA3
+xv7GAj8pPyDBQ7E+Sd3Fffgi/eB90uL95IIi/dN+wj3GfttqAiLlgX3Oav3BvcKi/c7CIv3fftg
9037xosI+8OL+3n7Rof7kwj3uosFjvcI9tT3FosI9xWL4j2L+wcIi/sLJjr7JYsI+x6LBYv7dwX3
HosF90GL9DWL+w8Ii/sNJDj7J4sI+yGL+wDUhvcECPvHiwWP+5f3fPtH99iLCA73DPD3nRX5XYsF
i/udBfe5iwWL950F906LBYv3igX7TosFi/pnBfwTiwX9A/5sBfljkBX8L4sFi5cF+CP5CwWXiwUO
t/ksdxX324v3dPdri/fACIv3svta92D7oYsI+xWL+wRXVkMIg4sFsvgNBfkciwWL95AF/hmLBUP9
ogX3plsFucbksuSLCPcti/cA+wOL+zMIi/syIfsA+ymLCPsUiyPahfcJCPu9iwWR+5P3c/tL98aL
CA7M+UB3Fffdi/d0922L98EIi/es+1j3Xfubiwj7N4v7JD1I+xYIgYsFi/e68/dK91mLCPcKi95K
pCII98CLBW33iftf91D7uYsI/AKL+3/7v4v8iQiL/Lb3s/tM98OLCIn3hhX7KIv7AfcMi/cnCIv3
JvcF9w33JosI9yiL9wD7CIv7KgiL+yz7A/sI+yeLCA5B90WLFffRiwX5AhwE0gWL95QF/qWLBYv7
kAX5ZosFi4EFDs/5LncV9+GL94X3Rov3hgiL9077JPcu+0WpCIuUBfcvrPcD9xuL9zcIi/d5+3H3
P/u+iwj7v4v7b/s+i/t6CIv7N/cA+xv3M2oIi4IF+0pt+x/7Lov7TgiL+4b3gvtG9+KLCIv3dhX7
Losm5Yv3FAiL9xj26fcoiwj3J4v3ACyL+xcIi/sVJTL7LYsIi/kwFfsUiy/fi/cLCIv3DOXb9xaL
CPcWi+U6i/sLCIv7Cy43+xOLCA7M+RB1FfgCi/d/98GL+IoIi/i1+7T3TPvAjQj73437dPtwi/vB
CIv7rPdX+173nYsI9zeL9yPbz/cVCJWLBYv7uyH7TPtYiwj7Cos4z3P1CPvCiwWp+4v3X/tS97qL
CJb5iRX7KIv7APcHi/crCIv3KvcD9wn3J4sI9ymL9wH7DYv7JAiL+yf7BfsN+yeLCA73A/jXdRX3
FYv3JLL3AN8I5iYF99CLBftz95UF3PbA9y+L918I+4+LBYsqczNkQgj7j/e1BeTLBfcO5Nf3BYv3
HgiL91X7J/cy+4KLCPuHi/s0+ziL+2kIi/sbyvsB2yYI+zj7BPsCI4v7RQiL+3v3UftM98mLCPdv
98UVSmJCdUOLCPsUizXTi/cFCIvatcHdxwiXkwXD99MVUNVnyYvOCIvexMLkiwjki71Vi0YIi0db
VE1iCA780fdi+GwV96uLBaH6jgX714sF9zYc+hsV9IvU0IvvCIvwQtAiiwgji0JGiyYIiyfURvOL
CA780fdN/AMV99eLBXX6jgX7q4sF9x/3LBX0i9TQi/AIi+9C0CKLCCOLQkaLJwiLJtRG84sIDvsL
+Br4XhX3oIsFi6MFi/ckv8H3CNAI9x3d4faL9z4Ii/eQ+173Kvuziwj7mYv7bPsfh/u0CPe0iwWQ
9w7lyuyLCPCL3EiLJAiLKkZLMVEI+w8/RkmL+5MI9xv8iRXzi9TQi+8Ii/BC0COLCCKLQkaLJgiL
J9RG9IsIDvsL+Yj5KBX7oIsFi3MFi/skV1X7CEYI+x06NfsAi/s+CIv7kPde+yr3s4sI95mL92v3
H5D3tAj7tIsFhvsOMUwqiwgmizrOi/IIi+zQy+XFCPcO19HNi/eTCPsb+IkVIotCRosnCIsm1Eb0
iwjzi9TQi/AIi+9C0COLCA78gfc9+PMVi/vA5PvG9z37rAj3q4sF+zj4Ckj3jov3mgiL98Dh9//3
JffLCPuriwX7K/uGIPwmi/veCA78gc77qxX3qosF9zz3quX3xov3wgiL994g+Cf7K/eFCPuqiwX3
JPvL4fv/i/vACIv7l0v7jPs6/A8IDvyB90r7qxX4fIsFi/d4BftbiwWLHAV8BfdbiwWL93gF/HyL
BQ78gfH7qxX4fYsFixwHRAX8fYsFi/t4BfdbiwWLHPqEBftbiwUO+8X57/urFYv3dgX7QYtezov3
IwiL920Fi/cBY/cA+1e8CIuhBfdXu7P2i/cCCIv3bgWL9yS4zPdBiwiL93cF+7qL+15Ui/v0CIv7
QwWL+yJXS/snhQhziwWL+6QFo4sF9yeFv0qL+yIIi/tCBYv79fdeVfe6iwgO+8Xx+6sV97mL917B
i/f1CIv3QgWL9ynEy/c6jAiL96IFiYsF+ziMUsqL9ykIi/dDBYv39Ptewvu5iwiL+3cF90GLuEmL
+yMIi/tuBYv7AbMg91ZaCIt0BftWW2P7AIv7AQiL+20Fi/sjXkj7QYsIDvnE+rr8QBX3Yov3Vb7v
uwg892QFOGj7K2H7N4sI/HWL+5X3k4v4ZQiL+F33kfek+GyLCPhUi/d0+5iL/BoIi/uYYPsK+xKL
CE2Lb7OLywiL+TcF+2KLBYslBYCLBWTUKL/7FosI+5eL+0X7YIv7uwiL+773MPte96aLCPcxi/cA
z7DvCJOLBZ77CPcMWPcWiwj3vov3CPeZi/fhCIv4fvv3+AT81osI/QCL++j8GIv80wiL/Oz39/vs
+PmLCGP5LxX7NYtA9xCL9zwIi/cy4vcB9yyLCPcwi+A/i/tUCIv7Uzwn+zmLCA7L+UaLFfd3iwXI
+AkF92CLBbL3dgX7YYsFuve3BfdhiwWx93cF+2GLBcj4CQX7d4sFTvwJBfu9iwXI+AkF+3eLBU78
CQX7YIsFZft3BfdhiwVb+7cF+2CLBWT7dgX3YosFTvwJBfd3iwXI+AkF97yLBfuX93YVu/e3Bfe8
iwVb+7cFDve7+Z93Ffchi/cWu/PeCPca+xsF9yL3IgX7I/cfBczusfcNjPcXCIr3HmL3EETxCPcs
9yoF+yL3IgX7KPsqBSbX+xG3+xuLCPsai/sQYCZBCPsn9ycF+x77IgX3JvsnBUQlYfsSi/sfCIv7
GbH7Dc0nCPsd+xwF9x77IgX3GfcYBfI69xZc9yCLCIv3UBX7g4r7UPdXi/eKCIv3jfdQ91P3g4sI
93+L91P7U4v7jQiL+4r7U/tX+3+MCA78avmUHAYYFfuYiwX8dBz5CAX3mIsFDvyM+J4cB7IV+7CL
BYsc9m4F97CLBQ78z/dp+DIVi/1KBfegiwWL+UoFi/rIFfugiwWL/UcF96CLBQ78aviQ+3QV95iL
Bfx0HAb4BfuYiwUO+8f5xvlxFf06iwWL+4QF+TqLBQ77hfqU+XEV/pSLBYv7hAX6lIsFDsYcBOT5
pBUc+2KLBYv7gwUcBJ6LBQ75oxwIAPlxFRz4AIsFi/uEBRwIAIsFDvmjHAgA+XEVHPgAiwWL+4QF
HAgAiwUO+7r4efemFfdFi/cj9yOL90UIi/dF+yP3I/tFiwj7RYv7I/sji/tFCIv7Rfcj+yP3RYsI
Dv0J9zn5+hX3wIsF4/kABftgiwUO/Qn3Ofn6FfdgiwX3TPkABfvAiwUO/M/3ffn6Ffd4iwWp+QAF
+7WLBQ77G/d9+foV93iLBan5AAX7tYsF+Gb9ABX3eYsFqfkABfu1iwUO+zP5D/n6FffAiwXj+QAF
+2CLBf0i/QAV98CLBeP5AAX7YIsFDvtE+P/5+hX3YIsF90z5AAX7wIsF/LL9ABX3YIsF90z5AAX7
wIsFDvtx+NH8HxX3YIsF90z5AAX7wIsF/LH9ABX3YIsF90z5AAX7wIsFDv029wz8HxX3YIsF90z5
AQX7wIsFDv0J+Gv5+hUz+QAF+8CLBfdM/QAFDvzZ9wv8HxX3YIsF90z5AAX7wIsFDvzZ9+p4Fe2L
1taL7AiL7EDWKYsIKYtAQIsqCIsq1kDtiwgO+af6lngV7YvW1ovsCIvsQNYpiwgpi0BAiyoIiyrW
QO2LCP1AixXti9bWi+wIi+xA1imLCCmLQECLKgiLKtZA7YsIHAVYixXti9bWi+wIi+xA1imLCCmL
QECLKgiLKtZA7YsIDvzZ9+r5ZxXti9bWi+wIi+xA1imLCCmLQECLKgiLKtZA7YsIi/16Fe2L1taL
7AiL7EDWKYsIKYtAQIsqCIsq1kDtiwgO/Mf3C/wfFfdgiwX3TPkABfvAiwX3LfiGFe2L19aL7AiL
7D/WKYsIKos/QIsqCIsq10DsiwgO/Nn36virFe2L1tWL7AiL7UDVKYsIKYtAQYspCIsq1kHtiwgO
4vh+9yQV99OLBfwe+GwF+B74bAX704sF/CX8bAX5+vxsFffSiwX8HvhsBfge+GwF+9KLBfwl/GwF
DuL4s/ckFffTiwX4JfhsBfwl+GwF+9OLBfge/GwF/fL8bBX30osF+CX4bAX8JfhsBfvSiwX4Hvxs
BQ73Efc6+GsV+o/8WAWL97MF/Un3rgWLmAX5SfeuBYv3tQX+j/xaBQ73ERwEyPhrFYv3iwX+j/ha
BYv7tQX5SvuuBYt9Bf1K+60Fi/uzBQ73EfdZ93oV+nmLBYv3kAX+eYsFi/d3Ffp5iwWL948F/nmL
BQ73EfjM3RX3kosFi/gdBfgWiwWL94QF/BaLBYv4HQX7kosFi/wdBfwViwWL+4QF+BWLBQ73Efqh
0BX3TfdNBfvn9+gF9+f35wX7TfdQBfvo++kF++j36QX7TvtQBffn++cF++f76AX3TvtNBffo9+cF
DvcRHASy+WAV/omLBYv7hgX6iYsF/I/39RXpitjYi+sIi+k+2C2LCCuLPj6LLQiLK9k+6owIi/27
FemM2NeL7AiL6D7XLYsIK4s+P4suCIsq2D/riggO9xH3TfkpFfgTiwWL+5MF95KLBYv3kwX4EosF
i/d+BfwSiwWL95QF+5KLBYv7lAX8E4sFi/3aFfqPiwWL94UF/o+LBQ73Efcx+CkV932LBYj3Db+7
0IsIvIuldclUCPA012Ttiwj3T4v3Gvcmg/emCPt9iwWN+whZVkWLCFiLbKZSvAgg6kGrL4sI+1WL
+xT7JpP7pggO9xH59/exFfeRiwWL+IUF/h2LBYv7hAX5IIsFDvu2+mOLFf5jiwWL+3sF+mOLBQ77
oND5whX3e4sF91T4SQWYiwX3VPxJBfd7iwX7x/kVBfuJiwUO+wz4cPkgFfdUiwV597AF94L7MwXq
9zwF+5P3EQX3k/cRBSz3PgX7gvszBZ33sAX7VIsFnvuwBfuC9zMFKvs+BfeV+xEF+5X7EQXs+zwF
94L3MwUO6/k89+4V99aL95j3mYv31QiL99X7mPeZ+9aLCPvVi/uY+5mL+9UIi/vV95j7mffViwiL
9y0V+4CL+1X3VIv3gQiL94H3VfdU94CLCPeBi/dU+1SL+4EIi/uC+1P7U/uCiwj7Zvc7FfceiwWL
90kF5osF3/tJBfctiwUj92MFvqiuv4vUCIv3BDXLKIoI+5uLBfce+5MVi/cvBeWLBbGLr3WLVgiL
VWhxY4sIDvjz+jx0Ffg8i/fs9+yL+DwIi/g8++z37Pw8iwj8PIv77Pvsi/w8CIv8PPfs++z4PIsI
i/eBFfu5i/uC94KL97kIi/e594L3gve5iwj3uYv3gvuCi/u5CIv7ufuC+4L7uYsI/Cr4phWL+3f3
TftM93iLCPdbi/c19yKh91EI+2eLBXtARlY1iwj7B4ss6Yv3BwiL9wjq6PcHiwjhi9dWmz8I92iL
BXP3Ufs79yP7W4sI+3iL+037TYv7eAgOufoM+k4V1YsF9w/3xwWL+8cF9xiLBYv4rAX7MosF+xr7
+QX7G/f5BfsxiwWL/KwF9xeLBYv3yAX8nPvIFfcZiwWL+D4F9zaLBYv3AgX8XYsFi/sCBfc2iwUO
+9j4a/mpFfdYivcz9zOL91gIi/dZ+zP3NPtYiwj7WYv7M/s0i/tZCIv7WPcz+zP3WYwIi/ddFTaM
R8+L3wiL4M/P4IsI34vQR4s2CIs3Rkc3iggO+6b5CPmaFY9zkXOSdgj3SosFdMqGyIvGCIv3zgWL
90v7C+j7R4sI+1WL+xMoi/sbCPdFfQWLzMCu5YsI3IuxW4s7CItYBSOLBfuAi/sHOIv7KAiL+x3n
MPc2iwjvi86wtbgIg/eYFYv7GwVnaUtuVIsIOItmrYvBCIvFwb/3CYsIDvuq9x76qBWK+2L3Hfsn
93KLCPdvi/ca9yeL92IIi9gFi/dk+xz3Kftwiwj7bYv7H/spjPtkCPdGixWL9wjH6PcJiwj3C4vE
L4z7CQiLPgWL+wtSNPsJiwj7DItP4ov3CwgOZPnlixX3h4sFixwF0gX8kYsF+9uL+0X7XYv7nwiL
+6P3Rftb99uLCOGLBYv5VAX3SIsFDlL6i/r1FYr3dfs89zj7kIsI+4eL+z/7LIv7YwiL+wO8NdNF
CIuIBT52KEqC+w4Ievte9y4w6WAI96r7FQXDb9pgjD0IikE9bT6JCPsHhkXBi+oI+56LBYv7hvdL
+zD3nYsI94WL9073F4v3eQiL9wNg4jvRCI6NBc6f9MuY9wkIoPdp+0HnPq8I+6r3FwVQpDrAi9II
i9HNsNyLCPKLvlGMPAjs/OsVhEpJZFyiCPuI9wMFOq5bupTECJPOx6++dAj3i/sGBd1ntVuFWAgO
/Nv4zRwGuBX7josF+2T7EAWL+1kF92v3EgWViwWL/Q0F932LBQ771/cG+hAV+WuLBYv3SwX8J4sF
i5MF3MMF96b3J6jti+gIi/cr+yDx+3mLCPtoi/skJYv7Ogj3cosFi8fAq9yLCNqLx2aLTAiLW2Vr
N04I+/j7lAUO+7/4c/oGFfd5i/c48Iv3KQiL8D/M+zObCIuTBfcIld3Ji+QIi/ch+yT1+2WLCPtg
i/s2JIr7LQj3dIsFjLjGqNuLCNqLvGyLWQiLVlNnPYsIIIsFi/sZBfaLBeWLxmaLVQiLVlJpNYsI
OItOqoq4CPuCiwWM+y/3SCH3XosIDviw92mLFfdjiwX6lBwF0gX7Y4sFIRz6LhX464sFi/c4BfvS
iwWLlQXFyQX3cPdhqNuL1wiL9x77CfH7UosI+0GL+xAti/suCPdWiwWLxrSrx4sIx4u9Z4tLCItV
cGJFSAj7uPuoBf0jHAVEFft5iwX7O/sSBYv7SgX3TPcgBZSLBYv9KAX3X4sFDvhn+nP3BBX4FYsF
i/sEBfdViwWL9wQF7YsFi/c3BSmLBYv4vQX7k4sF+9f8wQX9nvujFfdjiwX6lBwF0gX7Y4sF/Y2L
Fft5iwX7O/sSBYv7SgX3TPcgBZSLBYv9KAX3X4sF+h/8FxX7TosFi5cF90P3yAWWiwUO+P8cBHb3
BBX4FosFi/sEBfdViwWL9wQF7IsFi/c3BSqLBYv4vQX7k4sF+9j8wQX9nvujFfdkiwX6lBwF0gX7
ZIsF/nX92RX3VIv3H/CL9yMIi/RNzPsVmgiLlQXomcvLi+UIi/cV+wX3AvtGiwj7Oov7IS6I+yEI
91aLBY23wabGiwjDi7Fqi1kIi1RaYUyLCDOLBYv7JgXjiwXci7lhi1QIi1VcZ0uLCFCLV6GGpQj7
Y4sFj/sg9yw99ziLCBwEdPwOFftPiwWLlwX3Q/fIBZeLBQ75wxwGIXEV92aL9wf3KYv3RwiL2QWL
90f7BPcq+2mLCPtji/sK+yqL+0cIiz0Fi/tF9wX7K/doiwj+tvm5Ffdmi/cH9ymL90cIi9kFi/dH
+wT3Kvtpiwj7Y4v7Cvsqi/tHCIs9BYv7RfcF+yv3aIsIL/2fFfdjiwX6lBwF0gX7Y4sF/jj8pBUz
i27Ti9QIi9kFi9Go2OOLCOeLo0CLQwiLPQWLQnBDMosI+rb9uRUzi2/Ti9QIi9kFi9Gn2OOLCOiL
okCLQwiLPQWLQnFDMYsIDvyZ9z0cBOwV92aLBfdj98sF+6qLBQ78mfgDHATsFfdniwX7H/fLBfuq
iwUOlfg0HAT4Fd2Lzs2L2wiL20jMOYsIOItISos7CIs7zkneiwj4T4sV3YvPzYvbCIvbR8w5iwg4
i0hKizsIizvOSd6LCA78Avl3HAXpFfzXiwWL+1IF+NeLBQ78m/eA/DYV9yCLBfc7i9O9i/cPCIv1
RMT7EoUIkOMFi7cF+weLBWb7cQXniwXLi6N7i18Ii19zeUuLCPsTiwUO/aAO/aAO97f5dIsV+FmL
96X3rIv4ZgiL+GT7pfes/FSLCPyliwWL/RcF+1SLBYv7YAX3VIsFi/0XBffF95sVi/gQBfgKiwWL
92AF/AqLBYv4EAX3YosF97GL9yv7KIv74QiL++P7K/so+7KLCA73avknixX4WYv3pfesi/hmCIv4
ZPul96z8VIsI/KWLBYv9GgX7CYsFi/taBfcJiwWL/RoF98X3mxWL+BMF+F6LBYv3WgX8XosFi/gT
BfdiiwX3sYv3Kvsoi/vhCIv74/sq+yj7s4sIDviOHAR2dxX3x4v3UPc8i/fBCIv6pQX7w4sFi/6q
BYv7JEJB+wuLCPsMi0HVi/cjCIvnBfvGiwWLNAWL+8D3Uvs898qLCP1SHAXmFfvFiwWLHPouBffF
iwUOOfcfixX6SIsFi/eRBf0WiwWLHATVBfvGiwX49/1/FeWL1dCL4AiL4UHPMYsIMItBR4s1CIs2
1UbmiwgO8dYcBNUV+FyLBYv8PAX7rosFi/thBfeuiwWL/PQF98aLBYv49AX3r4sFi/dhBfuviwWL
+DwF+FuLBYv3kQUc+z+LBQ5L+ED68hX7wIsFi/7yBffAiwWL+FQF54sF9738VAX3/4sF/Cv4xgX4
OPjABfv/iwX7yfxaBS6LBQ775PnJ+XEV/TqLBYv7hAX5OosFDvvk+cn5cRX9OosFi/uEBfk6iwUO
HATxFQAAAAEAAAAEAADGOOAyXw889QADCAAAAAAA4YBTjQAAAADhgFPX+bP9UxSqCOcAAQADAAIA
AAAAAAAFQAFIBfkAMQX5ADEF+QAxBfkAMQX5ADEF+QAxBfkAMQX5ADEF+QAxBfkAMQguADEFSwCH
BesAXgXrAF4F6wBeBesAXgXrAF4F6wBeBccAhwXHAIcE3ACHBNwAhwTcAIcE3ACHBNwAhwTcAIcE
3ACHBNwAhwTcAIcE3ACHBLIAhwYBAF4GAQBeBgEAXgYBAF4GAQBeBfoAhwX6AIcGdQBLAj8AhwI/
/60CP//rAj8AhwI//40CP//FAj///wI//8cCPwAQAj8AfAStAEQErQBEBcEAhwXBAIcEhgCHBIYA
hwSGAIcEhgCHBNgAFwd0AIcGGQCHBhkAhwYZAIcGGQCHBhkAhwYZAIcGKgBeBioAXgYqAF4GKgBe
BioAXgYqAF4GKgBeBioAXgYqAF4GKgBeCCQAXgUvAIcGNwBeBUEAhwVBAIcFQQCHBUEAhwU9AFUF
PQBVBT0AVQU9AFUFPQBVBVcASwVXAEsFVwBLBdsAhwXbAIcF2wCHBdsAhwXbAIcF2wCHBdsAhwXb
AIcF2wCHBdsAhwXbAIcF+QAxCE0AMQhNADEF6AAzBdkAMQXZADEF2QAxBdkAMQVQAHAFUABwBVAA
cAVQAHAEpQBEBKUARASlAEQEpQBEBKUARASlAEQEpQBEBKUARASlAEQEpQBEB0gARAULAIAFCwCA
BLUAUQS1AFEEtQBRBLUAUQS1AFEEtQBRBQsAUQULAFEGCQBRBMQAUQTEAFEExABRBMQAUQTEAFEE
xABRBMQAUQTEAFEExABRBMQAUQMvABQCwgCABQ4AUQUOAFEFDgBRBQ4AUQUOAFEE+wCABPv/9wT7
/34CKwBxAisAgAIr/6MCK/+6Aiv/4AIrAIACK/+CAiv/9AIr/70CKwADBFcAcQIr/84CK/+CBKQA
gASkAIACKwCAAiv/7gOYAIACKwCAAisAMQMpAIAHTQCABPsAgAT7AIAE+wCABPsAgAT7AIAE+wCA
BOgAUQToAFEE6ABRBOgAUQToAFEE6ABRBOgAUQToAFEE6ABRBOgAUQfnAFEFCwCABQsAUQNCAIAD
QgCAA0IAMwNCADUEewBOBHsATgR7AE4EewBOBHsATgVCAIcC7gAUAu4AFALuABQDiAAUBPsAgAT7
AIAE+wCABQYAgAT7AIAE+wCABPsAgAT7AIAE+wCABPsAgAT7AIAE+wCABMwAHwbNAB8GzQAfBKQA
KgTRAB8E0QAfBNEAHwTRAB8ElQB4BJUAeASVAHgElQB4BVoAggTLAFEFPQBVBLUAUQSQAB4FHABe
BXoAOgVlAF4DcwBdBQoAbgUqAGMFaQBlBR0AgQUyAF4EpwBLBTUAXgUyAF4FYABRArQAqQK0AKkE
egBPBHoAYQMEAKkDBABDAwQAtgMEAGYDwACMA8AAZgghAF4FMQAWBhgAhwMbABwC+QDuArYA1QMb
ABwDvgCMBAAAAAUsAEYIAAAACAAAAAPLAKUCfAClAnwApQK2AMoEagDKBFIApQRBAKUEFAB4Ak8A
eAJ8AFMCrAB3AqwAqQgEAKkCrACpAr4AdwKsAKkFSABZBUgASwVuAKYFbgDNBW4AxQVuALcFbgCr
BW4AvQVuALkFbgCdBW4A1wPPAAAD5QBFBHkAoAVRAGMHUACoBR8AUgOtAHMD3wClA9sAigTKAE8E
uABzAqoAbwOuAGEDxgBgBw0AUAbEAFAHXABLCCAAugLsAKkC7AChBPsBCgODAKAC6gDsAeUAAAHl
AAAGFAAUBccAEgbrAIcEnwCLBVcASwSxAIADoQCPAI8AAAABAAAHwP4SAAAVdPm09fkUqgABAAAA
AAAAAAAAAAAAAAABTgAEBU0CvAAFAAAFMwTNAAAAmgUzBM0AAALNAL4CnwAAAgAIAwAAAAIABIAA
AAcAAAAKAAAAAAAAAABSU01TAKAAICEiB8D+EgAAB8AB7gAAAJMAAAAABF4F0gAAACAACAAAAAcA
WgADAAEECQAAAFAAAAADAAEECQABAAoAUAADAAEECQACAAgAWgADAAEECQADAEYAYgADAAEECQAE
ABQAqAADAAEECQAFADYAvAADAAEECQAGABQA8gBDAG8AcAB5AHIAaQBnAGgAdAAgADIAMAAxADYA
IABUAGgAZQAgAEkAbgB0AGUAcgAgAFAAcgBvAGoAZQBjAHQAIABBAHUAdABoAG8AcgBzAEkAbgB0
AGUAcgBCAG8AbABkADQALgAwADAAMAA7AGcAaQB0AC0AYQA1ADIAMQAzADEANQA5ADUAOwBSAFMA
TQBTADsASQBuAHQAZQByAC0AQgBvAGwAZABJAG4AdABlAHIAIABCAG8AbABkAFYAZQByAHMAaQBv
AG4AIAA0AC4AMAAwADAAOwBnAGkAdAAtAGEANQAyADEAMwAxADUAOQA1AEkAbgB0AGUAcgAtAEIA
bwBsAGQAAAACAAAAAwAAABQAAwABAAAAFAAEAvgAAAAaABAAAwAKAC8AOQB+AKwBSAF/IBUgHiAi
ICYgrCEi//8AAAAgADAAOgCgAK4BSiAQIBggIiAmIKwhIv//AAAAwgAAAAAAAAAAAAAAAODx4Png
ReARAAEAGgAAADYAvgDWAgoCdAJ+AAAAAAAAAAAAAAFFAP0BFwEIAO0BPwD8ARYBAQECATABKAEd
AQ4BHgEKASABIQElAScBJgD/AQcAAQAMAA0AEwAVAB8AIAAlACgAMgA0ADYAOwA8AEIATQBOAE8A
UwBYAFsAZgBnAGkAagBuAQMBDQEEAS8BLgFBAHIAfQB/AIUAiACSAJQAmQCcAKcAqQCrALEAsgC4
AMMAxADFAMkAzwDTAN8A4ADiAOMA5wEFAQsBBgEsAUYA/gDuAPABCQDvAQwBOAFCATIBNQEjAS0B
MQFDATQBKwE6ATsBQADWATcBIgFEATkBNgEkAT0BPAE+AQAABAAFAAYAAwACAAcACwAOABYAFwAY
ABkAKgArACwAKQFHAD0ARgBHAEgARABDASkARQBcAF0AXgBfAGsA6wDOAHcAcwB1AHsAdgB6AHwA
gACKAIsAjACJAKAAoQCiAJ4A7ACzALwAvQC+ALoAuQEqALsA1wDYANkA1ADlAH4A5AAIAHgACQB0
AAoAeQAPAIEAEACCABEAgwASAIQAFACHAUgAhgAaAI0AGwCOABwAjwAdAJAAHgCRACEAlQAiAJYA
IwCXACQAmAAmAJsAJwCaAC0AnwAuAKMALwCkADAApQAxAJ0BSQCmADMAqAA1AKoBTAA3AK4AOACv
ADkAsAFKAK0AOgCsAD4AtQA/ALYAQAC3AEEAtABJAL8ASgDAAEsAwQBMAMIAUADGAFEAxwBSAMgA
VADKAFUAywBWAMwAVwDNAFkA0QBaANIBSwDQAGAA1QBhANoAYgDbAGMA3ABkAN0AZQDeAGgA4QBs
AOYAbQBvAOgAcADpAHEA6gCTAU0BTgEQAQ8BEQESARQBFQEbARwBGAEZARoAAwAAAAAAAP69AL4A
AAAAAAAAAAAAAAAAAAAAAAAAAAABAAAADAAAAAAAAAACAAwAAQB9AAEAfwCmAAEAqQDNAAEAzwDV
AAEA1wDqAAEA7QDuAAEA8gDyAAEA9AD1AAEBAwEEAAEBOgE8AAEBPgE+AAEBRwFLAAEAAQAAAAoA
JAAyAAJERkxUAA5sYXRuAA4ABAAAAAD//wABAAAAAWtlcm4ACAAAAAEAAAABAAQACQAIAAIACgAS
AAEAAgAAABAAAQACAAANHAABAXgABAAAALcCTgJOAk4CTgJOAk4CTgJOAk4CTgyADIAMgAyADIAM
gAyADIACWAxkDGQMZAxkDGQMZAxkDGQERAREAmYCZgKeAnQCngK8AuIMZAxkDGQMZAxkDGQMZAyA
DIAMgAyADIAMgAyADIAMgAyAAxwMgAMqA2gD8gREBEQERAREBEQERAREBEQERAREBEQESgRsBGwE
egSMBIwEjASMBLoEugS6BLoExAxkBNYGBAYKBqwGrAYUBiYGrAasBrIGXAaGBqwGrAasBrINCg0K
DGQGxAbEDGQMZAxkCgYKBgoGBs4GzgbOBs4G2AbiBuIG4gbiBwYHBgcGBugHBgcGBwYHBgcGBwYH
BgcGBxwMTgxOBxwHHAccBxwHLgeoCBgMZAfGB+QH/ggYCB4IjAyADGQIvgn8CQgJDgxODE4JCAkO
CSgJKAkoCT4JbAn8CeoJ/An8CgYKGAxUDFQMTgyADF4MVAxeDF4MZAxuDIAMhgyYDQoAAgAjAAEA
CgAAAA0AFAAKAB8AHwASACUAKAATACoAKwAXADAASwAZAE0ATgA1AFgAcQA3AHgAeABRAIUAhwBS
AJIAkgBVAJwAsABWALMAswBrALkAugBsAMUAyABuAM4A4QByAOMA5gCGAOsA6wCKAO8A7wCLAPIA
8wCMAPcA+QCOAPsA/ACRAP4A/gCTAQcBBwCUAQsBCwCVAQ0BDgCWARQBGQCYAR0BHwCeASIBIgCh
ASYBJgCiASgBKgCjASwBNwCmAT8BPwCyAUcBRwCzAUoBTAC0AAIBJf+yAUv/jAADAR7/uwEf/1IB
Lv+7AAMBIv+jASX/dQEt/5gACgEO/54BHP+jASL/ngEo/54BKv+eASz/qQEt/54BL/+jATD/owE0
/6MABwEO/5gBHP+jASL/gAEs/68BLf71ATD/rwE0/6MACQEO/7UBHP+jASL/tQEo/7UBKv+1ASz/
tQEt/7UBMP+vATT/owAOAGr/uwBr/7sAbP+7AG3/uwEO/5gBFf+7ARn/uwEc/6MBIv+AASz/rwEt
/vUBL/+7ATD/uwE0/7sAAwD8/7sBHv+7AR//OwAPAHb/rwB7/68Aif+YALn/mAC6/5gA1P+YANX/
rwDW/y8A5P+7APz/uwEK/5gBH/9SASL/XgEl/14BLv+MACIAdv+vAHv/rwCJ/5gAuf+YALr/mADT
/48A1P+PANX/jwDW/48A1/+PANj/jwDZ/48A2v+PANv/jwDc/48A3f+PAN7/jwDi/6AA5P+7AOf/
rgDo/64A6f+uAOr/rgD8/7sBCv+YAQ7/uwEf/1IBIv+7ASX/XgEo/7sBKv+7ASz/uwEt/7sBLv+M
ABQAdv+vAHv/rwCJ/5gAuf+YALr/mADU/5gA1f+vANb/LwDk/7sA/P+7AQr/mAEO/7sBH/9SASL/
uwEl/14BKP+7ASr/uwEs/7sBLf+7AS7/jAABAS7/mAAIAHb/rwC6/6MA/P+YAQf/uwEi/68BJf9p
AS3/gAEu/14AAwD8/5gBIv+7ASX/aQAEASL/owEl/4wBLP+7AS3/mAALAHb/lwB4/0cAe/93AKH/
tgC//4wA/P+AAR//OwEi/5gBJf8vASn/owEt/5gAAgEi/7sBJf+AAAQAWP9qAFn/agBa/2oBS/9q
AEsADABFABMARQAUAEUAFQBFABYARQAXAEUAGABFABkARQAaAEUAGwBFABwARQAdAEUAHgBFAB8A
RQAlAEUAJgBFACcARQAoAEUAKgBFACsARQAwAEUAMQBFADQARQA1AEUANgBFADcARQA4AEUAOQBF
ADoARQA7AEUAPABFAD0ARQA+AEUAPwBFAEAARQBBAEUATQBFAE8ARQBQAEUAUQBFAFIARQBYAEUA
WQBFAFoARQB9AEUAfgBFAJMARQCZAEUAmgBRAJsARQCcAEUAnQBFAJ4AUQCfAFEAoABFAKEARQCi
AFEAowBRAKQAUQClAEUApgBFAKcAUQCoAFEAqQBFAKoARQCrAEUArABFAK0ARQCuAEUArwBFALAA
RQDOAEUA6wBFAQsARQFLAEUAAQCiAEUAAgCjAFEBLv/jAAQAoABFAKIARQCkAEUAqABFAA0AnABR
AJ0AUQCeAEUAnwBFAKAAUQChAFEAogBRAKMARQCkAEUApQBRAKYAUQCnAEUAqABFAAoAnABRAJ0A
UQCgAFEAoQBRAKIAUQCkAEUApQBRAKYAUQCnAFEAqABRAAkAnABRAJ0AUQCgAFEAoQBRAKIAUQCk
AEUApQBRAKYAUQCoAEUAAQCfAEUABACeAEUAnwBRAKMARQCkAEUAAgEuACUBSABFAAIBJf+vAS3/
uwACART/dQEY/3UAAQEl/8YABwBa/2kBFP+YARj/mAEl/68BLf+7AS7/uwFIACUABQBa/2kBJf+v
AS3/uwEu/7sBSAAlAAQAWv+AAR//aQEl/7sBLv9eAB4AAf+vAAL/rwAD/68ABP+vAAX/rwAG/68A
B/+vAAj/rwAJ/68ACv+vAAv/rwAy/68AM/+vAFj/jABZ/4wAWv+MAGb/mABu/68Ab/+vAHD/rwBx
/68BDf+YART/jAEY/4wBGv8AARv/AAEd/y8BHv8vAR//LwFL/4wABwCcAEUAnQBFAKAARQChAEUA
ogBFAKUARQCmAEUABwEd/9EBHv/RAR//0QEv//UBMP/1ATH/9QE0//UABgEa/6MBG/+jAR3/wwEe
/8MBH//DAS7/owAGAPf/7AD7/+wA/P+jAQj/jAEl/0YBLv67AAEBLv+jABsAWP+MAFn/jABa/4wA
Zv+AAGf/rwBo/68Aav9pAGv/aQBs/2kAbf9pAN//uwDg/7sA4f+7AOP/uwDk/7sA5f+7AOb/uwEN
/4ABFP9GARb/uwEX/7sBGP9GATH/0gEz/68BNf+vATb/rwFL/4wADABY/3UAWf91AFr/dQBm/7sA
av91AGv/dQBs/3UAbf91AQ3/uwEU/7sBGP+7AUv/dQASAFj/rwBZ/68AWv+vAGb/nABn/4oAaP+K
AN//mADj/5gA5P+YAOX/mADm/5gBDf+cART/qQEV/4wBGP+pARn/jAEl/7IBS/+vAAEA/P+AAAYA
1v+jAPz/dQEI/wABJf87ASz/owEu/68ABQD3//MA+//mAP3/5wEc/ukBRf/BAAsAWP9eAFn/XgBa
/14AZv+vAGn/owBq/5gAa/+YAGz/mABt/5gBDf+vAUv/XgAfAAH/sgAC/7IAA/+yAAT/sgAF/7IA
Bv+yAAf/sgAI/7IACf+yAAr/sgAL/7IAWP9eAFn/XgBa/14AZv9pAGf/aQBo/2kAaf+MAGr/RgBr
/0YAbP9GAG3/RgBu/4AAb/+AAHD/gABx/4AA+f9pAQ3/aQEU/zsBGP87AUv/XgAEAFj/jABZ/4wA
Wv+MAUv/jAACAFn/iQBa/4kABABY/5gAWf+YAFr/mAFL/5gAjQAMAEUADf+vAA7/rwAP/68AEP+v
ABH/rwAS/68AEwBFABQARQAVAEUAFgBFABcARQAYAEUAGQBFABoARQAbAEUAHABFAB0ARQAeAEUA
HwBFACD/rwAh/68AIv+vACP/rwAk/68AJQBFACYARQAnAEUAKABFACoARQArAEUAMABFADEARQA0
AEUANQBFADYARQA3AEUAOABFADkARQA6AEUAOwBFADwARQA9AEUAPgBFAD8ARQBAAEUAQQBFAEL/
rwBD/68ARP+vAEX/rwBG/68AR/+vAEj/rwBJ/68ASv+vAEv/rwBM/68ATQBFAE7/rwBPAEUAUABF
AFEARQBSAEUAWP+MAFn/jABa/4wAW/+vAFz/rwBd/68AXv+vAF//rwBg/68AYf+vAGL/rwBj/68A
ZP+vAGX/rwBm/14AfQBFAH4ARQCTAEUAmQBFAJoARQCbAEUAnAAgAJ0AIACgACAAoQAgAKIAIACl
ACAApgAgAKcAxQCoAMUAqQBFAKoARQCrAEUArABFAK0ARQCuAEUArwBFALAARQCxAEUAsgBFALMA
RQC0AEUAtQBFALYARQC3AEUAwwBFAMUARQDGAEUAxwBFAMgARQDOAEUA3/9eAOP/XgDk/14A5f9e
AOb/XgDrAEUA8v+jAPP/IwD1/6MA9v+MAPf/owD4/6MA+v+jAPv/owEH/68BCwBFAQ3/XgEU/68B
GP+vAS//dQEw/3UBMv+vATT/dQE3/6MBS/+MAUwARQABAPz/uwACAPz/uwEu/3UAAQD8/68AAgEu
ACUBSABLAAQBFP+AARX/dQEY/4ABGf91AAEBLv+vAAQAav+7AGv/uwBs/7sAbf+7ABwAAf+MAAL/
jAAD/4wABP+MAAX/jAAG/4wAB/+MAAj/jAAJ/4wACv+MAAv/jAAy/wwAM/8MAHb/rwB7/68Aif+Y
ALn/mAC6/5gA1P+YANX/rwDW/y8A5P+7APz/uwEK/5gBH/9SASL/XgEl/14BLv+MAAIBJf9SAS3/
dQACHfgABAAAHlwg4gBCADoAAAAAAAAAAAAAAAAAHgAAAAAAAAAVAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAJcAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAJQAAAAAAAAAAAAAA
AAAAAAAAAAAAAEUAAAAAAAAAAAAAAAAAAAAAAAD/uwAAABQAAAAA/9sAAP9g/xgAAAAAAAAAAP/G
AAAAAAAA/4MAAP/X/9cAAP/k/5oAAAAA/7sAAAAAAAD/0wAA/4D/1wAAAAAAAP/mAAAAAAAAAAAA
AP+7AAAAAP/pAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/3QAA/2//OgAAAAAAAAAA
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
AAAAAAAA/+EAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/5wAAAAAAAAAAAAAAAAAAAAAAAAAAAF0A
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAD/5wAAAAAAAAAA//YAAAAAAAAAAAAA/8QAAAAAAAAAAAAAAAAAAAAA/9gAAAAAAAAAAAAAAAAA
XQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAP/XAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAA/68AAP+uAAAAAAAA/7sAAP+vAAAAAAAAAA//Yv/s/7sAAAAA/7sAAAAAAAAAAAAAAAD/
gAAAAK4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/mAAAAAAAAAAAAAD/4gAAAAAAAAAA
AAAAAAAAAAD/0gAAAAAAAAAAAAAAAAAAABAAAP+MAAAAAP+KAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/o/+YAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAP/IAAAAAAAAAAAADAAAAAAAAAAAAAAAAAAA/+IAAAAAAAAAAAAAAAAA
AAAAAAAAAABFAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAE4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/xgAA/5QAAAAA/4wAAAAAAAAAAP+vAAAAAP+u/+f/mAAAAAD/owAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+1AAAAAP/TAAAAAAAAAAD/r/+vAAAAAAAAAAAAAP/y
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
/8QAAP81/9EAAAAAAAD/TAAAAAAAAP+Y/0cAAAAAAAD/zAAA/8YAAAAAAAAAAAAA/7sAAAAA/2kA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/aQAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/TAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/VAAD/mAAA
AAAAAAAAAAAAAAAA//IAAAAAAAAAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/uwAAAAD/mAAA/zv/IwAAAAAAAAAAAAAAAAAAAAD/RgAAAAAAAAAAAAD/gAAAAAAAAAAA
AAAAAP87AAD/AAAAAAAAAAAAAAAAAAAAAAAAAAAA/3UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8X/
2AAA/0YAAP/e/7sAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAD/rwAA
/wz/dQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/
gP/G/4z+6AAN/4z/rwAAAA3/cwAAAAAAAP+TAAD/jAAAAAAAAAAAAAAAAAAAAAD/jAAAAAAAAP73
AAAAAP8AAAAAAP+jAAAAAAAAAAAAAAAAAAD/O/9SAAD/6QAAAAD/dQAA/4AAAP+v/t4AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAA/7AAAAAA/zsAAAAAAAAAAAAA/90AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAD/JgAA/zv+0gAAAAAAAAAAAAAAAAAAAAAAAAAA/4AAAAAAAAAAAAAA/4AAAAAAAAAAAP87AAAA
AAAAAAD/1wAAAAD/XgAAAAAAAAAAAAD/8AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAP9IAAAAAP6vAAAAAAAAAAAAAAAAAAAAAAAAAAD/gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAD/3f8+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAA/ukAAAAA/zsAAAAAAAAAAAAAAAAAAAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAlAAAA
AAAAAAAAAAAA/3n/fQAAAAD/rv99/30AAP+D/30AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/ff+D
AAD/iAAAAAAAAAAAAAAAAP+uAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAACX/9QAlAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAbAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAA/4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAjAAAAAAAAAAAAAAAA/7sAAAAAAAAAAP+1AAAAAAAA
/8wAAAAAAAAAAAAAAAAAAP/EAAD/mAAAAAAAAAAA/6MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAA/9gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAD/uAAAAAAAAAAAAAAAAP+l/7IA
AAAA//UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAD/mP+AAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAA/7sAAP71/0YAAAAAAAAAAP+v
AAAAAAAA/4D/uwAA/7sAAP+7/4wAAAAAAAAAAAAAAAAAAAAA/1IAAP+jAAAAAAAAAAAAAAAAAAAA
AP+vAAAAAAAA/5gAAP+7AAD/mAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/3UAAAAAAAAAAAAA
AAAAAAAAAAD/EQAAAAAAAAAAAAD/OQAAAAAAAAAAAAAAAP+7AAD/gAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8YAAP/1/28AAP/pAAAAAAAA/+kAAP/vAAAAAAAA
AAD/8gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/bwAAAAAAAAAAAAAAAAAAAAAAAAAA/5sA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAEUAAABFAAAAAAAAAAAAAAAAAAAAAABRAAAAUQAA
AAAAAAAAAAAAAABFAAAAAAAAAAAAAAAAAAAARQAAAFEAAAAAAAAAAAAAAEUARQAAAHQAEAENAAAA
AAAAAAAAAABdAAAAAAAiAF0AAAAAAAAAAAAAAAAAAP+Y/5gAAP8jAAD/owAAAAAAAP+vAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+7AAAAAAC6/wAAAP7e/zsAAAAA/+AAAAAA/94AAAAAAAAA
AP+J/4AAAAAAAAAAAAAAAAAAKAAA/+MAAAAAAAAAAAAAAAAAAAAA/84AAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAQAAAAAAAAAAAAAAAQAAD/rwAAAAD/gAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAgAQAAEAhQAAAIcAswCFALUA6gCy
AOwA7gDoAPIA9gDrAPkA+wDwAP8BBwDzAQoBCwD8AQ0BDgD+ARMBGwEAAR0BJAEJAScBLAERAS8B
NwEXATkBOwEgAUcBRwEjAUsBTAEkAAIAawABAAoABQALAAsABwAMAAwAEQANABIAFwATABQABAAV
AB4ABwAfAB8ALQAgACQAGgApACkAGAAsAC8AGAAyADMACAA0ADUAFQA2ADoAGwBCAEsABABMAEwA
BwBNAE0AIgBOAE4ABABPAFIAEwBTAFcAEgBYAFoADQBbAGUACABmAGYAJABnAGgAIwBpAGkAGQBq
AG0ADABuAHEAHgByAHsAAgB8AHwAJgB9AIQAAQCHAIcAPQCIAJEAAQCSAJIAHwCTAJMAMwCUAJgA
HACZAJsAAgCcAJ0ACQCeAJ8AJQCgAKIACQCjAKQAJQClAKgACQCpAKoAFgCxALMAAgC1ALcAAgC4
AMMAAQDEAMQAHADFAMgACgDJAM0ADgDOAM4AEQDPANIABgDTAN4AAwDfAN8ACwDgAOEAIADiAOIA
IQDjAOYACwDnAOoAFADsAOwAAQDtAO0AEgDuAO4AAQDyAPIANwD0APQAQAD1APUAKwD2APYAOAD5
APkAPgD6APoAKwD7APsANwD/AP8ANgEAAQAAOwEBAQEANAECAQIANQEDAQMANAEEAQQANQEFAQUA
NAEGAQYANQEHAQcABAEKAQoAPwENAQ0ABQEOAQ4ADwETARMAHQEUARQAMAEVARUALgEWARcAMQEY
ARgAMAEZARkALgEaARsALAEdAR8AKQEgASEAJwEiASIADwEjASMAOQEkASQAOgEnAScAEAEoASgA
DwEpASkAHQEqASoADwErASsAEAEsASwADwEvATAAMgExATEAPAEyATIABAEzATMAKgE0ATQAMgE1
ATYAKgE5ATkALwE6AToAQQE7ATsAKAFHAUcABAFLAUsADQFMAUwAFgACAGsAAQALAAUADAAMAAEA
DQASAAQAEwAfAAEAIAAkAAQAJQAoAAEAKQApABMAKgArAAEALAAvABMAMAAxAAEAMgAzACEANABB
AAEAQgBMAAQATQBNAAEATgBOAAQATwBSAAEAUwBXABAAWABaAAwAWwBlAAkAZgBmABYAZwBoABwA
aQBpABIAagBtAA0AbgBxABcAcgB8AAcAfQB+AAEAfwCRAAIAkgCSACIAkwCTAAEAlACYAAIAmQCb
AAEAnACdAA4AngCfAB0AoACiAA4AowCkAB0ApQCmAA4ApwCoABUAqQCwAAEAsQC3AAMAuADCAAIA
wwDDAAMAxADEAAIAxQDIAAMAyQDNAAsAzgDOAAEAzwDSAAYA0wDeAAgA3wDfAAoA4ADhABsA4gDi
ABkA4wDmAAoA5wDqABgA6wDrAAEA7ADsAAIA7QDtABAA7gDuAAIA8gDyACQA8wDzADAA9AD0ADgA
9QD1ACcA9gD2ACwA+AD4ACQA+QD5ADQA+gD6ADYA/wD/ACsBAAEAADIBAQEBACkBAgECACoBAwED
ACkBBAEEACoBBQEFACkBBgEGACoBBwEHAAQBCgEKADcBCwELAAEBDQENABYBDgEOAA8BEwETABQB
FAEUACUBFQEVACMBFgEXACYBGAEYACUBGQEZACMBGgEbACABHQEfAB4BIAEhABoBIgEiAA8BIwEj
AC0BJAEkAC4BJwEnABEBKAEoAA8BKQEpABQBKgEqAA8BKwErABEBLAEtAA8BLwEwACgBMQExADMB
MgEyAAQBMwEzAB8BNAE0ACgBNQE2AB8BNwE3AC8BOQE5ADEBOgE6ADkBRwFHADUBSwFLAAwBTAFM
AAMAAQAAAAoAJgAoAAJERkxUAA5sYXRuABgABAAAAAD//wAAAAAAAAAAAAAAAA==
B64;
	}
}

/*
 * SIL OPEN FONT LICENSE Version 1.1 - for the Inter font data embedded in
 * P20_Link_Resolver_Card above.
 * Copyright 2016-2023 The Inter Project Authors (https://github.com/rsms/inter)
 *
 * PREAMBLE
 * The goals of the Open Font License (OFL) are to stimulate worldwide
 * development of collaborative font projects, to support the font
 * creation efforts of academic and linguistic communities, and to
 * provide a free and open framework in which fonts may be shared and
 * improved in partnership with others.
 *
 * The OFL allows the licensed fonts to be used, studied, modified and
 * redistributed freely as long as they are not sold by themselves. The
 * fonts, including any derivative works, can be bundled, embedded,
 * redistributed and/or sold with any software provided that any
 * reserved names are not used by derivative works. The fonts and
 * derivatives, however, cannot be released under any other type of
 * license. The requirement for fonts to remain under this license
 * does not apply to any document created using the fonts or their
 * derivatives.
 *
 * DEFINITIONS
 * Font Software refers to the set of files released by the
 * Copyright Holder(s) under this license and clearly marked as such.
 * This may include source files, build scripts and documentation.
 *
 * Reserved Font Name refers to any names specified as such after
 * the copyright statement(s).
 *
 * Original Version refers to the collection of Font Software
 * components as distributed by the Copyright Holder(s).
 *
 * Modified Version refers to any derivative made by adding to,
 * deleting, or substituting in part or in whole any of the components
 * of the Original Version, by changing formats or by porting the Font
 * Software to a new environment.
 *
 * Author refers to any designer, engineer, programmer, technical
 * writer or other person who contributed to the Font Software.
 *
 * PERMISSION & CONDITIONS
 * Permission is hereby granted, free of charge, to any person
 * obtaining a copy of the Font Software, to use, study, copy, merge,
 * embed, modify, redistribute, and sell modified and unmodified copies
 * of the Font Software, subject to the following conditions:
 *
 * 1) Neither the Font Software nor any of its individual components,
 *    in Original or Modified Versions, may be sold by itself.
 *
 * 2) Original or Modified Versions of the Font Software may be bundled,
 *    redistributed and/or sold with any software, provided that each
 *    copy contains the above copyright notice and this license. These
 *    can be included either as stand-alone text files, human-readable
 *    headers or in the appropriate machine-readable metadata fields
 *    within text or binary files as long as those fields can be easily
 *    viewed by the user.
 *
 * 3) No Modified Version of the Font Software may use the Reserved Font
 *    Name(s) unless explicit written permission is granted by the
 *    corresponding Copyright Holder. This restriction only applies to
 *    the primary font name as presented to the users.
 *
 * 4) The name(s) of the Copyright Holder(s) or the Author(s) of the
 *    Font Software shall not be used to promote, endorse or advertise
 *    any Modified Version, except to acknowledge the contribution(s)
 *    of the Copyright Holder(s) and the Author(s) or with their
 *    explicit written permission.
 *
 * 5) The Font Software, modified or unmodified, in part or in whole,
 *    must be distributed entirely under this license, and must not be
 *    distributed under any other license. The requirement for fonts to
 *    remain under this license does not apply to any document created
 *    using the Font Software.
 *
 * TERMINATION
 * This license becomes null and void if any of the above conditions
 * are not met.
 *
 * DISCLAIMER
 * THE FONT SOFTWARE IS PROVIDED AS IS, WITHOUT WARRANTY OF ANY KIND,
 * EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY WARRANTIES OF
 * MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT
 * OF COPYRIGHT, PATENT, TRADEMARK, OR OTHER RIGHT. IN NO EVENT SHALL
 * THE COPYRIGHT HOLDER BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, INCLUDING ANY GENERAL, SPECIAL, INDIRECT, INCIDENTAL, OR
 * CONSEQUENTIAL DAMAGES, WHETHER IN AN ACTION OF CONTRACT, TORT OR
 * OTHERWISE, ARISING FROM, OUT OF THE USE OR INABILITY TO USE THE FONT
 * SOFTWARE OR FROM OTHER DEALINGS IN THE FONT SOFTWARE.
 */


register_activation_hook( __FILE__, array( 'P20_Link_Resolver', 'create_tables' ) );
new P20_Link_Resolver();
