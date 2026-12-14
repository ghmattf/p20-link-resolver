<?php
// Offline regression harness: WordPress stubs + a mocked Podcast Index API.
// Run: php tests/resolver_test.php

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );
$GLOBALS['upload_base'] = sys_get_temp_dir() . '/p20_cards_' . getmypid();

$GLOBALS['opts']       = array( 'p20link_api_key' => 'KEY', 'p20link_api_secret' => 'SECRET' );
$GLOBALS['transients'] = array();
$GLOBALS['http_log']   = array();
$GLOBALS['http_mock']  = array();

function add_shortcode() {}
function add_action() {}
function register_activation_hook() {}
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['transients'] ) ? $GLOBALS['transients'][ $k ] : false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function home_url() { return 'https://example.test'; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_unslash( $s ) { return $s; }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
function shortcode_atts( $d, $a ) { return array_merge( $d, is_array( $a ) ? array_intersect_key( $a, $d ) : array() ); }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function current_user_can() { return false; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url_raw( $s ) { return (string) $s; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function esc_attr__( $s ) { return $s; }
function esc_html_e( $s ) { echo $s; }
function esc_attr_e( $s ) { echo $s; }
// Mini-kses stand-in for the "Show details" panel: records the allowlist
// the plugin passed, drops any tag that is not in it (attributes and all),
// and drops attributes the allowlist does not name. That is the contract
// with core's wp_kses() the panel tests pin - core itself adds class/id/
// style to $allowedposttags, our own allowlist must not. A call with no
// allowlist stays the identity it used to be.
$GLOBALS['p20_last_kses_allowed'] = null;
function wp_kses( $s, $a = '' ) {
	$GLOBALS['p20_last_kses_allowed'] = $a;
	if ( ! is_array( $a ) || ! $a ) { return $s; }
	return preg_replace_callback( '/<\/?([a-zA-Z0-9]+)((?:\s+[^<>]*?)?)\/?>/', function ( $m ) use ( $a ) {
		$tag = strtolower( $m[1] );
		if ( ! isset( $a[ $tag ] ) ) { return ''; }          // whole tag + its attributes
		if ( '/' === substr( $m[0], 1, 1 ) ) { return '</' . $tag . '>'; }
		$attrs = '';
		if ( is_array( $a[ $tag ] ) && $a[ $tag ] ) {
			preg_match_all( '/([a-zA-Z-]+)\s*=\s*"([^"]*)"/', $m[2], $found, PREG_SET_ORDER );
			foreach ( $found as $pair ) {
				$name = strtolower( $pair[1] );
				if ( ! empty( $a[ $tag ][ $name ] ) ) {
					$attrs .= ' ' . $name . '="' . $pair[2] . '"';
				}
			}
		}
		return '<' . $tag . $attrs . '>';
	}, $s );
}
function wpautop( $s, $br = true ) { return $s; }
function get_permalink() { return 'https://example.test/podlink/'; }
function sanitize_hex_color( $c ) { return preg_match( '/^#([0-9a-fA-F]{3}){1,2}$/', $c ) ? $c : ''; }
function is_wp_error( $r ) { return $r instanceof WP_Error; }
function is_singular() { return ! empty( $GLOBALS['is_singular'] ); }
function get_post() { return isset( $GLOBALS['fake_post'] ) ? $GLOBALS['fake_post'] : null; }
function has_shortcode( $content, $tag ) { return false !== strpos( (string) $content, '[' . $tag ); }
function get_bloginfo( $k = '' ) { return 'Example Podcasts'; }
class WP_Error {}
function get_the_title() { return 'Podcast Link'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
function set_url_scheme( $u ) { return $u; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_rand( $a, $b ) { return empty( $GLOBALS['rand_seq'] ) ? $b : array_shift( $GLOBALS['rand_seq'] ); } // Default never 1: card pruning stays out of the way.
function add_filter() {}
function is_admin() { return false; }
function current_time() { return '2026-11-30 12:00:00'; }
function get_theme_mod() { return false; }
function wp_get_attachment_image_url() { return false; }
function get_site_icon_url() { return 'https://example.test/icon.png'; }
function get_the_ID() { return isset( $GLOBALS['fake_post']->ID ) ? $GLOBALS['fake_post']->ID : 0; }
function absint( $n ) { return abs( (int) $n ); }
function get_page_by_path( $path ) { return isset( $GLOBALS['pages'][ $path ] ) ? $GLOBALS['pages'][ $path ] : null; }
function dbDelta( $sql ) { $GLOBALS['dbdelta_sql'][] = $sql; }
function wp_upload_dir() {
	$base = $GLOBALS['upload_base'];
	return array( 'basedir' => $base, 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => false );
}
function wp_safe_remote_get( $url, $args ) {
	$GLOBALS['http_log'][] = array( $url, $args );
	if ( false !== strpos( $url, 'img/' ) && isset( $GLOBALS['cover_bytes'] ) ) {
		return array( 'code' => 200, 'body' => $GLOBALS['cover_bytes'] );
	}
	return array( 'code' => 404, 'body' => '' );
}
function add_query_arg( $args, $url ) {
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}
function settings_fields( $group ) { echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '" />'; }
function checked( $a, $b = true, $echo = true ) {
	$r = (string) $a === (string) $b ? ' checked="checked"' : '';
	if ( $echo ) { echo $r; }
	return $r;
}
function selected( $a, $b = '', $echo = true ) {
	$r = (string) $a === (string) $b ? ' selected="selected"' : '';
	if ( $echo ) { echo $r; }
	return $r;
}
function submit_button( $t = null, $type = 'primary', $name = 'submit', $wrap = true ) { echo '<p class="submit"><input type="submit" /></p>'; }
// wp_send_json_* exits in WordPress; here they throw so tests can catch the payload.
class P20_Json_Response extends Exception {
	public $ok = false;
	public $payload = null;
	public $status = 0;
}
function wp_send_json_success( $data = null ) {
	$e = new P20_Json_Response( 'json' );
	$e->ok = true;
	$e->payload = $data;
	throw $e;
}
function wp_send_json_error( $data = null, $code = null ) {
	$e = new P20_Json_Response( 'json' );
	$e->ok = false;
	$e->payload = $data;
	$e->status = (int) $code;
	throw $e;
}
function check_ajax_referer( $action, $query_arg = false, $die = true ) { return true; }
function wp_remote_get( $url, $args ) {
	$GLOBALS['http_log'][] = array( $url, $args );
	foreach ( $GLOBALS['http_mock'] as $needle => $resp ) {
		if ( false !== strpos( $url, $needle ) ) {
			return $resp;
		}
	}
	return array( 'code' => 404, 'body' => '' );
}
function wp_remote_post( $url, $args ) {
	$GLOBALS['http_log'][] = array( $url, $args );
	// Match needles against url + body so Fountain lookups can be told
	// apart by the guid they carry (the URL is always the same endpoint).
	$haystack = $url . ' ' . ( isset( $args['body'] ) ? (string) $args['body'] : '' );
	foreach ( $GLOBALS['http_mock'] as $needle => $resp ) {
		if ( false !== strpos( $haystack, $needle ) ) {
			return $resp;
		}
	}
	return array( 'code' => 404, 'body' => '' );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

class FakeWpdb {
	public $prefix = 'wp_';
	public $rows   = array();
	public $links  = array(); // code => row (short-links table)
	public function get_charset_collate() { return ''; }
	public function prepare( $sql, ...$args ) {
		return false !== strpos( $sql, 'p20link_links' ) ? 'LINKS:' . json_encode( array( $sql, $args ) ) : 'HASH:' . $args[0];
	}
	public function get_var( $q ) {
		list( $sql, $args ) = json_decode( substr( $q, 6 ), true );
		foreach ( $this->links as $row ) {
			if ( $row['lookup_hash'] === $args[0] ) {
				return $row['code'];
			}
		}
		return null;
	}
	public function query( $q ) {
		list( $sql, $args ) = json_decode( substr( $q, 6 ), true );
		if ( 0 === strpos( $sql, 'INSERT IGNORE' ) ) {
			foreach ( $this->links as $row ) {
				if ( $row['code'] === $args[0] || $row['lookup_hash'] === $args[1] ) {
					return 0;
				}
			}
			$this->links[ $args[0] ] = array( 'code' => $args[0], 'lookup_hash' => $args[1], 'show_ref' => $args[2], 'episode_guid' => $args[3], 'hits' => 0, 'last_hit_at' => null );
			return 1;
		}
		if ( 0 === strpos( $sql, 'UPDATE' ) && isset( $this->links[ $args[1] ] ) ) {
			$this->links[ $args[1] ]['hits']++;
			$this->links[ $args[1] ]['last_hit_at'] = $args[0];
			return 1;
		}
		return 0;
	}
	public function get_row( $q ) {
		if ( 0 === strpos( $q, 'LINKS:' ) ) {
			list( $sql, $args ) = json_decode( substr( $q, 6 ), true );
			return isset( $this->links[ $args[0] ] ) ? (object) $this->links[ $args[0] ] : null;
		}
		$h = substr( $q, 5 );
		// prepare() yields "HASH:<value>": lookup_hash rows are keyed by
		// hash; a value starting with http means a fountain_url query
		// (cache_row_by_fountain_url), which scans for a matching row.
		if ( 0 === strpos( $h, 'http' ) ) {
			foreach ( $this->rows as $row ) {
				if ( isset( $row['fountain_url'] ) && $row['fountain_url'] === $h ) {
					return (object) $row;
				}
			}
			return null;
		}
		return isset( $this->rows[ $h ] ) ? (object) $this->rows[ $h ] : null;
	}
	public function replace( $t, $data ) { $this->rows[ $data['lookup_hash'] ] = $data; return 1; }
	public function update( $t, $data, $where, $format = null, $where_format = null ) {
		$h = isset( $where['lookup_hash'] ) ? $where['lookup_hash'] : null;
		if ( null === $h || ! isset( $this->rows[ $h ] ) ) {
			return 0;
		}
		$this->rows[ $h ] = array_merge( $this->rows[ $h ], $data );
		return 1;
	}
}
$wpdb = new FakeWpdb();
$GLOBALS['wpdb'] = $wpdb;

require __DIR__ . '/../p20-link-resolver.php';

$o = new P20_Link_Resolver();
function call( $o, $m, ...$a ) {
	$r = new ReflectionMethod( $o, $m );
	$r->setAccessible( true );
	return $r->invoke( $o, ...$a );
}

$pass = 0; $fail = 0;
function check( $name, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}

// --- guards ---
check( 'guard_show accepts uuid', '9b024349-ccf0-5f69-a609-6b82873eab3c' === call( $o, 'guard_show', '9B024349-CCF0-5F69-A609-6B82873EAB3C' ) );
check( 'guard_show accepts numeric', '75075' === call( $o, 'guard_show', '75075' ) );
check( 'guard_show rejects junk', '' === call( $o, 'guard_show', "abc'; DROP" ) );
check( 'guard_show rejects overlong', '' === call( $o, 'guard_show', str_repeat( 'a', 65 ) ) );
check( 'guard_episode keeps arbitrary guid', 'https://x.com/ep?id=1&a=b c' === call( $o, 'guard_episode', 'https://x.com/ep?id=1&a=b c' ) );
check( 'guard_episode strips control chars', 'abc' === call( $o, 'guard_episode', "a\x00b\x1Fc" ) );
check( 'guard_episode rejects overlong', '' === call( $o, 'guard_episode', str_repeat( 'x', 513 ) ) );

// --- encodeURIComponent parity ---
$enc = new ReflectionMethod( 'P20_Link_Resolver', 'encode_uri_component' );
$enc->setAccessible( true );
check( 'encode_uri_component keeps !*\'()', "a!b*c'd(e)f" === $enc->invoke( null, "a!b*c'd(e)f" ) );
check( 'encode_uri_component encodes / : space', 'a%2Fb%3Ac%20d' === $enc->invoke( null, 'a/b:c d' ) );

// --- auth header ---
$h = call( $o, 'api_headers', 1700000000 );
check( 'auth header = sha1(key.secret.time)', sha1( 'KEYSECRET1700000000' ) === $h['Authorization'] );
check( 'auth headers present', 'KEY' === $h['X-Auth-Key'] && '1700000000' === $h['X-Auth-Date'] && ! empty( $h['User-Agent'] ) );

// --- link patterns ---
$base = array(
	'show_ref' => 'x', 'feed_id' => 75075, 'podcast_guid' => 'g', 'itunes_id' => 1234,
	'show_title' => 'S', 'author' => 'A', 'image' => '', 'episode_guid' => '',
	'pi_episode_id' => 0, 'episode_title' => '', 'episode_image' => '',
	'episode_wanted' => false, 'episode_missing' => false,
);

// Fountain resolves its opaque ids through the public lookup API (mocked;
// the guide's numeric patterns were verified dead on 2026-11-12).
$GLOBALS['http_mock'] = array(
	'podcast:item:guid:PC2084' => array( 'code' => 200, 'body' => json_encode( array( 'hits' => array( array( '_id' => 'EfGhEp456', '_type' => 'EPISODE' ) ) ) ) ),
	'"id":"podcast:guid:g"'    => array( 'code' => 200, 'body' => json_encode( array( 'hits' => array( array( '_id' => 'AbCdShow123', '_type' => 'SHOW' ) ) ) ) ),
);
check( 'fountain show', 'https://fountain.fm/show/AbCdShow123' === call( $o, 'app_link', 'fountain', $base )['url'] );
check( 'curiocaster show', 'https://curiocaster.com/podcast/pi75075' === call( $o, 'app_link', 'curiocaster', $base )['url'] );
check( 'podverse show', 'https://api.podverse.fm/api/v1/podcast/podcastindex/75075' === call( $o, 'app_link', 'podverse', $base )['url'] );
check( 'podfriend show (PI feed id)', 'https://podfriend.com/podcast/75075' === call( $o, 'app_link', 'podfriend', $base )['url'] );
$noapple = $base; $noapple['itunes_id'] = 0;
$nofeed = $base; $nofeed['feed_id'] = 0; $nofeed['podcast_guid'] = '';
check( 'podfriend omitted with no feed id or guid', null === call( $o, 'app_link', 'podfriend', $nofeed ) );
$guidonly = $base; $guidonly['feed_id'] = 0;
check( 'podfriend falls back to podcast guid', 'https://podfriend.com/podcast/g' === call( $o, 'app_link', 'podfriend', $guidonly )['url'] );
check( 'truefans default icon bypasses hotlink protection', 'https://icons.duckduckgo.com/ip3/truefans.fm.ico' === call( $o, 'app_icon', 'truefans', call( $o, 'app_registry' )['truefans'] ) );
check( 'podcastindex default icon bypasses the site-wide 403', 'https://icons.duckduckgo.com/ip3/podcastindex.org.ico' === call( $o, 'app_icon', 'podcastindex', call( $o, 'app_registry' )['podcastindex'] ) );
check( 'podfriend default icon bypasses its Cross-Origin-Resource-Policy', 'https://icons.duckduckgo.com/ip3/podfriend.com.ico' === call( $o, 'app_icon', 'podfriend', call( $o, 'app_registry' )['podfriend'] ) );
check( 'podcastguru default icon bypasses its Cross-Origin-Resource-Policy', 'https://icons.duckduckgo.com/ip3/app.podcastguru.io.ico' === call( $o, 'app_icon', 'podcastguru', call( $o, 'app_registry' )['podcastguru'] ) );
check( 'boostmebuddy show', 'https://www.boostmebuddy.com/?podcast=g' === call( $o, 'app_link', 'boostmebuddy', $base )['url'] );
$noguid = $base; $noguid['podcast_guid'] = '';
check( 'boostmebuddy omitted without podcast guid', null === call( $o, 'app_link', 'boostmebuddy', $noguid ) );
check( 'castamatic show', 'https://castamatic.com/guid/g' === call( $o, 'app_link', 'castamatic', $base )['url'] );
check( 'castamatic omitted without podcast guid', null === call( $o, 'app_link', 'castamatic', $noguid ) );
check( 'truefans show', 'https://truefans.fm/g' === call( $o, 'app_link', 'truefans', $base )['url'] );
check( 'truefans omitted without podcast guid', null === call( $o, 'app_link', 'truefans', $noguid ) );
check( 'podcastindex show (guid)', 'https://podcastindex.org/podcast/g' === call( $o, 'app_link', 'podcastindex', $base )['url'] );
check( 'podcastindex show falls back to feed id', 'https://podcastindex.org/podcast/75075' === call( $o, 'app_link', 'podcastindex', $noguid )['url'] );
$noid = $noguid; $noid['feed_id'] = 0;
check( 'podcastindex omitted with no ids', null === call( $o, 'app_link', 'podcastindex', $noid ) );
check( 'podcastguru show', 'https://app.podcastguru.io/podcast/1234' === call( $o, 'app_link', 'podcastguru', $base )['url'] );
check( 'podcastguru omitted without apple id or feed url', null === call( $o, 'app_link', 'podcastguru', $noapple ) );
$gurl = $noapple; $gurl['feed_url'] = 'https://feeds.example.com/show.xml';
check( 'podcastguru PI-only show uses md5(feed url)', 'https://app.podcastguru.io/podcast/' . md5( 'https://feeds.example.com/show.xml' ) === call( $o, 'app_link', 'podcastguru', $gurl )['url'] );

$bf = $base; $bf['feed_url'] = 'https://feeds.example.com/show.xml';
check( 'breez show (feed URL, encodeURIComponent parity)', 'https://breez.link/p?feedURL=https%3A%2F%2Ffeeds.example.com%2Fshow.xml' === call( $o, 'app_link', 'breez', $bf )['url'] );
check( 'breez omitted without feed URL', null === call( $o, 'app_link', 'breez', $base ) );

$ep = $base;
$ep['episode_wanted'] = true; $ep['episode_guid'] = 'PC2084/a b'; $ep['pi_episode_id'] = 16795090;
$l = call( $o, 'app_link', 'fountain', $ep );
check( 'fountain episode link', 'https://fountain.fm/episode/EfGhEp456' === $l['url'] && $l['episode'] );
$l = call( $o, 'app_link', 'podfriend', $ep );
check( 'podfriend episode degrades to show (guide subpath is 404)', ! $l['episode'] && 'https://podfriend.com/podcast/75075' === $l['url'] );
$l = call( $o, 'app_link', 'curiocaster', $ep );
check( 'curiocaster episode degrades to show', ! $l['episode'] && 'https://curiocaster.com/podcast/pi75075' === $l['url'] );
$be = $ep; $be['feed_url'] = 'https://feeds.example.com/show.xml';
$l = call( $o, 'app_link', 'breez', $be );
check( 'breez episode carries feed URL + episode guid', 'https://breez.link/p?feedURL=https%3A%2F%2Ffeeds.example.com%2Fshow.xml&episodeID=PC2084%2Fa%20b' === $l['url'] && $l['episode'] );

// Podverse episode links resolve the Podverse id through the public
// url-resolver (PI feed id + episode guid, live-verified 2026-11-16).
$GLOBALS['http_mock']['url-resolver/episode'] = array( 'code' => 200, 'body' => json_encode( array( 'webUrl' => 'https://podverse.fm/episode/8kDmgoJKa' ) ) );
$l = call( $o, 'app_link', 'podverse', $ep );
check( 'podverse episode link', 'https://podverse.fm/episode/8kDmgoJKa' === $l['url'] && $l['episode'] );
$pv_req = end( $GLOBALS['http_log'] );
check( 'podverse lookup hits url-resolver with PI ids',
	false !== strpos( $pv_req[0], 'url-resolver/episode?podcastIndexId=75075' )
	&& false !== strpos( $pv_req[0], 'episodeGuid=PC2084%2Fa%20b' )
	&& 0 === $pv_req[1]['redirection'] );
$n = count( $GLOBALS['http_log'] );
call( $o, 'app_link', 'podverse', $ep );
check( 'podverse episode URL remembered', count( $GLOBALS['http_log'] ) === $n );
$GLOBALS['http_mock']['url-resolver/episode'] = array( 'code' => 404, 'body' => '{"message":"Episode not found"}' );
$pv_miss = $ep; $pv_miss['episode_guid'] = 'podverse-unknown-guid';
$l = call( $o, 'app_link', 'podverse', $pv_miss );
check( 'podverse unknown episode degrades to show', ! $l['episode'] && 'https://api.podverse.fm/api/v1/podcast/podcastindex/75075' === $l['url'] );
$n = count( $GLOBALS['http_log'] );
call( $o, 'app_link', 'podverse', $pv_miss );
check( 'podverse miss remembered', count( $GLOBALS['http_log'] ) === $n );
$GLOBALS['http_mock']['url-resolver/episode'] = array( 'code' => 500, 'body' => '' );
$pv_err = $ep; $pv_err['episode_guid'] = 'podverse-500-guid';
$l = call( $o, 'app_link', 'podverse', $pv_err );
check( 'podverse server error degrades to show', ! $l['episode'] && 'https://api.podverse.fm/api/v1/podcast/podcastindex/75075' === $l['url'] );
check( 'podverse omitted without feed id', null === call( $o, 'app_link', 'podverse', $noid ) );
unset( $GLOBALS['http_mock']['url-resolver/episode'] );
$pv_nomock = $ep; $pv_nomock['episode_guid'] = 'podverse-no-mock-guid';
$l = call( $o, 'app_link', 'podverse', $pv_nomock ); // no mock -> default 404 (the pre-0.1.10 behaviour)
check( 'podverse episode without resolver mock still degrades', ! $l['episode'] );
$l = call( $o, 'app_link', 'boostmebuddy', $ep );
check( 'boostmebuddy episode link', 'https://www.boostmebuddy.com/?podcast=g&episode=PC2084%2Fa%20b' === $l['url'] && $l['episode'] );
$miss_ep = $ep; $miss_ep['episode_missing'] = true;
$l = call( $o, 'app_link', 'boostmebuddy', $miss_ep );
check( 'boostmebuddy missing episode degrades to show', ! $l['episode'] && 'https://www.boostmebuddy.com/?podcast=g' === $l['url'] );
$l = call( $o, 'app_link', 'castamatic', $ep );
check( 'castamatic episode degrades to show', ! $l['episode'] && 'https://castamatic.com/guid/g' === $l['url'] );
$l = call( $o, 'app_link', 'truefans', $ep );
check( 'truefans episode degrades to show', ! $l['episode'] && 'https://truefans.fm/g' === $l['url'] );
$l = call( $o, 'app_link', 'podcastindex', $ep );
check( 'podcastindex episode degrades to show', ! $l['episode'] && 'https://podcastindex.org/podcast/g' === $l['url'] );
$l = call( $o, 'app_link', 'podcastguru', $ep );
check( 'podcastguru episode degrades to show', ! $l['episode'] && 'https://app.podcastguru.io/podcast/1234' === $l['url'] );
$missing = $ep; $missing['episode_missing'] = true;
$l = call( $o, 'app_link', 'fountain', $missing );
check( 'missing episode -> fountain show link', 'https://fountain.fm/show/AbCdShow123' === $l['url'] && ! $l['episode'] );

// --- fountain lookup: id shapes, failure policy, budget ---
$mk_hit = function ( $hits ) {
	return array( 'code' => 200, 'body' => json_encode( array( 'hits' => $hits ) ) );
};

// The documented "{type}:id:{id}" ContentID form is stripped to the bare id.
$GLOBALS['http_mock']['api.fountain.fm'] = $mk_hit( array( array( '_id' => 'episode:id:PfxEp1', '_type' => 'EPISODE' ) ) );
check( 'fountain id strips content-id prefix', 'PfxEp1' === call( $o, 'fountain_id', 'episode', 'prefixed-guid', 'parent-guid' ) );

// 200 without a match = definitive miss (remembered for 30 minutes).
$GLOBALS['http_mock']['api.fountain.fm'] = array( 'code' => 200, 'body' => json_encode( array( 'hits' => array() ) ) );
check( 'fountain empty hits -> miss', '' === call( $o, 'fountain_id', 'show', 'never-there' ) );
check( 'fountain definitive miss TTL', 30 * MINUTE_IN_SECONDS === call( $o, 'fountain_ttl' ) );

// 5xx = unreliable (remembered for 30 seconds only, never a definitive miss).
$GLOBALS['http_mock']['api.fountain.fm'] = array( 'code' => 503, 'body' => '' );
check( 'fountain 503 -> uncertain (null, not "")', null === call( $o, 'fountain_id', 'show', 'flaky-guid' ) );
check( 'fountain soft miss TTL', 30 === call( $o, 'fountain_ttl' ) );

// A hit of the wrong type never becomes a URL.
$GLOBALS['http_mock']['api.fountain.fm'] = $mk_hit( array( array( '_id' => 'WrongType1', '_type' => 'SHOW' ) ) );
check( 'fountain wrong type -> miss', '' === call( $o, 'fountain_id', 'episode', 'wrong-type-guid', 'parent-guid' ) );
unset( $GLOBALS['http_mock']['api.fountain.fm'] );

// Resolve budget: no HTTP goes out and nothing is remembered.
$rp = new ReflectionProperty( $o, 'resolve_budgeted' );
$rp->setAccessible( true );
$rp->setValue( $o, true );
for ( $i = 0; $i < 60; $i++ ) {
	call( $o, 'is_rate_limited', 'resolve', 60, MINUTE_IN_SECONDS );
}
$GLOBALS['http_mock']['api.fountain.fm'] = $mk_hit( array( array( '_id' => 'BudgetId1', '_type' => 'SHOW' ) ) );
$n = count( $GLOBALS['http_log'] );
check( 'fountain budget exhausted -> uncertain', null === call( $o, 'fountain_id', 'show', 'budget-guid' ) );
check( 'fountain budget exhausted -> no HTTP', count( $GLOBALS['http_log'] ) === $n );
check( 'fountain budget exhausted -> nothing remembered', false === get_transient( 'p20l_fnt_1_' . md5( 'show|budget-guid|' ) ) );
$rp->setValue( $o, false );
unset( $GLOBALS['http_mock']['api.fountain.fm'] );
// Drop the spent rate-limit windows so the render tests below aren't throttled.
foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) {
	if ( 0 === strpos( $tk, 'p20l_rl_' ) ) {
		unset( $GLOBALS['transients'][ $tk ] );
	}
}

// Degradation chain (user decision 2026-11-12): episode -> show ->
// fountain.fm/discover; unreliable lookups degrade the same way definitive
// ones do, so the button never disappears (regression: live report 2026-11-12).
$GLOBALS['http_mock']['api.fountain.fm'] = array( 'code' => 200, 'body' => json_encode( array( 'hits' => array() ) ) );
$dm = $base; $dm['episode_wanted'] = true; $dm['episode_guid'] = 'def-miss-guid';
$l = call( $o, 'app_link', 'fountain', $dm );
check( 'fountain definitive episode miss -> show fallback', is_array( $l ) && 'https://fountain.fm/show/AbCdShow123' === $l['url'] && ! $l['episode'] );

$GLOBALS['http_mock']['api.fountain.fm'] = array( 'code' => 503, 'body' => '' );
$unc = $base; $unc['episode_wanted'] = true; $unc['episode_guid'] = 'soft-guid';
$l = call( $o, 'app_link', 'fountain', $unc );
check( 'fountain unreliable episode miss -> show fallback', is_array( $l ) && 'https://fountain.fm/show/AbCdShow123' === $l['url'] && ! $l['episode'] );
$n = count( $GLOBALS['http_log'] );
check( 'fountain soft miss cached as uncertain, not definitive', null === call( $o, 'fountain_id', 'episode', 'soft-guid', 'g' ) && count( $GLOBALS['http_log'] ) === $n );

// Last resort: unknown show, no guid, or unreliable show lookup -> discover.
$GLOBALS['http_mock']['api.fountain.fm'] = array( 'code' => 200, 'body' => json_encode( array( 'hits' => array() ) ) );
$unk = $base; $unk['podcast_guid'] = 'never-seen-show';
$l = call( $o, 'app_link', 'fountain', $unk );
check( 'fountain unknown show -> discover', is_array( $l ) && 'https://fountain.fm/discover' === $l['url'] && ! $l['episode'] && isset( $l['note'] ) && 'discover' === $l['note'] );
$ng = $base; $ng['podcast_guid'] = '';
check( 'fountain without podcast guid -> discover', 'https://fountain.fm/discover' === call( $o, 'app_link', 'fountain', $ng )['url'] );
$GLOBALS['http_mock']['api.fountain.fm'] = array( 'code' => 503, 'body' => '' );
$fs = $base; $fs['podcast_guid'] = 'flaky-show';
check( 'fountain unreliable show lookup -> discover', 'https://fountain.fm/discover' === call( $o, 'app_link', 'fountain', $fs )['url'] );
unset( $GLOBALS['http_mock']['api.fountain.fm'] );

// --- fountain derived URL cache (fountain_url / fountain_date on the row) ---
$clear_memo = function () use ( $o ) {
	$p = new ReflectionProperty( $o, 'row_memo' );
	$p->setAccessible( true );
	$p->setValue( $o, array() );
};
$stale_date = gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS );
$fhash      = md5( 'x|' );
$ehash      = md5( 'x|PC2084/a b' );

// Fresh cached URL: served as-is with no Fountain call.
$clear_memo();
$wpdb->rows[ $fhash ] = array(
	'lookup_hash'   => $fhash,
	'show_ref'      => 'x',
	'episode_guid'  => '',
	'fountain_url'  => 'https://fountain.fm/show/CachedShow1',
	'fountain_date' => gmdate( 'Y-m-d H:i:s' ),
);
$n = count( $GLOBALS['http_log'] );
$l = call( $o, 'app_link', 'fountain', $base );
check( 'fountain fresh derived URL skips lookup', 'https://fountain.fm/show/CachedShow1' === $l['url'] && ! $l['episode'] && count( $GLOBALS['http_log'] ) === $n );

// An episode-shaped cached URL reports episode=true.
$clear_memo();
$wpdb->rows[ $ehash ] = array(
	'lookup_hash'   => $ehash,
	'show_ref'      => 'x',
	'episode_guid'  => 'PC2084/a b',
	'fountain_url'  => 'https://fountain.fm/episode/CachedEp1',
	'fountain_date' => gmdate( 'Y-m-d H:i:s' ),
);
$n = count( $GLOBALS['http_log'] );
$l = call( $o, 'app_link', 'fountain', $ep );
check( 'fountain fresh episode URL flagged, no lookup', 'https://fountain.fm/episode/CachedEp1' === $l['url'] && $l['episode'] && count( $GLOBALS['http_log'] ) === $n );

// Stale derived URL: re-derived and the row date refreshed.
$clear_memo();
$wpdb->rows[ $fhash ]['fountain_url']  = 'https://fountain.fm/show/StaleShow1';
$wpdb->rows[ $fhash ]['fountain_date'] = $stale_date;
$l    = call( $o, 'app_link', 'fountain', $base );
$ts   = strtotime( $wpdb->rows[ $fhash ]['fountain_date'] . ' UTC' );
check( 'fountain stale derived URL regenerated', 'https://fountain.fm/show/AbCdShow123' === $l['url'] );
check( 'fountain regen refreshes fountain_date', 'https://fountain.fm/show/AbCdShow123' === $wpdb->rows[ $fhash ]['fountain_url'] && $ts && ( time() - $ts ) < 60 );

// Re-derivation failure: the stale URL wins over discover, silently.
$clear_memo();
$wpdb->rows[ $fhash ]['fountain_url']  = 'https://fountain.fm/show/StaleShow1';
$wpdb->rows[ $fhash ]['fountain_date'] = $stale_date;
$ng2 = $base; $ng2['podcast_guid'] = '';
$n   = count( $GLOBALS['http_log'] );
$l   = call( $o, 'app_link', 'fountain', $ng2 );
check( 'fountain stale URL survives failed regen', 'https://fountain.fm/show/StaleShow1' === $l['url'] && ! isset( $l['note'] ) && count( $GLOBALS['http_log'] ) === $n );

// A metadata refresh (cache_store REPLACE) must not drop the derived URL.
$clear_memo();
$wpdb->rows[ $fhash ]['fountain_url']  = 'https://fountain.fm/show/KeepMe';
$wpdb->rows[ $fhash ]['fountain_date'] = $stale_date;
call( $o, 'cache_store', 'x', '', array(
	'feed_id' => 1, 'podcast_guid' => 'g', 'itunes_id' => 0, 'show_title' => 'S',
	'author' => 'A', 'image' => '', 'pi_episode_id' => 0, 'episode_title' => '', 'episode_image' => '',
) );
check( 'cache_store preserves derived Fountain URL', 'https://fountain.fm/show/KeepMe' === $wpdb->rows[ $fhash ]['fountain_url'] && $stale_date === $wpdb->rows[ $fhash ]['fountain_date'] );

// --- resolution + caching (mocked API) ---
$GLOBALS['http_log'] = array(); // Fountain lookups above already logged.
$feed_json = json_encode( array( 'status' => 'true', 'feed' => array(
	'id' => 920666, 'podcastGuid' => 'abc-guid', 'title' => 'Podcasting 2.0', 'author' => 'Adam',
	'image' => 'https://img/i.jpg', 'artwork' => 'https://img/art.jpg', 'itunesId' => 1554567890,
	'url' => 'https://feeds.podcastindex.org/pc20.xml', 'description' => 'Show blurb from the feed.',
) ) );
$ep_json = json_encode( array( 'status' => 'true', 'episode' => array( 'id' => 555, 'title' => 'Ep 1', 'guid' => 'PC2084', 'image' => 'https://img/ep.jpg', 'description' => 'Ep blurb from the feed.' ) ) );
$GLOBALS['http_mock'] = array(
	'/podcasts/byguid'    => array( 'code' => 200, 'body' => $feed_json ),
	'/episodes/byguid'    => array( 'code' => 200, 'body' => $ep_json ),
);

$r = call( $o, 'resolve_release', 'abc-guid', '' );
check( 'resolve show: title/feed/apple', 'Podcasting 2.0' === $r['show_title'] && 920666 === $r['feed_id'] && 1554567890 === $r['itunes_id'] );
check( 'resolve show: prefers artwork', 'https://img/art.jpg' === $r['image'] );
check( 'resolve show: feed description carried', 'Show blurb from the feed.' === $r['description'] );
check( 'resolve show: used byguid with auth', count( $GLOBALS['http_log'] ) === 1 && false !== strpos( $GLOBALS['http_log'][0][0], '/podcasts/byguid?guid=abc-guid' ) && ! empty( $GLOBALS['http_log'][0][1]['headers']['Authorization'] ) );
check( 'resolve show: redirection disabled', 0 === $GLOBALS['http_log'][0][1]['redirection'] );

$before = count( $GLOBALS['http_log'] );
$r2 = call( $o, 'resolve_release', 'abc-guid', '' );
check( 'second show resolve served from cache (no HTTP)', count( $GLOBALS['http_log'] ) === $before && 'Podcasting 2.0' === $r2['show_title'] );
check( 'resolve show: feed_url carried fetch and cache-row paths',
	'https://feeds.podcastindex.org/pc20.xml' === $r['feed_url']
	&& 'https://feeds.podcastindex.org/pc20.xml' === $r2['feed_url'] );
check( 'resolve show: description survives the cache row', 'Show blurb from the feed.' === $r2['description'] );

$r3 = call( $o, 'resolve_release', 'abc-guid', 'PC2084' );
check( 'resolve episode: ids', 555 === $r3['pi_episode_id'] && 'Ep 1' === $r3['episode_title'] && ! $r3['episode_missing'] );
check( 'resolve episode: episode description wins over the feed blurb', 'Ep blurb from the feed.' === $r3['description'] );

// Rows written before the description column (TABLE_VERSION 4) carry no
// value for it: they resolve to "no description", not to a notice.
$pre      = md5( 'pre-upgrade|' );
$wpdb->rows[ $pre ] = array(
	'lookup_hash' => $pre, 'show_ref' => 'pre-upgrade', 'episode_guid' => '',
	'feed_id' => 1, 'podcast_guid' => '', 'itunes_id' => 0, 'feed_url' => '',
	'show_title' => 'Old row', 'author' => '', 'image_url' => '',
	'pi_episode_id' => 0, 'episode_title' => '', 'episode_image' => '',
	'updated_at' => gmdate( 'Y-m-d H:i:s' ),
);
$r_old = call( $o, 'resolve_release', 'pre-upgrade', '' );
check( 'pre-description row resolves with an empty description', $r_old && 'Old row' === $r_old['show_title'] && '' === $r_old['description'] );
check( 'resolve episode reused cached show (only 1 new call)', count( $GLOBALS['http_log'] ) === $before + 1 );
check( 'episode call passes feedid', false !== strpos( end( $GLOBALS['http_log'] )[0], 'feedid=920666' ) );

// numeric show -> byfeedid
$GLOBALS['http_mock'] = array( '/podcasts/byfeedid' => array( 'code' => 200, 'body' => $feed_json ) );
call( $o, 'resolve_release', '920666', '' );
check( 'numeric show uses byfeedid', false !== strpos( end( $GLOBALS['http_log'] )[0], '/podcasts/byfeedid?id=920666' ) );

// unknown show -> null + negative cache
$GLOBALS['http_mock'] = array( '/podcasts/byguid' => array( 'code' => 200, 'body' => json_encode( array( 'status' => 'false', 'feed' => array() ) ) ) );
$n = count( $GLOBALS['http_log'] );
check( 'unknown show -> null', null === call( $o, 'resolve_release', 'nope-guid', '' ) );
call( $o, 'resolve_release', 'nope-guid', '' );
check( 'unknown show remembered (1 call, not 2)', count( $GLOBALS['http_log'] ) === $n + 1 );

// unknown episode -> show still returned, flagged missing
$GLOBALS['http_mock'] = array( '/episodes/byguid' => array( 'code' => 200, 'body' => json_encode( array( 'status' => 'false', 'episode' => array() ) ) ) );
$r4 = call( $o, 'resolve_release', 'abc-guid', 'does-not-exist' );
check( 'unknown episode -> show kept, episode_missing', $r4 && $r4['episode_missing'] && 'Podcasting 2.0' === $r4['show_title'] && '' === $r4['episode_guid'] );

// 401 (bad creds) is a soft failure
$GLOBALS['transients'] = array();
$GLOBALS['http_mock']  = array( '/podcasts/byguid' => array( 'code' => 401, 'body' => '' ) );
check( 'api 401 -> null', null === call( $o, 'resolve_release', 'authfail-guid', '' ) );
check( '401 is a soft failure (30s), not a definitive miss', 30 === call( $o, 'neg_ttl' ) );

// --- render ---
$GLOBALS['http_mock'] = array(
	'/podcasts/byguid' => array( 'code' => 200, 'body' => $feed_json ),
	'/episodes/byguid' => array( 'code' => 200, 'body' => $ep_json ),
	'podcast:item:guid:PC2084'      => array( 'code' => 200, 'body' => json_encode( array( 'hits' => array( array( '_id' => 'EpRender1', '_type' => 'EPISODE' ) ) ) ) ),
	'"id":"podcast:guid:abc-guid"' => array( 'code' => 200, 'body' => json_encode( array( 'hits' => array( array( '_id' => 'ShowRender1', '_type' => 'SHOW' ) ) ) ) ),
);
$GLOBALS['transients'] = array();
$html = $o->render( array( 'show' => 'abc-guid', 'episode' => 'PC2084' ) );
check( 'render: 10 app buttons', 10 === substr_count( $html, 'class="p20link-item ' ) );
check( 'render: episode title shown', false !== strpos( $html, 'Ep 1' ) );
check( 'render: fountain episode href', false !== strpos( $html, 'https://fountain.fm/episode/EpRender1' ) );
check( 'render: degraded apps flagged', substr_count( $html, '(opens the show)' ) === 7 );
$nr = $ep; $nr['episode_title'] = 'T';
$nh = call( $o, 'render_html', array(
	'fountain' => array( 'url' => 'https://fountain.fm/discover', 'label' => 'Fountain', 'episode' => false, 'icon_url' => '', 'note' => 'discover' ),
), $nr, false, 'S', 'A', '' );
check( 'render: discover fallback note', false !== strpos( $nh, '(opens Fountain)' ) );
check( 'render: no share/url param leak of API secret', false === strpos( $html, 'SECRET' ) );
check( 'render: PodcastLink promo above footer', false !== strpos( $html, 'Share a show with' ) && false !== strpos( $html, 'href="https://phafe.com/podcastlink"' ) && strpos( $html, 'phafe.com/podcastlink' ) < strpos( $html, 'Powered by' ) );

// --- "Show details" toggle (the show's / episode's description) ---
// Same layout as the music plugin: the toggle sits directly after Share,
// the hidden panel above the "Listen to this episode:" heading.
$share_at  = strpos( $html, 'p20link-share-btn' );
$toggle_at = strpos( $html, 'p20link-details-btn' );
check( 'details: Share button still renders', false !== $share_at );
// Between the Share button's class attribute and the toggle's own class
// attribute there is exactly one close tag (the Share button's) and one
// open tag (the toggle's): nothing else comes first.
$between = ( false !== $toggle_at && false !== $share_at ) ? substr( $html, $share_at, $toggle_at - $share_at ) : '';
check( 'details: toggle sits directly after Share', false !== $toggle_at && 1 === substr_count( $between, '<button' ) && 1 === substr_count( $between, '</button>' ), $toggle_at ? substr( $between, 0, 200 ) : 'toggle missing' );
check( 'details: starts collapsed with both labels', false !== strpos( $html, 'class="p20link-details-label">Show details</span>' ) && false !== strpos( $html, 'aria-expanded="false"' ) && false !== strpos( $html, 'data-show="Show details"' ) && false !== strpos( $html, 'data-hide="Hide details"' ) );
// The caret comes AFTER the label, inside the button, hidden from screen
// readers: a DRAWN chevron in the Share icon's slot, not a text glyph.
check( 'details: caret follows the label as a drawn chevron', (bool) preg_match( '/p20link-details-label">Show details<\/span>\s*<span class="p20link-details-arrow" aria-hidden="true"><svg viewBox="0 0 12 8" focusable="false"><path d="M1 1\.5 L6 6\.5 L11 1\.5" \/><\/svg><\/span>/', $html ) );
preg_match( '/aria-controls="([^"]+)"/', $html, $dm );
$panel_at  = ! empty( $dm[1] ) ? strpos( $html, 'id="' . $dm[1] . '"' ) : false;
$heading_at = strpos( $html, 'p20link-heading' );
check( 'details: panel is hidden until toggled', false !== $panel_at && false !== strpos( substr( $html, $panel_at, 80 ), 'hidden' ), 'panel not hidden' );
check( 'details: panel sits above the Listen heading', false !== $panel_at && false !== $heading_at && $panel_at < $heading_at );
check( 'details: panel carries the episode description', false !== strpos( $html, 'Ep blurb from the feed.' ) );

// The caret is owned by CSS, not by the toggle script: sized like the
// Share glyph and rotated 180deg off aria-expanded, so it can never
// desync from the label or the panel.
$css = call( $o, 'inline_css' );
$js  = call( $o, 'inline_js' );
check( 'details: caret rotates off aria-expanded in CSS', false !== strpos( $css, '.p20link-details-btn[aria-expanded="true"] .p20link-details-arrow' ) && false !== strpos( $css, 'rotate(180deg)' ) );
check( 'details: the toggle script does not own the caret', false === strpos( $js, 'p20link-details-arrow' ) );
check( 'details: JS toggles the panel, aria-expanded and the label', false !== strpos( $js, "label.textContent = open ? btn.getAttribute('data-show') : btn.getAttribute('data-hide');" ) );

// No description -> no toggle and no panel at all (nothing to reveal);
// the Share button is unaffected.
$ns = call( $o, 'render_html', array(
	'fountain' => array( 'url' => 'https://fountain.fm/discover', 'label' => 'Fountain', 'episode' => false, 'icon_url' => '', 'note' => 'discover' ),
), $nr, false, 'S', 'A', 'https://example.test/podlink/?show=S' );
check( 'details: without a description there is no toggle', false === strpos( $ns, 'p20link-details' ) );
check( 'details: Share button unaffected without a description', false !== strpos( $ns, 'p20link-share-btn' ) );

// The panel prints third-party RSS HTML through the prose-only allowlist
// (ported from the music plugin's O31 review): no class/id can reach it,
// so description markup can never win this plugin's own JS lookups.
$evil = '<span class="p20link-share-btn"><a href="https://evil.test/x">hook</a></span>'
	. '<div id="p20link-list">clobber</div>'
	. '<p onclick="pwn()">evils</p> <script>alert(1)</script> Plain blurb.';
$er = $nr;
$er['description'] = $evil;
$eh = call( $o, 'render_html', array(
	'fountain' => array( 'url' => 'https://fountain.fm/discover', 'label' => 'Fountain', 'episode' => false, 'icon_url' => '', 'note' => 'discover' ),
), $er, false, 'S', 'A', '' );
$panel_ok = (bool) preg_match( '/<div class="p20link-details" id="[^"]+" hidden>(.*?)<\/div>/s', $eh, $pm );
$evil_panel = $panel_ok ? $pm[1] : '';
check( 'details: hostile panel located', $panel_ok && '' !== $evil_panel, 'panel markup missing' );
check( 'details: no class/id reaches the panel', false === strpos( $evil_panel, 'class=' ) && false === strpos( $evil_panel, 'id=' ), $evil_panel );
check( 'details: no event handler or script reaches the panel', false === strpos( $evil_panel, 'onclick' ) && false === strpos( $evil_panel, '<script' ), $evil_panel );
check( 'details: the blurb\'s own prose still shows', false !== strpos( $evil_panel, 'Plain blurb.' ), $evil_panel );
$passed = $GLOBALS['p20_last_kses_allowed'];
check( 'details: panel passes DETAILS_ALLOWED_HTML', is_array( $passed ) && $passed === P20_Link_Resolver::DETAILS_ALLOWED_HTML, json_encode( $passed ) );
$banned       = array( 'class', 'id', 'style', 'role', 'hidden', 'title', 'dir', 'lang' );
$globals_hit  = array();
foreach ( (array) $passed as $attrs ) {
	foreach ( (array) $attrs as $attr => $v ) {
		$attr = strtolower( (string) $attr );
		if ( in_array( $attr, $banned, true ) || 0 === strpos( $attr, 'data-' ) || 0 === strpos( $attr, 'aria-' ) ) {
			$globals_hit[] = $attr;
		}
	}
}
check( 'details: allowlist carries no global attributes', array() === $globals_hit, implode( ',', $globals_hit ) );

// app_link()'s note must survive render()'s link assembly: on an episode page
// where Fountain can only link the show, the button says "(opens Fountain)".
$GLOBALS['transients'] = array();
$wpdb->rows           = array();
$GLOBALS['http_mock'] = array(
	'/podcasts/byguid' => array( 'code' => 200, 'body' => $feed_json ),
	'/episodes/byguid' => array( 'code' => 200, 'body' => $ep_json ),
);
$dh = $o->render( array( 'show' => 'discover-guid', 'episode' => 'PC2084' ) );
check( 'render: fountain discover note reaches HTML', false !== strpos( $dh, '(opens Fountain)' ) );
check( 'render: other apps still say opens the show', 7 === substr_count( $dh, '(opens the show)' ) );

$html = $o->render( array( 'show' => 'abc-guid', 'header' => 'false' ) );
check( 'render header=false hides title', false === strpos( $html, 'p20link-title' ) );

// disabled app
$GLOBALS['opts']['p20link_apps'] = array( 'fountain' => array( 'enabled' => false ) );
$html = $o->render( array( 'show' => 'abc-guid' ) );
check( 'disabled app hidden', false === strpos( $html, 'fountain.fm/show' ) && 9 === substr_count( $html, 'class="p20link-item ' ) );

// no show -> search UI; no creds -> message
$html = $o->render( array() );
check( 'no show -> search UI', false !== strpos( $html, 'p20link-search-input' ) );
check( 'search UI has PodcastLink h1 on top', false !== strpos( $html, '<h1 class="p20link-search-h1">PodcastLink</h1>' ) && strpos( $html, 'p20link-search-h1' ) < strpos( $html, 'p20link-search-title' ) );

// A search pick lands on the SHORT link, like the Share button: the mint
// endpoint needs the id of the published page holding the shortcode, and
// the search page has no Share button to read it from, so it travels on
// the search root instead.
$saved_post = isset( $GLOBALS['fake_post'] ) ? $GLOBALS['fake_post'] : null;
$GLOBALS['fake_post'] = (object) array( 'ID' => 7 );
$sui = call( $o, 'render_search_ui', array() );
check( 'search: root carries the page id for the mint', (bool) preg_match( '/<div class="p20link-search" data-post="7">/', $sui ), $sui );
if ( null === $saved_post ) {
	unset( $GLOBALS['fake_post'] );
} else {
	$GLOBALS['fake_post'] = $saved_post;
}

// The pick's JS mints first and falls back to ?show=&episode= on every
// failure mode (no pretty permalinks, no page id, unknown episode, rate
// limit, a request the WAF blocks).
$pick_js = call( $o, 'inline_js' );
check( 'search pick: mints the short link', false !== strpos( $pick_js, "body.append('action', 'p20link_mint_link');" ) && false !== strpos( $pick_js, "body.append('nonce', cfg.mintNonce);" ) && false !== strpos( $pick_js, "body.append('show', ref);" ) );
check( 'search pick: travels with the page id from the search root', false !== strpos( $pick_js, "root.getAttribute('data-post')" ) );
check( 'search pick: no page id or nonce means the long URL at once', false !== strpos( $pick_js, "if (!post || '0' === post || !cfg.mintNonce) { leave(longUrl); return; }" ) );
check( 'search pick: navigates to the minted short URL', false !== strpos( $pick_js, 'leave(j && j.success && j.data && j.data.url ? j.data.url : longUrl);' ) );
check( 'search pick: any failure falls back to the long URL', false !== strpos( $pick_js, '.catch(function () { leave(longUrl); });' ) );
check( 'search pick: the beacon still fires before navigating', false !== strpos( $pick_js, "beacon('p20link_log_open', extra);" ) );
$GLOBALS['opts']['p20link_api_key'] = '';
$html = $o->render( array( 'show' => 'abc-guid' ) );
check( 'no credentials -> notice, no API call', false !== strpos( $html, 'not available' ) );

// unknown show renders search UI with message
$GLOBALS['opts']['p20link_api_key'] = 'KEY';
$GLOBALS['http_mock'] = array( '/podcasts/byguid' => array( 'code' => 200, 'body' => json_encode( array( 'feed' => array() ) ) ) );
$html = $o->render( array( 'show' => 'zzz-unknown' ) );
check( 'unknown show -> search UI + "not found"', false !== strpos( $html, 'Podcast not found' ) && false !== strpos( $html, 'p20link-search-input' ) );

// sanitize apps
$clean = $o->sanitize_apps_settings( array(
	'fountain'     => array( 'enabled' => '1', 'order' => '3', 'icon_bg' => '#ff0000' ),
	'curiocaster'  => array( 'order' => '0' ),
	'podverse'     => array( 'enabled' => '1', 'order' => '1', 'icon_bg_none' => '1', 'icon_bg' => '#00ff00' ),
	'podfriend'    => array( 'enabled' => '1', 'order' => '2' ),
	'boostmebuddy' => array( 'enabled' => '1', 'order' => '4' ),
) );
check( 'sanitize: orders normalised 0..n-1', array( 0, 1, 2, 3, 4 ) === array_values( array_map( function ( $c ) { return $c['order']; }, array( $clean['curiocaster'], $clean['podverse'], $clean['podfriend'], $clean['fountain'], $clean['boostmebuddy'] ) ) ) );
check( 'sanitize: "None" beats colour', '' === $clean['podverse']['icon_bg'] && '#ff0000' === $clean['fountain']['icon_bg'] );
check( 'sanitize: unchecked app disabled', false === $clean['curiocaster']['enabled'] );

// --- settings icon previews ---
ob_start();
call( $o, 'render_settings_tab' );
$st = ob_get_clean();
check( 'settings: icon preview per app', 10 === substr_count( $st, 'p20link-icon-preview' ) );
check( 'settings: default favicon preview', false !== strpos( $st, 'https://fountain.fm/favicon.ico' ) );
check( 'settings: preview img is escaped', false !== strpos( $st, 'src="https://fountain.fm/favicon.ico"' ) );
check( 'settings: icons without a usable favicon.ico preview their mirror', false !== strpos( $st, 'https://icons.duckduckgo.com/ip3/podcastindex.org.ico' ) && false !== strpos( $st, 'https://icons.duckduckgo.com/ip3/podfriend.com.ico' ) && false !== strpos( $st, 'https://icons.duckduckgo.com/ip3/app.podcastguru.io.ico' ) );
$usage_at = strpos( $st, 'How to use' );
$api_at   = strpos( $st, 'Podcast Index API' );
check( 'settings: usage instructions render above the API section', false !== $usage_at && false !== $api_at && $usage_at < $api_at && false !== strpos( $st, '<code>[p20link]</code>' ) && false !== strpos( $st, '<code>[p20link show="PODCAST_GUID"]</code>' ) );
check( 'settings: usage instructions cover the episode guid and header attribute', false !== strpos( $st, 'episode="EPISODE_GUID"' ) && false !== strpos( $st, 'header="false"' ) );
$GLOBALS['opts']['p20link_apps']['fountain']['icon_url'] = 'https://example.test/custom.png';
ob_start();
call( $o, 'render_settings_tab' );
$st2 = ob_get_clean();
check( 'settings: override icon preview', false !== strpos( $st2, 'https://example.test/custom.png' ) );
check( 'settings: broken preview hides itself', false !== strpos( $st2, 'onerror="this.style.display=\'none\'"' ) );
unset( $GLOBALS['opts']['p20link_apps']['fountain']['icon_url'] );

// --- social preview buffer (OUTSTANDING #11: theme og duplicates) ---
$GLOBALS['opts']['p20link_social_preview'] = 'on';
$GLOBALS['is_singular']                    = true;
$GLOBALS['fake_post']                      = (object) array( 'post_content' => 'x [p20link show="abc-guid"] y' );
$_GET['show']                              = 'abc-guid';
unset( $_GET['episode'] );
// Drop spent rate-limit windows so the og resolve isn't throttled.
foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) {
	if ( 0 === strpos( $tk, 'p20l_rl_' ) ) {
		unset( $GLOBALS['transients'][ $tk ] );
	}
}

check( 'wants_preview: on for singular shortcode page', true === call( $o, 'wants_preview' ) );
$GLOBALS['is_singular'] = false;
check( 'wants_preview: off when not singular', false === call( $o, 'wants_preview' ) );
$GLOBALS['is_singular'] = true;
$GLOBALS['fake_post']   = (object) array( 'post_content' => 'no shortcode' );
check( 'wants_preview: off without shortcode', false === call( $o, 'wants_preview' ) );
$GLOBALS['fake_post'] = (object) array( 'post_content' => '[p20link show="abc-guid"]' );

// Buffer strips the theme's blank og:description but keeps non-og head tags.
ob_start();
$o->og_buffer_start();
echo "<meta property=\"og:description\" content=\" \" />\n";
echo "<meta name=\"twitter:card\" content=\"summary\" />\n";
echo "<title>Theme Title</title>\n";
$o->output_social_preview_meta();
$o->og_buffer_end();
$out = ob_get_clean();
check( 'og buffer: our og:title emitted', false !== strpos( $out, 'og:title' ) && false !== strpos( $out, 'content="Podcasting 2.0"' ) );
check( 'preview: show description is "{show} by {author}. Listen ..."', false !== strpos( $out, 'content="Podcasting 2.0 by Adam. Listen with your favorite podcast app."' ) );
check( 'og buffer: theme blank og:description stripped', false === strpos( $out, 'content=" "' ) && 1 === substr_count( $out, 'og:description' ) );
check( 'og buffer: theme twitter card replaced', 1 === substr_count( $out, 'twitter:card' ) );
check( 'og buffer: non-og head tags kept', false !== strpos( $out, '<title>Theme Title</title>' ) );
check( 'og buffer: our tags come first', strpos( $out, 'og:title' ) < strpos( $out, '<title>Theme Title' ) );
$bp = new ReflectionProperty( $o, 'og_buffered' );
$bp->setAccessible( true );
check( 'og buffer: closed after end', false === $bp->getValue( $o ) );

// No show arg -> no buffer opened, theme tags pass through untouched.
unset( $_GET['show'] );
ob_start();
$o->og_buffer_start();
echo "<meta property=\"og:description\" content=\" \" />\n";
$o->og_buffer_end();
$out = ob_get_clean();
check( 'og buffer: skipped without show arg', false !== strpos( $out, 'content=" "' ) );
$_GET['show'] = 'abc-guid';

// Failed resolve -> generic tags, so the page never goes out with no preview.
$_GET['show'] = 'nope-guid';
$GLOBALS['http_mock'] = array( '/podcasts/byguid' => array( 'code' => 200, 'body' => json_encode( array( 'feed' => array() ) ) ) );
ob_start();
$o->og_buffer_start();
echo "<meta property=\"og:description\" content=\" \" />\n";
$o->output_social_preview_meta();
$o->og_buffer_end();
$out = ob_get_clean();
check( 'og buffer: failed resolve emits fallback tags', false === strpos( $out, 'content=" "' ) && false !== strpos( $out, 'og:title" content="Podcast Link"' ) && false !== strpos( $out, 'og:image" content="https://example.test/icon.png"' ) );
// --- page rewrite: canonical and <title> name the link, not the search page ---
$pv = new ReflectionProperty( $o, 'preview' );
$pv->setAccessible( true );
$page = '<head><title>PodcastLink - Site</title><link href="https://example.test/podlink/" rel=\'canonical\' /></head><body><title>svg</title></body>';
$pv->setValue( $o, array( 'resolved' => true, 'title' => 'A $1 <b>', 'url' => 'https://example.test/podlink/abc234/' ) );
$fixed = $o->rewrite_head( $page );
check( 'head: canonical replaced', false !== strpos( $fixed, '<link rel="canonical" href="https://example.test/podlink/abc234/" />' ) && 1 === substr_count( $fixed, 'canonical' ) );
check( 'head: title replaced and escaped', false !== strpos( $fixed, '<title>A $1 &lt;b&gt;</title>' ) && false !== strpos( $fixed, '<title>svg</title>' ) );
check( 'canonical filter returns the link URL', 'https://example.test/podlink/abc234/' === $o->fix_canonical_url( 'x' ) );
check( 'document title filter is escaped', 'A $1 &lt;b&gt;' === $o->override_document_title( '' ) );
$pv->setValue( $o, null );
check( 'head: untouched off link pages', $page === $o->rewrite_head( $page ) && 'x' === $o->fix_canonical_url( 'x' ) && '' === $o->override_document_title( '' ) );
check( 'cards: emoji dropped from card text', 'Rock Night' === call( $o, 'card_text', "Rock \u{1F3B8} Night \u{2764}\u{FE0F}" ) );
unset( $_GET['show'], $GLOBALS['is_singular'], $GLOBALS['fake_post'] );
$GLOBALS['opts']['p20link_social_preview'] = 'on';

// --- composed preview cards (GD): card, tags, caching, fallbacks ---
$cover_im = imagecreatetruecolor( 600, 600 );
imagefilledrectangle( $cover_im, 0, 0, 600, 600, imagecolorallocate( $cover_im, 200, 60, 40 ) );
ob_start();
imagejpeg( $cover_im, null, 90 );
$GLOBALS['cover_bytes'] = ob_get_clean();
imagedestroy( $cover_im );
$GLOBALS['is_singular'] = true;
$GLOBALS['fake_post']   = (object) array( 'post_content' => '[p20link show="abc-guid"]' );
$_GET['show']           = 'abc-guid';
unset( $_GET['episode'] );
$GLOBALS['opts']['p20link_social_preview'] = 'on';
$GLOBALS['opts']['p20link_card_enabled']   = true;
$flush_limits = function () use ( $o ) {
	$mp = new ReflectionProperty( $o, 'card_memo' );
	$mp->setAccessible( true );
	$mp->setValue( $o, array() );
	foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) {
		if ( 0 === strpos( $tk, 'p20l_rl_' ) || 0 === strpos( $tk, 'p20l_card_fail_' ) ) {
			unset( $GLOBALS['transients'][ $tk ] );
		}
	}
};
$flush_limits();

if ( P20_Link_Resolver_Card::available() ) {
	ob_start();
	$o->output_social_preview_meta();
	$cards_out = ob_get_clean();
	check( 'cards: og:image is the composed wide card', 1 === preg_match( '#og:image" content="https://example.test/wp-content/uploads/p20-link-resolver/cards/[0-9a-f]{40}-wide\.jpg"#', $cards_out ) );
	check( 'cards: square variant added as a second og:image', 1 === preg_match( '#-square\.jpg"#', $cards_out ) );
	check( 'cards: wide width/height/type declared', false !== strpos( $cards_out, 'og:image:width" content="1200"' ) && false !== strpos( $cards_out, 'og:image:height" content="630"' ) && false !== strpos( $cards_out, 'og:image:type" content="image/jpeg"' ) );
	check( 'cards: alt text on og and twitter', false !== strpos( $cards_out, 'og:image:alt" content="Artwork for Podcasting 2.0"' ) && false !== strpos( $cards_out, 'twitter:image:alt' ) );
	check( 'cards: twitter card is large', false !== strpos( $cards_out, 'twitter:card" content="summary_large_image"' ) );
	$files = glob( $GLOBALS['upload_base'] . '/p20-link-resolver/cards/*.jpg' );
	check( 'cards: both files written', 2 === count( $files ) );
	$wide = glob( $GLOBALS['upload_base'] . '/p20-link-resolver/cards/*-wide.jpg' );
	$info = getimagesize( $wide[0] );
	check( 'cards: wide file is a 1200x630 JPEG', 1200 === $info[0] && 630 === $info[1] && IMAGETYPE_JPEG === $info[2] );
	check( 'cards: font written beside the cards dir', is_file( $GLOBALS['upload_base'] . '/p20-link-resolver/inter-bold-sub1.otf' ) );

	// Second render: served from disk, no new artwork download.
	$GLOBALS['http_log'] = array();
	$flush_limits();
	ob_start();
	$o->output_social_preview_meta();
	ob_end_clean();
	$art_gets = array_filter( $GLOBALS['http_log'], function ( $h ) { return false !== strpos( $h[0], 'img/' ); } );
	check( 'cards: second render downloads nothing', 0 === count( $art_gets ) );

	// Episode: title alone, show in the description, card shows "from {show}".
	$GLOBALS['http_mock'] = array(
		'/podcasts/byguid' => array( 'code' => 200, 'body' => $feed_json ),
		'/episodes/byguid' => array( 'code' => 200, 'body' => $ep_json ),
	);
	$_GET['episode'] = 'PC2084';
	foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) { unset( $GLOBALS['transients'][ $tk ] ); }
	$GLOBALS['wpdb']->rows = array();
	ob_start();
	$o->output_social_preview_meta();
	$ep_out = ob_get_clean();
	check( 'preview: episode title stands alone', false !== strpos( $ep_out, 'og:title" content="Ep 1"' ) );
	check( 'preview: episode description names the show', false !== strpos( $ep_out, 'content="Ep 1 from Podcasting 2.0. Listen with your favorite podcast app."' ) );
	unset( $_GET['episode'] );

	// Setting off -> plain artwork, no dimension tags.
	$GLOBALS['opts']['p20link_card_enabled'] = false;
	$flush_limits();
	ob_start();
	$o->output_social_preview_meta();
	$plain_out = ob_get_clean();
	check( 'cards: off -> plain artwork url', false !== strpos( $plain_out, 'og:image" content="https://img/art.jpg"' ) && false === strpos( $plain_out, 'og:image:width' ) );
	$GLOBALS['opts']['p20link_card_enabled'] = true;

	// A character the embedded font lacks -> plain artwork, no empty boxes.
	check( 'cards: text_supported accepts Latin + punctuation', P20_Link_Resolver_Card::text_supported( "Caf\u{e9} \u{2014} it\u{2019}s \"ok\"" ) );
	check( 'cards: text_supported rejects Cyrillic and CJK', ! P20_Link_Resolver_Card::text_supported( "\u{41f}\u{43e}\u{434}\u{43a}\u{430}\u{441}\u{442}" ) && ! P20_Link_Resolver_Card::text_supported( "\u{30dd}\u{30c3}\u{30c9}" ) );

	// Artwork that cannot be fetched -> failure remembered, plain artwork used.
	$GLOBALS['cover_bytes_saved'] = $GLOBALS['cover_bytes'];
	unset( $GLOBALS['cover_bytes'] );
	$flush_limits();
	array_map( 'unlink', glob( $GLOBALS['upload_base'] . '/p20-link-resolver/cards/*.jpg' ) );
	ob_start();
	$o->output_social_preview_meta();
	$fail_out = ob_get_clean();
	check( 'cards: failed artwork fetch falls back to plain artwork', false !== strpos( $fail_out, 'og:image" content="https://img/art.jpg"' ) );
	$fails = array_filter( array_keys( $GLOBALS['transients'] ), function ( $k ) { return 0 === strpos( $k, 'p20l_card_fail_' ); } );
	check( 'cards: failure remembered', 1 === count( $fails ) );
	$GLOBALS['cover_bytes'] = $GLOBALS['cover_bytes_saved'];
} else {
	echo "skip: GD/FreeType not available - card tests skipped\n";
}
// Per-IP card budget.
$flush_limits();
for ( $i = 0; $i < P20_Link_Resolver::CARD_RATE_MAX; $i++ ) { call( $o, 'is_rate_limited', 'card', P20_Link_Resolver::CARD_RATE_MAX, 60 ); }
check( 'cards: card bucket exhausts at CARD_RATE_MAX', true === call( $o, 'is_rate_limited', 'card', P20_Link_Resolver::CARD_RATE_MAX, 60 ) );
// Clean up.
$rm = function ( $d ) use ( &$rm ) { foreach ( glob( $d . '/*' ) as $f ) { is_dir( $f ) ? $rm( $f ) : unlink( $f ); } @rmdir( $d ); };
$rm( $GLOBALS['upload_base'] );
unset( $_GET['show'], $GLOBALS['is_singular'], $GLOBALS['fake_post'] );
$flush_limits();

// --- fountain share-link search (paste a fountain.fm URL into the search box) ---
// Reverse of /search/lookup: GET /v1/content/{type}:id:{20-char id} -> guid(s).
// Live-verified 2026-11-16 with the user's own example ids (show
// DGn4FIswSZciwkqcow5d, episode 1Q17yntZitfbLF4Fm2vx), round-tripped back
// through /search/lookup to prove _guid is the podcast/episode guid.
$GLOBALS['http_mock'] = array();

// Not a Fountain share link -> null (plain titles keep using byterm search).
check( 'fountain search ignores a plain title', null === call( $o, 'search_fountain_link', 'some podcast' ) );
check( 'fountain search ignores other URLs', null === call( $o, 'search_fountain_link', 'https://podlink.example/show/x' ) );

// Cache hit: the derived fountain_url on the row recovers the guids with no HTTP.
$wpdb->rows['fsearch1'] = array(
	'lookup_hash'  => 'fsearch1',
	'show_ref'     => '254ceab2-c561-5479-bf9f-6980f7015689',
	'episode_guid' => '',
	'fountain_url' => 'https://fountain.fm/show/CacheShowId000000001',
);
$n = count( $GLOBALS['http_log'] );
check( 'fountain search show link from cache',
	array( 'ref' => '254ceab2-c561-5479-bf9f-6980f7015689', 'episode' => '' ) === call( $o, 'search_fountain_link', 'https://fountain.fm/show/CacheShowId000000001' )
	&& count( $GLOBALS['http_log'] ) === $n );
$wpdb->rows['fsearch2'] = array(
	'lookup_hash'  => 'fsearch2',
	'show_ref'     => '254ceab2-c561-5479-bf9f-6980f7015689',
	'episode_guid' => 'a961bb32-5ebc-4d1e-ba68-30242271fa1b',
	'fountain_url' => 'https://fountain.fm/episode/CacheEpId0000000001',
);
$n = count( $GLOBALS['http_log'] );
check( 'fountain search episode link from cache, query string ignored',
	array( 'ref' => '254ceab2-c561-5479-bf9f-6980f7015689', 'episode' => 'a961bb32-5ebc-4d1e-ba68-30242271fa1b' ) === call( $o, 'search_fountain_link', 'fountain.fm/episode/CacheEpId0000000001?utm_source=share' )
	&& count( $GLOBALS['http_log'] ) === $n );

// Cache miss: one GET to Fountain's content API returns the guids, remembered.
$GLOBALS['http_mock']['content/show:id:ApiShowId0000000001'] = array( 'code' => 200, 'body' => json_encode( array(
	'hit' => array( '_id' => 'ApiShowId0000000001', '_guid' => '11111111-2222-3333-4444-555555555555', '_type' => 'SHOW' ),
) ) );
check( 'fountain search show via content API',
	array( 'ref' => '11111111-2222-3333-4444-555555555555', 'episode' => '' ) === call( $o, 'search_fountain_link', 'https://fountain.fm/show/ApiShowId0000000001' ) );
$req = end( $GLOBALS['http_log'] );
check( 'fountain reverse hits the content endpoint without redirects',
	false !== strpos( $req[0], '/content/show:id:ApiShowId0000000001' ) && 0 === $req[1]['redirection'] );
$n = count( $GLOBALS['http_log'] );
call( $o, 'search_fountain_link', 'https://fountain.fm/show/ApiShowId0000000001' );
check( 'fountain reverse result remembered', count( $GLOBALS['http_log'] ) === $n );

// Episode: parent._guid is the show guid; hit.links is the fallback.
$GLOBALS['http_mock']['content/episode:id:ApiEpId000000000001'] = array( 'code' => 200, 'body' => json_encode( array(
	'hit'    => array( '_id' => 'ApiEpId000000000001', '_guid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', '_type' => 'EPISODE' ),
	'parent' => array( '_id' => 'ApiShowId0000000001', '_guid' => '99999999-8888-7777-6666-555555555555', '_type' => 'SHOW' ),
) ) );
check( 'fountain search episode via content API',
	array( 'ref' => '99999999-8888-7777-6666-555555555555', 'episode' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' ) === call( $o, 'search_fountain_link', 'https://fountain.fm/episode/ApiEpId000000000001' ) );

$GLOBALS['http_mock']['content/episode:id:LinkEpId00000000001'] = array( 'code' => 200, 'body' => json_encode( array(
	'hit' => array(
		'_id'   => 'LinkEpId00000000001',
		'_guid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'_type' => 'EPISODE',
		'links' => array( 'show:id:whatever', 'show:guid:77777777-6666-5555-4444-333333333333' ),
	),
) ) );
check( 'fountain search episode show-guid falls back to links',
	array( 'ref' => '77777777-6666-5555-4444-333333333333', 'episode' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' ) === call( $o, 'search_fountain_link', 'https://fountain.fm/episode/LinkEpId00000000001' ) );

// 404 = definitive miss (remembered), surfaced as empty results.
$GLOBALS['http_mock']['content/show:id:MissingId00000000001'] = array( 'code' => 404, 'body' => '' );
check( 'fountain search 404 -> empty results', array() === call( $o, 'search_fountain_link', 'https://fountain.fm/show/MissingId00000000001' ) );
$n = count( $GLOBALS['http_log'] );
call( $o, 'search_fountain_link', 'https://fountain.fm/show/MissingId00000000001' );
check( 'fountain search miss remembered', count( $GLOBALS['http_log'] ) === $n );

// 5xx = unreliable (false -> 502), remembered only briefly, never as a miss.
$GLOBALS['http_mock']['content/show:id:FlakyId0000000000001'] = array( 'code' => 503, 'body' => '' );
check( 'fountain search 503 -> unreliable', false === call( $o, 'search_fountain_link', 'https://fountain.fm/show/FlakyId0000000000001' ) );
$n = count( $GLOBALS['http_log'] );
check( 'fountain search unreliable remembered briefly', false === call( $o, 'search_fountain_link', 'https://fountain.fm/show/FlakyId0000000000001' ) && count( $GLOBALS['http_log'] ) === $n );

// A readable hit without usable guids is a miss; a wrong type proves nothing.
$GLOBALS['http_mock']['content/show:id:NoGuidId00000000001'] = array( 'code' => 200, 'body' => json_encode( array(
	'hit' => array( '_id' => 'NoGuidId00000000001', '_guid' => '', '_type' => 'SHOW' ),
) ) );
check( 'fountain search hit without guid -> empty results', array() === call( $o, 'search_fountain_link', 'https://fountain.fm/show/NoGuidId00000000001' ) );
$GLOBALS['http_mock']['content/show:id:WrongTypeId000000001'] = array( 'code' => 200, 'body' => json_encode( array(
	'hit' => array( '_id' => 'WrongTypeId000000001', '_guid' => '11111111-2222-3333-4444-555555555555', '_type' => 'EPISODE' ),
) ) );
check( 'fountain search wrong type -> unreliable', false === call( $o, 'search_fountain_link', 'https://fountain.fm/show/WrongTypeId000000001' ) );

// ajax_search wiring: a direct payload short-circuits the byterm search.
function p20_catch_json( $o ) {
	try {
		$o->ajax_search();
	} catch ( P20_Json_Response $r ) {
		return $r;
	}
	return null;
}
$_POST = array( 'type' => 'shows', 'q' => 'https://fountain.fm/show/ApiShowId0000000001' );
$r = p20_catch_json( $o );
check( 'ajax fountain show -> direct payload',
	$r && $r->ok && isset( $r->payload['direct']['ref'] )
	&& '11111111-2222-3333-4444-555555555555' === $r->payload['direct']['ref']
	&& '' === $r->payload['direct']['episode'] );
$_POST = array( 'type' => 'shows', 'q' => 'https://fountain.fm/show/MissingId00000000001' );
$r = p20_catch_json( $o );
check( 'ajax fountain miss -> empty shows',
	$r && $r->ok && isset( $r->payload['shows'] ) && array() === $r->payload['shows'] && ! isset( $r->payload['direct'] ) );
$_POST = array( 'type' => 'shows', 'q' => 'plain title' );
$GLOBALS['http_mock']['search/byterm'] = array( 'code' => 200, 'body' => json_encode( array(
	'feeds' => array( array( 'id' => 75075, 'title' => 'S', 'author' => 'A', 'podcastGuid' => 'g' ) ),
) ) );
$r = p20_catch_json( $o );
check( 'ajax plain query still uses byterm search',
	$r && $r->ok && isset( $r->payload['shows'][0]['ref'] ) && 'g' === $r->payload['shows'][0]['ref'] );
$_POST = array();
$GLOBALS['http_mock'] = array();

// --- direct search: the other target apps' share URLs (README app table) ---
// Guid/feed-id-carrying apps resolve with no HTTP at all.
$n = count( $GLOBALS['http_log'] );
check( 'search curiocaster share link', array( 'ref' => '75075', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://curiocaster.com/podcast/pi75075' ) );
check( 'search podcastindex share link (guid)', array( 'ref' => 'b2d9f1a0-1111-2222-3333-444455556666', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://podcastindex.org/podcast/b2d9f1a0-1111-2222-3333-444455556666' ) );
check( 'search podcastindex share link (feed id, schemeless)', array( 'ref' => '75075', 'episode' => '' ) === call( $o, 'search_direct_link', 'podcastindex.org/podcast/75075' ) );
check( 'search castamatic share link', array( 'ref' => 'g', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://castamatic.com/guid/g' ) );
check( 'search truefans share link (query string ignored)', array( 'ref' => 'g', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://truefans.fm/g?utm_source=share' ) );
check( 'search api.podverse.fm show link', array( 'ref' => '75075', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://api.podverse.fm/api/v1/podcast/podcastindex/75075' ) );
check( 'search boostmebuddy link with episode', array( 'ref' => 'g', 'episode' => 'PC2084/a b' ) === call( $o, 'search_direct_link', 'https://www.boostmebuddy.com/?podcast=g&episode=PC2084%2Fa%20b' ) );
check( 'search boostmebuddy show-only link', array( 'ref' => 'g', 'episode' => '' ) === call( $o, 'search_direct_link', 'boostmebuddy.com/?podcast=g' ) );
check( 'search boostmebuddy without podcast param ignored', null === call( $o, 'search_direct_link', 'https://boostmebuddy.com/?other=1' ) );
check( 'guid/feed-id share links need no HTTP', count( $GLOBALS['http_log'] ) === $n );
check( 'search dispatcher still handles fountain links', array( 'ref' => '11111111-2222-3333-4444-555555555555', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://fountain.fm/show/ApiShowId0000000001' ) );

// Apple-id keyed links (Podcast Guru; legacy Podfriend pastes) need one
// PI byitunesid call, then remember the mapping. Podfriend's digits go
// to byfeedid first (Podfriend's current URL space, live 2026-11-20)
// and only fall back to byitunesid when PI knows no such feed id.
$GLOBALS['http_mock']['podcasts/byfeedid']   = array( 'code' => 200, 'body' => json_encode( array( 'feed' => null ) ) );
$GLOBALS['http_mock']['podcasts/byitunesid'] = array( 'code' => 200, 'body' => json_encode( array( 'feed' => array( 'id' => 1234, 'podcastGuid' => 'appleshowguid-001' ) ) ) );
$n = count( $GLOBALS['http_log'] );
check( 'search podfriend legacy apple link (feed id miss, apple fallback)', array( 'ref' => 'appleshowguid-001', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://podfriend.com/podcast/1234' ) );
check( 'search podfriend episode link keeps guid', array( 'ref' => 'appleshowguid-001', 'episode' => 'PC2084/a b' ) === call( $o, 'search_direct_link', 'https://podfriend.com/podcast/1234/PC2084%2Fa%20b' ) );
check( 'search podcastguru share link via apple id', array( 'ref' => 'appleshowguid-001', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://app.podcastguru.io/podcast/1234' ) );
check( 'apple id resolved with feedid-miss + itunesid calls, then remembered', count( $GLOBALS['http_log'] ) === $n + 2 );
$GLOBALS['http_mock']['podcasts/byitunesid'] = array( 'code' => 200, 'body' => json_encode( array( 'feed' => null ) ) );
check( 'search unknown apple id -> empty results', array() === call( $o, 'search_direct_link', 'https://podfriend.com/podcast/999999999' ) );
$n = count( $GLOBALS['http_log'] );
call( $o, 'search_direct_link', 'https://podfriend.com/podcast/999999999' );
check( 'apple id miss remembered', count( $GLOBALS['http_log'] ) === $n );
$GLOBALS['http_mock']['podcasts/byitunesid'] = array( 'code' => 500, 'body' => '' );
check( 'search apple id 500 -> unreliable', false === call( $o, 'search_direct_link', 'https://app.podcastguru.io/podcast/555555555' ) );

// Podfriend's current share links carry the PI feed id: resolved first,
// no Apple guess; a podcast:guid pastes straight through; slugs can't be
// reversed offline.
$GLOBALS['http_mock']['podcasts/byfeedid'] = array( 'code' => 200, 'body' => json_encode( array( 'feed' => array( 'id' => 75075, 'podcastGuid' => 'g' ) ) ) );
check( 'search podfriend feed-id link', array( 'ref' => 'g', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://podfriend.com/podcast/75075' ) );
$n = count( $GLOBALS['http_log'] );
call( $o, 'search_direct_link', 'https://podfriend.com/podcast/75075' );
check( 'podfriend feed-id lookup remembered', count( $GLOBALS['http_log'] ) === $n );
check( 'search podfriend guid link needs no HTTP', array( 'ref' => '917393e3-1b1e-5cef-ace4-edaa54e1f810', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://podfriend.com/podcast/917393e3-1b1e-5cef-ace4-edaa54e1f810' ) && count( $GLOBALS['http_log'] ) === $n );
check( 'search podfriend slug link ignored', null === call( $o, 'search_direct_link', 'https://podfriend.com/podcast/podcasting-2-0' ) );

// Podverse web ids reverse through Podverse's own API (live-verified
// 2026-11-18): podcast -> podcastGuid, episode -> RSS guid + parent.
$GLOBALS['http_mock']['api.podverse.fm/api/v1/podcast/peLVTHMwlg'] = array( 'code' => 200, 'body' => json_encode( array(
	'id'             => 'peLVTHMwlg',
	'podcastIndexId' => '920666',
	'podcastGuid'    => '917393e3-1b1e-5cef-ace4-edaa54e1f810',
) ) );
check( 'search podverse show link reversed', array( 'ref' => '917393e3-1b1e-5cef-ace4-edaa54e1f810', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://podverse.fm/podcast/peLVTHMwlg' ) );
$pv_rev = end( $GLOBALS['http_log'] );
check( 'podverse reverse hits its API without redirects',
	false !== strpos( $pv_rev[0], '/api/v1/podcast/peLVTHMwlg' )
	&& 0 === $pv_rev[1]['redirection'] );
$n = count( $GLOBALS['http_log'] );
call( $o, 'search_direct_link', 'https://podverse.fm/podcast/peLVTHMwlg' );
check( 'podverse show reverse remembered', count( $GLOBALS['http_log'] ) === $n );
$GLOBALS['http_mock']['api.podverse.fm/api/v1/episode/8kDmgoJKa'] = array( 'code' => 200, 'body' => json_encode( array(
	'guid'    => 'PC20-278',
	'podcast' => array(
		'id'             => 'peLVTHMwlg',
		'podcastIndexId' => '920666',
		'podcastGuid'    => '917393e3-1b1e-5cef-ace4-edaa54e1f810',
	),
) ) );
check( 'search podverse episode link reversed', array( 'ref' => '917393e3-1b1e-5cef-ace4-edaa54e1f810', 'episode' => 'PC20-278' ) === call( $o, 'search_direct_link', 'https://podverse.fm/episode/8kDmgoJKa' ) );
$GLOBALS['http_mock']['api.podverse.fm/api/v1/episode/PvNoGuidEpisode01'] = array( 'code' => 200, 'body' => json_encode( array(
	'id'      => 'PvNoGuidEpisode01',
	'podcast' => array( 'podcastIndexId' => '920666' ),
) ) );
check( 'search podverse episode without guid degrades to show', array( 'ref' => '920666', 'episode' => '' ) === call( $o, 'search_direct_link', 'https://podverse.fm/episode/PvNoGuidEpisode01' ) );
$GLOBALS['http_mock']['api.podverse.fm/api/v1/podcast/PvNoGuidShow01'] = array( 'code' => 200, 'body' => json_encode( array( 'id' => 'PvNoGuidShow01', 'name' => 'X' ) ) );
check( 'search podverse show without usable guid -> empty results', array() === call( $o, 'search_direct_link', 'https://podverse.fm/podcast/PvNoGuidShow01' ) );
$GLOBALS['http_mock']['api.podverse.fm/api/v1/podcast/PvMissing0000001'] = array( 'code' => 404, 'body' => '' );
check( 'search podverse unknown show -> empty results', array() === call( $o, 'search_direct_link', 'https://podverse.fm/podcast/PvMissing0000001' ) );
$n = count( $GLOBALS['http_log'] );
call( $o, 'search_direct_link', 'https://podverse.fm/podcast/PvMissing0000001' );
check( 'podverse reverse miss remembered', count( $GLOBALS['http_log'] ) === $n );
$GLOBALS['http_mock']['api.podverse.fm/api/v1/podcast/PvFlaky00000001'] = array( 'code' => 500, 'body' => '' );
check( 'search podverse 500 -> unreliable', false === call( $o, 'search_direct_link', 'https://podverse.fm/podcast/PvFlaky00000001' ) );

// Anything else still falls through to the byterm search.
check( 'search ignores unknown hosts', null === call( $o, 'search_direct_link', 'https://example.com/show/1' ) );
check( 'search ignores non-share paths', null === call( $o, 'search_direct_link', 'https://castamatic.com/about' ) );
check( 'search ignores bare truefans domain', null === call( $o, 'search_direct_link', 'truefans.fm' ) );
check( 'search ignores plain titles', null === call( $o, 'search_direct_link', 'some podcast' ) );

// ajax_search wiring: an app share link jumps just like a Fountain one.
$_POST = array( 'type' => 'shows', 'q' => 'https://curiocaster.com/podcast/pi75075' );
$r = p20_catch_json( $o );
check( 'ajax app share link -> direct payload',
	$r && $r->ok && isset( $r->payload['direct']['ref'] ) && '75075' === $r->payload['direct']['ref'] );
$_POST = array();
$GLOBALS['http_mock'] = array();

// --- short share links (/{page}/{code}/) ---
check( 'links: table created on load with a version option', 1 === (int) get_option( 'p20link_links_table_version' ) && 1 === count( array_filter( $GLOBALS['dbdelta_sql'], function ( $q ) { return false !== strpos( $q, 'p20link_links' ) && false !== strpos( $q, 'UNIQUE KEY code' ); } ) ) );

$GLOBALS['opts']['permalink_structure'] = '/%postname%/';
$page = (object) array( 'ID' => 7, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[p20link]' );
$GLOBALS['fake_post'] = $page;
$GLOBALS['pages']     = array( 'podlink' => $page );
$GLOBALS['http_mock'] = array(
	'/podcasts/byguid' => array( 'code' => 200, 'body' => $feed_json ),
	'/episodes/byguid' => array( 'code' => 200, 'body' => $ep_json ),
);
foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) { unset( $GLOBALS['transients'][ $tk ] ); }
$GLOBALS['wpdb']->rows = array();

function p20_mint( $o, $post ) {
	$_POST = $post;
	try {
		$o->ajax_mint_link();
	} catch ( P20_Json_Response $r ) {
		return $r;
	}
	return null;
}
$base_post = array( 'nonce' => 'x', 'show' => 'abc-guid', 'episode' => '', 'post' => '7' );

$GLOBALS['rand_seq'] = array( 0, 1, 2, 3, 4, 5 ); // -> "abcdef"
$m = p20_mint( $o, $base_post );
check( 'mint: success returns /{page}/{code}/', $m && $m->ok && 'https://example.test/podlink/abcdef/' === $m->payload['url'] );
check( 'mint: stored once, lowercased show, hits 0', 1 === count( $GLOBALS['wpdb']->links ) && 'abc-guid' === $GLOBALS['wpdb']->links['abcdef']['show_ref'] );
$m2 = p20_mint( $o, $base_post );
check( 'mint: same link again returns the same code (no new row)', $m2->ok && 'https://example.test/podlink/abcdef/' === $m2->payload['url'] && 1 === count( $GLOBALS['wpdb']->links ) );
$m3 = p20_mint( $o, array_merge( $base_post, array( 'show' => 'ABC-GUID' ) ) );
check( 'mint: show guid case does not make a second code', $m3->ok && 1 === count( $GLOBALS['wpdb']->links ) );

// A different link whose first random code clashes retries with another.
$GLOBALS['rand_seq'] = array( 0, 1, 2, 3, 4, 5,  6, 7, 8, 9, 10, 11 ); // "abcdef" taken -> "ghjkmn"
$m4 = p20_mint( $o, array_merge( $base_post, array( 'episode' => 'PC2084' ) ) );
check( 'mint: code clash retries with a fresh code', $m4->ok && 'https://example.test/podlink/ghjkmn/' === $m4->payload['url'] && 2 === count( $GLOBALS['wpdb']->links ) );
check( 'mint: code alphabet has no look-alikes', 0 === preg_match( '/[01oli]/', P20_Link_Resolver::LINK_ALPHABET ) && 31 === strlen( P20_Link_Resolver::LINK_ALPHABET ) );

// Guards.
$before = count( $GLOBALS['wpdb']->links );
$GLOBALS['http_mock']['/episodes/byguid'] = array( 'code' => 200, 'body' => json_encode( array( 'status' => 'true', 'episode' => array() ) ) );
foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) { unset( $GLOBALS['transients'][ $tk ] ); }
$GLOBALS['wpdb']->rows = array();
$g = p20_mint( $o, array_merge( $base_post, array( 'episode' => 'NOPE' ) ) );
check( 'mint: episode Podcast Index lacks -> error, nothing stored', $g && ! $g->ok && $before === count( $GLOBALS['wpdb']->links ) );
$g = p20_mint( $o, array_merge( $base_post, array( 'show' => "bad'guid" ) ) );
check( 'mint: junk show id -> 400', $g && ! $g->ok && 400 === $g->status );
$g = p20_mint( $o, array_merge( $base_post, array( 'post' => '0' ) ) );
check( 'mint: no page -> 400', $g && ! $g->ok && 400 === $g->status );
$GLOBALS['fake_post'] = (object) array( 'ID' => 7, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'no shortcode' );
$g = p20_mint( $o, $base_post );
check( 'mint: page without the shortcode -> 400', $g && ! $g->ok && 400 === $g->status );
$GLOBALS['fake_post'] = (object) array( 'ID' => 7, 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => '[p20link]' );
$g = p20_mint( $o, $base_post );
check( 'mint: a post (not a page) -> 400', $g && ! $g->ok && 400 === $g->status );
$GLOBALS['fake_post'] = (object) array( 'ID' => 7, 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => '[p20link]' );
$g = p20_mint( $o, $base_post );
check( 'mint: unpublished page -> 400', $g && ! $g->ok && 400 === $g->status );
$GLOBALS['fake_post'] = $page;
$GLOBALS['opts']['permalink_structure'] = '';
$g = p20_mint( $o, $base_post );
check( 'mint: plain permalinks -> 400 (client keeps the long URL)', $g && ! $g->ok && 400 === $g->status );
$GLOBALS['opts']['permalink_structure'] = '/%postname%/';
foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) { if ( 0 === strpos( $tk, 'p20l_rl_' ) ) { unset( $GLOBALS['transients'][ $tk ] ); } }
for ( $i = 0; $i < P20_Link_Resolver::MINT_RATE_MAX; $i++ ) { call( $o, 'is_rate_limited', 'mint', P20_Link_Resolver::MINT_RATE_MAX, 60 ); }
$g = p20_mint( $o, $base_post );
check( 'mint: per-IP budget -> 429', $g && ! $g->ok && 429 === $g->status );
foreach ( array_keys( $GLOBALS['transients'] ) as $tk ) { if ( 0 === strpos( $tk, 'p20l_rl_' ) ) { unset( $GLOBALS['transients'][ $tk ] ); } }

// Routing: a known code becomes the parent page with its show/episode.
function p20_wp( $request ) { return (object) array( 'request' => $request, 'query_vars' => array( 'pagename' => $request ) ); }
function p20_fresh() { return new P20_Link_Resolver(); }

$o2 = p20_fresh();
$wp = p20_wp( 'podlink/abcdef' );
$o2->maybe_resolve_short_link( $wp );
check( 'route: known code -> parent page query', array( 'page_id' => 7 ) === $wp->query_vars );
check( 'route: show/episode come from the code', 'abc-guid' === call( $o2, 'request_arg', 'show' ) && '' === call( $o2, 'request_arg', 'episode' ) );
check( 'route: hit counted', 1 === $GLOBALS['wpdb']->links['abcdef']['hits'] );
check( 'route: page_url (og:url / share) is the short URL', 'https://example.test/podlink/abcdef/' === call( $o2, 'page_url', 'abc-guid', '' ) );
check( 'route: redirect_canonical suppressed for a short link', false === $o2->keep_short_link_url( 'https://example.test/podlink/' ) );
check( 'route: a known link is indexable', array( 'index' => true ) === $o2->robots_for_unknown_link( array( 'index' => true ) ) );

$o3 = p20_fresh();
$wp = p20_wp( 'podlink/ghjkmn' );
$o3->maybe_resolve_short_link( $wp );
check( 'route: episode link carries the episode guid', 'PC2084' === call( $o3, 'request_arg', 'episode' ) );

$o4 = p20_fresh();
$wp = p20_wp( 'podlink/zzzzzz' );
$o4->maybe_resolve_short_link( $wp );
check( 'route: unknown code still becomes the parent page (no 404)', array( 'page_id' => 7 ) === $wp->query_vars );
check( 'route: unknown code has no show', '' === call( $o4, 'request_arg', 'show' ) );
check( 'route: unknown code -> noindex,follow', ( $rb = $o4->robots_for_unknown_link( array( 'index' => true, 'max-image-preview' => 'large' ) ) ) && ! empty( $rb['noindex'] ) && ! isset( $rb['index'] ) );
check( 'route: unknown code -> redirect_canonical suppressed', false === $o4->keep_short_link_url( 'x' ) );
$GLOBALS['fake_post']    = $page;
$GLOBALS['opts']['p20link_api_key'] = 'KEY';
$html = $o4->render( array() );
check( 'route: unknown code shows the search UI with a not-found notice', false !== strpos( $html, 'p20link-search' ) && false !== strpos( $html, 'That link wasn&#039;t found' ) );

// Things that must NOT be touched.
foreach ( array(
	'podlink'          => 'no slash: not a code path',
	'podlink/hello'    => 'not code-shaped (5 letters)',
	'podlink/ABCDEF'   => 'uppercase is not in the alphabet',
	'podlink/abcdeo'   => 'o is not in the alphabet',
	'podlink/abcdefg'  => '7 chars',
	'other/abcdef'     => 'parent page lacks the shortcode / does not exist',
) as $req => $why ) {
	$ox = p20_fresh();
	$wp = p20_wp( $req );
	$ox->maybe_resolve_short_link( $wp );
	check( "route: untouched - $why", array( 'pagename' => $req ) === $wp->query_vars && 'x' === $ox->keep_short_link_url( 'x' ) );
}
$GLOBALS['pages']['podlink/abcdef'] = (object) array( 'ID' => 9 ); // a real child page wins
$ox = p20_fresh();
$wp = p20_wp( 'podlink/abcdef' );
$ox->maybe_resolve_short_link( $wp );
check( 'route: a real child page with that slug wins', array( 'pagename' => 'podlink/abcdef' ) === $wp->query_vars );
unset( $GLOBALS['pages']['podlink/abcdef'] );
$GLOBALS['pages']['unpub'] = (object) array( 'ID' => 8, 'post_status' => 'draft', 'post_content' => '[p20link]' );
$ox = p20_fresh();
$wp = p20_wp( 'unpub/abcdef' );
$ox->maybe_resolve_short_link( $wp );
check( 'route: unpublished parent is untouched', array( 'pagename' => 'unpub/abcdef' ) === $wp->query_vars );

// Share button markup: ?show= request mints (data-post); short link and hardcoded placements do not.
$_GET['show'] = 'abc-guid';
$h = $o->render( array() );
check( 'share: ?show= page carries data-post for minting', false !== strpos( $h, 'data-post="7"' ) );
unset( $_GET['show'] );
$h = $o2->render( array() );
check( 'share: short-link page shares the short URL, no minting', false !== strpos( $h, 'data-url="https://example.test/podlink/abcdef/"' ) && false === strpos( $h, 'data-post=' ) );
$h = $o->render( array( 'show' => 'abc-guid' ) );
check( 'share: hardcoded placement has no minting', false === strpos( $h, 'data-post=' ) );
// Legacy ?show= links keep working with the long URL as the fallback.
$_GET['show'] = 'abc-guid';
$h = $o->render( array() );
check( 'share: legacy ?show= link still renders with the long URL fallback', false !== strpos( $h, 'data-url="https://example.test/podlink/?show=abc-guid"' ) );
unset( $_GET['show'], $GLOBALS['fake_post'], $GLOBALS['pages'], $_POST );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
