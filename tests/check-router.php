<?php
/**
 * Runtime harness for the file router. Stubs the WordPress API the router
 * touches, then asserts that the rewrite rules are registered during `init`
 * (they used to be added to a hook that had already started, so they never
 * fired), that requests are served independently of stored rewrite rules, and
 * that disabled files still produce a 404.
 *
 * Usage: php tests/check-router.php [plugin-root]
 */

$root = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : dirname( __DIR__ );

$GLOBALS['hooks']            = array();
$GLOBALS['filters']          = array();
$GLOBALS['rewrite_rules']    = array();
$GLOBALS['options']          = array();
$GLOBALS['flushed']          = 0;
$GLOBALS['status']           = 0;
$GLOBALS['nocache_calls']    = 0;
$GLOBALS['wp_query']         = new Fake_WP_Query();
$failures = 0;

/**
 * Prints the outcome of one assertion and tracks failures.
 *
 * @param string $label  What is being asserted.
 * @param bool   $ok     Result.
 * @param string $detail Optional actual value.
 *
 * @return void
 */
function check( $label, $ok, $detail = '' ) {
	global $failures;
	if ( ! $ok ) {
		$failures++;
	}
	echo ( $ok ? '✅ ' : '❌ ' ) . $label . ( '' !== $detail ? " ({$detail})" : '' ) . "\n";
}

define( 'ABSPATH', '/tmp/wp/' );

// phpcs:disable
class WP {
	public $request    = '';
	public $query_vars = array();
}

class Fake_WP_Query {
	public $is_404 = false;

	public function set_404() {
		$this->is_404 = true;
	}
}

class ICC_GG_LLM_Files_Generator {
	const VERSION = '9.9.9';
}

class ICC_GG_LLM_Files_Generator_Option_Settings {
	public $enable_llms_txt      = 1;
	public $enable_llms_full_txt = 1;
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][ $hook ][ $priority ][] = $callback;
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $hook ][ $priority ][] = $callback;
	return true;
}

function add_rewrite_rule( $regex, $query, $after = 'bottom' ) {
	$GLOBALS['rewrite_rules'][ $regex ] = $query;
	return true;
}

function add_rewrite_tag( $tag, $regex ) {
	return true;
}

function is_admin() {
	return false;
}

function home_url( $path = '' ) {
	return 'https://example.com/blog' . $path;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_unslash( $value ) {
	return $value;
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}

function flush_rewrite_rules( $hard = true ) {
	$GLOBALS['flushed']++;
	return true;
}

function status_header( $code ) {
	$GLOBALS['status'] = $code;
	return true;
}

function nocache_headers() {
	$GLOBALS['nocache_calls']++;
	return true;
}
// phpcs:enable

require $root . '/includes/icc-gg-llm-files-generator-router.php';

$router = new ICC_GG_LLM_Files_Generator_Router( new ICC_GG_LLM_Files_Generator_Option_Settings() );
$router->register();

// 1. The rules must exist in the request that registers them.
check(
	'rewrite rule for llms.txt is registered immediately',
	isset( $GLOBALS['rewrite_rules']['^llms\.txt/?$'] ),
	implode( ', ', array_keys( $GLOBALS['rewrite_rules'] ) )
);
check(
	'rewrite rule for llms-full.txt is registered immediately',
	isset( $GLOBALS['rewrite_rules']['^llms-full\.txt/?$'] )
);
check(
	'router does not re-hook rewrite registration on an already-running init',
	empty( $GLOBALS['hooks']['init'] )
);
check( 'parse_request is hooked for serving', isset( $GLOBALS['hooks']['parse_request'] ) );
check( 'template_redirect is hooked for the 404 fallback', isset( $GLOBALS['hooks']['template_redirect'] ) );
check( 'wp_loaded is hooked for the rewrite flush', isset( $GLOBALS['hooks']['wp_loaded'] ) );

$query_vars = call_user_func( $GLOBALS['filters']['query_vars'][10][0], array() );
check(
	'custom query var is filtered in',
	in_array( ICC_GG_LLM_Files_Generator_Router::FILE_QUERY_VAR, $query_vars, true )
);

// 2. Rewrite rules are refreshed once per plugin version.
$router->maybe_flush_rewrite_rules();
check( 'first version check flushes the rules', 1 === $GLOBALS['flushed'], (string) $GLOBALS['flushed'] );
$router->maybe_flush_rewrite_rules();
check( 'second version check does not flush again', 1 === $GLOBALS['flushed'], (string) $GLOBALS['flushed'] );

// 3. Request detection works even when the stored rules are stale.
$detect = new ReflectionMethod( $router, 'get_requested_file' );
$detect->setAccessible( true );

$wp             = new WP();
$wp->request    = 'llms.txt';
$wp->query_vars = array();
check( 'raw path /llms.txt is detected', 'llms.txt' === $detect->invoke( $router, $wp ) );

$wp->request = 'llms-full.txt/';
check( 'trailing slash is tolerated', 'llms-full.txt' === $detect->invoke( $router, $wp ) );

$wp->request = 'blog/llms.txt';
check( 'subdirectory install is normalised', 'llms.txt' === $detect->invoke( $router, $wp ) );

$wp->request    = 'llms-full.txt';
$wp->query_vars = array( ICC_GG_LLM_Files_Generator_Router::FILE_QUERY_VAR => 'llms-full.txt' );
check( 'routed query var wins', 'llms-full.txt' === $detect->invoke( $router, $wp ) );

$wp->request    = 'about/';
$wp->query_vars = array();
check( 'unrelated paths are ignored', '' === $detect->invoke( $router, $wp ) );

$wp->request = 'notes/llms.txt';
check( 'nested paths are not spoofed', '' === $detect->invoke( $router, $wp ) );

$_SERVER['REQUEST_URI'] = '/blog/llms.txt?utm=x';
check( 'raw REQUEST_URI fallback works', 'llms.txt' === $detect->invoke( $router, null ) );

// 4. A disabled/empty file still returns a 404 at template_redirect time.
$GLOBALS['wp_query']->is_404 = false;
$wp->request                 = 'llms.txt';
$wp->query_vars              = array();
$router->maybe_serve_404( $wp );
check( 'disabled files are marked as 404', true === $GLOBALS['wp_query']->is_404 && 404 === $GLOBALS['status'] );

$GLOBALS['wp_query']->is_404 = false;
$wp->request                 = 'about/';
$router->maybe_serve_404( $wp );
check( 'unrelated requests keep their status', false === $GLOBALS['wp_query']->is_404 );

echo $failures ? "\n{$failures} router check(s) failed.\n" : "\nAll router checks passed.\n";
exit( $failures ? 1 : 0 );
