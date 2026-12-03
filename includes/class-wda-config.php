<?php
/**
 * Feature registry and per-site configuration.
 *
 * This is the heart of the framework: every capability the assistant has is
 * declared here as a flag. Nothing else in the plugin may assume a feature is
 * on — modules ask WDA_Config::enabled( 'flag' ) and behave accordingly.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Config {

	const OPTION_KEY = 'wda_assistant_settings';

	/** @var array|null Runtime cache of merged settings. */
	private static $cache = null;

	/**
	 * Every feature the assistant can perform.
	 *
	 * group    - how it is grouped on the settings screen
	 * label    - admin-facing name
	 * help     - one line explaining what the customer experiences
	 * default  - whether a fresh install starts with it on
	 * requires - other flags or capabilities that must be present
	 */
	public static function features() {
		return array(
			// ---- Discovery -------------------------------------------------
			'product_finder' => array(
				'group'    => 'Discovery',
				'label'    => 'Guided product finder',
				'help'     => 'Asks what the visitor is looking for and walks them to the right category.',
				'default'  => true,
				'requires' => array( 'woocommerce' ),
			),
			'product_qa' => array(
				'group'    => 'Discovery',
				'label'    => 'Product Q&A',
				'help'     => 'Answers questions using only the text published on your product pages.',
				'default'  => true,
				'requires' => array( 'woocommerce' ),
			),
			'product_cards' => array(
				'group'    => 'Discovery',
				'label'    => 'Rich product cards',
				'help'     => 'Shows image, price and an add-to-cart button inside the chat.',
				'default'  => true,
				'requires' => array( 'woocommerce' ),
			),
			'site_search' => array(
				'group'    => 'Discovery',
				'label'    => 'Page and post search',
				'help'     => 'Looks through pages and posts, not just products. Use on non-shop sites.',
				'default'  => false,
				'requires' => array(),
			),
			'approved_content' => array(
				'group'    => 'Discovery',
				'label'    => 'Approved content sheet',
				'help'     => 'Answers product questions from the signed-off spreadsheet rather than page copy.',
				'default'  => false,
				'requires' => array(),
			),
			'compare' => array(
				'group'    => 'Discovery',
				'label'    => 'Product comparison',
				'help'     => 'Puts two or three products side by side on the attributes the sheet carries.',
				'default'  => false,
				'requires' => array( 'woocommerce' ),
			),

			// ---- Revenue ---------------------------------------------------
			'cross_sell' => array(
				'group'    => 'Revenue',
				'label'    => 'Cross-sell companions',
				'help'     => 'Suggests the items that go with what they are viewing (supplies, add-ons).',
				'default'  => true,
				'requires' => array( 'woocommerce' ),
			),
			'bundle_upsell' => array(
				'group'    => 'Revenue',
				'label'    => 'Bundle and tier upsell',
				'help'     => 'Points out when a bundle or larger variant costs less than buying separately.',
				'default'  => false,
				'requires' => array( 'woocommerce' ),
			),
			'cart_nudge' => array(
				'group'    => 'Revenue',
				'label'    => 'Cart recovery nudge',
				'help'     => 'Opens with a prompt when a visitor idles on the cart or checkout page.',
				'default'  => false,
				'requires' => array( 'woocommerce' ),
			),
			'exit_offer' => array(
				'group'    => 'Revenue',
				'label'    => 'Exit-intent offer',
				'help'     => 'Shows a coupon when the pointer leaves the window. Needs a coupon code set.',
				'default'  => false,
				'requires' => array( 'woocommerce' ),
			),
			'back_in_stock' => array(
				'group'    => 'Revenue',
				'label'    => 'Back-in-stock waitlist',
				'help'     => 'Captures an email address against a specific out-of-stock product.',
				'default'  => true,
				'requires' => array( 'woocommerce' ),
			),

			// ---- Service ---------------------------------------------------
			'order_lookup' => array(
				'group'    => 'Service',
				'label'    => 'Order status lookup',
				'help'     => 'Customer gives email plus order number and gets their current status back.',
				'default'  => false,
				'requires' => array( 'woocommerce' ),
			),
			'faq' => array(
				'group'    => 'Service',
				'label'    => 'FAQ knowledge base',
				'help'     => 'Answers delivery, payment and policy questions from entries you write.',
				'default'  => true,
				'requires' => array(),
			),
			'business_hours' => array(
				'group'    => 'Service',
				'label'    => 'Hours awareness',
				'help'     => 'Tells people when a human will reply, based on your trading hours.',
				'default'  => true,
				'requires' => array(),
			),
			'handover' => array(
				'group'    => 'Service',
				'label'    => 'Human handover',
				'help'     => 'Collects name, number and question, then routes to WhatsApp or email.',
				'default'  => true,
				'requires' => array(),
			),
			'transcript' => array(
				'group'    => 'Service',
				'label'    => 'Email me this chat',
				'help'     => 'Sends the visitor a copy of the conversation.',
				'default'  => false,
				'requires' => array(),
			),

			// ---- Lead generation (service businesses) ----------------------
			'lead_capture' => array(
				'group'    => 'Leads',
				'label'    => 'Lead capture',
				'help'     => 'Qualifies the enquiry and saves the contact to the dashboard.',
				'default'  => true,
				'requires' => array(),
			),
			'quote_request' => array(
				'group'    => 'Leads',
				'label'    => 'Quote request flow',
				'help'     => 'Walks through job type, location and scope. For trades and services.',
				'default'  => false,
				'requires' => array(),
			),
			'booking' => array(
				'group'    => 'Leads',
				'label'    => 'Callback or appointment request',
				'help'     => 'Takes a preferred date and time window and files it as a request.',
				'default'  => false,
				'requires' => array(),
			),
			'wholesale' => array(
				'group'    => 'Leads',
				'label'    => 'Wholesale enquiry route',
				'help'     => 'Spots a trade or practitioner enquiry and takes their details instead of serving them as retail.',
				'default'  => false,
				'requires' => array(),
			),

			// ---- Experience ------------------------------------------------
			'proactive_greeting' => array(
				'group'    => 'Experience',
				'label'    => 'Proactive greeting',
				'help'     => 'Opens a small prompt after a set dwell time on the page.',
				'default'  => false,
				'requires' => array(),
			),
			'welcome_intro' => array(
				'group'    => 'Experience',
				'label'    => 'Welcome introduction',
				'help'     => 'On arrival the assistant says hello, then tucks itself into the corner. Once per visit.',
				'default'  => false,
				'requires' => array(),
			),
			'quick_replies' => array(
				'group'    => 'Experience',
				'label'    => 'Suggested replies',
				'help'     => 'Offers tappable starting points instead of an empty text box.',
				'default'  => true,
				'requires' => array(),
			),
			'voice_input' => array(
				'group'    => 'Experience',
				'label'    => 'Voice input',
				'help'     => 'Dictation through the browser speech API, where supported.',
				'default'  => false,
				'requires' => array(),
			),
			'multilingual' => array(
				'group'    => 'Experience',
				'label'    => 'Reply in the visitor language',
				'help'     => 'Detects the language of the question and answers in it.',
				'default'  => false,
				'requires' => array(),
			),
			'feedback' => array(
				'group'    => 'Experience',
				'label'    => 'Answer feedback',
				'help'     => 'Thumbs up or down on each answer, logged for tuning.',
				'default'  => true,
				'requires' => array(),
			),

			// ---- Governance ------------------------------------------------
			'guardrails' => array(
				'group'    => 'Governance',
				'label'    => 'Refusal guardrails',
				'help'     => 'Blocks regulated topics before and after the model runs. Keep this on.',
				'default'  => true,
				'requires' => array(),
			),
			'analytics' => array(
				'group'    => 'Governance',
				'label'    => 'Conversation and refusal log',
				'help'     => 'Records what was asked, what was answered and every refusal.',
				'default'  => true,
				'requires' => array(),
			),
			'health_disclaimer' => array(
				'group'    => 'Governance',
				'label'    => 'Health disclaimer',
				'help'     => 'Appends a standing disclaimer whenever an answer touches a health topic.',
				'default'  => false,
				'requires' => array(),
			),
			'rate_limit' => array(
				'group'    => 'Governance',
				'label'    => 'Abuse rate limiting',
				'help'     => 'Caps messages per visitor per hour so your API spend stays predictable.',
				'default'  => true,
				'requires' => array(),
			),
		);
	}

	/**
	 * Ready-made flag sets per client type. Saves setting 25 switches by hand.
	 */
	public static function presets() {
		return array(
			'regulated_shop' => array(
				'label'    => 'Regulated shop (supplements, wellness, health adjacent)',
				'rule_pack' => 'health',
				'on'       => array( 'product_finder', 'product_qa', 'product_cards', 'approved_content', 'compare', 'cross_sell', 'back_in_stock', 'order_lookup', 'faq', 'business_hours', 'handover', 'lead_capture', 'wholesale', 'quick_replies', 'feedback', 'guardrails', 'health_disclaimer', 'analytics', 'rate_limit' ),
				'off'      => array( 'bundle_upsell', 'exit_offer', 'cart_nudge', 'proactive_greeting', 'voice_input', 'multilingual', 'transcript', 'quote_request', 'booking', 'site_search' ),
			),
			'general_shop' => array(
				'label'    => 'General ecommerce',
				'rule_pack' => 'general',
				'on'       => array( 'product_finder', 'product_qa', 'product_cards', 'compare', 'cross_sell', 'bundle_upsell', 'cart_nudge', 'back_in_stock', 'order_lookup', 'faq', 'handover', 'quick_replies', 'feedback', 'guardrails', 'analytics', 'rate_limit' ),
				'off'      => array( 'quote_request', 'booking', 'voice_input', 'health_disclaimer' ),
			),
			'trade_services' => array(
				'label'    => 'Trades and services (construction, roofing, gardens)',
				'rule_pack' => 'general',
				'on'       => array( 'site_search', 'faq', 'business_hours', 'handover', 'lead_capture', 'quote_request', 'booking', 'proactive_greeting', 'quick_replies', 'feedback', 'guardrails', 'analytics', 'rate_limit' ),
				'off'      => array( 'product_finder', 'product_qa', 'product_cards', 'cross_sell', 'bundle_upsell', 'cart_nudge', 'exit_offer', 'back_in_stock', 'order_lookup' ),
			),
			'professional' => array(
				'label'    => 'Professional practice (legal, medical, care)',
				'rule_pack' => 'professional',
				'on'       => array( 'site_search', 'faq', 'business_hours', 'handover', 'lead_capture', 'booking', 'quick_replies', 'guardrails', 'analytics', 'rate_limit' ),
				'off'      => array( 'product_finder', 'product_qa', 'product_cards', 'cross_sell', 'bundle_upsell', 'cart_nudge', 'exit_offer', 'back_in_stock', 'order_lookup', 'proactive_greeting', 'feedback' ),
			),
		);
	}

	/**
	 * Defaults for everything that is not a feature flag.
	 */
	public static function defaults() {
		$flags = array();
		foreach ( self::features() as $key => $meta ) {
			$flags[ $key ] = (bool) $meta['default'];
		}

		return array(
			'flags'            => $flags,
			'preset'           => 'general_shop',
			'rule_pack'        => 'general',
			'business_name'    => get_bloginfo( 'name' ),
			'assistant_name'   => 'Assistant',
			'greeting'         => 'Hi! I can help you find something or answer a question about ordering.',
			'persona'          => 'Warm, plain-spoken and brief. Never pushy.',
			'accent_colour'    => '#1f6feb',
			'accent_secondary' => '',
			'logo_url'         => '',
			'position'         => 'right',
			'launcher_label'   => 'Ask a question',
			'provider'         => 'anthropic',
			'model'            => 'claude-sonnet-4-5',
			'api_key'          => '',
			'max_tokens'       => 600,
			'history_turns'    => 8,
			'rate_limit_hits'  => 25,
			'rate_limit_mins'  => 60,
			'handover_channel' => 'whatsapp',
			'whatsapp_number'  => '',
			'handover_email'   => get_bloginfo( 'admin_email' ),
			'hours'            => 'Mon to Fri, 09:00 to 17:00',
			'timezone_note'    => 'SAST',
			'coupon_code'      => '',
			'dwell_seconds'    => 25,
			'welcome_text'     => '',
			'welcome_parting'  => "I'll be right here in the corner if you need me.",
			'welcome_hold'     => 4,
			'faq'              => array(),
			'custom_refusals'  => array(),
			'mock_mode'        => false,
			'sheet_url'        => '',
			'sheet_auto_sync'  => true,
			'disclaimer'       => 'General information only. It is not medical advice and does not replace guidance from a qualified healthcare practitioner.',
			'audience_note'    => '',
		);
	}

	/**
	 * Merged settings: stored values over defaults.
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$stored   = get_option( self::OPTION_KEY, array() );
		$defaults = self::defaults();

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$merged          = array_merge( $defaults, $stored );
		$merged['flags'] = array_merge(
			$defaults['flags'],
			isset( $stored['flags'] ) && is_array( $stored['flags'] ) ? $stored['flags'] : array()
		);

		/**
		 * Filter the whole configuration. Lets a child plugin or theme override
		 * anything per site without touching stored settings.
		 */
		self::$cache = apply_filters( 'wda_assistant_config', $merged );

		return self::$cache;
	}

	public static function get( $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Is a feature switched on AND are its requirements met?
	 */
	public static function enabled( $flag ) {
		$all      = self::all();
		$features = self::features();

		if ( ! isset( $features[ $flag ] ) ) {
			return false;
		}

		if ( empty( $all['flags'][ $flag ] ) ) {
			return false;
		}

		foreach ( $features[ $flag ]['requires'] as $requirement ) {
			if ( 'woocommerce' === $requirement && ! self::has_woocommerce() ) {
				return false;
			}
		}

		return (bool) apply_filters( "wda_assistant_enabled_{$flag}", true );
	}

	public static function has_woocommerce() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Flags as a flat list, for handing to the front end.
	 */
	public static function active_flags() {
		$active = array();
		foreach ( array_keys( self::features() ) as $flag ) {
			$active[ $flag ] = self::enabled( $flag );
		}
		return $active;
	}

	public static function apply_preset( $preset_key ) {
		$presets = self::presets();
		if ( ! isset( $presets[ $preset_key ] ) ) {
			return false;
		}

		$preset   = $presets[ $preset_key ];
		$settings = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$flags = isset( $settings['flags'] ) && is_array( $settings['flags'] ) ? $settings['flags'] : array();

		foreach ( $preset['on'] as $flag ) {
			$flags[ $flag ] = true;
		}
		foreach ( $preset['off'] as $flag ) {
			$flags[ $flag ] = false;
		}

		$settings['flags']     = $flags;
		$settings['preset']    = $preset_key;
		$settings['rule_pack'] = $preset['rule_pack'];

		update_option( self::OPTION_KEY, $settings );
		self::$cache = null;

		return true;
	}

	public static function flush() {
		self::$cache = null;
	}
}
