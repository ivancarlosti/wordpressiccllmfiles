<?php
/**
 * Rewrite rule registration and file serving class.
 *
 * @package   ICC_GG_LLM_Files_Generator
 * @category  Routing
 * @author    Ivan Carlos
 * @copyright 2007-2026 Ivan Carlos Consultoria
 * @license   http://www.gnu.org/licenses/gpl-2.0.txt GPL-2.0+
 */

/**
 * ICC_GG_LLM_Files_Generator_Router class.
 *
 * Registers rewrite rules for /llms.txt and /llms-full.txt and serves the
 * generated content on template_redirect.
 *
 * @package ICC_GG_LLM_Files_Generator
 * @category  Routing
 */
class ICC_GG_LLM_Files_Generator_Router {

	/**
	 * The custom query var used to route file requests.
	 *
	 * @var string
	 */
	const FILE_QUERY_VAR = 'icc_gg_llm_files_generator_file';

	/**
	 * Option name storing the plugin version whose rewrite rules were flushed.
	 *
	 * Used to refresh the stored rewrite rules once per plugin version, so the
	 * rules survive later flushes performed by WordPress, themes or plugins.
	 *
	 * @var string
	 */
	const REWRITE_VERSION_OPTION = 'icc-gg-llm-files-generator-rewrite-version';

	/**
	 * Plugin settings.
	 *
	 * @var ICC_GG_LLM_Files_Generator_Option_Settings
	 */
	private $settings;

	/**
	 * The class constructor.
	 *
	 * @param ICC_GG_LLM_Files_Generator_Option_Settings $settings The plugin settings object.
	 */
	public function __construct( ICC_GG_LLM_Files_Generator_Option_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the router into WordPress.
	 *
	 * This is called from the plugin's own `init` callback, so WordPress is
	 * already running `init`: adding another `init` callback here at the same
	 * priority never fires (WP_Hook iterates the callbacks present when the
	 * hook started). Register the rules directly instead.
	 *
	 * @return void
	 */
	public function register() {
		// Register the rules now, while `init` is running.
		$this->register_rewrite_rules();

		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );

		// Serve before the template is loaded, matching both the query var
		// (when the rewrite rules are in place) and the raw request path (when
		// they are stale or missing), so the files never fall through to a 404.
		add_action( 'parse_request', array( $this, 'maybe_serve' ) );
		add_action( 'template_redirect', array( $this, 'maybe_serve_404' ) );

		// Refresh the stored rules once per plugin version, after all plugins
		// and themes have registered their own rules.
		add_action( 'wp_loaded', array( $this, 'maybe_flush_rewrite_rules' ) );
	}

	/**
	 * Flush the stored rewrite rules when the plugin version changed.
	 *
	 * Activation performs a hard flush, but the rules are stored in the
	 * `rewrite_rules` option and are regenerated whenever WordPress, a theme or
	 * another plugin calls flush_rewrite_rules(). Without this, an update or an
	 * unrelated flush silently drops the llms.txt rules.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrite_rules() {
		$stored_version = get_option( self::REWRITE_VERSION_OPTION );

		if ( ICC_GG_LLM_Files_Generator::VERSION === $stored_version ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( self::REWRITE_VERSION_OPTION, ICC_GG_LLM_Files_Generator::VERSION, false );
	}

	/**
	 * Register the rewrite rules and rewrite tag.
	 *
	 * @return void
	 */
	public function register_rewrite_rules() {
		add_rewrite_rule( '^llms\.txt/?$', 'index.php?' . self::FILE_QUERY_VAR . '=llms.txt', 'top' );
		add_rewrite_rule( '^llms-full\.txt/?$', 'index.php?' . self::FILE_QUERY_VAR . '=llms-full.txt', 'top' );
		add_rewrite_tag( '%' . self::FILE_QUERY_VAR . '%', '([^&]+)' );
	}

	/**
	 * Register the custom query var.
	 *
	 * @param array $vars The existing query vars.
	 *
	 * @return array
	 */
	public function add_query_vars( $vars ) {
		$vars[] = self::FILE_QUERY_VAR;
		return $vars;
	}

	/**
	 * Serve the requested file on `parse_request`.
	 *
	 * @param WP|null $wp The WordPress environment instance, passed by the hook.
	 *
	 * @return void
	 */
	public function maybe_serve( $wp = null ) {
		if ( is_admin() ) {
			return;
		}

		$file = $this->get_requested_file( $wp );

		if ( empty( $file ) ) {
			return;
		}

		if ( 'llms.txt' === $file ) {
			$this->serve( 'index', 'llms.txt' );
		} elseif ( 'llms-full.txt' === $file ) {
			$this->serve( 'full', 'llms-full.txt' );
		}
	}

	/**
	 * Determine which file (if any) the current request asked for.
	 *
	 * Prefers the routed query var, then falls back to the request path so a
	 * missing or stale rewrite rule cannot turn the files into 404s. This also
	 * keeps the files reachable on sites using plain permalinks.
	 *
	 * @param WP|null $wp The WordPress environment instance.
	 *
	 * @return string One of llms.txt, llms-full.txt, or an empty string.
	 */
	private function get_requested_file( $wp = null ) {
		if ( $wp instanceof WP && ! empty( $wp->query_vars[ self::FILE_QUERY_VAR ] ) ) {
			return (string) $wp->query_vars[ self::FILE_QUERY_VAR ];
		}

		$path = '';

		if ( $wp instanceof WP && isset( $wp->request ) ) {
			$path = (string) $wp->request;
		}

		if ( '' === $path && isset( $_SERVER['REQUEST_URI'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared below against fixed file names.
			$path = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
		}

		$path = trim( $path, '/' );

		// Normalise a subdirectory install (e.g. /blog/llms.txt).
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home_path = trim( $home_path, '/' );

		if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
			$path = trim( substr( $path, strlen( $home_path ) ), '/' );
		}

		if ( 'llms.txt' === $path || 'llms-full.txt' === $path ) {
			return $path;
		}

		return '';
	}

	/**
	 * Set a 404 response for disabled/empty file requests.
	 *
	 * Runs on `template_redirect`, after WordPress has resolved the main query,
	 * so the theme's 404 template is used when delivery is off.
	 *
	 * @param WP|null $wp The WordPress environment instance, passed by the hook.
	 *
	 * @return void
	 */
	public function maybe_serve_404( $wp = null ) {
		if ( is_admin() ) {
			return;
		}

		if ( '' === $this->get_requested_file( $wp ) ) {
			return;
		}

		$this->serve_404();
	}

	/**
	 * Serve a file if delivery is enabled and content exists.
	 *
	 * @param string $file_type The file type (index|full).
	 * @param string $file_name The file name being served.
	 *
	 * @return void
	 */
	private function serve( $file_type, $file_name ) {
		$enabled = ( 'index' === $file_type )
			? boolval( $this->settings->enable_llms_txt )
			: boolval( $this->settings->enable_llms_full_txt );

		$content = $this->get_content_for( $file_type );

		if ( ! $enabled || '' === $content ) {
			// Delivery is off or nothing was generated yet: let
			// maybe_serve_404() turn the request into a proper 404.
			return;
		}

		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Content-Length: ' . strlen( $content ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional raw plain-text file delivery.
		echo $content;
		exit;
	}

	/**
	 * Mark the current request as a 404.
	 *
	 * @return void
	 */
	private function serve_404() {
		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Retrieve the stored content for a file type.
	 *
	 * @param string $file_type The file type (index|full).
	 *
	 * @return string
	 */
	private function get_content_for( $file_type ) {
		$option = ( 'index' === $file_type )
			? ICC_GG_LLM_Files_Generator_Generator::OPTION_LLMS_TXT
			: ICC_GG_LLM_Files_Generator_Generator::OPTION_LLMS_FULL_TXT;

		return (string) get_option( $option, '' );
	}
}
