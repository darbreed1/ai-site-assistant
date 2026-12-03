<?php
/**
 * Order status lookup.
 *
 * Two facts must match before anything is returned: the order number and the
 * billing email on that order. Guessing a sequential order number is trivial,
 * so the email is what actually authorises the lookup. Failed attempts are
 * throttled per IP.
 *
 * Only status, date, total and tracking are ever returned. No addresses, no
 * line-item history, no customer account details.
 *
 * @package WDA_Assistant
 */

defined( 'ABSPATH' ) || exit;

class WDA_Orders {

	const ATTEMPT_PREFIX = 'wda_order_attempts_';
	const MAX_ATTEMPTS   = 6;
	const ATTEMPT_WINDOW = 30 * MINUTE_IN_SECONDS;

	/**
	 * @param string $order_ref Order number as the customer typed it.
	 * @param string $email     Billing email.
	 * @param string $ip        Visitor IP, for throttling.
	 * @return array|WP_Error
	 */
	public static function lookup( $order_ref, $email, $ip ) {
		if ( ! WDA_Config::enabled( 'order_lookup' ) ) {
			return new WP_Error( 'disabled', 'Order lookup is not available on this site.' );
		}

		if ( self::too_many_attempts( $ip ) ) {
			return new WP_Error(
				'throttled',
				'Too many lookup attempts. Please wait a little while, or contact the team directly.'
			);
		}

		$email     = sanitize_email( $email );
		$order_ref = trim( preg_replace( '/[^0-9A-Za-z\-_#]/', '', (string) $order_ref ) );
		$order_id  = (int) ltrim( $order_ref, '#' );

		if ( ! is_email( $email ) || $order_id <= 0 ) {
			self::record_attempt( $ip );
			return new WP_Error( 'invalid', 'I need both the order number and the email address used on the order.' );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		// Deliberately identical response whether the order is missing or the
		// email does not match, so the endpoint cannot be used to enumerate
		// which order numbers exist.
		if ( ! $order || strtolower( $order->get_billing_email() ) !== strtolower( $email ) ) {
			self::record_attempt( $ip );
			return new WP_Error(
				'not_found',
				'I could not match that order number to that email address. Check both and try again, or I can pass this to the team.'
			);
		}

		self::clear_attempts( $ip );

		$status_label = function_exists( 'wc_get_order_status_name' )
			? wc_get_order_status_name( $order->get_status() )
			: $order->get_status();

		$payload = array(
			'order_number' => $order->get_order_number(),
			'status'       => $order->get_status(),
			'status_label' => $status_label,
			'placed_on'    => $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '',
			'total'        => wp_strip_all_tags( $order->get_formatted_order_total() ),
			'item_count'   => $order->get_item_count(),
			'tracking'     => self::tracking_details( $order ),
			'explanation'  => self::status_explanation( $order->get_status() ),
		);

		/**
		 * Filter what a customer is shown. Hook here to add a courier field
		 * from whichever shipping plugin the site uses.
		 */
		return apply_filters( 'wda_assistant_order_payload', $payload, $order );
	}

	/**
	 * Reads tracking from the common shipment-tracking meta keys. Returns an
	 * empty array when the site does not store any, rather than guessing.
	 */
	private static function tracking_details( $order ) {
		$keys = apply_filters(
			'wda_assistant_tracking_meta_keys',
			array( '_wc_shipment_tracking_items', '_tracking_number', '_aftership_tracking_number' )
		);

		foreach ( $keys as $key ) {
			$value = $order->get_meta( $key );
			if ( empty( $value ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$first = reset( $value );
				if ( is_array( $first ) && ! empty( $first['tracking_number'] ) ) {
					return array(
						'number'   => $first['tracking_number'],
						'provider' => isset( $first['tracking_provider'] ) ? $first['tracking_provider'] : '',
					);
				}
				continue;
			}

			return array( 'number' => (string) $value, 'provider' => '' );
		}

		return array();
	}

	/**
	 * Plain-language status copy. Client-editable via the filter.
	 */
	private static function status_explanation( $status ) {
		$copy = apply_filters(
			'wda_assistant_status_copy',
			array(
				'pending'    => 'We have the order but payment has not come through yet.',
				'on-hold'    => 'The order is waiting on payment confirmation.',
				'processing' => 'Payment is in and the order is being prepared for dispatch.',
				'completed'  => 'The order has been dispatched.',
				'cancelled'  => 'This order was cancelled.',
				'refunded'   => 'This order was refunded.',
				'failed'     => 'The payment did not go through on this order.',
			)
		);

		return isset( $copy[ $status ] ) ? $copy[ $status ] : '';
	}

	private static function attempt_key( $ip ) {
		return self::ATTEMPT_PREFIX . md5( (string) $ip );
	}

	private static function too_many_attempts( $ip ) {
		return (int) get_transient( self::attempt_key( $ip ) ) >= self::MAX_ATTEMPTS;
	}

	private static function record_attempt( $ip ) {
		$key   = self::attempt_key( $ip );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, self::ATTEMPT_WINDOW );
	}

	private static function clear_attempts( $ip ) {
		delete_transient( self::attempt_key( $ip ) );
	}
}
