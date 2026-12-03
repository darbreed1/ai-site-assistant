<?php
/**
 * Plugin Name:       Web Design ZA Assistant
 * Plugin URI:        https://webdesignza.co.za
 * Description:       A configurable AI site assistant: product discovery, order lookup, lead capture, cross-sell and compliance guardrails, each behind its own switch.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Web Design ZA
 * Author URI:        https://webdesignza.co.za
 * License:           GPL-2.0-or-later
 * Text Domain:       wda-assistant
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

define( 'WDA_ASSISTANT_VERSION', '1.0.3' );
define( 'WDA_ASSISTANT_FILE', __FILE__ );
define( 'WDA_ASSISTANT_PATH', plugin_dir_path( __FILE__ ) );
define( 'WDA_ASSISTANT_URL', plugin_dir_url( __FILE__ ) );

require_once WDA_ASSISTANT_PATH . 'includes/class-wda-config.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-guardrails.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-catalog.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-knowledge.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-orders.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-leads.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-llm.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-log.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-rest.php';
require_once WDA_ASSISTANT_PATH . 'includes/class-wda-admin.php';

class WDA_Assistant {

	public static function boot() {
		add_action( 'init', array( 'WDA_Leads', 'register_post_type' ) );
		add_action( 'rest_api_init', array( 'WDA_REST', 'register_routes' ) );
		// Late, deliberately. Page builders and themes reset `button`, `a` and
		// `[type="button"]` with selectors no more specific than our own class
		// rules, so whichever stylesheet loads last wins. Elementor's reset.css
		// was repainting the chips and icons in the builder's accent colour.
		// Loading after them settles it on source order, without having to
		// out-specify or !important every rule in the widget.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 999 );
		add_action( 'wp_footer', array( __CLASS__, 'render_mount' ) );

		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'wda_assistant_daily', array( 'WDA_Log', 'prune' ) );
		add_action( 'wda_assistant_daily', array( __CLASS__, 'sync_sheet' ) );
		add_action( 'save_post_product', array( 'WDA_Catalog', 'flush_cache' ) );
		add_action( 'edited_product_cat', array( 'WDA_Catalog', 'flush_cache' ) );
		add_action( 'update_option_' . WDA_Config::OPTION_KEY, array( 'WDA_Config', 'flush' ) );

		WDA_Admin::boot();
	}

	public static function activate() {
		WDA_Log::install();

		if ( ! wp_next_scheduled( 'wda_assistant_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wda_assistant_daily' );
		}

		// A fresh install starts switched off, so nothing appears on a client
		// site before it has been configured and signed off.
		$settings = get_option( WDA_Config::OPTION_KEY, null );
		if ( null === $settings ) {
			update_option(
				WDA_Config::OPTION_KEY,
				array_merge( WDA_Config::defaults(), array( 'enabled_site_wide' => false, 'mock_mode' => true ) )
			);
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'wda_assistant_daily' );
	}

	/**
	 * Run the table through dbDelta when the schema version moves, so an
	 * update does not need a deactivate/reactivate cycle on a client site.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'wda_assistant_db_version' ) !== WDA_Log::DB_VERSION ) {
			WDA_Log::install();
		}
	}

	/**
	 * Daily refresh of the approved-content sheet, where one is linked.
	 */
	public static function sync_sheet() {
		$url = WDA_Config::get( 'sheet_url' );

		if ( ! $url || ! WDA_Config::get( 'sheet_auto_sync' ) ) {
			return;
		}

		WDA_Knowledge::sync_from_url( $url );
	}

	/**
	 * Should the widget render on this request?
	 */
	private static function should_render() {
		if ( is_admin() || wp_doing_ajax() ) {
			return false;
		}

		$all = WDA_Config::all();

		if ( isset( $all['enabled_site_wide'] ) && ! $all['enabled_site_wide'] ) {
			return false;
		}

		if ( ! WDA_Config::get( 'api_key' ) && ! WDA_Config::get( 'mock_mode' ) ) {
			return false;
		}

		return (bool) apply_filters( 'wda_assistant_should_render', true );
	}

	public static function enqueue() {
		if ( ! self::should_render() ) {
			return;
		}

		wp_enqueue_style(
			'wda-assistant',
			WDA_ASSISTANT_URL . 'assets/widget.css',
			array(),
			WDA_ASSISTANT_VERSION
		);

		wp_enqueue_script(
			'wda-assistant',
			WDA_ASSISTANT_URL . 'assets/widget.js',
			array(),
			WDA_ASSISTANT_VERSION,
			true
		);

		wp_localize_script( 'wda-assistant', 'WDA_ASSISTANT', self::front_end_config() );
	}

	/**
	 * What the browser is allowed to know. No key, no prompt, no rules — the
	 * flags are here only so the UI knows which affordances to draw; the server
	 * checks every one of them again on each request.
	 */
	public static function front_end_config() {
		$product_id = 0;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product_id = get_queried_object_id();
		}

		$is_cart_page = ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() );

		return array(
			'root'      => esc_url_raw( rest_url( WDA_REST::NAMESPACE ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'flags'     => WDA_Config::active_flags(),
			'name'      => WDA_Config::get( 'assistant_name' ),
			'business'  => WDA_Config::get( 'business_name' ),
			'greeting'  => WDA_Config::get( 'greeting' ),
			'launcher'  => WDA_Config::get( 'launcher_label' ),
			'accent'    => WDA_Config::get( 'accent_colour' ),
			'accent2'   => WDA_Config::get( 'accent_secondary' ),
			'logo'      => WDA_Config::get( 'logo_url' ),
			'position'  => WDA_Config::get( 'position' ),
			'hours'     => WDA_Config::get( 'hours' ),
			'whatsapp'  => WDA_Leads::whatsapp_link(),
			'coupon'    => WDA_Config::enabled( 'exit_offer' ) ? WDA_Config::get( 'coupon_code' ) : '',
			'dwell'     => (int) WDA_Config::get( 'dwell_seconds', 25 ),
			'welcome'   => WDA_Config::enabled( 'welcome_intro' ) ? array(
				// Falls back to the configured greeting so a client who turns
				// this on without writing new copy still gets a sensible line.
				'text'    => WDA_Config::get( 'welcome_text' ) ? WDA_Config::get( 'welcome_text' ) : WDA_Config::get( 'greeting' ),
				'parting' => WDA_Config::get( 'welcome_parting' ),
				'hold'    => max( 2, min( 12, (int) WDA_Config::get( 'welcome_hold', 4 ) ) ),
			) : null,
			'productId' => $product_id,
			'isCart'    => $is_cart_page,
			'faq'       => self::faq_questions(),
			'quickReplies' => self::quick_replies(),
			'mock'      => (bool) WDA_Config::get( 'mock_mode' ),
		);
	}

	/**
	 * Just the questions, for the tappable list on the opening screen.
	 *
	 * The answers stay server side. They are what the model is given as
	 * context, and there is no reason to ship them to every visitor's
	 * browser merely to draw a list of chips.
	 */
	public static function faq_questions() {
		if ( ! WDA_Config::enabled( 'faq' ) ) {
			return array();
		}

		$out = array();

		foreach ( (array) WDA_Config::get( 'faq', array() ) as $entry ) {
			if ( ! empty( $entry['q'] ) ) {
				$out[] = $entry['q'];
			}
		}

		return array_slice( $out, 0, 8 );
	}

	/**
	 * Starting points, assembled from whichever features are on.
	 */
	public static function quick_replies() {
		if ( ! WDA_Config::enabled( 'quick_replies' ) ) {
			return array();
		}

		$replies = array();

		if ( WDA_Config::enabled( 'product_finder' ) ) {
			$replies[] = array( 'label' => 'Help me find something', 'action' => 'finder' );
		}
		if ( WDA_Config::enabled( 'faq' ) ) {
			$replies[] = array( 'label' => 'Common questions', 'action' => 'faq' );
		}
		if ( WDA_Config::enabled( 'order_lookup' ) ) {
			$replies[] = array( 'label' => 'Where is my order?', 'action' => 'order' );
		}
		if ( WDA_Config::enabled( 'quote_request' ) ) {
			$replies[] = array( 'label' => 'Get a quote', 'action' => 'quote' );
		}
		if ( WDA_Config::enabled( 'booking' ) ) {
			$replies[] = array( 'label' => 'Request a callback', 'action' => 'booking' );
		}
		if ( WDA_Config::enabled( 'handover' ) ) {
			$replies[] = array( 'label' => 'Talk to a person', 'action' => 'handover' );
		}

		return array_slice( $replies, 0, 4 );
	}

	public static function render_mount() {
		if ( ! self::should_render() ) {
			return;
		}

		echo '<div id="wda-assistant-root" data-position="' . esc_attr( WDA_Config::get( 'position' ) ) . '"></div>';
	}
}

register_activation_hook( __FILE__, array( 'WDA_Assistant', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WDA_Assistant', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WDA_Assistant', 'boot' ) );
