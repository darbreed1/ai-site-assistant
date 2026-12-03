<?php
/**
 * Everything the assistant captures: handovers, leads, quote requests,
 * callbacks and back-in-stock signups.
 *
 * All of it lands in one custom post type so the client has a single inbox in
 * wp-admin, with the kind as a taxonomy-free meta field. Notifications go out
 * by email, and optionally to WhatsApp via a click-to-chat link in the admin
 * notification (no WhatsApp API dependency for the base install).
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Leads {

	const POST_TYPE = 'wda_capture';

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => 'Assistant Inbox',
					'singular_name' => 'Capture',
					'menu_name'     => 'Assistant Inbox',
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => 'wda-assistant',
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title' ),
			)
		);
	}

	/**
	 * Kinds of capture and the fields each one expects.
	 */
	public static function kinds() {
		return array(
			'handover'      => array(
				'flag'   => 'handover',
				'label'  => 'Handover request',
				'fields' => array( 'name', 'contact', 'question' ),
			),
			'lead'          => array(
				'flag'   => 'lead_capture',
				'label'  => 'Lead',
				'fields' => array( 'name', 'contact', 'question' ),
			),
			'quote'         => array(
				'flag'   => 'quote_request',
				'label'  => 'Quote request',
				'fields' => array( 'name', 'contact', 'job_type', 'location', 'detail' ),
			),
			'booking'       => array(
				'flag'   => 'booking',
				'label'  => 'Callback request',
				'fields' => array( 'name', 'contact', 'preferred_time' ),
			),
			'back_in_stock' => array(
				'flag'   => 'back_in_stock',
				'label'  => 'Back-in-stock waitlist',
				'fields' => array( 'contact', 'product_id' ),
			),
			'wholesale'     => array(
				'flag'   => 'wholesale',
				'label'  => 'Wholesale or practitioner enquiry',
				'fields' => array( 'name', 'business', 'contact', 'detail' ),
			),
		);
	}

	/**
	 * @param string $kind One of self::kinds().
	 * @param array  $data Raw submitted fields.
	 * @return array|WP_Error
	 */
	public static function capture( $kind, $data ) {
		$kinds = self::kinds();

		if ( ! isset( $kinds[ $kind ] ) ) {
			return new WP_Error( 'unknown_kind', 'Unknown request type.' );
		}

		if ( ! WDA_Config::enabled( $kinds[ $kind ]['flag'] ) ) {
			return new WP_Error( 'disabled', 'That is not available on this site.' );
		}

		$clean   = array();
		$missing = array();

		foreach ( $kinds[ $kind ]['fields'] as $field ) {
			$value = isset( $data[ $field ] ) ? $data[ $field ] : '';

			switch ( $field ) {
				case 'contact':
					$value = self::clean_contact( $value );
					break;
				case 'product_id':
					$value = (int) $value;
					break;
				default:
					$value = sanitize_textarea_field( wp_unslash( (string) $value ) );
					$value = mb_substr( $value, 0, 1500 );
			}

			if ( '' === $value || 0 === $value ) {
				$missing[] = $field;
				continue;
			}

			$clean[ $field ] = $value;
		}

		// Only contact details are genuinely required; the rest can arrive blank.
		if ( in_array( 'contact', $missing, true ) ) {
			return new WP_Error( 'no_contact', 'I need an email address or a phone number so someone can come back to you.' );
		}

		$title = sprintf(
			'%s — %s',
			$kinds[ $kind ]['label'],
			isset( $clean['name'] ) ? $clean['name'] : $clean['contact']
		);

		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $title,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, '_wda_kind', $kind );
		update_post_meta( $post_id, '_wda_fields', $clean );
		update_post_meta( $post_id, '_wda_page', isset( $data['page_url'] ) ? esc_url_raw( $data['page_url'] ) : '' );
		update_post_meta( $post_id, '_wda_transcript', self::clean_transcript( isset( $data['transcript'] ) ? $data['transcript'] : array() ) );

		self::notify( $kind, $clean, $post_id );

		/**
		 * Fires after any capture. Hook here to push to a CRM, Zapier or Make.
		 */
		do_action( 'wda_assistant_captured', $kind, $clean, $post_id );

		return array(
			'id'      => $post_id,
			'message' => self::confirmation_copy( $kind, $clean ),
		);
	}

	private static function clean_contact( $value ) {
		$value = trim( wp_unslash( (string) $value ) );

		if ( is_email( $value ) ) {
			return sanitize_email( $value );
		}

		$digits = preg_replace( '/[^0-9+]/', '', $value );
		if ( strlen( $digits ) >= 9 ) {
			return $digits;
		}

		return '';
	}

	private static function clean_transcript( $transcript ) {
		if ( ! is_array( $transcript ) ) {
			return array();
		}

		$out = array();
		foreach ( array_slice( $transcript, -20 ) as $turn ) {
			if ( empty( $turn['role'] ) || ! isset( $turn['content'] ) ) {
				continue;
			}
			$out[] = array(
				'role'    => 'user' === $turn['role'] ? 'user' : 'assistant',
				'content' => mb_substr( sanitize_textarea_field( (string) $turn['content'] ), 0, 2000 ),
			);
		}

		return $out;
	}

	/**
	 * What the visitor is told after submitting.
	 */
	private static function confirmation_copy( $kind, $clean ) {
		$hours = WDA_Config::enabled( 'business_hours' )
			? ' Our hours are ' . WDA_Config::get( 'hours' ) . '.'
			: '';

		switch ( $kind ) {
			case 'back_in_stock':
				return 'Done — we will email you as soon as it is back in stock.';
			case 'booking':
				return 'Thanks, that is logged. Someone will confirm the time with you.' . $hours;
			case 'quote':
				return 'Thanks, we have your details and someone will come back to you with a quote.' . $hours;
			case 'wholesale':
				return 'Thanks. Wholesale and practitioner enquiries are handled by the team directly, and someone will be in touch.' . $hours;
			default:
				return 'Thanks, I have passed this to the team.' . $hours;
		}
	}

	/**
	 * Email the business. Includes a click-to-chat link when the capture
	 * carried a phone number and WhatsApp is the chosen channel.
	 */
	private static function notify( $kind, $clean, $post_id ) {
		$to = WDA_Config::get( 'handover_email' );
		if ( ! is_email( $to ) ) {
			return;
		}

		$kinds = self::kinds();
		$lines = array( $kinds[ $kind ]['label'] . ' from the website assistant', '' );

		foreach ( $clean as $field => $value ) {
			if ( 'product_id' === $field ) {
				$product = WDA_Catalog::get_product( $value );
				$value   = $product ? $product['name'] . ' (' . $product['url'] . ')' : '#' . $value;
			}
			$lines[] = ucwords( str_replace( '_', ' ', $field ) ) . ': ' . $value;
		}

		if ( 'whatsapp' === WDA_Config::get( 'handover_channel' ) && ! empty( $clean['contact'] ) && ! is_email( $clean['contact'] ) ) {
			$number  = preg_replace( '/[^0-9]/', '', $clean['contact'] );
			$lines[] = '';
			$lines[] = 'Reply on WhatsApp: https://wa.me/' . $number;
		}

		$lines[] = '';
		$lines[] = 'View in admin: ' . admin_url( 'post.php?post=' . $post_id . '&action=edit' );

		wp_mail(
			$to,
			'[' . WDA_Config::get( 'business_name' ) . '] ' . $kinds[ $kind ]['label'],
			implode( "\n", $lines )
		);
	}

	/**
	 * Does this read like a trade enquiry rather than a retail one?
	 *
	 * Only used to offer the wholesale form, never to refuse anything, so a
	 * false positive costs the visitor one ignorable prompt.
	 */
	public static function looks_wholesale( $message ) {
		if ( ! WDA_Config::enabled( 'wholesale' ) ) {
			return false;
		}

		$patterns = apply_filters(
			'wda_assistant_wholesale_patterns',
			array(
				'/\b(wholesale|bulk|trade (price|account|enquiry)|reseller|re-?sell|distributor|distribut\w+ for)\b/i',
				'/\b(practitioner|clinic|pharmacy|stockist|stock your|carry your (range|products))\b/i',
				'/\b(bulk (order|discount|pricing)|volume (discount|pricing)|price list)\b/i',
				'/\b(open an account|account application|b2b)\b/i',
			)
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, (string) $message ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The click-to-chat link the widget offers when a visitor would rather
	 * message than leave details.
	 */
	public static function whatsapp_link( $prefill = '' ) {
		$number = preg_replace( '/[^0-9]/', '', (string) WDA_Config::get( 'whatsapp_number' ) );
		if ( ! $number ) {
			return '';
		}

		$url = 'https://wa.me/' . $number;
		if ( $prefill ) {
			$url .= '?text=' . rawurlencode( mb_substr( $prefill, 0, 900 ) );
		}

		return $url;
	}

	/**
	 * Compose the message the visitor arrives in WhatsApp with.
	 *
	 * The point is that the team opens the chat already knowing what was
	 * asked and which product it concerned, so the customer does not repeat
	 * themselves. Built server side from the transcript rather than in the
	 * browser, so the same wording is used everywhere and the length is
	 * controlled.
	 *
	 * @param array  $transcript Recent turns.
	 * @param string $page_url   Where they were.
	 * @param int    $product_id Product page they were on, if any.
	 */
	public static function compose_prefill( $transcript, $page_url = '', $product_id = 0 ) {
		$lines = array( 'Hi, I was on your website and would like some help.' );

		$product = $product_id ? WDA_Catalog::get_product( $product_id ) : null;
		if ( $product ) {
			$code = ! empty( $product['sku'] ) ? $product['sku'] : '#' . $product['id'];
			$lines[] = '';
			$lines[] = 'Product: ' . $product['name'] . ' (' . $code . ')';
		}

		$questions = array();
		foreach ( (array) $transcript as $turn ) {
			if ( empty( $turn['role'] ) || 'user' !== $turn['role'] || empty( $turn['content'] ) ) {
				continue;
			}
			$questions[] = trim( wp_strip_all_tags( (string) $turn['content'] ) );
		}

		$questions = array_values( array_filter( array_unique( $questions ) ) );

		if ( $questions ) {
			$lines[] = '';

			// The last question is what they still want answered; the earlier
			// ones are context, and only a couple of those are worth carrying.
			$latest = array_pop( $questions );
			$lines[] = 'What I asked: ' . mb_substr( $latest, 0, 300 );

			$earlier = array_slice( $questions, -2 );
			if ( $earlier ) {
				$lines[] = 'Earlier in the chat: ' . mb_substr( implode( ' / ', $earlier ), 0, 300 );
			}
		}

		if ( $page_url && ! $product ) {
			$lines[] = '';
			$lines[] = 'Page: ' . esc_url_raw( $page_url );
		}

		/**
		 * Filter the WhatsApp prefill before it is encoded into the link.
		 */
		return apply_filters( 'wda_assistant_whatsapp_prefill', implode( "\n", $lines ), $transcript, $product );
	}
}
